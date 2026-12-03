<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Lqip;

use PHPUnit\Framework\TestCase;
use Schliesser\Imaginator\Lqip\CachingLqipGenerator;
use Schliesser\Imaginator\Lqip\DominantColorGenerator;
use Schliesser\Imaginator\Lqip\LqipGeneratorFactory;
use Schliesser\Imaginator\Lqip\NullLqipGenerator;
use Schliesser\Imaginator\Lqip\PlaceholderRaster;
use Schliesser\Imaginator\Lqip\ThumbHashGenerator;
use Schliesser\Imaginator\Tests\Unit\Lqip\Fixtures\UsesInMemoryCache;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Resource\FileInterface;

final class LqipGeneratorFactoryTest extends TestCase
{
    use UsesInMemoryCache;

    private const SHA1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function factory(?FrontendInterface $cache = null): LqipGeneratorFactory
    {
        return new LqipGeneratorFactory(
            new ThumbHashGenerator(new PlaceholderRaster()),
            new DominantColorGenerator(new PlaceholderRaster()),
            new NullLqipGenerator(),
            $cache ?? $this->inMemoryCache(),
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
        $cache = $this->inMemoryCache(['thumbhash_' . self::SHA1 => 'data:image/png;base64,AA==']);

        $generator = $this->factory($cache)->get('thumbhash');

        self::assertInstanceOf(CachingLqipGenerator::class, $generator);
        self::assertSame('data:image/png;base64,AA==', $generator->generate($this->file()));
    }

    public function testReturnsCachedDominantColorForDominantColor(): void
    {
        $cache = $this->inMemoryCache(['dominant-color_' . self::SHA1 => '#112233']);

        $generator = $this->factory($cache)->get('dominant-color');

        self::assertInstanceOf(CachingLqipGenerator::class, $generator);
        self::assertSame('#112233', $generator->generate($this->file()));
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
