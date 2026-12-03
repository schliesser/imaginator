<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Lqip\Fixtures;

use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * An in-memory cache frontend for unit tests. Core's cache backends can't be built version-neutrally
 * (TYPO3 13 requires a `$context` constructor argument that 14 removed), so get/set are stubbed.
 */
trait UsesInMemoryCache
{
    /**
     * @param array<string, string> $entries
     */
    private function inMemoryCache(array $entries = []): FrontendInterface
    {
        $store = new \ArrayObject($entries);
        $cache = $this->createStub(FrontendInterface::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $identifier): mixed => $store[$identifier] ?? false,
        );
        $cache->method('set')->willReturnCallback(
            static function (string $identifier, mixed $data) use ($store): void {
                $store[$identifier] = $data;
            },
        );

        return $cache;
    }
}
