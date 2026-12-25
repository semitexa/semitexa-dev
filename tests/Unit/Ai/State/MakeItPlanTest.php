<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\State;

use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Decision\Stabilization;
use Semitexa\Dev\Application\Service\Ai\State\MakeItPlan;
use Semitexa\Dev\Application\Service\Ai\State\Phase;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskApproval;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;

final class MakeItPlanTest extends TestCase
{
    private const NOW = '2026-11-06T00:00:00+00:00';

    /** @param list<string> $refs */
    private function task(
        string $id,
        ?Phase $phase = Phase::WORK,
        TaskStatus $status = TaskStatus::NEW,
        bool $approved = true,
        string $recipe = '',
        string $created = self::NOW,
        array $refs = [],
        ?string $area = null,
    ): Task {
        return new Task($id, 'ep-a', 't', $status, $recipe, 'low', $refs, null, $id, $created, $created, $approved ? new TaskApproval('owner', 'Так', self::NOW) : null, $phase, area: $area);
    }

    /**
     * @param list<Task> $tasks
     * @param list<string> $areas
     */
    private function planOf(array $areas, array $tasks, ?string $mine = null, int $openQuestions = 0, ?Phase $only = null): MakeItPlan
    {
        return MakeItPlan::of($tasks, false, static fn (): bool => false, $mine, $openQuestions, only: $only, areas: $areas);
    }

    /**
     * @param list<Task> $tasks
     * @param list<string> $held
     */
    private function plan(array $tasks, array $held = [], ?string $mine = null, bool $withFramework = false): MakeItPlan
    {
        return MakeItPlan::of($tasks, $withFramework, static fn (string $id): bool => in_array($id, $held, true), $mine);
    }

    public function test_an_empty_backlog_asks_for_the_interview_and_stops_the_loop(): void
    {
        $plan = $this->plan([]);

        self::assertSame(MakeItPlan::EMPTY, $plan->state);
        self::assertFalse($plan->goOn());
        self::assertStringContainsString('what must work first', $plan->steps('x')[0]);
        self::assertStringContainsString('question under interview', MakeItPlan::of([], false, static fn (): bool => false, null, 7)->steps('x')[0]);
    }

    public function test_a_backlog_of_discarded_tasks_is_empty(): void
    {
        self::assertSame(MakeItPlan::EMPTY, $this->plan([$this->task('tk-a', status: TaskStatus::DISCARDED)])->state);
    }

    public function test_filing_an_idea_does_not_end_the_interview(): void
    {
        $plan = MakeItPlan::of([$this->task('tk-idea', approved: false)], false, static fn (): bool => false, null, 6);

        self::assertSame(MakeItPlan::EMPTY, $plan->state);
        self::assertStringContainsString('6 questions are open', $plan->say());
        self::assertStringContainsString('resumes where it stopped', $plan->steps('x')[0]);
    }

    public function test_a_closed_legacy_bug_does_not_end_the_interview(): void
    {
        $plan = MakeItPlan::of([$this->task('tk-bug', status: TaskStatus::DONE, approved: false, recipe: 'fix_bug'), $this->task('tk-idea', approved: false)], false, static fn (): bool => false, null, 6);

        self::assertSame(MakeItPlan::EMPTY, $plan->state);
    }

    public function test_with_the_charter_complete_ideas_are_offered(): void
    {
        self::assertSame(MakeItPlan::IDEAS, MakeItPlan::of([$this->task('tk-idea', approved: false)], false, static fn (): bool => false, null, 0)->state);
    }

    public function test_approved_work_goes_on_with_the_charter_unfinished(): void
    {
        self::assertSame(MakeItPlan::WORK, MakeItPlan::of([$this->task('tk-a')], false, static fn (): bool => false, null, 6)->state);
    }

    public function test_finished_work_is_done_with_the_charter_unfinished(): void
    {
        self::assertSame(MakeItPlan::DONE, MakeItPlan::of([$this->task('tk-a', status: TaskStatus::DONE)], false, static fn (): bool => false, null, 6)->state);
    }

