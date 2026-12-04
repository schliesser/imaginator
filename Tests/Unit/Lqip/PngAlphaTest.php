<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Lqip;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Schliesser\Imaginator\Lqip\PngAlpha;

final class PngAlphaTest extends TestCase
{
    private const COLOR_GRAY = 0;
    private const COLOR_RGB = 2;
    private const COLOR_PALETTE = 3;
    private const COLOR_GRAY_ALPHA = 4;
    private const COLOR_RGBA = 6;

    /** @return iterable<string, array{string, bool}> */
    public static function pngs(): iterable
    {
        yield 'RGB' => [self::png(self::COLOR_RGB), false];
        yield 'grayscale' => [self::png(self::COLOR_GRAY), false];
        yield 'palette' => [self::png(self::COLOR_PALETTE, ['PLTE']), false];
        yield 'RGBA' => [self::png(self::COLOR_RGBA), true];
        yield 'grayscale + alpha' => [self::png(self::COLOR_GRAY_ALPHA), true];
        yield 'palette with tRNS' => [self::png(self::COLOR_PALETTE, ['PLTE', 'tRNS']), true];
        yield 'RGB with tRNS color key' => [self::png(self::COLOR_RGB, ['tRNS']), true];
        yield 'tRNS after IDAT is ignored (invalid there)' => [self::png(self::COLOR_RGB, [], ['tRNS']), false];
    }

    #[DataProvider('pngs')]
    public function testReportsWhetherThePngCanHoldTransparentPixels(string $png, bool $expected): void
    {
        self::assertSame($expected, PngAlpha::hasAlphaChannel($png));
    }

    public function testTreatsAnythingButAPngAsPossiblyTransparent(): void
    {
        // Unknown means "scan the pixels": a false positive only costs the scan.
        self::assertTrue(PngAlpha::hasAlphaChannel("\xFF\xD8\xFF\xE0 not a png"));
        self::assertTrue(PngAlpha::hasAlphaChannel(''));
        self::assertTrue(PngAlpha::hasAlphaChannel(substr(self::png(self::COLOR_RGB), 0, 20)));
    }

    /**
     * A structurally valid PNG chunk stream: signature, IHDR (1x1, 8 bit, the color type), the given
     * chunks, IDAT, the chunks after IDAT, IEND. Chunk payloads are dummies; only the layout matters.
     *
     * @param list<string> $before
     * @param list<string> $after
     */
    private static function png(int $colorType, array $before = [], array $after = []): string
    {
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data
            . pack('N', crc32($type . $data));
        $png = "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', 1, 1, 8, $colorType, 0, 0, 0));
        foreach ($before as $type) {
            $png .= $chunk($type, "\x00\x00\x00");
        }
        $png .= $chunk('IDAT', "\x78\x9C\x63\x00\x00\x00\x01\x00\x01");
        foreach ($after as $type) {
            $png .= $chunk($type, "\x00\x00\x00");
        }
        return $png . $chunk('IEND', '');
    }
}
