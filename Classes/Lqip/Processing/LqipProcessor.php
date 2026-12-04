<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Lqip\Processing;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Schliesser\Imaginator\Lqip\DominantColorGenerator;
use Schliesser\Imaginator\Lqip\LqipGeneratorInterface;
use Schliesser\Imaginator\Lqip\LqipUnavailable;
use Schliesser\Imaginator\Lqip\ThumbHashGenerator;
use TYPO3\CMS\Core\Resource\Processing\ProcessorInterface;
use TYPO3\CMS\Core\Resource\Processing\TaskInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Computes an {@see LqipTask}: runs the placeholder generator for the task's kind once and writes the
 * result into the processed `.txt` file. "No placeholder" is stored as an empty file, so it is not
 * recomputed either.
 */
final class LqipProcessor implements ProcessorInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * One warning per cause (exception code) for an environment problem (e.g. no WebP), not one per
     * image; a different cause in the same process still gets its own warning.
     *
     * @var array<int, true>
     */
    private static array $unavailableLogged = [];

    public function __construct(
        private readonly ThumbHashGenerator $thumbHash,
        private readonly DominantColorGenerator $dominantColor,
    ) {}

    public function canProcessTask(TaskInterface $task): bool
    {
        return $task instanceof LqipTask;
    }

    public function processTask(TaskInterface $task): void
    {
        if (!$task instanceof LqipTask) {
            return;
        }
        $generator = $this->generatorFor($task->getKind());
        if ($generator === null) {
            $task->setExecuted(false);
            return;
        }

        $temporaryFile = GeneralUtility::tempnam('imaginator_lqip_', '.txt');
        try {
            $placeholder = $generator->generate($task->getSourceFile()) ?? '';
            GeneralUtility::writeFile($temporaryFile, $placeholder);

            $target = $task->getTargetFile();
            $target->setName($task->getTargetFileName());
            $target->updateProperties([
                'width' => 0,
                'height' => 0,
                'size' => strlen($placeholder),
                'checksum' => $task->getConfigurationChecksum(),
            ]);
            $target->updateWithLocalFile($temporaryFile);
            $task->setExecuted(true);
        } catch (LqipUnavailable $e) {
            if (!isset(self::$unavailableLogged[$e->getCode()])) {
                self::$unavailableLogged[$e->getCode()] = true;
                $this->logger?->warning($e->getMessage());
            }
            $task->setExecuted(false);
        } catch (\Throwable $e) {
            $this->logger?->error('imaginator: storing the placeholder failed', ['exception' => $e]);
            $task->setExecuted(false);
        } finally {
            GeneralUtility::unlink_tempfile($temporaryFile);
        }
    }

    private function generatorFor(string $kind): ?LqipGeneratorInterface
    {
        return match ($kind) {
            'thumbhash' => $this->thumbHash,
            'dominant-color' => $this->dominantColor,
            default => null,
        };
    }
}
