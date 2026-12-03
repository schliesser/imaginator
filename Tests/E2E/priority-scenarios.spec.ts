import { test } from '@playwright/test';
import { heroState, servedSize, trackImageRequests } from './support/hero';
import { assertPriorityLoad, expectedTier, SCENARIOS } from './support/scenarios';

/**
 * Priority (LCP) image loading across scenario pages and devices (issue #19). Chromium-only: the
 * checks use PerformanceObserver (LCP, layout-shift) and CDP request priorities. Runs at the default
 * dprCap (3); priority-dpr-cap.spec.ts covers cap 2.
 *
 * Needs the seeded demo instance (`ddev demo`). Must pass on a cold and on a warm processed-file
 * cache, and with the imgproxy processor.
 */

const DEFAULT_DPR_CAP = 3;

const VIEWPORTS = [
  { width: 412, height: 915 }, // phone (xs)
  { width: 744, height: 1133 }, // small tablet (sm)
  { width: 1350, height: 900 }, // desktop (xl)
];
const DPRS = [1, 2, 2.625, 3];

const devices: { key: string; width: number; height: number; dpr: number }[] = [];
for (const { key } of SCENARIOS) {
  for (const viewport of VIEWPORTS) {
    for (const dpr of DPRS) {
      devices.push({ key, ...viewport, dpr });
    }
  }
}
// Edges: exactly on a breakpoint (768 -> md tier) and exactly on a DPR band boundary (1.5 -> 2x band).
devices.push({ key: 'fixed-xs-sm-md', width: 768, height: 1024, dpr: 2 });
devices.push({ key: 'fixed-xs-sm-md', width: 412, height: 915, dpr: 1.5 });

for (const device of devices) {
  test.describe(`${device.key} at ${device.width}x${device.height} @${device.dpr}x`, () => {
    test.use({ viewport: { width: device.width, height: device.height }, deviceScaleFactor: device.dpr });

    test('loads the priority hero once, as LCP, at the right size', async ({ page }) => {
      const requests = await trackImageRequests(page);
      await page.goto(`/priority/${device.key}`);
      const hero = page.locator('.priority-hero img');

      const state = await heroState(hero);
      const served = await servedSize(hero);

      assertPriorityLoad(state, requests, served, expectedTier(device.key, device.width), DEFAULT_DPR_CAP);
    });
  });
}
