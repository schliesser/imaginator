<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Service;

use Schliesser\Imaginator\Dto\BreakpointRatio;

/**
 * Expands every fixed-height tier into per-DPR `<source>` variants gated by `min-resolution`, so a
 * full-bleed image serves its pinned height at the device's real pixel ratio: 1x = H, 2x = 2H, … up
 * to the configured cap. Width stays a `w`-descriptor ladder inside each variant, so a low-DPR
 * screen matches no `min-resolution` source and gets the cheap 1x height, while a high-DPR screen
 * matches a gated source and stays crisp.
 *
 * Ratio tiers pass through untouched. Variants are emitted most-restrictive-first (highest DPR
 * first), in place, so the surrounding `<picture>` order (largest min-width first) is preserved.
 */
final class DprTierExpander
{
    /**
     * Smallest viewport width (CSS px) we assume for a priority hero. A priority image emits
     * `sizes="100vw"` on every tier, so layout width == viewport; below this we don't optimize (no
     * real device renders a full-bleed hero narrower than this), which lets the gated tiers floor at
     * `assumedViewport * minDPR` even without an explicit min-width gate.
     */
    private const PRIORITY_MIN_VIEWPORT = 320;

    /**
     * @param BreakpointRatio[] $tiers
     * @param bool $priority when true the tier set renders `sizes="100vw"`, so an assumed minimum viewport floors the gated ladders
     * @return BreakpointRatio[]
     */
    public function expand(array $tiers, int $dprCap, bool $priority = false): array
    {
        $assumedViewport = $priority ? self::PRIORITY_MIN_VIEWPORT : 0;
        $out = [];
        foreach ($tiers as $tier) {
            if ($tier->fixedHeight === null || $dprCap <= 1) {
                $out[] = $tier;
                continue;
            }
            // A real min-width gate wins over the assumed viewport (max), so priority never weakens
            // an explicit breakpoint floor; an ungated/media-null priority hero gets the assumed one.
            $minViewport = max($tier->minWidth, $assumedViewport);
            for ($k = $dprCap; $k >= 2; $k--) {
                $out[] = new BreakpointRatio(
                    media: $this->combine($tier->media, $this->resolutionClause($k)),
                    fixedHeight: $k * $tier->fixedHeight,
                    // Floor = minViewport * minDPR; minDPR for tier k is (k - 0.5). Rungs below this
                    // can never be selected by a device matching both gates, so the ladder prunes them.
                    minRenderWidth: $minViewport > 0 ? (int) ceil($minViewport * ($k - 0.5)) : 0,
                    minWidth: $tier->minWidth,
                    maxWidth: $tier->maxWidth,
                    dpr: $k,
                    // The top band is open-ended (every denser screen lands here); lower bands end
                    // where the next band starts.
                    maxDpr: $k === $dprCap ? 0 : $k,
                );
            }
            $out[] = new BreakpointRatio(
                media: $tier->media,
                fixedHeight: $tier->fixedHeight,
                minWidth: $tier->minWidth,
                maxWidth: $tier->maxWidth,
                maxDpr: 1,
            );
        }

        return $out;
    }

    /** Tier k matches devices at >= (k - 0.5) dppx; k=2 -> 1.5dppx, k=3 -> 2.5dppx. */
    private function resolutionClause(int $k): string
    {
        return '(min-resolution:' . ($k - 1) . '.5dppx)';
    }

    private function combine(?string $media, string $clause): string
    {
        return $media === null ? $clause : $media . ' and ' . $clause;
    }
}
