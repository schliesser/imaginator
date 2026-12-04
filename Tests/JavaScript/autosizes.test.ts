import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * PR #25 (feature/jpg-fallback-format) made every rendered image a <picture> with
 * <source type="image/avif|webp" sizes="auto">, even for a single-ratio image that previously
 * rendered as a bare <img sizes="auto">. The autosizes.js polyfill (vendored from Shopify/autosizes)
 * only ever looks at <img> elements, so it silently does nothing for these <source>s: in a browser
 * without native sizes="auto" support (Firefox, pre-126 Chrome, older Safari), the <source>'s "auto"
 * is an invalid sizes value and falls back to the spec default of 100vw, fetching a far larger
 * candidate than the image is actually displayed at.
 *
 * These tests drive the real script (imported for its side effect, like Resources/Private/TypeScript's
 * custom-element tests) with PerformanceObserver/paint-timing and getBoundingClientRect stubbed, since
 * jsdom implements neither.
 */

let firePaint: (() => void) | null = null;

class FakePerformanceObserver {
  static supportedEntryTypes = ['paint'];
  private readonly callback: PerformanceObserverCallback;
  constructor(callback: PerformanceObserverCallback) {
    this.callback = callback;
  }
  observe(): void {
    firePaint = () => {
      this.callback(
        {
          getEntriesByName: (name: string) =>
            name === 'first-contentful-paint' ? [{} as PerformanceEntry] : [],
        } as PerformanceObserverEntryList,
        this as unknown as PerformanceObserver,
      );
    };
  }
  disconnect(): void {}
}

function nextTick(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}

/** A <picture><source sizes="auto">…<img loading="lazy"></picture>, as PictureRenderer emits it. */
function mountPicture({ loading = 'lazy', sourceSizes = 'auto' }: { loading?: string; sourceSizes?: string } = {}) {
  const picture = document.createElement('picture');
  const source = document.createElement('source');
  source.setAttribute('type', 'image/avif');
  source.setAttribute('sizes', sourceSizes);
  source.setAttribute('srcset', 'a-320.avif 320w, a-640.avif 640w, a-1280.avif 1280w');
  const img = document.createElement('img');
  img.setAttribute('loading', loading);
  img.setAttribute('src', 'a-1280.jpg');
  // jsdom does not simulate image loading; a freshly created <img> reports complete=true by
  // default, which would make the polyfill treat it as already loaded. Stub the real initial state.
  Object.defineProperty(img, 'complete', { value: false, configurable: true });
  picture.append(source, img);
  document.body.appendChild(picture);
  return { picture, source, img };
}

describe('autosizes polyfill — <picture><source sizes="auto">', () => {
  beforeEach(async () => {
    document.body.innerHTML = '';
    firePaint = null;
    Object.defineProperty(window.navigator, 'userAgent', {
      value:
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15',
      configurable: true,
    });
    // @ts-expect-error test stub; jsdom has no PerformanceObserver at all
    window.PerformanceObserver = FakePerformanceObserver;
  });

  it('removes the <source> srcset before FCP so no candidate is locked in oversized, then restores it with the measured pixel sizes', async () => {
    const { source, img } = mountPicture();
    const originalSrcset = source.getAttribute('srcset');

    await import('../../Resources/Public/JavaScript/frontend/autosizes.js?case=1');
    await nextTick();

    // Before FCP: the source's srcset must be stashed away, not left live with sizes="auto".
    expect(source.hasAttribute('srcset')).toBe(false);
    expect(source.getAttribute('data-auto-sizes-srcset')).toBe(originalSrcset);

    // <source> has no box of its own; its width comes from the <picture>'s <img>.
    vi.spyOn(img, 'getBoundingClientRect').mockReturnValue({ width: 290 } as DOMRect);

    firePaint?.();
    await nextTick();

    expect(source.getAttribute('sizes')).toBe('290px');
    expect(source.getAttribute('srcset')).toBe(originalSrcset);
    expect(source.hasAttribute('data-auto-sizes-srcset')).toBe(false);
  });

  it('leaves a <source> alone when its picture has no lazy <img> (priority/LCP image)', async () => {
    const { source } = mountPicture({ loading: 'eager', sourceSizes: '100vw' });

    await import('../../Resources/Public/JavaScript/frontend/autosizes.js?case=2');
    await nextTick();
    firePaint?.();
    await nextTick();

    expect(source.getAttribute('sizes')).toBe('100vw');
    expect(source.hasAttribute('srcset')).toBe(true);
  });

  it('still polyfills a bare <img sizes="auto"> with no <picture> wrapper (pre-existing behaviour)', async () => {
    const img = document.createElement('img');
    img.setAttribute('loading', 'lazy');
    img.setAttribute('sizes', 'auto');
    img.setAttribute('srcset', 'b-320.jpg 320w, b-1280.jpg 1280w');
    Object.defineProperty(img, 'complete', { value: false, configurable: true });
    document.body.appendChild(img);
    const originalSrcset = img.getAttribute('srcset');

    await import('../../Resources/Public/JavaScript/frontend/autosizes.js?case=3');
    await nextTick();

    expect(img.hasAttribute('srcset')).toBe(false);

    vi.spyOn(img, 'getBoundingClientRect').mockReturnValue({ width: 150 } as DOMRect);
    firePaint?.();
    await nextTick();

    expect(img.sizes).toBe('150px');
    expect(img.getAttribute('srcset')).toBe(originalSrcset);
  });
});
