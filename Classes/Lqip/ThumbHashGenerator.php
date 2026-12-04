<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use Thumbhash\Thumbhash;
use TYPO3\CMS\Core\Resource\FileInterface;

/**
 * Default placeholder: a ~25-byte ThumbHash decoded server-side to a small blurred preview and
 * inlined as a compact WebP data URI ({@see WebpPlaceholder}). Rendered as a cover background behind
 * the sharp image. Requires GD with WebP support; without it there is no placeholder (and a
 * warning in the log), but nothing is stored, so placeholders appear once WebP is available.
 */
final class ThumbHashGenerator implements LqipGeneratorInterface
{
    public function __construct(
        private readonly PlaceholderRaster $raster,
        private readonly WebpPlaceholder $webp,
    ) {}

    public function generate(FileInterface $file): ?string
    {
        // Checked first: without WebP there is no placeholder, so the image is not even decoded.
        if (!$this->webp->isSupported()) {
            // Not stored as "no placeholder": once WebP support is installed, placeholders appear
            // (within the hour a failure is held, or at once after a cache flush).
            throw new LqipUnavailable('imaginator: the "thumbhash" placeholder needs PHP GD with WebP support', 1764835202);
        }

        $image = $this->raster->load($file);
        if ($image === null) {
            return null;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $rgba = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($image, $x, $y);
                $rgba[] = ($color >> 16) & 0xFF;
                $rgba[] = ($color >> 8) & 0xFF;
                $rgba[] = $color & 0xFF;
                // GD alpha is 0 (opaque) .. 127 (transparent); ThumbHash wants 0..255 opacity.
                $rgba[] = 255 - (int) round((($color >> 24) & 0x7F) * (255 / 127));
            }
        }

        $preview = Thumbhash::hashToRGBA(Thumbhash::RGBAToHash($width, $height, $rgba));

        // The library returns its decoded size and channels as floats.
        return $this->webp->encode((int) round($preview['w']), (int) round($preview['h']), $preview['rgba']);
    }
}
