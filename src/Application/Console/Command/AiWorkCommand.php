<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Service\Ai\Decision\DecisionStore;
use Semitexa\Dev\Application\Service\Ai\Decision\Stabilization;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentRegistry;
use Semitexa\Dev\Application\Service\Ai\Presence\BacklogActivity;
use Semitexa\Dev\Application\Service\Ai\Presence\TaskClaim;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceEvent;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceEventKind;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceStore;
use Semitexa\Dev\Application\Service\Ai\Work\AcceptanceClaims;
use Semitexa\Dev\Application\Service\Ai\Work\BacklogHygiene;
use Semitexa\Dev\Application\Service\Ai\Work\BacklogScope;
use Semitexa\Dev\Application\Service\Ai\Work\EpicStore;
use Semitexa\Dev\Application\Service\Ai\Work\ResumeService;
use Semitexa\Dev\Application\Service\Ai\Work\ResumeSnapshot;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskAcceptance;
use Semitexa\Dev\Application\Service\Ai\Work\TaskFiling;
use Semitexa\Dev\Application\Service\Ai\Work\TaskNextCommands;
use Semitexa\Dev\Application\Service\Ai\Work\TaskProofs;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStore;
use Semitexa\Dev\Application\Service\Ai\Work\WorkId;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Work item (task) CLI — the main surface for agent decomposition and resume.
 *
 *   bin/semitexa ai:work start  --id=tk-fix-wm --epic=ep-wm --title="..." [--recipe=...] [--risk=...] [--phase=work|right|fast] [--trace=...] [--context-ref=...]* [--spec=...] [--next-step=...] [--blocker=<class> --evidence="<command> => <its output>"]
 *   bin/semitexa ai:work list   [--epic=...] [--status=new|in_progress|blocked|done[,...]] [--json]
 *   bin/semitexa ai:work show   --id=tk-fix-wm [--json]
 *   bin/semitexa ai:work update --id=tk-fix-wm [--status=...] [--title=...] [--recipe=...] [--risk=...] [--phase=...] [--spec=...] [--next-step=...] [--context-ref=...]* [--epic=...]
 *   bin/semitexa ai:work note   --id=tk-fix-wm --note="..." [--next-step=...]
 *   bin/semitexa ai:work resume --id=tk-fix-wm [--tail=5]
 *
 * `start` always links the task to a trace: if `--trace` isn't supplied the
 * task id is used as the trace id, and the trace is openOrCreate'd on the
 * fly. That way every task has a durable log, and the slugs stay aligned.
 */
#[AsCommand(name: 'ai:work', description: 'Manage work tasks: start/list/show/update/resume/note (agent-facing, NDJSON)')]
final class AiWorkCommand extends BaseCommand
{
    private const ACTION_START  = 'start';
    private const ACTION_LIST   = 'list';
    private const ACTION_SHOW   = 'show';
    private const ACTION_UPDATE = 'update';
    private const ACTION_NOTE   = 'note';
    private const ACTION_RESUME = 'resume';

    private const ALLOWED_RISK = ['low', 'medium', 'high'];

    #[InjectAsReadonly]
    protected TaskStore $taskStore;

    #[InjectAsReadonly]
    protected EpicStore $epicStore;

    #[InjectAsReadonly]
    protected TraceStore $traceStore;

    #[InjectAsReadonly]
    protected ResumeService $resumeService;

    #[InjectAsReadonly]
    protected BacklogHygiene $hygiene;

    #[InjectAsReadonly]
    protected DecisionStore $decisionStore;

