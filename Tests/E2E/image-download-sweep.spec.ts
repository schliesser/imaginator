import { Browser, expect, Page, test } from '@playwright/test';

/**
 * No image is ever downloaded in more than one version (issue #19): for every demo page, a dense set
 * of window widths (every breakpoint edge plus common device widths) and device pixel ratios from 1
 * to 4, a fresh load (new browser context = empty cache) must only download image files that some
 * <img> actually displays, and none twice. Covers preloads, <picture> sources and lazy images alike
 * (the page is scrolled to the bottom so every lazy image loads). Chromium.
 */

const PAGES = ['/', '/priority/single-ratio', '/priority/fixed-xs-sm-md', '/priority/mixed', '/priority/ratio-map'];
const DPRS = [1, 1.25, 1.5, 1.75, 2, 2.25, 2.5, 2.625, 2.75, 3, 3.5, 4];
// Breakpoint edges of the demo set (xs:0, sm:576, md:768, lg:992, xl:1200) on both sides, plus
// common device widths from small phones to 1440p desktops.
const WIDTHS = [
  320, 360, 390, 412, 480, 575, 576, 640, 744, 767, 768, 820, 991, 992, 1024, 1199, 1200, 1280, 1366, 1440, 1600, 1920,
  2560,
];

interface Waste {
  width: number;
  /** Downloaded image URLs no <img> displays. */
  undisplayed: string[];
  /** Image URLs requested more than once. */
  duplicates: string[];
}

async function loadAndCheck(browser: Browser, path: string, width: number, dpr: number): Promise<Waste> {
  const context = await browser.newContext({ viewport: { width, height: 900 }, deviceScaleFactor: dpr, ignoreHTTPSErrors: true });
  const page: Page = await context.newPage();
  const urls: string[] = [];
  page.on('request', (r) => {
    if (r.resourceType() === 'image' && r.redirectedFrom() === null && !r.url().startsWith('data:')) {
      urls.push(r.url());
    }
  });
  await page.goto(path, { waitUntil: 'load' });
  // Scroll through the page so every lazy image is requested, then wait for all of them.
  const displayed = await page.evaluate(async () => {
    for (let y = 0; y < document.body.scrollHeight; y += window.innerHeight / 2) {
      window.scrollTo(0, y);
      await new Promise((resolve) => setTimeout(resolve, 30));
    }
    const images = Array.from(document.images);
    await Promise.all(images.map((img) => img.decode().catch(() => undefined)));
    return images.map((img) => img.currentSrc).filter((src) => src !== '');
  });
  await context.close();

  const shown = new Set(displayed);
  const seen = new Map<string, number>();
  urls.forEach((u) => seen.set(u, (seen.get(u) ?? 0) + 1));
  return {
    width,
    undisplayed: [...seen.keys()].filter((u) => !shown.has(u)),
    duplicates: [...seen.entries()].filter(([, n]) => n > 1).map(([u]) => u),
  };
}

for (const path of PAGES) {
  for (const dpr of DPRS) {
    test(`${path} @${dpr}x: no image downloaded in a second version at any width`, async ({ browser }) => {
      test.setTimeout(5 * 60_000);
      const waste: Waste[] = [];
      for (const width of WIDTHS) {
        const result = await loadAndCheck(browser, path, width, dpr);
        if (result.undisplayed.length > 0 || result.duplicates.length > 0) {
          waste.push(result);
        }
      }
      expect(waste, 'widths with downloads no <img> displays, or duplicate downloads').toEqual([]);
    });
  }
}
