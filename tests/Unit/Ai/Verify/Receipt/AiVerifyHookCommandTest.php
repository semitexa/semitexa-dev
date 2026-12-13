<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Receipt;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiVerifyHookCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyHookGate;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyReceipts;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** The turn-end gate on a real repository: a change no passing run covers refuses "done". */
final class AiVerifyHookCommandTest extends TestCase
{
    private string $root;
    private string|false $cwd;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/verify-hook-cmd-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/modules', 0777, true);
        touch($this->root . '/src/modules/.keep');
        file_put_contents($this->root . '/composer.json', '{}');
        file_put_contents($this->root . '/.gitignore', "var/\n");
        file_put_contents($this->root . '/src/A.php', "<?php\n");
        exec('cd ' . escapeshellarg($this->root) . ' && git init -q && git add -A && git -c user.email=t@t -c user.name=t commit -qm init');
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
    public function a_clean_tree_and_a_tree_a_passing_run_covers_are_verified(): void
    {
        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringStartsWith('verified: No uncommitted change.', $tester->getDisplay());

        file_put_contents($this->root . '/src/A.php', "<?php\n// changed\n");
        $this->receipt('pass', ['src/A.php']);
        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertSame('verified', $data['verdict'] ?? null);
        self::assertSame([], $data['uncovered'] ?? null);
    }

    #[Test]
    public function a_change_after_the_run_a_failed_run_and_an_unchecked_file_are_not_verified(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n// checked\n");
        $this->receipt('pass', ['src/A.php']);
        file_put_contents($this->root . '/src/A.php', "<?php\n// edited after the run\n");
        file_put_contents($this->root . '/src/B.php', "<?php\n");
        $this->receipt('fail', ['src/B.php']);
        file_put_contents($this->root . '/src/C.php', "<?php\n");

        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::FAILURE, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertSame('not_verified', $data['verdict'] ?? null);
        self::assertSame(['src/A.php', 'src/B.php', 'src/C.php'], $data['uncovered'] ?? null);
        self::assertIsString($data['reason'] ?? null);
        self::assertStringContainsString('bin/semitexa ai:verify --files=src/A.php,src/B.php,src/C.php', $data['reason']);
    }

    /** An older pass does not cover a file the newest run on it failed. */
    #[Test]
    public function the_newest_run_on_a_file_decides(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n// same bytes\n");
        $this->receipt('pass', ['src/A.php'], time() - 120);
        $this->receipt('fail', ['src/A.php'], time() - 60);

        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringStartsWith('not_verified:', $tester->getDisplay());
    }

    #[Test]
    public function the_claude_adapter_blocks_three_times_then_releases_with_a_word_to_escalate(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n// unverified\n");
        $event = (string) json_encode(['session_id' => 'sess-1', 'hook_event_name' => 'Stop', 'stop_hook_active' => false]);

        for ($refusal = 1; $refusal <= VerifyHookGate::STRIKES; $refusal++) {
            $tester = new CommandTester(new AiVerifyHookCommand());
            $tester->setInputs([$event]);
            self::assertSame(Command::SUCCESS, $tester->execute(['--agent' => 'claude']), 'a Claude block is exit 0 with JSON');
            $reply = json_decode(trim($tester->getDisplay()), true);
            self::assertIsArray($reply, 'stdout carries the JSON and nothing else');
            self::assertSame('block', $reply['decision'] ?? null);
            self::assertIsString($reply['reason'] ?? null);
            self::assertStringContainsString(sprintf('refusal %d of %d', $refusal, VerifyHookGate::STRIKES), $reply['reason']);
        }

        $tester = new CommandTester(new AiVerifyHookCommand());
        $tester->setInputs([$event]);
        self::assertSame(Command::SUCCESS, $tester->execute(['--agent' => 'claude']));
        $reply = json_decode(trim($tester->getDisplay()), true);
        self::assertIsArray($reply);
        self::assertArrayNotHasKey('decision', $reply, 'the fourth stop goes through');
        self::assertIsString($reply['systemMessage'] ?? null);
        self::assertStringContainsString('Escalate to the operator', $reply['systemMessage']);

        // Released stays released for the same set, so a gate installed twice cannot loop the agent.
        $tester->setInputs([$event]);
        $tester->execute(['--agent' => 'claude']);
        self::assertStringContainsString('systemMessage', $tester->getDisplay());
        self::assertStringNotContainsString('"decision"', $tester->getDisplay());

        // A different set of uncovered changes starts the count over.
        file_put_contents($this->root . '/src/B.php', "<?php\n");
        $tester->setInputs([$event]);
        $tester->execute(['--agent' => 'claude']);
        self::assertStringContainsString('refusal 1 of', $tester->getDisplay());
    }

    /** A counter that cannot be written is no cap: the stop goes through instead of refusing forever. */
    #[Test]
    public function an_unwritable_counter_releases_the_stop(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n// unverified\n");
        mkdir($this->root . '/var/run', 0777, true);
        file_put_contents($this->root . '/' . VerifyHookGate::DIR, 'a file where the counter directory goes');

        $tester = new CommandTester(new AiVerifyHookCommand());
        $tester->setInputs([(string) json_encode(['session_id' => 'sess-4'])]);
        self::assertSame(Command::SUCCESS, $tester->execute(['--agent' => 'claude']));
        $reply = json_decode(trim($tester->getDisplay()), true);
        self::assertIsArray($reply);
        self::assertArrayNotHasKey('decision', $reply);
        self::assertIsString($reply['systemMessage'] ?? null);
        self::assertStringContainsString('Could not record the refusal', $reply['systemMessage']);
    }

