<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Receipt;

use Semitexa\Dev\Application\Service\Ai\Presence\AgentRegistry;
use Semitexa\Dev\Application\Service\Ai\Verify\CoverageGap;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\PhpstanRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\UnselectedChanges;

/**
 * A receipt for an ai:verify run, so "all tests pass" can be checked instead
 * of believed.
 *
 * It records what ran (the ai:verify argv, each target's verdict and exit code,
 * every process with its argv, cwd, exit code and a hash of its output) and the
 * state it ran against: a sha256 of every changed file. check() answers three
 * questions: is the receipt as it was written (digest), does the tree still
 * look like that (fingerprint), and was the verdict a pass.
 *
 * The digest catches an edited receipt, not a forged one: whoever can write
 * var/run can rewrite both. What it buys is that a claim names something that
 * can be looked at and re-run — the argv is there to run again.
 */
final class VerifyReceipts
{
    public const DIR = 'var/run/verify-receipts';

    private const KEEP = 200;

    private const READS = 'reads.ndjson';

    private const UNREADABLE = 'unreadable';

    /** What a phpstan waiver is bound to: the manifest that did not ask for phpstan. */
    public const MANIFEST = 'composer.json';

    public function __construct(private readonly string $projectRoot) {}

    /**
     * Write the receipt for this envelope and name it in the envelope.
     *
     * @param array<string, mixed>        $envelope
     * @param list<array<string, mixed>>  $processes
     * @param array<string, ?string>|null $treeBefore the fingerprint taken before the targets ran
     * @param string|null                 $trace      the trace this run was told to report to
     * @return array<string, mixed> the envelope with `receipt`
     */
    public function attach(array $envelope, array $processes, ?array $treeBefore = null, ?string $trace = null): array
    {
        $paths = array_map(
            static fn (mixed $f): string => is_array($f) && is_string($f['path'] ?? null) ? $f['path'] : '',
            array_values((array) ($envelope['changed_files'] ?? [])),
        );
        $now = $this->fingerprint($treeBefore === null ? $paths : array_map('strval', array_keys($treeBefore)));
        // The receipt vouches for the bytes the targets checked. A file edited
        // while they ran is named, and such a receipt never holds (review of dev#130).
        $changedDuringRun = [];
        foreach ($treeBefore ?? [] as $path => $hash) {
            if (($now[$path] ?? null) !== $hash) {
                $changedDuringRun[] = (string) $path;
            }
        }
        $id = 'rcpt-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $receipt = [
            'artifact'     => 'semitexa-dev.verify-receipt/v1',
            'id'           => $id,
            'generated_at' => $envelope['generated_at'] ?? gmdate(DATE_ATOM),
            'argv'         => array_values(array_map(static fn (mixed $arg): string => is_scalar($arg) ? (string) $arg : '', (array) ($_SERVER['argv'] ?? []))),
            'cwd'          => (string) getcwd(),
            // Who ran it: a subagent's run carries its own session, so a parent
            // can tell its own runs from the ones it was only told about.
            'run_by'       => ['agent_session' => self::env('SEMITEXA_AGENT_SESSION'), 'trace' => ($trace !== '' ? $trace : null) ?? self::env('SEMITEXA_AI_TRACE_ID') ?? $this->claimedTask()],
            'verdict'      => $envelope['verdict'] ?? null,
            'targets'      => array_map(static fn (mixed $r): array => is_array($r) ? [
                'id'            => $r['id'] ?? null,
                'type'          => $r['type'] ?? null,
                'status'        => $r['status'] ?? null,
                'exit_code'     => $r['exit_code'] ?? null,
                'signal_sha256' => hash('sha256', is_string($r['signal'] ?? null) ? $r['signal'] : ''),
            ] : [], array_values((array) ($envelope['results'] ?? []))),
            // Where phpstan found what: with the signal's hash alone, a type error read as a flake. Never a
            // message, of any check: it may quote a secret, and whoever is on the machine can read a receipt.
            'phpstan'      => self::phpstanSites((array) ($envelope['violations'] ?? [])),
            'processes'    => $processes,
            'tree'         => self::namable($treeBefore ?? $now),
            // Of those files the ones no check read ({@see CoverageGap}): a README, a template no page showed. Their
            // bytes are known and nothing was found out about them, so whoever takes this run's word is told.
            'read_by_no_check' => array_values(array_filter(array_map(
                static fn (mixed $f): string => is_array($f) && is_string($f['path'] ?? null) ? $f['path'] : '',
                array_values((array) ($envelope['unchecked_files'] ?? [])),
            ), static fn (string $path): bool => $path !== '')),
            'changed_during_run' => $changedDuringRun,
        ];
        // A check passed over because the manifest opted out of it holds only for that manifest
        // (tk-verify-phpstan-waiver-bound-to-manifest): the bytes the skip was decided on go on
        // the receipt, as the check read them, not as they are now (review, dev#393), and every
        // reader of a pass asks waiverHolds() before taking it.
        if (($waived = self::waivedOn((array) ($envelope['results'] ?? []))) !== null) {
            $receipt['waived_on'] = $waived;
        }

