<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Lqip;

use PHPUnit\Framework\TestCase;
use Schliesser\Imaginator\Lqip\CachingLqipGenerator;
use Schliesser\Imaginator\Lqip\LqipGeneratorInterface;
use Schliesser\Imaginator\Lqip\LqipUnavailable;
use Schliesser\Imaginator\Tests\Unit\Lqip\Fixtures\CountingLqipGenerator;
use Schliesser\Imaginator\Tests\Unit\Lqip\Fixtures\UsesInMemoryCache;
use Psr\Log\AbstractLogger;
use TYPO3\CMS\Core\Resource\FileInterface;

/**
 * Placeholders are computed once per file version (issue #17), not on every render.
 */
final class CachingLqipGeneratorTest extends TestCase
{
    use UsesInMemoryCache;

    private const SHA1_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SHA1_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function file(string $sha1): FileInterface
    {
        $file = $this->createStub(FileInterface::class);
        $file->method('getSha1')->willReturn($sha1);

        return $file;
    }

    private function countingGenerator(?string $result): CountingLqipGenerator
    {
        return new CountingLqipGenerator($result);
    }

    public function testComputesOncePerFileVersion(): void
    {
        $inner = $this->countingGenerator('#112233');
        $generator = new CachingLqipGenerator($inner, $this->inMemoryCache(), 'dominant-color');

        self::assertSame('#112233', $generator->generate($this->file(self::SHA1_A)));
        self::assertSame('#112233', $generator->generate($this->file(self::SHA1_A)));
        self::assertSame(1, $inner->calls);
    }

    public function testCachesTheAbsenceOfAPlaceholder(): void
    {
        // Transparent/undecodable sources yield null — that answer is just as expensive to compute.
        $inner = $this->countingGenerator(null);
        $generator = new CachingLqipGenerator($inner, $this->inMemoryCache(), 'thumbhash');

        self::assertNull($generator->generate($this->file(self::SHA1_A)));
        self::assertNull($generator->generate($this->file(self::SHA1_A)));
        self::assertSame(1, $inner->calls);
    }

    public function testRetriesAFailedGenerationAfterAboutAnHour(): void
    {
        // A failure (processing error, no WebP support, a read-only processing folder) is no answer, so
        // it is not kept for good; but retrying it on every render would redo the expensive part for
        // every image, so it is held for an hour (±10 %, so one page's entries don't expire together).
        $inner = new class implements LqipGeneratorInterface {
            public int $calls = 0;

            public function generate(FileInterface $file): ?string
            {
                $this->calls++;
                throw new LqipUnavailable('processing failed', 1764835200);
            }
        };
        $now = 1_000_000;
        $generator = new CachingLqipGenerator($inner, $this->inMemoryCache(), 'thumbhash', null, static function () use (&$now): int {
            return $now;
        });

        self::assertNull($generator->generate($this->file(self::SHA1_A)));
        self::assertNull($generator->generate($this->file(self::SHA1_A)));
        $now += 3240 - 1;
        self::assertNull($generator->generate($this->file(self::SHA1_A)));
        self::assertSame(1, $inner->calls, 'held, not retried on every render');

        $now = 1_000_000 + 3960 + 1;
        self::assertNull($generator->generate($this->file(self::SHA1_A)));
        self::assertSame(2, $inner->calls, 'retried once the hour is over');
    }

    public function testAPlaceholderReplacesAnExpiredFailure(): void
    {
        $now = 1_000_000;
        $cache = $this->inMemoryCache();
        $failing = new class implements LqipGeneratorInterface {
            public function generate(FileInterface $file): ?string
            {
                throw new LqipUnavailable('processing failed', 1764835200);
            }
        };
        $clock = static function () use (&$now): int {
            return $now;
        };
        (new CachingLqipGenerator($failing, $cache, 'thumbhash', null, $clock))->generate($this->file(self::SHA1_A));

        $now += 3960 + 1;
        $inner = $this->countingGenerator('data:image/webp;base64,AAAA');
        $generator = new CachingLqipGenerator($inner, $cache, 'thumbhash', null, $clock);

        self::assertSame('data:image/webp;base64,AAAA', $generator->generate($this->file(self::SHA1_A)));
        self::assertSame('data:image/webp;base64,AAAA', $generator->generate($this->file(self::SHA1_A)));
        self::assertSame(1, $inner->calls);
    }

    public function testLogsAnUnavailablePlaceholderAtDebugLevel(): void
    {
        // Not every cause reaches the processor's warning (e.g. a listener that makes FAL use the
        // original), so the cause is always traceable, without a warning per image and render.
        $inner = new class implements LqipGeneratorInterface {
            public function generate(FileInterface $file): ?string
            {
                throw new LqipUnavailable('processing failed', 1764835200);
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $generator = new CachingLqipGenerator($inner, $this->inMemoryCache(), 'thumbhash', $logger);

        self::assertNull($generator->generate($this->file(self::SHA1_A)));
        self::assertSame(['debug'], $logger->levels);
    }

    public function testAnyErrorOnlyCostsThePlaceholder(): void
    {
        // A placeholder is decoration: whatever goes wrong (lock backend, storage, cache), the image
        // still renders, without a placeholder, and the error is logged.
        $inner = new class implements LqipGeneratorInterface {
            public function generate(FileInterface $file): ?string
            {
                throw new \RuntimeException('storage offline', 1764835203);
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $generator = new CachingLqipGenerator($inner, $this->inMemoryCache(), 'thumbhash', $logger);

        self::assertNull($generator->generate($this->file(self::SHA1_A)));
        self::assertSame(['error'], $logger->levels);
    }

    public function testRecomputesWhenTheFileContentChanges(): void
    {
        $inner = $this->countingGenerator('#112233');
        $generator = new CachingLqipGenerator($inner, $this->inMemoryCache(), 'dominant-color');

        $generator->generate($this->file(self::SHA1_A));
        $generator->generate($this->file(self::SHA1_B));

        self::assertSame(2, $inner->calls);
    }

    public function testKindsDoNotShareEntries(): void
    {
        $cache = $this->inMemoryCache();
        $color = new CachingLqipGenerator($this->countingGenerator('#112233'), $cache, 'dominant-color');
        $hash = new CachingLqipGenerator($this->countingGenerator('data:image/png;base64,AA=='), $cache, 'thumbhash');

        self::assertSame('#112233', $color->generate($this->file(self::SHA1_A)));
        self::assertSame('data:image/png;base64,AA==', $hash->generate($this->file(self::SHA1_A)));
    }
}
