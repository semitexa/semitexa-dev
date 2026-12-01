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
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A task's spec through the commands (tk-task-spec-frozen-at-approval): set at
 * start, replaced only by --spec (never by --next-step), approved with its
 * hash, and flagged once it moves after the owner's yes.
 */
final class AiWorkSpecTest extends TestCase
{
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

        self::assertStringContainsString('--phase, --spec, --next-step', $this->work->getDisplay());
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
}
