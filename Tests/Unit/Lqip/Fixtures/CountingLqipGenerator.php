<?php

declare(strict_types=1);

namespace Schliesser\Imaginator\Tests\Unit\Lqip\Fixtures;

use Schliesser\Imaginator\Lqip\LqipGeneratorInterface;
use TYPO3\CMS\Core\Resource\FileInterface;

/** Returns a fixed result and counts how often it was asked to compute one. */
final class CountingLqipGenerator implements LqipGeneratorInterface
{
    public int $calls = 0;

    public function __construct(private readonly ?string $result) {}

    public function generate(FileInterface $file): ?string
    {
        $this->calls++;

        return $this->result;
    }
}
