<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\DirtyWorkspaceScanner;
use Semitexa\Dev\Application\Service\Ai\Verify\TestIntegrity\TestChangeFinding;
use Semitexa\Dev\Application\Service\Ai\Verify\TestIntegrity\TestChangeScan;
use Semitexa\Dev\Application\Service\Ai\Verify\TestIntegrity\WorkspaceRevisions;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fail when a change makes the tests check less than they did at HEAD and does
 * not say why: a test file or test removed, assertions removed, a value check
 * loosened to a shape check, a skip added, an added assertion an empty value
 * passes. ai:verify runs it whenever a
 * changed path is a test ({@see TestChangeScan}).
 *
 * A commit that is not pushed is the change too: against HEAD alone the run that
 * failed before the commit passed after it, and the push hook took that pass.
 *
 * Considered and NOT shipped: flagging a new assertion whose expected literal
 * the same change wrote into production code. MEASURED 2026-10-03 over two
 * months of this workspace, it fired in 77 of 856 commits (159 hits), and
 * nearly every one was a value a specification defines — a header name, a
 * status code, a rule identifier — that the code and the test rightly share.
 */
#[AsCommand(name: 'lint:test-integrity', description: 'Fail when a change removes or weakens test checks, or adds one an empty value passes, without saying why')]
final class LintTestIntegrityCommand extends BaseCommand
{
    /** Why this check exists, and what taught us; ai:verify prints it when the lint fails. */
    public const RATIONALE = 'Why: a red suite can be turned green by deleting or loosening the test instead of fixing the code, and "all tests pass" is then true and worthless; a reason on an added line puts the decision in the diff, where a reviewer reads it. Policy since 2026-10-03 (ep-verify-agent-false-greens); no incident on record. Measured that day: 23 of 955 test-file changes in two months lost checks. Since 2026-11-12 it also fails an added assertion an empty value passes (assertStringNotContainsString on an unread file, assertLessThan on strlen of a failed json_encode): CodeRabbit\'s most common finding that week, 7 of 7 of its findings caught, and 110 of 1215 test commits of two months would have been stopped.';

    public function __construct()
    {
        parent::__construct('lint:test-integrity');
    }

