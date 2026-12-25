<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\State;

use Semitexa\Dev\Application\Service\Ai\Decision\Stabilization;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskFiling;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;

/**
 * What "make it" means right now, read from the backlog (ep-make-it-for-every-agent).
 *
 * The choice lives here and not in a skill's text, so every agent, in every
 * runtime, gets the same answer:
 *
 *   empty    nothing to work on yet: interview the architect and fill the backlog.
 *            Filing what they say as it comes must not end the interview, so with
 *            questions open this stays the state until something is approved.
 *   work     an approved task is open: here it is, and how to take it through
 *   waiting  what is open is blocked or another agent's: nothing to take now
 *   ideas    nothing approved is open, ideas are: offer them, take none
 *   done     everything is closed: say so and ask for new ideas
 *
 * Only `work` tells an agent to come back, so a loop ends by itself.
 *
 * In the stabilization mode blockers go first, `say` names the mode and when
 * it ends, and a finding off the path is filed as an idea, never looked for.
 */
final readonly class MakeItPlan
{
    /** How an answer of the architect's is written down, the same in every state. */
    private const RECORD = 'bin/semitexa ai:decision record --words="<their words>" --means="<what it means for the work>" --applies-to=<tag> --scope=standing|once';

    public const EMPTY = 'empty';
    public const WORK = 'work';
    public const WAITING = 'waiting';
    public const IDEAS = 'ideas';
    public const DONE = 'done';

    private const LISTED = 10;

    /**
     * @param list<array{id: string, title: string, epic: string, status: string, phase: ?string, bug: bool, spec: ?string, accept: list<string>, spec_changed: bool, next_step: ?string, context_refs: list<string>}> $tasks what the state names: the task to take, the ones left, or the ideas
     * @param list<string> $areas
     */
    private function __construct(
        public string $state,
        public array $tasks,
        public int $total,
        private int $openQuestions = 0,
        private ?string $charterError = null,
        private bool $hasTasks = false,
        private ?Phase $only = null,
        private ?Stabilization $mode = null,
        private array $areas = [],
    ) {}

    /**
     * @param list<Task> $tasks the whole backlog
     * @param callable(string): bool $heldByAnother whether another live agent holds this task
     * @param string|null $mine the task this session already holds
     * @param int $openQuestions what the charter still needs from the architect
     * @param string|null $charterError why the charter cannot be read, which is no complete charter
     * @param Phase|null $only narrows the question to one phase: what is not in it is not this run's
     * @param Stabilization|null $mode the stabilization mode, when it is on
     * @param list<string> $areas narrows it to these areas and to the tasks that name none: another area's are left to whoever works there
     */
    public static function of(array $tasks, bool $withFramework, callable $heldByAnother, ?string $mine, int $openQuestions = 0, ?string $charterError = null, ?Phase $only = null, ?Stabilization $mode = null, array $areas = []): self
    {
        $plan = self::decide($tasks, $withFramework, $heldByAnother, $mine, $openQuestions, $charterError, $only, $mode !== null, $areas);

        return $mode === null && $areas === [] ? $plan : new self($plan->state, $plan->tasks, $plan->total, $plan->openQuestions, $plan->charterError, $plan->hasTasks, $plan->only, $mode, $areas);
    }

    /**
     * @param list<Task> $tasks
     * @param callable(string): bool $heldByAnother
     * @param list<string> $areas
     */
    private static function decide(array $tasks, bool $withFramework, callable $heldByAnother, ?string $mine, int $openQuestions, ?string $charterError, ?Phase $only, bool $blockersFirst, array $areas): self
    {
        // Whether the project has begun is asked of all of it, what to take only of the areas named.
        $isOurs = static fn (Task $t): bool => $areas === [] || $t->area === null || $t->id === $mine || in_array($t->area, $areas, true);
        $inScope = array_values(array_filter($tasks, static fn (Task $t): bool => $t->status !== TaskStatus::DISCARDED && BacklogProgress::inScope($t, $withFramework)));
        if ($inScope === []) {
            // Not the same as nothing at all: say what the option would show.
            return new self(self::EMPTY, [], count(array_filter($tasks, static fn (Task $t): bool => $t->status !== TaskStatus::DISCARDED && $isOurs($t))), $openQuestions, $charterError);
        }

        $isOpen = static fn (Task $t): bool => $t->status !== TaskStatus::DONE;
        $ours = array_values(array_filter($inScope, $isOurs));
        $open = array_values(array_filter($ours, $isOpen));
        $approved = array_values(array_filter($open, static fn (Task $t): bool => BacklogProgress::counts($t) && ($only === null || $t->id === $mine || TaskFiling::phaseOf($t->phase, $t->recipe) === $only)));
        usort($approved, static fn (Task $a, Task $b): int => [self::rank($a, $mine, $blockersFirst), $a->createdAt, $a->id] <=> [self::rank($b, $mine, $blockersFirst), $b->createdAt, $b->id]);
        foreach ($approved as $task) {
            if ($task->status !== TaskStatus::BLOCKED && !$heldByAnother($task->id)) {
                return new self(self::WORK, [self::row($task)], count($approved));
            }
        }
        if ($approved !== []) {
            return self::listing(self::WAITING, $approved);
        }
        // Only before the first approval (a closed legacy bug approved nothing): a project that has done its work is done,
        // whatever its charter still lacks.
        if (array_filter($inScope, $isOpen) !== [] && ($openQuestions > 0 || $charterError !== null) && array_filter($inScope, static fn (Task $t): bool => $t->isApproved()) === []) {
            return new self(self::EMPTY, [], 0, $openQuestions, $charterError, true);
        }
        if ($only !== null) {
            return new self(self::DONE, [], 0, only: $only);
        }

        $ideas = array_values(array_filter($open, static fn (Task $t): bool => !BacklogProgress::counts($t)));

        if ($ideas === []) {
            return new self(self::DONE, [], 0);
        }
        $listed = self::listing(self::IDEAS, $ideas);

        // Approved by someone, not only counted: a closed legacy bug counts and approved nothing.
        return new self(self::IDEAS, $listed->tasks, $listed->total, hasTasks: array_filter($ours, static fn (Task $t): bool => $t->isApproved()) !== []);
    }

    /**
     * Bugs first, then work, right, fast; a task with no phase last. What this session already holds comes before all of them.
     * In the stabilization mode a blocker comes before every bug that is none.
     */
    private static function rank(Task $task, ?string $mine, bool $blockersFirst = false): int
    {
        return match (true) {
            $task->id === $mine => 0,
            $blockersFirst && TaskFiling::blockerOf($task) !== null => 1,
            TaskFiling::isBug($task->recipe) => 2,
            $task->phase === Phase::WORK => 3,
            $task->phase === Phase::RIGHT => 4,
            $task->phase === Phase::FAST => 5,
            default => 6,
        };
    }

    /** @param list<Task> $tasks */
    private static function listing(string $state, array $tasks): self
    {
        return new self($state, array_map(self::row(...), array_slice($tasks, 0, self::LISTED)), count($tasks));
    }

    /** @return array{id: string, title: string, epic: string, status: string, phase: ?string, bug: bool, spec: ?string, accept: list<string>, spec_changed: bool, next_step: ?string, context_refs: list<string>} */
    private static function row(Task $task): array
    {
        return [
            'id' => $task->id,
            'title' => $task->title,
            'epic' => $task->epicId,
            'status' => $task->status->value,
            'phase' => TaskFiling::phaseOf($task->phase, $task->recipe)?->value,
            'bug' => TaskFiling::isBug($task->recipe),
            'spec' => $task->spec,
            'accept' => $task->accept,
            'spec_changed' => $task->specChangedSinceApproval(),
            'next_step' => $task->nextStep,
            'context_refs' => $task->contextRefs,
        ];
    }

    /** Only here is there more to do without the architect. */
    public function goOn(): bool
    {
        return $this->state === self::WORK;
    }

    /** What to tell the architect, for the agent to put in their language. */
    public function say(): string
    {
        return $this->said() . ($this->mode !== null ? ' ' . $this->mode->label() . ': blockers first; any other finding is filed as an idea.' : '');
    }

    private function said(): string
    {
        $for = $this->areas === [] ? '' : ' for area ' . implode(', ', $this->areas);

        return match ($this->state) {
            self::EMPTY => match (true) {
                $this->charterError !== null => 'The project charter cannot be read, and it comes before any work.',
                $this->hasTasks => sprintf('The charter is not finished: %d questions are open. Finish the interview before any work.', $this->openQuestions),
                $this->openQuestions > 0 => 'The backlog is empty. Before any code, find out what this project is: interview the architect.',
                default => 'The backlog is empty and the charter is complete: find out what must work first.',
            } . ($this->total > 0 ? sprintf(' %d framework tasks%s are left out: --with-framework counts them.', $this->total, $for) : ''),
            self::WORK => sprintf('Taking %s: %s (%d open%s).', $this->tasks[0]['id'], $this->tasks[0]['title'], $this->total, $for)
                . ($this->tasks[0]['spec_changed'] ? ' Its spec changed after the owner approved it.' : ''),
            self::WAITING => sprintf('Nothing to take now%s: %d open, all blocked, set aside or held by another agent. Show the architect what they wait for.', $for, $this->total),
            self::IDEAS => sprintf($this->hasTasks ? 'Everything approved%s is closed. %d ideas are waiting: offer them and ask which to approve.' : 'Nothing is approved%s yet. %d ideas are waiting: offer them and ask which to approve.', $for, $this->total),
            default => match (true) {
                $this->only !== null => "Nothing approved is open under {$this->only->value}{$for}.",
                $this->areas !== [] => "Nothing is open{$for}. Are there any new ideas?",
                default => 'Everything is done. Are there any new ideas?',
            },
        };
    }

    /**
     * @param string $command how this agent runs ai:make-it again
     * @param list<string>|null $ownerDecides what the charter keeps for the architect; null when it cannot be read
     * @param list<string>|null $decidedOn what an active decision of the architect's speaks for (its applies-to); null when unknown
     * @return list<string>
     */
    public function steps(string $command, ?array $ownerDecides = null, ?array $decidedOn = null): array
    {
        // Filed with no area, a task is anybody's: another area's run may take it.
        $area = $this->areas === [] ? '' : ' --area=<its area>';

        return match ($this->state) {
            self::EMPTY => $this->charterError !== null ? ["The project charter cannot be read ({$this->charterError}). Show the architect and fix or remove it, then run {$command} again."] : [
                $this->openQuestions > 0
                    ? "Ask the architect the question under interview, in their language and your own words, and record the answer as it says. {$this->openQuestions} left; run {$command} after each answer for the next one. They can stop at any point: it resumes where it stopped."
                    : 'The charter is complete. Ask the architect what must work first, and what a user should be able to do on day one; offer what the goal and the signs of success suggest (bin/semitexa ai:charter show has them).',
                'As the answers come, file them: bin/semitexa ai:epic start --id=<id> --title="<what>" --goal="<why>", then bin/semitexa ai:work start --id=<id> --epic=<epic> --title="<what>" --phase=work' . $area . ' for each piece of work. If the architect has a spec, cut it into tasks the same way, each small enough to prove with a test.',
                'Show the architect the list. On their yes: bin/semitexa ai:work:approve --epic=<id> --words="<what they said>".',
                'Run ' . $command . ' again.',
            ],
            self::WORK => self::stepsFor($this->tasks[0]['id'], $command, $ownerDecides, $decidedOn, $this->mode, $this->tasks[0]['spec_changed'], count($this->tasks[0]['accept']), $area),
            self::WAITING => ['Commit var/ai-work if it changed. Name each task and what it waits for, then stop: a question for the architect is in its next step. When they answer, record it before you act on it: ' . self::RECORD . '.'],
            self::IDEAS => ['Commit var/ai-work if it changed. Offer them and take none. On a yes: bin/semitexa ai:work:approve --id=<id> --words="<what they said>", then run ' . $command . ' again.'],
            default => [$this->only !== null ? ($this->mode !== null ? 'Commit var/ai-work if it changed, then stop here and report: in the stabilization mode nothing more is looked for under a phase.' : 'Commit var/ai-work if it changed, then stop here, or find what this phase owes and file it' . ($area === '' ? '' : ' with' . $area) . '.') : 'Commit var/ai-work if it changed, then stop here. A new idea goes in with ai:work start' . $area . '; on a yes, approve it and run ' . $command . ' again.'],
        };
    }

    /**
     * The line between what the agent decides and what it asks, as the
     * charter draws it (tk-authority-boundary).
     *
     * @param list<string>|null $ownerDecides
     * @return list<string>
     */
    private static function authority(?array $ownerDecides): array
    {
        return match (true) {
            $ownerDecides === null => [],
            $ownerDecides === [] => ['Every decision is yours: the charter leaves the architect none (owner_decides). Make each and say what you chose.'],
            default => ['Ask the architect before you decide any of these, the charter keeps them (owner_decides): ' . implode('; ', $ownerDecides) . '. Every other choice, the technical ones above all, is yours: make it and say what you chose.'],
        };
    }

    /**
     * The architect's word given before is looked up, and a new one written
     * down, so no agent asks them the same thing twice
     * (tk-make-it-through-decisions).
     *
     * @param list<string>|null $decidedOn
     */
    private static function decisions(?array $decidedOn): string
    {
        $active = match (true) {
            $decidedOn === null => '',
            $decidedOn === [] => ' (none is active yet)',
            default => ' (active now on: ' . implode(', ', $decidedOn) . ')',
        };

        return 'Before you ask the architect anything, look for their word already given: bin/semitexa ai:decision list --applies-to=<tag>' . $active . '. An active decision answers it; a once decision is spent by the act it allows: bin/semitexa ai:decision consume --id=<id> --act="<what you did>". Record each new answer: ' . self::RECORD . '.';
    }

    /**
     * @param list<string>|null $ownerDecides
     * @param list<string>|null $decidedOn
     * @return list<string>
     */
    private static function stepsFor(string $id, string $command, ?array $ownerDecides, ?array $decidedOn, ?Stabilization $mode = null, bool $specChanged = false, int $scenarios = 0, string $area = ''): array
    {
        $file = 'bin/semitexa ai:work start --id=<id> --epic=<epic> --title="<what>" --context-ref=<path>' . $area;
        $found = $mode === null
            ? 'Found a bug or debt off your path? File it and carry on: ' . $file . ' with --recipe=fix_bug, or --phase=right, or --phase=fast. File what this task showed you; do not go looking for more.'
            : 'Found a bug or debt off your path? ' . $mode->label() . ': file it as an idea and carry on: ' . $file . ' --evidence="<command> => <its output>", with no recipe and no phase. Only a blocker counts at once: add --recipe=fix_bug --blocker=<' . implode('|', TaskFiling::BLOCKERS) . '>. One class of finding is one ticket; end your report with Done / Quarantined (the idea ids). Do not go looking for more.';

        return [
            ...($specChanged ? ["The spec of {$id} is not what the owner approved (spec_changed_since_approval): show it to them as it is now and ask whether it stands. On their yes: bin/semitexa ai:work:approve --id={$id} --spec-hash=<spec_hash from ai:work show, as you showed it> --words=\"<what they said>\". Build nothing on it before that."] : []),
            "Claim it: bin/semitexa ai:work update --id={$id} --status=in_progress.",
            'Do it, with a test: a task counts as done only when a test proves it. Docs and config need none.',
            ...self::authority($ownerDecides),
            self::decisions($decidedOn),
            $found,
            'If it shows on a page, open that page in a browser and look at it, in light and dark, with a screenshot if you cannot: a passing test does not see what a person sees. If it looks broken, fix it, or block the task, before going on.',
            "Run bin/semitexa ai:verify --trace={$id} and wait for its verdict in this turn: with end-to-end tests it takes minutes, so run it in the foreground with the longest timeout your shell tool allows, not in the background (tk-make-it-stops-after-one-task). Go on only on a pass: never close a task on a fail. A failure you think this change did not cause is still not a pass: file it as a task of its own, block this one on it (bin/semitexa ai:work update --id={$id} --status=blocked --next-step=\"waits for <the new id>\"), say both in the report, and go to the last step. A verdict that is neither (incomplete, skipped, nothing_to_verify): name the task's files with --files=<paths> and verify again. Three verdicts in a row that are not a pass, or a decision that is the architect's: bin/semitexa ai:work update --id={$id} --status=blocked --next-step=\"<what it needs>\", and go to the last step.",
            "Commit this task alone, with a line Task: {$id}. Do not push unless the project's charter says to.",
            ...($scenarios > 0 ? ["{$id} has {$scenarios} acceptance scenario(s) (ai:work show lists them). Closing answers each one: --proves=<n>=<test target that passed in your ai:verify run, e.g. phpunit:SomeTest>, or --unproved=<n>=<why no test can, 20 characters or more>. A refusal lists the scenarios and the tests that passed."] : []),
            "Close it: bin/semitexa ai:work update --id={$id} --status=done, then commit var/ai-work, so the backlog travels with the code in its final state (unless the project's .gitignore keeps it out). A close with no proof is refused: verify again as it says, or, only when no test can prove the task, add --no-proof-because=\"<why>\".",
            'Run ' . $command . ' again and do what it says. Stop only when it says go_on: false.',
        ];
    }
}
