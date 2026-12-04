<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

/**
 * Detects whether a decoded image actually uses transparency. A placeholder (blurred preview or
 * solid color) is painted *behind* the sharp image, so for images with transparent pixels it would
 * shine through permanently — those must get no placeholder at all.
 *
 * Erring towards "transparent" is the safe direction: a false positive only drops the placeholder,
 * a false negative leaves a visible smear behind the image.
 */
final class ImageTransparency
{
    /**
     * Every pixel of a small (placeholder-sized) raster; any alpha counts.
     *
     * Downscaling averages alpha, so a small transparent area survives only as slight transparency in
     * one pixel — any non-zero alpha is a real signal. A fully opaque source resamples to exactly
     * opaque, so this yields no false positives for opaque images.
     */
    public static function isPresent(\GdImage $image): bool
    {
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (((imagecolorat($image, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
