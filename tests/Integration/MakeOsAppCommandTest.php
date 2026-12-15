<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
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

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir() . '/semitexa-dev-os-app-' . uniqid();
        mkdir($this->tmpRoot . '/src/modules/Shelf', 0755, true);
        file_put_contents($this->tmpRoot . '/composer.json', '{"name":"temp/project"}');
        $this->originalCwd = getcwd() ?: null;
        chdir($this->tmpRoot);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        if ($this->originalCwd !== null) {
            chdir($this->originalCwd);
        }
        ProjectRoot::reset();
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
