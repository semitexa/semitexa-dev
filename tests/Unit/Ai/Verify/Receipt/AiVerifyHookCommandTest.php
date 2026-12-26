<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Receipt;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiVerifyHookCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyHookGate;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyReceipts;
use Semitexa\Dev\Tests\Unit\Presence\OutsideTheCallersSession;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** The turn-end gate on a real repository: a change no passing run covers refuses "done". */
final class AiVerifyHookCommandTest extends TestCase
{
    use OutsideTheCallersSession;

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

    /**
     * A file no check reads cannot ever pass; refusing it would be a refusal nothing satisfies.
     * The receipt has the production shape: the project guards ran and skipped, and the
     * coverage gap made the run incomplete.
     */
    #[Test]
    public function a_run_no_check_could_read_covers_it_but_an_unfinished_check_does_not(): void
    {
        $guards = [['id' => 'skill_copies:project', 'status' => 'skipped'], ['id' => 'phpstan_copies:project', 'status' => 'skipped']];
        file_put_contents($this->root . '/composer.lock', "{}\n");
        $this->receipt('incomplete', ['composer.lock'], null, $guards);
        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        file_put_contents($this->root . '/src/A.php', "<?php\n// half checked\n");
        $this->receipt('incomplete', ['src/A.php'], null, [...$guards, ['id' => 'phpunit', 'status' => 'incomplete']]);
        self::assertSame(Command::FAILURE, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertSame(['src/A.php'], $data['uncovered'] ?? null);
    }

    /** "Every uncommitted change is covered" was all it said, also of a file nobody had read (review, dev#398). */
    #[Test]
    public function a_file_no_check_read_holds_nobody_up_and_is_named(): void
    {
        $said = static function (): array {
            $tester = new CommandTester(new AiVerifyHookCommand());
            $tester->execute(['--json' => true]);
            $data = json_decode($tester->getDisplay(), true);
            self::assertIsArray($data);

            return [$data['verdict'] ?? null, $data['uncovered'] ?? null, $data['unread'] ?? null, $data['reason'] ?? null];
        };
        file_put_contents($this->root . '/src/A.php', "<?php\n// checked\n");
        file_put_contents($this->root . '/README.md', "# A\n");
        $this->receipt('pass', ['src/A.php', 'README.md'], time() - 120, [], ['README.md']);
        self::assertSame(['verified', [], ['README.md'], 'A passing ai:verify run covers every uncommitted change, but no check read README.md: do not call that checked.'], $said());

        // The newest word on the file decides, and of two runs in one second a reading one is enough, whichever is looked at first.
        foreach ([['1', '2'], ['2', '1']] as $later => [$unread, $read]) {
            $at = time() - 60 + $later;
            $dir = $this->root . '/' . VerifyReceipts::DIR;
            rename($this->receipt('pass', ['README.md'], $at, [], ['README.md']), "{$dir}/rcpt-{$later}-{$unread}.json");
            rename($this->receipt('pass', ['README.md'], $at), "{$dir}/rcpt-{$later}-{$read}.json");
            self::assertSame(['verified', [], [], 'A passing ai:verify run covers every uncommitted change.'], $said());
        }

        // One from before the list was kept does not know, and does not speak for the run beside it that does; alone it is taken as before.
        $at = time() - 30;
        $before = $this->receipt('pass', ['README.md'], $at);
        $receipt = json_decode((string) file_get_contents($before), true);
        self::assertIsArray($receipt);
        unset($receipt['read_by_no_check'], $receipt['digest']);
        $receipt['digest'] = (new \ReflectionMethod(VerifyReceipts::class, 'digest'))->invoke(null, $receipt);
        file_put_contents($before, (string) json_encode($receipt));
        self::assertSame(['verified', [], []], array_slice($said(), 0, 3));
        $this->receipt('pass', ['README.md'], $at, [], ['README.md']);
        self::assertSame(['verified', [], ['README.md']], array_slice($said(), 0, 3));

        $this->receipt('pass', ['README.md'], null, [], ['README.md']);
        file_put_contents($this->root . '/src/A.php', "<?php\n// edited after the run\n");
        self::assertSame(['not_verified', ['src/A.php'], ['README.md']], array_slice($said(), 0, 3));
    }

    /** The gate knew it and the hook that is installed kept silent (review, dev#422). */
    #[Test]
    public function the_claude_adapter_lets_the_turn_end_and_says_what_no_check_read(): void
    {
        $reply = static function (): string {
            $tester = new CommandTester(new AiVerifyHookCommand());
            $tester->setInputs([(string) json_encode(['session_id' => 'sess-6'])]);
            self::assertSame(Command::SUCCESS, $tester->execute(['--agent' => 'claude']));

            return $tester->getDisplay();
        };
        file_put_contents($this->root . '/src/A.php', "<?php\n// checked\n");
        file_put_contents($this->root . '/README.md', "# A\n");
        $this->receipt('pass', ['src/A.php', 'README.md'], time() - 60, [], ['README.md']);
        self::assertSame(['systemMessage' => 'A passing ai:verify run covers every uncommitted change, but no check read README.md: do not call that checked.'], json_decode($reply(), true));

        // Read by a later run, there is nothing to say.
        $this->receipt('pass', ['src/A.php', 'README.md']);
        self::assertSame('', $reply());
    }

    /**
     * A newer receipt that cannot be read, or was edited, may be the newest word on a path:
     * the gate cannot let an older pass decide, so it fails open saying which receipt.
     */
    #[Test]
    public function an_unreadable_or_edited_receipt_stops_the_answer_instead_of_an_older_pass_deciding(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n// passed once\n");
        $this->receipt('pass', ['src/A.php'], time() - 60);
        $dir = $this->root . '/' . VerifyReceipts::DIR;

        foreach (['truncated' => '{"tree": {"src/A.php"', 'edited' => null] as $case => $bytes) {
            $newer = $dir . '/rcpt-29991231-235959-' . $case . '.json';
            if ($bytes === null) {
                // A failing run, then its time moved back: the digest no longer matches.
                $this->receipt('fail', ['src/A.php']);
                $files = glob($dir . '/rcpt-*.json') ?: [];
                rsort($files);
                $receipt = json_decode((string) file_get_contents($files[0]), true);
                self::assertIsArray($receipt);
                $receipt['generated_at'] = '2000-01-01T00:00:00+00:00';
                unlink($files[0]);
                $bytes = (string) json_encode($receipt);
            }
            file_put_contents($newer, $bytes);

            $tester = new CommandTester(new AiVerifyHookCommand());
            self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]), $case);
            $data = json_decode($tester->getDisplay(), true);
            self::assertIsArray($data, $case);
            self::assertSame('error', $data['verdict'] ?? null, $case . ': never verified by the older pass');
            self::assertIsString($data['reason'] ?? null);
            self::assertStringContainsString(basename($newer), $data['reason'], $case);
            unlink($newer);
        }
    }

    /** --files splits on commas and trims: a path it cannot carry gets --dirty. */
    #[Test]
    public function a_path_with_a_comma_suggests_the_dirty_run(): void
    {
        file_put_contents($this->root . '/src/A,B.php', "<?php\n");
        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Run bin/semitexa ai:verify --dirty', $tester->getDisplay());
    }

    /** A producer that writes the event and keeps the pipe open must not hold the gate. */
    #[Test]
    public function the_event_read_stops_at_the_first_complete_json_on_an_open_pipe(): void
    {
        $process = proc_open(['sh', '-c', 'printf \'{"session_id":"s"}\'; sleep 10'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $read = new \ReflectionMethod(AiVerifyHookCommand::class, 'readWithin');
            $started = microtime(true);
            self::assertSame('{"session_id":"s"}', $read->invoke(null, $pipes[1], 5));
            self::assertLessThan(3.0, microtime(true) - $started);
        } finally {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    /** Same second, both pass: the one that saw the file change while it ran still decides. */
    #[Test]
    public function of_two_passing_runs_in_one_second_one_that_saw_the_file_change_decides(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n// same bytes\n");
        $at = time();
        $receipts = new VerifyReceipts($this->root);
        $receipts->attach(['generated_at' => gmdate(DATE_ATOM, $at), 'verdict' => 'pass', 'results' => [], 'changed_files' => [['path' => 'src/A.php']]], []);
        // treeBefore differs from now: the receipt records the file as changed during its run.
        $receipts->attach(['generated_at' => gmdate(DATE_ATOM, $at), 'verdict' => 'pass', 'results' => [], 'changed_files' => [['path' => 'src/A.php']]], [], ['src/A.php' => str_repeat('0', 64)]);

        $tester = new CommandTester(new AiVerifyHookCommand());
        self::assertSame(Command::FAILURE, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertSame(['src/A.php'], $data['uncovered'] ?? null);
    }

    /** A filename that is not UTF-8 must not empty the reply: the block decision survives. */
    #[Test]
    public function a_non_utf8_filename_keeps_the_block_reply(): void
    {
        file_put_contents($this->root . "/src/A\xff.php", "<?php\n");
        $tester = new CommandTester(new AiVerifyHookCommand());
        $tester->setInputs([(string) json_encode(['session_id' => 'sess-5'])]);
        self::assertSame(Command::SUCCESS, $tester->execute(['--agent' => 'claude']));
        $reply = json_decode(trim($tester->getDisplay()), true);
        self::assertIsArray($reply, 'stdout is JSON, not a bare newline');
        self::assertSame('block', $reply['decision'] ?? null);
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
     * @param list<string>               $unread  of the paths, the ones no check read
     * @return string where it is
     */
    private function receipt(string $verdict, array $paths, ?int $at = null, array $results = [], array $unread = []): string
    {
        $receipt = (new VerifyReceipts($this->root))->attach([
            'generated_at'  => gmdate(DATE_ATOM, $at ?? time()),
            'verdict'       => $verdict,
            'results'       => $results,
            'changed_files' => array_map(static fn (string $p): array => ['path' => $p], $paths),
            'unchecked_files' => array_map(static fn (string $p): array => ['path' => $p, 'kind' => 'non_php'], $unread),
        ], [])['receipt'] ?? null;
        self::assertIsArray($receipt);
        self::assertIsString($receipt['path'] ?? null);

        return $this->root . '/' . $receipt['path'];
    }
}
