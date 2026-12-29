<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/** A runner that can be told how long one command may take: a whole suite is given more than a single file. */
interface TimedProcessRunner extends ProcessRunner
{
    /**
     * @param list<string> $command
     * @return array{exit: int, output: string, failure?: string}
     */
    public function runFor(float $seconds, array $command, string $cwd): array;
}
