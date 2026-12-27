<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\CoverageGap;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;

final class CoverageGapTest extends TestCase
{
    #[Test]
    public function a_file_only_a_structural_check_selected_is_named_unchecked(): void
    {
        $gap = $this->gap($this->plan(
            [$this->file('src/A.php', ChangedFile::KIND_SERVICE), $this->file('docs/run.sh', ChangedFile::KIND_NON_PHP)],
            [
                $this->target(VerificationTarget::TYPE_SYNTAX, ['src/A.php']),
                $this->target(VerificationTarget::TYPE_MODULE_STRUCTURE, ['src/A.php', 'docs/run.sh']),
            ],
        ));

        self::assertSame([['path' => 'docs/run.sh', 'kind' => ChangedFile::KIND_NON_PHP]], $gap->toArray()['unchecked_files']);
        self::assertSame('2 checks over 2 changed files; no check read 1 of them: docs/run.sh', $gap->headline());
        // Something was read: the pass stands, with the gap beside it.
        self::assertSame('pass', $gap->adjust('pass'));
    }

    #[Test]
    public function the_index_check_reads_the_index_and_nothing_else(): void
    {
        // A commit of only this file came back `incomplete`, its check green.
        $index = 'packages/semitexa-dev/resources/capability-index.json';
        $gap = $this->gap($this->plan(
            [$this->file($index, ChangedFile::KIND_NON_PHP), $this->file('packages/a/src/A.php', ChangedFile::KIND_SERVICE)],
            [$this->target(VerificationTarget::TYPE_CAPABILITY_INDEX, [$index, 'packages/a/src/A.php'])],
        ));

        self::assertSame(['packages/a/src/A.php'], array_column($gap->toArray()['unchecked_files'], 'path'));
    }

    #[Test]
    public function the_index_of_a_project_is_the_same_file_under_vendor(): void
    {
        $gap = $this->gap($this->plan(
            [$this->file('vendor/semitexa/dev/resources/capability-index.json', ChangedFile::KIND_NON_PHP)],
            [$this->target(VerificationTarget::TYPE_CAPABILITY_INDEX, ['packages/a/src/A.php'])],
        ));

        self::assertSame([], $gap->unchecked);
    }

    #[Test]
    public function a_file_of_that_name_in_another_package_is_not_the_index(): void
    {
        $other = 'packages/semitexa-core/resources/capability-index.json';
        $gap = $this->gap($this->plan(
            [$this->file($other, ChangedFile::KIND_NON_PHP)],
            [$this->target(VerificationTarget::TYPE_CAPABILITY_INDEX, ['packages/a/src/A.php'])],
        ));

        self::assertSame([$other], array_column($gap->toArray()['unchecked_files'], 'path'));
    }

    #[Test]
    public function a_pass_over_a_change_no_check_could_read_is_incomplete(): void
    {
        // Measured 2026-10-01: .md/.sh/.js changes planned module_structure
        // alone and reported `pass`.
        $gap = $this->gap($this->plan(
            [$this->file('assets/app.js', ChangedFile::KIND_CLIENT_SCRIPT)],
            [$this->target(VerificationTarget::TYPE_MODULE_STRUCTURE, ['assets/app.js'])],
        ));

        self::assertSame('incomplete', $gap->adjust('pass'));
        self::assertSame('incomplete', $gap->adjust('skipped'));
        // A failure is still the more important thing to say.
        self::assertSame('fail', $gap->adjust('fail'));
    }

    #[Test]
    public function every_file_read_says_so_and_changes_nothing(): void
    {
        $gap = $this->gap($this->plan(
            [$this->file('src/A.php', ChangedFile::KIND_SERVICE)],
            [$this->target(VerificationTarget::TYPE_PHPUNIT, ['src/A.php'])],
        ));

        self::assertSame([], $gap->unchecked);
        self::assertSame('1 check over 1 changed file; every file was read by at least one check', $gap->headline());
        self::assertSame('pass', $gap->adjust('pass'));
    }

    #[Test]
    public function a_directory_is_a_structure_request_not_an_unread_file(): void
    {
        // `ai:verify --all` hands package roots; module_structure IS their check.
        $root = sys_get_temp_dir() . '/coverage-gap-dir-' . getmypid();
        @mkdir($root . '/packages/semitexa-x', 0777, true);
        $plan = $this->plan(
            [$this->file('packages/semitexa-x', ChangedFile::KIND_NON_PHP)],
            [$this->target(VerificationTarget::TYPE_MODULE_STRUCTURE, ['packages/semitexa-x'])],
        );

        $gap = CoverageGap::of($plan, self::ran($plan), $root);
        @rmdir($root . '/packages/semitexa-x');
        @rmdir($root . '/packages');
        @rmdir($root);

        self::assertSame([], $gap->unchecked);
        self::assertSame('pass', $gap->adjust('pass'));
    }

