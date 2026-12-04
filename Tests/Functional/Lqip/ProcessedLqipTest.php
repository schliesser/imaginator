<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Functional\Lqip;

use Schliesser\Imaginator\Lqip\LqipGeneratorFactory;
use Schliesser\Imaginator\Lqip\Processing\LqipTask;
use Schliesser\Imaginator\Tests\Functional\UsesImageProcessing;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Placeholders are stored as processed files (issue #20): derived data of a file version, with the
 * FAL lifecycle, so they survive cache flushes and deployments without decoding the image again.
 */
final class ProcessedLqipTest extends FunctionalTestCase
{
    use UsesImageProcessing;

    protected array $testExtensionsToLoad = ['schliesser/imaginator'];

    private ResourceStorage $storage;

    protected function setUp(): void
    {
        $this->configurationToUseInTestInstance['GFX'] = $this->imageProcessingGfxConfiguration();
        parent::setUp();

        $storageRepository = GeneralUtility::makeInstance(StorageRepository::class);
        $storage = $storageRepository->findByUid(
            $storageRepository->createLocalStorage('Fixtures', 'fileadmin/', 'relative', '', true)
        );
        self::assertInstanceOf(ResourceStorage::class, $storage);
        $this->storage = $storage;
        GeneralUtility::mkdir_deep($this->instancePath . '/fileadmin/');
        // The cache lives in the instance's var/cache, which outlives the per-test database.
        $this->flushLqipCache();
    }

    private function fixtureFile(string $name, string $as = ''): File
    {
        $as = $as !== '' ? $as : $name;
        copy(__DIR__ . '/../Fixtures/Images/' . $name, $this->instancePath . '/fileadmin/' . $as);
        $file = $this->storage->getFile($as);
        self::assertInstanceOf(File::class, $file);

        return $file;
    }

    private function generate(File $file, string $kind = 'thumbhash'): ?string
    {
        return $this->get(LqipGeneratorFactory::class)->get($kind)->generate($file);
    }

    private function flushLqipCache(): void
    {
        $this->get(CacheManager::class)->getCache('imaginator_lqip')->flush();
    }

    /** @return list<array<string, mixed>> */
    private function processedRows(File $file): array
    {
        return $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->select(['*'], 'sys_file_processedfile', ['original' => $file->getUid()])
            ->fetchAllAssociative();
    }

    private function storedPlaceholderPath(File $file): string
    {
        $rows = array_values(array_filter(
            $this->processedRows($file),
            static fn(array $row): bool => $row['task_type'] === LqipTask::TYPE,
        ));
        self::assertCount(1, $rows, 'exactly one stored placeholder');

        return $this->instancePath . '/fileadmin' . $rows[0]['identifier'];
    }

    public function testStoresThePlaceholderAsAProcessedTextFile(): void
    {
        $file = $this->fixtureFile('warm.jpg');

        $placeholder = $this->generate($file);

        self::assertIsString($placeholder);
        self::assertStringStartsWith('data:image/', $placeholder);
        $path = $this->storedPlaceholderPath($file);
        self::assertStringEndsWith('.txt', $path);
        self::assertSame($placeholder, file_get_contents($path), 'the stored value is exactly what is inlined');
    }

    public function testLeavesNoIntermediateDerivativeBehind(): void
    {
        $file = $this->fixtureFile('source-4000.jpg');

        $this->generate($file);

        self::assertSame([LqipTask::TYPE], array_column($this->processedRows($file), 'task_type'));
    }

    public function testReadsTheStoredPlaceholderAfterACacheFlushWithoutRegenerating(): void
    {
        $file = $this->fixtureFile('warm.jpg');
        $this->generate($file);
        // Mark the stored value: a regeneration would overwrite it.
        file_put_contents($this->storedPlaceholderPath($file), '#123456');

        $this->flushLqipCache();

        self::assertSame('#123456', $this->generate($file));
    }

    public function testStoresNoPlaceholderForTransparentSources(): void
    {
        $file = $this->fixtureFile('transparent.png');

        self::assertNull($this->generate($file));
        self::assertSame('', file_get_contents($this->storedPlaceholderPath($file)), '"none" is stored too');

        $this->flushLqipCache();
        self::assertNull($this->generate($file));
    }

    public function testStoresOnePlaceholderPerKind(): void
    {
        $file = $this->fixtureFile('warm.jpg');

        $thumbHash = $this->generate($file, 'thumbhash');
        $color = $this->generate($file, 'dominant-color');

        self::assertStringStartsWith('data:image/', (string) $thumbHash);
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', (string) $color);
        self::assertCount(2, $this->processedRows($file));
    }

    public function testRegeneratesThePlaceholderWhenTheFileIsReplaced(): void
    {
        $file = $this->fixtureFile('warm.jpg', 'replaced.jpg');
        $this->generate($file);
        file_put_contents($this->storedPlaceholderPath($file), '#123456');

        // New content under the same file: a new SHA-1 in the FAL index.
        $file->setContents((string) file_get_contents(__DIR__ . '/../Fixtures/Images/source-4000.jpg'));
        $this->flushLqipCache();

        $placeholder = $this->generate($file);
        self::assertNotSame('#123456', $placeholder);
        self::assertStringStartsWith('data:image/', (string) $placeholder);
    }

    public function testDeletingTheFileDeletesItsPlaceholder(): void
    {
        $file = $this->fixtureFile('warm.jpg');
        $this->generate($file);
        $path = $this->storedPlaceholderPath($file);

        $file->delete();

        self::assertFileDoesNotExist($path);
        self::assertSame([], $this->processedRows($file));
    }
}
