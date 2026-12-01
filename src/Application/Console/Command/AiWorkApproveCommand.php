<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentRegistry;
use Semitexa\Dev\Application\Service\Ai\Presence\BacklogActivity;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceEventKind;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceStore;
use Semitexa\Dev\Application\Service\Ai\Work\EpicStore;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskApproval;
use Semitexa\Dev\Application\Service\Ai\Work\TaskFiling;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStore;
use Semitexa\Dev\Application\Service\Ai\Work\WorkId;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A task is an idea until the owner approves it (ep-project-progress-from-backlog).
 *
 *   bin/semitexa ai:work:approve --id=tk-login --words="Так, робимо логін"
 *   bin/semitexa ai:work:approve --epic=ep-shop --words="Затверджую весь перелік"
 *   bin/semitexa ai:work:approve --id=tk-login --revoke --words="Поки відкладаємо"
 *
 * The owner usually says this to an agent, so the agent runs the command and
 * --words keeps what the owner said. A discarded task cannot be approved: an
 * epic passes over it and --id refuses it. --revoke reaches discarded tasks too,
 * because one reopened later must not come back approved. An approval already
 * given stays as it was. A bug counts by what it is, not by an approval, so
 * --revoke cannot take it back: --id says so and an epic leaves it. A bug nobody
 * wants is discarded.
 */
#[AsCommand(name: 'ai:work:approve', description: 'Approve a task or a whole epic for implementation, or return it to ideas; approved tasks and bugs count towards progress')]
final class AiWorkApproveCommand extends BaseCommand
{
    private const ARTIFACT = 'semitexa.ai-work.approval/v1';

    #[InjectAsReadonly]
    protected TaskStore $taskStore;

    #[InjectAsReadonly]
    protected EpicStore $epicStore;

    #[InjectAsReadonly]
    protected TraceStore $traceStore;

    public function __construct()
    {
        parent::__construct('ai:work:approve');
    }

