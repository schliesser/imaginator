<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Functional\Lqip;

use PHPUnit\Framework\Attributes\DataProvider;
use Schliesser\Imaginator\Lqip\PlaceholderRaster;
use Schliesser\Imaginator\Tests\Functional\UsesImageProcessing;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFile;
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
        GeneralUtility::mkdir_deep($this->instancePath . '/fileadmin/');
        copy(__DIR__ . '/../Fixtures/Images/' . $name, $this->instancePath . '/fileadmin/' . $name);

        return $this->indexedFile($name);
    }

    private function indexedFile(string $name): File
    {
        $storageRepository = GeneralUtility::makeInstance(StorageRepository::class);
        $storageUid = $storageRepository->createLocalStorage('Fixtures', 'fileadmin/', 'relative', '', true);
        $storage = $storageRepository->findByUid($storageUid);
        self::assertInstanceOf(ResourceStorage::class, $storage);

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

    public function testDropsItsIntermediateDerivative(): void
    {
        // The raster is decoded from a processed PNG (see the TIFF test); that PNG is only an
        // intermediate of the stored placeholder and must not stay in _processed_.
        $original = $this->fixtureFile('source-4000.jpg');

        GeneralUtility::makeInstance(PlaceholderRaster::class)->load($original);

        $rows = $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->count('uid', 'sys_file_processedfile', ['original' => $original->getUid()]);
        self::assertSame(0, $rows);
        self::assertSame([], glob($this->instancePath . '/fileadmin/_processed_/*/*/csm_source-4000_*') ?: []);
    }

    public function testKeepsAnIdenticalDerivativeThatSomethingElseUses(): void
    {
        // A template may render the very same 100 px PNG (f:image maxWidth=100 ...): only the
        // placeholder's own intermediate is dropped.
        $original = $this->fixtureFile('source-4000.jpg');
        $shared = $original->process(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, [
            'maxWidth' => 100,
            'maxHeight' => 100,
            'fileExtension' => 'png',
        ]);
        self::assertTrue($shared->exists());

        GeneralUtility::makeInstance(PlaceholderRaster::class)->load($original);

        self::assertTrue($shared->exists());
    }

    public function testLoadsFormatsGdCannotDecodeNatively(): void
    {
        // GD has no TIFF reader; the ImageMagick-produced PNG derivative makes it decodable.
        $image = GeneralUtility::makeInstance(PlaceholderRaster::class)
            ->load($this->fixtureFile('warm.tif'));

        self::assertInstanceOf(\GdImage::class, $image);
    }

    public function testReturnsNullForTransparentSource(): void
    {
        // A placeholder painted behind the image would shine through its transparent pixels.
        self::assertNull(
            GeneralUtility::makeInstance(PlaceholderRaster::class)->load($this->fixtureFile('transparent.png'))
        );
    }

    public function testDetectsTransparentCornersOfALargeSource(): void
    {
        // Rounded corners that cover at least a few pixels of the 100 px derivative are detected.
        // Tinier details (an 8 px radius on a 4000 px source) average away at that size; editors switch
        // the placeholder off per file for those (issue #20).
        $file = $this->generatedPng('rounded-corners.png', 4000, 3000, cornerRadius: 200);

        self::assertNull(GeneralUtility::makeInstance(PlaceholderRaster::class)->load($file));
    }

    public function testLoadsLargeOpaqueSourceWithAlphaChannel(): void
    {
        // An RGBA PNG whose pixels are all opaque is not transparent (no false positive).
        $file = $this->generatedPng('opaque-rgba.png', 4000, 3000, cornerRadius: 0);

        $image = GeneralUtility::makeInstance(PlaceholderRaster::class)->load($file);

        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(100, imagesx($image));
    }

    /** @return iterable<string, array{string}> */
    public static function alphaCapableFormats(): iterable
    {
        yield 'WebP' => ['webp'];
        yield 'AVIF' => ['avif'];
        yield 'GIF' => ['gif'];
    }

    #[DataProvider('alphaCapableFormats')]
    public function testDetectsTransparencyInOtherFormats(string $format): void
    {
        self::assertNull(
            GeneralUtility::makeInstance(PlaceholderRaster::class)->load($this->generatedImage('cutout.' . $format, transparent: true))
        );
    }

    #[DataProvider('alphaCapableFormats')]
    public function testLoadsOpaqueImagesInOtherFormats(string $format): void
    {
        self::assertInstanceOf(
            \GdImage::class,
            GeneralUtility::makeInstance(PlaceholderRaster::class)->load($this->generatedImage('opaque.' . $format, transparent: false))
        );
    }

    /** A 800x600 image (format from the extension) whose left half is fully transparent, or opaque. */
    private function generatedImage(string $name, bool $transparent): File
    {
        $format = pathinfo($name, PATHINFO_EXTENSION);
        if ($format === 'avif' && !function_exists('imageavif')) {
            self::markTestSkipped('GD without AVIF support');
        }
        $image = imagecreatetruecolor(800, 600);
        self::assertInstanceOf(\GdImage::class, $image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, 799, 599, (int) imagecolorallocatealpha($image, 51, 102, 170, 0));
        if ($transparent) {
            $clear = (int) imagecolorallocatealpha($image, 0, 0, 0, 127);
            imagefilledrectangle($image, 0, 0, 399, 599, $clear);
            imagecolortransparent($image, $clear);
        }
        GeneralUtility::mkdir_deep($this->instancePath . '/fileadmin/');
        $path = $this->instancePath . '/fileadmin/' . $name;
        match ($format) {
            'webp' => imagewebp($image, $path, 80),
            'avif' => imageavif($image, $path, 60),
            'gif' => imagegif($image, $path),
            default => self::fail('unsupported test format ' . $format),
        };

        return $this->indexedFile($name);
    }

    /**
     * A solid RGBA PNG; with a radius > 0 its four corners are cut out transparently.
     *
     * @param positive-int $width
     * @param positive-int $height
     */
    private function generatedPng(string $name, int $width, int $height, int $cornerRadius): File
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertInstanceOf(\GdImage::class, $image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 51, 102, 170, 0));
        $transparent = (int) imagecolorallocatealpha($image, 0, 0, 0, 127);
        for ($y = 0; $y < $cornerRadius; $y++) {
            for ($x = 0; $x < $cornerRadius; $x++) {
                if (($cornerRadius - $x - 0.5) ** 2 + ($cornerRadius - $y - 0.5) ** 2 <= $cornerRadius ** 2) {
                    continue;
                }
                foreach ([[$x, $y], [$width - 1 - $x, $y], [$x, $height - 1 - $y], [$width - 1 - $x, $height - 1 - $y]] as [$px, $py]) {
                    imagesetpixel($image, $px, $py, $transparent);
                }
            }
        }
        GeneralUtility::mkdir_deep($this->instancePath . '/fileadmin/');
        imagepng($image, $this->instancePath . '/fileadmin/' . $name, 9);

        return $this->indexedFile($name);
    }
}
