<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Structure;

/**
 * `module_structure.job_wrong_location`: a scheduled job (`#[AsScheduledJob]`
 * / `ScheduledJobInterface`) lives under `Application/Job/<Feature>/`.
 * The rule is {@see DeclarationPlacement::scheduledJob()}; this name is kept
 * for the callers that ask for the job rule alone.
 */
final class ScheduledJobPlacement
{
    /** Module-relative home of scheduled jobs. */
    public const JOB_PATH = DeclarationPlacement::JOB_PATH;

    public function __construct(
        private readonly string $projectRoot,
    ) {}

    /**
     * @param list<string> $addedFiles project-relative paths the change being verified adds
     *
     * @return list<ModuleStructureViolation>
     */
    public function violations(DetectedModule $module, array $addedFiles = []): array
    {
        return DeclarationPlacement::scheduledJob($this->projectRoot)->violations($module, $addedFiles);
    }
}
