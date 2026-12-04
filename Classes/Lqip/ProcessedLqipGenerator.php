<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip;

use Schliesser\Imaginator\Lqip\Processing\LqipTask;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileInterface;

/**
 * Reads the placeholder stored as an {@see LqipTask} processed file, generating it on first use.
 * Once stored, a read is one `sys_file_processedfile` lookup plus one small file read: the image is
 * never decoded again for this file version.
 */
final class ProcessedLqipGenerator implements LqipGeneratorInterface
{
    public function __construct(
        private readonly string $kind,
        private readonly LockFactory $lockFactory,
    ) {}

    public function generate(FileInterface $file): ?string
    {
        if (!$file instanceof File) {
            return null;
        }

        // One request generates, a concurrent one waits and then reads the stored result (no duplicate
        // sys_file_processedfile rows, no race on the intermediate derivative).
        $lock = $this->lockFactory->createLocker('imaginator-lqip-' . $file->getUid() . '-' . $this->kind);
        $lock->acquire();
        try {
            $processed = $file->process(LqipTask::TYPE, ['kind' => $this->kind, 'version' => LqipTask::VERSION]);
        } finally {
            $lock->release();
            // One lock file per image would otherwise pile up in var/lock forever.
            $lock->destroy();
        }
        if ($processed->usesOriginalFile() || !$processed->isProcessed()) {
            throw new LqipUnavailable('imaginator: the placeholder of file ' . $file->getUid() . ' could not be generated', 1764835201);
        }

        $placeholder = $processed->getContents();

        return $placeholder !== '' ? $placeholder : null;
    }
}
