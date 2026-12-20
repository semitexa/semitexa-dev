<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Work;

/**
 * What proves a closed task, kept on the task: an ai:verify receipt is pruned
 * within days, a task is not.
 *
 * `tests` are the passed test targets of that run. None means the task had
 * nothing to test, which only a change of docs or config can say. `commits` are
 * the ones that name the task with a line "Task: <id>".
 */
final readonly class TaskProof
{
    /**
     * @param list<string> $tests
     * @param array<string, list<string>> $commits repository => its commits
     */
    public function __construct(
        public string $receipt,
        public string $at,
        public array $tests,
        public array $commits,
        /**
         * The manifest a phpstan waiver of that run was decided on, path => sha256; [] when it
         * waived nothing. Kept, so the proof outlives its receipt bound as the receipt was
         * (review, dev#393).
         *
         * @var array<string, string>
         */
        public array $waivedOn = [],
    ) {}

    /** @return array{receipt: string, at: string, tests: list<string>, commits: array<string, list<string>>, waived_on?: array<string, string>} */
    public function toArray(): array
    {
        return ['receipt' => $this->receipt, 'at' => $this->at, 'tests' => $this->tests, 'commits' => $this->commits]
            + ($this->waivedOn === [] ? [] : ['waived_on' => $this->waivedOn]);
    }

    /** Anything short of a receipt and its time is no proof. */
    public static function fromStored(mixed $row): ?self
    {
        if (!is_array($row) || !is_string($row['receipt'] ?? null) || !is_string($row['at'] ?? null) || $row['receipt'] === '' || $row['at'] === '') {
            return null;
        }
        $commits = [];
        foreach (is_array($row['commits'] ?? null) ? $row['commits'] : [] as $repository => $list) {
            if (is_array($list)) {
                $commits[(string) $repository] = array_values(array_filter($list, is_string(...)));
            }
        }

        $waivedOn = [];
        foreach (is_array($row['waived_on'] ?? null) ? $row['waived_on'] : [] as $path => $hash) {
            if (is_string($hash)) {
                $waivedOn[(string) $path] = $hash;
            }
        }

        return new self(
            $row['receipt'],
            $row['at'],
            array_values(array_filter(is_array($row['tests'] ?? null) ? $row['tests'] : [], is_string(...))),
            $commits,
            $waivedOn,
        );
    }
}
