import { lookup } from "node:dns/promises";
import { setTimeout as delay } from "node:timers/promises";
import type { Browser, BrowserContext, Page, Route } from "playwright";
import { chromium } from "playwright";

import { isBlockedAddress, isBlockedHost } from "./netGuard.js";

/**
 * Executes a customer's declarative steps in a fresh browser context. There is
 * no way to run custom JavaScript: the seven step types below are the whole
 * vocabulary. Failed runs carry the failing step's index and a screenshot of
 * the page at that moment, with secret fill values masked.
 */

export const STEP_TYPES = [
  "goto",
  "click",
  "fill",
  "press",
  "wait_for_text",
  "expect_text",
  "expect_url",
] as const;

export type StepType = (typeof STEP_TYPES)[number];

export type Step =
  | { type: "goto"; name?: string; url: string }
  | { type: "click"; name?: string; selector: string }
  | { type: "fill"; name?: string; selector: string; value: string; secret?: boolean }
  | { type: "press"; name?: string; selector?: string; key: string }
  | { type: "wait_for_text"; name?: string; text: string }
  | { type: "expect_text"; name?: string; text: string }
  | { type: "expect_url"; name?: string; url: string };

export interface StepResult {
  name: string;
  ok: boolean;
  ms: number;
  error?: string;
}

export interface RunResult {
  ok: boolean;
  totalMs: number;
  steps: StepResult[];
  failedStep?: number;
  /** Base64 PNG of the page at the failure, already size-capped. */
  screenshot?: string;
}

export const MAX_STEPS = 15;
export const MAX_TOTAL_MS = 60_000;
export const STEP_TIMEOUT_MS = 15_000;
export const MAX_SCREENSHOT_BYTES = 200 * 1024;
/**
 * Capturing is best effort: a page whose navigation never settles can make a
 * screenshot hang, and a run never waits longer than this for one.
 */
const SCREENSHOT_BUDGET_MS = 3_000;

const USER_AGENT = "KuleBrowser/1.0 (+https://kule.watch)";
const SECRET_MASK = "********";

/**
 * V8 heap per renderer. Each run gets its own context, whose pages render in
 * their own processes: this is the closest Chromium offers to a per-context
 * memory ceiling.
 */
const RENDERER_MEMORY_MB = 512;

const LAUNCH_ARGS = [
  "--no-sandbox",
  "--disable-dev-shm-usage",
  "--disable-gpu",
  `--js-flags=--max-old-space-size=${RENDERER_MEMORY_MB}`,
];

export interface RunOptions {
  /** Total budget; never more than MAX_TOTAL_MS. */
  timeoutMs?: number;
  /** Budget of a single step. */
  stepTimeoutMs?: number;
  /** A browser kept open by the caller (the server reuses one); launched here when omitted. */
  browser?: Browser;
  /**
   * Development only (BROWSER_ALLOW_PRIVATE=1): skip the network guard so the
   * runner can be exercised against a local fixture server. Production keeps
   * the guard on, and the container's egress firewall would hold anyway.
   */
  allowPrivate?: boolean;
}

/** A step that failed, with a message safe to show the customer. */
class StepFailure extends Error {}

export function isStepType(value: unknown): value is StepType {
  return typeof value === "string" && (STEP_TYPES as readonly string[]).includes(value);
}

/** Throws on anything that is not a valid step list: the API contract, defended again here. */
function assertSteps(steps: Step[]): void {
  if (!Array.isArray(steps) || steps.length === 0) {
    throw new TypeError("A check needs at least one step.");
  }

  if (steps.length > MAX_STEPS) {
    throw new TypeError(`A check allows at most ${MAX_STEPS} steps.`);
  }

  for (const step of steps) {
    if (!isStepType(step?.type)) {
      throw new TypeError(`Unknown step type "${String((step as Step | undefined)?.type)}".`);
    }

    const fields = step as unknown as Record<string, unknown>;

    for (const field of ["url", "selector", "value", "text", "key"] as const) {
      if (field in fields && typeof fields[field] !== "string") {
        throw new TypeError(`The "${field}" of a step must be a string.`);
      }
    }
  }
}

/** One shared Chromium; the caller closes it (the server, on shutdown). */
export async function launchBrowser(): Promise<Browser> {
  return chromium.launch({ headless: true, args: LAUNCH_ARGS });
}

