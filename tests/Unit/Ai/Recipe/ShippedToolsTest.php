<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Recipe;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiContextCommand;
use Semitexa\Dev\Application\Console\Command\AiTaskCommand;
use Semitexa\Dev\Application\Service\Ai\Classifier\TaskClassifier;
use Semitexa\Dev\Application\Service\Ai\Recipe\Recipe;
use Semitexa\Dev\Application\Service\Ai\Recipe\RecipeRegistry;
use Semitexa\Dev\Application\Service\Ai\Recipe\ShippedTools;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceAutoAppender;
use Semitexa\Dev\Tests\Unit\Presence\OutsideTheCallersSession;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A task is answered with what the framework ships for it (tk-agents-find-shipped-tools). An agent gave a service a
 * bindDependencies() method for its test, kept its records as JSON in a setting and greeted a guest by hand, with a tool
 * shipped for each and none of them named where it had asked.
 */
final class ShippedToolsTest extends TestCase
{
    use OutsideTheCallersSession;

    /** @return list<array<string, mixed>> the catalog this package ships */
    private static function catalog(): array
    {
        $index = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/resources/capability-index.json'), true);
        self::assertIsArray($index);

        return array_values($index['capabilities']);
    }

    /** A recipe holds an id and a piece of the example: an entry that was renamed or rewritten would leave it pointing at nothing. */
    #[Test]
    public function every_tool_a_recipe_names_is_in_the_catalog_with_a_line_to_copy(): void
    {
        $named = 0;
        foreach (RecipeRegistry::all() as $recipe) {
            $tools = ShippedTools::of($recipe, self::catalog());
            self::assertSame(array_keys($recipe->shipped), array_column($tools, 'id'), $recipe->id);
            foreach ($tools as $tool) {
                self::assertNotSame('', $tool['call'], "{$recipe->id}: the example of {$tool['id']} has no line with {$recipe->shipped[$tool['id']]}");
                self::assertNotSame('', $tool['summary'], $tool['id']);
                $named++;
            }
        }
        self::assertGreaterThan(10, $named);
    }

    /** @return iterable<string, array{string, string, string}> what was asked, the tool that was there, and its call */
    public static function drifts(): iterable
    {
        $test = ['testing.container-managed', '$this->createWithDependencies('];
        $records = ['orm.persistence', 'use OrmBackedStore;'];
        $guest = ['authorization.protected-page', '#[AsProtectedPayload('];
        $words = ['locale.translations', "{{ trans('"];
        yield 'a test of a service' => ['write a unit test for a service with injected dependencies', ...$test];
        yield 'a test of a class' => ['write a test for GuardProfileService', ...$test];
        yield 'a service, which will want its test' => ['add a service that checks who may enter', ...$test];
        yield 'records' => ['store the pairing requests of a device in the database', ...$records];
        yield 'records that survive' => ['save paired devices so they survive a restart', ...$records];
        yield 'a history' => ['keep the visitor history in a table', ...$records];
        yield 'a page about who is signed in' => ['show a profile page only to signed-in visitors, a guest gets a sign-in page', ...$guest];
        yield 'a page for a guest and a user' => ['a page that greets a guest and a user differently', ...$guest];
        yield 'the words of a new page' => ['add a dashboard page with the last visitors', ...$words];
        yield 'words in another language' => ['translate the text of the dashboard into Ukrainian', ...$words];
        yield 'a call to another service' => ['call an external HTTP API with a token', 'http.client', '$this->http->get('];
    }

    #[Test]
    #[DataProvider('drifts')]
    public function the_task_is_answered_with_the_tool_that_is_there(string $task, string $id, string $call): void
    {
        $recipe = (new TaskClassifier())->classify($task)->recipe;
        $tools = array_column(ShippedTools::of($recipe, self::catalog()), 'call', 'id');

        self::assertArrayHasKey($id, $tools, "{$task} => {$recipe->id}");
        self::assertStringContainsString($call, $tools[$id]);
    }

    /** What the new recipes must not take away from the others. */
    #[Test]
    public function a_task_of_another_kind_stays_where_it_was(): void
    {
        foreach ([
            'fix the failing test' => 'debug_investigate',
            'fix the flaky unit tests of the invoice service' => 'debug_investigate',
            'add an endpoint that calls an external rates api' => 'add_authenticated_json_route',
            'optimize the slow orders page' => 'optimize_performance',
            'profile the memory of the import' => 'optimize_performance',
            'add a grid over orders' => 'add_data_grid',
            'migrate the orders table' => 'migrate_or_upgrade',
            'add a phone field to the contact form' => 'add_form_field',
            'add an endpoint that returns the exchange rates as json' => 'add_json_route',
            'document how to test a handler' => 'document_or_explain',
            'document phpunit unit tests' => 'document_or_explain',
            'document how to call an external HTTP API' => 'document_or_explain',
            'write documentation for the external http api client' => 'document_or_explain',
            'write docs for the unit tests' => 'document_or_explain',
            'explain how records are kept in the database' => 'document_or_explain',
            'migrate records from mysql to sqlite' => 'migrate_or_upgrade',
            'upgrade the http client' => 'migrate_or_upgrade',
            'мігруй записи в таблицю' => 'migrate_or_upgrade',
            'optimize the profile page performance' => 'optimize_performance',
            'the profile page is slow' => 'optimize_performance',
            'profile the profile page' => 'optimize_performance',
            'add a user profile form' => 'add_form_field',
            // The first verb is the one asked for, and "documents" is none.
            'store documents in the database' => 'keep_records',
            'a database table of documents to keep' => 'keep_records',
            'keep a record of every upgrade in a table' => 'keep_records',
            // What follows "for" is what it is about.
            'unit tests for upgrade history' => 'add_test',
            'phpunit tests of the migrate command' => 'add_test',
            'for each handler document the phpunit unit tests' => 'document_or_explain',
            'for each of the handlers document the phpunit unit tests' => 'document_or_explain',
            'write a unit test for the migration' => 'add_test',
        ] as $task => $recipe) {
            self::assertSame($recipe, (new TaskClassifier())->classify($task)->recipe->id, $task);
        }
    }