    public function test_a_phase_narrows_what_is_taken(): void
    {
        $plan = MakeItPlan::of([$this->task('tk-bug', recipe: 'fix_bug'), $this->task('tk-fast', Phase::FAST)], false, static fn (): bool => false, null, only: Phase::FAST);

        self::assertSame('tk-fast', $plan->tasks[0]['id']);
    }

    public function test_with_nothing_under_the_phase_it_says_so_and_no_more(): void
    {
        $plan = MakeItPlan::of([$this->task('tk-work'), $this->task('tk-idea', Phase::RIGHT, approved: false)], false, static fn (): bool => false, null, 3, only: Phase::RIGHT);

        self::assertSame(MakeItPlan::DONE, $plan->state);
        self::assertSame('Nothing approved is open under right.', $plan->say());
        self::assertFalse($plan->goOn());
    }

    public function test_a_phase_does_not_skip_an_open_interview(): void
    {
        $plan = MakeItPlan::of([$this->task('tk-idea', Phase::RIGHT, approved: false)], false, static fn (): bool => false, null, 6, only: Phase::RIGHT);

        self::assertSame(MakeItPlan::EMPTY, $plan->state);
    }

    public function test_what_this_session_holds_stays_first_under_another_phase(): void
    {
        $plan = MakeItPlan::of([$this->task('tk-fast', Phase::FAST), $this->task('tk-mine', Phase::WORK, TaskStatus::IN_PROGRESS)], false, static fn (): bool => false, 'tk-mine', only: Phase::FAST);

        self::assertSame('tk-mine', $plan->tasks[0]['id']);
    }

    public function test_an_area_takes_its_own_tasks_and_those_that_name_none(): void
    {
        $tasks = [
            $this->task('tk-a', created: '2026-10-01T00:00:00+00:00', area: 'billing'),
            $this->task('tk-b', created: '2026-10-02T00:00:00+00:00', area: 'shop'),
            $this->task('tk-c', created: '2026-10-03T00:00:00+00:00'),
        ];

        self::assertSame('Taking tk-a: t (3 open).', $this->planOf([], $tasks)->say());
        self::assertSame('Taking tk-b: t (2 open for area shop).', $this->planOf(['shop'], $tasks)->say());
        self::assertSame('Taking tk-c: t (1 open for area news).', $this->planOf(['news'], $tasks)->say());
        self::assertSame('Taking tk-a: t (3 open for area shop, billing).', $this->planOf(['shop', 'billing'], $tasks)->say());
    }

    public function test_another_areas_work_does_not_keep_this_ones_ideas_back(): void
    {
        $plan = $this->planOf(['shop'], [$this->task('tk-a', area: 'billing'), $this->task('tk-b', approved: false, area: 'shop')], openQuestions: 6);

        self::assertSame([MakeItPlan::IDEAS, ['tk-b'], 1], [$plan->state, array_column($plan->tasks, 'id'), $plan->total]);
        self::assertSame('Nothing is approved for area shop yet. 1 ideas are waiting: offer them and ask which to approve.', $plan->say());
    }

    public function test_another_areas_ideas_are_not_offered(): void
    {
        $plan = $this->planOf(['shop'], [$this->task('tk-a', status: TaskStatus::DONE, area: 'shop'), $this->task('tk-b', approved: false, area: 'billing')]);

        self::assertSame([MakeItPlan::DONE, [], false], [$plan->state, $plan->tasks, $plan->goOn()]);
        self::assertSame('Nothing is open for area shop. Are there any new ideas?', $plan->say());
        self::assertSame('Nothing approved is open under right for area shop.', $this->planOf(['shop'], [$this->task('tk-a', Phase::RIGHT, area: 'billing')], only: Phase::RIGHT)->say());
    }

    public function test_only_what_an_area_waits_for_is_listed(): void
    {
        $plan = $this->planOf(['shop'], [$this->task('tk-a', status: TaskStatus::BLOCKED, area: 'shop'), $this->task('tk-b', status: TaskStatus::BLOCKED, area: 'billing')]);

        self::assertSame([MakeItPlan::WAITING, ['tk-a'], 1], [$plan->state, array_column($plan->tasks, 'id'), $plan->total]);
        self::assertStringStartsWith('Nothing to take now for area shop: 1 open', $plan->say());
    }

