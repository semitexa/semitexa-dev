<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * The phpunit target of a changed test file.
 *
 * Targets are keyed by the test's class name, its file's basename. A target
 * already planned under that name may run this very file (the reader of a
 * changed ratchet record, or a class and its test changed together): the
 * changed test then joins its triggeredBy, so the coverage report counts it as
 * read. A `??=` used to leave that target alone, and in the order the planner
 * gets paths (sorted, resources/ before tests/) the changed test was named by
 * no target (semitexa-dev#286).
 *
 * A same-named test of another package (RetryPolicyTest in core and in
 * scheduler) is another file. Merged into the first target it would replace
 * that target's file, so only one of them ran while both counted as read. It
 * gets a target of its own, keyed by its path, and each names only itself.
 *
 * found() plans a test the planner FOUND for a changed class (by its name, or
 * because it imports the class) the same way: two such files that share a
 * class name (SearchConfigTest twice in semitexa-search) used to be one
 * target, and only one of them ran (tk-verify-plans-one-of-two-same-named-tests).
 * The first keeps the class-name key and id a proof claim names; the other is
 * keyed by its path.
 *
 * named() plans a test that says the name of a changed file with no class in it
 * the same way. What it says may be a comment, so the file does not count as
 * read by it, unless something else brought this test for that file too.
 */
final class ChangedTestTargets
{
    private const REASON = 'test file changed — running it directly';

    /**
     * @param array<string, VerificationTarget> $phpunitTargets
     *
     * @return array<string, VerificationTarget>
     */
    public static function with(ChangedFile $file, string $className, array $phpunitTargets): array
    {
        $planned = $phpunitTargets[$className] ?? null;
        if ($planned !== null && $planned->filePath !== null && $planned->filePath !== $file->path) {
            // found() may have planned this path already, for the class beside
            // it: the changed test joins its triggers, so it counts as read.
            $phpunitTargets[$file->path] = self::target($phpunitTargets[$file->path] ?? null, $file->path, self::REASON, $file->path, $file->path, $className);

            return $phpunitTargets;
        }
        $phpunitTargets[$className] = self::target($planned, $className, self::REASON, $file->path, $file->path, $className);

        return $phpunitTargets;
    }

    /**
     * @param array<string, VerificationTarget> $phpunitTargets
     *
     * @return array<string, VerificationTarget>
     */
    public static function found(string $testPath, string $testClass, string $changedPath, string $reason, array $phpunitTargets, bool $byName = false): array
    {
        $planned = $phpunitTargets[$testClass] ?? null;
        $key = $planned !== null && $planned->filePath !== null && $planned->filePath !== $testPath ? $testPath : $testClass;
        $existing = $phpunitTargets[$key] ?? null;
        $phpunitTargets[$key] = self::target($existing, $key, $reason, $changedPath, $existing->filePath ?? $testPath, $testClass, $byName);

        return $phpunitTargets;
    }

    /**
     * @param array<string, VerificationTarget> $phpunitTargets
     *
     * @return array<string, VerificationTarget>
     */
    public static function named(string $testPath, string $changedPath, string $name, array $phpunitTargets): array
    {
        return self::found($testPath, basename($testPath, '.php'), $changedPath, 'a test names ' . $name, $phpunitTargets, byName: true);
    }

    /** A target for one more changed file: a new one under this key, or the one planned already with the file among its triggers. */
    private static function target(?VerificationTarget $planned, string $key, string $reason, string $changedPath, string $filePath, string $className, bool $byName = false): VerificationTarget
    {
        $triggeredBy = $planned !== null ? $planned->triggeredBy : [];
        $namedOnly = $planned !== null ? $planned->namedOnly : [];

        return new VerificationTarget(
            type: VerificationTarget::TYPE_PHPUNIT,
            id: $planned !== null ? $planned->id : 'phpunit:' . $key,
            reason: $planned !== null ? $planned->reason : $reason,
            triggeredBy: array_values(array_unique([...$triggeredBy, $changedPath])),
            filePath: $filePath,
            testFilter: $className,
            namedOnly: match (true) {
                !$byName => array_values(array_diff($namedOnly, [$changedPath])),
                in_array($changedPath, $triggeredBy, true) => $namedOnly,
                default => [...$namedOnly, $changedPath],
            },
        );
    }
}
