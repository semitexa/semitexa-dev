<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Console\Command;

use PHPUnit\Framework\TestCase;
use Semitexa\Core\Container\PropertyInjector;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiWorkApproveCommand;
use Semitexa\Dev\Application\Console\Command\AiWorkCommand;
use Semitexa\Dev\Application\Service\Ai\Decision\DecisionStore;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceStore;
use Semitexa\Dev\Application\Service\Ai\Work\BacklogHygiene;
use Semitexa\Dev\Application\Service\Ai\Work\Epic;
use Semitexa\Dev\Application\Service\Ai\Work\EpicStatus;
use Semitexa\Dev\Application\Service\Ai\Work\EpicStore;
use Semitexa\Dev\Application\Service\Ai\Work\ResumeService;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStore;
use Semitexa\Dev\Tests\Support\ArrayContainer;
use Semitexa\Dev\Tests\Unit\Presence\OutsideTheCallersSession;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A task's spec through the commands (tk-task-spec-frozen-at-approval): set at
 * start, replaced only by --spec (never by --next-step), approved with its
 * hash, and flagged once it moves after the owner's yes.
 */
final class AiWorkSpecTest extends TestCase
{
    use OutsideTheCallersSession;

    private const NOW = '2026-12-01T00:00:00+00:00';

    private string $root;
    private ?string $originalCwd = null;
    private TaskStore $tasks;
    private TraceStore $traces;
    private CommandTester $work;
    private CommandTester $approve;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-dev-ai-work-spec-' . uniqid();
        mkdir($this->root . '/src/modules', 0755, true);
        file_put_contents($this->root . '/composer.json', '{"name":"temp/project"}');
        $this->originalCwd = getcwd() ?: null;
        chdir($this->root);
        ProjectRoot::reset();

        $this->tasks = new TaskStore();
        $this->traces = new TraceStore();
        $epics = new EpicStore();
        PropertyInjector::inject($epics, new ArrayContainer([TaskStore::class => $this->tasks]));
        $epics->save(new Epic('ep-a', 'T', 'G', EpicStatus::NEW, self::NOW, self::NOW));
        $hygiene = new BacklogHygiene();
        PropertyInjector::inject($hygiene, new ArrayContainer([EpicStore::class => $epics, TaskStore::class => $this->tasks]));
        $resume = new ResumeService();
        PropertyInjector::inject($resume, new ArrayContainer([TaskStore::class => $this->tasks, TraceStore::class => $this->traces]));

