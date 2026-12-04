<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\ProcessedFile;

/**
 * Loads the small (≤100 px) GD raster the placeholder generators work on — or null when the source
 * gets no placeholder (undecodable, or transparent: a placeholder behind it would shine through).
 *
 * The raster is decoded from a 100 px PNG derivative produced by TYPO3's own image processing, never
 * from the full-size original: a 24 MP JPEG costs ~100 ms and ~100 MB to decode in GD, while the
 * placeholder only needs 100×100 pixels. The derivative also makes every format the configured
 * processor understands (TIFF, HEIC, …) usable, and keeps the processor's own resource limits in
 * charge of the expensive part. PNG preserves alpha for the transparency check.
 *
 * Transparency is checked on the 100 px raster, every pixel, and only when the image can have any:
 * JPEGs cannot, and a derivative PNG without an alpha channel cannot either (ImageMagick only writes
 * one when the source has it), so opaque photos skip the scan. Downscaling averages alpha, so a tiny
 * transparent detail of a large source (thin rounded corners) can vanish at 100 px; editors can
 * switch the placeholder off per file for those.
 *
 * Without a working processor (e.g. pixels are offloaded to imgproxy and GFX processing is off),
 * the original is decoded directly — but only within a pixel budget, so an oversized or
 * decompression-bomb source can never make GD allocate gigabytes during a page render — and scaled to
 * the same 100 px raster before the same check.
 */
final class PlaceholderRaster
{
    public const MAX_DIMENSION = 100;

    /** ~16.8 MP, i.e. ~64 MB of GD true-color memory for a direct decode of the original. */
    private const MAX_DIRECT_DECODE_PIXELS = 4096 * 4096;

    public function load(FileInterface $file): ?\GdImage
    {
        $contents = $this->derivativeContents($file) ?? $this->originalContentsWithinBudget($file);
        if ($contents === null) {
            return null;
        }

        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            return null;
        }

        $raster = $this->downscale($image);
        if ($this->mayBeTransparent($file, $contents) && ImageTransparency::isPresent($raster)) {
            return null;
        }

        return $raster;
    }

    private function derivativeContents(FileInterface $file): ?string
    {
        if (!$file instanceof File) {
            return null;
        }

        $processed = $file->process(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, [
            'maxWidth' => self::MAX_DIMENSION,
            'maxHeight' => self::MAX_DIMENSION,
            'fileExtension' => 'png',
        ]);

        // Processing disabled/failed, or the original is already small enough to be used as-is.
        if ($processed->usesOriginalFile() || !$processed->isProcessed()) {
            return null;
        }

        $contents = $processed->getContents();

        return $contents !== '' ? $contents : null;
    }

    private function originalContentsWithinBudget(FileInterface $file): ?string
    {
        $contents = $file->getContents();
        if ($contents === '') {
            return null;
        }

        // Read the dimensions from the header, not from FAL metadata, so the budget holds for what
        // GD would actually allocate.
        $size = @getimagesizefromstring($contents);
        if ($size === false || $size[0] * $size[1] > self::MAX_DIRECT_DECODE_PIXELS) {
            return null;
        }

        return $contents;
    }

    /** Cheap pre-check without touching pixels: JPEGs and PNGs without alpha are opaque. */
    private function mayBeTransparent(FileInterface $file, string $contents): bool
    {
        if ($file->getMimeType() === 'image/jpeg') {
            return false;
        }

        return !str_starts_with($contents, "\x89PNG") || PngAlpha::hasAlphaChannel($contents);
    }

    /** Scale the longest edge down to MAX_DIMENSION (ThumbHash rejects anything larger). */
    private function downscale(\GdImage $image): \GdImage
    {
        // Palette images carry alpha per index; true color keeps it through the scaling.
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $longest = max($width, $height);
        if ($longest <= self::MAX_DIMENSION) {
            return $image;
        }

        $scale = self::MAX_DIMENSION / $longest;
        $scaled = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));

        return $scaled ?: $image;
    }
}
