<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

/**
 * Encodes a decoded ThumbHash raster (≤32 px) as a WebP data URI: ~200 bytes, where the ThumbHash
 * library's own PNG (uncompressed RGBA) is 4–6 KB. The placeholder is inlined into the page's
 * <style>, so this is HTML weight on every page view (issue #21).
 *
 * Quality 60 at the decoded 32 px size: visually indistinguishable from the PNG once upscaled behind
 * the image; 50 starts to band colors, higher only adds bytes. The raster is opaque (transparent
 * sources get no placeholder at all). Without GD WebP support there is no placeholder, never a
 * fallback to the large PNG.
 */
final class WebpPlaceholder
{
    private const QUALITY = 60;

    private readonly bool $supported;

    public function __construct(?bool $supported = null)
    {
        $this->supported = $supported ?? (function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false));
    }

    public function isSupported(): bool
    {
        return $this->supported;
    }

    /**
     * @param list<float|int> $rgba RGBA channels 0..255, row by row (as Thumbhash::hashToRGBA() decodes)
     */
    public function encode(int $width, int $height, array $rgba): ?string
    {
        if (!$this->supported || $width < 1 || $height < 1) {
            return null;
        }

        $image = imagecreatetruecolor($width, $height);
        $channel = static fn(float|int $value): int => max(0, min(255, (int) round($value)));
        for ($y = 0, $i = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++, $i += 4) {
                imagesetpixel($image, $x, $y, ($channel($rgba[$i] ?? 0) << 16) | ($channel($rgba[$i + 1] ?? 0) << 8) | $channel($rgba[$i + 2] ?? 0));
            }
        }

        ob_start();
        $written = imagewebp($image, null, self::QUALITY);
        $webp = (string) ob_get_clean();

        return $written && $webp !== '' ? 'data:image/webp;base64,' . base64_encode($webp) : null;
    }
}