    public function __construct()
    {
        parent::__construct('ai:work');
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'start | list | show | update | note | resume')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Task id (a-z, 0-9, -, _)')
            ->addOption('epic', null, InputOption::VALUE_REQUIRED, 'Epic id (required on start; on update, re-parents the task)')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'Task title')
            ->addOption('recipe', null, InputOption::VALUE_REQUIRED, 'Recipe id (see ai:task)')
            ->addOption('risk', null, InputOption::VALUE_REQUIRED, 'Risk: ' . implode('|', self::ALLOWED_RISK))
            ->addOption('phase', null, InputOption::VALUE_REQUIRED, 'work | right | fast. Filed under right or fast, or under a bug recipe, it counts at once; other new work is an idea until ai:work:approve. In the stabilization mode (an active ai:decision ' . Stabilization::ID_PREFIX . '*) only a --blocker with --evidence counts at once')
            ->addOption('blocker', null, InputOption::VALUE_REQUIRED, 'The failed release criterion a finding is (start): ' . implode('|', TaskFiling::BLOCKERS) . '; needs --evidence')
            ->addOption('evidence', null, InputOption::VALUE_REQUIRED, 'The proof of a finding (start): "<command> => <its output>"; kept on the task\'s trace, and in its approval when it is a blocker')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'Status: ' . implode('|', TaskStatus::all()) . ' (list accepts a comma list)')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED, 'List filter: ' . implode('|', BacklogScope::all()) . ' (default: active)')
            ->addOption('take-over', null, InputOption::VALUE_NONE, 'Take an in_progress task another live agent holds (update)')
            ->addOption('context-ref', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Path or symbol the task is anchored to (repeatable)')
            ->addOption('spec', null, InputOption::VALUE_REQUIRED, 'What done means, apart from the next step (start sets it, update replaces it, --spec="" takes it away; --next-step never touches it). The owner approves this text: once it changes, the task is flagged spec_changed_since_approval until ai:work:approve is run again')
            ->addOption('accept', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'An acceptance scenario, "when <trigger> -> then <outcome>" (repeatable; numbered from 1 in the order given). The owner approves them with the spec. On update the ones given replace the list; a lone blank one clears it')
            ->addOption('proves', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Closing a task that has scenarios: <n>=<test target that passed in its ai:verify run, e.g. phpunit:SomeTest>, for each scenario (repeatable)')
            ->addOption('unproved', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Closing a task that has scenarios: <n>=<why no test can answer it, 20 characters or more>, for a scenario that has no --proves (repeatable)')
            ->addOption('next-step', null, InputOption::VALUE_REQUIRED, 'One-line next step for the resuming agent')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Free-form note (appended to the linked trace)')
            ->addOption('no-proof-because', null, InputOption::VALUE_REQUIRED, 'Close a task no test can prove, with the reason: at least 20 characters, only with update --status=done, refused after a failing ai:verify run; kept on the task')
            ->addOption('tail', null, InputOption::VALUE_REQUIRED, 'How many trailing trace events to surface on resume (default 5)')
            ->addOption('trace', null, InputOption::VALUE_REQUIRED, 'Trace id for this task (defaults to the task id on start)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit a single JSON envelope instead of NDJSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        $json = (bool) $input->getOption('json');
        BacklogActivity::announce($output, new AgentRegistry(ProjectRoot::get()), ProjectRoot::get());

        return match ($action) {
            self::ACTION_START  => $this->start($input, $output, $json),
            self::ACTION_LIST   => $this->list($input, $output, $json),
            self::ACTION_SHOW   => $this->show($input, $output, $json),
            self::ACTION_UPDATE => $this->update($input, $output, $json),
            self::ACTION_NOTE   => $this->note($input, $output, $json),
            self::ACTION_RESUME => $this->resume($input, $output, $json),
            default             => $this->error($output, "unknown action: '{$action}' (expected start | list | show | update | note | resume)", $json),
        };
    }

    private function start(InputInterface $input, OutputInterface $output, bool $jsonMode): int
    {
        $id = $this->requireId($input, $output, $jsonMode);
        if ($id === null) {
            return self::FAILURE;
        }
        if ($this->taskStore->exists($id)) {
            return $this->error($output, "task '{$id}' already exists", $jsonMode);
        }

        $epicId = (string) ($input->getOption('epic') ?? '');
        if ($epicId === '') {
            return $this->error($output, '--epic is required for start', $jsonMode);
        }
        try {
            WorkId::assertValid($epicId, 'epic id');
        } catch (\InvalidArgumentException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }
        if (!$this->epicStore->exists($epicId)) {
            return $this->error($output, "epic '{$epicId}' does not exist — run ai:epic start first", $jsonMode);
        }

        $title = (string) ($input->getOption('title') ?? '');
        if ($title === '') {
            return $this->error($output, '--title is required for start', $jsonMode);
        }

        $recipe = (string) ($input->getOption('recipe') ?? '');
        $risk = $this->normaliseRisk((string) ($input->getOption('risk') ?? 'medium'), $output, $jsonMode);
        if ($risk === null) {
            return self::FAILURE;
        }

        $traceId = (string) ($input->getOption('trace') ?? $id);
        $blocker = $this->optionalString($input, 'blocker');
        $evidence = $this->optionalString($input, 'evidence');
        try {
            WorkId::assertValid($traceId, 'trace id');
            $phase = TaskFiling::phaseOf(TaskFiling::parsePhase($this->optionalString($input, 'phase')), $recipe);
            // The mode is read only when the answer turns on it; decisions that do not read refuse the filing.
            $stabilization = TaskFiling::countsByRule($phase, $recipe) && Stabilization::isOn($this->decisionStore);
            ($refused = TaskFiling::refusal($recipe, $stabilization, $blocker, $evidence)) === null || throw new \InvalidArgumentException($refused);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }
        $this->traceStore->openOrCreate($traceId, topic: $title, recipe: $recipe !== '' ? $recipe : null);

        $now = date('c');
        $refs = $this->contextRefs($input);
        $task = new Task(
            id:           $id,
            epicId:       $epicId,
            title:        $title,
            status:       TaskStatus::NEW,
            recipe:       $recipe,
            risk:         $risk,
            contextRefs:  $refs,
            nextStep:     $this->optionalString($input, 'next-step'),
            traceId:      $traceId,
            createdAt:    $now,
            updatedAt:    $now,
            approval:     TaskFiling::approvalOnFiling($phase, $recipe, $now, $stabilization, $blocker, $evidence),
            phase:        $phase,
            spec:         $this->optionalString($input, 'spec'),
            accept:       TaskAcceptance::normalise(AcceptanceClaims::strings($input->getOption('accept'))),
        );
        $this->taskStore->save($task);

        $this->traceStore->append($traceId, TraceEventKind::TASK_RESULT, "task '{$id}' started — {$title}", [
            'artifact'     => 'semitexa.ai-work.task-start/v1',
            'task_id'      => $id,
            'epic_id'      => $epicId,
            'recipe'       => $recipe,
            'risk'         => $risk,
            'phase'        => $phase?->value,
            'context_refs' => $refs,
            'next_step'    => $task->nextStep,
            'spec'         => $task->spec,
        ] + array_filter(['blocker' => $blocker, 'evidence' => $evidence], static fn (?string $v): bool => $v !== null));

        return $this->emitTask($output, $task, 'task_started', $jsonMode);
    }

    private function list(InputInterface $input, OutputInterface $output, bool $jsonMode): int
    {
        $epicId = $input->getOption('epic') !== null ? (string) $input->getOption('epic') : null;
        try {
            $statuses = TaskStatus::parseList((string) ($input->getOption('status') ?? ''));
        } catch (\InvalidArgumentException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }
        $statusLabel = $statuses === [] ? null : implode(',', array_map(static fn(TaskStatus $s): string => $s->value, $statuses));
        if ($epicId !== null) {
            try {
                WorkId::assertValid($epicId, 'epic id');
            } catch (\InvalidArgumentException $e) {
                return $this->error($output, $e->getMessage(), $jsonMode);
            }
        }

        $scopeRaw = (string) ($input->getOption('scope') ?? BacklogScope::ACTIVE->value);
        try {
            $scope = BacklogScope::parse($scopeRaw);
        } catch (\InvalidArgumentException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }

        $all = array_values(array_filter(
            $this->taskStore->list($epicId),
            static fn(Task $task): bool => $statuses === [] || in_array($task->status, $statuses, true),
        ));
        $rows = [];
        $hiddenByScope = 0;
        foreach ($all as $task) {
            $assessment = $this->hygiene->assessTask($task);
            if (!$this->hygiene->taskInScope($task, $assessment, $scope)) {
                $hiddenByScope++;
                continue;
            }
            $rows[] = $task->toArray() + [
                'quality'          => $assessment->quality->value,
                'issues'           => $assessment->issues,
                'suggested_status' => $assessment->suggestedStatus,
                'suggested_action' => $assessment->suggestedAction,
            ];
        }

        if ($jsonMode) {
            $output->writeln(json_encode([
                'artifact'        => 'semitexa.ai-work.task-list/v1',
                'epic'            => $epicId,
                'status'          => $statusLabel,
                'scope'           => $scope->value,
                'tasks'           => $rows,
                'task_count'      => count($rows),
                'hidden_by_scope' => $hiddenByScope,
                'total_in_store'  => count($all),
            ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        }

        $output->writeln(json_encode([
            'kind'            => 'summary',
            'epic'            => $epicId,
            'status'          => $statusLabel,
            'scope'           => $scope->value,
            'task_count'      => count($rows),
            'hidden_by_scope' => $hiddenByScope,
            'total_in_store'  => count($all),
        ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        foreach ($rows as $row) {
            $output->writeln(json_encode(['kind' => 'task'] + $row, JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        }
        return self::SUCCESS;
    }

    private function show(InputInterface $input, OutputInterface $output, bool $jsonMode): int
    {
        $id = $this->requireId($input, $output, $jsonMode);
        if ($id === null) {
            return self::FAILURE;
        }
        try {
            $task = $this->taskStore->get($id);
        } catch (\RuntimeException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }
        return $this->emitTask($output, $task, 'task', $jsonMode);
    }

    private function update(InputInterface $input, OutputInterface $output, bool $jsonMode): int
    {
        $id = $this->requireId($input, $output, $jsonMode);
        if ($id === null) {
            return self::FAILURE;
        }
        try {
            $task = $this->taskStore->get($id);
        } catch (\RuntimeException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }

        $statusRaw = $input->getOption('status');
        $status = null;
        if ($statusRaw !== null && $statusRaw !== '') {
            try {
                $status = TaskStatus::parse((string) $statusRaw);
            } catch (\InvalidArgumentException $e) {
                return $this->error($output, $e->getMessage(), $jsonMode);
            }
        }

        $title = $this->optionalString($input, 'title');
        $recipe = $this->optionalString($input, 'recipe');
        $riskRaw = $this->optionalString($input, 'risk');
        $risk = null;
        if ($riskRaw !== null) {
            $risk = $this->normaliseRisk($riskRaw, $output, $jsonMode);
            if ($risk === null) {
                return self::FAILURE;
            }
        }
        try {
            $phase = TaskFiling::parsePhase($this->optionalString($input, 'phase'));
            $stabilization = ($recipe !== null || $phase !== null) && Stabilization::isOn($this->decisionStore);
            ($refused = TaskFiling::refusalOfEdit($task, $recipe, $stabilization)) === null || throw new \InvalidArgumentException($refused);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }
        $nextStep = $this->optionalString($input, 'next-step');
        $spec = is_string($given = $input->getOption('spec')) ? (trim($given) === '' ? '' : $given) : null; // '' takes the spec away; null is an omitted option
        $accept = ($given = AcceptanceClaims::strings($input->getOption('accept'))) === [] ? null : TaskAcceptance::normalise($given); // [] clears them; null is an omitted option
        $refsOpt = ($refs = $this->contextRefs($input)) === [] ? null : $refs;

        // Re-parenting. Epic membership is derived from the task, so a move is
        // one field — and without this it was one field edited in the JSON by
        // hand, which leaves no trace event and no record of why. Validated
        // against the store because an unknown epic id is the orphan case
        // BacklogHygiene already reports, and creating one here is worse than
        // refusing: the task disappears from every listing that starts at an
        // epic.
        $epicId = $this->optionalString($input, 'epic');
        if ($epicId !== null) {
            try {
                WorkId::assertValid($epicId, 'epic id');
            } catch (\InvalidArgumentException $e) {
                return $this->error($output, $e->getMessage(), $jsonMode);
            }
            if (!$this->epicStore->exists($epicId)) {
                return $this->error($output, "epic '{$epicId}' does not exist — run ai:epic start first", $jsonMode);
            }
            if ($epicId === $task->epicId) {
                $epicId = null; // already there; not a change to report
            }
        }
        $movedFrom = $epicId === null ? null : $task->epicId;

        try {
            $claims = AcceptanceClaims::parse(AcceptanceClaims::strings($input->getOption('proves')), AcceptanceClaims::strings($input->getOption('unproved')));
            $claims->isEmpty() || $status === TaskStatus::DONE || throw new \InvalidArgumentException('--proves and --unproved answer the scenarios when a task is closed: use them with --status=done');
            $accept === null || $status !== TaskStatus::DONE || throw new \InvalidArgumentException('scenarios are not edited in the call that closes a task: change them first with --accept (the owner approves them), then close');
        } catch (\InvalidArgumentException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }

        // Read here, not only in the note action. --note is declared on the
        // command and its description promises the trace; update() ignored it,
        // so closing a task WITH its reasoning changed the status, printed the
        // task as updated, exited 0 and threw the reasoning away. Eighteen
        // closures in one session were recorded that way and kept none of it.
        $note = $this->optionalString($input, 'note');

        if ($title === null && $recipe === null && $risk === null && $status === null
            && $nextStep === null && $spec === null && $accept === null && $refsOpt === null && $note === null && $epicId === null && $phase === null) {
            return $this->error($output, 'update requires at least one of --title, --recipe, --risk, --status, --phase, --spec, --accept, --next-step, --context-ref, --note, --epic', $jsonMode);
        }

        $because = TaskProofs::because($reasonGiven = $this->optionalString($input, 'no-proof-because'));
        // The gate judges the task as this update would write it: a spec or scenarios edited in the same call are what is asked about.
        if (($refused = TaskProofs::refusalOfReason($reasonGiven, $status) ?? (new TaskProofs(ProjectRoot::get()))->refusalToClose($task->with(spec: $spec, accept: $accept), $status, $because, $recipe, $claims) ?? TaskClaim::claim(ProjectRoot::get(), $id, $status, (bool) $input->getOption('take-over'))) !== null) {
            return $this->error($output, $refused, $jsonMode, TaskNextCommands::afterRefusal($task, $refused));
        }
        try {
            $updated = $this->taskStore->change($id, static fn (Task $current): Task => (new TaskProofs(ProjectRoot::get()))->settle(TaskFiling::afterEdit($current->with(
                title:       $title,
                status:      $status,
                recipe:      $recipe,
                risk:        $risk,
                contextRefs: $refsOpt,
                nextStep:    $nextStep,
                updatedAt:   date('c'),
                epicId:      $epicId,
                phase:       $phase,
                spec:        $spec,
                accept:      $accept,
            ), date('c'), $stabilization && TaskFiling::isRefiled($current, $recipe, $phase)), $status, $because, $claims));
        } catch (\RuntimeException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode); // a close the proof under the lock does not support: the task was not written (the claim the gate took is already let go)
        }

        $kind = $status !== null ? TraceEventKind::NEXT_STEP : TraceEventKind::NOTE;
        $summary = match (true) {
            $status !== null  => "task '{$id}' status → {$status->value}",
            // The move is named in the summary rather than left in the payload:
            // a reader scanning a trace for where a task went reads summaries.
            $epicId !== null  => "task '{$id}' moved {$movedFrom} → {$epicId}",
            default           => "task '{$id}' updated",
        };
        $changes = array_filter([
            'title'        => $title,
            'recipe'       => $recipe,
            'risk'         => $risk,
            'status'       => $status?->value,
            'phase'        => $phase?->value,
            'next_step'    => $nextStep,
            'spec'         => $spec,
            'accept'       => $accept,
            'context_refs' => $refsOpt,
            'epic_id'      => $epicId,
            'moved_from'   => $movedFrom,
        ], static fn($v) => $v !== null);

        if ($changes !== []) {
            $this->safeAppend($updated->traceId, $kind, $summary, [
                'artifact'  => 'semitexa.ai-work.task-update/v1',
                'task_id'   => $id,
                'changes'   => $changes,
            ]);
        }

        // Its own event, and the same shape the note action writes: a reader of
        // the trace should not have to know which command spelling produced a
        // note, and the two must not drift into two shapes.
        if ($note !== null) {
            try {
                $this->appendNote($updated->traceId, $id, $note);
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                return $this->noteError($output, $updated, true, $e->getMessage(), $jsonMode);
            }
        }

        return $this->emitTask($output, $updated, 'task_updated', $jsonMode);
    }

    private function note(InputInterface $input, OutputInterface $output, bool $jsonMode): int
    {
        $id = $this->requireId($input, $output, $jsonMode);
        if ($id === null) {
            return self::FAILURE;
        }
        try {
            $task = $this->taskStore->get($id);
        } catch (\RuntimeException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }

        $note = $this->optionalString($input, 'note');
        $nextStep = $this->optionalString($input, 'next-step');
        if ($note === null && $nextStep === null) {
            return $this->error($output, 'note requires --note and/or --next-step', $jsonMode);
        }

        if ($nextStep !== null) {
            $task = $this->taskStore->change($id, static fn (Task $current): Task => $current->with(nextStep: $nextStep, updatedAt: date('c')));
        }

        if ($note !== null) {
            try {
                $this->appendNote($task->traceId, $id, $note, $nextStep);
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                return $this->noteError($output, $task, $nextStep !== null, $e->getMessage(), $jsonMode);
            }
        } else {
            $this->safeAppend($task->traceId, TraceEventKind::NOTE, "task '{$id}' next step updated", array_filter([
                'artifact'  => 'semitexa.ai-work.task-note/v1',
                'task_id'   => $id,
                'next_step' => $nextStep,
            ], static fn($v) => $v !== null));
        }

        return $this->emitTask($output, $task, 'task_noted', $jsonMode);
    }

    /**
     * One place that writes a note to a trace, so `ai:work note` and
     * `ai:work update --note` cannot end up writing two different shapes of the
     * same thing.
     */
    private function appendNote(string $traceId, string $id, string $note, ?string $nextStep = null): void
    {
        // An explicitly requested note is the primary action, not best-effort
        // trace hygiene. Missing traces and failed writes must reach the caller.
        $this->traceStore->append(
            $traceId,
            TraceEventKind::NOTE,
            "note on task '{$id}': " . $this->truncate($note, 80),
            array_filter([
                'artifact'  => 'semitexa.ai-work.task-note/v1',
                'task_id'   => $id,
                'note'      => $note,
                'next_step' => $nextStep,
            ], static fn($v) => $v !== null),
        );
    }

    private function resume(InputInterface $input, OutputInterface $output, bool $jsonMode): int
    {
        $id = $this->requireId($input, $output, $jsonMode);
        if ($id === null) {
            return self::FAILURE;
        }
        $tail = (int) ($input->getOption('tail') ?? 5);

        try {
            $snapshot = $this->resumeService->resume($id, $tail);
        } catch (\RuntimeException $e) {
            return $this->error($output, $e->getMessage(), $jsonMode);
        }

        $this->safeAppend(
            $snapshot->task->traceId,
            TraceEventKind::NEXT_STEP,
            "resuming task '{$id}' (status={$snapshot->task->status->value})",
            [
                'artifact'  => 'semitexa.ai-work.task-resume/v1',
                'task_id'   => $id,
                'status'    => $snapshot->task->status->value,
                'next_step' => $snapshot->task->nextStep,
            ],
        );

        return $this->emitResume($output, $snapshot, $jsonMode);
    }

    private function emitResume(OutputInterface $output, ResumeSnapshot $snapshot, bool $jsonMode): int
    {
        $envelope = [
            'artifact'      => 'semitexa.ai-work.task-resume/v1',
            'task'          => $snapshot->task->toView(),
            'trace_header'  => $snapshot->traceHeader?->toArray(),
            'tail_events'   => array_map(static fn(TraceEvent $e) => $e->toArray(), $snapshot->tailEvents),
            'trace_warning' => $snapshot->traceWarning,
        ];

        if ($jsonMode) {
            $output->writeln(json_encode($envelope, JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        }

        $output->writeln(json_encode([
            'kind'         => 'summary',
            'task_id'      => $snapshot->task->id,
            'status'       => $snapshot->task->status->value,
            'epic_id'      => $snapshot->task->epicId,
            'trace_id'     => $snapshot->task->traceId,
            'tail_events'  => count($snapshot->tailEvents),
            'next_step'    => $snapshot->task->nextStep,
        ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        $output->writeln(json_encode(['kind' => 'task'] + $snapshot->task->toView(), JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        if ($snapshot->traceHeader !== null) {
            $output->writeln(json_encode(['kind' => 'trace_header'] + $snapshot->traceHeader->toArray(), JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        }
        foreach ($snapshot->tailEvents as $event) {
            $output->writeln(json_encode(['kind' => 'trace_event'] + $event->toArray(), JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        }
        if ($snapshot->traceWarning !== null) {
            $output->writeln(json_encode([
                'kind'    => 'warning',
                'warning' => $snapshot->traceWarning,
            ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        }
        $output->writeln(json_encode([
            'kind'   => 'next',
            'action' => 'proceed',
            'hint'   => $snapshot->task->nextStep ?? 'no next_step recorded — inspect trace with ai:trace show --id=' . $snapshot->task->traceId,
        ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }

    private function emitTask(OutputInterface $output, Task $task, string $kind, bool $jsonMode): int
    {
        if ($jsonMode) {
            $output->writeln(json_encode([
                'artifact'     => 'semitexa.ai-work.task/v1',
                'task'         => $task->toView(),
                'next_command' => TaskNextCommands::for($task),
            ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        }
        $output->writeln(json_encode(['kind' => $kind] + $task->toView(), JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function safeAppend(string $traceId, string $kind, string $summary, array $payload): void
    {
        if ($traceId === '') {
            return;
        }
        if (!$this->traceStore->exists($traceId)) {
            return;
        }
        try {
            $this->traceStore->append($traceId, $kind, $summary, $payload);
        } catch (\RuntimeException) {
            // Trace hygiene is best-effort; never let it break the primary action.
        }
    }

    private function requireId(InputInterface $input, OutputInterface $output, bool $jsonMode): ?string
    {
        $id = (string) ($input->getOption('id') ?? '');
        if ($id === '') {
            $this->error($output, '--id is required', $jsonMode);
            return null;
        }
        try {
            WorkId::assertValid($id, 'task id');
        } catch (\InvalidArgumentException $e) {
            $this->error($output, $e->getMessage(), $jsonMode);
            return null;
        }
        return $id;
    }

    private function normaliseRisk(string $value, OutputInterface $output, bool $jsonMode): ?string
    {
        $lower = strtolower(trim($value));
        if (!in_array($lower, self::ALLOWED_RISK, true)) {
            $this->error(
                $output,
                "invalid risk '{$value}': expected one of " . implode(', ', self::ALLOWED_RISK),
                $jsonMode,
            );
            return null;
        }
        return $lower;
    }

    /**
     * @return list<string>
     */
    private function contextRefs(InputInterface $input): array
    {
        $raw = $input->getOption('context-ref');
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $ref) {
            $trimmed = trim((string) $ref);
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }
        return $out;
    }

    private function optionalString(InputInterface $input, string $name): ?string
    {
        if (!$input->hasOption($name)) {
            return null;
        }
        $value = $input->getOption($name);
        if ($value === null) {
            return null;
        }
        $value = (string) $value;
        return $value === '' ? null : $value;
    }

    private function truncate(string $value, int $max): string
    {
        // The limit is in Unicode characters; the full note stays in payload.
        return mb_strlen($value, 'UTF-8') > $max ? mb_substr($value, 0, $max - 1, 'UTF-8') . '…' : $value;
    }

    private function noteError(OutputInterface $output, Task $task, bool $taskSaved, string $reason, bool $jsonMode): int
    {
        $prefix = $taskSaved ? 'Task changes were saved, but the note' : 'The note';

        return $this->error($output, $prefix . ' could not be saved: ' . $reason, $jsonMode, [
            'task_saved' => $taskSaved,
            'note_saved' => false,
            'task'       => $task->toArray(),
        ]);
    }

    /** @param array<string, mixed> $details */
    private function error(OutputInterface $output, string $message, bool $jsonMode, array $details = []): int
    {
        $record = $jsonMode
            ? ['artifact' => 'semitexa.ai-work.task/v1', 'status' => 'error']
            : ['kind' => 'error'];
        $output->writeln(json_encode($record + ['error' => $message] + $details, JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        return self::FAILURE;
    }
}
