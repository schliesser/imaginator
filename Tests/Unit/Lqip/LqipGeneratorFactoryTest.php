<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Lqip;

use PHPUnit\Framework\TestCase;
use Schliesser\Imaginator\Lqip\CachingLqipGenerator;
use Schliesser\Imaginator\Lqip\LqipGeneratorFactory;
use Schliesser\Imaginator\Lqip\Processing\LqipTask;
use Schliesser\Imaginator\Lqip\NullLqipGenerator;
use Schliesser\Imaginator\Tests\Unit\Lqip\Fixtures\UsesInMemoryCache;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Resource\FileInterface;

final class LqipGeneratorFactoryTest extends TestCase
{
    use UsesInMemoryCache;

    private const SHA1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function factory(?FrontendInterface $cache = null): LqipGeneratorFactory
    {
        return new LqipGeneratorFactory(
            new NullLqipGenerator(),
            $cache ?? $this->inMemoryCache(),
            new LockFactory(),
            new NullLogger(),
        );
    }

    private function file(): FileInterface
    {
        $file = $this->createStub(FileInterface::class);
        $file->method('getSha1')->willReturn(self::SHA1);

        return $file;
    }

    public function testReturnsCachedThumbHashForThumbhash(): void
    {
        $cache = $this->inMemoryCache(['thumbhash-v' . LqipTask::VERSION . '_' . self::SHA1 => 'data:image/png;base64,AA==']);

        $generator = $this->factory($cache)->get('thumbhash');

        self::assertInstanceOf(CachingLqipGenerator::class, $generator);
        self::assertSame('data:image/png;base64,AA==', $generator->generate($this->file()));
    }

    public function testReturnsCachedDominantColorForDominantColor(): void
    {
        $cache = $this->inMemoryCache(['dominant-color-v' . LqipTask::VERSION . '_' . self::SHA1 => '#112233']);

        $generator = $this->factory($cache)->get('dominant-color');

        self::assertInstanceOf(CachingLqipGenerator::class, $generator);
        self::assertSame('#112233', $generator->generate($this->file()));
    }

    public function testIgnoresPlaceholdersCachedInAnOlderStoredFormat(): void
    {
        // A format change (e.g. PNG -> WebP data URI, #21) bumps LqipTask::VERSION: entries cached
        // under the old key must not be served, the stored placeholder is regenerated instead.
        $cache = $this->inMemoryCache(['thumbhash_' . self::SHA1 => 'data:image/png;base64,T0xE']);

        $generator = $this->factory($cache)->get('thumbhash');

        self::assertNotSame('data:image/png;base64,T0xE', $generator->generate($this->file()));
    }

    public function testReturnsNullGeneratorForNone(): void
    {
        self::assertInstanceOf(NullLqipGenerator::class, $this->factory()->get('none'));
    }

    public function testReturnsNullGeneratorForUnknown(): void
    {
        self::assertInstanceOf(NullLqipGenerator::class, $this->factory()->get('totally-unknown'));
    }

    public function testNullGeneratorProducesNull(): void
    {
        self::assertNull((new NullLqipGenerator())->generate(
            $this->createStub(\TYPO3\CMS\Core\Resource\FileInterface::class)
        ));
    }
}
