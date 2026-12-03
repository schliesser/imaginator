import { Locator, Page } from '@playwright/test';

/**
 * Shared helpers for the frontend e2e specs. Everything that reads image state runs *inside* the
 * page, so it sees exactly what the browser selected — independent of the processor (signed
 * /_imaginator/ URL, warm static _processed_/ URL, imgproxy rs:fill URL).
 */

export interface Size {
  w: number;
  h: number;
}

export interface Candidate {
  url: string;
  w: number;
}

export interface HeroState {
  /** Absolute URL of the file the <img> displays. */
  currentSrc: string;
  /** Every candidate URL of the hero: all srcsets in its <picture>/<img> plus every preload imagesrcset. */
  candidates: string[];
  /** Preload links whose media matches this device (no media = matches). Exactly one is expected. */
  matchingPreloads: { media: string; candidates: string[] }[];
  /** Candidates of the <source>/<img> the browser selects (first matching source, else the img). */
  selected: Candidate[];
  /** Slot width in CSS px the selected element's `sizes` resolves to on this device. */
  slotWidth: number;
  viewport: number;
  dpr: number;
  /** Last buffered largest-contentful-paint entry, or null if none. */
  lcp: { isHero: boolean; url: string } | null;
  /** Cumulative layout shift (buffered layout-shift entries without recent input). */
  cls: number;
}

export interface ImageRequests {
  /** Initial (non-redirect) image request URLs, in order. */
  urls: string[];
  /** CDP initialPriority per request URL (Low, Medium, High, VeryHigh). */
  priorities: Map<string, string>;
}

/**
 * The real pixel size of the displayed file: loads currentSrc into a fresh Image (no srcset, so no
 * density correction) and reads its natural size. Works for every URL shape, unlike URL parsing.
 */
export async function servedSize(img: Locator): Promise<Size> {
  return img.evaluate(async (el: HTMLImageElement) => {
    await el.decode().catch(() => undefined);
    const probe = new Image();
    probe.src = el.currentSrc || el.src;
    await probe.decode();
    return { w: probe.naturalWidth, h: probe.naturalHeight };
  });
}

/** Start recording image requests and their CDP priorities. Call before page.goto(). */
export async function trackImageRequests(page: Page): Promise<ImageRequests> {
  const tracked: ImageRequests = { urls: [], priorities: new Map() };
  page.on('request', (request) => {
    if (request.resourceType() === 'image' && request.redirectedFrom() === null) {
      tracked.urls.push(request.url());
    }
  });
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Network.enable');
  cdp.on('Network.requestWillBeSent', (event) => {
    if (!event.redirectResponse && !tracked.priorities.has(event.request.url)) {
      tracked.priorities.set(event.request.url, event.request.initialPriority);
    }
  });
  return tracked;
}

/** Read the hero's selection, preload matching and Core Web Vitals from inside the page. */
export async function heroState(img: Locator, settleMs = 500): Promise<HeroState> {
  return img.evaluate(async (el: HTMLImageElement, settle: number) => {
    await el.decode().catch(() => undefined);

    const abs = (u: string) => new URL(u, location.href).href;
    const parseSrcset = (srcset: string | null) =>
      (srcset ?? '')
        .split(',')
        .map((s) => s.trim())
        .filter((s) => s !== '')
        .map((s) => {
          const [url, descriptor] = s.split(/\s+/);
          return { url: abs(url), w: parseInt(descriptor ?? '0', 10) };
        });
    const matches = (media: string | null) => !media || window.matchMedia(media).matches;

    const picture = el.closest('picture');
    const sources = picture ? Array.from(picture.querySelectorAll('source')) : [];
    const selectedEl: HTMLSourceElement | HTMLImageElement = sources.find((s) => matches(s.media)) ?? el;

    const preloads = Array.from(document.querySelectorAll<HTMLLinkElement>('link[rel="preload"][as="image"]'));
    const candidates = new Set<string>();
    [...sources, el].forEach((s) => parseSrcset(s.getAttribute('srcset')).forEach((c) => candidates.add(c.url)));
    preloads.forEach((l) => parseSrcset(l.getAttribute('imagesrcset')).forEach((c) => candidates.add(c.url)));

    // `sizes` entries are "(condition) <length>" or a bare trailing length; first match wins.
    let slotWidth = el.clientWidth;
    for (const entry of (selectedEl.getAttribute('sizes') ?? '').split(',').map((s) => s.trim())) {
      const m = entry.match(/^(.*?)\s*(\d+(?:\.\d+)?)vw$/);
      if (m && matches(m[1] || null)) {
        slotWidth = (parseFloat(m[2]) / 100) * window.innerWidth;
        break;
      }
    }

    const buffered = async (type: string): Promise<PerformanceEntry[]> => {
      const entries: PerformanceEntry[] = [];
      const observer = new PerformanceObserver((list) => entries.push(...list.getEntries()));
      observer.observe({ type, buffered: true });
      await new Promise((resolve) => setTimeout(resolve, settle));
      observer.disconnect();
      return entries;
    };
    const lcpEntries = (await buffered('largest-contentful-paint')) as (PerformanceEntry & {
      element: Element | null;
      url: string;
    })[];
    const shifts = (await buffered('layout-shift')) as (PerformanceEntry & { value: number; hadRecentInput: boolean })[];
    const lcp = lcpEntries.at(-1);

    return {
      currentSrc: el.currentSrc,
      candidates: Array.from(candidates),
      matchingPreloads: preloads
        .filter((l) => matches(l.media))
        .map((l) => ({ media: l.media, candidates: parseSrcset(l.getAttribute('imagesrcset')).map((c) => c.url) })),
      selected: parseSrcset(selectedEl.getAttribute('srcset')),
      slotWidth,
      viewport: window.innerWidth,
      dpr: window.devicePixelRatio,
      lcp: lcp ? { isHero: lcp.element === el, url: lcp.url } : null,
      cls: shifts.filter((s) => !s.hadRecentInput).reduce((sum, s) => sum + s.value, 0),
    };
  }, settleMs);
}