    /** What is taken out before the recipe is scored is no reason for it. */
    #[Test]
    public function the_reason_names_only_the_words_that_counted(): void
    {
        $reason = (new TaskClassifier())->classify('the profile page is slow')->reason;

        self::assertStringContainsString('slow', $reason);
        self::assertStringNotContainsString('profile', $reason);
    }

    #[Test]
    public function an_entry_the_catalog_does_not_have_is_left_out(): void
    {
        $recipe = new Recipe('x', 'X', '', [], [], [], [], [], shipped: ['a.gone' => 'nothing(', 'a.here' => 'call(', 'a.long' => 'long(', 'a.changed' => 'old(']);
        $catalog = [['id' => 'a.here', 'summary' => 'Here.', 'usage' => "// first\n    \$a->call(1);\n\$b->call(2);"], ['id' => 'a.long', 'summary' => 'Long.', 'usage' => "    \$a->long( // one (\n    'a (', [\n        \$b, // two\n        1,\n    ],\n)\n    ->then(3);\n\$b->call(2);"], ['id' => 'a.changed', 'summary' => 'Changed.', 'usage' => 'new()']];

        self::assertSame([
            ['id' => 'a.here', 'summary' => 'Here.', 'call' => '$a->call(1);', 'read' => 'ai:ask mechanisms --id=a.here'],
            ['id' => 'a.long', 'summary' => 'Long.', 'call' => "\$a->long('a (', [\$b, 1,],)->then(3);", 'read' => 'ai:ask mechanisms --id=a.long'],
            ['id' => 'a.changed', 'summary' => 'Changed.', 'call' => '', 'read' => 'ai:ask mechanisms --id=a.changed'],
        ], ShippedTools::of($recipe, $catalog));
        self::assertSame([], ShippedTools::of($recipe, []));
    }

    /** Each way the two commands answer: an agent reads one of them. */
    #[Test]
    public function both_commands_say_it_in_every_format(): void
    {
        $task = ['description' => 'write a unit test for a service'];
        $json = json_decode($this->answer(new AiTaskCommand(), $task + ['--json' => true]), true);
        self::assertIsArray($json);
        self::assertSame(['testing.container-managed', 'http.client'], array_column($json['shipped'], 'id'));

        $sure = json_decode($this->answer(new AiTaskCommand(), ['description' => 'cover the invoice service with tests', '--json' => true]), true);
        self::assertSame(['make:test', 'test:run'], array_column($sure['next_command'] ?? [], 'cmd'));
        self::assertStringContainsString('createWithDependencies()', $sure['next'] ?? '');

        $line = '{"kind":"shipped","id":"testing.container-managed","summary":"createWithDependencies()';
        self::assertStringContainsString($line, $this->answer(new AiTaskCommand(), $task + ['--ndjson' => true]));
        self::assertStringContainsString($line, $this->answer(new AiContextCommand(), ['recipe' => 'add_test']));

        $text = $this->answer(new AiTaskCommand(), $task, true);
        self::assertStringContainsString('Already in the framework', $text);
        self::assertStringContainsString('$this->createWithDependencies(', $text);
        self::assertStringContainsString('bin/semitexa ai:ask mechanisms --id=testing.container-managed', $text);

        $nothing = $this->answer(new AiTaskCommand(), ['description' => 'refactor the invoice code'], true);
        self::assertStringContainsString('refactor', $nothing);
        self::assertStringNotContainsString('Already in the framework', $nothing);
    }

    /**
     * As in a project that installed this package: the catalog is the one beside the class.
     *
     * @param array<string, mixed> $input
     */
    private function answer(Command $command, array $input, bool $interactive = false): string
    {
        $before = (string) getcwd();
        $cached = new \ReflectionProperty(ProjectRoot::class, 'root');
        $rootBefore = $cached->getValue();
        $root = sys_get_temp_dir() . '/shipped-tools-' . bin2hex(random_bytes(4));
        mkdir($root . '/src/modules', 0777, true);
        file_put_contents($root . '/composer.json', '{}');
        (new \ReflectionProperty($command, 'traceAppender'))->setValue($command, new TraceAutoAppender());
        try {
            chdir($root);
            ProjectRoot::reset();
            $tester = new CommandTester($command);
            self::assertSame(Command::SUCCESS, $tester->execute($input, ['interactive' => $interactive]));

            return $tester->getDisplay();
        } finally {
            chdir($before);
            $cached->setValue(null, $rootBefore);
            exec('rm -rf ' . escapeshellarg($root));
        }
    }
}
