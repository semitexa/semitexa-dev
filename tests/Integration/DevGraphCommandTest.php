<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Console\Command\DevGraph\DevGraphCapabilitiesCommand;
use Semitexa\Dev\Application\Console\Command\DevGraph\DevGraphEventCommand;
use Semitexa\Dev\Application\Console\Command\DevGraph\DevGraphMineConventionsCommand;
use Semitexa\Dev\Application\Console\Command\DevGraph\DevGraphModuleCommand;
use Semitexa\Dev\Application\Console\Command\DevGraph\DevGraphProjectCommand;
use Semitexa\Dev\Application\Console\Command\DevGraph\DevGraphRouteCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The dev:graph:* family are first-class introspection commands (no longer
 * delegators). Behaviors are exercised by the `ai:ask` dispatcher tests and
 * end-to-end suites that wire up full AttributeDiscovery / ModuleRegistry.
 * Here we verify registration, names, and declared options — the wiring
 * contract `ai:ask` depends on.
 */
class DevGraphCommandTest extends TestCase
{
    public function test_capabilities_search_narrows_the_manifest(): void
    {
        $app = new \Symfony\Component\Console\Application();
        $app->add(new \Semitexa\Dev\Application\Console\Command\DevGraph\DevGraphCapabilitiesCommand());
        $app->add(new \Semitexa\Dev\Application\Console\Command\AiAskCommand());
        $app->add((new \Symfony\Component\Console\Command\Command('demo:cleanup'))->setDescription('Remove scratch files'));
        $tester = new \Symfony\Component\Console\Tester\CommandTester($app->find('dev:graph:capabilities'));

        $tester->execute(['--json' => true, '--search' => 'ai:ask']);
        $found = json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR);

        $this->assertContains('ai:ask', array_column($found['commands'], 'name'));
        $this->assertNotContains('demo:cleanup', array_column($found['commands'], 'name'));

