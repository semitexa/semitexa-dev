<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Receipt;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiVerifyInstallCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** The Claude Code adapter's installer merges into .claude/settings.json and never overwrites it. */
final class AiVerifyInstallCommandTest extends TestCase
{
    private string $root;
    private string|false $cwd;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/verify-install-cmd-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/modules', 0777, true);
        file_put_contents($this->root . '/composer.json', '{}');
        $this->cwd = getcwd();
        chdir($this->root);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        if ($this->cwd !== false) {
            chdir($this->cwd);
        }
        ProjectRoot::reset();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function it_creates_the_settings_with_the_stop_hook_and_a_second_run_changes_nothing(): void
    {
        $tester = new CommandTester(new AiVerifyInstallCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--hook' => 'claude']));
        $settings = $this->settings();
        self::assertSame([['hooks' => [['type' => 'command', 'command' => AiVerifyInstallCommand::CLAUDE_COMMAND, 'timeout' => 30]]]], self::dig($settings, 'hooks', 'Stop'));

        $before = (string) file_get_contents($this->file());
        self::assertSame(Command::SUCCESS, $tester->execute(['--hook' => 'claude', '--json' => true]));
        self::assertStringContainsString('"result": "already"', $tester->getDisplay());
        self::assertSame($before, (string) file_get_contents($this->file()));
    }

    #[Test]
    public function it_keeps_every_existing_key_and_hook_and_empty_objects_stay_objects(): void
    {
        mkdir($this->root . '/.claude');
        file_put_contents($this->file(), (string) json_encode([
            'permissions' => ['allow' => ['Bash(ls)']],
            'env' => new \stdClass(),
            'hooks' => [
                'PreToolUse' => [['matcher' => 'Bash', 'hooks' => [['type' => 'command', 'command' => 'echo pre']]]],
                'Stop' => [['hooks' => [['type' => 'command', 'command' => 'echo theirs']]]],
            ],
        ], JSON_PRETTY_PRINT));

        $tester = new CommandTester(new AiVerifyInstallCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--hook' => 'claude']));

        $raw = (string) file_get_contents($this->file());
        self::assertStringContainsString('"env": {}', $raw, 'an empty object is not rewritten as []');
        $settings = $this->settings();
        self::assertSame(['allow' => ['Bash(ls)']], self::dig($settings, 'permissions'));
        self::assertSame('echo pre', self::dig($settings, 'hooks', 'PreToolUse', 0, 'hooks', 0, 'command'));
        self::assertSame('echo theirs', self::dig($settings, 'hooks', 'Stop', 0, 'hooks', 0, 'command'), 'their Stop hook stays first');
        self::assertSame(AiVerifyInstallCommand::CLAUDE_COMMAND, self::dig($settings, 'hooks', 'Stop', 1, 'hooks', 0, 'command'));
    }

    #[Test]
    public function a_file_it_cannot_read_as_a_json_object_is_refused_untouched(): void
    {
        mkdir($this->root . '/.claude');
        foreach (['{"hooks": ', '["a list"]', '{"hooks": {"Stop": "not a list"}}'] as $bytes) {
            file_put_contents($this->file(), $bytes);
            $tester = new CommandTester(new AiVerifyInstallCommand());
            self::assertSame(Command::FAILURE, $tester->execute(['--hook' => 'claude']), $bytes);
            self::assertStringContainsString('left untouched', $tester->getDisplay());
            self::assertSame($bytes, (string) file_get_contents($this->file()), $bytes);
        }
    }

    #[Test]
    public function a_dry_run_writes_nothing_and_an_unknown_agent_is_refused(): void
    {
        $tester = new CommandTester(new AiVerifyInstallCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--hook' => 'claude', '--dry-run' => true]));
        self::assertStringContainsString('Would add a Stop hook', $tester->getDisplay());
        self::assertFileDoesNotExist($this->file());

        self::assertSame(Command::INVALID, $tester->execute(['--hook' => 'nobody']));
        self::assertStringContainsString('--hook takes one of: claude', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute([]));
    }

    private static function dig(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    private function file(): string
    {
        return $this->root . '/.claude/settings.json';
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        $settings = json_decode((string) file_get_contents($this->file()), true);
        self::assertIsArray($settings);

        /** @var array<string, mixed> */
        return $settings;
    }
}