        $container = new ArrayContainer([
            TaskStore::class => $this->tasks,
            EpicStore::class => $epics,
            TraceStore::class => $this->traces,
            ResumeService::class => $resume,
            BacklogHygiene::class => $hygiene,
            DecisionStore::class => new DecisionStore(),
        ]);
        $work = new AiWorkCommand();
        PropertyInjector::inject($work, $container);
        $this->work = new CommandTester($work);
        $approve = new AiWorkApproveCommand();
        PropertyInjector::inject($approve, $container);
        $this->approve = new CommandTester($approve);
    }

    protected function tearDown(): void
    {
        if ($this->originalCwd !== null) {
            chdir($this->originalCwd);
        }
        ProjectRoot::reset();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function work(array $input): array
    {
        $this->work->execute($input + ['--json' => true]);
        self::assertSame(0, $this->work->getStatusCode(), $this->work->getDisplay());
        $result = json_decode($this->work->getDisplay(), true);
        self::assertIsArray($result, $this->work->getDisplay());

        return $result;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function approve(array $input): array
    {
        $this->approve->execute($input + ['--words' => 'Так']);
        self::assertSame(0, $this->approve->getStatusCode(), $this->approve->getDisplay());
        $result = json_decode($this->approve->getDisplay(), true);
        self::assertIsArray($result, $this->approve->getDisplay());

        return $result;
    }

    private function start(string $id, ?string $spec = null): void
    {
        $this->work(['action' => 'start', '--id' => $id, '--epic' => 'ep-a', '--title' => 'T', '--next-step' => 'first step'] + ($spec === null ? [] : ['--spec' => $spec]));
    }

    public function test_start_keeps_the_spec_apart_from_the_next_step(): void
    {
        $this->start('tk-a', 'when a -> then b');
        $this->start('tk-none');

        $task = $this->tasks->get('tk-a');
        self::assertSame(['when a -> then b', 'first step'], [$task->spec, $task->nextStep]);
        self::assertNull($this->tasks->get('tk-none')->spec);
    }

    public function test_a_next_step_does_not_overwrite_the_spec_but_a_spec_does_replace_it(): void
    {
        $this->start('tk-a', 'when a -> then b');

        $this->work(['action' => 'update', '--id' => 'tk-a', '--next-step' => 'a later step']);
        self::assertSame('when a -> then b', $this->tasks->get('tk-a')->spec);
        $this->work(['action' => 'note', '--id' => 'tk-a', '--note' => 'n', '--next-step' => 'and a later one']);
        self::assertSame('when a -> then b', $this->tasks->get('tk-a')->spec);

        $updated = $this->work(['action' => 'update', '--id' => 'tk-a', '--spec' => 'when c -> then d']);
        self::assertSame(['when c -> then d', 'and a later one'], [$this->tasks->get('tk-a')->spec, $this->tasks->get('tk-a')->nextStep]);
        self::assertSame('when c -> then d', $updated['task']['spec']);
    }

    public function test_an_update_with_nothing_to_change_names_the_spec_among_what_it_takes(): void
    {
        $this->start('tk-a');
        $this->work->execute(['action' => 'update', '--id' => 'tk-a', '--json' => true]);

        self::assertStringContainsString('--phase, --spec, --accept, --next-step', $this->work->getDisplay());
    }

    public function test_an_approval_keeps_the_hash_of_the_spec_it_approved(): void
    {
        $this->start('tk-a', 'when a -> then b');
        $this->start('tk-none');

        self::assertSame(['tk-a', 'tk-none'], [...$this->approve(['--id' => 'tk-a'])['changed'], ...$this->approve(['--id' => 'tk-none'])['changed']]);

        self::assertSame(Task::specHash('when a -> then b'), $this->tasks->get('tk-a')->approval?->specHash);
        self::assertNull($this->tasks->get('tk-none')->approval?->specHash);
        self::assertSame(['by', 'words', 'at'], array_keys($this->tasks->get('tk-none')->approval?->toArray() ?? []), 'no spec_hash for an approval that had no spec');
    }

    public function test_a_spec_changed_after_the_yes_is_flagged_everywhere_until_it_is_approved_again(): void
    {
        $this->start('tk-a', 'when a -> then b');
        $this->approve(['--id' => 'tk-a']);

        $shown = $this->work(['action' => 'show', '--id' => 'tk-a']);
        self::assertArrayNotHasKey('spec_changed_since_approval', $shown['task']);

        $this->work(['action' => 'update', '--id' => 'tk-a', '--spec' => 'when a -> then c']);

        $shown = $this->work(['action' => 'show', '--id' => 'tk-a']);
        self::assertTrue($shown['task']['spec_changed_since_approval']);
        self::assertContains('ai:work:approve', array_column($shown['next_command'], 'cmd'));
        $resumed = $this->work(['action' => 'resume', '--id' => 'tk-a']);
        self::assertTrue($resumed['task']['spec_changed_since_approval']);
        $stored = json_decode((string) file_get_contents($this->tasks->pathFor('tk-a')), true);
        self::assertSame('when a -> then c', $stored['spec']);
        self::assertArrayNotHasKey('spec_changed_since_approval', $stored, 'derived, never stored');

        // Approving again is how the owner takes the new spec: it is not "unchanged".
        $again = $this->approve(['--id' => 'tk-a', '--words' => 'Так, нова специфікація']);
        self::assertSame(['tk-a', []], [$again['changed'][0], $again['unchanged']]);
        self::assertSame(Task::specHash('when a -> then c'), $this->tasks->get('tk-a')->approval?->specHash);
        self::assertSame('Так, нова специфікація', $this->tasks->get('tk-a')->approval?->words);
        $accepted = $this->work(['action' => 'show', '--id' => 'tk-a'])['task'];
        self::assertSame('when a -> then c', $accepted['spec']);
        self::assertArrayNotHasKey('spec_changed_since_approval', $accepted);

        // And an approval of a spec that did not move still leaves the task as it is.
        self::assertSame(['tk-a'], $this->approve(['--id' => 'tk-a'])['unchanged']);
    }

    public function test_a_next_step_alone_never_raises_the_flag(): void
    {
        $this->start('tk-a', 'when a -> then b');
        $this->approve(['--id' => 'tk-a']);
        $this->work(['action' => 'update', '--id' => 'tk-a', '--next-step' => 'rewritten, as an agent does at every stop']);

        $shown = $this->work(['action' => 'show', '--id' => 'tk-a'])['task'];
        self::assertSame(['when a -> then b', 'rewritten, as an agent does at every stop'], [$shown['spec'], $shown['next_step']]);
        self::assertArrayNotHasKey('spec_changed_since_approval', $shown);
    }

    /** Review of semitexa-dev#328: an empty --spec is a spec taken away; an omitted one changes nothing. */
    public function test_an_empty_spec_takes_the_spec_away_and_an_omitted_one_keeps_it(): void
    {
        $this->start('tk-a', 'when a -> then b');
        $this->approve(['--id' => 'tk-a']);

        $this->work(['action' => 'update', '--id' => 'tk-a', '--next-step' => 'only a step']);
        self::assertSame('when a -> then b', $this->tasks->get('tk-a')->spec);

        $this->work(['action' => 'update', '--id' => 'tk-a', '--spec' => '', '--next-step' => 'and the spec goes']);
        $task = $this->tasks->get('tk-a');
        self::assertSame([null, 'and the spec goes', true], [$task->spec, $task->nextStep, $task->specChangedSinceApproval()], 'a removal is a change the approval does not cover');

        $this->start('tk-b', 'when c -> then d');
        $this->work(['action' => 'update', '--id' => 'tk-b', '--spec' => "  \n"]);
        self::assertNull($this->tasks->get('tk-b')->spec, 'a blank spec is no spec');
    }

    /** Review of semitexa-dev#328: an approval is of the text the owner was shown. */
    public function test_an_approval_naming_the_spec_it_saw_is_refused_when_the_spec_is_another_one(): void
    {
        $this->start('tk-a', 'when a -> then b');
        $seen = $this->work(['action' => 'show', '--id' => 'tk-a'])['task']['spec_hash'];
        self::assertSame(Task::specHash('when a -> then b'), $seen);
        $this->work(['action' => 'update', '--id' => 'tk-a', '--spec' => 'when a -> then c']);

        $this->approve->execute(['--id' => 'tk-a', '--words' => 'Так', '--spec-hash' => $seen]);
        $refused = json_decode($this->approve->getDisplay(), true);
        self::assertSame(1, $this->approve->getStatusCode());
        self::assertSame(['partial', []], [$refused['status'], $refused['changed']]);
        self::assertStringContainsString("the spec of 'tk-a' is not the one the owner was shown", $refused['failed']['tk-a']);
        self::assertNull($this->tasks->get('tk-a')->approval, 'nothing was approved');

        // The spec as it is now, named by 8 characters or in full, is approved.
        $now = Task::specHash('when a -> then c') ?? '';
        self::assertSame(['tk-a'], $this->approve(['--id' => 'tk-a', '--spec-hash' => substr($now, 0, 8)])['changed']);
        self::assertSame($now, $this->tasks->get('tk-a')->approval?->specHash);
        $this->work(['action' => 'update', '--id' => 'tk-a', '--spec' => 'when a -> then d']);
        self::assertSame(['tk-a'], $this->approve(['--id' => 'tk-a', '--spec-hash' => Task::specHash('when a -> then d')])['changed']);
    }

    /** An approved task whose spec is the one named stays as it was; naming another one is refused even then. */
    public function test_naming_a_spec_is_checked_even_when_the_task_would_stay_as_it_is(): void
    {
        $this->start('tk-a', 'when a -> then b');
        $this->approve(['--id' => 'tk-a']);

        self::assertSame(['tk-a'], $this->approve(['--id' => 'tk-a', '--spec-hash' => Task::specHash('when a -> then b')])['unchanged']);

        $this->approve->execute(['--id' => 'tk-a', '--words' => 'Так', '--spec-hash' => Task::specHash('what the owner thought it said')]);
        self::assertSame(1, $this->approve->getStatusCode());
        self::assertStringContainsString('is not the one the owner was shown', $this->approve->getDisplay());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badSpecHashUses(): iterable
    {
        yield 'with an epic' => [['--epic' => 'ep-a', '--spec-hash' => 'abcdef12']];
        yield 'too short' => [['--id' => 'tk-a', '--spec-hash' => 'abc']];
        yield 'not hex' => [['--id' => 'tk-a', '--spec-hash' => 'ZZZZZZZZ']];
        yield 'with revoke' => [['--id' => 'tk-a', '--spec-hash' => 'abcdef12', '--revoke' => true]];
    }

    /** @param array<string, mixed> $input */
    #[\PHPUnit\Framework\Attributes\DataProvider('badSpecHashUses')]
    public function test_a_spec_hash_is_used_with_one_task_and_written_as_hex(array $input): void
    {
        $this->start('tk-a', 'when a -> then b');
        $this->approve->execute($input + ['--words' => 'Так']);

        self::assertSame(1, $this->approve->getStatusCode());
        self::assertStringContainsString('--spec-hash names the spec of one task', $this->approve->getDisplay());
        self::assertNull($this->tasks->get('tk-a')->approval);
    }

    /** Review of semitexa-dev#328: a discarded task takes no approval, so none is suggested. */
    public function test_no_reapproval_is_suggested_for_a_discarded_task(): void
    {
        $this->start('tk-a', 'when a -> then b');
        $this->approve(['--id' => 'tk-a']);
        $this->work(['action' => 'update', '--id' => 'tk-a', '--spec' => 'when a -> then c']);
        self::assertContains('ai:work:approve', array_column($this->work(['action' => 'show', '--id' => 'tk-a'])['next_command'], 'cmd'));

        $discarded = $this->work(['action' => 'update', '--id' => 'tk-a', '--status' => 'discarded']);
        self::assertTrue($discarded['task']['spec_changed_since_approval'], 'still true of the record');
        self::assertContains('ai:trace', array_column($discarded['next_command'], 'cmd'), 'the other hints are still given');
        self::assertNotContains('ai:work:approve', array_column($discarded['next_command'], 'cmd'));
    }

    /** Fable's review of semitexa-dev#328: an epic's approval never takes a changed spec on the owner's behalf. */
    public function test_approving_an_epic_leaves_a_task_with_a_changed_spec_flagged_and_names_it(): void
    {
        $this->start('tk-held', 'when a -> then b');
        $this->approve(['--id' => 'tk-held', '--words' => 'Так, лише це']);
        $this->work(['action' => 'update', '--id' => 'tk-held', '--spec' => 'when a -> then c']);
        $this->start('tk-idea', 'when x -> then y');
        $before = $this->tasks->get('tk-held')->approval;

        $epic = $this->approve(['--epic' => 'ep-a', '--words' => 'Затверджую весь перелік']);

        self::assertSame(['tk-idea'], $epic['changed']);
        self::assertSame(['tk-held'], $epic['unchanged']);
        self::assertSame(['tk-held'], $epic['spec_changed'], 'named, so the agent can show the owner the new spec');
        $held = $this->tasks->get('tk-held');
        self::assertSame([$before?->words, $before?->at, $before?->specHash], [$held->approval?->words, $held->approval?->at, $held->approval?->specHash], 'the first yes is untouched');
        self::assertTrue($held->specChangedSinceApproval());
        self::assertSame(Task::specHash('when x -> then y'), $this->tasks->get('tk-idea')->approval?->specHash);

        // One task named is the way to take the new spec.
        self::assertSame(['tk-held'], $this->approve(['--id' => 'tk-held', '--words' => 'Так, нова специфікація'])['changed']);
        self::assertFalse($this->tasks->get('tk-held')->specChangedSinceApproval());
        self::assertSame([], $this->approve(['--epic' => 'ep-a', '--words' => 'Ще раз'])['spec_changed']);
    }

    private const REASON = 'a person looks at the page in a browser';

    private function startWithScenarios(string $id): void
    {
        $this->work(['action' => 'start', '--id' => $id, '--epic' => 'ep-a', '--title' => 'T', '--spec' => 'what done means', '--accept' => ['when a -> then b', '  ', 'when c -> then d']]);
    }

    /** tk-acceptance-scenarios-bound-to-proof: scenarios are given, numbered, approved with the spec and flagged when they change. */
    public function test_scenarios_are_given_at_start_approved_with_the_spec_and_flagged_when_they_change(): void
    {
        $this->startWithScenarios('tk-a');
        self::assertSame(['when a -> then b', 'when c -> then d'], $this->tasks->get('tk-a')->accept);
        $this->approve(['--id' => 'tk-a']);
        self::assertSame(Task::specHash('what done means', ['when a -> then b', 'when c -> then d']), $this->tasks->get('tk-a')->approval?->specHash);
        $shown = $this->work(['action' => 'show', '--id' => 'tk-a'])['task'];
        self::assertSame(['when a -> then b', 'when c -> then d'], $shown['accept']);
        self::assertArrayNotHasKey('spec_changed_since_approval', $shown);

        $this->work(['action' => 'update', '--id' => 'tk-a', '--accept' => ['when a -> then b']]);
        $changed = $this->work(['action' => 'show', '--id' => 'tk-a'])['task'];
        self::assertSame(['when a -> then b'], $changed['accept']);
        self::assertTrue($changed['spec_changed_since_approval'], 'a scenario dropped after the yes');

        $this->work(['action' => 'update', '--id' => 'tk-a', '--accept' => ' ']);
        self::assertSame([], $this->tasks->get('tk-a')->accept);
        $this->work(['action' => 'update', '--id' => 'tk-a', '--next-step' => 'only a step']);
        $this->startWithScenarios('tk-b');
        $this->work(['action' => 'update', '--id' => 'tk-b', '--next-step' => 'only a step']);
        self::assertCount(2, $this->tasks->get('tk-b')->accept, 'an omitted --accept keeps the scenarios');
    }

    public function test_closing_a_task_with_scenarios_is_refused_until_each_is_answered(): void
    {
        $this->startWithScenarios('tk-a');
        $this->approve(['--id' => 'tk-a']);

        $this->work->execute(['action' => 'update', '--id' => 'tk-a', '--status' => 'done', '--no-proof-because' => 'no test can prove this one, a person looks', '--json' => true]);
        self::assertSame(1, $this->work->getStatusCode());
        self::assertStringContainsString('has acceptance scenarios, and closing it answers each', $this->work->getDisplay());
        self::assertStringContainsString('scenario 1 has neither', $this->work->getDisplay());
        self::assertSame('new', $this->tasks->get('tk-a')->status->value, 'refused: it is not closed');

        $this->work->execute(['action' => 'update', '--id' => 'tk-a', '--status' => 'done', '--proves' => ['1=phpunit:SomeTest'], '--unproved' => ['2=' . self::REASON], '--no-proof-because' => 'no test can prove this one', '--json' => true]);
        self::assertSame(1, $this->work->getStatusCode());
        self::assertStringContainsString('scenario 1 names phpunit:SomeTest, which did not pass', $this->work->getDisplay());
        self::assertStringContainsString('Tests that passed: none yet', $this->work->getDisplay());
    }

    public function test_every_scenario_answered_with_a_reason_closes_the_task_and_the_answers_stay_on_it(): void
    {
        $this->startWithScenarios('tk-a');
        $this->approve(['--id' => 'tk-a']);

        $closed = $this->work(['action' => 'update', '--id' => 'tk-a', '--status' => 'done', '--unproved' => ['1=' . self::REASON, '2=' . self::REASON . ' in dark mode'], '--no-proof-because' => 'no test can prove these, a person looks']);

        self::assertSame('done', $closed['task']['status']);
        self::assertSame([['n' => 1, 'reason' => self::REASON], ['n' => 2, 'reason' => self::REASON . ' in dark mode']], $closed['task']['scenarios']);
        self::assertSame($closed['task']['scenarios'], $this->work(['action' => 'show', '--id' => 'tk-a'])['task']['scenarios']);

        $reopened = $this->work(['action' => 'update', '--id' => 'tk-a', '--status' => 'in_progress']);
        self::assertSame('in_progress', $reopened['task']['status']);
        self::assertArrayNotHasKey('scenarios', $reopened['task'], 'reopening drops the answers with the proof');
    }

    /** Review of semitexa-dev#329: the gate judges the task as the update would write it. */
    public function test_scenarios_or_a_spec_edited_in_the_closing_call_are_what_the_gate_judges(): void
    {
        // Approved, then the spec edited and the task closed in one call.
        $this->work(['action' => 'start', '--id' => 'tk-a', '--epic' => 'ep-a', '--title' => 'T', '--spec' => 'what done means']);
        $this->approve(['--id' => 'tk-a']);
        $this->work->execute(['action' => 'update', '--id' => 'tk-a', '--status' => 'done', '--spec' => 'what done means, and more', '--no-proof-because' => 'no test can prove this one, a person looks', '--json' => true]);
        self::assertSame(1, $this->work->getStatusCode());
        self::assertStringContainsString('changed since the owner approved them', $this->work->getDisplay());
        self::assertSame('new', $this->tasks->get('tk-a')->status->value);
        self::assertSame(['what done means', []], [$this->tasks->get('tk-a')->spec, $this->tasks->get('tk-a')->accept], 'a refused update writes nothing');

        // Scenarios are not edited in the call that closes: for an approved task, a task approved by rule, or an idea.
        $this->work(['action' => 'start', '--id' => 'tk-bug', '--epic' => 'ep-a', '--title' => 'T', '--recipe' => 'fix_bug', '--accept' => ['when a -> then b']]);
        $this->work->execute(['action' => 'update', '--id' => 'tk-bug', '--status' => 'done', '--accept' => ' ', '--no-proof-because' => 'no test can prove this one, a person looks', '--json' => true]);
        self::assertSame(1, $this->work->getStatusCode());
        self::assertStringContainsString('scenarios are not edited in the call that closes a task', $this->work->getDisplay());
        self::assertSame(['when a -> then b'], $this->tasks->get('tk-bug')->accept);

        // Approved scenarios replaced, and answers written for the old ones.
        $this->startWithScenarios('tk-b');
        $this->approve(['--id' => 'tk-b']);
        $this->work->execute(['action' => 'update', '--id' => 'tk-b', '--status' => 'done', '--accept' => ['only one now'], '--unproved' => ['1=' . self::REASON], '--no-proof-because' => 'no test can prove this one', '--json' => true]);
        self::assertSame(1, $this->work->getStatusCode());
        self::assertStringContainsString('scenarios are not edited in the call that closes a task', $this->work->getDisplay());
        self::assertCount(2, $this->tasks->get('tk-b')->accept);

        // Edited first, the change is flagged until the owner approves it, and then the close is refused.
        $this->work(['action' => 'update', '--id' => 'tk-b', '--accept' => ['only one now']]);
        $this->work->execute(['action' => 'update', '--id' => 'tk-b', '--status' => 'done', '--unproved' => ['1=' . self::REASON], '--no-proof-because' => 'no test can prove this one', '--json' => true]);
        self::assertSame(1, $this->work->getStatusCode());
        self::assertStringContainsString('changed since the owner approved them', $this->work->getDisplay());
    }

    /** Review of semitexa-dev#329, round three: through the command, a reordered list leaves no answers behind. */
    public function test_a_closed_task_whose_scenarios_are_reordered_is_not_closed_on_the_old_answers(): void
    {
        $this->startWithScenarios('tk-a');
        $this->approve(['--id' => 'tk-a']);
        $this->work(['action' => 'update', '--id' => 'tk-a', '--status' => 'done', '--unproved' => ['1=' . self::REASON, '2=' . self::REASON . ' in dark mode'], '--no-proof-because' => 'no test can prove these, a person looks']);
        self::assertCount(2, $this->tasks->get('tk-a')->scenarios);

        $this->work(['action' => 'update', '--id' => 'tk-a', '--accept' => ['when c -> then d', 'when a -> then b']]);
        $reordered = $this->tasks->get('tk-a');
        self::assertSame(['when c -> then d', 'when a -> then b'], $reordered->accept);
        self::assertSame([], $reordered->scenarios);
        $this->approve(['--id' => 'tk-a', '--words' => 'Так, новий порядок']);

        $this->work->execute(['action' => 'update', '--id' => 'tk-a', '--status' => 'done', '--no-proof-because' => 'no test can prove these, a person looks', '--json' => true]);
        self::assertSame(1, $this->work->getStatusCode());
        self::assertStringContainsString('scenario 1 has neither', $this->work->getDisplay());
    }

    public function test_the_claims_are_for_closing_and_must_be_well_formed(): void
    {
        $this->startWithScenarios('tk-a');

        foreach ([
            [['--proves' => ['1=phpunit:A']], '--proves and --unproved answer the scenarios when a task is closed'],
            [['--status' => 'done', '--proves' => ['phpunit:A']], '--proves takes <scenario number>=<text>'],
            [['--status' => 'done', '--proves' => ['1=phpunit:A'], '--unproved' => ['1=' . self::REASON]], 'scenario 1 is claimed twice'],
        ] as [$input, $message]) {
            $this->work->execute(['action' => 'update', '--id' => 'tk-a', '--json' => true] + $input);
            self::assertSame(1, $this->work->getStatusCode());
            self::assertStringContainsString($message, $this->work->getDisplay());
        }
    }
}
