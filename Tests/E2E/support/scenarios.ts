import { expect } from '@playwright/test';
import { HeroState, ImageRequests, Size } from './hero';

/**
 * The priority scenario pages seeded by Build/Scripts/setup-demo-instance.sh (/priority/<key>),
 * rendered by Resources/Private/Demo/Templates/Priority.html. Tiers mirror each page's aspectRatio
 * argument against the demo breakpoints (xs:0, sm:576, md:768, lg:992, xl:1200), largest first.
 */

export type Tier = { kind: 'fixed'; px: number } | { kind: 'ratio'; w: number; h: number };

export interface Scenario {
  key: string;
  tiers: { minWidth: number; tier: Tier }[];
}

const fixed = (px: number): Tier => ({ kind: 'fixed', px });
const ratio = (w: number, h: number): Tier => ({ kind: 'ratio', w, h });

export const SCENARIOS: Scenario[] = [
  { key: 'single-ratio', tiers: [{ minWidth: 0, tier: ratio(16, 9) }] },
  {
    key: 'fixed-xs-sm-md',
    tiers: [
      { minWidth: 768, tier: fixed(420) },
      { minWidth: 576, tier: fixed(480) },
      { minWidth: 0, tier: fixed(640) },
    ],
  },
  {
    key: 'mixed',
    tiers: [
      { minWidth: 992, tier: fixed(520) },
      { minWidth: 0, tier: ratio(4, 3) },
    ],
  },
  {
    key: 'ratio-map',
    tiers: [
      { minWidth: 992, tier: ratio(16, 9) },
      { minWidth: 768, tier: ratio(4, 3) },
      { minWidth: 0, tier: ratio(1, 1) },
    ],
  },
];

/** demo hero.jpg is 3000x2000: fixed heights never exceed the source height. */
export const SOURCE_HEIGHT = 2000;

export function expectedTier(key: string, viewport: number): Tier {
  const scenario = SCENARIOS.find((s) => s.key === key);
  if (!scenario) {
    throw new Error(`Unknown priority scenario "${key}"`);
  }
  return scenario.tiers.find((t) => viewport >= t.minWidth)!.tier;
}

/** The DPR band a fixed-height tier serves: <1.5 -> 1x, <2.5 -> 2x, else 3x; never above the cap. */
export function dprStep(dpr: number, cap: number): number {
  return Math.min(cap, dpr < 1.5 ? 1 : dpr < 2.5 ? 2 : 3);
}

/**
 * Everything a correctly loaded priority hero must satisfy on one device. Deterministic pass/fail
 * (no timing thresholds): one preload match, one download, LCP, zero CLS, high priority, right size.
 */
export function assertPriorityLoad(state: HeroState, requests: ImageRequests, served: Size, tier: Tier, cap: number): void {
  // A: preload media are mutually exclusive, and the one that matches carries the displayed file.
  expect(state.matchingPreloads.map((p) => p.media), 'exactly one preload matches this device').toHaveLength(1);
  expect(state.matchingPreloads[0].candidates, 'the matching preload contains the displayed file').toContain(state.currentSrc);

  // No wasted bytes: the hero is fetched exactly once (a 302 redirect chain counts once).
  const heroRequests = requests.urls.filter((u) => state.candidates.includes(u));
  expect(heroRequests, 'hero downloaded exactly once').toHaveLength(1);

  // Core Web Vitals, structurally.
  expect(state.lcp?.isHero, 'LCP element is the hero').toBe(true);
  expect(state.lcp?.url, 'LCP resource is the displayed file').toBe(state.currentSrc);
  expect(state.cls, 'no layout shift').toBe(0);
  expect(['High', 'VeryHigh'], 'hero request priority').toContain(requests.priorities.get(heroRequests[0]));

  // Height: pinned per DPR band for fixed tiers, the tier ratio otherwise.
  if (tier.kind === 'fixed') {
    expect(served.h, 'fixed-height tier serves px x DPR step').toBe(Math.min(SOURCE_HEIGHT, tier.px * dprStep(state.dpr, cap)));
  } else {
    expect(Math.abs(served.h / served.w - tier.h / tier.w), 'ratio tier keeps its ratio').toBeLessThan(0.02);
  }

  // B: width is picked at the real density up to the cap, and scaled to ~the cap above it.
  const effectiveDpr = (state.slotWidth * state.dpr) / state.viewport;
  if (state.dpr < cap + 0.25) {
    expect(effectiveDpr, 'no sizes scaling at or below the cap').toBeCloseTo(state.dpr, 2);
  } else {
    expect(effectiveDpr, 'sizes scaling holds the density at the cap').toBeGreaterThanOrEqual(cap - 0.01);
    expect(effectiveDpr, 'sizes scaling holds the density at the cap').toBeLessThanOrEqual(cap * 1.25);
  }

  // Sharp enough: at least the needed width, unless the selected tier has nothing wider.
  const widest = Math.max(...state.selected.map((c) => c.w));
  expect(served.w, 'served width covers slot x DPR').toBeGreaterThanOrEqual(Math.min(Math.floor(state.slotWidth * state.dpr), widest));
}
