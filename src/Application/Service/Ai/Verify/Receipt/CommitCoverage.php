<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Receipt;

use Semitexa\Dev\Application\Service\Ai\Verify\BacklogPaths;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\DirtyWorkspaceScanner;
use Semitexa\Dev\Application\Service\Ai\Verify\UnselectedChanges;
use Semitexa\Dev\Application\Service\InheritedGit;

/**
 * Is a commit the change a receipt vouches for?
 *
 * A receipt names the bytes its run checked. A commit made after it can carry
 * more files than that, or other bytes for the same files (an edit after the
 * run, a hunk staged from somewhere else), and the receipt said nothing about
 * either: `--files=A` passed, A and B were committed. This compares the commit
 * with the receipt, file by file: every file the commit adds or changes must be
 * one the run checked, with the bytes the run checked. A deletion has no bytes
 * left for a check to read and is not asked about, with one exception:
 * lint:test-integrity asks why a test went, so the run must have been told of it,
 * by the name it had. The backlog ({@see BacklogPaths}) a project commits beside
 * its code is not asked about either: it is not code. A file no check of the run read passes, for
 * no run could do better on it, and is named under `unread`.
 *
 * Each workspace repository a receipt touches is its own git repository, so the
 * revision is resolved in each (HEAD, a sha, a branch); one it does not name a
 * commit in is reported, never taken as "nothing committed".
 */
