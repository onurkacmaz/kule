import { afterAll, beforeAll, beforeEach, describe, expect, it } from "vitest";
import http from "node:http";
import type { AddressInfo } from "node:net";
import type { Browser } from "playwright";
import { chromium } from "playwright";

import {
  MAX_STEPS,
  STEP_TYPES,
  maskSecretInputs,
  runSteps,
  type Step,
} from "../src/runSteps.js";

/** HTML fixtures the flow checks run against. */
const PAGES: Record<string, (port: number) => string> = {
  "/": () => `<!doctype html>
<html><body>
  <h1>Main page</h1>
  <input id="user" type="text">
  <input id="secret" type="password">
  <span id="echo"></span>
  <button id="submit" onclick="document.getElementById('confirmed').style.display='block'">Submit</button>
  <p id="confirmed" style="display:none">Order confirmed</p>
  <button id="popup" onclick="window.open('/popup'); return false;">Open popup</button>
  <p id="typed"></p>
  <script>
    document.getElementById('user').addEventListener('keydown', (e) => {
      if (e.key === 'Enter') document.getElementById('typed').textContent = 'Enter received';
    });
  </script>
</body></html>`,
  "/popup": () => `<html><body><h1>Popup page</h1></body></html>`,
  "/welcome": () => `<html><body><h1>Welcome</h1></body></html>`,
  // The document arrives, a subresource never does: `goto` must not wait for it.
  "/never-ends": () =>
    `<html><body><h1>Slow page</h1>
  <script>
    // Long polling: requests that never complete, after the document parsed.
    fetch('/hang'); setInterval(() => fetch('/hang'), 500);
  </script></body></html>`,
  // Random noise barely compresses: a screenshot of this page is past the cap.
  "/noise": () => `<html><body style="margin:0"><canvas id="c" width="1280" height="720"></canvas>
  <script>
    const c = document.getElementById('c').getContext('2d');
    const data = c.createImageData(1280, 720);
    for (let i = 0; i < data.data.length; i += 4) {
      data.data[i] = Math.random() * 256; data.data[i+1] = Math.random() * 256;
      data.data[i+2] = Math.random() * 256; data.data[i+3] = 255;
    }
    c.putImageData(data, 0, 0);
  </script></body></html>`,
};

// A Map, not the object itself, and a function check before the call: a path such as
// /constructor must never reach Object.prototype or call something that is not a page.
const PAGE_BY_PATH = new Map(Object.entries(PAGES));

let server: http.Server;
let port = 0;
let hits = 0;
let browser: Browser;

beforeAll(async () => {
  server = http.createServer((request, response) => {
    hits++;
    const page = PAGE_BY_PATH.get(request.url?.split("?")[0] ?? "");

    if (typeof page === "function") {
      response.writeHead(200, { "Content-Type": "text/html" });
      response.end(page(port));
      return;
    }

    if (request.url === "/hang" || request.url === "/hang-doc") {
      // Never answer: the connection stays open until the test ends.
      return;
    }

    response.writeHead(404);
    response.end("not found");
  });

  await new Promise<void>((resolve) => server.listen(0, "127.0.0.1", resolve));
  port = (server.address() as AddressInfo).port;

  browser = await chromium.launch({ headless: true });
});

afterAll(async () => {
  await browser.close().catch(() => {});
  server.closeAllConnections?.();
  await new Promise<void>((resolve) => server.close(() => resolve()));
});

beforeEach(() => {
  hits = 0;
});

const url = (path: string) => `http://127.0.0.1:${port}${path}`;

/** Every flow in this suite runs against the loopback fixture server. */
const allowPrivate = { allowPrivate: true, browser };

