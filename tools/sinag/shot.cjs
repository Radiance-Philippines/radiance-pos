// A full-page picture of a local HTML file (tools/sinag/sheet.php's), on the build server:
//   CHROME=<chrome> node tools/sinag/shot.cjs <playwright-core dir> <page.html> <out.png> [width]
const { chromium } = require(require('path').resolve(process.argv[2]));
(async () => {
  const [, , , file, out, width = '1200'] = process.argv;
  const browser = await chromium.launch({ executablePath: process.env.CHROME, args: ['--allow-file-access-from-files'] });
  const page = await browser.newPage({ viewport: { width: Number(width), height: 600 }, deviceScaleFactor: 1 });
  await page.goto('file://' + require('path').resolve(file), { waitUntil: 'load' });
  await page.evaluate(() => Promise.all([...document.images].map((i) => i.decode().catch(() => {}))));
  await page.screenshot({ path: out, fullPage: true });
  await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
