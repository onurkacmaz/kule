import type { Browser } from "playwright";

/** A report is a few hundred kilobytes of HTML at most; anything bigger is refused unread. */
export const MAX_HTML_BYTES = 2 * 1024 * 1024;

const RENDER_TIMEOUT_MS = 15_000;

/**
 * Prints a self-contained HTML document to an A4 PDF.
 *
 * The page gets no network and no JavaScript: every request it would make
 * (an image, a font, a stylesheet) is aborted, so the HTML can never reach
 * another host through the runner, and it renders exactly as sent.
 */
export async function renderPdf(browser: Browser, html: string): Promise<Buffer> {
  const context = await browser.newContext({
    javaScriptEnabled: false,
    offline: true,
    acceptDownloads: false,
    serviceWorkers: "block",
  });

  try {
    await context.route("**/*", (route) => route.abort("blockedbyclient"));

    const page = await context.newPage();
    await page.setContent(html, { waitUntil: "load", timeout: RENDER_TIMEOUT_MS });

    return await page.pdf({
      format: "A4",
      printBackground: true,
      preferCSSPageSize: true,
      margin: { top: "14mm", right: "12mm", bottom: "14mm", left: "12mm" },
    });
  } finally {
    await context.close();
  }
}