        try {
            // Bytes JSON cannot carry (a branch name in argv that is not UTF-8) are replaced, not a reason
            // to leave the run out: a failed one that went unrecorded left an older pass its files' last word.
            /** @var array<string, mixed> $receipt */
            $receipt = json_decode(json_encode($receipt, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $receipt['digest'] = self::digest($receipt);
            $dir = $this->projectRoot . '/' . self::DIR;
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $json = json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            // Under another name until it is whole: half a file under a receipt's name made the push hook
            // refuse every commit until it was gone.
            $file = $dir . '/' . $id . '.json';
            if (@file_put_contents($file . '.part', $json . "\n") === false || !@rename($file . '.part', $file)) {
                @unlink($file . '.part');

                return $envelope;
            }
            $this->prune($dir);
        } catch (\Throwable) {
            // A receipt that could not be written is absent, never a failed run.
            return $envelope;
        }

        return $envelope + ['receipt' => ['id' => $id, 'path' => self::DIR . '/' . $id . '.json', 'digest' => $receipt['digest']]];
    }

    /**
     * A name that is not UTF-8 is kept with its bytes replaced, which may be another file's name: its
     * hash is left out, and that file's too when the run checked both, so the receipt covers neither.
     *
     * @param array<string, ?string> $tree
     * @return array<string, ?string>
     */
    private static function namable(array $tree): array
    {
        foreach ($tree as $path => $hash) {
            if (!mb_check_encoding((string) $path, 'UTF-8')) {
                $tree[$path] = self::UNREADABLE;
                $written = json_decode((string) json_encode((string) $path, JSON_INVALID_UTF8_SUBSTITUTE), true);
                if (is_string($written) && array_key_exists($written, $tree)) {
                    $tree[$written] = self::UNREADABLE;
                }
            }
        }

        return $tree;
    }

    /**
     * @param array<array-key, mixed> $violations
     * @return list<string> `path:line rule`, the first twenty
     */
    private static function phpstanSites(array $violations): array
    {
        $sites = [];
        foreach ($violations as $v) {
            if (is_array($v) && is_string($v['check'] ?? null) && str_starts_with($v['check'], 'phpstan_') && is_string($v['path'] ?? null)) {
                $rule = is_string($v['identifier'] ?? null) ? $v['identifier'] : '';
                $sites[] = mb_scrub($v['path'] . ':' . (is_int($v['line'] ?? null) ? $v['line'] : 0) . ' ' . $rule, 'UTF-8');
            }
        }

        return array_slice($sites, 0, 20);
    }

    /**
     * @return array{found: bool, id: ?string, intact: bool, verdict: ?string, generated_at: ?string, changed_since: list<string>, changed_during_run: list<string>, read_by_no_check: list<string>, not_checked: array<string, string>, receipt: ?array<string, mixed>}
     */
    public function check(?string $id): array
    {
        $file = $id === null ? $this->latest() : $this->projectRoot . '/' . self::DIR . '/' . basename($id) . '.json';
        $receipt = $file !== null && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($receipt)) {
            return ['found' => false, 'id' => $id, 'intact' => false, 'verdict' => null, 'generated_at' => null, 'changed_since' => [], 'changed_during_run' => [], 'read_by_no_check' => [], 'not_checked' => [], 'receipt' => null];
        }
        /** @var array<string, mixed> $receipt */
        $recorded = is_string($receipt['digest'] ?? null) ? $receipt['digest'] : '';
        $unsigned = $receipt;
        unset($unsigned['digest']);
        $tree = is_array($receipt['tree'] ?? null) ? $receipt['tree'] : [];
        $now = $this->fingerprint(array_map('strval', array_keys($tree)));
        $changed = [];
        foreach ($tree as $path => $hash) {
            // A file that cannot be read now is not one the receipt can clear.
            if (($now[$path] ?? null) !== $hash || ($now[$path] ?? null) === self::UNREADABLE) {
                $changed[] = (string) $path;
            }
        }
        if (!$this->waiverHolds($receipt) && !in_array(self::MANIFEST, $changed, true)) {
            $changed[] = self::MANIFEST; // the manifest it waived phpstan on is not the one there now
        }

        return [
            'found'         => true,
            'id'            => is_string($receipt['id'] ?? null) ? $receipt['id'] : null,
            'intact'        => hash_equals($recorded, self::digest($unsigned)),
            'verdict'       => is_string($receipt['verdict'] ?? null) ? $receipt['verdict'] : null,
            'generated_at'  => is_string($receipt['generated_at'] ?? null) ? $receipt['generated_at'] : null,
            'changed_since' => $changed,
            'changed_during_run' => array_values(array_filter((array) ($receipt['changed_during_run'] ?? []), is_string(...))),
            'read_by_no_check' => self::unreadIn($receipt),
            // What the claim does not cover, as the tree stands now: the
            // uncommitted changes beside the checked files in their repositories.
            // path => status: 'unscanned' names a repository git could not answer for, not a change.
            'not_checked'   => array_column(UnselectedChanges::beside($this->projectRoot, array_map('strval', array_keys($tree))), 'status', 'path'),
            'receipt'       => $receipt,
        ];
    }

