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
    /** GD alpha runs 0 (opaque) … 127 (fully transparent); ignore near-opaque anti-aliasing noise. */
    private const ALPHA_THRESHOLD = 16;

    /** Cap the scan to a 64×64 grid so detection stays cheap on large sources. */
    private const SCAN_GRID = 64;

    /**
     * Exhaustive check for an already downscaled raster: every pixel, any alpha counts.
     *
     * Downscaling averages alpha, so a small transparent area (e.g. rounded screenshot corners)
     * survives only as slight transparency in one pixel — any non-zero alpha is a real signal. A fully
     * opaque source resamples to exactly opaque, so this yields no false positives for opaque images.
     */
    public static function isPresentInDownscaled(\GdImage $image): bool
    {
        self::promoteToTrueColor($image);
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

    /**
     * Sampled check for a full-size original: a 64×64 point grid with a noise threshold. Cheap, but
     * transparent areas smaller than the grid spacing can slip through.
     */
    public static function isPresent(\GdImage $image): bool
    {
        self::promoteToTrueColor($image);
        $width = imagesx($image);
        $height = imagesy($image);
        $stepX = max(1, intdiv($width, self::SCAN_GRID));
        $stepY = max(1, intdiv($height, self::SCAN_GRID));

        for ($y = 0; $y < $height; $y += $stepY) {
            for ($x = 0; $x < $width; $x += $stepX) {
                $alpha = (imagecolorat($image, $x, $y) >> 24) & 0x7F;
                if ($alpha > self::ALPHA_THRESHOLD) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Palette images carry alpha per index; promote to true color so imagecolorat() exposes it. */
    private static function promoteToTrueColor(\GdImage $image): void
    {
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
    }
}
