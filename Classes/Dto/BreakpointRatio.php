<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Dto;

/**
 * One per-breakpoint sizing spec: EITHER an aspect ratio (height derived from width) OR a fixed
 * height in CSS px (width climbs the ladder, height stays pinned — e.g. a full-bleed hero image).
 * Exactly one of `ratio`/`fixedHeight` is set. A null media makes this the default `<img>`
 * (single-tier case or the `<picture>` fallback); a non-null media emits a `<source media>` tier.
 *
 * Viewport range: `minWidth` (inclusive, 0 = none) .. `maxWidth` (exclusive, the next larger tier's
 * min-width; null = open-ended). The `<source media>` only carries the lower bound — inside a
 * `<picture>` the first match wins — but a preload `<link>` is evaluated on its own, so it needs both
 * bounds to stay mutually exclusive with its siblings.
 *
 * DPR band: `dpr` is the lowest device-pixel-ratio step the tier serves (>1 = a `min-resolution`
 * variant produced by the DPR expander, matching `>= dpr - 0.5` dppx); `maxDpr` is the highest step
 * (the band ends below `maxDpr + 0.5` dppx), 0 = open-ended — no higher band exists, so every denser
 * screen lands here and the configured DPR cap applies.
 *
 * `minRenderWidth` is the smallest file width this tier can ever select (its floor:
 * `minViewport * minDPR`). For a resolution-gated tier both lower bounds are known at render time, so
 * rungs below the floor are provably unreachable and the ladder builder prunes them. 0 = no floor.
 */
final readonly class BreakpointRatio
{
    public function __construct(
        public ?AspectRatio $ratio = null,
        public ?string $media = null,
        public ?int $fixedHeight = null,
        public int $minRenderWidth = 0,
        public int $minWidth = 0,
        public ?int $maxWidth = null,
        public int $dpr = 1,
        public int $maxDpr = 0,
    ) {
        if (($this->ratio === null) === ($this->fixedHeight === null)) {
            throw new \InvalidArgumentException(
                'BreakpointRatio needs exactly one of ratio or fixedHeight.',
                1719223200,
            );
        }
    }

    /** A `>1x` variant: its media carries a `min-resolution` clause. */
    public function isResolutionGated(): bool
    {
        return $this->dpr > 1;
    }
}
