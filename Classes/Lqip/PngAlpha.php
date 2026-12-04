<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

/**
 * Reads from a PNG's chunk headers whether it can hold transparent pixels at all, without decoding
 * it: an alpha color type (grayscale + alpha, RGBA) or a tRNS chunk (palette alpha / color key).
 *
 * ImageMagick only writes an alpha channel when the source has one, so for the placeholder
 * derivative "no alpha channel" means "opaque": the per-pixel transparency scan can be skipped.
 * Anything unreadable counts as "may be transparent": the safe answer only costs the scan.
 */
final class PngAlpha
{
    private const SIGNATURE = "\x89PNG\r\n\x1A\n";
    private const COLOR_TYPES_WITH_ALPHA = [4, 6];

    public static function hasAlphaChannel(string $png): bool
    {
        // Signature (8) + IHDR length/type (8) + width/height (8) + bit depth (1) + color type (1).
        if (strlen($png) < 26 || !str_starts_with($png, self::SIGNATURE) || substr($png, 12, 4) !== 'IHDR') {
            return true;
        }
        if (in_array(ord($png[25]), self::COLOR_TYPES_WITH_ALPHA, true)) {
            return true;
        }
        // tRNS must precede the first IDAT; walk the chunk headers up to there.
        $offset = 8;
        $length = strlen($png);
        while ($offset + 8 <= $length) {
            $chunkLength = unpack('N', substr($png, $offset, 4))[1] ?? 0;
            $type = substr($png, $offset + 4, 4);
            if ($type === 'tRNS') {
                return true;
            }
            if ($type === 'IDAT' || $type === 'IEND') {
                return false;
            }
            // Length + type + data + CRC.
            $offset += 12 + $chunkLength;
        }
        return true;
    }
}
