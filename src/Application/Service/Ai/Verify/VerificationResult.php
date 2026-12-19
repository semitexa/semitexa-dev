<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * Per-target outcome. `signal` holds the last non-empty line of the target's
 * output — the same trick {@see \Semitexa\Dev\Application\Service\Generation\Verifier\PostWriteLinter}
 * uses to compress a lint's verdict into one readable line.
 */
final readonly class VerificationResult
{
    public const STATUS_PASS    = 'pass';
    public const STATUS_FAIL    = 'fail';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_INCOMPLETE = 'incomplete';

    /**
     * @param list<array<string, mixed>> $diagnostics structured per-target findings
     *     (currently used by module_structure to emit one entry per
     *     {@see \Semitexa\Dev\Application\Service\Ai\Verify\Structure\ModuleStructureViolation})
     */
    public function __construct(
        public VerificationTarget $target,
        public string $status,
        public int $exitCode,
        public string $signal,
        public array $diagnostics = [],
        public bool $required = true,
        /**
         * Rule hits this project has already decided about. Beside the
         * diagnostics, never among them: they must reach a reader with their
         * reason, and must not count as violations of a run that passed.
         *
         * @var list<array<string, mixed>>
         */
        public array $accepted = [],
        /**
         * What a check that never fails the run found worth a look
         * ({@see UiFlowCheck}). Not among the diagnostics: those are the
         * run's violations, and a passing run has none.
         *
         * @var list<array<string, mixed>>
         */
        public array $warnings = [],
        /**
         * The files a skip was decided on, path => sha256 of the bytes read: a waiver holds only
         * while they stay those bytes (tk-verify-phpstan-waiver-bound-to-manifest).
         *
         * @var array<string, string>
         */
        public array $waivedOn = [],
    ) {}

    public function completed(): bool
    {
        return in_array($this->status, [self::STATUS_PASS, self::STATUS_FAIL], true);
    }
}
