<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Service\Ai\Charter\CharterStore;
use Semitexa\Dev\Application\Service\Ai\Charter\OwnerQuestions;
use Semitexa\Dev\Application\Service\Ai\Decision\Decision;
use Semitexa\Dev\Application\Service\Ai\Decision\DecisionStatus;
use Semitexa\Dev\Application\Service\Ai\Decision\DecisionStore;
use Semitexa\Dev\Application\Service\Ai\Decision\Stabilization;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentRegistry;
use Semitexa\Dev\Application\Service\Ai\State\AuditRecord;
use Semitexa\Dev\Application\Service\Ai\State\AuditStore;
use Semitexa\Dev\Application\Service\Ai\State\BacklogProgress;
use Semitexa\Dev\Application\Service\Ai\State\MakeItPlan;
use Semitexa\Dev\Application\Service\Ai\Work\AiWorkOptions;
use Semitexa\Dev\Application\Service\Ai\Work\EpicStore;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskFiling;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStore;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What an agent told "make it" does next, from the state of the backlog.
 *
 *   bin/semitexa ai:make-it                    for the project's own code in ./src
 *   bin/semitexa ai:make-it --with-framework   the framework's tasks as well
 *   bin/semitexa ai:make-it --phase=right      only that phase
 *   bin/semitexa ai:make-it --except=tk-a      not this task now: its repository is busy, say
 *   bin/semitexa ai:make-it --area=shop        only tasks of that area, and those that name none
 *
 * Run it, do what it says, and run it again while go_on is true: that is the
 * whole loop, and any agent with a shell can walk it.
 */
#[AsCommand(name: 'ai:make-it', description: 'What to do next in this project: interview on an empty backlog, the next approved task with its steps, ideas to offer, or all done')]
final class AiMakeItCommand extends BaseCommand
{
    private const ARTIFACT = 'semitexa.ai-make-it/v1';

    #[InjectAsReadonly]
    protected TaskStore $taskStore;

    #[InjectAsReadonly]
    protected EpicStore $epicStore;

    #[InjectAsReadonly]
    protected AuditStore $auditStore;

    #[InjectAsReadonly]
    protected CharterStore $charterStore;

    #[InjectAsReadonly]
    protected DecisionStore $decisionStore;

    public function __construct()
    {
        parent::__construct('ai:make-it');
    }