final readonly class CommitCoverage
{
    public function __construct(private string $projectRoot) {}

    /**
     * What a run answers for, by name: every file of the change, and a renamed test under its old
     * name too, since that is how the commit takes it away.
     *
     * @param list<ChangedFile> $changed
     * @return list<string>
     */
    public static function names(array $changed): array
    {
        $names = [];
        foreach ($changed as $file) {
            $names[] = $file->path;
            if (self::isTest((string) $file->originalPath)) {
                $names[] = (string) $file->originalPath;
            }
        }

        return $names;
    }

    /**
     * The tests a commit takes away, deleted or renamed, by the names they had.
     *
     * @param string $prefix the repository in the workspace, '' for the project root
     * @return list<string> workspace-relative
     */
    public function testsTakenAway(string $prefix, string $sha): array
    {
        $prefix = rtrim($prefix, '/');
        $repository = (new DirtyWorkspaceScanner($this->projectRoot))->repositories()[$prefix] ?? null;
        $asked = $repository === null ? [] : $this->asked($repository, $sha) ?? [];

        return array_map(static fn (string $path): string => $prefix === '' ? $path : $prefix . '/' . $path, array_map('strval', array_keys($asked, false, true)));
    }

    /**
     * @param array<string, ?string> $tree   the receipt's tree: path => sha256 of what the run checked
     * @param list<string>           $unread the files of it no check read
     * @return array{revision: string, commits: array<string, string>, unresolved: list<string>, unchecked: list<string>, differs: list<string>, unread: list<string>}
     */
    public function of(array $tree, string $revision, array $unread = []): array
    {
        $byNoCheck = array_flip(array_map(UnselectedChanges::normalize(...), $unread));
        $unread = [];
        // Keyed as the scanner and git write paths: ./a, a//b and a/../b are one file.
        $normalized = [];
        foreach ($tree as $path => $hash) {
            $normalized[UnselectedChanges::normalize((string) $path)] = $hash;
        }
        $tree = $normalized;
        $scanner = new DirtyWorkspaceScanner($this->projectRoot);
        $repositories = $scanner->repositories();
        $touched = [];
        foreach (array_keys($tree) as $path) {
            $repo = UnselectedChanges::repositoryOf((string) $path, array_keys($repositories));
            if ($repo !== null) {
                $touched[$repo] = $repositories[$repo];
            }
        }
        ksort($touched);

        $commits = [];
        $unresolved = [];
        $unchecked = [];
        $differs = [];
        foreach ($touched as $prefix => $absolute) {
            $sha = trim((string) $this->git($absolute, ['rev-parse', '--verify', '--quiet', $revision . '^{commit}']));
            $asked = preg_match('/\A[0-9a-f]{40,64}\z/', $sha) === 1 ? $this->asked($absolute, $sha) : null;
            if ($asked === null) {
                $unresolved[] = $prefix === '' ? '(project root)' : $prefix;
                continue;
            }
            $commits[$prefix === '' ? '(project root)' : $prefix] = $sha;
            foreach ($asked as $relative => $there) {
                $path = $prefix === '' ? (string) $relative : $prefix . '/' . $relative;
                // The backlog committed beside the code is not code: no run is asked to have read it.
                if (BacklogPaths::holds($path)) {
                    continue;
                }
                if (!array_key_exists($path, $tree)) {
                    $unchecked[] = $path;
                    continue;
                }
                $blob = $there ? $this->git($absolute, ['show', $sha . ':' . $relative]) : null;
                if ($there ? $blob === null || hash('sha256', $blob) !== $tree[$path] : $tree[$path] !== null) {
                    $differs[] = $path;
                } elseif (isset($byNoCheck[$path])) {
                    $unread[] = $path;
                }
            }
        }
        sort($unchecked);
        sort($differs);
        sort($unread);

        return ['revision' => $revision, 'commits' => $commits, 'unresolved' => $unresolved, 'unchecked' => $unchecked, 'differs' => $differs, 'unread' => $unread];
    }

    /**
     * What a run has to answer for in this commit: each file it adds or changes, and each test it
     * takes away.
     *
     * @return array<string, bool>|null repository-relative path => whether the commit leaves it there; null when git cannot list it
     */
    private function asked(string $repository, string $sha): ?array
    {
        // A merge lists its changes against its first parent (-m --first-parent):
        // the plain listing is empty for one. A listing git cannot give is
        // the repository unresolved, never "nothing committed".
        $commit = $this->listed($repository, $sha, '-m', '--first-parent');
        if ($commit === null) {
            return null;
        }
        [$parents, $files] = $commit;
        // What a merged branch took away its own commits are asked about. The merge itself took away
        // what git's own merge of the two would have kept; where git makes none (before 2.36, or of
        // more than two), every test gone since the first parent.
        $gone = $parents === 2 ? $this->listed($repository, $sha, '--remerge-diff')[1] ?? $files : $files;

        return array_filter($files)
            + array_filter($gone, static fn (bool $there, int|string $path): bool => !$there && self::isTest((string) $path), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param string ...$against what git compares the commit with
     * @return array{int, array<string, bool>}|null how many parents the commit has, and each file that
     *     differs => whether the commit leaves it there; null when git cannot list them
     */
    private function listed(string $repository, string $sha, string ...$against): ?array
    {
        // Without the signature a developer's git may be set to print first (log.showSignature). The
        // commit and its parents are the answer's first word: some of git's failures end with 0.
        $listing = (string) $this->git($repository, ['show', '--no-show-signature', '--format=%H %P', '--name-status', '--no-renames', ...array_values($against), '-z', $sha]);
        if (preg_match('/\A[0-9a-f]{40,64}((?: [0-9a-f]{40,64})*) ?\0(?:\n(.*))?\z/s', $listing, $commit) !== 1) {
            return null;
        }
        $files = [];
        $fields = explode("\0", rtrim($commit[2] ?? '', "\0"));
        for ($i = 0; $i + 1 < count($fields); $i += 2) {
            $files[$fields[$i + 1]] = $fields[$i] !== 'D';
        }

        return [substr_count($commit[1], ' '), $files];
    }

    private static function isTest(string $path): bool
    {
        return str_ends_with($path, 'Test.php');
    }

    /**
     * Git's output, byte for byte, or null when git failed: an empty answer and
     * no answer are different things here.
     *
     * @param list<string> $args
     */
    private function git(string $repository, array $args): ?string
    {
        InheritedGit::forget();
        // Read-only, scoped to this one repository (see DirtyWorkspaceScanner::statusOf).
        $proc = proc_open(['git', '-C', $repository, '-c', 'safe.directory=' . $repository, ...$args], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($proc) === 0 && is_string($out) ? $out : null;
    }
}
