import { createHash, timingSafeEqual } from "node:crypto";
import http from "node:http";
import type { AddressInfo } from "node:net";

import { MAX_HTML_BYTES, renderPdf } from "./renderPdf.js";
import { launchBrowser, MAX_STEPS, MAX_TOTAL_MS, runSteps, type RunResult, type Step } from "./runSteps.js";

/**
 * The browser runner: POST /run (a browser check) and POST /pdf (a report
 * printed to PDF), both called by Laravel's BrowserRunnerClient. Chromium runs here, never inside the Laravel app.
 * The container publishes no port; only the Laravel network reaches it, with
 * the shared bearer token below.
 */

const PORT = Number(process.env.PORT ?? 8085);
const HOST = process.env.HOST ?? "0.0.0.0";
const TOKEN = process.env.BROWSER_RUNNER_TOKEN ?? "";
/** Local development only: lets the runner reach fixture servers on loopback. */
const ALLOW_PRIVATE = process.env.BROWSER_ALLOW_PRIVATE === "1";
/** Steps are small; anything bigger is refused without being read. */
const MAX_BODY_BYTES = 64 * 1024;

let browser: Awaited<ReturnType<typeof launchBrowser>> | undefined;

async function getBrowser() {
  browser ??= await launchBrowser();
  return browser;
}

/** The expected and the given header, compared through their digests: no timing signal at all. */
function authorized(header: string | undefined): boolean {
  if (TOKEN === "") {
    return false;
  }

  const expected = createHash("sha256").update(`Bearer ${TOKEN}`, "utf8").digest();
  const given = createHash("sha256").update((header ?? "").trim(), "utf8").digest();

  return timingSafeEqual(expected, given);
}

function send(response: http.ServerResponse, status: number, body: unknown): void {
  const payload = JSON.stringify(body);

  response.writeHead(status, {
    "Content-Type": "application/json",
    "Content-Length": Buffer.byteLength(payload),
  });
  response.end(payload);
}

function readBody(request: http.IncomingMessage, limit = MAX_BODY_BYTES): Promise<string> {
  return new Promise((resolve, reject) => {
    let size = 0;
    const chunks: Buffer[] = [];

    request.on("data", (chunk: Buffer) => {
      size += chunk.length;

      if (size > limit) {
        reject(new Error("The request body is too large."));
        request.destroy();
        return;
      }

      chunks.push(chunk);
    });
    request.on("end", () => resolve(Buffer.concat(chunks).toString("utf8")));
    request.on("error", reject);
  });
}

const server = http.createServer((request, response) => {
  void (async () => {
    try {
      if (request.method === "GET" && request.url === "/healthz") {
        response.writeHead(200, { "Content-Type": "text/plain" });
        response.end("ok");
        return;
      }

      if (request.method !== "POST" || (request.url !== "/run" && request.url !== "/pdf")) {
        send(response, 404, { error: "Not found." });
        return;
      }

      if (!authorized(request.headers.authorization)) {
        send(response, 401, { error: "Unauthorized." });
        return;
      }

      if (request.url === "/pdf") {
        await handlePdf(request, response);
        return;
      }

      let payload: { steps?: unknown; timeoutMs?: unknown };

      try {
        payload = JSON.parse((await readBody(request)) || "{}") as typeof payload;
      } catch {
        send(response, 400, { error: "The request body is not valid JSON." });
        return;
      }

      const steps = payload.steps;
      const timeoutMs =
        typeof payload.timeoutMs === "number" && Number.isInteger(payload.timeoutMs)
          ? Math.min(payload.timeoutMs, MAX_TOTAL_MS)
          : MAX_TOTAL_MS;

      if (!Array.isArray(steps) || steps.length === 0 || steps.length > MAX_STEPS) {
        send(response, 400, { error: `Steps must be a list of at most ${MAX_STEPS} steps.` });
        return;
      }

      // Only the run's outcome is answered: step values (secrets included)
      // never appear in a response, a log line or an error.
      const result: RunResult = await runSteps(steps as Step[], {
        timeoutMs,
        allowPrivate: ALLOW_PRIVATE,
        browser: await getBrowser(),
      });

      send(response, 200, result);
    } catch (error) {
      send(response, 500, { error: "The check could not be run." });
      console.error(`Run failed: ${error instanceof Error ? error.message : String(error)}`);
    }
  })();
});

async function handlePdf(request: http.IncomingMessage, response: http.ServerResponse): Promise<void> {
  let payload: { html?: unknown };

  try {
    payload = JSON.parse((await readBody(request, MAX_HTML_BYTES)) || "{}") as typeof payload;
  } catch {
    send(response, 400, { error: "The request body is not valid JSON or is too large." });
    return;
  }

  if (typeof payload.html !== "string" || payload.html.trim() === "") {
    send(response, 400, { error: "The html field must be a non-empty string." });
    return;
  }

  try {
    const pdf = await renderPdf(await getBrowser(), payload.html);

    response.writeHead(200, { "Content-Type": "application/pdf", "Content-Length": pdf.length });
    response.end(pdf);
  } catch (error) {
    send(response, 500, { error: "The PDF could not be rendered." });
    console.error(`PDF failed: ${error instanceof Error ? error.message : String(error)}`);
  }
}

server.listen(PORT, HOST, () => {
  console.log(`Browser runner listening on ${HOST}:${PORT}`);
});

async function shutdown(): Promise<void> {
  server.close();
  server.closeAllConnections?.();
  await browser?.close().catch(() => {});
  process.exit(0);
}

process.on("SIGTERM", () => void shutdown());
process.on("SIGINT", () => void shutdown());

export { server, getBrowser };
