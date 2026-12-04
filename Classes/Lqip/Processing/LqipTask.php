<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip\Processing;

use TYPO3\CMS\Core\Resource\Processing\AbstractTask;

/**
 * FAL processing task "Imaginator.Lqip": the placeholder of one file version, stored as a small
 * `.txt` processed file holding exactly the value that gets inlined (a data URI or a CSS color; empty
 * for "no placeholder"). Being a processed file gives it the FAL lifecycle: it survives cache flushes
 * and deployments, is regenerated when the original changes, and is deleted with it.
 *
 * Configuration: `kind` (thumbhash, dominant-color) and `version`, the stored format; bumping
 * {@see self::VERSION} makes every placeholder regenerate in the new format.
 */
final class LqipTask extends AbstractTask
{
    public const TYPE = 'Imaginator.Lqip';
    /** 2: ThumbHash as a ~200 byte WebP data URI instead of a ~5 KB PNG (#21). */
    public const VERSION = 2;

    public function getType(): string
    {
        return 'Imaginator';
    }

    public function getName(): string
    {
        return 'Lqip';
    }

    public function getTargetFileExtension(): string
    {
        return 'txt';
    }

    public function getTargetFileName(): string
    {
        return 'lqip_' . $this->getSourceFile()->getNameWithoutExtension()
            . '_' . $this->getConfigurationChecksum()
            . '.' . $this->getTargetFileExtension();
    }

    public function getKind(): string
    {
        return (string) ($this->configuration['kind'] ?? '');
    }
}