export async function runSteps(steps: Step[], options: RunOptions = {}): Promise<RunResult> {
  assertSteps(steps);

  const totalMs = Math.min(Math.max(options.timeoutMs ?? MAX_TOTAL_MS, 1), MAX_TOTAL_MS);
  const stepTimeoutMs = Math.min(options.stepTimeoutMs ?? STEP_TIMEOUT_MS, STEP_TIMEOUT_MS);
  const allowPrivate = options.allowPrivate === true;
  const browser = options.browser ?? (await launchBrowser());
  const startedAt = Date.now();

  let context: BrowserContext | null = null;

  try {
    context = await browser.newContext({
      viewport: { width: 1280, height: 720 },
      acceptDownloads: false,
      serviceWorkers: "block",
      userAgent: USER_AGENT,
    });

    if (!allowPrivate) {
      await installNetGuard(context);
    }

    const page = await context.newPage();

    // A popup or a new tab is closed as soon as it appears; the check continues
    // on the page it was running on.
    context.on("page", (opened) => {
      if (opened !== page) {
        void opened.close().catch(() => {});
      }
    });

    // File choosers are never answered: nothing on the customer's page can make the runner pick a local file.
    page.on("filechooser", () => {});

    const results: StepResult[] = [];
    const secrets: string[] = [];
    const deadline = Date.now() + totalMs;
    let failedStep: number | undefined;
    let screenshot: string | undefined;

    for (const [index, step] of steps.entries()) {
      const name = step.name?.trim() || `Step ${index + 1}`;
      const remaining = deadline - Date.now();

      if (remaining <= 0) {
        failedStep = index;
        results.push({ name, ok: false, ms: 0, error: "The check ran out of its time budget." });
        break;
      }

      const stepStarted = Date.now();

      try {
        await executeStep(page, step, Math.min(stepTimeoutMs, remaining), secrets);
        results.push({ name, ok: true, ms: Date.now() - stepStarted });
      } catch (error) {
        failedStep = index;
        results.push({ name, ok: false, ms: Date.now() - stepStarted, error: messageOf(error) });
        screenshot = await tryScreenshot(page, secrets);
        break;
      }
    }

    return {
      ok: failedStep === undefined,
      totalMs: Date.now() - startedAt,
      steps: results,
      ...(failedStep === undefined ? {} : { failedStep }),
      ...(screenshot === undefined ? {} : { screenshot }),
    };
  } finally {
    // One context per request, destroyed no matter how the run ends.
    await context?.close().catch(() => {});

    if (!options.browser) {
      await browser.close().catch(() => {});
    }
  }
}

async function executeStep(
  page: Page,
  step: Step,
  timeoutMs: number,
  secrets: string[],
): Promise<void> {
  switch (step.type) {
    case "goto":
      return goto(page, step.url, timeoutMs);

    case "click":
      return withTimeout(
        () => page.locator(step.selector).first().click({ timeout: timeoutMs }),
        timeoutMs,
        `Timed out after ${timeoutMs} ms waiting for "${step.selector}" to be clickable.`,
      );

    case "fill": {
      await withTimeout(
        () => page.locator(step.selector).first().fill(step.value, { timeout: timeoutMs }),
        timeoutMs,
        `Timed out after ${timeoutMs} ms waiting for "${step.selector}" to be fillable.`,
      );

      // Remembered so the failure screenshot can never show it; the value is
      // never echoed anywhere else either (results only carry step names).
      if (step.secret) {
        secrets.push(step.selector);
      }

      return;
    }

    case "press": {
      const target = step.selector !== undefined && step.selector.trim() !== "" ? step.selector : "body";
      const key = step.key.replace(/\bCtrl\b/, "Control");

      return withTimeout(
        () => page.locator(target).first().press(key, { timeout: timeoutMs }),
        timeoutMs,
        `Timed out after ${timeoutMs} ms waiting for "${target}" to accept a key press.`,
      );
    }

    case "wait_for_text":
      return withTimeout(
        () => page.getByText(step.text).first().waitFor({ state: "visible", timeout: timeoutMs }),
        timeoutMs,
        `Timed out after ${timeoutMs} ms waiting for the text "${step.text}" to appear.`,
      );

    case "expect_text": {
      const found = await page.getByText(step.text).count();

      if (found === 0) {
        throw new StepFailure(
          `The text "${step.text}" was not found in the visible text of the page. Text that is only in the page title or in an attribute does not count.`,
        );
      }

      return;
    }

    case "expect_url": {
      const current = page.url();

      if (!current.startsWith(step.url)) {
        throw new StepFailure(`The page is at "${current}", expected it to start with "${step.url}".`);
      }

      return;
    }
  }
}

/**
 * `domcontentloaded`, never `networkidle`: a page with long polling or an
 * endless stream of subresources still settles as soon as its document parses.
 */
