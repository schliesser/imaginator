<?php

declare(strict_types=1);

/*
 * LQIP render-path benchmark (issues #20/#21). Runs against the DDEV demo instance:
 *
 *     ddev exec php Build/Scripts/lqip-benchmark.php [rounds]
 *
 * For every image in fileadmin/demo/ it times LqipGeneratorFactory::get($kind)->generate($file),
 * which is the exact call the ViewHelper makes per image, in three states:
 *
 *  - first:   no placeholder anywhere (processed files of the image and the LQIP cache removed)
 *  - flushed: the LQIP cache flushed (as by `typo3 cache:flush` or a fresh var/cache)
 *  - warm:    the LQIP cache populated
 *
 * Prints the median per image and the total for all demo images, plus the inlined placeholder size.
 * WARNING: "first" deletes every processed file of the demo images (srcset derivatives regenerate on
 * the next page view).
 */

use Schliesser\Imaginator\Lqip\LqipGeneratorFactory;
use TYPO3\CMS\Core\Authentication\CommandLineUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFileRepository;
use TYPO3\CMS\Core\Resource\StorageRepository;

$classLoader = require __DIR__ . '/../../.Build/vendor/autoload.php';
SystemEnvironmentBuilder::run(0, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
$container = Bootstrap::init($classLoader);
Bootstrap::initializeBackendUser(CommandLineUserAuthentication::class);
$GLOBALS['BE_USER']->authenticate();

$rounds = max(1, (int) ($argv[1] ?? 5));
$kind = $argv[2] ?? 'thumbhash';

$storage = $container->get(StorageRepository::class)->getDefaultStorage();
$files = array_values(array_filter(
    $storage->getFolder('demo')->getFiles(),
    static fn($f): bool => $f instanceof File && $f->isImage(),
));
$generator = $container->get(LqipGeneratorFactory::class)->get($kind);
$cache = $container->get(CacheManager::class)->getCache('imaginator_lqip');
$processedFiles = $container->get(ProcessedFileRepository::class);

$removeProcessed = static function (File $file) use ($processedFiles): void {
    foreach ($processedFiles->findAllByOriginalFile($file) as $processed) {
        $processed->delete(true);
    }
};

/** @return array{float, int} median ms for all images in one state, and the summed result bytes */
$measure = static function (callable $prepare) use ($files, $generator, $rounds): array {
    $totals = [];
    $bytes = 0;
    for ($round = 0; $round < $rounds; $round++) {
        $prepare();
        $total = 0.0;
        $bytes = 0;
        foreach ($files as $file) {
            $start = hrtime(true);
            $value = $generator->generate($file);
            $total += (hrtime(true) - $start) / 1e6;
            $bytes += strlen((string) $value);
        }
        $totals[] = $total;
    }
    sort($totals);
    return [$totals[intdiv(count($totals), 2)], $bytes];
};

$count = count($files);
$results = [
    'first' => $measure(static function () use ($files, $removeProcessed, $cache): void {
        array_walk($files, $removeProcessed);
        $cache->flush();
    }),
    'flushed' => $measure(static fn() => $cache->flush()),
    'warm' => $measure(static function (): void {}),
];

printf("%s, %d demo images, median of %d rounds\n", $kind, $count, $rounds);
printf("%-8s %12s %12s\n", 'state', 'per image', 'all images');
foreach ($results as $state => [$ms]) {
    printf("%-8s %9.3f ms %9.1f ms\n", $state, $ms / $count, $ms);
}
printf("placeholder bytes inlined: %d total, %.0f per image\n", $results['warm'][1], $results['warm'][1] / $count);
