// Renders an HTML file to a PDF of the given size (inches), and optionally PNG previews per page.
// Usage: node render.js in.html out.pdf width_in height_in [preview_dir] [preview_selector]
const { chromium } = require('playwright');

(async () => {
  const [html, pdf, w, h, previewDir, selector] = process.argv.slice(2);
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: Math.round(w * 96), height: Math.round(h * 96) } });
  await page.goto('file://' + html);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForLoadState('networkidle');
  await page.pdf({ path: pdf, width: `${w}in`, height: `${h}in`, printBackground: true });
  if (previewDir) {
    const nodes = selector ? await page.$$(selector) : [];
    if (nodes.length) {
      for (let i = 0; i < nodes.length; i++) {
        await nodes[i].screenshot({ path: `${previewDir}/page-${String(i + 1).padStart(3, '0')}.png` });
      }
    } else {
      await page.screenshot({ path: `${previewDir}/cover.png`, fullPage: true });
    }
  }
  await browser.close();
})();