    public function test_what_this_session_holds_stays_first_in_another_area(): void
    {
        $tasks = [$this->task('tk-a', area: 'shop'), $this->task('tk-mine', status: TaskStatus::IN_PROGRESS, area: 'billing')];

        self::assertSame('tk-mine', $this->planOf(['shop'], $tasks, 'tk-mine')->tasks[0]['id']);
        self::assertSame('tk-a', $this->planOf(['shop'], $tasks)->tasks[0]['id']);
    }

    public function test_whether_the_project_has_begun_is_asked_of_every_area(): void
    {
        self::assertSame(MakeItPlan::DONE, $this->planOf(['shop'], [$this->task('tk-a', area: 'billing')], openQuestions: 6)->state, 'begun, in another area');
        self::assertSame(MakeItPlan::EMPTY, $this->planOf(['shop'], [$this->task('tk-a', approved: false, area: 'billing')], openQuestions: 6)->state, 'an idea begins nothing');
    }

    /** What the option would show is counted as the run would take it (review, dev#415). */
    public function test_the_framework_tasks_left_out_are_those_of_the_areas_named(): void
    {
        $framework = array_map(
            fn (string $id, ?string $area): Task => $this->task($id, refs: ['packages/semitexa-orm/src/X.php'], area: $area),
            ['tk-a', 'tk-b', 'tk-c'],
            ['shop', 'billing', null],
        );

        $plan = $this->planOf(['shop'], $framework);
        self::assertSame([MakeItPlan::EMPTY, 2], [$plan->state, $plan->total]);
        self::assertStringEndsWith(' 2 framework tasks for area shop are left out: --with-framework counts them.', $plan->say());
        self::assertStringEndsWith(' 3 framework tasks are left out: --with-framework counts them.', $this->planOf([], $framework)->say());
    }

    /** Filed with no area, a task is anybody's, and another area's run could take it (review, dev#415). */
    public function test_where_areas_are_named_every_new_task_is_filed_with_its_own(): void
    {
        $done = [$this->task('tk-a', status: TaskStatus::DONE)];
        $filing = fn (array $areas): array => [
            'empty' => $this->planOf($areas, [])->steps('x')[1],
            'done' => $this->planOf($areas, $done)->steps('x')[0],
            'a phase done' => $this->planOf($areas, $done, only: Phase::RIGHT)->steps('x')[0],
        ];

        $named = $filing(['shop']);
        self::assertStringContainsString('--title="<what>" --phase=work --area=<its area> for each piece of work', $named['empty']);
        self::assertStringContainsString('A new idea goes in with ai:work start --area=<its area>; on a yes', $named['done']);
        self::assertStringContainsString('find what this phase owes and file it with --area=<its area>.', $named['a phase done']);

        $all = $filing([]);
        self::assertStringContainsString('--title="<what>" --phase=work for each piece of work', $all['empty']);
        self::assertStringContainsString('A new idea goes in with ai:work start; on a yes', $all['done']);
        self::assertStringContainsString('find what this phase owes and file it.', $all['a phase done']);
    }

    public function test_where_areas_are_named_a_finding_is_filed_with_its_own(): void
    {
        $task = $this->task('tk-a', area: 'shop');

        self::assertStringContainsString('--context-ref=<path> --area=<its area> with --recipe=fix_bug', implode("\n", $this->planOf(['shop'], [$task])->steps('x')));
        self::assertStringContainsString('--context-ref=<path> with --recipe=fix_bug', implode("\n", $this->planOf([], [$task])->steps('x')));
    }

    public function test_the_task_named_says_where_it_lives(): void
    {
        $plan = $this->plan([$this->task('tk-a', refs: ['packages/semitexa-orm/src/X.php'])], withFramework: true);

        self::assertSame(['packages/semitexa-orm/src/X.php'], $plan->tasks[0]['context_refs']);
    }

