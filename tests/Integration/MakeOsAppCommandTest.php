<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Dev\Application\Console\Command\MakeOsAppCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * make:os-app answers in the format asked for: a refusal under --json is the
 * generation-result envelope, and a replay keeps --no-test (CodeRabbit,
 * dev#387).
 */
final class MakeOsAppCommandTest extends TestCase
{
    private string $tmpRoot;

    private ?string $originalCwd = null;

    private ?string $rootBefore = null;

    protected function setUp(): void
    {
        $runtime = array_diff_key(MakeOsAppCommand::NEEDS, ['semitexa/testing' => true]);
        $absent = array_keys(array_filter($runtime, static fn (string $class): bool => !class_exists($class) && !interface_exists($class)));
        if ($absent !== []) {
            // verify:accept-test-change semitexa/dev does not require os, crud or platform-ui; without them the command refuses before the branches these tests cover (CodeRabbit dev#387)
            self::markTestSkipped('make:os-app refuses before planning without ' . implode(', ', $absent) . ', which semitexa/dev does not require.');
        }
        $before = (new \ReflectionProperty(ProjectRoot::class, 'root'))->getValue();
        $this->rootBefore = is_string($before) ? $before : null;
        $this->tmpRoot = sys_get_temp_dir() . '/semitexa-dev-os-app-' . uniqid();
        mkdir($this->tmpRoot . '/src/modules/Shelf', 0755, true);
        file_put_contents($this->tmpRoot . '/composer.json', '{"name":"temp/project"}');
        $this->originalCwd = getcwd() ?: null;
        chdir($this->tmpRoot);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        if (!isset($this->tmpRoot)) {
            return; // skipped before the fixture was made
        }
        if ($this->originalCwd !== null) {
            chdir($this->originalCwd);
        }
        (new \ReflectionProperty(ProjectRoot::class, 'root'))->setValue(null, $this->rootBefore);
        exec('rm -rf ' . escapeshellarg($this->tmpRoot));
    }

    #[Test]
    public function a_name_the_builder_refuses_is_a_json_refusal_under_json(): void
    {
        $tester = new CommandTester(new MakeOsAppCommand());
        $exit = $tester->execute(['--module' => 'Shelf', '--name' => str_repeat('Reading', 8), '--item' => 'Book', '--json' => true]);

        self::assertSame(MakeOsAppCommand::INVALID, $exit);
        $decoded = self::envelope($tester->getDisplay());
        self::assertSame('rejected', $decoded['result']['status']);
        self::assertSame('invalid_option', $decoded['result']['errors'][0]['reason']);
        self::assertStringContainsString('too long', $decoded['result']['errors'][0]['detail']);
    }

    /**
     * The OS ships an app named Notes, which the help gave as the example of a name: written, neither of the two opened.
     *
     * @param array<string, bool> $flags
     */
    #[Test]
    #[TestWith([['--write' => true]])]
    #[TestWith([['--write' => true, '--force' => true]])]
    #[TestWith([[]])]
    public function a_name_that_an_installed_app_has_is_refused_before_anything_is_written(array $flags): void
    {
        $discovery = new \ReflectionClass(ClassDiscovery::class);
        $kept = [];
        foreach (['sharedClassMaps', 'sharedAttributeCaches', 'sharedUnloadable'] as $registry) {
            $kept[$registry] = $discovery->getStaticPropertyValue($registry);
        }
        try {
            (new ClassDiscovery())->findClassesWithAttribute(AsApp::class);
            $discovery->setStaticPropertyValue('sharedAttributeCaches', [ProjectRoot::get() => [AsApp::class => ['Semitexa\Os\Application\Service\NotesSkill']]]);
            $tester = new CommandTester(new MakeOsAppCommand());
            $exit = $tester->execute(['--module' => 'Shelf', '--name' => 'notes', '--json' => true, ...$flags]);
        } finally {
            foreach ($kept as $registry => $before) {
                $discovery->setStaticPropertyValue($registry, $before);
            }
        }

        self::assertSame(MakeOsAppCommand::INVALID, $exit);
        $decoded = self::envelope($tester->getDisplay());
        self::assertSame(['rejected', 'invalid_option'], [$decoded['result']['status'], $decoded['result']['errors'][0]['reason']]);
        self::assertStringContainsString('an app named Notes already, Semitexa\Os\Application\Service\NotesSkill', $decoded['result']['errors'][0]['detail']);
        self::assertSame(['.', '..'], scandir($this->tmpRoot . '/src/modules/Shelf'));
    }

    #[Test]
    public function a_title_that_is_not_utf8_is_a_json_refusal(): void
    {
        $tester = new CommandTester(new MakeOsAppCommand());
        $exit = $tester->execute(['--module' => 'Shelf', '--name' => 'Reading', '--title' => "Caf\xE9", '--no-test' => true, '--json' => true]);

        self::assertSame(MakeOsAppCommand::INVALID, $exit);
        $decoded = self::envelope($tester->getDisplay());
        self::assertSame('invalid_option', $decoded['result']['errors'][0]['reason']);
        self::assertStringContainsString('UTF-8', $decoded['result']['errors'][0]['detail']);
    }

    #[Test]
    public function the_replay_of_a_no_test_plan_keeps_no_test(): void
    {
        $tester = new CommandTester(new MakeOsAppCommand());
        $exit = $tester->execute(['--module' => 'Shelf', '--name' => 'Reading', '--no-test' => true, '--json' => true]);

        self::assertSame(0, $exit, $tester->getDisplay());
        $decoded = self::envelope($tester->getDisplay());
        self::assertContains('--no-test', $decoded['next_command'][0]['args']);
        self::assertContains('--write', $decoded['next_command'][0]['args']);
        self::assertCount(11, $decoded['result']['created'], 'the app is planned, its tests are not');
        self::assertSame([], array_values(array_filter($decoded['result']['created'], static fn (string $path): bool => str_contains($path, '/tests/'))));
    }

    #[Test]
    public function a_conflict_s_recovery_command_writes_rather_than_plans(): void
    {
        $tester = new CommandTester(new MakeOsAppCommand());
        $tester->execute(['--module' => 'Shelf', '--name' => 'Reading', '--no-test' => true, '--write' => true, '--json' => true]);
        $exit = $tester->execute(['--module' => 'Shelf', '--name' => 'Reading', '--no-test' => true, '--write' => true, '--json' => true]);

        self::assertNotSame(0, $exit, 'the second write meets the files of the first');
        $decoded = self::envelope($tester->getDisplay());
        self::assertSame('make:os-app', $decoded['next_command'][0]['cmd'] ?? null);
        $args = $decoded['next_command'][0]['args'];
        self::assertContains('--force', $args);
        self::assertContains('--write', $args, 'without --write the command only plans, and nothing is overwritten');
    }

    /**
     * @return array{result: array{status: string, created: list<string>, errors: list<array{reason: string, detail: string}>}, next_command: list<array{cmd: string, args: list<string>}>}
     */
    private static function envelope(string $display): array
    {
        $decoded = json_decode(trim($display), true);
        self::assertIsArray($decoded, 'an answer under --json is JSON: ' . $display);

        /** @var array{result: array{status: string, created: list<string>, errors: list<array{reason: string, detail: string}>}, next_command: list<array{cmd: string, args: list<string>}>} */
        return $decoded;
    }
}
