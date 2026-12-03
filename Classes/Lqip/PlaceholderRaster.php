<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\ProcessedFile;

/**
 * Loads the small (≤100 px) GD raster the placeholder generators work on.
 *
 * The raster is decoded from a tiny PNG derivative produced by TYPO3's own image processing, never
 * from the full-size original: a 24 MP JPEG costs ~100 ms and ~100 MB to decode in GD, while the
 * placeholder only needs 100×100 pixels. The derivative also makes every format the configured
 * processor understands (TIFF, HEIC, …) usable, and keeps the processor's own resource limits in
 * charge of the expensive part. PNG preserves alpha, so transparency detection keeps working.
 *
 * Without a working processor (e.g. pixels are offloaded to imgproxy and GFX processing is off),
 * the original is decoded directly — but only within a pixel budget, so an oversized or
 * decompression-bomb source can never make GD allocate gigabytes during a page render.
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
        // Palette images carry alpha per index; promote to true color so imagecolorat() exposes it.
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        return $this->downscale($image);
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

    /** Scale the longest edge down to MAX_DIMENSION (ThumbHash rejects anything larger). */
    private function downscale(\GdImage $image): \GdImage
    {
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
