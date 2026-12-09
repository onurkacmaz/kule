import { afterAll, beforeAll, describe, expect, it } from "vitest";
import http from "node:http";
import type { AddressInfo } from "node:net";
import type { Browser } from "playwright";
import { chromium } from "playwright";

import { renderPdf } from "../src/renderPdf.js";

let browser: Browser;
let server: http.Server;
let port: number;
const requests: string[] = [];

beforeAll(async () => {
  browser = await chromium.launch({ headless: true });
  server = http.createServer((request, response) => {
    requests.push(request.url ?? "");
    response.end("x");
  });
  await new Promise<void>((resolve) => server.listen(0, "127.0.0.1", resolve));
  port = (server.address() as AddressInfo).port;
});

afterAll(async () => {
  await browser.close();
  await new Promise<void>((resolve) => server.close(() => resolve()));
});

describe("renderPdf", () => {
  it("prints the html to a pdf", async () => {
    const pdf = await renderPdf(browser, "<!doctype html><h1>Uptime report</h1><svg width='10' height='10'></svg>");

    expect(pdf.subarray(0, 5).toString("latin1")).toBe("%PDF-");
  });

  it("loads nothing the html references and runs no script", async () => {
    const html = `<!doctype html>
      <link rel="stylesheet" href="http://127.0.0.1:${port}/style.css">
      <img src="http://127.0.0.1:${port}/pixel.png">
      <script>fetch("http://127.0.0.1:${port}/script")</script>
      <p>Report</p>`;

    const pdf = await renderPdf(browser, html);

    expect(pdf.length).toBeGreaterThan(0);
    expect(requests).toEqual([]);
  });
});
