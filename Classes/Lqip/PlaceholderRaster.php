<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\FileProcessingAspect;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Loads the small (≤100 px) GD raster the placeholder generators work on — or null when the source
 * gets no placeholder (transparent: a placeholder behind it would shine through). A source that
 * cannot be rastered right now throws {@see LqipUnavailable}, so the failure is retried later instead
 * of being stored as "no placeholder".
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

    /**
     * @return \GdImage|null null only for a transparent source: that is an answer ("no placeholder")
     * @throws LqipUnavailable when no raster can be had right now (processing failed, the original is
     *                         over the decode budget or undecodable): not an answer, so not stored
     */
    public function load(FileInterface $file): ?\GdImage
    {
        $contents = $this->derivativeContents($file) ?? $this->originalContentsWithinBudget($file);
        if ($contents === null) {
            throw new LqipUnavailable('imaginator: no raster for the placeholder of file ' . $file->getIdentifier() . ' (processing failed, and the original is empty, not an image or over the decode budget)', 1764835205);
        }

        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            throw new LqipUnavailable('imaginator: the placeholder raster of file ' . $file->getIdentifier() . ' could not be decoded', 1764835206);
        }

        $raster = $this->downscale($image);
        if ($this->mayBeTransparent($contents) && ImageTransparency::isPresent($raster)) {
            return null;
        }

        return $raster;
    }

    private function derivativeContents(FileInterface $file): ?string
    {
        if (!$file instanceof File) {
            return null;
        }

        // Processed now, never deferred: in the backend, core's DeferredBackendImageProcessor would
        // only register the derivative and leave the file to a later request.
        $context = GeneralUtility::makeInstance(Context::class);
        // No aspect means "defer" in the backend, so that is what gets restored.
        $previous = $context->hasAspect('fileProcessing') ? $context->getAspect('fileProcessing') : new FileProcessingAspect();
        $context->setAspect('fileProcessing', new FileProcessingAspect(false));
        try {
            $processed = $file->process(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, [
                'maxWidth' => self::MAX_DIMENSION,
                'maxHeight' => self::MAX_DIMENSION,
                'fileExtension' => 'png',
                // Makes the configuration (and so the processed file) the placeholder's own: deleting it
                // below never removes an identical derivative a template uses.
                'imaginator' => 'lqip',
            ]);
        } finally {
            $context->setAspect('fileProcessing', $previous);
        }

        // Processing disabled/failed, or the original is already small enough to be used as-is.
        if ($processed->usesOriginalFile() || !$processed->isProcessed()) {
            return null;
        }

        $contents = $processed->getContents();
        // Only an intermediate: the placeholder itself is stored (Imaginator.Lqip), the PNG is not
        // needed again for this file version.
        // A failed delete (driver, permissions, a listener) must not cost the raster just read: the
        // leftover intermediate is removed with the other processed files.
        try {
            $processed->delete(true);
        } catch (\Throwable) {
        }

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

    /**
     * Cheap pre-check on the decoded bytes (not the indexed MIME type, which can be wrong): JPEGs and
     * PNGs without alpha are opaque.
     */
    private function mayBeTransparent(string $contents): bool
    {
        if (str_starts_with($contents, "\xFF\xD8\xFF")) {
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