    public function test_a_phase_with_what_is_open_blocked_waits(): void
    {
        $plan = MakeItPlan::of([$this->task('tk-a', Phase::RIGHT, TaskStatus::BLOCKED)], false, static fn (): bool => false, null, only: Phase::RIGHT);

        self::assertSame(MakeItPlan::WAITING, $plan->state);
    }

    public function test_closed_work_is_done_whatever_the_charter_lacks(): void
    {
        self::assertSame(MakeItPlan::DONE, MakeItPlan::of([$this->task('tk-a', status: TaskStatus::DONE, approved: false)], false, static fn (): bool => false, null, 6)->state);
    }

    public function test_a_broken_charter_comes_before_ideas(): void
    {
        $plan = MakeItPlan::of([$this->task('tk-idea', approved: false)], false, static fn (): bool => false, null, 0, 'bad json');

        self::assertSame(MakeItPlan::EMPTY, $plan->state);
        self::assertStringContainsString('bad json', $plan->steps('x')[0]);
    }

    public function test_an_approved_task_is_taken_and_the_loop_goes_on(): void
    {
        $plan = $this->plan([$this->task('tk-a')]);

        self::assertSame(MakeItPlan::WORK, $plan->state);
        self::assertTrue($plan->goOn());
        self::assertSame('tk-a', $plan->tasks[0]['id']);
    }

    public function test_a_task_whose_spec_moved_after_the_yes_says_so_and_asks_before_anything_is_built(): void
    {
        $approved = new TaskApproval('owner', 'Так', self::NOW, Task::specHash('when a -> then b'));
        $moved = new Task('tk-a', 'ep-a', 't', TaskStatus::NEW, '', 'low', [], null, 'tk-a', self::NOW, self::NOW, $approved, Phase::WORK, null, null, 'when a -> then c');
        $plan = $this->plan([$moved]);

        self::assertSame(['when a -> then c', true], [$plan->tasks[0]['spec'], $plan->tasks[0]['spec_changed']]);
        self::assertStringContainsString('Its spec changed after the owner approved it.', $plan->say());
        $steps = $plan->steps('bin/semitexa ai:make-it');
        self::assertStringContainsString('ai:work:approve --id=tk-a', $steps[0]);
        self::assertStringContainsString('Build nothing on it before that.', $steps[0]);
        self::assertStringStartsWith('Claim it:', $steps[1]);
    }

    public function test_a_task_whose_spec_stands_has_no_extra_step_or_words(): void
    {
        $approved = new TaskApproval('owner', 'Так', self::NOW, Task::specHash('when a -> then b'));
        $kept = new Task('tk-a', 'ep-a', 't', TaskStatus::NEW, '', 'low', [], null, 'tk-a', self::NOW, self::NOW, $approved, Phase::WORK, null, null, 'when a -> then b');
        $plan = $this->plan([$kept]);

        self::assertFalse($plan->tasks[0]['spec_changed']);
        self::assertSame('Taking tk-a: t (1 open).', $plan->say());
        self::assertStringStartsWith('Claim it:', $plan->steps('bin/semitexa ai:make-it')[0]);
    }

    public function test_the_order_is_bugs_work_right_fast_then_no_phase(): void
    {
        $tasks = [
            $this->task('tk-none', phase: null),
            $this->task('tk-fast', Phase::FAST),
            $this->task('tk-right', Phase::RIGHT),
            $this->task('tk-work'),
            $this->task('tk-bug', phase: null, approved: false, recipe: 'fix_bug'),
        ];

        foreach (['tk-bug', 'tk-work', 'tk-right', 'tk-fast', 'tk-none'] as $expected) {
            $plan = $this->plan($tasks);
            self::assertSame($expected, $plan->tasks[0]['id']);
            $tasks = array_values(array_filter($tasks, static fn (Task $t): bool => $t->id !== $expected));
        }
    }

    public function test_a_bug_filed_under_fast_still_comes_first(): void
    {
        self::assertSame('tk-bug', $this->plan([$this->task('tk-work'), $this->task('tk-bug', Phase::FAST, recipe: 'fix_bug')])->tasks[0]['id']);
    }

