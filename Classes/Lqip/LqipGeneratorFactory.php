<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Selects the LQIP generator for the configured `imaginator.lqip` value. Unknown values
 * (and `none`) fall back to the no-op generator. Real generators are wrapped in
 * {@see CachingLqipGenerator}, so each file version is only decoded once.
 */
final class LqipGeneratorFactory
{
    public function __construct(
        private readonly ThumbHashGenerator $thumbHash,
        private readonly DominantColorGenerator $dominantColor,
        private readonly NullLqipGenerator $null,
        private readonly FrontendInterface $cache,
    ) {}

    public function get(string $kind): LqipGeneratorInterface
    {
        return match ($kind) {
            'thumbhash' => new CachingLqipGenerator($this->thumbHash, $this->cache, $kind),
            'dominant-color' => new CachingLqipGenerator($this->dominantColor, $this->cache, $kind),
            default => $this->null,
        };
    }
}
