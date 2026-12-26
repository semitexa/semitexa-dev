<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Receipt;

/**
 * Whether an agent may say it is done: every uncommitted change is vouched for
 * by a passing ai:verify run, as its bytes stand now.
 *
 * It knows no agent. An adapter turns an agent's turn-end event into a call
 * here and the answer into that agent's reply (ai:verify:hook --agent=...);
 * an agent without hooks reaches the same answer through the command's exit
 * code. It never runs verify itself: the answer says which run to make.
 *
 * Three refusals in a row for one session and one set of uncovered paths
 * release the stop with a word to escalate, so a check the agent cannot
 * satisfy never loops it forever (some agents cap their own retries, Cursor
 * does not when it imports Claude hooks). The release holds until the set
 * changes or a run covers it.
 */
final class VerifyHookGate
{
    public const STRIKES = 3;

    public const DIR = 'var/run/verify-hook';

    private const LISTED = 10;

    public function __construct(private readonly string $projectRoot) {}

    /**
     * @param list<string> $changed workspace-relative paths of the uncommitted changes
     * @return array{verdict: 'verified'|'not_verified'|'released', reason: string, uncovered: list<string>, unread: list<string>, strikes: int}
     */
    public function decide(array $changed, ?string $session): array
    {
        ['uncovered' => $uncovered, 'unread' => $unread] = (new VerifyReceipts($this->projectRoot))->judged($changed);
        if ($uncovered === []) {
            $this->clearStrikes($session);

            return ['verdict' => 'verified', 'reason' => match (true) {
                $changed === [] => 'No uncommitted change.',
                $unread === []  => 'A passing ai:verify run covers every uncommitted change.',
                default         => sprintf('A passing ai:verify run covers every uncommitted change, but no check read %s%s: say so instead of calling them checked.', implode(',', array_slice($unread, 0, self::LISTED)), self::more($unread)),
            }, 'uncovered' => [], 'unread' => $unread, 'strikes' => 0];
        }

        $listed = implode(',', array_slice($uncovered, 0, self::LISTED));
        $more = self::more($uncovered);
        // The refusals count against this set of uncovered paths: a different set starts over.
        $set = hash('sha256', implode("\0", $uncovered));
        [$strikes, $countedSet] = $this->readStrikes($session);
        if ($countedSet !== $set) {
            $strikes = 0;
        }
        // Released stays released for the same set: an agent that runs the gate twice per
        // stop (its own hook config and an imported .claude one) would otherwise loop
        // 1, 2, 3+release, 1, 2 ... with a block on every stop.
        if ($strikes >= self::STRIKES) {
            return ['unread' => $unread] + $this->released($uncovered, $listed, $more, $strikes);
        }
        $strikes++;
        if ($session !== null && $session !== '' && !$this->writeStrikes($session, $strikes, $set)) {
            // A counter that cannot be kept is no cap: refusing without one could loop forever.
            return ['unread' => $unread] + $this->released($uncovered, $listed, $more, $strikes, 'Could not record the refusal under ' . self::DIR . ', so the stop goes through');
        }
        // --files splits on commas and trims each item: a path it cannot carry gets --dirty.
        $carried = array_filter(array_slice($uncovered, 0, self::LISTED), static fn (string $p): bool => !str_contains($p, ',') && trim($p) === $p);
        $run = count($uncovered) > self::LISTED || count($carried) < min(count($uncovered), self::LISTED) ? 'bin/semitexa ai:verify --dirty' : 'bin/semitexa ai:verify --files=' . self::shellArg($listed);

        return [
            'verdict'   => 'not_verified',
            'reason'    => sprintf('No passing ai:verify run covers these changes as they are now: %s%s. Run %s and fix what it reports before you finish (refusal %d of %d).', $listed, $more, $run, $strikes, self::STRIKES),
            'uncovered' => $uncovered,
            'unread'    => $unread,
            'strikes'   => $strikes,
        ];
    }

    /** @param list<string> $paths */
    private static function more(array $paths): string
    {
        return count($paths) > self::LISTED ? sprintf(' (and %d more)', count($paths) - self::LISTED) : '';
    }

    /**
     * @param list<string> $uncovered
     * @return array{verdict: 'released', reason: string, uncovered: list<string>, strikes: int}
     */
    private function released(array $uncovered, string $listed, string $more, int $strikes, ?string $why = null): array
    {
        return [
            'verdict'   => 'released',
            'reason'    => sprintf('%s with changes no passing ai:verify run covers: %s%s. Escalate to the operator instead of reporting the work as done.', $why ?? sprintf('Stopped after %d refusals', self::STRIKES), $listed, $more),
            'uncovered' => $uncovered,
            'strikes'   => $strikes,
        ];
    }

    private static function shellArg(string $value): string
    {
        return preg_match('~^[A-Za-z0-9_./,@+=:-]+$~', $value) === 1 ? $value : escapeshellarg($value);
    }

    /** @return array{0: int, 1: ?string} the count and the uncovered set it counts against */
    private function readStrikes(?string $session): array
    {
        $file = $this->strikeFile($session);
        $raw = $file !== null && is_file($file) ? trim((string) @file_get_contents($file)) : '';
        $parts = explode(' ', $raw, 2);

        return ctype_digit($parts[0]) ? [(int) $parts[0], $parts[1] ?? null] : [0, null];
    }

    private function writeStrikes(string $session, int $count, string $set): bool
    {
        $file = (string) $this->strikeFile($session);
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }

        return @file_put_contents($file, $count . ' ' . $set) !== false;
    }

    private function clearStrikes(?string $session): void
    {
        $file = $this->strikeFile($session);
        if ($file !== null && is_file($file)) {
            @unlink($file);
        }
    }

    /** No session, no counter: without one there is nothing to count against. */
    private function strikeFile(?string $session): ?string
    {
        if ($session === null || $session === '') {
            return null;
        }

        return $this->projectRoot . '/' . self::DIR . '/' . hash('sha256', $session) . '.strikes';
    }
}
