<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Dev\Application\Service\Ai\Orient\OrientBrief;
use Semitexa\Dev\Application\Service\Ai\Presence\StackEvents;
use Semitexa\Dev\Application\Service\Ai\Presence\WorkspaceActivity;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentSession;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentDocsFreshness;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentRegistry;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\InheritedGit;
use Semitexa\Dev\Application\Service\Quality\QualityAdvisor;
use Semitexa\Dev\Application\Service\Ai\Charter\CharterStore;
use Semitexa\Dev\Application\Service\Ai\Charter\OwnerQuestions;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceEventKind;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceHeader;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceStore;
use Semitexa\Dev\Application\Service\Ai\Work\Epic;
use Semitexa\Dev\Application\Service\Ai\Work\EpicStore;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStore;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Single-call session dashboard for an agent that just opened the repo.
 *
 * Fuses: git (branch + last commit + dirty flag) + active epic + in-progress
 * tasks + recent traces + last verify result + a next-step suggestion.
 *
 * Designed as the **first command** a cold-start agent runs. One tool call
 * should replace 5–6 probes (ai:ask project, ai:epic list, ai:work list,
 * ai:trace list, git status, git log).
 *
 * Cheap by construction — reads file-backed stores and runs two short shell
 * commands for git. Does NOT execute linters, verification, or graph rebuild.
 */
