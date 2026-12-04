<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Dto;

/**
 * Everything the renderer needs, decoupled from FAL so the render layer stays pure and
 * golden-file testable. A single breakpoint renders an `<img>`; several render a `<picture>`.
 */
final readonly class ImageRenderRequest
{
    /**
     * @param BreakpointRatio[] $breakpoints ordered; every tier gets a `<source>`, the one with null media is also the base for the `<img>`
     * @param string $format the modern `<source>` format (avif|webp)
     * @param int $dprCap highest DPR a priority image's explicit sizes target; 0 = uncapped
     * @param int $fallbackQuality JPEG quality for the universal `<img>` fallback (see PictureRenderer)
     */
    public function __construct(
        public bool $isReference,
        public int $uid,
        public int $sourceWidth,
        public int $sourceHeight,
        public string $cropVariant,
        public array $breakpoints,
        public string $format,
        public int $quality,
        public string $alt,
        public ?string $class = null,
        public bool $priority = false,
        public ?string $lqipClass = null,
        public ?string $title = null,
        public int $dprCap = 0,
        public int $fallbackQuality = 80,
    ) {}
}
