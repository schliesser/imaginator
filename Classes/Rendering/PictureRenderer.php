<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Rendering;

use Schliesser\Imaginator\Dto\AspectRatio;
use Schliesser\Imaginator\Dto\BreakpointRatio;
use Schliesser\Imaginator\Dto\ImageRenderRequest;
use Schliesser\Imaginator\Dto\ImageVariant;
use Schliesser\Imaginator\Imaging\ImageProcessorInterface;
use Schliesser\Imaginator\Ladder\LadderFactory;
use Schliesser\Imaginator\Ladder\Rung;

/**
 * Builds the responsive markup. Processor-agnostic: the same HTML is emitted regardless of who
 * produces the pixels — it only asks the processor for each candidate URL. Every image renders as
 * a `<picture>`: one `<source type="image/{avif|webp}">` per breakpoint (width ladder +
 * sizes="auto") plus a trailing `<img>` that is a single, non-laddered JPEG fallback, so a browser
 * that supports neither the modern format nor `<picture>`/`<source type>` negotiation still gets a
 * working image without multiplying materialized variants for a rarely-hit code path. width/height
 * come from the largest rung so there is zero CLS. Priority images drop lazy-loading for
 * fetchpriority + an explicit sizes.
 */
final readonly class PictureRenderer
{
    /** Highest density the DPR-capped `sizes` bands cover; denser screens reuse the last band. */
    private const MAX_SCALED_DPR = 4;

    /**
     * The `<img>` fallback format: decodable by every browser ever shipped, regardless of which
     * modern format the `<source>`s above use. Not a `Settings::format` choice — always JPEG, and
     * always a single (largest) size rather than a width ladder (see {@see renderImg()}).
     */
    private const FALLBACK_FORMAT = 'jpg';

    public function __construct(private LadderFactory $ladderFactory) {}

    /**
     * `<link rel="preload">` tags for the `<head>` so a priority/LCP image is discoverable before
     * the body is parsed. Returns an empty list for non-priority images.
     *
     * Unlike `<source>`s (first match wins) every preload whose media matches is fetched, so each
     * link's media is the tier's *exclusive* range — viewport bounded above by the next breakpoint,
     * resolution bounded above by the next DPR band — and exactly one link matches any device.
     *
     * @return string[]
     */
    public function preloadLinks(ImageRenderRequest $request, ImageProcessorInterface $processor): array
    {
        if (!$request->priority) {
            return [];
        }
        $links = [];
        foreach ($request->breakpoints as $breakpoint) {
            $rungs = $this->rungs($breakpoint, $request);
            $attrs = [
                'rel' => 'preload',
                'as' => 'image',
                'imagesrcset' => $this->srcset($request, $rungs, $processor, $request->format, $request->quality),
                'imagesizes' => $this->sizes($request, $breakpoint),
                'type' => 'image/' . $request->format,
                'fetchpriority' => 'high',
            ];
            $media = $this->preloadMedia($breakpoint);
            if ($media !== null) {
                $attrs['media'] = htmlspecialchars($media, ENT_QUOTES);
            }
            $links[] = '<link' . $this->attrs($attrs) . '>';
        }

        return $links;
    }

    /**
     * Mutually exclusive media for a tier's preload: `[min-width] [max-width] [min-res] [max-res]`.
     * Upper bounds use the `.98px` / `.49dppx` form (range syntax is unsupported in older Safari).
     * Null when the tier is unbounded (a single-tier image).
     */
    private function preloadMedia(BreakpointRatio $breakpoint): ?string
    {
        $clauses = [];
        if ($breakpoint->minWidth > 0) {
            $clauses[] = '(min-width:' . $breakpoint->minWidth . 'px)';
        }
        if ($breakpoint->maxWidth !== null) {
            $clauses[] = '(max-width:' . ($breakpoint->maxWidth - 1) . '.98px)';
        }
        if ($breakpoint->dpr > 1) {
            $clauses[] = '(min-resolution:' . ($breakpoint->dpr - 1) . '.5dppx)';
        }
        if ($breakpoint->maxDpr > 0) {
            $clauses[] = '(max-resolution:' . $breakpoint->maxDpr . '.49dppx)';
        }

        return $clauses === [] ? null : implode(' and ', $clauses);
    }

    /**
     * Render an excluded file (vector/animated formats) as a plain `<img>` pointing straight at the
     * original. Keeps the same priority semantics as the processed path (fetchpriority/high vs loading/lazy).
     */
    public function renderPassthrough(string $src, string $alt, ?string $class, bool $priority, ?string $title = null): string
    {
        $attrs = [
            'src' => htmlspecialchars($src, ENT_QUOTES),
            'alt' => htmlspecialchars($alt, ENT_QUOTES),
        ];
        if ($class !== null && $class !== '') {
            $attrs['class'] = htmlspecialchars($class, ENT_QUOTES);
        }
        if ($title !== null && $title !== '') {
            $attrs['title'] = htmlspecialchars($title, ENT_QUOTES);
        }
        if ($priority) {
            $attrs['fetchpriority'] = 'high';
            $attrs['loading'] = 'eager';
        } else {
            $attrs['loading'] = 'lazy';
        }
        $attrs['decoding'] = 'async';

        return '<img' . $this->attrs($attrs) . '>';
    }

    public function render(ImageRenderRequest $request, ImageProcessorInterface $processor): string
    {
        $default = $this->defaultBreakpoint($request);
        // An empty breakpoint set (e.g. a ratio map that resolved to nothing) has no tier to loop
        // over; fall back to the synthesised default so the modern <source> is never silently
        // dropped (leaving only the JPEG fallback for every browser).
        $breakpoints = $request->breakpoints !== [] ? $request->breakpoints : [$default];

        $sources = '';
        foreach ($breakpoints as $breakpoint) {
            $sources .= $this->sourceTag($request, $breakpoint, $processor);
        }
        $img = $this->renderImg($request, $default, $processor);

        return '<picture>' . $sources . $img . '</picture>';
    }

    private function sourceTag(ImageRenderRequest $request, BreakpointRatio $breakpoint, ImageProcessorInterface $processor): string
    {
        $rungs = $this->rungs($breakpoint, $request);
        $largest = $rungs[array_key_last($rungs)];

        $attrs = [];
        if ($breakpoint->media !== null) {
            $attrs['media'] = htmlspecialchars($breakpoint->media, ENT_QUOTES);
        }
        // Scoped to the modern format: a browser without AVIF/WebP support skips every <source>
        // here (regardless of breakpoint) and falls through to the universal JPEG <img> below.
        $attrs['type'] = 'image/' . $request->format;
        $attrs['srcset'] = $this->srcset($request, $rungs, $processor, $request->format, $request->quality);
        // width/height per <source> so the browser sizes the box to the *selected* breakpoint's
        // ratio, not the <img>'s — without them an art-directed <picture> renders every source in
        // the <img>'s aspect ratio (the box never changes shape across breakpoints).
        $attrs['sizes'] = $this->sizes($request, $breakpoint);
        $attrs['width'] = (string) $largest->width;
        $attrs['height'] = (string) $largest->height;

        return '<source' . $this->attrs($attrs) . '>';
    }

    /**
     * Always the universal JPEG fallback (see {@see FALLBACK_FORMAT}), geometrically bounded by the
     * default breakpoint's largest rung — only a single size, deliberately not a width ladder: this
     * path is only hit by browsers without AVIF/WebP (or `<picture>`/`<source type>`) support, a
     * small and unpredictable slice of traffic, so a full ladder would just multiply materialized
     * variants (processing + disk) for a fallback that barely gets requested in practice. One
     * (over-sized on small, legacy viewports but always sharp) JPEG per image is the cheaper trade.
     *
     * Still carries `sizes` (no `srcset` to go with it): Chromium's native `sizes="auto"` support
     * keys off the `<img>`'s own `sizes` value to decide whether to auto-size the whole `<picture>`,
     * then applies the resolved width to whichever `<source>` the browser actually selects. Drop it
     * here and every browser — not just the ones the autosizes.js polyfill targets — silently falls
     * back to `100vw` on the `<source>`s too.
     */
    private function renderImg(ImageRenderRequest $request, BreakpointRatio $breakpoint, ImageProcessorInterface $processor): string
    {
        $rungs = $this->rungs($breakpoint, $request);
        $largest = $rungs[array_key_last($rungs)];

        $attrs = [
            'src' => $processor->buildUrl($this->variant($request, $largest, self::FALLBACK_FORMAT, $request->fallbackQuality)),
            // No srcset here (see the class docblock) — but Chromium's native sizes="auto" support
            // keys off the <img>'s own sizes value to decide whether to auto-size the *picture*,
            // applying the computed width to whichever <source> ends up selected. Omitting it (as a
            // prior refactor did) silently breaks native auto-sizing for every browser, not just the
            // ones the autosizes.js polyfill targets.
            'sizes' => $this->sizes($request, $breakpoint),
            'width' => (string) $largest->width,
            'height' => (string) $largest->height,
            'alt' => htmlspecialchars($request->alt, ENT_QUOTES),
        ];
        $class = $this->classAttribute($request);
        if ($class !== null) {
            $attrs['class'] = $class;
        }
        if ($request->title !== null && $request->title !== '') {
            $attrs['title'] = htmlspecialchars($request->title, ENT_QUOTES);
        }
        if ($request->priority) {
            $attrs['fetchpriority'] = 'high';
            $attrs['loading'] = 'eager';
        } else {
            $attrs['loading'] = 'lazy';
        }
        $attrs['decoding'] = 'async';

        return '<img' . $this->attrs($attrs) . '>';
    }

    /**
     * `sizes` for a tier, identical for its `<source>`/`<img>` and its preload's `imagesizes` (else
     * the two pick different files). Lazy images use `auto`. A priority image is full-bleed
     * (`100vw`); on a tier open-ended in DPR (no higher band) with a cap, denser screens get a
     * scaled-down slot — `cap / band start`, in 0.5dppx bands starting at cap + 0.25 — so the
     * browser picks the width as if at the cap instead of at the real density. Rounded up, so the
     * effective density never drops below the cap.
     */
    private function sizes(ImageRenderRequest $request, BreakpointRatio $breakpoint): string
    {
        if (!$request->priority) {
            return 'auto';
        }
        if ($request->dprCap < 1 || $breakpoint->maxDpr > 0) {
            return '100vw';
        }
        $entries = [];
        for ($bandStart = $request->dprCap + 0.25; $bandStart < self::MAX_SCALED_DPR; $bandStart += 0.5) {
            $entries[] = '(min-resolution:' . $bandStart . 'dppx) ' . (int) ceil(100 * $request->dprCap / $bandStart) . 'vw';
        }
        $entries = array_reverse($entries);
        $entries[] = '100vw';

        return implode(', ', $entries);
    }

    /** @param Rung[] $rungs */
    private function srcset(ImageRenderRequest $request, array $rungs, ImageProcessorInterface $processor, string $format, int $quality): string
    {
        $candidates = [];
        foreach ($rungs as $rung) {
            $candidates[] = $processor->buildUrl($this->variant($request, $rung, $format, $quality)) . ' ' . $rung->width . 'w';
        }

        return implode(', ', $candidates);
    }

    /**
     * Build one tier's width ladder, passing the tier's fixed height (if any) so a hero pins its
     * height while the ratio tiers derive it. Processor-agnostic: only widths/heights vary here.
     *
     * @return non-empty-list<Rung>
     */
    private function rungs(BreakpointRatio $breakpoint, ImageRenderRequest $request): array
    {
        return $this->ladderFactory->build(
            $breakpoint->ratio,
            $request->sourceWidth,
            $request->sourceHeight,
            $breakpoint->fixedHeight,
            $breakpoint->minRenderWidth,
            $this->maxRenderWidth($breakpoint, $request),
        );
    }

    /**
     * The widest file any device in the tier's range can need: viewport ceiling x DPR ceiling. A
     * bounded DPR band ends below `maxDpr + 0.5`; an open-ended one is held at the DPR cap (by
     * `sizes` for priority images; for `sizes="auto"` this is what bounds the pick). 0 = no ceiling
     * (the largest tier, or no cap configured).
     */
    private function maxRenderWidth(BreakpointRatio $breakpoint, ImageRenderRequest $request): int
    {
        if ($breakpoint->maxWidth === null) {
            return 0;
        }
        $dprCeiling = $breakpoint->maxDpr > 0 ? $breakpoint->maxDpr + 0.5 : $request->dprCap;

        return (int) ceil($breakpoint->maxWidth * $dprCeiling);
    }

    private function variant(ImageRenderRequest $request, Rung $rung, string $format, int $quality): ImageVariant
    {
        return new ImageVariant(
            $request->isReference,
            $request->uid,
            $request->cropVariant,
            $rung->width,
            $rung->height,
            $format,
            $quality,
        );
    }

    private function defaultBreakpoint(ImageRenderRequest $request): BreakpointRatio
    {
        foreach ($request->breakpoints as $breakpoint) {
            if ($breakpoint->media === null) {
                return $breakpoint;
            }
        }

        // No base (media-null) tier. Normally the smallest media tier becomes the <img>; if the set
        // is empty (a ratio map that resolved to nothing) synthesize the native source ratio so the
        // image still renders instead of indexing array_key_last([]).
        if ($request->breakpoints === []) {
            return new BreakpointRatio(new AspectRatio(max(1, $request->sourceWidth), max(1, $request->sourceHeight)));
        }

        return $request->breakpoints[array_key_last($request->breakpoints)];
    }

    /**
     * Merge the author class with the LQIP class. The LQIP *rule* (background color or cover
     * background-image) is registered as a nonce-able `<style>` by the caller, so the `<img>` only
     * ever carries a class — never a CSP-hostile inline `style=""` attribute.
     */
    private function classAttribute(ImageRenderRequest $request): ?string
    {
        $classes = [];
        if ($request->class !== null && $request->class !== '') {
            $classes[] = htmlspecialchars($request->class, ENT_QUOTES);
        }
        if ($request->lqipClass !== null && $request->lqipClass !== '') {
            $classes[] = $request->lqipClass;
        }

        return $classes === [] ? null : implode(' ', $classes);
    }

    /** @param array<string, string> $attrs */
    private function attrs(array $attrs): string
    {
        $out = '';
        foreach ($attrs as $name => $value) {
            $out .= ' ' . $name . '="' . $value . '"';
        }

        return $out;
    }
}
