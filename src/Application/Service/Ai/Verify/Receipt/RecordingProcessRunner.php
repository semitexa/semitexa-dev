<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Receipt;

use Semitexa\Dev\Application\Service\Ai\Verify\ProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\TimedProcessRunner;

/**
 * Runs what it is given and remembers it: argv, cwd, exit code, a hash of the
 * output and how long it took. The receipt of an ai:verify run is built from
 * this, so it names the commands that actually ran rather than the ones the
 * plan meant to run.
 */
final class RecordingProcessRunner implements TimedProcessRunner
{
    /** @var list<array{argv: list<string>, cwd: string, exit: int, output_sha256: string, output_bytes: int, ms: int}> */
    private array $calls = [];

    public function __construct(private readonly ProcessRunner $inner) {}

    public function run(array $command, string $cwd): array
    {
        return $this->record($command, $cwd, fn (): array => $this->inner->run($command, $cwd));
    }

    public function runFor(float $seconds, array $command, string $cwd): array
    {
        return $this->record($command, $cwd, fn (): array => $this->inner instanceof TimedProcessRunner
            ? $this->inner->runFor($seconds, $command, $cwd)
            : $this->inner->run($command, $cwd));
    }

    /**
     * @param list<string> $command
     * @param \Closure(): array{exit: int, output: string, failure?: string} $run
     * @return array{exit: int, output: string, failure?: string}
     */
    private function record(array $command, string $cwd, \Closure $run): array
    {
        $started = hrtime(true);
        $result = $run();
        $this->calls[] = [
            'argv'          => $command,
            'cwd'           => $cwd,
            'exit'          => $result['exit'],
            'output_sha256' => hash('sha256', $result['output']),
            'output_bytes'  => strlen($result['output']),
            'ms'            => intdiv(hrtime(true) - $started, 1_000_000),
        ];

        return $result;
    }

    /** @return list<array{argv: list<string>, cwd: string, exit: int, output_sha256: string, output_bytes: int, ms: int}> */
    public function calls(): array
    {
        return $this->calls;
    }
}