        $tester->execute(['--json' => true, '--search' => 'cleanup Remove']);
        $this->assertSame([], json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR)['commands'], 'a phrase across two fields is in neither.');

        $tester->execute(['--json' => true, '--search' => 'SCRATCH']);
        $this->assertSame(['demo:cleanup'], array_column(json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR)['commands'], 'name'));

        $tester->execute(['--json' => true, '--search' => 'zzz-nothing']);
        $this->assertSame([], json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR)['commands']);
    }

    public function test_dev_graph_capabilities_is_registered_with_json_option(): void
    {
        $app = new Application();
        $app->add(new DevGraphCapabilitiesCommand());

        $cmd = $app->find('dev:graph:capabilities');
        $this->assertSame('dev:graph:capabilities', $cmd->getName());
        $this->assertTrue($cmd->getDefinition()->hasOption('json'));
    }

    public function test_dev_graph_project_is_registered_with_json_option(): void
    {
        $app = new Application();
        $app->add(new DevGraphProjectCommand());

        $cmd = $app->find('dev:graph:project');
        $this->assertSame('dev:graph:project', $cmd->getName());
        $this->assertTrue($cmd->getDefinition()->hasOption('json'));
    }

    public function test_dev_graph_module_is_registered_with_name_and_json(): void
    {
        $app = new Application();
        $app->add(new DevGraphModuleCommand());

        $cmd = $app->find('dev:graph:module');
        $this->assertSame('dev:graph:module', $cmd->getName());
        $this->assertTrue($cmd->getDefinition()->hasOption('name'));
        $this->assertTrue($cmd->getDefinition()->hasOption('json'));
    }

    public function test_dev_graph_route_is_registered_with_path_method_json(): void
    {
        $app = new Application();
        $app->add(new DevGraphRouteCommand());

        $cmd = $app->find('dev:graph:route');
        $this->assertSame('dev:graph:route', $cmd->getName());
        $this->assertTrue($cmd->getDefinition()->hasOption('path'));
        $this->assertTrue($cmd->getDefinition()->hasOption('method'));
        $this->assertTrue($cmd->getDefinition()->hasOption('json'));
    }

    public function test_dev_graph_event_is_registered_with_name_and_json(): void
    {
        $app = new Application();
        $app->add(new DevGraphEventCommand());

        $cmd = $app->find('dev:graph:event');
        $this->assertSame('dev:graph:event', $cmd->getName());
        $this->assertTrue($cmd->getDefinition()->hasOption('name'));
        $this->assertTrue($cmd->getDefinition()->hasOption('json'));
    }

    public function test_dev_graph_mine_conventions_is_registered_with_dry_run_and_module(): void
    {
        $app = new Application();
        $app->add(new DevGraphMineConventionsCommand());

        $cmd = $app->find('dev:graph:mine-conventions');
        $this->assertSame('dev:graph:mine-conventions', $cmd->getName());
        $this->assertTrue($cmd->getDefinition()->hasOption('dry-run'));
        $this->assertTrue($cmd->getDefinition()->hasOption('module'));
    }

    public function test_dev_graph_capabilities_emits_json_manifest(): void
    {
        $app = new Application();
        $app->add(new DevGraphCapabilitiesCommand());

        $tester = new CommandTester($app->find('dev:graph:capabilities'));
        $exit = $tester->execute(['--json' => true]);

        $this->assertSame(0, $exit);
        $data = json_decode(trim($tester->getDisplay()), true);
        $this->assertIsArray($data);
        $this->assertSame('semitexa.ai-capabilities-index/v1', $data['artifact']);
        $this->assertIsArray($data['commands']);
        $this->assertNotEmpty($data['commands']);
    }

    public function test_the_capabilities_index_names_each_command_and_leaves_the_detail_to_name(): void
    {
        // tk-ai-commands-declare-outputs: every command in full was 171 KB of
        // JSON for an agent choosing one. The index carries what one chooses
        // by; --name gives the chosen command's inputs and outputs.
        $data = $this->capabilities(['--json' => true]);

        $this->assertSame(['artifact', 'generated_at', 'detail', 'commands'], array_keys($data));
        $this->assertSame(['name', 'kind', 'summary', 'use_when'], array_keys($data['commands'][0]));
        $this->assertStringContainsString('--name=<command>', $data['detail']);
    }

    public function test_the_text_list_points_to_name_for_a_commands_inputs(): void
    {
        // CodeRabbit, dev#339: the footer still said --json adds the inputs.
        $app = new Application();
        $app->add(new DevGraphCapabilitiesCommand());
        $tester = new CommandTester($app->find('dev:graph:capabilities'));

        $this->assertSame(0, $tester->execute([]));
        $text = preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString('`--name=<command> --json` gives its inputs, outputs', $text);
        $this->assertStringNotContainsString('`--json` adds inputs', $text);
    }

    public function test_name_gives_one_command_in_full(): void
    {
        $data = $this->capabilities(['--json' => true, '--name' => 'dev:graph:capabilities']);

        $this->assertSame('semitexa.ai-capabilities/v1', $data['artifact']);
        $this->assertSame(['dev:graph:capabilities'], array_column($data['commands'], 'name'));
        $this->assertSame(['--json', '--search', '--name'], array_keys($data['commands'][0]['optional_inputs']));
        $this->assertArrayHasKey('avoid_when', $data['commands'][0]);
    }

    public function test_a_search_does_not_hide_the_command_a_name_asks_for(): void
    {
        // Review of dev#339: --search filtered first, and --name then said the
        // command did not exist.
        $data = $this->capabilities(['--json' => true, '--search' => 'no-command-says-this', '--name' => 'dev:graph:capabilities']);

        $this->assertSame(['dev:graph:capabilities'], array_column($data['commands'], 'name'));
    }

    public function test_name_without_json_prints_the_commands_advice(): void
    {
        $app = new Application();
        $app->add(new DevGraphCapabilitiesCommand());
        $tester = new CommandTester($app->find('dev:graph:capabilities'));

        $this->assertSame(0, $tester->execute(['--name' => 'dev:graph:capabilities']));
        $text = preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString('Use when: Starting a new task', $text);
        $this->assertStringContainsString('Avoid when: You already know the exact command', $text);

        $this->assertSame(1, $tester->execute(['--name' => 'graph:capab']));
        $this->assertStringContainsString('Did you mean: dev:graph:capabilities?', preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function test_an_unknown_name_fails_and_says_which_commands_come_close(): void
    {
        $app = new Application();
        $app->add(new DevGraphCapabilitiesCommand());
        $tester = new CommandTester($app->find('dev:graph:capabilities'));

        $this->assertSame(1, $tester->execute(['--json' => true, '--name' => 'graph:capab']));
        $data = json_decode(trim($tester->getDisplay()), true);
        $this->assertSame('error', $data['kind'] ?? null);
        $this->assertSame(['dev:graph:capabilities'], $data['did_you_mean']);
    }

    /**
     * @param array<string, bool|string> $options
     * @return array<string, mixed>
     */
    private function capabilities(array $options): array
    {
        $app = new Application();
        $app->add(new DevGraphCapabilitiesCommand());
        $tester = new CommandTester($app->find('dev:graph:capabilities'));

        $this->assertSame(0, $tester->execute($options));
        $data = json_decode(trim($tester->getDisplay()), true);
        $this->assertIsArray($data);

        return $data;
    }
}
