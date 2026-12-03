import { defineConfig, devices } from '@playwright/test';

/**
 * End-to-end tests. They drive a *running* TYPO3 instance (the demo built by
 * Build/Scripts/setup-demo-instance.sh), so they are a separate suite from the fast jsdom Vitest tests.
 *
 * Configure via env: IMAGINATOR_BASE_URL, IMAGINATOR_BE_USER, IMAGINATOR_BE_PASS,
 * IMAGINATOR_TYPO3_CLI (priority-dpr-cap), IMAGINATOR_BACKEND=0 (no backend login available: skips the
 * backend spec), PLAYWRIGHT_CHANNEL, PLAYWRIGHT_WORKERS.
 *
 * Projects run in this order (dependencies), because priority-dpr-cap switches the instance-wide
 * dprCap setting and nothing else may render pages meanwhile, and the backend editor spec times out
 * while other workers keep PHP busy processing cold images:
 *   chromium (read-only frontend specs, in parallel) → chromium-serial (dprCap switch + backend, alone,
 *     one at a time) → chromium-sweep + webkit (read-only, in parallel).
 * A failing project skips the projects that depend on it. Dependencies always run in full: a file
 * filter on the command line does not narrow them, so select projects instead (--project).
 */
const backend = process.env.IMAGINATOR_BACKEND !== '0';
const chrome = { ...devices['Desktop Chrome'], channel: process.env.PLAYWRIGHT_CHANNEL ?? 'chrome' };

export default defineConfig({
  testDir: './Tests/E2E',
  workers: Number(process.env.PLAYWRIGHT_WORKERS ?? 4),
  retries: 0,
  timeout: 60_000,
  use: {
    baseURL: process.env.IMAGINATOR_BASE_URL ?? 'https://imaginator.ddev.site',
    ignoreHTTPSErrors: true,
    trace: 'retain-on-failure',
  },
  projects: [
    {
      // Use the system Chrome (set PLAYWRIGHT_CHANNEL=chromium to use a bundled browser instead).
      name: 'chromium',
      fullyParallel: true,
      testIgnore: [
        /sizes-auto-polyfill\.spec\.ts/,
        /priority-dpr-cap\.spec\.ts/,
        /aspect-ratios\.spec\.ts/,
        /image-download-sweep\.spec\.ts/,
      ],
      use: chrome,
    },
    {
      // Runs alone, after every read-only chromium spec: priority-dpr-cap switches dprCap through the
      // TYPO3 CLI; aspect-ratios drives the backend editor, which needs an idle PHP pool.
      name: 'chromium-serial',
      testMatch: [/priority-dpr-cap\.spec\.ts/, ...(backend ? [/aspect-ratios\.spec\.ts/] : [])],
      workers: 1,
      dependencies: ['chromium'],
      use: chrome,
    },
    {
      // Every page x width x DPR download check. Processor-agnostic (the markup is identical), so
      // CI runs it in the local-processor job only.
      name: 'chromium-sweep',
      fullyParallel: true,
      testMatch: /image-download-sweep\.spec\.ts/,
      dependencies: ['chromium-serial'],
      use: chrome,
    },
    {
      // WebKit has no native sizes="auto" yet (Safari/iOS), so it exercises the autosizes polyfill.
      // The sizes="auto" polyfill spec is WebKit-only (Chrome has native support, nothing to assert).
      name: 'webkit',
      testMatch: /sizes-auto-polyfill\.spec\.ts/,
      dependencies: ['chromium-serial'],
      use: { ...devices['Desktop Safari'] },
    },
  ],
});