    /** A file no check reads (no target at all) cannot ever pass; refusing it would be a refusal nothing satisfies. */
    #[Test]
    public function a_run_with_no_check_for_the_file_covers_it_but_an_unfinished_check_does_not(): void
    {
        file_put_contents($this->root . '/README.md', "# changed\n");
        $this->receipt('incomplete', ['README.md']);
        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        file_put_contents($this->root . '/src/A.php', "<?php\n// half checked\n");
        $this->receipt('incomplete', ['src/A.php'], null, [['id' => 'phpunit', 'status' => 'incomplete']]);
        self::assertSame(Command::FAILURE, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertSame(['src/A.php'], $data['uncovered'] ?? null);
    }

    #[Test]
    public function more_changes_than_it_lists_suggest_the_dirty_run(): void
    {
        for ($i = 0; $i < 12; $i++) {
            file_put_contents($this->root . "/src/F{$i}.php", "<?php\n");
        }
        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('(and 2 more)', $tester->getDisplay());
        self::assertStringContainsString('Run bin/semitexa ai:verify --dirty', $tester->getDisplay());
    }

    /** Two runs in the same second: the one that does not hold decides. */
    #[Test]
    public function of_two_runs_in_one_second_the_failing_one_decides(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n// same bytes\n");
        $at = time();
        foreach (['fail', 'pass'] as $verdict) {
            (new VerifyReceipts($this->root))->attach(['generated_at' => gmdate(DATE_ATOM, $at), 'verdict' => $verdict, 'results' => [], 'changed_files' => [['path' => 'src/A.php']]], []);
        }
        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::FAILURE, $tester->execute([]));
    }

    #[Test]
    public function the_claude_adapter_says_nothing_on_a_verified_tree_and_lets_an_aborted_turn_stop(): void
    {
        $tester = new CommandTester(new AiVerifyHookCommand());
        $tester->setInputs([(string) json_encode(['session_id' => 'sess-2'])]);
        self::assertSame(Command::SUCCESS, $tester->execute(['--agent' => 'claude']));
        self::assertSame('', $tester->getDisplay());

        file_put_contents($this->root . '/src/A.php', "<?php\n// unverified\n");
        $tester->setInputs([(string) json_encode(['conversation_id' => 'c-1', 'status' => 'aborted'])]);
        self::assertSame(Command::SUCCESS, $tester->execute(['--agent' => 'claude']));
        self::assertSame('', $tester->getDisplay(), 'an aborted turn is no claim of done');
    }

    /** A gate that cannot answer lets the stop through and says why. */
    #[Test]
    public function it_fails_open_when_git_cannot_answer(): void
    {
        // A worktree pointer to nowhere: the scan's git status fails and throws.
        exec('rm -rf ' . escapeshellarg($this->root . '/.git'));
        file_put_contents($this->root . '/.git', "gitdir: /nonexistent/semitexa-hook-test\n");

        $tester = new CommandTester(new AiVerifyHookCommand());
        $tester->setInputs([(string) json_encode(['session_id' => 'sess-3'])]);
        self::assertSame(Command::SUCCESS, $tester->execute(['--agent' => 'claude']));
        self::assertStringNotContainsString('"decision"', $tester->getDisplay());
        self::assertStringContainsString('fail open', $tester->getDisplay());

        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data, 'under --json the reason rides in the envelope, stdout stays JSON');
        self::assertSame('error', $data['verdict'] ?? null);
    }

    /** No repository is no answer: an empty change list there would read as "nothing to verify". */
    #[Test]
    public function a_project_without_git_is_an_error_not_a_verified_tree(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n// unverified\n");
        exec('rm -rf ' . escapeshellarg($this->root . '/.git'));

        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertSame('error', $data['verdict'] ?? null);
        self::assertIsString($data['reason'] ?? null);
        self::assertStringContainsString('no git repository', $data['reason']);
    }

    #[Test]
    public function an_unknown_agent_is_refused(): void
    {
        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::FAILURE, $tester->execute(['--agent' => 'nobody'], ['capture_stderr_separately' => true]), 'exit 1, never 2: a hook runner reads 2 as a block');
        self::assertSame('', $tester->getDisplay(), 'nothing on stdout, which a hook runner reads as its reply');
        self::assertStringContainsString('--agent takes one of: claude', $tester->getErrorOutput());
    }

    /**
     * @param list<string>               $paths
     * @param list<array<string, mixed>> $results
     */
    private function receipt(string $verdict, array $paths, ?int $at = null, array $results = []): void
    {
        (new VerifyReceipts($this->root))->attach([
            'generated_at'  => gmdate(DATE_ATOM, $at ?? time()),
            'verdict'       => $verdict,
            'results'       => $results,
            'changed_files' => array_map(static fn (string $p): array => ['path' => $p], $paths),
        ], []);
    }
}
