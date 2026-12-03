import { test } from '@playwright/test';
import { heroState, servedSize, trackImageRequests } from './support/hero';
import { assertPriorityLoad, expectedTier } from './support/scenarios';
import { applyDprCap, readDprCap } from './support/typo3';

/**
 * dprCap = 2 (issue #19 B): on 2.625x/3x screens a priority hero must serve the 2x height *and*
 * pick its width as if at 2x (resolution-scaled sizes), while preload/LCP/CLS stay correct.
 *
 * dprCap is instance-wide, so this group switches it through the TYPO3 CLI and flushes caches, and
 * always restores the previous value afterwards — also when a test fails. Each switch waits until the
 * web server actually renders with the new value (PHP-FPM opcache lag). Serial: nothing else may
 * render pages while the setting is switched (playwright.config.ts runs one worker).
 */

const CAP = 2;
const KEY = 'fixed-xs-sm-md';
let previous: string | null = null;

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  previous = readDprCap();
  await applyDprCap(String(CAP));
});

// Always restore — also when a test failed — and wait until the server renders with the restored
// value, so the next spec never page-caches a cap-2 render.
test.afterAll(async () => {
  await applyDprCap(previous);
});

for (const device of [
  { width: 412, height: 915, dpr: 2.625 },
  { width: 412, height: 915, dpr: 3 },
  { width: 1350, height: 900, dpr: 3 },
]) {
  test.describe(`${KEY} with dprCap ${CAP} at ${device.width}x${device.height} @${device.dpr}x`, () => {
    test.use({ viewport: { width: device.width, height: device.height }, deviceScaleFactor: device.dpr });

    test('serves the capped height and width', async ({ page }) => {
      const requests = await trackImageRequests(page);
      await page.goto(`/priority/${KEY}`);
      const hero = page.locator('.priority-hero img');

      assertPriorityLoad(await heroState(hero), requests, await servedSize(hero), expectedTier(KEY, device.width), CAP);
    });
  });
}
