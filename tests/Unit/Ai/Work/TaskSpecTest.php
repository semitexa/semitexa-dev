<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Work;

use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskApproval;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;

/**
 * The spec is what the owner approves: a text of its own, apart from the next
 * step, with its hash kept in the approval (tk-task-spec-frozen-at-approval).
 */
final class TaskSpecTest extends TestCase
{
    private const NOW = '2026-12-01T00:00:00+00:00';

    private function task(?string $spec, ?TaskApproval $approval): Task
    {
        return new Task('tk-a', 'ep-a', 't', TaskStatus::NEW, '', 'low', [], 'next', 'tk-a', self::NOW, self::NOW, $approval, null, null, null, $spec);
    }

    private function approved(string $by = 'owner', ?string $specOfApproval = 'when a -> then b'): TaskApproval
    {
        return new TaskApproval($by, 'Так', self::NOW, Task::specHash($specOfApproval));
    }

    public function test_the_hash_ignores_line_endings_and_the_edges_and_is_none_for_a_blank_spec(): void
    {
        self::assertSame(hash('sha256', "when a\nthen b"), Task::specHash("  when a\r\nthen b\n\n"));
        self::assertSame(Task::specHash('x'), Task::specHash(" x\n"));
        self::assertNotSame(Task::specHash('x'), Task::specHash('y'));
        self::assertNull(Task::specHash(null));
        self::assertNull(Task::specHash(" \r\n\t"));
    }

    public function test_a_task_keeps_its_spec_through_a_save_and_a_reload(): void
    {
        $row = $this->task("line one\nline two", $this->approved(specOfApproval: "line one\nline two"))->toArray();

        self::assertSame("line one\nline two", $row['spec']);
        self::assertSame(Task::specHash("line one\nline two"), $row['approval']['spec_hash'] ?? null);
        $again = Task::fromArray($row);
        self::assertSame("line one\nline two", $again->spec);
        self::assertSame(Task::specHash("line one\nline two"), $again->approval?->specHash);
    }

    public function test_a_task_file_written_before_the_spec_existed_has_none_and_nothing_changed(): void
    {
        $task = Task::fromArray(['id' => 'tk-old', 'epic_id' => 'ep-a', 'approval' => ['by' => 'owner', 'words' => 'Так', 'at' => self::NOW]]);

        self::assertNull($task->spec);
        self::assertNull($task->approval?->specHash);
        self::assertFalse($task->specChangedSinceApproval());
        self::assertSame(['by' => 'owner', 'words' => 'Так', 'at' => self::NOW], $task->approval?->toArray(), 'no spec_hash for an approval that had no spec');
    }

    public function test_a_next_step_never_replaces_the_spec_but_the_spec_can_be_replaced(): void
    {
        $task = $this->task('when a -> then b', null);

        self::assertSame('when a -> then b', $task->with(nextStep: 'a different step')->spec);
        self::assertSame('a different step', $task->with(nextStep: 'a different step')->nextStep);
        self::assertSame('when c -> then d', $task->with(spec: 'when c -> then d')->spec);
        self::assertSame('when a -> then b', $task->withApproval($this->approved(), self::NOW)->spec);
        self::assertSame('when a -> then b', $task->withProof(null)->spec);
    }

    public function test_the_spec_is_changed_only_after_an_owners_approval_of_another_one(): void
    {
        self::assertFalse($this->task('s', null)->specChangedSinceApproval(), 'an idea has nothing approved');
        self::assertFalse($this->task('when a -> then b', $this->approved())->specChangedSinceApproval());
        self::assertFalse($this->task("when a -> then b\r\n", $this->approved())->specChangedSinceApproval(), 'only the edges and line endings differ');
        self::assertTrue($this->task('when a -> then c', $this->approved())->specChangedSinceApproval());
        self::assertTrue($this->task('a spec given after the yes', $this->approved(specOfApproval: null))->specChangedSinceApproval());
        self::assertTrue($this->task(null, $this->approved())->specChangedSinceApproval(), 'a spec taken away is a change too');
        self::assertFalse($this->task(null, $this->approved(specOfApproval: null))->specChangedSinceApproval());
    }

    public function test_the_spec_is_taken_away_by_an_empty_one_and_kept_by_none(): void
    {
        $task = $this->task('when a -> then b', null);

        self::assertNull($task->with(spec: '')->spec);
        self::assertSame('when a -> then b', $task->with(spec: null, nextStep: 'x')->spec);
    }

    public function test_an_approval_by_rule_is_not_judged_by_the_spec(): void
    {
        self::assertFalse($this->task('anything', $this->approved('rule', 'something else'))->specChangedSinceApproval());
    }

    public function test_the_flag_is_in_the_view_only_when_the_spec_moved_and_never_in_the_stored_record(): void
    {
        $moved = $this->task('when a -> then c', $this->approved());
        $kept = $this->task('when a -> then b', $this->approved());

        self::assertTrue($moved->toView()['spec_changed_since_approval'] ?? false);
        self::assertArrayNotHasKey('spec_changed_since_approval', $kept->toView());
        self::assertSame('when a -> then c', $moved->toArray()['spec']);
        self::assertArrayNotHasKey('spec_changed_since_approval', $moved->toArray());
        self::assertSame($kept->toArray() + ['spec_hash' => Task::specHash('when a -> then b')], $kept->toView(), 'the view adds the hash of the spec, to be named when approving');
        $noSpec = $this->task(null, null)->toView();
        self::assertSame('next', $noSpec['next_step']);
        self::assertArrayNotHasKey('spec_hash', $noSpec);
    }
}
