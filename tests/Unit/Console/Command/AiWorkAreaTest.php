<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Console\Command;

use PHPUnit\Framework\TestCase;
use Semitexa\Core\Container\PropertyInjector;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiWorkCommand;
use Semitexa\Dev\Application\Service\Ai\Decision\DecisionStore;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentRegistry;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceStore;
use Semitexa\Dev\Application\Service\Ai\Work\BacklogHygiene;
use Semitexa\Dev\Application\Service\Ai\Work\Epic;
use Semitexa\Dev\Application\Service\Ai\Work\EpicStatus;
use Semitexa\Dev\Application\Service\Ai\Work\EpicStore;
use Semitexa\Dev\Application\Service\Ai\Work\ResumeService;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStore;
use Semitexa\Dev\Tests\Support\ArrayContainer;
use Symfony\Component\Console\Tester\CommandTester;

/** The part of a project a task belongs to: agents that share a backlog divide it by this word. */
final class AiWorkAreaTest extends TestCase
{
    /**
     * The caller's own session, and the registry of sessions it names: with
     * them this temporary project's task updates are refused, or leave a mark
     * in a registry that is not its own (review, dev#415).
     */
    private const ISOLATED_ENV = ['SEMITEXA_AI_TRACE_ID', AgentRegistry::ENV, AgentRegistry::IMPLICIT_ENV, AgentRegistry::DIR_ENV, AgentRegistry::HOST_ROOT_ENV];

    /** @var array<string, string|false> */
    private array $savedEnv = [];
    private string $root;
    private string $cwd;
    private TaskStore $tasks;
    private TraceStore $traces;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-dev-ai-work-area-' . uniqid();
        mkdir($this->root . '/src/modules', 0755, true);
        file_put_contents($this->root . '/composer.json', '{"name":"temp/project"}');
        $this->cwd = (string) getcwd();
        chdir($this->root);
        ProjectRoot::reset();
        foreach (self::ISOLATED_ENV as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }

        $this->tasks = new TaskStore();
        $this->traces = new TraceStore();
        $epics = new EpicStore();
        PropertyInjector::inject($epics, new ArrayContainer([TaskStore::class => $this->tasks]));
        $now = '2026-12-25T00:00:00+00:00';
        $epics->save(new Epic('ep-a', 'T', 'G', EpicStatus::NEW, $now, $now));
        $hygiene = new BacklogHygiene();
        PropertyInjector::inject($hygiene, new ArrayContainer([EpicStore::class => $epics, TaskStore::class => $this->tasks]));
        $command = new AiWorkCommand();
        PropertyInjector::inject($command, new ArrayContainer([
            TaskStore::class      => $this->tasks,
            EpicStore::class      => $epics,
            TraceStore::class     => $this->traces,
            ResumeService::class  => new ResumeService(),
            BacklogHygiene::class => $hygiene,
            DecisionStore::class  => new DecisionStore(),
        ]));
        $this->tester = new CommandTester($command);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        chdir($this->cwd);
        ProjectRoot::reset();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function work(string $action, array $options, int $exit = 0): array
    {
        self::assertSame($exit, $this->tester->execute(['action' => $action, '--json' => true] + $options), $this->tester->getDisplay());
        $answer = json_decode($this->tester->getDisplay(), true);
        self::assertIsArray($answer);

        return $answer;
    }

    private function start(string $id, ?string $area = null): void
    {
        $this->work('start', ['--id' => $id, '--epic' => 'ep-a', '--title' => 'do it'] + ($area === null ? [] : ['--area' => $area]));
    }

    public function test_a_task_is_given_its_area_when_it_is_filed_or_later(): void
    {
        $this->start('tk-a', 'shop');
        $this->start('tk-b');
        self::assertSame('shop', $this->tasks->get('tk-a')->area);
        self::assertNull($this->tasks->get('tk-b')->area);

        $this->work('update', ['--id' => 'tk-b', '--area' => 'billing']);
        self::assertSame('billing', $this->tasks->get('tk-b')->area);
        $events = $this->traces->read('tk-b')->events;
        self::assertSame(['area' => 'billing'], $events[count($events) - 1]->payload['changes'] ?? null);
    }

    public function test_only_an_area_given_changes_it(): void
    {
        $this->start('tk-a', 'shop');

        $this->work('update', ['--id' => 'tk-a', '--status' => 'in_progress']);
        $this->work('note', ['--id' => 'tk-a', '--next-step' => 'write it']);
        self::assertSame('shop', $this->tasks->get('tk-a')->area);

        $this->work('update', ['--id' => 'tk-a', '--area' => '']);
        self::assertNull($this->tasks->get('tk-a')->area);
    }

    public function test_an_area_that_is_no_word_is_refused_and_nothing_is_written(): void
    {
        self::assertStringContainsString("invalid area 'The shop'", (string) $this->work('start', ['--id' => 'tk-a', '--epic' => 'ep-a', '--title' => 'do it', '--area' => 'The shop'], 1)['error']);
        self::assertFalse($this->tasks->exists('tk-a'));

        $this->start('tk-a', 'shop');
        self::assertStringContainsString("invalid area '../x'", (string) $this->work('update', ['--id' => 'tk-a', '--area' => '../x'], 1)['error']);
        self::assertStringContainsString("invalid area 'billing\n'", (string) $this->work('update', ['--id' => 'tk-a', '--area' => "billing\n"], 1)['error']);
        self::assertStringContainsString("invalid area '../x'", (string) $this->work('list', ['--area' => 'shop,../x'], 1)['error']);
        self::assertSame('shop', $this->tasks->get('tk-a')->area);
    }

    public function test_a_listing_shows_the_areas_it_is_asked_for(): void
    {
        $this->start('tk-a', 'shop');
        $this->start('tk-b', 'billing');
        $this->start('tk-c', 'news');
        $this->start('tk-d');
        $listed = function (array $options): array {
            $answer = $this->work('list', ['--scope' => 'all'] + $options);

            return [$answer['area'], array_column($answer['tasks'], 'area', 'id')];
        };

        self::assertSame(['shop,billing', ['tk-a' => 'shop', 'tk-b' => 'billing']], $listed(['--area' => 'shop, billing']));
        [$area, $all] = $listed([]);
        self::assertNull($area);
        self::assertSame(['tk-a' => 'shop', 'tk-b' => 'billing', 'tk-c' => 'news'], $all);
        self::assertCount(4, $this->work('list', ['--scope' => 'all'])['tasks']);
    }
}
