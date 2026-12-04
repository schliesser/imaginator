<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Functional\Lqip;

use PHPUnit\Framework\Attributes\DataProvider;
use Schliesser\Imaginator\Lqip\LqipUnavailable;
use Schliesser\Imaginator\Lqip\PlaceholderRaster;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * With no image processor (e.g. sites offloading pixels to imgproxy), no derivative can be made and
 * the original is decoded directly — but only below a pixel budget, so an oversized or
 * decompression-bomb source can never make GD allocate gigabytes during a page render.
 */
final class PlaceholderRasterWithoutProcessingTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['schliesser/imaginator'];

    protected function setUp(): void
    {
        $this->configurationToUseInTestInstance['GFX'] = ['processor_enabled' => false];
        parent::setUp();
    }

    private function storage(): ResourceStorage
    {
        $storageRepository = GeneralUtility::makeInstance(StorageRepository::class);
        $storageUid = $storageRepository->createLocalStorage('Fixtures', 'fileadmin/', 'relative', '', true);
        $storage = $storageRepository->findByUid($storageUid);
        self::assertInstanceOf(ResourceStorage::class, $storage);
        GeneralUtility::mkdir_deep($this->instancePath . '/fileadmin/');

        return $storage;
    }

    public function testFallsBackToDecodingASmallOriginal(): void
    {
        $storage = $this->storage();
        copy(__DIR__ . '/../Fixtures/Images/warm.jpg', $this->instancePath . '/fileadmin/warm.jpg');
        $file = $storage->getFile('warm.jpg');
        self::assertInstanceOf(File::class, $file);

        $image = GeneralUtility::makeInstance(PlaceholderRaster::class)->load($file);

        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(100, imagesx($image));
        self::assertSame(75, imagesy($image));
    }

    public function testDetectsFaintTransparencyOfADirectlyDecodedOriginal(): void
    {
        // Same rule as for the processed derivative: the original is scaled to the 100 px raster and
        // every pixel is checked, so even a uniformly faint transparency counts.
        $file = $this->solidPng('faint.png', alpha: 10);

        self::assertNull(GeneralUtility::makeInstance(PlaceholderRaster::class)->load($file));
    }

    /** @return iterable<string, array{string}> */
    public static function alphaCapableFormats(): iterable
    {
        yield 'WebP' => ['webp'];
        yield 'AVIF' => ['avif'];
        yield 'GIF' => ['gif'];
    }

    #[DataProvider('alphaCapableFormats')]
    public function testDetectsTransparencyInOtherFormatsDecodedDirectly(string $format): void
    {
        if ($format === 'avif' && !function_exists('imageavif')) {
            self::markTestSkipped('GD without AVIF support');
        }
        $storage = $this->storage();
        $image = imagecreatetruecolor(800, 600);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, 799, 599, (int) imagecolorallocatealpha($image, 51, 102, 170, 0));
        $clear = (int) imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefilledrectangle($image, 0, 0, 399, 599, $clear);
        imagecolortransparent($image, $clear);
        $path = $this->instancePath . '/fileadmin/cutout.' . $format;
        match ($format) {
            'webp' => imagewebp($image, $path, 80),
            'avif' => imageavif($image, $path, 60),
            'gif' => imagegif($image, $path),
            default => self::fail('unsupported test format ' . $format),
        };
        $file = $storage->getFile('cutout.' . $format);
        self::assertInstanceOf(File::class, $file);

        self::assertNull(GeneralUtility::makeInstance(PlaceholderRaster::class)->load($file));
    }

    public function testLoadsAnOpaqueOriginalWithAlphaChannel(): void
    {
        $image = GeneralUtility::makeInstance(PlaceholderRaster::class)->load($this->solidPng('opaque.png', alpha: 0));

        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(100, imagesx($image));
    }

    /**
     * A 2000x1500 RGBA PNG of one color with the given GD alpha (0 opaque .. 127 transparent).
     *
     * @param int<0, 127> $alpha
     */
    private function solidPng(string $name, int $alpha): File
    {
        $storage = $this->storage();
        $image = imagecreatetruecolor(2000, 1500);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, 1999, 1499, (int) imagecolorallocatealpha($image, 51, 102, 170, $alpha));
        imagepng($image, $this->instancePath . '/fileadmin/' . $name);
        $file = $storage->getFile($name);
        self::assertInstanceOf(File::class, $file);

        return $file;
    }

    public function testRefusesToDecodeAnOriginalAboveThePixelBudget(): void
    {
        $storage = $this->storage();
        file_put_contents($this->instancePath . '/fileadmin/bomb.png', self::pngClaiming(20000, 20000));
        $file = $storage->getFile('bomb.png');
        self::assertInstanceOf(File::class, $file);

        // Not "no placeholder": with a working processor (GFX enabled later) it would get one.
        $this->expectException(LqipUnavailable::class);
        GeneralUtility::makeInstance(PlaceholderRaster::class)->load($file);
    }

    public function testFailsForAnUndecodableSource(): void
    {
        $storage = $this->storage();
        file_put_contents($this->instancePath . '/fileadmin/broken.jpg', "\xFF\xD8\xFF" . str_repeat('x', 64));
        $file = $storage->getFile('broken.jpg');
        self::assertInstanceOf(File::class, $file);

        $this->expectException(LqipUnavailable::class);
        GeneralUtility::makeInstance(PlaceholderRaster::class)->load($file);
    }

    /** A PNG header declaring the given dimensions — what a decompression bomb looks like to a decoder. */
    private static function pngClaiming(int $width, int $height): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat("\0", 64)))
            . $chunk('IEND', '');
    }
}