    public function test_the_oldest_goes_first_within_a_rank(): void
    {
        $plan = $this->plan([$this->task('tk-new', created: '2026-11-06T02:00:00+00:00'), $this->task('tk-old', created: '2026-11-06T01:00:00+00:00')]);

        self::assertSame('tk-old', $plan->tasks[0]['id']);
    }

    public function test_what_this_session_holds_comes_before_a_bug(): void
    {
        $plan = $this->plan([$this->task('tk-bug', recipe: 'fix_bug'), $this->task('tk-mine', Phase::FAST, TaskStatus::IN_PROGRESS)], mine: 'tk-mine');

        self::assertSame('tk-mine', $plan->tasks[0]['id']);
    }

    public function test_blocked_and_held_tasks_are_passed_over(): void
    {
        $plan = $this->plan([$this->task('tk-blocked', status: TaskStatus::BLOCKED), $this->task('tk-held', status: TaskStatus::IN_PROGRESS), $this->task('tk-free', Phase::FAST)], ['tk-held']);

        self::assertSame('tk-free', $plan->tasks[0]['id']);
    }

    public function test_when_all_that_is_open_waits_the_loop_stops_and_names_it(): void
    {
        $plan = $this->plan([$this->task('tk-blocked', status: TaskStatus::BLOCKED), $this->task('tk-held', status: TaskStatus::IN_PROGRESS), $this->task('tk-idea', approved: false)], ['tk-held']);

        self::assertSame(MakeItPlan::WAITING, $plan->state);
        self::assertFalse($plan->goOn());
        self::assertSame(2, $plan->total);
    }

    public function test_ideas_are_offered_never_taken(): void
    {
        $plan = $this->plan([$this->task('tk-closed', status: TaskStatus::DONE), $this->task('tk-idea', approved: false)]);

        self::assertSame(MakeItPlan::IDEAS, $plan->state);
        self::assertFalse($plan->goOn());
        self::assertSame('tk-idea', $plan->tasks[0]['id']);
    }

    public function test_a_closed_legacy_bug_is_no_approval(): void
    {
        self::assertStringStartsWith('Nothing is approved yet.', $this->plan([$this->task('tk-bug', status: TaskStatus::DONE, approved: false, recipe: 'fix_bug'), $this->task('tk-idea', approved: false)])->say());
    }

    public function test_a_first_cut_is_not_called_closed(): void
    {
        self::assertStringStartsWith('Nothing is approved yet.', $this->plan([$this->task('tk-idea', approved: false)])->say());
        self::assertStringStartsWith('Everything approved is closed.', $this->plan([$this->task('tk-a', status: TaskStatus::DONE), $this->task('tk-idea', approved: false)])->say());
    }

    public function test_the_steps_ask_to_look_at_a_page(): void
    {
        self::assertStringContainsString('look at it', implode("\n", $this->plan([$this->task('tk-a')])->steps('x')));
    }

    public function test_the_backlog_is_committed_with_the_work(): void
    {
        self::assertStringContainsString('then commit var/ai-work', implode("\n", $this->plan([$this->task('tk-a')])->steps('x')));
        $commit = array_values(array_filter($this->plan([$this->task('tk-a')])->steps('x'), static fn (string $s): bool => str_starts_with($s, 'Commit this task alone')));
        self::assertCount(1, $commit);
        self::assertStringNotContainsString('var/ai-work', $commit[0], 'the backlog is committed after the close, in its final state');
        self::assertStringContainsString('Commit var/ai-work', implode("\n", $this->plan([$this->task('tk-a', status: TaskStatus::BLOCKED)])->steps('x')));
        self::assertStringContainsString('Commit var/ai-work', implode("\n", $this->plan([$this->task('tk-idea', approved: false)])->steps('x')));
        self::assertStringContainsString('Commit var/ai-work', implode("\n", $this->plan([$this->task('tk-a', status: TaskStatus::DONE)])->steps('x')));
    }

    public function test_a_long_list_of_ideas_is_cut_but_counted(): void
    {
        $ideas = array_map(fn (int $i): Task => $this->task("tk-{$i}", approved: false), range(1, 25));

        $plan = $this->plan($ideas);

        self::assertCount(10, $plan->tasks);
        self::assertSame(25, $plan->total);
    }