#[AsCommand(
    name: 'ai:orient',
    description: 'Session dashboard: git + active epic + in-progress tasks + recent traces + next step. Run this first on a cold start. --json answers a brief; --json --full gives every field.',
)]
final class AiOrientCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected EpicStore $epicStore;

    #[InjectAsReadonly]
    protected TaskStore $taskStore;

    #[InjectAsReadonly]
    protected TraceStore $traceStore;

    #[InjectAsReadonly]
    protected CharterStore $charterStore;

    public function __construct()
    {
        parent::__construct('ai:orient');
    }

    protected function configure(): void
    {
        $this
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON: a brief by default (also for non-interactive callers); add --full for every field')
            ->addOption('human', null, InputOption::VALUE_NONE, 'Force human-readable output even in non-interactive mode')
            ->addOption('traces', null, InputOption::VALUE_REQUIRED, 'How many recent traces to include', '5')
            ->addOption('full', null, InputOption::VALUE_NONE, 'Every field under --json: whole next steps, context refs, every receipt and trace (the default is a brief)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $traceLimit = max(1, min(50, (int) $input->getOption('traces')));

        $git           = $this->collectGit();
        $epics         = $this->collectEpics();
        $inProgress    = $this->collectTasksByStatus(TaskStatus::IN_PROGRESS);
        $blocked       = $this->collectTasksByStatus(TaskStatus::BLOCKED);
        $activeEpicId  = OrientBrief::activeEpicId($inProgress, $blocked, $epics);
        $recentTraces  = $this->collectRecentTraces($traceLimit);
        $lastVerify    = $this->findLastVerify($recentTraces);
        try {
            $qualityNext = (new QualityAdvisor(ProjectRoot::get()))->targets(3);
            $qualityError = null;
        } catch (\RuntimeException $e) {
            // A broken ledger is said, not shown as "nothing to improve".
            [$qualityNext, $qualityError] = [[], $e->getMessage()];
        }
        $hints         = $this->suggestNext($git, $activeEpicId, $inProgress, $blocked, $epics);
        $workingNow = $this->workingNow();
        $hints['summary'] = OrientBrief::heldElsewhere($inProgress[0]->id ?? null, $inProgress !== [] ? $this->holderOf($inProgress[0]->id, $workingNow) : null, $workingNow['you']['id'] ?? null) . $hints['summary'];
        $ownerQuestions = OwnerQuestions::of($this->charterStore);
        $hints         = OwnerQuestions::lead($hints, $ownerQuestions);

        if ($workingNow['you'] === null || !($workingNow['you']['joined'] ?? true)) {
            // Joining is how the others see you; it is first because an agent
            // that skips it is the one the others have to guess about. One that
            // bin/semitexa recognised is listed already, but with no intent.
            array_unshift($hints['commands'], [
                'cmd'  => 'ai:agent',
                'args' => ['join', '--name=<claude|codex|…>', '--intent="<what you are about to do>"', '--repo=<repo you will edit>', '--json'],
                'why'  => 'other agents see who you are and what you touch; then export SEMITEXA_AGENT_SESSION',
            ]);
        }

        $envelope = [
            'artifact'     => 'semitexa.ai-orient/v1',
            'working_now'  => $workingNow,
            'generated_at' => gmdate('c'),
            'cwd'          => getcwd() ?: '',
            'git'          => $git,
            'unshipped_commits' => \Semitexa\Dev\Application\Service\Ai\State\UnshippedCommits::in($this->getProjectRoot()), // never pushed: nobody ships them otherwise
            'backlog'      => [
                'total_epics'           => count($epics),
                'active_epic_id'        => $activeEpicId,
                'active_epic'           => $activeEpicId !== null ? $this->epicBrief($epics, $activeEpicId) : null,
                // held_by: the live agent working it, or null — an in_progress
                // task nobody live holds is one somebody walked away from.
                'in_progress_tasks'     => array_map(fn(Task $t) => $this->taskBrief($t) + ['held_by' => $this->holderOf($t->id, $workingNow)], $inProgress),
                'in_progress_count'     => count($inProgress),
                'blocked_tasks'         => array_map(fn(Task $t) => $this->taskBrief($t), $blocked),
                'blocked_count'         => count($blocked),
            ],
            'recent_traces'  => $recentTraces,
            'last_verify'    => $lastVerify,
            // Red runs of the last day nobody checked with ai:verify:receipt:
            // what a subagent saw and its parent may never have.
            'unread_failed_verify' => array_values(array_filter(
                (new \Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyReceipts($this->getProjectRoot()))->unread(86400),
                static fn (array $r): bool => $r['verdict'] !== 'pass',
            )),
            // The improvement loop's entry point: what the quality ledger says to
            // make better next. Read from the recorded baseline, measured nothing.
            'quality_next'   => $qualityNext,
            // What Semitexa asks the owner next (ep-project-charter), and how.
            'owner_questions' => $ownerQuestions,
            'quality_error'  => $qualityError,
            'suggest_next'   => $hints['summary'],
            'next_command'   => $hints['commands'],
        ];

        $forceJson  = (bool) $input->getOption('json');
        $forceHuman = (bool) $input->getOption('human');
        $useHuman   = $forceHuman || (!$forceJson && $input->isInteractive());

        if ($useHuman) {
            $this->renderHuman(new SymfonyStyle($input, $output), $envelope);
        } else {
            $full = (bool) $input->getOption('full'); // the default is the brief (tk-orient-cold-start-too-big)
            $output->writeln(json_encode($full ? $envelope : OrientBrief::of($envelope, $inProgress[0]->id ?? null, $workingNow['you']['id'] ?? null, time()), JSON_UNESCAPED_SLASHES | ($full ? JSON_PRETTY_PRINT : 0)) ?: '{}', OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }

    // ─── collectors ────────────────────────────────────────────────

    /**
     * @return array{is_repo: bool, branch: ?string, head: ?string, last_commit_summary: ?string, dirty: ?bool, ahead: ?int, behind: ?int}
     */
    private function collectGit(): array
    {
        InheritedGit::forget();
        $cwd = getcwd() ?: '';
        $cdPrefix = 'cd ' . escapeshellarg($cwd) . ' && ';

        $isRepo = trim((string) shell_exec($cdPrefix . 'git rev-parse --is-inside-work-tree 2>/dev/null')) === 'true';

        if (!$isRepo) {
            return [
                'is_repo' => false,
                'branch'  => null,
                'head'    => null,
                'last_commit_summary' => null,
                'dirty'   => null,
                'ahead'   => null,
                'behind'  => null,
            ];
        }

        $branch = trim((string) shell_exec($cdPrefix . 'git branch --show-current 2>/dev/null')) ?: null;
        $head   = trim((string) shell_exec($cdPrefix . 'git rev-parse --short HEAD 2>/dev/null')) ?: null;
        $last   = trim((string) shell_exec($cdPrefix . 'git log -1 --pretty=%s 2>/dev/null')) ?: null;
        $status = (string) shell_exec($cdPrefix . 'git status --porcelain 2>/dev/null');
        $dirty  = trim($status) !== '';

        $ahead  = null;
        $behind = null;
        if ($branch !== null) {
            $track = trim((string) shell_exec($cdPrefix . 'git rev-list --left-right --count @{u}...HEAD 2>/dev/null'));
            if ($track !== '' && preg_match('/^(\d+)\s+(\d+)$/', $track, $m)) {
                $behind = (int) $m[1];
                $ahead  = (int) $m[2];
            }
        }

        return [
            'is_repo' => true,
            'branch'  => $branch,
            'head'    => $head,
            'last_commit_summary' => $last,
            'dirty'   => $dirty,
            'ahead'   => $ahead,
            'behind'  => $behind,
        ];
    }

    /**
     * @return list<Epic>
     */
    private function collectEpics(): array
    {
        try {
            return $this->epicStore->list();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Collect tasks of a single status, most-recently-updated first.
     *
     * IN_PROGRESS and BLOCKED are kept apart on purpose: a blocked task is NOT
     * resumable work, so conflating the two made `in_progress_count` lie and
     * made suggest_next promote a blocked task as the next action.
     *
     * @return list<Task>
     */
    private function collectTasksByStatus(TaskStatus $status): array
    {
        $out = [];
        try {
            foreach ($this->taskStore->list(null, $status) as $task) {
                $out[] = $task;
            }
        } catch (\Throwable) {
            // store not initialised yet — that's fine, return what we have
        }
        usort($out, static fn(Task $a, Task $b) => strcmp($b->updatedAt, $a->updatedAt));
        return $out;
    }

    /**
     * @return list<array{id: string, created_at: string, topic: ?string, recipe: ?string, last_event: ?array{kind: string, at: string, summary: string}}>
     */
    private function collectRecentTraces(int $limit): array
    {
        try {
            $headers = $this->traceStore->list();
        } catch (\Throwable) {
            return [];
        }

        usort($headers, static fn(TraceHeader $a, TraceHeader $b) => strcmp($b->createdAt, $a->createdAt));
        $headers = array_slice($headers, 0, $limit);

        $out = [];
        foreach ($headers as $h) {
            $lastEvent = null;
            try {
                $trace = $this->traceStore->read($h->traceId);
                $events = $trace->events;
                if ($events !== []) {
                    $tail = end($events);
                    $lastEvent = [
                        'kind'    => $tail->eventKind,
                        'at'      => $tail->at,
                        'summary' => $tail->summary,
                    ];
                }
            } catch (\Throwable) {
                // skip unreadable traces
            }
            $out[] = [
                'id'         => $h->traceId,
                'created_at' => $h->createdAt,
                'topic'      => $h->topic,
                'recipe'     => $h->recipe,
                'last_event' => $lastEvent,
            ];
        }
        return $out;
    }

    /**
     * @param list<array{id: string, created_at: string, topic: ?string, recipe: ?string, last_event: ?array{kind: string, at: string, summary: string}}> $recentTraces
     * @return array{trace_id: string, at: string, summary: string, verdict: ?string}|null
     */
    private function findLastVerify(array $recentTraces): ?array
    {
        foreach ($recentTraces as $row) {
            $last = $row['last_event'];
            if ($last !== null && $last['kind'] === TraceEventKind::VERIFY_RESULT) {
                return [
                    'trace_id' => $row['id'],
                    'at'       => $last['at'],
                    'summary'  => $last['summary'],
                    'verdict'  => $this->parseVerdictFromSummary($last['summary']),
                ];
            }
        }
        // scan deeper — look through trace bodies
        foreach ($recentTraces as $row) {
            try {
                $trace = $this->traceStore->read($row['id']);
                foreach (array_reverse($trace->events) as $e) {
                    if ($e->eventKind === TraceEventKind::VERIFY_RESULT) {
                        return [
                            'trace_id' => $row['id'],
                            'at'       => $e->at,
                            'summary'  => $e->summary,
                            'verdict'  => $this->parseVerdictFromSummary($e->summary),
                        ];
                    }
                }
            } catch (\Throwable) {
                continue;
            }
        }
        return null;
    }

    private function parseVerdictFromSummary(string $summary): ?string
    {
        $lower = strtolower($summary);
        if (str_contains($lower, 'pass')) {
            return 'pass';
        }
        if (str_contains($lower, 'fail')) {
            return 'fail';
        }
        return null;
    }

    // ─── next-step suggestion ──────────────────────────────────────

    /**
     * @param array{is_repo: bool, dirty: ?bool, ...} $git
     * @param list<Task> $inProgress
     * @param list<Task> $blocked
     * @param list<Epic> $epics
     * @return array{summary: string, commands: list<array{cmd: string, args: list<string>, why: string}>}
     */
    /**
     * Every other live agent, and what is uncommitted in the workspace — the
     * two things an agent otherwise finds out by colliding with them.
     *
     * @return array{you: ?array<string, mixed>, agents: list<array<string, mixed>>, agents_elsewhere: int, activity: list<array<string, mixed>>, activity_known: bool, stack: list<array<string, mixed>>, agent_docs: string, project: string, unclaimed_fresh: list<string>, unreadable: list<string>}
     */
    private function workingNow(): array
    {
        $now = time();
        $registry = new AgentRegistry(ProjectRoot::get());
        $registry->beat();
        $you = $registry->current();
        $live = $registry->all(false, $now);
        $everyone = array_values(array_filter($live, static fn (AgentSession $a): bool => $a->id !== $you?->id));
        $others = $registry->visibleHere($everyone);
        $radar = new WorkspaceActivity(ProjectRoot::get());
        // Repo paths are matched as host paths: an agent that joined in another
        // project and edits this one's packages claims them too.
        // Only sessions this project may see can claim its repos: a claim names its session.
        $activity = $radar->dirtyRepos($registry->visibleHere($live), $now, $registry->project());

        return [
            'you' => $you?->toArray(),
            // Agents of other projects on this machine only when they work on this one; the rest are a count.
            'agents' => array_map(static fn (AgentSession $a): array => $a->toArray() + ['silent_s' => $a->secondsSilent($now), 'elsewhere' => $a->project !== $registry->project()], $others),
            'agents_elsewhere' => count($everyone) - count($others),
            'activity' => $activity,
            // false: git is not available here, so "no edits" means unknown, not clean.
            'activity_known' => $radar->gitAvailable(),
            // Fresh edits nobody declared: another session that never joined,
            // or your own work you did not list. Either way, look before you commit.
            // The shared stack's last lifecycle events: a restart took the server
            // and everyone's one-off containers down, and this says whose it was.
            'stack' => (new StackEvents(ProjectRoot::get()))->recent(3, $now),
            // A stale manual is how a whole project's agents missed "Say you are
            // here": nothing updated AGENTS.md before 2026-10-17.
            'agent_docs' => (new AgentDocsFreshness(ProjectRoot::get()))->agentsMd(),
            'project' => $registry->project(),
            'unclaimed_fresh' => array_values(array_map(
                static fn (array $r): string => $r['repo'],
                array_filter($activity, static fn (array $r): bool => $r['fresh'] && $r['claimed_by'] === []),
            )),
            'unreadable' => array_values(array_map(
                static fn (array $r): string => $r['repo'],
                array_filter($activity, static fn (array $r): bool => !$r['readable']),
            )),
        ];
    }

    /**
     * @param array{agents: list<array<string, mixed>>, you: ?array<string, mixed>, project: string} $workingNow
     */
    private function holderOf(string $taskId, array $workingNow): ?string
    {
        foreach ([...$workingNow['agents'], ...($workingNow['you'] !== null ? [$workingNow['you']] : [])] as $agent) {
            // The rule TaskClaim enforces (AgentSession::holds): the task's backlog, not where the agent joined.
            if (($agent['task'] ?? null) === $taskId && (($agent['task_project'] ?? null) ?: ($agent['project'] ?? '')) === $workingNow['project']) {
                return (string) $agent['id'];
            }
        }

        return null;
    }

    /** @return array{summary: string, commands: list<array{cmd: string, args: list<string>, why: string}>} */
    private function suggestNext(array $git, ?string $activeEpicId, array $inProgress, array $blocked, array $epics): array
    {
        $cmds = [];
        $parts = [];

        if ($inProgress !== []) {
            $top = $inProgress[0];
            $parts[] = "Resume task `{$top->id}` ({$top->status->value}) under epic `{$top->epicId}`.";
            $cmds[] = [
                'cmd'  => 'ai:work',
                'args' => ['resume', '--id=' . $top->id, '--json'],
                'why'  => "resume the in-progress task directly",
            ];
            if ($top->nextStep !== null && $top->nextStep !== '') {
                $parts[] = 'Next step on record: ' . $top->nextStep;
            }
        } elseif ($blocked !== []) {
            // No live work — only blocked tasks. A blocked task is NOT resumable:
            // surface it for unblocking, but steer the agent to pickable work.
            $top = $blocked[0];
            $n = count($blocked);
            $parts[] = $n === 1
                ? "No in-progress work. Task `{$top->id}` is blocked under epic `{$top->epicId}` — unblock it or pick new work."
                : "No in-progress work. {$n} tasks are blocked (latest `{$top->id}`) — unblock one or pick new work.";
            $cmds[] = [
                'cmd'  => 'ai:work',
                'args' => ['show', '--id=' . $top->id, '--json'],
                'why'  => 'inspect why the blocked task is stuck',
            ];
            $cmds[] = [
                'cmd'  => 'ai:work',
                'args' => ['list', '--status=new', '--json'],
                'why'  => 'find pickable (new) work instead',
            ];
        } elseif ($activeEpicId !== null) {
            $parts[] = "Epic `{$activeEpicId}` has no in-progress tasks — pick one up.";
            $cmds[] = [
                'cmd'  => 'ai:work',
                'args' => ['list', '--epic=' . $activeEpicId, '--status=new', '--json'],
                'why'  => 'list new tasks in the active epic',
            ];
        } else {
            $activeCount = 0;
            foreach ($epics as $e) {
                if (!in_array($e->status->value, ['discarded', 'archived'], true)) {
                    $activeCount++;
                }
            }
            if ($activeCount > 0) {
                $parts[] = 'No in-progress tasks. Check the backlog.';
                $cmds[] = [
                    'cmd'  => 'ai:epic',
                    'args' => ['list', '--json'],
                    'why'  => 'show active epics',
                ];
            } else {
                $parts[] = 'No active backlog. Classify the request first.';
                $cmds[] = [
                    'cmd'  => 'ai:task',
                    'args' => ['"<the request>"', '--json'],
                    'why'  => 'classify the user request into a recipe',
                ];
            }
        }

        if (($git['dirty'] ?? false) === true) {
            $parts[] = 'Working tree is dirty — verify before committing.';
            $cmds[] = [
                'cmd'  => 'ai:verify',
                'args' => ['--json'],
                'why'  => 'lint/test the current diff',
            ];
        }

        $cmds[] = [
            'cmd'  => 'ai:ask',
            'args' => ['project', '--json'],
            'why'  => 'structural overview if you need it (27 modules)',
        ];

        return [
            'summary'  => implode(' ', $parts),
            'commands' => $cmds,
        ];
    }

    // ─── formatters ────────────────────────────────────────────────

    /**
     * @param list<Epic> $epics
     * @return array{id: string, title: string, status: string, task_count: int}|null
     */
    private function epicBrief(array $epics, string $id): ?array
    {
        foreach ($epics as $e) {
            if ($e->id === $id) {
                return [
                    'id'         => $e->id,
                    'title'      => $e->title,
                    'status'     => $e->status->value,
                    'task_count' => count($e->taskIds),
                ];
            }
        }
        return null;
    }

    /**
     * @return array{id: string, epic_id: string, title: string, status: string, recipe: string, risk: string, next_step: ?string, context_refs: list<string>, updated_at: string}
     */
    private function taskBrief(Task $task): array
    {
        return [
            'id'           => $task->id,
            'epic_id'      => $task->epicId,
            'title'        => $task->title,
            'status'       => $task->status->value,
            'recipe'       => $task->recipe,
            'risk'         => $task->risk,
            'next_step'    => $task->nextStep,
            'context_refs' => $task->contextRefs,
            'updated_at'   => $task->updatedAt,
        ];
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private function renderHuman(SymfonyStyle $io, array $envelope): void
    {
        $io->title('Session dashboard (ai:orient)');

        $git = $envelope['git'];
        if ($git['is_repo']) {
            $dirty = $git['dirty'] ? 'dirty' : 'clean';
            $track = '';
            if ($git['ahead'] !== null || $git['behind'] !== null) {
                $track = " (ahead {$git['ahead']} / behind {$git['behind']})";
            }
            $io->section('Git');
            $io->writeln("  branch: {$git['branch']}{$track} — {$dirty}");
            $io->writeln("  head:   {$git['head']}  {$git['last_commit_summary']}");
        } else {
            $io->section('Git');
            $io->writeln('  (not a git repository)');
        }

        $backlog = $envelope['backlog'];
        $io->section('Backlog');
        $blockedCount = $backlog['blocked_count'] ?? 0;
        $io->writeln("  epics: {$backlog['total_epics']} total  in-progress tasks: {$backlog['in_progress_count']}  blocked: {$blockedCount}");
        if ($backlog['active_epic'] !== null) {
            $ae = $backlog['active_epic'];
            $io->writeln("  active epic: {$ae['id']}  [{$ae['status']}]  — {$ae['title']}");
        }
        foreach ($backlog['in_progress_tasks'] as $t) {
            $next = $t['next_step'] !== null && $t['next_step'] !== '' ? "  — next: {$t['next_step']}" : '';
            $io->writeln("    • [{$t['status']}] {$t['id']}  ({$t['recipe']}/{$t['risk']})  {$t['title']}{$next}");
        }
        foreach ($backlog['blocked_tasks'] ?? [] as $t) {
            $io->writeln("    ⊘ [blocked] {$t['id']}  ({$t['recipe']}/{$t['risk']})  {$t['title']}");
        }

        if ($envelope['recent_traces'] !== []) {
            $io->section('Recent traces');
            foreach ($envelope['recent_traces'] as $tr) {
                $tail = $tr['last_event'];
                $line = "  • {$tr['id']}  ({$tr['created_at']})";
                if ($tail !== null) {
                    $line .= " — last: [{$tail['kind']}] {$tail['summary']}";
                }
                $io->writeln($line);
            }
        }

        if ($envelope['last_verify'] !== null) {
            $lv = $envelope['last_verify'];
            $io->section('Last verify');
            $io->writeln("  trace: {$lv['trace_id']}  at: {$lv['at']}");
            $io->writeln("  verdict: " . ($lv['verdict'] ?? 'unknown') . "  — {$lv['summary']}");
        }

        $unreadRuns = $envelope['unread_failed_verify'] ?? [];
        if (is_array($unreadRuns) && $unreadRuns !== []) {
            $io->section('Red verify runs nobody checked (24h)');
            foreach (array_slice($unreadRuns, 0, 3) as $run) {
                if (!is_array($run)) {
                    continue;
                }
                $runBy = is_array($run['run_by'] ?? null) ? $run['run_by'] : [];
                $io->writeln(sprintf(
                    '  %s  %s  %s  by %s',
                    is_string($run['id'] ?? null) ? $run['id'] : '?',
                    is_string($run['verdict'] ?? null) ? $run['verdict'] : '?',
                    is_string($run['generated_at'] ?? null) ? substr($run['generated_at'], 0, 16) : '?',
                    is_string($runBy['agent_session'] ?? null) ? $runBy['agent_session'] : 'unknown session',
                ));
            }
            $io->writeln('  → bin/semitexa ai:verify:receipt --unread   # a run reported as green needs a receipt that holds');
        }

        $wn = $envelope['working_now'];
        $io->section('Working now');
        $io->writeln('  you: ' . match (true) {
            $wn['you'] === null => 'not joined — run ai:agent join so the others can see you',
            !($wn['you']['joined'] ?? true) => $wn['you']['id'] . ' — listed, but not joined: run ai:agent join so the others know what you are doing',
            default => $wn['you']['id'] . ' — ' . $wn['you']['intent'],
        });
        $docsWarning = match ($wn['agent_docs'] ?? AgentDocsFreshness::UNKNOWN) {
            AgentDocsFreshness::BEHIND => 'AGENTS.md is an older framework version: run bin/semitexa update — the rules you just read may be stale',
            AgentDocsFreshness::EDITED => 'AGENTS.md matches no framework version (edited here): bin/semitexa update leaves AGENTS.md.new to merge',
            AgentDocsFreshness::MISSING => 'AGENTS.md is missing: run bin/semitexa update',
            default => null,
        };
        if ($docsWarning !== null) { $io->writeln('  ⚠ ' . $docsWarning); }
        foreach ($envelope['unshipped_commits'] as $u) { $io->writeln(sprintf('  ⚠ %s (%s) has %d commit(s) nobody pushed, last: %s — push %2$s and ship it by a PR', $u['repo'], $u['branch'], $u['ahead'], $u['last'])); }
        foreach ($wn['agents'] as $a) {
            $io->writeln(sprintf(
                '  %s (%s%s, %d min ago): %s%s',
                $a['id'],
                $a['agent'],
                $a['elsewhere'] ? ', in ' . basename((string) $a['project']) : '',
                intdiv((int) $a['silent_s'], 60),
                $a['intent'],
                $a['task'] !== null ? '  [task ' . $a['task'] . ']' : '',
            ));
        }
        if ($wn['agents'] === []) {
            $io->writeln('  no other agent has joined');
        }
        if ($wn['agents_elsewhere'] > 0) { $io->writeln(sprintf('  and %d agent(s) working on other projects', $wn['agents_elsewhere'])); }
        if ($wn['stack'] !== []) {
            $io->writeln('  dev stack: last ' . StackEvents::describe($wn['stack'][0]));
        }
        if (!$wn['activity_known']) {
            $io->writeln('  ⚠ uncommitted edits unknown: git is not available here');
        }
        foreach ($wn['unreadable'] as $repo) {
            $io->writeln("  ⚠ {$repo}: git status failed — its uncommitted edits are unknown, not clean");
        }
        foreach ($wn['unclaimed_fresh'] as $repo) {
            $io->writeln("  ⚠ {$repo}: edited in the last 30 min, claimed by no agent — someone may be working there");
        }

        if ($envelope['quality_error'] !== null) {
            $io->writeln('  ⚠ ' . $envelope['quality_error']);
        }
        if ($envelope['quality_next'] !== []) {
            $io->section('Improve next (ai:quality next)');
            foreach ($envelope['quality_next'] as $t) {
                $io->writeln("  {$t['metric']} — {$t['key']}: {$t['count']}");
            }
        }

        $io->section('Next');
        $io->writeln('  ' . $envelope['suggest_next']);
        foreach ($envelope['next_command'] as $nc) {
            $io->writeln("  → bin/semitexa {$nc['cmd']} " . implode(' ', $nc['args']) . "   # {$nc['why']}");
        }
    }
}
