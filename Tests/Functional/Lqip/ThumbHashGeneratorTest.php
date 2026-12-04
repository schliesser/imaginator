<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Functional\Lqip;

use Schliesser\Imaginator\Lqip\ThumbHashGenerator;
use Schliesser\Imaginator\Lqip\LqipUnavailable;
use Schliesser\Imaginator\Lqip\PlaceholderRaster;
use Schliesser\Imaginator\Lqip\WebpPlaceholder;
use Schliesser\Imaginator\Tests\Functional\UsesImageProcessing;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ThumbHashGeneratorTest extends FunctionalTestCase
{
    use UsesImageProcessing;

    protected array $testExtensionsToLoad = ['schliesser/imaginator'];

    protected function setUp(): void
    {
        $this->configurationToUseInTestInstance['GFX'] = $this->imageProcessingGfxConfiguration();
        parent::setUp();
    }

    private function fixtureFile(string $name): FileInterface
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

    public function testReturnsBase64DataUri(): void
    {
        $uri = (new ThumbHashGenerator(new PlaceholderRaster(), new WebpPlaceholder()))
            ->generate($this->fixtureFile('source-4000.jpg'));

        self::assertNotNull($uri);
        // A compact WebP (~200 bytes), not the library's ~4-6 KB uncompressed PNG (#21).
        self::assertStringStartsWith('data:image/webp;base64,', $uri);
        self::assertLessThanOrEqual(300, strlen($uri));
        $image = imagecreatefromstring((string) base64_decode(substr($uri, strlen('data:image/webp;base64,')), true));
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertLessThanOrEqual(32, max(imagesx($image), imagesy($image)));
    }

    public function testFailsInsteadOfStoringNoPlaceholderWithoutWebpSupport(): void
    {
        // "This environment cannot encode" must not be stored as "this image has no placeholder", or
        // images would stay without one after WebP support is installed.
        $this->expectException(LqipUnavailable::class);

        (new ThumbHashGenerator(new PlaceholderRaster(), new WebpPlaceholder(supported: false)))
            ->generate($this->fixtureFile('source-4000.jpg'));
    }

    public function testReturnsNullForImageWithTransparency(): void
    {
        // A placeholder painted behind the sharp image would shine through the image's transparent
        // pixels, so transparent sources must get no placeholder.
        $uri = (new ThumbHashGenerator(new PlaceholderRaster(), new WebpPlaceholder()))
            ->generate($this->fixtureFile('transparent.png'));

        self::assertNull($uri);
    }

    public function testProducesPlaceholderForFormatGdCannotDecode(): void
    {
        self::assertNotNull(
            (new ThumbHashGenerator(new PlaceholderRaster(), new WebpPlaceholder()))->generate($this->fixtureFile('warm.tif'))
        );
    }
}
