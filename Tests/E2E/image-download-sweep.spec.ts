import { Browser, expect, Page, test } from '@playwright/test';

/**
 * No image is ever downloaded in more than one version (issue #19): for every demo page, every
 * window width and device pixel ratio where the selection can change (breakpoint and DPR band edges, 1x
 * to 4x), a fresh load (new browser context = empty cache) must only download image files that some
 * <img> actually displays, and none twice. Covers preloads, <picture> sources and lazy images alike
 * (the page is scrolled to the bottom so every lazy image loads). Chromium.
 */

const PAGES = ['/', '/priority/single-ratio', '/priority/fixed-xs-sm-md', '/priority/mixed', '/priority/ratio-map'];
// Download behaviour only changes where a DPR band or a scaled-sizes band starts: the band starts
// (1, 1.5, 2.5), a value inside each band (2, 2.625, 3), the cap+0.25 sizes scaling (3.5) and the max.
const DPRS = [1, 1.5, 2, 2.5, 2.625, 3, 3.5, 4];
// ...and where a breakpoint starts: both sides of every edge of the demo set (xs:0, sm:576, md:768,
// lg:992, xl:1200) plus the extremes. In between, only the picked rung changes, never the count.
const WIDTHS = [320, 575, 576, 767, 768, 991, 992, 1199, 1200, 2560];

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
  // Bring every image into view in turn so each lazy one is requested, and wait for it to load.
  // decode() never settles for a lazy image that was not requested, so each wait is bounded.
  const displayed = await page.evaluate(async () => {
    const images = Array.from(document.images);
    for (const img of images) {
      img.scrollIntoView({ block: 'center' });
      await Promise.race([img.decode().catch(() => undefined), new Promise((resolve) => setTimeout(resolve, 10_000))]);
    }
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