    public function test_everything_closed_is_done_and_asks_for_new_ideas(): void
    {
        $plan = $this->plan([$this->task('tk-a', status: TaskStatus::DONE), $this->task('tk-b', status: TaskStatus::DISCARDED)]);

        self::assertSame(MakeItPlan::DONE, $plan->state);
        self::assertFalse($plan->goOn());
        self::assertStringContainsString('new ideas', $plan->say());
    }

    public function test_closed_work_nobody_approved_is_not_an_idea(): void
    {
        self::assertSame(MakeItPlan::DONE, $this->plan([$this->task('tk-a', status: TaskStatus::DONE, approved: false)])->state);
    }

    public function test_framework_tasks_are_left_out_without_the_option(): void
    {
        $tasks = [$this->task('tk-fw', refs: ['packages/semitexa-orm/src/X.php'])];

        self::assertSame(MakeItPlan::EMPTY, $this->plan($tasks)->state);
        self::assertSame(MakeItPlan::WORK, $this->plan($tasks, withFramework: true)->state);
    }

    public function test_the_steps_name_the_task_the_commit_line_and_the_way_back(): void
    {
        $steps = implode("\n", $this->plan([$this->task('tk-a')])->steps('run-me'));

        self::assertStringContainsString('--id=tk-a --status=in_progress', $steps);
        self::assertStringContainsString('Task: tk-a', $steps);
        self::assertStringContainsString('--status=blocked', $steps);
        self::assertStringContainsString('Run run-me again', $steps);
        // A consumer agent ended its turn while ai:verify ran in the background, and closed a task
        // on a fail (tk-make-it-stops-after-one-task).
        self::assertStringContainsString('wait for its verdict in this turn', $steps);
        self::assertStringContainsString('never close a task on a fail', $steps);
        self::assertStringContainsString('neither (incomplete, skipped, nothing_to_verify): name the task\'s files with --files=', $steps, 'review, dev#253');
        self::assertStringContainsString('Three verdicts in a row that are not a pass', $steps, 'a retry that never passes is bounded too');
        // An agent cannot judge its own failure unrelated and close on it (independent review, dev#253).
        self::assertStringContainsString('is still not a pass: file it as a task of its own, block this one on it (bin/semitexa ai:work update --id=tk-a --status=blocked', $steps);
        self::assertStringNotContainsString('and go on', $steps);
    }

    public function test_the_steps_say_what_the_architect_keeps(): void
    {
        $steps = implode("\n", $this->plan([$this->task('tk-a')])->steps('x', ['spending money', 'anything public']));

        self::assertStringContainsString('Ask the architect before you decide any of these, the charter keeps them (owner_decides): spending money; anything public.', $steps);
        self::assertStringContainsString('the technical ones above all, is yours', $steps);
    }

    public function test_an_owner_who_keeps_nothing_leaves_every_decision_to_the_agent(): void
    {
        $steps = implode("\n", $this->plan([$this->task('tk-a')])->steps('x', []));

        self::assertStringContainsString('Every decision is yours', $steps);
        self::assertStringNotContainsString('Ask the architect before', $steps);
    }

    public function test_an_unread_charter_draws_no_line(): void
    {
        $steps = $this->plan([$this->task('tk-a')])->steps('x');

        self::assertNotSame([], $steps);
        self::assertSame([], array_values(array_filter($steps, static fn (string $s): bool => str_contains($s, 'owner_decides'))));
    }

    public function test_work_looks_up_the_architects_word_before_asking_and_records_the_new(): void
    {
        $steps = implode("\n", $this->plan([$this->task('tk-a')])->steps('x', ['spending money'], ['docs', 'release']));

        self::assertStringContainsString('look for their word already given: bin/semitexa ai:decision list --applies-to=<tag> (active now on: docs, release).', $steps);
        self::assertStringContainsString('bin/semitexa ai:decision consume --id=<id>', $steps);
        self::assertStringContainsString('Record each new answer: bin/semitexa ai:decision record --words=', $steps);
        self::assertStringContainsString('(none is active yet)', implode("\n", $this->plan([$this->task('tk-a')])->steps('x', [], [])));
        $unknown = implode("\n", $this->plan([$this->task('tk-a')])->steps('x'));
        self::assertStringContainsString('ai:decision list --applies-to=<tag>. An active decision answers it', $unknown, 'no store to read: the lookup is still the step');
    }