describe("runSteps", () => {
  it("runs a passing flow", async () => {
    const result = await runSteps(
      [
        { type: "goto", name: "Open", url: url("/") },
        { type: "fill", name: "Name", selector: "#user", value: "alice" },
        { type: "click", name: "Submit", selector: "#submit" },
        { type: "wait_for_text", name: "Confirmation", text: "Order confirmed" },
        { type: "expect_text", name: "Still there", text: "Main page" },
        { type: "expect_url", name: "Address", url: url("/") },
      ],
      allowPrivate,
    );

    expect(result.ok).toBe(true);
    expect(result.failedStep).toBeUndefined();
    expect(result.screenshot).toBeUndefined();
    expect(result.totalMs).toBeGreaterThan(0);
    expect(result.steps.map((step) => step.ok)).toEqual([true, true, true, true, true, true]);
    expect(result.steps.every((step) => step.ms >= 0 && !step.error)).toBe(true);
  });

  it("presses keys on an element", async () => {
    const result = await runSteps(
      [
        { type: "goto", name: "Open", url: url("/") },
        { type: "press", name: "Enter", selector: "#user", key: "Enter" },
        { type: "expect_text", name: "Typed", text: "Enter received" },
      ],
      allowPrivate,
    );

    expect(result.ok).toBe(true);
  });

  it("reports the failing step with a screenshot", async () => {
    const result = await runSteps(
      [
        { type: "goto", name: "Open", url: url("/") },
        { type: "expect_text", name: "Missing", text: "Not anywhere on the page" },
        { type: "expect_text", name: "Never reached", text: "Main page" },
      ],
      allowPrivate,
    );

    expect(result.ok).toBe(false);
    expect(result.failedStep).toBe(1);
    expect(result.steps).toHaveLength(2);
    expect(result.steps[1].ok).toBe(false);
    expect(result.steps[1].name).toBe("Missing");
    expect(result.steps[1].error).toContain("Not anywhere on the page");

    // Steps after the failure are not executed.
    expect(result.steps.some((step) => step.name === "Never reached")).toBe(false);

    expect(typeof result.screenshot).toBe("string");
    const png = Buffer.from(result.screenshot ?? "", "base64");
    expect(png.length).toBeGreaterThan(100);
    expect(png.subarray(0, 4)).toEqual(Buffer.from([0x89, 0x50, 0x4e, 0x47])); // PNG magic
  });

  it("keeps secret fill values out of the output", async () => {
    const result = await runSteps(
      [
        { type: "goto", name: "Open", url: url("/") },
        { type: "fill", name: "Password", selector: "#secret", value: "hunter2-secret", secret: true },
        { type: "expect_text", name: "Missing", text: "Not there" },
      ],
      allowPrivate,
    );

    expect(JSON.stringify(result)).not.toContain("hunter2-secret");
  });

  it("masks secret inputs before the screenshot", async () => {
    const page = await browser.newPage();
    await page.goto(url("/"));
    await page.fill("#secret", "hunter2-secret");

    await maskSecretInputs(page, ["#secret"]);

    expect(await page.inputValue("#secret")).not.toContain("hunter2-secret");
    await page.close();
  });

  it("fails a step that targets a private address without requesting it", async () => {
    const result = await runSteps([{ type: "goto", name: "Internal", url: url("/nope") }], { browser });

    expect(result.ok).toBe(false);
    expect(result.failedStep).toBe(0);
    expect(result.steps[0].error).toContain("private address");
    // The guard aborted before the browser could connect to the fixture.
    expect(hits).toBe(0);
  });

  it("does not wait for pages that never settle", async () => {
    const started = Date.now();
    const result = await runSteps([{ type: "goto", name: "Slow", url: url("/never-ends") }], allowPrivate);

    expect(result.ok).toBe(true);
    expect(Date.now() - started).toBeLessThan(10_000);
  });

  it("ignores pages opened in a popup", async () => {
    const result = await runSteps(
      [
        { type: "goto", name: "Open", url: url("/") },
        { type: "click", name: "Popup", selector: "#popup" },
        { type: "expect_text", name: "Still here", text: "Main page" },
      ],
      allowPrivate,
    );

    expect(result.ok).toBe(true);
  });

  it("drops screenshots past the size cap instead of storing them", async () => {
    const result = await runSteps(
      [
        { type: "goto", name: "Open", url: url("/noise") },
        { type: "expect_text", name: "Missing", text: "Not there" },
      ],
      allowPrivate,
    );

    expect(result.ok).toBe(false);
    expect(result.screenshot).toBeUndefined();
  });

  it("fails a step that exceeds the per-step timeout", async () => {
    const result = await runSteps([{ type: "goto", name: "Hanging", url: url("/hang-doc") }], {
      ...allowPrivate,
      stepTimeoutMs: 400,
    });

    expect(result.ok).toBe(false);
    expect(result.failedStep).toBe(0);
    expect(result.steps[0].error).toContain("Timed out");
  });

  it("refuses unknown step types and more steps than allowed", async () => {
    await expect(
      runSteps([{ type: "eval", name: "Nope", code: "process.exit(1)" } as unknown as Step], allowPrivate),
    ).rejects.toThrow(/type/);

    const many: Step[] = Array.from({ length: MAX_STEPS + 1 }, (_, index) => ({
      type: "goto",
      name: `Step ${index + 1}`,
      url: url("/"),
    }));

    await expect(runSteps(many, allowPrivate)).rejects.toThrow(/steps/);
    expect(STEP_TYPES).toEqual([
      "goto",
      "click",
      "fill",
      "press",
      "wait_for_text",
      "expect_text",
      "expect_url",
    ]);
  });
});
