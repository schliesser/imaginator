<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Locking\LockFactory;

/**
 * Selects the LQIP generator for the configured `imaginator.lqip` value. Unknown values
 * (and `none`) fall back to the no-op generator. Real placeholders are stored as processed files
 * ({@see ProcessedLqipGenerator}), so each file version is only decoded once, with the
 * {@see CachingLqipGenerator} read-through cache in front: a warm render is one cache read per image.
 */
final class LqipGeneratorFactory
{
    public function __construct(
        private readonly NullLqipGenerator $null,
        private readonly FrontendInterface $cache,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {}

    public function get(string $kind): LqipGeneratorInterface
    {
        return match ($kind) {
            'thumbhash', 'dominant-color' => new CachingLqipGenerator(
                new ProcessedLqipGenerator($kind, $this->lockFactory),
                $this->cache,
                $kind,
                $this->logger,
            ),
            default => $this->null,
        };
    }
}