    #[Test]
    public function a_deleted_file_has_nothing_left_to_read(): void
    {
        $gap = $this->gap($this->plan(
            [$this->file('src/Gone.php', ChangedFile::KIND_SERVICE, ChangedFile::STATUS_DELETED)],
            [$this->target(VerificationTarget::TYPE_MODULE_STRUCTURE, ['src/Gone.php'])],
        ));

        self::assertSame([], $gap->unchecked);
        self::assertSame('pass', $gap->adjust('pass'));
    }

    #[Test]
    public function a_check_that_was_skipped_read_nothing(): void
    {
        // docs:lint is planned for a .md change, and skipped where semitexa/docs
        // is not installed: the page was never read (review of dev#126).
        $gap = $this->gap(
            $this->plan(
                [$this->file('docs/guide.md', ChangedFile::KIND_NON_PHP)],
                [new VerificationTarget(VerificationTarget::TYPE_DOCS, 'docs:claims', 'test', ['docs/guide.md'], 'docs:lint')],
            ),
            ['docs:claims' => VerificationResult::STATUS_SKIPPED],
        );

        self::assertSame([['path' => 'docs/guide.md', 'kind' => ChangedFile::KIND_NON_PHP]], $gap->toArray()['unchecked_files']);
        self::assertSame('incomplete', $gap->adjust('skipped'));
    }

    #[Test]
    public function a_check_that_failed_did_read_the_file(): void
    {
        $gap = $this->gap(
            $this->plan([$this->file('src/A.php', ChangedFile::KIND_SERVICE)], [$this->target(VerificationTarget::TYPE_SYNTAX, ['src/A.php'])]),
            [VerificationTarget::TYPE_SYNTAX . ':x' => VerificationResult::STATUS_FAIL],
        );

        self::assertSame([], $gap->unchecked);
    }

    /** A test was planned for both: for the class because it reads it, for the script because it says its name. */
    #[Test]
    public function a_file_that_brought_a_check_by_its_name_alone_is_not_read_by_it(): void
    {
        $gap = $this->gap($this->plan(
            [$this->file('src/A.php', ChangedFile::KIND_SERVICE), $this->file('js/a.cjs', ChangedFile::KIND_NON_PHP)],
            [new VerificationTarget(VerificationTarget::TYPE_PHPUNIT, 'phpunit:ATest', 'test', ['src/A.php', 'js/a.cjs'], namedOnly: ['js/a.cjs'])],
        ));

        self::assertSame([['path' => 'js/a.cjs', 'kind' => ChangedFile::KIND_NON_PHP]], $gap->toArray()['unchecked_files']);
    }

    #[Test]
    public function the_var_artifact_lint_reads_a_path_not_a_file(): void
    {
        $gap = $this->gap($this->plan(
            [$this->file('var/e2e-proof/shot.png', ChangedFile::KIND_NON_PHP)],
            [new VerificationTarget(VerificationTarget::TYPE_LINT, 'lint:var-artifacts', 'test', ['var/e2e-proof/shot.png'], 'lint:var-artifacts')],
        ));

        self::assertSame([['path' => 'var/e2e-proof/shot.png', 'kind' => ChangedFile::KIND_NON_PHP]], $gap->toArray()['unchecked_files']);
        self::assertSame('incomplete', $gap->adjust('pass'));
    }

    /**
     * @param list<ChangedFile>        $files
     * @param list<VerificationTarget> $targets
     */
    private function plan(array $files, array $targets): VerificationPlan
    {
        return new VerificationPlan(VerificationPlan::SCOPE_STANDARD, VerificationPlan::SCOPE_STANDARD, $files, $targets);
    }

    /**
     * @param array<string, string> $statusById target id => result status; every other target passed
     */
    private function gap(VerificationPlan $plan, array $statusById = []): CoverageGap
    {
        return CoverageGap::of($plan, self::ran($plan, $statusById), sys_get_temp_dir() . '/coverage-gap-test-' . getmypid());
    }

    /**
     * @param array<string, string> $statusById
     * @return list<VerificationResult>
     */
    private static function ran(VerificationPlan $plan, array $statusById = []): array
    {
        return array_map(
            static fn (VerificationTarget $t): VerificationResult => new VerificationResult($t, $statusById[$t->id] ?? VerificationResult::STATUS_PASS, 0, ''),
            $plan->targets,
        );
    }

    private function file(string $path, string $kind, string $status = ChangedFile::STATUS_MODIFIED): ChangedFile
    {
        return new ChangedFile($path, $kind, $status);
    }

    /**
     * @param list<string> $triggeredBy
     */
    private function target(string $type, array $triggeredBy): VerificationTarget
    {
        return new VerificationTarget($type, $type . ':x', 'test', $triggeredBy);
    }
}
