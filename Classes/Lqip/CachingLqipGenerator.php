<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Resource\FileInterface;

/**
 * Computes a placeholder once per file version instead of on every render (issue #17).
 *
 * Entries are keyed by the generator kind and the file's content SHA-1 (from the FAL index): a
 * replaced file gets a fresh placeholder, identical content shares one, and the key space is bounded
 * by the files in FAL — nothing request-controlled reaches the key, so the cache cannot be flooded.
 * "No placeholder" (transparent sources) is cached too, as an empty string.
 *
 * A failure ({@see LqipUnavailable}) is no answer, so it is not kept for good, but it is held for about
 * an hour: retrying on every render would redo the expensive part (a processor run or a large decode)
 * for every image, e.g. on a site without WebP support. The expiry lives in the entry itself, as the
 * default backend ({@see \TYPO3\CMS\Core\Cache\Backend\SimpleFileBackend}) ignores lifetimes; a cache
 * flush retries at once.
 */
final class CachingLqipGenerator implements LqipGeneratorInterface
{
    /** How long a failure is held before it is retried. */
    private const FAILURE_TTL = 3600;

    /** ±10 % spread, so the failures of one render do not all expire (and retry) together. */
    private const FAILURE_TTL_JITTER = 360;

    /** @var \Closure(): int */
    private readonly \Closure $now;

    /**
     * @param (\Closure(): int)|null $now the clock, in seconds; tests set it
     */
    public function __construct(
        private readonly LqipGeneratorInterface $inner,
        private readonly FrontendInterface $cache,
        private readonly string $kind,
        private readonly ?LoggerInterface $logger = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? time(...);
    }

    /**
     * Never throws: a placeholder is decoration, so whatever goes wrong (processing, lock backend,
     * storage, cache) the image still renders, without one, and a later render tries again.
     */
    public function generate(FileInterface $file): ?string
    {
        try {
            return $this->lookup($file);
        } catch (\Throwable $e) {
            $this->logger?->error('imaginator: the placeholder lookup failed; rendering without one', ['exception' => $e]);
            return null;
        }
    }

    private function lookup(FileInterface $file): ?string
    {
        $identifier = $this->kind . '_' . $file->getSha1();
        $cached = $this->cache->get($identifier);
        if (is_array($cached) && ($cached['unavailableUntil'] ?? 0) > ($this->now)()) {
            return null;
        }
        if (!is_string($cached)) {
            try {
                $cached = $this->inner->generate($file) ?? '';
            } catch (LqipUnavailable $e) {
                // The processor warns about the causes it sees, once; debug level keeps every cause
                // traceable without a warning per image and render.
                $this->logger?->debug($e->getMessage());
                $this->cache->set($identifier, [
                    'unavailableUntil' => ($this->now)() + self::FAILURE_TTL + random_int(-self::FAILURE_TTL_JITTER, self::FAILURE_TTL_JITTER),
                ]);
                return null;
            }
            $this->cache->set($identifier, $cached);
        }

        return $cached !== '' ? $cached : null;
    }
}