    protected function configure(): void
    {
        $this
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'The task to approve')
            ->addOption('epic', null, InputOption::VALUE_REQUIRED, 'Approve every task in this epic except discarded ones')
            ->addOption('words', null, InputOption::VALUE_REQUIRED, 'The owner\'s own words')
            ->addOption('by', null, InputOption::VALUE_REQUIRED, 'Who decided (default: owner)')
            ->addOption('spec-hash', null, InputOption::VALUE_REQUIRED, 'With --id: the spec_hash (8 or more hex characters of it) of the spec the owner was shown; refused, under the lock, if the task\'s spec is not that one now')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Return to ideas instead of approving')
            ->addOption('json', null, InputOption::VALUE_NONE, 'One JSON envelope (always; kept for the ai:* convention)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        BacklogActivity::announce($output, new AgentRegistry(ProjectRoot::get()), ProjectRoot::get());
        $id = self::text($input, 'id');
        $epicId = self::text($input, 'epic');
        $words = self::text($input, 'words');
        if (($id === '') === ($epicId === '')) {
            return $this->fail($output, 'name what to approve: --id or --epic, one of them');
        }
        if ($words === '') {
            return $this->fail($output, '--words is required: what the owner said');
        }
        $by = self::text($input, 'by');
        if (!mb_check_encoding($words . $by, 'UTF-8')) {
            return $this->fail($output, '--words and --by must be valid UTF-8');
        }
        $revoke = (bool) $input->getOption('revoke');
        $seen = self::text($input, 'spec-hash');
        if ($seen !== '' && ($id === '' || $revoke || preg_match('/\A[0-9a-f]{8,64}\z/', $seen) !== 1)) {
            return $this->fail($output, '--spec-hash names the spec of one task the owner is approving: use it with --id, as 8 to 64 lower-case hex characters of spec_hash, and not with --revoke');
        }

        try {
            $tasks = $id !== '' ? [$this->taskStore->get($id)] : $this->tasksOfEpic($epicId, $revoke);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->fail($output, $e->getMessage());
        }

        if ($id !== '' && !$revoke && $tasks[0]->status === TaskStatus::DISCARDED) {
            return $this->fail($output, "task '{$id}' is discarded: reopen it first if it is wanted after all");
        }
        if ($id !== '' && $revoke && $tasks[0]->status !== TaskStatus::DISCARDED && TaskFiling::isBug($tasks[0]->recipe)) {
            return $this->fail($output, "task '{$id}' is a bug: it counts whatever its approval says; if nobody wants it: ai:work update --id={$id} --status=discarded");
        }

        $by = $by !== '' ? $by : 'owner';
        $now = date('c');

        $byId = $id !== '';
        $changed = [];
        $unchanged = [];
        $specChanged = [];
        $failed = [];
        foreach ($tasks as $task) {
            // A named spec is checked under the lock whatever the task is, so it is not passed over here.
            if ($seen === '' && self::staysAsItIs($task, $revoke, $byId)) {
                $unchanged[] = $task->id;
                self::heldForSpec($task, $revoke, $byId) && $specChanged[] = $task->id;
                continue;
            }
            // One broken task file must not stop the rest, or a rerun stops at it forever.
            try {
                // Judged again under the lock: the task may have moved since the listing.
                $wrote = false;
                $held = false;
                $this->taskStore->change($task->id, static function (Task $current) use ($by, $words, $now, $revoke, $seen, $byId, &$wrote, &$held): Task {
                    // Before anything else, under the lock: an approval is of the text the owner was shown, not of what is there by now.
                    $hash = Task::specHash($current->spec);
                    if ($seen !== '' && ($hash === null || !str_starts_with($hash, $seen))) {
                        throw new \RuntimeException("the spec of '{$current->id}' is not the one the owner was shown (spec_hash now " . ($hash === null ? 'none' : substr($hash, 0, 12)) . '): show it again and approve that');
                    }
                    if (self::staysAsItIs($current, $revoke, $byId)) {
                        $held = self::heldForSpec($current, $revoke, $byId);

                        return $current;
                    }
                    $wrote = true;

                    // The spec as it is under the lock is what the owner approves: its hash is kept with their words.
                    return $current->withApproval($revoke ? null : new TaskApproval($by, $words, $now, Task::specHash($current->spec)), $now);
                });
                if (!$wrote) {
                    $unchanged[] = $task->id;
                    $held && $specChanged[] = $task->id;
                    continue;
                }
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                $failed[$task->id] = $e->getMessage();
                continue;
            }
            $this->trace($task, $revoke ? "task '{$task->id}' returned to ideas" : "task '{$task->id}' approved", $words, $by);
            $changed[] = $task->id;
        }

        $this->emit($output, [
            'status' => $failed === [] ? 'ok' : 'partial',
            'action' => $revoke ? 'revoked' : 'approved',
            'changed' => $changed,
            'unchanged' => $unchanged,
            'spec_changed' => $specChanged,
            'failed' => $failed,
        ]);

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What this run leaves alone. An approval by rule does not count as already
     * approved: the owner's word goes on the task, and outlives the rule. An
     * approval whose spec has changed since is not left as it was when one task
     * is named (--id): approving again is how the owner takes the new spec. An
     * epic is approved as a list of titles, so it never takes a changed spec on
     * their behalf: such a task stays flagged and is named in `spec_changed`.
     * A discarded task takes no approval, and a live bug cannot lose one.
     */
    private static function staysAsItIs(Task $task, bool $revoke, bool $byId = true): bool
    {
        return $revoke
            ? !$task->isApproved() || ($task->status !== TaskStatus::DISCARDED && TaskFiling::isBug($task->recipe))
            : (TaskFiling::hasOwnersApproval($task) && (!$byId || !$task->specChangedSinceApproval())) || $task->status === TaskStatus::DISCARDED;
    }

    /** An epic's approval left this task alone only because its spec changed after the owner's yes. */
    private static function heldForSpec(Task $task, bool $revoke, bool $byId): bool
    {
        return !$revoke && !$byId && $task->status !== TaskStatus::DISCARDED && $task->specChangedSinceApproval();
    }

    /** @return list<Task> */
    private function tasksOfEpic(string $epicId, bool $withDiscarded): array
    {
        WorkId::assertValid($epicId, 'epic id');
        if (!$this->epicStore->exists($epicId)) {
            throw new \RuntimeException("epic '{$epicId}' does not exist");
        }

        return array_values(array_filter(
            $this->taskStore->list($epicId),
            static fn (Task $task): bool => $withDiscarded || $task->status !== TaskStatus::DISCARDED,
        ));
    }

    /** Best effort, as in ai:work: the approval is saved, a trace that cannot be written must not undo that. */
    private function trace(Task $task, string $summary, string $words, string $by): void
    {
        if (!$this->traceStore->exists($task->traceId)) {
            return;
        }
        try {
            $this->traceStore->append($task->traceId, TraceEventKind::NOTE, $summary, [
                'artifact' => self::ARTIFACT,
                'task_id' => $task->id,
                'words' => $words,
                'by' => $by,
            ]);
        } catch (\RuntimeException) {
        }
    }

    private static function text(InputInterface $input, string $option): string
    {
        $value = $input->getOption($option);

        return is_string($value) ? trim($value) : '';
    }

    /** @param array<string, mixed> $payload */
    private function emit(OutputInterface $output, array $payload): void
    {
        $output->writeln(json_encode(['artifact' => self::ARTIFACT] + $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}', OutputInterface::OUTPUT_RAW);
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln(json_encode(['artifact' => self::ARTIFACT, 'status' => 'error', 'error' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}', OutputInterface::OUTPUT_RAW);

        return self::FAILURE;
    }
}
