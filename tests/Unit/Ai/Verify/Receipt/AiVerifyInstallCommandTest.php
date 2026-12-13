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

    /** What ProjectRoot held before this test: put back as it was. */
    private ?string $rootBefore = null;

    protected function setUp(): void
    {
        $before = (new \ReflectionProperty(ProjectRoot::class, 'root'))->getValue();
        $this->rootBefore = is_string($before) ? $before : null;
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
        (new \ReflectionProperty(ProjectRoot::class, 'root'))->setValue(null, $this->rootBefore);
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
        foreach (['{"hooks": ', '["a list"]', '{"hooks": {"Stop": "not a list"}}', '{"hooks": null}', '{"hooks": {"Stop": null}}'] as $bytes) {
            file_put_contents($this->file(), $bytes);
            $tester = new CommandTester(new AiVerifyInstallCommand());
            self::assertSame(Command::FAILURE, $tester->execute(['--hook' => 'claude']), $bytes);
            self::assertStringContainsString('left untouched', $tester->getDisplay());
            self::assertSame($bytes, (string) file_get_contents($this->file()), $bytes);
        }
    }

    /** A file it cannot read would read as "no settings"; the write would then replace them all. */
    #[Test]
    public function an_unreadable_settings_file_is_refused_untouched(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // root reads a mode-0200 file anyway; a directory in its place is unreadable as a file for everyone.
            mkdir($this->file(), 0777, true);
            $tester = new CommandTester(new AiVerifyInstallCommand());
            self::assertSame(Command::FAILURE, $tester->execute(['--hook' => 'claude']));
            self::assertStringContainsString('left', $tester->getDisplay());
            self::assertDirectoryExists($this->file());

            return;
        }
        mkdir($this->root . '/.claude');
        file_put_contents($this->file(), '{"permissions": {"allow": ["Bash(ls)"]}}');
        chmod($this->file(), 0200);
        try {
            $tester = new CommandTester(new AiVerifyInstallCommand());
            self::assertSame(Command::FAILURE, $tester->execute(['--hook' => 'claude']));
            self::assertStringContainsString('Could not read', $tester->getDisplay());
        } finally {
            chmod($this->file(), 0600);
        }
        self::assertSame('{"permissions": {"allow": ["Bash(ls)"]}}', (string) file_get_contents($this->file()));
    }

    /** A Stop command that only names the gate is not the gate: the adapter is still added. */
    #[Test]
    public function a_command_that_only_mentions_the_gate_does_not_count_as_installed(): void
    {
        mkdir($this->root . '/.claude');
        foreach (['echo ai:verify:hook', 'echo bin/semitexa ai:verify:hook --agent=claude', 'bin/semitexa ai:verify:hook --agent=claude-not', 'bin/semitexa ai:verify:hook # --agent=claude', 'bin/semitexa ai:verify:hook --agent=claude ; exit 0', 'bin/semitexa ai:verify:hook --agent=claude || true'] as $command) {
            file_put_contents($this->file(), (string) json_encode(['hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'command' => $command]]]]]]));

            $tester = new CommandTester(new AiVerifyInstallCommand());
            self::assertSame(Command::SUCCESS, $tester->execute(['--hook' => 'claude', '--json' => true]), $command);
            self::assertStringContainsString('"result": "installed"', $tester->getDisplay(), $command);
            self::assertSame(AiVerifyInstallCommand::CLAUDE_COMMAND, self::dig($this->settings(), 'hooks', 'Stop', 1, 'hooks', 0, 'command'), $command);
        }
        // The canonical command, and the same with a plain relative path, do count.
        foreach ([AiVerifyInstallCommand::CLAUDE_COMMAND, 'bin/semitexa ai:verify:hook --agent=claude'] as $command) {
            file_put_contents($this->file(), (string) json_encode(['hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'command' => $command]]]]]]));
            $tester = new CommandTester(new AiVerifyInstallCommand());
            $tester->execute(['--hook' => 'claude', '--json' => true]);
            self::assertStringContainsString('"result": "already"', $tester->getDisplay(), $command);
        }
    }

    /** A symlinked settings file is refused untouched: replacing it would cut the link to the shared target. */
    #[Test]
    public function a_symlinked_settings_file_is_refused_untouched(): void
    {
        mkdir($this->root . '/.claude');
        file_put_contents($this->root . '/shared.json', '{"keep":true}');
        symlink($this->root . '/shared.json', $this->file());

        $tester = new CommandTester(new AiVerifyInstallCommand());
        self::assertSame(Command::FAILURE, $tester->execute(['--hook' => 'claude', '--json' => true]));
        self::assertStringContainsString('"result": "refused"', $tester->getDisplay());
        self::assertTrue(is_link($this->file()));
        self::assertSame('{"keep":true}', file_get_contents($this->root . '/shared.json'));
    }

    /** The replaced file keeps its mode; a 0600 settings file never becomes readable by others. */
    #[Test]
    public function the_settings_file_keeps_its_mode(): void
    {
        mkdir($this->root . '/.claude');
        file_put_contents($this->file(), '{}');
        chmod($this->file(), 0600);

        $tester = new CommandTester(new AiVerifyInstallCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--hook' => 'claude']));
        clearstatcache();
        self::assertSame(0600, fileperms($this->file()) & 0777);
        $left = glob($this->root . '/.claude/.settings.*');
        self::assertNotFalse($left);
        self::assertSame([], $left, 'no temporary file is left behind');
    }

    #[Test]
    public function an_unknown_agent_under_json_is_a_json_refusal(): void
    {
        $tester = new CommandTester(new AiVerifyInstallCommand());
        self::assertSame(Command::INVALID, $tester->execute(['--hook' => 'nobody', '--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertSame('refused', $data['result'] ?? null);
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