async function goto(page: Page, url: string, timeoutMs: number): Promise<void> {
  let parsed: URL;

  try {
    parsed = new URL(url);
  } catch {
    throw new StepFailure(`"${url}" is not a valid URL.`);
  }

  if (parsed.protocol !== "http:" && parsed.protocol !== "https:") {
    throw new StepFailure("Only http and https pages can be visited.");
  }

  let response;

  try {
    response = await page.goto(url, { waitUntil: "domcontentloaded", timeout: timeoutMs });
  } catch (error) {
    const message = error instanceof Error ? error.message : String(error);

    if (message.includes("ERR_BLOCKED_BY_CLIENT")) {
      throw new StepFailure(`The URL points to a private address (${parsed.hostname}).`);
    }

    if (message.includes("ERR_NAME_NOT_RESOLVED")) {
      throw new StepFailure(`The host "${parsed.hostname}" does not resolve.`);
    }

    if (/timed out|Timeout/i.test(message)) {
      throw new StepFailure(`Timed out after ${timeoutMs} ms waiting for "${url}" to load.`);
    }

    throw new StepFailure(messageOf(error));
  }

  const status = response?.status() ?? 0;

  if (status >= 400) {
    throw new StepFailure(`The page answered HTTP ${status}.`);
  }
}

/** Runs an action, translating a timeout thrown anywhere into a clear message. */
async function withTimeout(
  action: () => Promise<unknown>,
  timeoutMs: number,
  timeoutMessage: string,
): Promise<void> {
  try {
    await action();
  } catch (error) {
    const message = error instanceof Error ? error.message : String(error);

    if (/timed out|Timeout/i.test(message)) {
      throw new StepFailure(timeoutMessage);
    }

    throw new StepFailure(messageOf(error));
  }
}

/**
 * Replaces the value of every input that was filled with a secret before the
 * page is captured. A detached or vanished element is simply skipped.
 */
export async function maskSecretInputs(page: Page, secrets: readonly string[]): Promise<void> {
  for (const selector of secrets) {
    const locator = page.locator(selector).first();
    const attached = await locator
      .waitFor({ state: "attached", timeout: 500 })
      .then(
        () => true,
        () => false,
      );

    if (!attached) {
      continue;
    }

    await locator
      .evaluate((element, mask) => {
        const input = element as { value?: unknown };

        if (typeof input.value === "string") {
          input.value = mask;
        }
      }, SECRET_MASK)
      .catch(() => {});
  }
}

async function tryScreenshot(page: Page, secrets: readonly string[]): Promise<string | undefined> {
  const capture = (async (): Promise<string | undefined> => {
    try {
      await maskSecretInputs(page, secrets);

      const { width, height } = page.viewportSize() ?? { width: 1280, height: 720 };

      for (const scale of [1, 0.75, 0.5]) {
        const png = await page.screenshot({
          type: "png",
          ...(scale === 1
            ? {}
            : { clip: { x: 0, y: 0, width: Math.round(width * scale), height: Math.round(height * scale) } }),
        });

        if (png.length <= MAX_SCREENSHOT_BYTES) {
          return png.toString("base64");
        }
      }

      // Past the cap even scaled down: dropped, not stored.
      return undefined;
    } catch {
      return undefined;
    }
  })();

  // A page that never settles (a hanging navigation) must not hang the run.
  return Promise.race([capture, delay(SCREENSHOT_BUDGET_MS).then(() => undefined)]);
}

/**
 * Intercepts every request of the context (pages, redirects, subresources,
 * popups included), resolves the host name and refuses non-public addresses.
 * The container's egress firewall is the second, independent layer.
 */
async function installNetGuard(context: BrowserContext): Promise<void> {
  await context.route("**/*", (route) => {
    void guardRoute(route);
  });
}

async function guardRoute(route: Route): Promise<void> {
  const request = route.request();
  let url: URL;

  try {
    url = new URL(request.url());
  } catch {
    await route.abort("blockedbyclient");
    return;
  }

  if (url.protocol !== "http:" && url.protocol !== "https:") {
    await route.abort("blockedbyclient");
    return;
  }

  const host = url.hostname.toLowerCase();

  if (isBlockedHost(host)) {
    await route.abort("blockedbyclient");
    return;
  }

  // A name that is not an IP literal: every address it resolves to must be
  // public. One that does not resolve at all is let through, so the step fails
  // with the browser's own error (and is reported as such) instead of ours.
  if (isIpLiteral(host)) {
    await route.continue();
    return;
  }

  try {
    const records = await lookup(host, { all: true });

    if (records.some((record) => isBlockedAddress(record.address))) {
      await route.abort("blockedbyclient");
      return;
    }
  } catch {
    // Not resolvable here: continue and let the browser fail on its own.
  }

  await route.continue();
}

function isIpLiteral(host: string): boolean {
  return /^\d+\.\d+\.\d+\.\d+$/.test(host) || host.includes(":");
}

function messageOf(error: unknown): string {
  const message = error instanceof Error ? error.message : String(error);

  return message.length > 300 ? `${message.slice(0, 297)}...` : message;
}
