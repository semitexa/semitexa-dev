<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Receipt;

use Semitexa\Dev\Application\Service\Ai\Verify\BacklogPaths;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\DirtyWorkspaceScanner;
use Semitexa\Dev\Application\Service\Ai\Verify\UnselectedChanges;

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
 * its code is not asked about either: it is not code.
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
     * @param array<string, ?string> $tree the receipt's tree: path => sha256 of what the run checked
     * @return array{revision: string, commits: array<string, string>, unresolved: list<string>, unchecked: list<string>, differs: list<string>}
     */
    public function of(array $tree, string $revision): array
    {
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
                }
            }
        }
        sort($unchecked);
        sort($differs);

        return ['revision' => $revision, 'commits' => $commits, 'unresolved' => $unresolved, 'unchecked' => $unchecked, 'differs' => $differs];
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
        // Without the signature a developer's git may be set to print before it (log.showSignature).
        $listing = $this->git($repository, ['show', '--no-show-signature', '--format=', '--name-status', '--no-renames', '-m', '--first-parent', '-z', $sha]);
        if ($listing === null) {
            return null;
        }
        $asked = [];
        $parents = null;
        $fields = explode("\0", rtrim($listing, "\0"));
        for ($i = 0; $i + 1 < count($fields); $i += 2) {
            [$there, $path] = [$fields[$i] !== 'D', $fields[$i + 1]];
            if (!$there) {
                if (!self::isTest($path)) {
                    continue;
                }
                $parents ??= explode(' ', trim((string) $this->git($repository, ['rev-list', '--parents', '-n', '1', $sha])));
                foreach (array_slice($parents, 2) as $side) {
                    if ($this->tookAway($side, $repository, $parents[1], $path)) {
                        continue 2;
                    }
                }
            }
            $asked[$path] = $there;
        }

        return $asked;
    }

    /**
     * Whether a merged side took the test away: the first parent has it as it was when the two
     * parted, and the side ends without it. Then a commit of the side's own is asked about it. Any
     * other test the merge leaves out, written or changed since or still on that side, it takes
     * away itself.
     */
    private function tookAway(string $side, string $repository, string $first, string $path): bool
    {
        $at = fn (string $commit): ?string => $this->git($repository, ['--literal-pathspecs', 'ls-tree', $commit, '--', $path]);
        $there = $at($first);

        return $there !== null && $at($side) === ''
            && $at(trim((string) $this->git($repository, ['merge-base', $first, $side]))) === $there;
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