    protected function configure(): void
    {
        $this
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit one JSON envelope')
            ->addOption('path', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Workspace-relative path of the change (ai:verify passes the paths it selected); default: every uncommitted change')
            ->addOption('base', null, InputOption::VALUE_REQUIRED, 'What the change is compared with: a ref such as origin/master for a branch review (ai:verify --git-ref passes it); default: HEAD, and the last commit a remote has too')
            ->addOption('renamed-from', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'The old path of a rename in the change; paired by position with --renamed-to')
            ->addOption('renamed-to', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'The new path of that rename: it is compared with the old path at HEAD');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = $this->getProjectRoot();
        $paths = array_values(array_filter((array) $input->getOption('path'), is_string(...)));
        // Two lists paired by position: a path can contain any delimiter a
        // single OLD=>NEW value would need (review of dev#127).
        $from = array_values(array_filter((array) $input->getOption('renamed-from'), is_string(...)));
        $to = array_values(array_filter((array) $input->getOption('renamed-to'), is_string(...)));
        if (count($from) !== count($to)) {
            $output->writeln('lint:test-integrity → --renamed-from and --renamed-to must come in pairs');

            return self::FAILURE;
        }
        $renamedFrom = $to === [] ? [] : array_combine($to, $from);
        if ($paths === []) {
            foreach ((new DirtyWorkspaceScanner($root))->changedFiles() as $file) {
                $paths[] = $file['path'];
                if (isset($file['originalPath'])) {
                    $renamedFrom[$file['path']] = $file['originalPath'];
                }
            }
        }
        $base = $input->getOption('base');
        // A ref git could read as an option is no ref at all.
        if ($base !== null && (!is_string($base) || $base === '' || str_starts_with($base, '-'))) {
            $output->writeln('lint:test-integrity → --base must be a git ref, e.g. origin/master');

            return self::FAILURE;
        }
        $findings = [];
        $accepted = [];
        $compared = [];
        foreach ($base === null ? ['HEAD', WorkspaceRevisions::PUSHED] : [$base] as $ref) {
            $revisions = new WorkspaceRevisions($root, $ref);
            try {
                if ($ref === WorkspaceRevisions::PUSHED && !$revisions->differFromHead($paths)) {
                    continue;
                }
                $compared[] = $ref;
                // Nobody told us of a rename that is in a commit: git pairs the names, and an old one is read under the new.
                $renames = $ref === WorkspaceRevisions::PUSHED ? $revisions->renames($paths) : [];
                $now = array_flip($renames);
                $result = (new TestChangeScan($revisions->committed(...), $revisions->current(...)))->scan(
                    array_values(array_unique(array_map(static fn (string $path): string => $now[$path] ?? $path, $paths))),
                    $renames + $renamedFrom,
                );
            } catch (\RuntimeException $e) {
                // Could not compare, so cannot clear the change: fail, and say why.
                $output->writeln("lint:test-integrity → could not compare a changed test with {$ref}: " . $e->getMessage());

                return self::FAILURE;
            }
            // An uncommitted edit checks less than both: said once.
            foreach ($result['findings'] as $finding) {
                $findings[$finding->path . "\0" . $finding->message] ??= $finding;
            }
            foreach ($result['accepted'] as $finding) {
                $accepted[$finding->path . "\0" . $finding->message] ??= $finding;
            }
        }
        $findings = array_values($findings);
        $accepted = array_values($accepted);
        $base = implode(' or ', $compared);

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode([
                'ok'       => $findings === [],
                'findings' => array_map(static fn (TestChangeFinding $f): array => $f->toArray(), $findings),
                'accepted' => array_map(static fn (TestChangeFinding $f): array => $f->toArray(), $accepted),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

            return $findings === [] ? self::SUCCESS : self::FAILURE;
        }

        foreach ($findings as $finding) {
            $output->writeln("  {$finding->path}: {$finding->message}");
        }
        foreach ($accepted as $finding) {
            $output->writeln("  accepted {$finding->path}: {$finding->message} — {$finding->acceptedReason}");
        }
        // The last line is what ai:verify reports as the signal.
        if ($findings !== []) {
            // What to do comes first: the signal is cut at 240 characters, and
            // the finding itself is printed in full above.
            // A lost check first: it is the one a reviewer must not miss.
            usort($findings, static fn (TestChangeFinding $a, TestChangeFinding $b): int => ($a->code === TestChangeFinding::VACUOUS_ASSERTION) <=> ($b->code === TestChangeFinding::VACUOUS_ASSERTION));
            $vacuous = $findings[0]->code === TestChangeFinding::VACUOUS_ASSERTION;
            // The count is of the findings the sentence describes (review, dev#247).
            $described = count(array_filter($findings, static fn (TestChangeFinding $f): bool => ($f->code === TestChangeFinding::VACUOUS_ASSERTION) === $vacuous));
            $output->writeln(sprintf(
                $vacuous
                    ? 'lint:test-integrity → %1$d assertion(s) the change wrote pass on an empty value: show the value holds something first, or say why on an added line // %3$s <reason>; first %4$s: %5$s'
                    : 'lint:test-integrity → %d test change(s) check less than %s: restore the checks, or say why on an added line // %s <reason>; first %s: %s',
                $described,
                $base,
                TestChangeScan::MARKER,
                $findings[0]->path,
                $findings[0]->message,
            ));

            return self::FAILURE;
        }
        $output->writeln($accepted === []
            ? "lint:test-integrity → no test checks less than {$base}"
            : sprintf('lint:test-integrity → %d weakening(s) accepted with a reason in the diff: %s', count($accepted), $accepted[0]->acceptedReason));

        return self::SUCCESS;
    }
}