    protected function configure(): void
    {
        $this
            ->addOption('with-framework', null, InputOption::VALUE_NONE, 'Count the framework\'s tasks as well as ./src (or ' . BacklogProgress::WITH_FRAMEWORK_ENV . '=1)')
            ->addOption('phase', null, InputOption::VALUE_REQUIRED, 'Only this phase: work | right | fast')
            ->addOption('except', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A task not to take now, for a reason outside the backlog: its repository is busy, say (repeatable)')
            ->addOption('area', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Take only tasks of this area (ai:work --area) and those that name none: the others are left to whoever works there (repeatable, or a comma list)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'One JSON envelope (the default when not interactive)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $phase = TaskFiling::parsePhase(is_string($input->getOption('phase')) ? $input->getOption('phase') : null);
            $areas = AiWorkOptions::areas($input);
        } catch (\InvalidArgumentException $e) {
            $output->writeln(json_encode(['artifact' => self::ARTIFACT, 'status' => 'error', 'error' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}', OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }
        /** @var list<string> $except */
        $except = (array) $input->getOption('except');
        $withFramework = BacklogProgress::withFramework((bool) $input->getOption('with-framework'));
        try {
            $all = $this->taskStore->list(strict: true);
            $tasks = $this->liveTasks($all);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            // A task that does not read could be the one left to do: no answer beats a wrong one.
            $output->writeln(json_encode(['artifact' => self::ARTIFACT, 'status' => 'error', 'error' => $e->getMessage() . ': repair or remove that task file', 'go_on' => false], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}', OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }
        $registry = new AgentRegistry(ProjectRoot::get());
        $self = $registry->current();
        $questions = OwnerQuestions::of($this->charterStore);
        try {
            $mode = Stabilization::of($this->decisionStore, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        } catch (\RuntimeException) {
            // Off is never guessed: an active decision may be among those that do not read. decisions.error says why.
            $mode = Stabilization::unreadable();
        }
        $plan = MakeItPlan::of(
            $tasks,
            $withFramework,
            static fn (string $id): bool => in_array($id, $except, true) || $registry->holderOf($id, $self?->id) !== null,
            $self?->task !== null && $self->holds($self->task, $registry->project()) ? $self->task : null,
            $questions['open'],
            $questions['error'],
            $phase,
            $mode,
            $areas,
        );
        $interview = $plan->state === MakeItPlan::EMPTY ? self::runnable($questions) : null;
        $ownerDecides = $this->ownerDecides();
        $decisions = $this->decisions();
        $steps = $plan->steps(implode(' ', array_filter([
            'bin/semitexa ai:make-it',
            $withFramework ? '--with-framework' : null,
            $phase !== null ? '--phase=' . $phase->value : null,
            ...array_map(static fn (string $area): string => '--area=' . $area, $areas),
            ...array_map(static fn (string $id): string => '--except=' . $id, $except),
        ])), $ownerDecides, $decisions['applies_to'] ?? null);
        [$audits, $warning] = $this->audits();
        // A misspelt area leaves its tasks to nobody, and the answer looks like any other.
        if (($unknown = array_diff($areas, array_map(static fn (Task $t): ?string => $t->area, $tasks))) !== []) {
            $warning = ltrim($warning . ' No task names the area ' . implode(', ', $unknown) . ': misspelt, or nothing is filed under it yet.');
        }
        $warning = trim($warning . ' ' . self::nobodysTasks($all, $tasks, $withFramework)) ?: null;
        // Of the whole backlog, as ai:state counts it: what an epic put away has done stays done.
        $line = BacklogProgress::of($all, $withFramework, $audits)->line();

        if ($input->isInteractive() && !(bool) $input->getOption('json')) {
            return $this->print($output, $plan, $line, $steps, $interview, $warning, $questions['error'], $decisions['error'] ?? null);
        }

        $output->writeln(json_encode([
            'artifact' => self::ARTIFACT,
            'state' => $plan->state,
            'go_on' => $plan->goOn(),
            'say' => $plan->say(),
            'line' => $line,
            'tasks' => $plan->tasks,
            'total' => $plan->total,
            'interview' => $interview,
            'steps' => $steps,
            'owner_decides' => $ownerDecides,
            // Beside approved work no interview says it, and owner_decides is null without a reason.
            'charter_error' => $questions['error'],
            'decisions' => $decisions,
            'stabilization' => $mode?->toArray(),
            'warning' => $warning,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}', OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * What the agent asks the architect about; null when the charter cannot
     * be read, which charter_error says.
     *
     * @return list<string>|null
     */
    private function ownerDecides(): ?array
    {
        try {
            return $this->charterStore->get()->ownerKeeps();
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * What the architect has already decided, by what it speaks for: the
     * decisions themselves are one ai:decision list away, and listing them all
     * here would grow every agent's context by the whole log.
     *
     * @return array{active: int, applies_to: list<string>}|array{error: string}
     */
    private function decisions(): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        try {
            $active = array_values(array_filter($this->decisionStore->list(), static fn (Decision $d): bool => $d->status($now) === DecisionStatus::ACTIVE));
        } catch (\RuntimeException $e) {
            // Said, never read as "the architect decided nothing".
            return ['error' => $e->getMessage()];
        }
        $tags = array_values(array_unique(array_map(static fn (Decision $d): string => mb_strtolower($d->appliesTo), $active)));
        sort($tags);

        return ['active' => count($active), 'applies_to' => $tags];
    }

    /**
     * The question with a command an agent can paste as it stands.
     *
     * @param array{next: array{field: string, question: string, why: string, record: string}|null, open: int, how_to_ask: ?string, error: ?string} $questions
     * @return array<string, mixed>
     */
    private static function runnable(array $questions): array
    {
        if ($questions['next'] !== null) {
            $questions['next']['record'] = 'bin/semitexa ' . $questions['next']['record'];
        }

        return $questions;
    }

    /**
     * The line beside the answer: an audit file that cannot be read must not
     * stop a loop that has tasks to take, but it is said.
     *
     * @return array{list<AuditRecord>, ?string}
     */
    private function audits(): array
    {
        try {
            return [$this->auditStore->all(), null];
        } catch (\RuntimeException $e) {
            return [[], $e->getMessage()];
        }
    }

    /**
     * A task of a closed epic is not work to take, and one whose epic is gone is
     * hidden from every listing that starts at an epic.
     *
     * @param list<Task> $all
     * @return list<Task>
     */
    private function liveTasks(array $all): array
    {
        $live = [];
        foreach ($this->epicStore->list() as $epic) {
            $live[$epic->id] = $epic->status->offersItsTasks();
        }

        return array_values(array_filter($all, static fn (Task $task): bool => $live[$task->epicId] ?? false));
    }

    /**
     * The open tasks {@see liveTasks()} leaves out. The line counts them, so without a word about
     * them it says "3 open" beside "nothing left to do".
     *
     * @param list<Task> $all
     * @param list<Task> $live
     */
    private static function nobodysTasks(array $all, array $live, bool $withFramework): string
    {
        $ids = array_map(static fn (Task $t): string => $t->id, array_filter($all, static fn (Task $t): bool => !in_array($t, $live, true)
            && !in_array($t->status, [TaskStatus::DONE, TaskStatus::DISCARDED], true)
            && BacklogProgress::inScope($t, $withFramework)));

        return $ids === [] ? '' : sprintf(
            '%d open in a closed or missing epic, so nobody is offered %s: %s. Move each to an open epic (ai:work update --id=<task> --epic=<epic>) or discard it.',
            count($ids),
            count($ids) === 1 ? 'it' : 'them',
            implode(', ', array_slice($ids, 0, 10)) . (count($ids) > 10 ? ' and ' . count($ids) - 10 . ' more' : ''),
        );
    }

    /**
     * An agent's shell can look interactive through a pipe, so what the loop
     * turns on is printed here as well, never only in the JSON.
     *
     * @param list<string> $steps
     * @param array<string, mixed>|null $interview
     */
    private function print(OutputInterface $output, MakeItPlan $plan, string $line, array $steps, ?array $interview, ?string $warning, ?string $charterError, ?string $decisionsError): int
    {
        $text = [$plan->say(), $line];
        if ($warning !== null) {
            $text[] = 'Warning: ' . $warning;
        }
        if ($charterError !== null) {
            $text[] = 'Charter cannot be read: ' . $charterError;
        }
        if ($decisionsError !== null) {
            $text[] = 'Decisions cannot be read: ' . $decisionsError;
        }
        $next = $interview['next'] ?? null;
        if (is_array($next) && is_string($next['question'] ?? null) && is_string($next['record'] ?? null)) {
            $text[] = '  Ask: ' . $next['question'];
            $text[] = '  Record: ' . $next['record'];
        }
        foreach ($plan->tasks as $task) {
            $text[] = sprintf('  %s: %s', $task['id'], $task['title']);
            if ($task['spec'] !== null) {
                $text[] = '    spec: ' . $task['spec'];
            }
            foreach ($task['accept'] as $i => $scenario) {
                $text[] = sprintf('    accept %d: %s', $i + 1, $scenario);
            }
            if ($task['next_step'] !== null) {
                $text[] = '    next: ' . $task['next_step'];
            }
        }
        foreach ($steps as $number => $step) {
            $text[] = sprintf('%d. %s', $number + 1, $step);
        }
        $text[] = sprintf('state: %s, go_on: %s', $plan->state, $plan->goOn() ? 'true' : 'false');
        foreach ($text as $row) {
            $output->writeln(OutputFormatter::escape((str_starts_with($row, '  ') ? substr($row, 0, strspn($row, ' ')) : '') . self::oneLine($row)));
        }

        return self::SUCCESS;
    }

    /**
     * Whitespace collapsed to single spaces; control characters (ESC and the
     * rest of Cc) and the bidirectional overrides that can reorder a line on
     * screen dropped. Other format characters stay: a zero-width joiner is
     * part of an emoji or a script, not a terminal command.
     */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', (string) preg_replace('/\s+/u', ' ', $text)));
    }
}
