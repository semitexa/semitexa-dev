<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Receipt;

use Semitexa\Dev\Application\Service\InheritedGit;

/**
 * Which passing ai:verify run vouches for a commit (tk-prepush-refuses-red-verify).
 *
 * "Verify every write" was a sentence, and on 2026-11-12 a red run was pushed for
 * the third time: a command chain printed the verdict and committed anyway. A push
 * gate asks this instead: for each commit about to leave the machine, is there a
 * receipt with verdict pass whose run checked every file the commit adds or
 * changes, with those bytes, and was told of every test it takes away? Only the
 * commit's own repository counts, so a run over two repositories vouches for each
 * one's commit.
 */
final readonly class ReceiptForCommit
{
    /** Receipts kept by VerifyReceipts; newest first is the likely match. */
    private const SCAN = 200;

    public function __construct(private string $projectRoot) {}

    /**
     * @param string $repository workspace-relative repository ('' for the project root, 'packages/semitexa-dev')
     * @return array{id: string, unread: list<string>}|null the passing receipt that covers the commit, and the
     *     files of the commit that no check of its run read: no run could do better, so they hold no push up
     * @throws \RuntimeException when a receipt cannot be read
     */
    public function find(string $repository, string $sha): ?array
    {
        $prefix = $repository === '' ? '' : rtrim($repository, '/') . '/';
        $receipts = new VerifyReceipts($this->projectRoot);
        $manifest = false; // read once, and only for a receipt that waived something (review, dev#393)
        $unconverted = null;
        foreach ($this->passingTrees() as $id => [$tree, $receipt]) {
            // It skipped phpstan on a manifest other than the commit's (tk-verify-phpstan-waiver-bound-
            // to-manifest). The project's composer.json is the root repository's: a root commit is
            // held against its own manifest; a package's commit against the project's checkout.
            $now = null;
            if ($repository === '' && array_key_exists('waived_on', $receipt)) {
                if ($manifest === false && $unconverted === null) {
                    try {
                        $manifest = $this->manifestAt($sha);
                    } catch (\RuntimeException $e) {
                        $unconverted = $e;
                    }
                }
                // A manifest git cannot convert decides no waived receipt, and no other one either:
                // a receipt that waived nothing still vouches; the failure is said only if none does
                // (review, dev#393).
                if ($unconverted !== null) {
                    continue;
                }
                $now = [VerifyReceipts::MANIFEST => $manifest];
            }
            if (!$receipts->waiverHolds($receipt, $now)) {
                continue;
            }
            $own = [];
            foreach ($tree as $path => $hash) {
                if ($prefix === '' ? !str_starts_with($path, 'packages/') : str_starts_with($path, $prefix)) {
                    $own[$path] = $hash;
                }
            }
            if ($own === []) {
                continue;
            }
            $coverage = (new CommitCoverage($this->projectRoot))->of($own, $sha, VerifyReceipts::unreadIn($receipt));
            if ($coverage['commits'] !== [] && $coverage['unresolved'] === [] && $coverage['unchecked'] === [] && $coverage['differs'] === []) {
                return ['id' => $id, 'unread' => $coverage['unread']];
            }
        }
        if ($unconverted !== null) {
            throw $unconverted;
        }

        return null;
    }

    /** @return iterable<string, array{array<string, ?string>, array<array-key, mixed>}> receipt id => its tree and the receipt, newest first, passing runs only */
    private function passingTrees(): iterable
    {
        $files = glob(rtrim($this->projectRoot, '/') . '/' . VerifyReceipts::DIR . '/rcpt-*.json') ?: [];
        rsort($files);
        foreach (array_slice($files, 0, self::SCAN) as $file) {
            $raw = @file_get_contents($file);
            $receipt = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($receipt)) {
                // A gate that cannot read a receipt fails, it does not skip it (review, dev#246).
                throw new \RuntimeException(sprintf('ai:verify:covers cannot read the receipt %s, so it can neither vouch for a commit with it nor rule it out.', $file));
            }
            if (($receipt['verdict'] ?? null) !== 'pass' || !is_array($receipt['tree'] ?? null) || !is_string($receipt['id'] ?? null)) {
                continue;
            }
            // A file changed while the run read it: the run never held for those bytes (review, dev#246).
            if (($receipt['changed_during_run'] ?? []) !== []) {
                continue;
            }
            $tree = [];
            foreach ($receipt['tree'] as $path => $hash) {
                if ($hash === null || is_string($hash)) { // null: the run saw that it is gone
                    $tree[(string) $path] = $hash;
                }
            }
            yield $receipt['id'] => [$tree, $receipt];
        }
    }

    /**
     * sha256 of the project's composer.json in that commit, as PHP reads it: a committed symlink is
     * followed within the commit, and the bytes are the checkout's, through that commit's own
     * attributes' eol and filter conversion, as the waiver read them (review, dev#393). Null when it
     * has none or git cannot say.
     */
    private function manifestAt(string $sha): ?string
    {
        // Resolved one component at a time, as the filesystem does: a link to a directory is
        // followed before the next component, and `..` climbs from where the links led, not from
        // the text (review, dev#393). A link out of the repository, or an absolute one, is
        // nothing the commit holds.
        $resolved = [];
        $pending = explode('/', VerifyReceipts::MANIFEST);
        $hops = 0;
        while ($pending !== []) {
            $part = array_shift($pending);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (array_pop($resolved) === null) {
                    return null;
                }
                continue;
            }
            $path = implode('/', [...$resolved, $part]);
            // A literal path: a file named like pathspec magic (`:(glob)x`) is still that file (review, dev#393).
            $entry = $this->git(['--literal-pathspecs', 'ls-tree', $sha, '--', $path]);
            if ($entry === null || preg_match('/\A(\d{6}) (blob|tree) [0-9a-f]+\t/', $entry, $m) !== 1) {
                return null;
            }
            if ($m[1] === '120000') {
                $to = $this->git(['show', $sha . ':' . $path]);
                if (++$hops > 8 || $to === null || $to === '' || str_starts_with($to, '/')) {
                    return null;
                }
                $pending = [...explode('/', $to), ...$pending];
                continue;
            }
            if ($pending === []) {
                if ($m[2] !== 'blob') {
                    return null;
                }
                // The blob is there: a conversion git cannot run is no missing receipt. Said as it
                // is, since verifying again cannot fix it (review, dev#393).
                $error = '';
                $blob = $this->git(['--attr-source=' . $sha, 'cat-file', '--filters', $sha . ':' . $path], $error);
                if ($blob === null) {
                    throw new \RuntimeException(sprintf('ai:verify:covers cannot read %s of commit %s as a checkout would (git --attr-source, git 2.40 or later, and the filters its attributes name): %s', $path, substr($sha, 0, 12), trim($error) !== '' ? trim($error) : 'git gave no reason'));
                }

                return hash('sha256', $blob);
            }
            if ($m[2] !== 'tree') {
                return null;
            }
            $resolved[] = $part;
        }

        return null;
    }

    /**
     * @param list<string> $args
     * @param-out string $error what git said on stderr
     */
    private function git(array $args, ?string &$error = null): ?string
    {
        InheritedGit::forget();
        $error = '';
        // stderr goes to a file, not a second pipe: read one pipe after the other and a filter that
        // fills stderr before git finishes stdout waits forever (review, dev#393).
        $errorFile = tempnam(sys_get_temp_dir(), 'semitexa-git-');
        if ($errorFile === false) {
            return null;
        }
        try {
            $proc = proc_open(['git', '-C', $this->projectRoot, '-c', 'safe.directory=' . $this->projectRoot, ...$args], [1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']], $pipes);
            if (!is_resource($proc)) {
                return null;
            }
            $out = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $code = proc_close($proc);
            $error = (string) file_get_contents($errorFile);
        } finally {
            @unlink($errorFile);
        }

        return $code === 0 && is_string($out) ? $out : null;
    }
}
