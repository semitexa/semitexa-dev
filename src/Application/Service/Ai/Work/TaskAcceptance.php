<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Work;

/**
 * The acceptance scenarios of a task ("when … → then …", `ai:work --accept`):
 * what the owner approved as done, and what closing must answer for each.
 *
 * A task with none is closed as before. With them, closing names for every
 * scenario a test that PASSED in the run that proves the task, or says why none
 * can be written. What this checks is that the named test ran and passed, not
 * that it tests the scenario: the owner reads the pairing, a machine cannot.
 */
final class TaskAcceptance
{
    /**
     * Blank scenarios are dropped and the rest trimmed, in the order given.
     *
     * @param list<string> $given
     * @return list<string>
     */
    public static function normalise(array $given): array
    {
        $out = [];
        foreach ($given as $scenario) {
            $text = trim(str_replace("\r\n", "\n", $scenario));
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * Why this close is refused for the scenarios, or null.
     *
     * @param list<string> $scenarios
     * @param list<string> $passed the test targets that passed in the run proving the task
     */
    public static function refusal(string $taskId, array $scenarios, AcceptanceClaims $claims, array $passed): ?string
    {
        if ($scenarios === []) {
            return $claims->isEmpty() ? null : "task '{$taskId}' has no acceptance scenarios, so --proves and --unproved name nothing: add them with ai:work update --accept first";
        }
        $count = count($scenarios);
        $listing = static function () use ($scenarios): string {
            $rows = [];
            foreach ($scenarios as $i => $scenario) {
                $rows[] = sprintf('  %d. %s', $i + 1, str_replace("\n", ' ', $scenario));
            }

            return implode("\n", $rows);
        };
        $problems = [];
        foreach (array_keys($claims->proves + $claims->unproved) as $n) {
            if ($n > $count) {
                $problems[] = "scenario {$n} does not exist: the task has {$count}";
            }
        }
        for ($n = 1; $n <= $count; $n++) {
            if (!isset($claims->proves[$n]) && !isset($claims->unproved[$n])) {
                $problems[] = "scenario {$n} has neither --proves={$n}=<test> nor --unproved={$n}=<reason>";
            }
        }
        foreach ($claims->proves as $n => $test) {
            if ($n <= $count && !in_array($test, $passed, true)) {
                $problems[] = "scenario {$n} names {$test}, which did not pass in the run that proves this task";
            }
        }
        foreach ($claims->unproved as $n => $reason) {
            if ($n <= $count && mb_strlen($reason) < TaskNoProof::MIN_REASON) {
                $problems[] = "scenario {$n}: --unproved needs at least " . TaskNoProof::MIN_REASON . ' characters: say what no test can reach';
            }
        }
        if ($problems === []) {
            return null;
        }

        return "task '{$taskId}' has acceptance scenarios, and closing it answers each:\n" . $listing() . "\n- " . implode("\n- ", $problems)
            . "\nTests that passed: " . ($passed === [] ? 'none yet (run ai:verify for this task first)' : implode(', ', $passed)) . '.';
    }
}