    public function test_waiting_on_the_architect_records_their_answer(): void
    {
        $plan = $this->plan([$this->task('tk-a', status: TaskStatus::BLOCKED)]);

        self::assertSame(MakeItPlan::WAITING, $plan->state);
        self::assertStringContainsString('When they answer, record it before you act on it: bin/semitexa ai:decision record', implode("\n", $plan->steps('x')));
    }

    private function blocker(string $id, string $created): Task
    {
        return new Task($id, 'ep-a', 't', TaskStatus::NEW, 'fix_bug', 'low', [], null, $id, $created, $created, new TaskApproval('rule', 'blocker leak: phpunit => FAILURES!', self::NOW), Phase::WORK);
    }

    public function test_in_the_stabilization_mode_blockers_go_first_and_the_mode_is_said(): void
    {
        $tasks = [$this->task('tk-bug', recipe: 'fix_bug', created: '2026-11-01T00:00:00+00:00'), $this->blocker('tk-blocker', '2026-11-05T00:00:00+00:00')];
        $mode = new Stabilization('stabilization-2026-11', '2026-11-27T00:00:00+00:00');

        $plan = MakeItPlan::of($tasks, false, static fn (): bool => false, null, mode: $mode);

        self::assertSame('tk-blocker', $plan->tasks[0]['id']);
        self::assertStringContainsString('Stabilization mode until 2026-11-27T00:00:00+00:00 (ai:decision stabilization-2026-11)', $plan->say());
        $steps = implode("\n", $plan->steps('x'));
        self::assertStringContainsString('file it as an idea', $steps);
        self::assertStringContainsString('--blocker=<crash|leak|security|verify-failure|docs-contradicted|bench-budget>', $steps);
        self::assertStringNotContainsString('or --phase=right, or --phase=fast', $steps);
    }

    public function test_outside_the_mode_a_blocker_is_a_bug_like_any_other(): void
    {
        $plan = $this->plan([$this->task('tk-bug', recipe: 'fix_bug', created: '2026-11-01T00:00:00+00:00'), $this->blocker('tk-blocker', '2026-11-05T00:00:00+00:00')]);

        self::assertSame('tk-bug', $plan->tasks[0]['id']);
        self::assertStringStartsWith('Taking tk-bug', $plan->say());
        self::assertStringNotContainsString('Stabilization', $plan->say());
        self::assertStringContainsString('or --phase=right, or --phase=fast', implode("\n", $plan->steps('x')));
    }

    public function test_in_the_mode_what_this_session_holds_still_comes_before_a_blocker(): void
    {
        $plan = MakeItPlan::of([$this->blocker('tk-blocker', self::NOW), $this->task('tk-mine', Phase::FAST, TaskStatus::IN_PROGRESS)], false, static fn (): bool => false, 'tk-mine', mode: new Stabilization('stabilization-x', null));

        self::assertSame('tk-mine', $plan->tasks[0]['id']);
        self::assertStringContainsString('until revoked', $plan->say());
    }

    public function test_in_the_mode_a_finished_phase_stops_and_reports_instead_of_looking_for_more(): void
    {
        $done = [$this->task('tk-a', Phase::RIGHT, TaskStatus::DONE)];

        self::assertStringContainsString('find what this phase owes', MakeItPlan::of($done, false, static fn (): bool => false, null, only: Phase::RIGHT)->steps('x')[0]);
        $steps = MakeItPlan::of($done, false, static fn (): bool => false, null, only: Phase::RIGHT, mode: new Stabilization('stabilization-x', null))->steps('x');
        self::assertStringContainsString('stop here and report', $steps[0]);
        self::assertStringNotContainsString('find what this phase owes', $steps[0]);
    }
}
