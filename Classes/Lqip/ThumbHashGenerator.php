<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use Thumbhash\Thumbhash;
use TYPO3\CMS\Core\Resource\FileInterface;

/**
 * Default placeholder: a ~25-byte ThumbHash decoded server-side to a small blurred preview and
 * inlined as a data-URI. Rendered as a cover background behind the sharp image.
 */
final class ThumbHashGenerator implements LqipGeneratorInterface
{
    public function __construct(
        private readonly PlaceholderRaster $raster,
    ) {}

    public function generate(FileInterface $file): ?string
    {
        $image = $this->raster->load($file);
        if ($image === null) {
            return null;
        }
        // A blurred preview behind a transparent image would shine through its transparent pixels.
        if (ImageTransparency::isPresent($image)) {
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

        return Thumbhash::toDataURL(Thumbhash::RGBAToHash($width, $height, $rgba));
    }
}
