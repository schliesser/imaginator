<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Resource\FileInterface;

/**
 * Computes a placeholder once per file version instead of on every render (issue #17).
 *
 * Entries are keyed by the generator kind and the file's content SHA-1 (from the FAL index): a
 * replaced file gets a fresh placeholder, identical content shares one, and the key space is bounded
 * by the files in FAL — nothing request-controlled reaches the key, so the cache cannot be flooded.
 * "No placeholder" (transparent/undecodable sources) is cached too, as an empty string.
 */
final class CachingLqipGenerator implements LqipGeneratorInterface
{
    public function __construct(
        private readonly LqipGeneratorInterface $inner,
        private readonly FrontendInterface $cache,
        private readonly string $kind,
    ) {}

    public function generate(FileInterface $file): ?string
    {
        $identifier = $this->kind . '_' . $file->getSha1();
        $cached = $this->cache->get($identifier);
        if (!is_string($cached)) {
            $cached = $this->inner->generate($file) ?? '';
            $this->cache->set($identifier, $cached);
        }

        return $cached !== '' ? $cached : null;
    }
}
