<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Receipt;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiVerifyReceiptCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyReceipts;
use Semitexa\Dev\Tests\Unit\Presence\OutsideTheCallersSession;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** --unread on a project with a known green and a known red run (review of dev#130: an empty list proved nothing). */
final class AiVerifyReceiptCommandTest extends TestCase
{
    use OutsideTheCallersSession;

    private string $root;
    private string|false $cwd;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/verify-receipt-cmd-' . bin2hex(random_bytes(4));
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
    public function unread_lists_red_runs_before_green_ones_and_refuses_a_bad_window(): void
    {
        $receipts = new VerifyReceipts($this->root);
        $green = $receipts->attach(['generated_at' => gmdate(DATE_ATOM), 'verdict' => 'pass', 'results' => [], 'changed_files' => []], []);
        $red = $receipts->attach(['generated_at' => gmdate(DATE_ATOM, time() - 60), 'verdict' => 'fail', 'results' => [], 'changed_files' => []], []);

        $tester = new CommandTester(new AiVerifyReceiptCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--unread' => true, '--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertIsArray($data['unread'] ?? null);
        $id = static function (array $envelope): string {
            $meta = $envelope['receipt'] ?? null;

            return is_array($meta) && is_string($meta['id'] ?? null) ? $meta['id'] : '';
        };
        $listed = [];
        foreach ($data['unread'] as $run) {
            $listed[] = is_array($run) ? [$run['id'] ?? null, $run['verdict'] ?? null] : null;
        }
        self::assertSame([[$id($red), 'fail'], [$id($green), 'pass']], $listed);
        self::assertSame(1, $data['failed'] ?? null);

        self::assertSame(Command::INVALID, $tester->execute(['--unread' => true, '--hours' => 'a day']));
        self::assertStringContainsString('--hours takes a whole number', $tester->getDisplay());
    }

    /** A pass took a file no check had read under its word, and nobody who asked was told (review, dev#398). */
    #[Test]
    public function the_files_no_check_read_are_named_and_left_out_of_the_claim(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n");
        file_put_contents($this->root . '/README.md', "# A\n");
        file_put_contents($this->root . '/.gitignore', "var/\n");
        exec('cd ' . escapeshellarg($this->root) . ' && git init -q && git add -A && git -c user.email=t@t -c user.name=t -c commit.gpgsign=false commit -qm init');
        $files = [['path' => 'src/A.php'], ['path' => 'README.md']];
        (new VerifyReceipts($this->root))->attach(['generated_at' => gmdate(DATE_ATOM), 'verdict' => 'pass', 'results' => [], 'changed_files' => $files, 'unchecked_files' => [['path' => 'README.md', 'kind' => 'non_php']]], []);

        $tester = new CommandTester(new AiVerifyReceiptCommand());
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        $said = $tester->getDisplay();
        self::assertStringContainsString("  unread:  no check read 1 of them: README.md\n", $said);
        self::assertStringEndsWith("The claim holds for the 1 file(s) the run checked, not for the 1 no check read.\n", $said);

        file_put_contents($this->root . '/src/B.php', "<?php\n");
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        self::assertStringEndsWith("The claim holds for the 1 file(s) the run checked, not for the 1 no check read or the change(s) beside them.\n", $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['--commit' => 'HEAD', '--json' => true]), 'two files were committed that no run was told of');
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertSame(['README.md'], $data['read_by_no_check'] ?? null);
        self::assertIsArray($data['commit'] ?? null);
        self::assertSame([['.gitignore', 'composer.json'], [], ['README.md']], [$data['commit']['unchecked'] ?? null, $data['commit']['differs'] ?? null, $data['commit']['unread'] ?? null]);
    }

    /** "Re-run ai:verify" was the advice also where a second run could say no more than the first (review, dev#422). */
    #[Test]
    public function a_run_over_files_no_check_reads_is_not_sent_to_run_again(): void
    {
        file_put_contents($this->root . '/README.md', "# A\n");
        $run = function (string $verdict, string $target, bool $unread): string {
            $receipt = (new VerifyReceipts($this->root))->attach(['generated_at' => gmdate(DATE_ATOM), 'verdict' => $verdict, 'results' => [['id' => 'skill_copies:project', 'status' => $target]], 'changed_files' => [['path' => 'README.md']], 'unchecked_files' => $unread ? [['path' => 'README.md', 'kind' => 'non_php']] : []], [])['receipt'] ?? null;
            self::assertIsArray($receipt);
            self::assertIsString($receipt['id'] ?? null);

            return $receipt['id'];
        };
        $said = static function (string $id): string {
            $tester = new CommandTester(new AiVerifyReceiptCommand());
            self::assertSame(Command::FAILURE, $tester->execute(['id' => $id]));
            $lines = explode("\n", trim($tester->getDisplay()));

            return (string) end($lines);
        };
        $again = 'The claim does not hold for the tree in front of you: re-run ai:verify.';
        $unread = $run('incomplete', 'skipped', true);
        self::assertSame('There is no claim to hold: no check reads any of these files, and ai:verify would say the same again.', $said($unread));
        self::assertSame($again, $said($run('incomplete', 'incomplete', true)), 'a check that did not finish may say more');
        self::assertSame($again, $said($run('skipped', 'skipped', false)), 'no file is named as unread');
        file_put_contents($this->root . '/README.md', "# B\n");
        self::assertSame($again, $said($unread), 'the file is another one now');
    }

    /** An empty --commit checked nothing and still let the claim hold. */
    #[Test]
    public function an_empty_commit_revision_is_refused(): void
    {
        (new VerifyReceipts($this->root))->attach(['generated_at' => gmdate(DATE_ATOM), 'verdict' => 'pass', 'results' => [], 'changed_files' => []], []);

        foreach (['', '  '] as $revision) {
            $tester = new CommandTester(new AiVerifyReceiptCommand());
            self::assertSame(Command::INVALID, $tester->execute(['--commit' => $revision]), var_export($revision, true));
            self::assertStringContainsString('--commit takes a revision', $tester->getDisplay());
        }
        self::assertCount(1, (new VerifyReceipts($this->root))->unread(), 'a refused run leaves the receipt unread');
    }
}
