<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Functional\Lqip;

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

    public function testRefusesToDecodeAnOriginalAboveThePixelBudget(): void
    {
        $storage = $this->storage();
        file_put_contents($this->instancePath . '/fileadmin/bomb.png', self::pngClaiming(20000, 20000));
        $file = $storage->getFile('bomb.png');
        self::assertInstanceOf(File::class, $file);

        self::assertNull(GeneralUtility::makeInstance(PlaceholderRaster::class)->load($file));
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