    /** Remember that someone looked: a receipt nobody checked is a claim nobody verified. */
    public function markRead(string $id): void
    {
        $file = $this->projectRoot . '/' . self::DIR . '/' . self::READS;
        try {
            @file_put_contents($file, json_encode(['id' => basename($id), 'at' => gmdate(DATE_ATOM), 'by' => self::env('SEMITEXA_AGENT_SESSION')], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
        }
    }

    /**
     * Receipts nobody has checked with ai:verify:receipt, newest first: the
     * runs whose outcome reached nobody but the agent that ran them. A subagent
     * that saw red and reported green leaves exactly this behind.
     *
     * @return list<array{id: string, generated_at: ?string, verdict: ?string, run_by: mixed}>
     */
    public function unread(?int $withinSeconds = null): array
    {
        $read = [];
        $reads = $this->projectRoot . '/' . self::DIR . '/' . self::READS;
        foreach (is_file($reads) ? (file($reads, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && is_string($entry['id'] ?? null)) {
                $read[$entry['id']] = true;
            }
        }
        $cutoff = $withinSeconds === null ? null : time() - $withinSeconds;
        $unread = [];
        $files = glob($this->projectRoot . '/' . self::DIR . '/rcpt-*.json') ?: [];
        rsort($files);
        foreach ($files as $file) {
            $id = basename($file, '.json');
            if (isset($read[$id])) {
                continue;
            }
            // A receipt that cannot be read, or whose digest no longer matches,
            // is listed as such, never skipped and never taken at its word: an
            // edited red receipt must not vanish as a green one (review of dev#130).
            $raw = is_readable($file) ? file_get_contents($file) : false;
            $receipt = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($receipt)) {
                $unread[] = ['id' => $id, 'generated_at' => null, 'verdict' => 'unreadable', 'run_by' => null];
                continue;
            }
            /** @var array<string, mixed> $receipt */
            $at = is_string($receipt['generated_at'] ?? null) ? $receipt['generated_at'] : null;
            $unsigned = $receipt;
            unset($unsigned['digest']);
            $intact = is_string($receipt['digest'] ?? null) && hash_equals($receipt['digest'], self::digest($unsigned));
            // Integrity before the window: an edited date must not move an
            // edited receipt out of view (review of dev#130). Only an intact
            // receipt with a readable date is old enough to leave out.
            $time = $at !== null ? strtotime($at) : false;
            if ($intact && $cutoff !== null && $time !== false && $time < $cutoff) {
                continue;
            }
            $verdict = !$intact ? 'edited' : (is_string($receipt['verdict'] ?? null) ? $receipt['verdict'] : null);
            $unread[] = ['id' => $id, 'generated_at' => $at, 'verdict' => $verdict, 'run_by' => $receipt['run_by'] ?? null];
        }

        return $unread;
    }

    /**
     * The runs made for these ids that checked anything, newest first: one after
     * the commit finds nothing to verify and says nothing either way.
     *
     * @param list<string> $traces
     * @return list<array<string, mixed>>
     */
    public function forTraces(array $traces): array
    {
        $files = glob($this->projectRoot . '/' . self::DIR . '/rcpt-*.json') ?: [];
        rsort($files);
        $runs = [];
        foreach ($files as $file) {
            $receipt = json_decode((string) @file_get_contents($file), true);
            $runBy = is_array($receipt) ? ($receipt['run_by'] ?? null) : null;
            if (is_array($receipt) && is_array($runBy) && in_array($runBy['trace'] ?? null, $traces, true)
                && !in_array($receipt['verdict'] ?? null, ['nothing_to_verify', 'skipped'], true)) {
                /** @var array<string, mixed> $receipt */
                $runs[] = $receipt;
            }
        }

        return $runs;
    }

    /** With no trace exported, the task this session holds is what the run was for. */
    private function claimedTask(): ?string
    {
        try {
            return $this->holderIn(new AgentRegistry($this->projectRoot));
        } catch (\Throwable) {
            return null; // who ran it is a note on the receipt, never a reason to lose it
        }
    }

    private function holderIn(AgentRegistry $registry): ?string
    {
        $session = $registry->current();

        return $session?->task !== null && $session->holds($session->task, $registry->project()) ? $session->task : null;
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param list<string> $paths
     * @return array<string, ?string>
     */
    public function fingerprintOf(array $paths): array
    {
        return $this->fingerprint($paths);
    }

    /**
     * Whether these files are what the receipt's tree says they were. One that could not be read, or
     * whose name could not be written, never is: two such are not the same content.
     *
     * @param array<string, ?string> $tree
     */
    public function unchanged(array $tree): bool
    {
        return !in_array(self::UNREADABLE, $tree, true) && $this->fingerprint(array_map('strval', array_keys($tree))) == $tree;
    }

    /**
     * The paths no passing run vouches for as they are now.
     *
     * Each path is judged by the newest receipt that checked it: an older
     * pass does not cover a file a later run failed on, and of runs in the
     * same second every one that checked the path must cover it. A path is covered
     * when that receipt is intact, the file did not change while it ran, the
     * bytes on disk are still the bytes it checked, and its verdict cleared
     * them ({@see clears()}). A receipt that cannot be read or is not as
     * written stops the answer: it throws, and the gate fails open saying why.
     *
     * @param list<string> $paths workspace-relative
     * @return list<string>
     */
    public function uncovered(array $paths): array
    {
        return $this->judged($paths)['uncovered'];
    }

    /**
     * {@see uncovered()}, and beside it the paths a passing run vouches for though no check of it read
     * them. No run could do better on such a file, so it holds nobody up; it is named instead.
     *
     * @param list<string> $paths workspace-relative
     * @return array{uncovered: list<string>, unread: list<string>}
     */
    public function judged(array $paths): array
    {
        $pending = array_fill_keys(array_values(array_filter(array_unique($paths), static fn (string $p): bool => $p !== '')), true);
        if ($pending === []) {
            return ['uncovered' => [], 'unread' => []];
        }
        $now = $this->fingerprint(array_map('strval', array_keys($pending)));
        $runs = [];
        foreach (glob($this->projectRoot . '/' . self::DIR . '/rcpt-*.json') ?: [] as $file) {
            $receipt = json_decode((string) @file_get_contents($file), true);
            // A receipt that cannot be read, or is not as written, may be the newest
            // word on a path; skipping it would let an older pass decide. Its claimed
            // time cannot order it either, since the edit may have moved it back.
            if (!is_array($receipt) || !is_array($receipt['tree'] ?? null) || !self::intact($receipt)) {
                throw new \RuntimeException(sprintf('the receipt %s cannot be read or is not as written; remove it, or run ai:verify again', self::DIR . '/' . basename($file)));
            }
            /** @var array<string, mixed> $receipt */
            $runs[] = ['at' => is_string($receipt['generated_at'] ?? null) ? (int) strtotime($receipt['generated_at']) : 0, 'holds' => self::clears($receipt) && $this->waiverHolds($receipt), 'name' => basename($file), 'receipt' => $receipt];
        }
        // Newest first. Runs of one second form one group, and a path a group checked
        // is covered only if every run in it that checked the path covers it.
        usort($runs, static fn (array $x, array $y): int => [$y['at'], $y['name']] <=> [$x['at'], $x['name']]);
        $groups = [];
        foreach ($runs as $run) {
            $groups[$run['at']][] = $run;
        }
        $uncovered = [];
        $unread = [];
        foreach ($groups as $group) {
            $verdicts = [];
            $read = [];
            foreach ($group as $run) {
                $receipt = $run['receipt'];
                $during = array_flip(array_values(array_filter((array) ($receipt['changed_during_run'] ?? []), is_string(...))));
                $tree = is_array($receipt['tree'] ?? null) ? $receipt['tree'] : [];
                $byNoCheck = array_flip(self::unreadIn($receipt));
                foreach ($tree as $path => $hash) {
                    $path = (string) $path;
                    if (!isset($pending[$path])) {
                        continue;
                    }
                    $current = $now[$path] ?? null;
                    $covers = $run['holds'] && !isset($during[$path]) && $current === $hash && $current !== self::UNREADABLE;
                    $verdicts[$path] = ($verdicts[$path] ?? true) && $covers;
                    // One from before the list was kept does not know what was read, so it has no say in it.
                    if (array_key_exists('read_by_no_check', $receipt)) {
                        $read[$path] = ($read[$path] ?? false) || !isset($byNoCheck[$path]);
                    }
                }
            }
            foreach ($verdicts as $path => $covered) {
                unset($pending[$path]);
                if (!$covered) {
                    $uncovered[] = (string) $path;
                } elseif (!($read[$path] ?? true)) {
                    $unread[] = (string) $path;
                }
            }
            if ($pending === []) {
                break;
            }
        }
        $uncovered = array_merge($uncovered, array_map('strval', array_keys($pending)));
        sort($uncovered);
        sort($unread);

        return ['uncovered' => $uncovered, 'unread' => $unread];
    }

    /**
     * @param array<array-key, mixed> $receipt one from before the list was kept names none
     * @return list<string>
     */
    public static function unreadIn(array $receipt): array
    {
        return array_values(array_filter((array) ($receipt['read_by_no_check'] ?? []), is_string(...)));
    }

    /**
     * Whether what the run waived it may still waive: a run that skipped phpstan because
     * composer.json did not ask for it holds only while composer.json is those bytes. One that
     * asks for phpstan now, or any other edit of it, takes that run's word away
     * (tk-verify-phpstan-waiver-bound-to-manifest). A run that waived nothing always holds here.
     *
     * A receipt from before waived_on that skipped phpstan as not in the project is bound to
     * nothing, so it holds for nothing (review, dev#393).
     *
     * @param array<array-key, mixed>     $receipt
     * @param array<string, ?string>|null $now     path => sha256 of the manifest to hold against
     *     (a commit's, for the push gate); null reads the files on disk
     */
    public function waiverHolds(array $receipt, ?array $now = null): bool
    {
        if (!array_key_exists('waived_on', $receipt)) {
            return !self::waivedBeforeBinding($receipt);
        }
        $waived = $receipt['waived_on'];
        if (!is_array($waived) || $waived === []) {
            return false; // a waiver that names no bytes is bound to nothing, so it holds for nothing
        }
        $now ??= $this->fingerprint(array_map('strval', array_keys($waived)));
        foreach ($waived as $path => $hash) {
            $current = $now[(string) $path] ?? null;
            if (!is_string($hash) || $current !== $hash || $current === self::UNREADABLE) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the run's waivers were decided on, path => sha256; null when it waived nothing. A
     * waiver that names no bytes gives [], which holds for nothing.
     *
     * @param array<array-key, mixed> $results the envelope's
     * @return array<string, string>|null
     */
    private static function waivedOn(array $results): ?array
    {
        $waived = null;
        foreach ($results as $result) {
            if (!is_array($result) || ($result['status'] ?? null) !== 'skipped' || ($result['signal'] ?? null) !== PhpstanRunner::NOT_IN_PROJECT) {
                continue;
            }
            $waived ??= [];
            foreach (is_array($result['waived_on'] ?? null) ? $result['waived_on'] : [] as $path => $hash) {
                if (is_string($hash)) {
                    $waived[(string) $path] = $hash;
                }
            }
        }

        return $waived;
    }

    /** @param array<array-key, mixed> $receipt one written before waived_on: its targets keep each signal's hash */
    private static function waivedBeforeBinding(array $receipt): bool
    {
        $optOut = hash('sha256', PhpstanRunner::NOT_IN_PROJECT);
        foreach ((array) ($receipt['targets'] ?? []) as $target) {
            if (is_array($target) && ($target['status'] ?? null) === 'skipped' && ($target['signal_sha256'] ?? null) === $optOut) {
                return true;
            }
        }

        return false;
    }

    /** @param array<array-key, mixed> $receipt */
    private static function intact(array $receipt): bool
    {
        $unsigned = $receipt;
        unset($unsigned['digest']);

        /** @var array<string, mixed> $unsigned */
        return is_string($receipt['digest'] ?? null) && hash_equals($receipt['digest'], self::digest($unsigned));
    }

    /**
     * A pass or an all-skipped run clears its paths. So does a run made
     * incomplete only because no check reads some of its files (a README, a
     * lockfile: CoverageGap): every target it ran finished or skipped, so no
     * run could ever do better on them. A target left unfinished clears nothing.
     *
     * @param array<string, mixed> $receipt
     */
    public static function clears(array $receipt): bool
    {
        $verdict = $receipt['verdict'] ?? null;
        if ($verdict === 'pass' || $verdict === 'skipped') {
            return true;
        }
        if ($verdict !== 'incomplete') {
            return false;
        }
        foreach ((array) ($receipt['targets'] ?? []) as $target) {
            if (!is_array($target) || !in_array($target['status'] ?? null, ['pass', 'skipped'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $paths
     * @return array<string, ?string> path => sha256 of its content, null when it does not exist, 'unreadable' when it cannot be read
     */
    private function fingerprint(array $paths): array
    {
        $tree = [];
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }
            $file = $this->projectRoot . '/' . $path;
            // Absent is null; present but unreadable is its own value, never "absent" (review of dev#130).
            $tree[$path] = !file_exists($file) ? null : (is_file($file) && is_readable($file) ? (hash_file('sha256', $file) ?: self::UNREADABLE) : self::UNREADABLE);
        }
        ksort($tree);

        return $tree;
    }

    /** @param array<string, mixed> $receipt */
    private static function digest(array $receipt): string
    {
        return hash('sha256', (string) json_encode($receipt, JSON_UNESCAPED_SLASHES));
    }

    private function latest(): ?string
    {
        $files = glob($this->projectRoot . '/' . self::DIR . '/rcpt-*.json') ?: [];
        sort($files);

        return $files === [] ? null : end($files);
    }

    private function prune(string $dir): void
    {
        $files = glob($dir . '/rcpt-*.json') ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - self::KEEP)) as $old) {
            @unlink($old);
        }
    }
}
