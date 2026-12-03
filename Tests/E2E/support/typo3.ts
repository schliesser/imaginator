import { execSync } from 'node:child_process';
import { request } from '@playwright/test';

/**
 * Run a TYPO3 CLI command against the instance under test. The prefix comes from
 * IMAGINATOR_TYPO3_CLI (CI: `.Build/bin/typo3`); locally it defaults to the DDEV container.
 * Throws when the command exits non-zero.
 */
export function typo3Cli(args: string): string {
  const cli = process.env.IMAGINATOR_TYPO3_CLI ?? 'ddev exec .Build/bin/typo3';
  return execSync(`${cli} ${args}`, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

const DPR_CAP_SETTING = 'EXTENSIONS/imaginator/dprCap';
const DEFAULT_DPR_CAP = 3;

/** The current dprCap from settings.php, or null when it is not set. */
export function readDprCap(): string | null {
  try {
    return typo3Cli(`configuration:show ${DPR_CAP_SETTING}`).replace(/^'|'$/g, '');
  } catch {
    return null;
  }
}

/**
 * Set (or with null: remove) dprCap and wait until the web server renders with it. The CLI rewrites
 * settings.php, but PHP-FPM's opcache keeps serving the old file for up to `revalidate_freq` seconds,
 * so a page rendered right after the flush could still use — and page-cache — the old cap. Poll a
 * priority page until its `sizes` carries the new cap's first scaled band (cap + 0.25 dppx), flushing
 * before every probe so no stale render survives.
 */
export async function applyDprCap(value: string | null, timeoutMs = 15_000): Promise<void> {
  typo3Cli(value === null ? `configuration:remove ${DPR_CAP_SETTING} --force` : `configuration:set ${DPR_CAP_SETTING} ${value}`);
  const marker = `(min-resolution:${Number(value ?? DEFAULT_DPR_CAP) + 0.25}dppx)`;
  const http = await request.newContext({
    baseURL: process.env.IMAGINATOR_BASE_URL ?? 'https://imaginator.ddev.site',
    ignoreHTTPSErrors: true,
  });
  try {
    for (const deadline = Date.now() + timeoutMs; ; ) {
      typo3Cli('cache:flush');
      if ((await (await http.get('/priority/single-ratio')).text()).includes(marker)) {
        break;
      }
      if (Date.now() > deadline) {
        throw new Error(`dprCap ${value ?? 'default'} not active after ${timeoutMs} ms (no ${marker} in the page)`);
      }
      await new Promise((resolve) => setTimeout(resolve, 500));
    }
  } finally {
    await http.dispose();
  }
  typo3Cli('cache:flush');
}
