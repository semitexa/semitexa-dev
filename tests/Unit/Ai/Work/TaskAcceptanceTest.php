<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Work;

use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyReceipts;
use Semitexa\Dev\Application\Service\Ai\Work\AcceptanceClaims;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskAcceptance;
use Semitexa\Dev\Application\Service\Ai\Work\TaskApproval;
use Semitexa\Dev\Application\Service\Ai\Work\TaskProof;
use Semitexa\Dev\Application\Service\Ai\Work\TaskProofs;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;

/**
 * Acceptance scenarios (tk-acceptance-scenarios-bound-to-proof): the owner
 * approves them with the spec, and closing answers each with a test that passed
 * in the run proving the task, or with a reason.
 */
final class TaskAcceptanceTest extends TestCase
{
    private const NOW = '2026-12-01T00:00:00+00:00';
    private const SCENARIOS = ['when the route is owned -> then make:page refuses', 'when the route is free -> then make:page writes the page'];
    private const REASON = 'a person looks at the page in a browser';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-dev-task-acceptance-' . uniqid('', true);
        mkdir($this->root . '/' . VerifyReceipts::DIR, 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param list<string> $accept
     * @param list<array{n: int, test?: string, reason?: string}>|null $scenarios
     */
    private function task(array $accept = self::SCENARIOS, bool $approved = true, ?string $approvedWith = null, string $spec = 'what done means', ?array $scenarios = null, ?TaskProof $proof = null): Task
    {
        $approval = $approved ? new TaskApproval('owner', 'Так', self::NOW, $approvedWith ?? Task::specHash($spec, $accept)) : null;

        return new Task('tk-a', 'ep-a', 't', TaskStatus::IN_PROGRESS, '', 'low', [], null, 'tk-a', self::NOW, self::NOW, $approval, null, $proof, null, $spec, $accept, $scenarios ?? []);
    }

    /** Writes a receipt for a passing run over one file, with these test targets. @param list<string> $tests */
    private function pass(array $tests): void
    {
        file_put_contents($this->root . '/Code.php', 'code');
        $targets = array_map(static fn (string $id): array => ['id' => $id, 'type' => 'phpunit', 'status' => 'pass'], $tests);
        file_put_contents($this->root . '/' . VerifyReceipts::DIR . '/rcpt-20261201-000001-aaaaaa.json', (string) json_encode([
            'id' => 'rcpt-20261201-000001-aaaaaa', 'generated_at' => self::NOW, 'run_by' => ['agent_session' => 's', 'trace' => 'tk-a'],
            'verdict' => 'pass', 'targets' => $targets, 'tree' => ['Code.php' => hash('sha256', 'code')], 'changed_during_run' => [],
        ]));
    }

    private function refusal(Task $task, AcceptanceClaims $claims, ?string $because = null): ?string
    {
        return (new TaskProofs($this->root))->refusalToClose($task, TaskStatus::DONE, TaskProofs::because($because), null, $claims);
    }

    public function test_claims_are_numbered_scenarios_with_a_test_or_a_reason(): void
    {
        $claims = AcceptanceClaims::parse(['2=phpunit:B', ' 1 = phpunit:A '], ['3=' . self::REASON]);

        self::assertSame([1 => 'phpunit:A', 2 => 'phpunit:B'], $claims->proves);
        self::assertSame([3 => self::REASON], $claims->unproved);
        self::assertSame(
            [['n' => 1, 'test' => 'phpunit:A'], ['n' => 2, 'test' => 'phpunit:B'], ['n' => 3, 'reason' => self::REASON]],
            $claims->records(),
        );
        self::assertFalse($claims->isEmpty());
        self::assertTrue(AcceptanceClaims::none()->isEmpty());
    }

    public function test_a_claim_that_is_not_a_number_and_a_text_is_refused_and_so_is_a_scenario_claimed_twice(): void
    {
        foreach (['phpunit:A', '=phpunit:A', '0=phpunit:A', 'x=phpunit:A', '1=', '1=   '] as $bad) {
            try {
                AcceptanceClaims::parse([$bad], []);
                self::fail("'{$bad}' was accepted");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('--proves takes <scenario number>=<text>', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('scenario 1 is claimed twice: once with --proves and once with --unproved');
        AcceptanceClaims::parse(['1=phpunit:A'], ['1=' . self::REASON]);
    }

    public function test_scenarios_are_trimmed_and_blank_ones_dropped(): void
    {
        self::assertSame(['when a -> then b', "x\ny"], TaskAcceptance::normalise(["  when a -> then b \n", '', " \t", "x\r\ny"]));
    }

    public function test_the_scenarios_are_part_of_what_the_owner_approves(): void
    {
        $spec = 'what done means';
        $both = Task::specHash($spec, self::SCENARIOS);

        self::assertSame(Task::specHash($spec), Task::specHash($spec, []), 'a task with none keeps the hash it had');
        self::assertNotSame(Task::specHash($spec), $both);
        self::assertNotSame($both, Task::specHash($spec, array_reverse(self::SCENARIOS)), 'the order is part of it: it numbers them');
        self::assertNotSame($both, Task::specHash($spec, [self::SCENARIOS[0]]));
        self::assertNotNull(Task::specHash(null, self::SCENARIOS), 'scenarios with no spec are still something to approve');
        self::assertNull(Task::specHash('  ', ['  ']));

        self::assertFalse($this->task()->specChangedSinceApproval());
        self::assertTrue($this->task(accept: [self::SCENARIOS[0]], approvedWith: $both)->specChangedSinceApproval(), 'a scenario dropped after the yes');
        self::assertTrue($this->task(approvedWith: Task::specHash($spec))->specChangedSinceApproval(), 'scenarios added after the yes');
    }

    /** Fable's review of semitexa-dev#329: a separator inside a scenario or a spec must not read as another list. */
    public function test_the_hash_cannot_be_made_to_read_two_ways(): void
    {
        $two = Task::specHash('S', ['A', 'B']);

        self::assertNotNull($two);
        self::assertNotSame($two, Task::specHash('S', ["A\n\x1f\nB"]), 'two scenarios are not one scenario holding a separator');
        self::assertNotSame($two, Task::specHash("S\n\x1e acceptance\nA\n\x1f\nB"), 'a spec cannot pass for a spec with scenarios');
        self::assertNotSame($two, Task::specHash("S\n\x1e acceptance\nA\n\x1f\nB", []));
        self::assertSame(Task::specHash('S', ['A']), Task::specHash('S', ['A', '']), 'a blank scenario is dropped, not a second one');
        self::assertNotSame(Task::specHash('S', ['A']), Task::specHash('S', ['A', 'A']), 'the same scenario twice is two');
        self::assertSame(Task::specHash('S', ['A']), Task::specHash(" S\r\n", [" A \n"]));
        self::assertSame(hash('sha256', 'S'), Task::specHash('S'), 'a task with no scenarios keeps the hash it had');
    }

    public function test_scenarios_and_their_answers_are_stored_only_when_there_are_some(): void
    {
        $answered = [['n' => 1, 'test' => 'phpunit:A'], ['n' => 2, 'reason' => self::REASON]];
        $row = $this->task(scenarios: $answered)->toArray();

        self::assertSame([self::SCENARIOS, $answered], [$row['accept'], $row['scenarios']]);
        $again = Task::fromArray($row);
        self::assertSame([self::SCENARIOS, $answered], [$again->accept, $again->scenarios]);

        $plain = $this->task(accept: [])->toArray();
        self::assertSame('what done means', $plain['spec']);
        self::assertArrayNotHasKey('accept', $plain);
        self::assertArrayNotHasKey('scenarios', $plain);
        self::assertSame([[], []], [Task::fromArray(['id' => 'tk-old'])->accept, Task::fromArray(['id' => 'tk-old'])->scenarios]);
    }

    public function test_a_close_is_refused_for_every_scenario_nobody_answered_and_lists_what_passed(): void
    {
        $this->pass(['phpunit:OwnedRouteTest']);

        $refused = $this->refusal($this->task(), AcceptanceClaims::parse(['1=phpunit:OwnedRouteTest'], []));

        self::assertNotNull($refused);
        self::assertStringContainsString("task 'tk-a' has acceptance scenarios, and closing it answers each:", $refused);
        self::assertStringContainsString('  1. when the route is owned -> then make:page refuses', $refused);
        self::assertStringContainsString('  2. when the route is free -> then make:page writes the page', $refused);
        self::assertStringContainsString('- scenario 2 has neither --proves=2=<test> nor --unproved=2=<reason>', $refused);
        self::assertStringNotContainsString('- scenario 1 ', $refused);
        self::assertStringContainsString('Tests that passed: phpunit:OwnedRouteTest.', $refused);
    }

    public function test_every_scenario_answered_by_a_passed_test_or_a_reason_closes_and_is_kept(): void
    {
        $this->pass(['phpunit:OwnedRouteTest']);
        $claims = AcceptanceClaims::parse(['1=phpunit:OwnedRouteTest'], ['2=' . self::REASON]);
        $proofs = new TaskProofs($this->root);

        self::assertNull($this->refusal($this->task(), $claims));

        $closed = $proofs->settle($this->task(), TaskStatus::DONE, null, $claims);
        self::assertSame([['n' => 1, 'test' => 'phpunit:OwnedRouteTest'], ['n' => 2, 'reason' => self::REASON]], $closed->scenarios);
        self::assertSame(['phpunit:OwnedRouteTest'], $closed->proof?->tests);

        // Closed again without claims, the answers stay; reopened, they go with the proof.
        self::assertSame($closed->scenarios, $proofs->settle($closed, TaskStatus::DONE)->scenarios);
        self::assertSame([], $proofs->settle($closed, TaskStatus::IN_PROGRESS)->scenarios);
    }

    public function test_a_test_that_did_not_pass_in_the_proving_run_answers_nothing(): void
    {
        $this->pass(['phpunit:OwnedRouteTest']);

        $refused = $this->refusal($this->task(), AcceptanceClaims::parse(['1=phpunit:SomethingElseTest'], ['2=' . self::REASON]));

        self::assertNotNull($refused);
        self::assertStringContainsString('- scenario 1 names phpunit:SomethingElseTest, which did not pass in the run that proves this task', $refused);
        self::assertStringNotContainsString('scenario 2', $refused);
    }

    public function test_with_no_passing_run_no_test_can_be_named_and_a_reason_for_the_task_does_not_answer_the_scenarios(): void
    {
        $refused = $this->refusal($this->task(), AcceptanceClaims::parse(['1=phpunit:A'], []), because: 'no test can prove this one, a person looks');

        self::assertNotNull($refused);
        self::assertStringContainsString('- scenario 1 names phpunit:A, which did not pass', $refused);
        self::assertStringContainsString('- scenario 2 has neither', $refused);
        self::assertStringContainsString('Tests that passed: none yet (run ai:verify for this task first).', $refused);
    }

    public function test_a_scenario_that_does_not_exist_and_a_reason_too_short_are_named(): void
    {
        $this->pass(['phpunit:A']);

        $refused = $this->refusal($this->task(), AcceptanceClaims::parse(['1=phpunit:A', '3=phpunit:A'], ['2=short']));

        self::assertNotNull($refused);
        self::assertStringContainsString('- scenario 3 does not exist: the task has 2', $refused);
        self::assertStringContainsString('- scenario 2: --unproved needs at least 20 characters', $refused);
    }

    public function test_scenarios_changed_after_the_yes_must_be_approved_again_before_the_task_closes(): void
    {
        $this->pass(['phpunit:A']);
        $changed = $this->task(approvedWith: Task::specHash('what done means', [self::SCENARIOS[0]]));

        $refused = $this->refusal($changed, AcceptanceClaims::parse(['1=phpunit:A'], ['2=' . self::REASON]));

        self::assertNotNull($refused);
        self::assertStringContainsString("task 'tk-a' has a spec or acceptance scenarios changed since the owner approved them", $refused);
        self::assertStringContainsString('ai:work:approve --id=tk-a --spec-hash=', $refused);
    }

    public function test_claims_for_a_task_without_scenarios_name_nothing_and_a_task_without_them_closes_as_before(): void
    {
        $this->pass(['phpunit:A']);
        $none = $this->task(accept: []);

        self::assertStringContainsString("task 'tk-a' has no acceptance scenarios", (string) $this->refusal($none, AcceptanceClaims::parse(['1=phpunit:A'], [])));
        self::assertNull($this->refusal($none, AcceptanceClaims::none()));
    }

    public function test_an_idea_nobody_approved_is_closed_freely_scenarios_or_not(): void
    {
        self::assertNull($this->refusal($this->task(approved: false), AcceptanceClaims::none()));
    }

    /** Review of semitexa-dev#329: scenarios taken away leave no scenarios to show the change, but the owner approved them. */
    public function test_clearing_the_scenarios_of_an_approved_task_stops_the_close_until_it_is_approved_again(): void
    {
        $this->pass(['phpunit:A']);
        $cleared = $this->task(accept: [], approvedWith: Task::specHash('what done means', self::SCENARIOS));

        $refused = $this->refusal($cleared, AcceptanceClaims::none(), because: 'no test can prove this one, a person looks');

        self::assertNotNull($refused);
        self::assertStringContainsString('changed since the owner approved them', $refused);
    }

    /** The same holds without scenarios: a spec changed after the yes is not what was approved as done. */
    public function test_a_spec_changed_after_the_yes_stops_the_close_of_a_task_without_scenarios_too(): void
    {
        $this->pass(['phpunit:A']);
        $edited = $this->task(accept: [], approvedWith: Task::specHash('what done meant'), spec: 'what done means now');

        self::assertStringContainsString('changed since the owner approved them', (string) $this->refusal($edited, AcceptanceClaims::none()));
        self::assertNull($this->refusal($this->task(accept: [], spec: 'what done means now'), AcceptanceClaims::none()), 'approved as it stands: closes');
    }

    /** Review of semitexa-dev#329: the proof a task keeps when its receipts are pruned still answers a scenario. */
    public function test_a_retained_proof_answers_the_scenarios_when_no_receipt_is_left_to_read(): void
    {
        $retained = new TaskProof('rcpt-20261125-000001-aaaaaa', self::NOW, ['phpunit:OwnedRouteTest'], []);
        $claims = AcceptanceClaims::parse(['1=phpunit:OwnedRouteTest'], ['2=' . self::REASON]);

        self::assertNull($this->refusal($this->task(proof: $retained), $claims), 'no receipt is left, the kept proof stands');

        // A current receipt that does not hold the test overrides what was kept.
        $this->pass(['phpunit:SomethingElseTest']);
        self::assertStringContainsString('phpunit:OwnedRouteTest, which did not pass', (string) $this->refusal($this->task(proof: $retained), $claims));
    }

    /** Review of semitexa-dev#329: the answers are judged again against the proof stored under the lock. */
    public function test_settling_refuses_answers_the_proof_it_stores_does_not_hold(): void
    {
        $this->pass(['phpunit:SomethingElseTest']);

        try {
            (new TaskProofs($this->root))->settle($this->task(), TaskStatus::DONE, null, AcceptanceClaims::parse(['1=phpunit:OwnedRouteTest'], ['2=' . self::REASON]));
            self::fail('the close was not refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('scenario 1 names phpunit:OwnedRouteTest, which did not pass in the run that proves this task', $e->getMessage());
        }

        // An idea nobody approved is not judged, as before: it is settled, and what was said about its scenarios is kept.
        $idea = (new TaskProofs($this->root))->settle($this->task(approved: false), TaskStatus::DONE, null, AcceptanceClaims::parse(['1=phpunit:OwnedRouteTest'], []));
        self::assertSame([['n' => 1, 'test' => 'phpunit:OwnedRouteTest']], $idea->scenarios);
    }

    /**
     * Review of semitexa-dev#329, round two: the gate read the task before the lock; another update may have added or changed
     * scenarios since. What is written is judged again, with no claims given too.
     */
    public function test_settling_judges_the_task_as_it_is_written_even_when_no_answers_are_given(): void
    {
        $this->pass(['phpunit:A']);
        $proofs = new TaskProofs($this->root);

        // Scenarios approved, no answers: the close names every scenario nobody answered.
        try {
            $proofs->settle($this->task(), TaskStatus::DONE);
            self::fail('a close with scenarios and no answers was not refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('scenario 1 has neither --proves=1=<test> nor --unproved=1=<reason>', $e->getMessage());
        }

        // Scenarios added or changed after the yes: approval comes first.
        try {
            $proofs->settle($this->task(approvedWith: Task::specHash('what done means')), TaskStatus::DONE);
            self::fail('a close of scenarios nobody approved was not refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('changed since the owner approved them', $e->getMessage());
        }

        // A task without scenarios, approved as it stands, closes as before.
        self::assertSame('what done means', $proofs->settle($this->task(accept: []), TaskStatus::DONE)->spec);
    }

    /** A task closed with its answers is closed again without repeating them, as long as what the owner approved still stands. */
    /** Review of semitexa-dev#329, round three: answers are numbered by position, so a changed list drops them. */
    public function test_changing_the_scenarios_drops_the_answers_and_leaving_them_keeps_them(): void
    {
        $answered = [['n' => 1, 'test' => 'phpunit:OwnedRouteTest'], ['n' => 2, 'reason' => self::REASON]];
        $task = $this->task(scenarios: $answered);

        self::assertSame($answered, $task->with(accept: self::SCENARIOS)->scenarios, 'the same list');
        self::assertSame($answered, $task->with(nextStep: 'x')->scenarios, 'no list given');
        self::assertSame([], $task->with(accept: array_reverse(self::SCENARIOS))->scenarios, 'reordered: the answers would be for the opposite scenarios');
        self::assertSame([], $task->with(accept: [self::SCENARIOS[0]])->scenarios);
        self::assertSame([], $task->with(accept: [])->scenarios);
        self::assertSame(array_reverse(self::SCENARIOS), $task->with(accept: array_reverse(self::SCENARIOS))->accept);
    }

    public function test_a_task_closed_again_keeps_the_answers_it_has(): void
    {
        $this->pass(['phpunit:OwnedRouteTest']);
        $answered = [['n' => 1, 'test' => 'phpunit:OwnedRouteTest'], ['n' => 2, 'reason' => self::REASON]];

        self::assertNull($this->refusal($this->task(scenarios: $answered), AcceptanceClaims::none()));
        self::assertSame($answered, (new TaskProofs($this->root))->settle($this->task(scenarios: $answered), TaskStatus::DONE)->scenarios);
        self::assertSame($answered, AcceptanceClaims::fromRecords($answered)->records());

        // A test that no longer passes, or a spec changed since the yes, is still caught.
        $this->pass(['phpunit:SomethingElseTest']);
        self::assertStringContainsString('phpunit:OwnedRouteTest, which did not pass', (string) $this->refusal($this->task(scenarios: $answered), AcceptanceClaims::none()));
        self::assertStringContainsString('changed since the owner approved them', (string) $this->refusal($this->task(scenarios: $answered, approvedWith: Task::specHash('what it meant')), AcceptanceClaims::none()));
    }

    public function test_claims_given_for_a_task_with_no_scenarios_are_not_kept_on_it(): void
    {
        $this->pass(['phpunit:A']);
        $closed = (new TaskProofs($this->root))->settle($this->task(accept: [], approved: false), TaskStatus::DONE, null, AcceptanceClaims::parse(['1=phpunit:A'], []));

        self::assertSame(['phpunit:A'], $closed->proof?->tests, 'the task is closed on its proof as before');
        self::assertSame([], $closed->scenarios);
    }
}
