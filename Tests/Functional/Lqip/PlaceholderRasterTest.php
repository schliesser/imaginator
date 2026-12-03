<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Functional\Lqip;

use Schliesser\Imaginator\Lqip\PlaceholderRaster;
use Schliesser\Imaginator\Tests\Functional\UsesImageProcessing;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The placeholder raster is decoded from a tiny processed derivative, never from the full-size
 * original (issue #17): a cold render must not pay a full-resolution GD decode per image.
 */
final class PlaceholderRasterTest extends FunctionalTestCase
{
    use UsesImageProcessing;

    protected array $testExtensionsToLoad = ['schliesser/imaginator'];

    protected function setUp(): void
    {
        $this->configurationToUseInTestInstance['GFX'] = $this->imageProcessingGfxConfiguration();
        parent::setUp();
    }

    private function fixtureFile(string $name): File
    {
        $storageRepository = GeneralUtility::makeInstance(StorageRepository::class);
        $storageUid = $storageRepository->createLocalStorage('Fixtures', 'fileadmin/', 'relative', '', true);
        $storage = $storageRepository->findByUid($storageUid);
        self::assertInstanceOf(ResourceStorage::class, $storage);

        $targetDir = $this->instancePath . '/fileadmin/';
        GeneralUtility::mkdir_deep($targetDir);
        copy(__DIR__ . '/../Fixtures/Images/' . $name, $targetDir . $name);

        $file = $storage->getFile($name);
        self::assertInstanceOf(File::class, $file);

        return $file;
    }

    public function testLoadsLargeSourceAsSmallAspectPreservingRaster(): void
    {
        $image = GeneralUtility::makeInstance(PlaceholderRaster::class)
            ->load($this->fixtureFile('source-4000.jpg'));

        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(100, imagesx($image));
        self::assertSame(75, imagesy($image));
    }

    public function testDecodesFromAProcessedDerivativeNotTheOriginal(): void
    {
        $original = $this->fixtureFile('source-4000.jpg');

        GeneralUtility::makeInstance(PlaceholderRaster::class)->load($original);

        $row = $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->select(['width', 'height'], 'sys_file_processedfile', ['original' => $original->getUid()])
            ->fetchAssociative();
        self::assertIsArray($row, 'expected a processed derivative for the placeholder');
        self::assertLessThanOrEqual(100, (int) $row['width']);
        self::assertLessThanOrEqual(100, (int) $row['height']);
    }

    public function testLoadsFormatsGdCannotDecodeNatively(): void
    {
        // GD has no TIFF reader; the ImageMagick-produced PNG derivative makes it decodable.
        $image = GeneralUtility::makeInstance(PlaceholderRaster::class)
            ->load($this->fixtureFile('warm.tif'));

        self::assertInstanceOf(\GdImage::class, $image);
    }

    public function testKeepsTransparencyOfTheSource(): void
    {
        $image = GeneralUtility::makeInstance(PlaceholderRaster::class)
            ->load($this->fixtureFile('transparent.png'));

        self::assertInstanceOf(\GdImage::class, $image);
        $alpha = (imagecolorat($image, 0, 0) >> 24) & 0x7F;
        self::assertGreaterThan(16, $alpha);
    }
}
