<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Lqip;

use PHPUnit\Framework\TestCase;
use Schliesser\Imaginator\Lqip\WebpPlaceholder;

final class WebpPlaceholderTest extends TestCase
{
    /**
     * A 32x23 RGBA gradient, as decoded from a ThumbHash (float channels 0..255).
     *
     * @return list<float>
     */
    private static function rgba(int $width = 32, int $height = 23): array
    {
        $rgba = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                array_push($rgba, 255 * $x / $width, 255 * $y / $height, 127.5, 255.0);
            }
        }
        return $rgba;
    }

    protected function setUp(): void
    {
        if (!(new WebpPlaceholder())->isSupported()) {
            self::markTestSkipped('GD without WebP support');
        }
    }

    public function testEncodesTheRasterAsACompactWebpDataUri(): void
    {
        $uri = (new WebpPlaceholder())->encode(32, 23, self::rgba());

        self::assertIsString($uri);
        self::assertStringStartsWith('data:image/webp;base64,', $uri);
        // ~200 bytes instead of the ~4.2 KB uncompressed PNG the ThumbHash library writes (#21).
        self::assertLessThanOrEqual(300, strlen($uri));
        $image = imagecreatefromstring((string) base64_decode(substr($uri, strlen('data:image/webp;base64,')), true));
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame([32, 23], [imagesx($image), imagesy($image)]);
    }

    public function testKeepsTheColors(): void
    {
        $uri = (string) (new WebpPlaceholder())->encode(32, 23, self::rgba());

        $image = imagecreatefromstring((string) base64_decode(substr($uri, strlen('data:image/webp;base64,')), true));
        self::assertInstanceOf(\GdImage::class, $image);
        $center = imagecolorat($image, 16, 11);
        // Lossy, so only roughly: x=16 of 32 -> R ~128, y=11 of 23 -> G ~122, B ~128.
        self::assertEqualsWithDelta(128, ($center >> 16) & 0xFF, 24);
        self::assertEqualsWithDelta(122, ($center >> 8) & 0xFF, 24);
        self::assertEqualsWithDelta(128, $center & 0xFF, 24);
    }

    public function testProducesNothingWithoutWebpSupport(): void
    {
        // No fallback to the large PNG: no WebP support means no placeholder (#21).
        self::assertNull((new WebpPlaceholder(supported: false))->encode(32, 23, self::rgba()));
    }
}
