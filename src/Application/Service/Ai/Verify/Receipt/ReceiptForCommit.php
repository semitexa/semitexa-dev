<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Receipt;

/**
 * Which passing ai:verify run vouches for a commit (tk-prepush-refuses-red-verify).
 *
 * "Verify every write" was a sentence, and on 2026-11-12 a red run was pushed for
 * the third time: a command chain printed the verdict and committed anyway. A push
 * gate asks this instead: for each commit about to leave the machine, is there a
 * receipt with verdict pass whose run checked every file the commit adds or
 * changes, with those bytes? Only the commit's own repository counts, so a run over
 * two repositories vouches for each one's commit.
 */
final readonly class ReceiptForCommit
{
    /** Receipts kept by VerifyReceipts; newest first is the likely match. */
    private const SCAN = 200;

    public function __construct(private string $projectRoot) {}

    /**
     * @param string $repository workspace-relative repository ('' for the project root, 'packages/semitexa-dev')
     * @return string|null the id of a passing receipt that covers the commit
     * @throws \RuntimeException when a receipt cannot be read
     */
    public function find(string $repository, string $sha): ?string
    {
        $prefix = $repository === '' ? '' : rtrim($repository, '/') . '/';
        $receipts = new VerifyReceipts($this->projectRoot);
        foreach ($this->passingTrees() as $id => [$tree, $receipt]) {
            // It skipped phpstan on a manifest other than the commit's (tk-verify-phpstan-waiver-bound-
            // to-manifest). The project's composer.json is the root repository's: a root commit is
            // held against its own manifest; a package's commit against the project's checkout.
            if (!$receipts->waiverHolds($receipt, $repository === '' ? [VerifyReceipts::MANIFEST => $this->manifestAt($sha)] : null)) {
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
            $coverage = (new CommitCoverage($this->projectRoot))->of($own, $sha);
            if ($coverage['commits'] !== [] && $coverage['unresolved'] === [] && $coverage['unchecked'] === [] && $coverage['differs'] === []) {
                return $id;
            }
        }

        return null;
    }

    /** @return iterable<string, array{array<string, string>, array<array-key, mixed>}> receipt id => its tree and the receipt, newest first, passing runs only */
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
                if (is_string($hash)) {
                    $tree[(string) $path] = $hash;
                }
            }
            yield $receipt['id'] => [$tree, $receipt];
        }
    }

    /**
     * sha256 of the project's composer.json in that commit, as PHP reads it: a committed symlink is
     * followed within the commit (review, dev#393). Null when it has none or git cannot say.
     */
    private function manifestAt(string $sha): ?string
    {
        $path = VerifyReceipts::MANIFEST;
        for ($hops = 0; $hops < 8; $hops++) {
            $entry = $this->git(['ls-tree', $sha, '--', $path]);
            if ($entry === null || preg_match('/\A(\d{6}) blob [0-9a-f]+\t/', $entry, $m) !== 1) {
                return null;
            }
            $blob = $this->git(['show', $sha . ':' . $path]);
            if ($blob === null || $m[1] !== '120000') {
                return $blob === null ? null : hash('sha256', $blob);
            }
            $target = self::within($path, $blob);
            if ($target === null) {
                return null; // a link out of the repository, or an absolute one, is nothing the commit holds
            }
            $path = $target;
        }

        return null;
    }

    /** The path a link at $link pointing to $to names inside the repository; null when it leaves it or is absolute. */
    private static function within(string $link, string $to): ?string
    {
        if ($to === '' || str_starts_with($to, '/')) {
            return null;
        }
        $parts = dirname($link) === '.' ? [] : explode('/', dirname($link));
        foreach (explode('/', $to) as $part) {
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return $parts === [] ? null : implode('/', $parts);
    }

    /** @param list<string> $args */
    private function git(array $args): ?string
    {
        $proc = proc_open(['git', '-C', $this->projectRoot, '-c', 'safe.directory=' . $this->projectRoot, ...$args], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($proc) === 0 && is_string($out) ? $out : null;
    }
}
