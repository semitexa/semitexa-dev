<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Receipt;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\RecordingProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentRegistry;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyReceipts;

/**
 * "All tests pass" names a receipt; the receipt says what ran, against which
 * files, with which verdict, and whether any of that changed since.
 */
final class VerifyReceiptsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/verify-receipts-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src', 0777, true);
        file_put_contents($this->root . '/src/Price.php', "<?php // v1\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_a_run_told_its_trace_names_it_over_the_claimed_task_and_the_environment(): void
    {
        $previous = getenv('SEMITEXA_AI_TRACE_ID');
        putenv('SEMITEXA_AI_TRACE_ID=tk-env');
        try {
            $envelope = (new VerifyReceipts($this->root))->attach($this->envelope('pass'), [], null, 'tk-told');
        } finally {
            putenv($previous === false ? 'SEMITEXA_AI_TRACE_ID' : 'SEMITEXA_AI_TRACE_ID=' . $previous);
        }

        $receipt = json_decode((string) file_get_contents($this->root . '/' . $envelope['receipt']['path']), true);
        self::assertSame('tk-told', $receipt['run_by']['trace']);
    }

    public function test_a_run_with_no_trace_names_the_task_this_session_holds(): void
    {
        $previous = getenv(AgentRegistry::ENV);
        $registry = new AgentRegistry($this->root, $this->root . '/agents');
        $session = $registry->join('claude', 'Prove that a receipt names the task this session holds');
        $registry->recordTask($session, 'tk-held');
        putenv(AgentRegistry::ENV . '=' . $session->id);
        try {
            $found = (new \ReflectionMethod(VerifyReceipts::class, 'holderIn'))->invoke(new VerifyReceipts($this->root), $registry);
        } finally {
            putenv($previous === false ? AgentRegistry::ENV : AgentRegistry::ENV . '=' . $previous);
        }

        self::assertSame('tk-held', $found);
    }

    /** With its hash alone, a type error read as a flake (2026-12-21). A message may quote a secret: none is kept. */
    public function test_it_names_where_phpstan_failed_and_keeps_no_message(): void
    {
        $envelope = [
            'results' => [
                ['id' => 'phpstan_di:1-files', 'type' => 'phpstan_di', 'status' => 'fail', 'exit_code' => 1, 'signal' => "phpstan_types: 'secret-token' given"],
                ['id' => 'phpunit:LoginTest', 'type' => 'phpunit', 'status' => 'fail', 'exit_code' => 1, 'signal' => "expected 'secret-token'"],
            ],
            'violations' => [
                ['check' => 'phpstan_types', 'path' => 'src/A.php', 'line' => 3, 'identifier' => 'argument.type', 'message' => "'secret-token' given"],
                ['check' => 'phpunit', 'path' => 'tests/LoginTest.php', 'line' => 9, 'identifier' => 'phpunit', 'message' => "expected 'secret-token'"],
            ],
        ] + $this->envelope('fail');

        $json = (string) file_get_contents($this->root . '/' . (new VerifyReceipts($this->root))->attach($envelope, [])['receipt']['path']);

        self::assertSame(['src/A.php:3 argument.type'], json_decode($json, true)['phpstan']);
        self::assertStringNotContainsString('secret-token', $json);
    }

    /** Review, dev#400: a failed run whose argv is not UTF-8 went unrecorded, and an older pass kept its word. */
    public function test_a_run_with_bytes_json_cannot_carry_is_still_recorded(): void
    {
        $receipts = new VerifyReceipts($this->root);
        $receipts->attach($this->envelope('pass'), []);
        $path = $this->envelope('pass')['changed_files'][0]['path'];
        self::assertSame([], $receipts->uncovered([$path]), 'the pass covers it');

        $envelope = $receipts->attach($this->envelope('fail'), [['argv' => ["branch.caf\xE9.merge"]]]);

        $receipt = json_decode((string) file_get_contents($this->root . '/' . $envelope['receipt']['path']), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(["branch.caf\u{FFFD}.merge"], $receipt['processes'][0]['argv']);
        self::assertSame([$path], $receipts->uncovered([$path]), 'the failure is the last word');
        self::assertCount(2, glob($this->root . '/' . VerifyReceipts::DIR . '/*') ?: [], 'no half-written file is left');
    }

    /** Review, dev#400: the replaced name of a file that was checked is the name of one that was not. */
    public function test_a_file_whose_name_is_not_utf8_covers_no_other(): void
    {
        foreach (["src/A\xFF.php", "src/A\u{FFFD}.php", 'src/B.php'] as $path) {
            file_put_contents($this->root . '/' . $path, "<?php // same\n");
        }
        $receipts = new VerifyReceipts($this->root);
        $receipts->attach(['changed_files' => [['path' => "src/A\xFF.php"], ['path' => 'src/B.php']]] + $this->envelope('pass'), []);

        self::assertSame(["src/A\u{FFFD}.php"], $receipts->uncovered(["src/A\u{FFFD}.php", 'src/B.php']));
    }

    /** Review, dev#400: both names were checked, one key was written, and it kept the hash of one. */
    public function test_two_files_written_under_one_name_are_both_uncovered(): void
    {
        foreach (["src/A\x80.php", "src/A\u{FFFD}.php", 'src/B.php'] as $path) {
            file_put_contents($this->root . '/' . $path, "<?php // same\n");
        }
        $receipts = new VerifyReceipts($this->root);
        $receipts->attach(['changed_files' => [['path' => "src/A\x80.php"], ['path' => "src/A\u{FFFD}.php"], ['path' => 'src/B.php']]] + $this->envelope('pass'), []);

        self::assertSame(["src/A\u{FFFD}.php"], $receipts->uncovered(["src/A\u{FFFD}.php", 'src/B.php']));
    }

    /** Review, dev#400: receipts are other runs' evidence, and a run that cannot be recorded removes none. */
    // verify:accept-test-change replaces test_a_failed_run_that_cannot_be_recorded_takes_the_older_pass_away: removing receipts lost failures and other tasks' proof
    public function test_a_run_that_cannot_be_recorded_leaves_the_other_receipts(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php\n");
        $receipts = new VerifyReceipts($this->root);
        $kept = $receipts->attach(['changed_files' => [['path' => 'src/A.php']]] + $this->envelope('fail'), [])['receipt'];
        self::assertIsArray($kept);

        $fail = ['changed_files' => [['path' => 'src/A.php']], 'generated_at' => NAN] + $this->envelope('fail');
        self::assertSame(array_keys($fail), array_keys($receipts->attach($fail, [])), 'no receipt was written');
        self::assertSame([$this->root . '/' . $kept['path']], glob($this->root . '/' . VerifyReceipts::DIR . '/*'));
        self::assertSame(['src/A.php'], $receipts->uncovered(['src/A.php']));
    }

    public function test_an_empty_trace_is_no_trace(): void
    {
        $previous = getenv('SEMITEXA_AI_TRACE_ID');
        putenv('SEMITEXA_AI_TRACE_ID=tk-env');
        try {
            $envelope = (new VerifyReceipts($this->root))->attach($this->envelope('pass'), [], null, '');
        } finally {
            putenv($previous === false ? 'SEMITEXA_AI_TRACE_ID' : 'SEMITEXA_AI_TRACE_ID=' . $previous);
        }

        $receipt = json_decode((string) file_get_contents($this->root . '/' . $envelope['receipt']['path']), true);
        self::assertSame('tk-env', $receipt['run_by']['trace']);
    }

    /** @return array<string, mixed> */
    private function envelope(string $verdict): array
    {
        return [
            'generated_at'  => '2026-10-04T10:00:00+00:00',
            'verdict'       => $verdict,
            'changed_files' => [['path' => 'src/Price.php'], ['path' => 'src/Gone.php']],
            'results'       => [['id' => 'phpunit:PriceTest', 'type' => 'phpunit', 'status' => $verdict, 'exit_code' => 0, 'signal' => 'OK']],
        ];
    }

    #[Test]
    public function a_pass_on_an_unchanged_tree_holds_and_names_what_ran(): void
    {
        $recorder = new RecordingProcessRunner(new class implements ProcessRunner {
            public function run(array $command, string $cwd): array
            {
                return ['exit' => 0, 'output' => 'OK (3 tests)'];
            }
        });
        $recorder->run(['vendor/bin/phpunit', 'tests/PriceTest.php'], '/w');

        $receipts = new VerifyReceipts($this->root);
        $id = self::receiptId($receipts->attach($this->envelope('pass'), $recorder->calls()));
        $check = $receipts->check($id);
        $receipt = $check['receipt'];
        self::assertIsArray($receipt);
        self::assertIsArray($receipt['processes']);
        self::assertIsArray($receipt['processes'][0]);

        self::assertSame([true, true, 'pass', []], [$check['found'], $check['intact'], $check['verdict'], $check['changed_since']]);
        self::assertSame(['src/Gone.php' => null, 'src/Price.php' => hash('sha256', "<?php // v1\n")], $receipt['tree']);
        self::assertSame(
            ['argv' => ['vendor/bin/phpunit', 'tests/PriceTest.php'], 'cwd' => '/w', 'exit' => 0, 'output_sha256' => hash('sha256', 'OK (3 tests)'), 'output_bytes' => 12],
            array_diff_key($receipt['processes'][0], ['ms' => true]),
        );
        self::assertSame($id, $receipts->check(null)['id'], 'no id means the latest run');
    }

    #[Test]
    public function an_edited_file_or_an_edited_receipt_is_reported(): void
    {
        $receipts = new VerifyReceipts($this->root);
        $id = self::receiptId($receipts->attach($this->envelope('pass'), []));

        file_put_contents($this->root . '/src/Price.php', "<?php // v2\n");
        self::assertSame(['src/Price.php'], $receipts->check($id)['changed_since']);

        $file = $this->root . '/' . VerifyReceipts::DIR . '/' . $id . '.json';
        file_put_contents($file, str_replace('"verdict": "pass"', '"verdict": "pass" ', (string) file_get_contents($file)));
        self::assertTrue($receipts->check($id)['intact'], 'whitespace is not content');
        file_put_contents($file, str_replace('"status": "pass"', '"status": "fail"', (string) file_get_contents($file)));
        self::assertFalse($receipts->check($id)['intact']);
    }

    #[Test]
    public function a_file_edited_while_the_targets_ran_keeps_the_receipt_from_holding(): void
    {
        // Review of dev#130: hashing at attach() vouched for bytes no target checked.
        $receipts = new VerifyReceipts($this->root);
        $before = $receipts->fingerprintOf(['src/Price.php', 'src/Gone.php']);
        file_put_contents($this->root . '/src/Price.php', "<?php // edited mid-run\n");
        $id = self::receiptId($receipts->attach($this->envelope('pass'), [], $before));

        $check = $receipts->check($id);
        self::assertSame(['src/Price.php'], $check['changed_during_run']);
        $receipt = $check['receipt'];
        self::assertIsArray($receipt);
        self::assertIsArray($receipt['tree'] ?? null);
        self::assertSame(hash('sha256', "<?php // v1\n"), $receipt['tree']['src/Price.php'] ?? null, 'the receipt names what the targets saw');
    }

    /** A renamed test is answered for under its old name too, which is no changed file; written again since, it is there. */
    #[Test]
    public function a_name_the_envelope_does_not_list_changed_during_the_run_only_if_it_did(): void
    {
        file_put_contents($this->root . '/src/Old.php', "<?php\n");
        $receipts = new VerifyReceipts($this->root);
        $before = $receipts->fingerprintOf(['src/Price.php', 'src/Old.php', 'src/Older.php']);
        self::assertSame([], $receipts->check(self::receiptId($receipts->attach($this->envelope('pass'), [], $before)))['changed_during_run']);

        file_put_contents($this->root . '/src/Older.php', "<?php\n");
        self::assertSame(['src/Older.php'], $receipts->check(self::receiptId($receipts->attach($this->envelope('pass'), [], $before)))['changed_during_run']);
    }

    #[Test]
    public function a_path_that_cannot_be_read_is_not_a_missing_one(): void
    {
        // Review of dev#130: a failed read hashed to null, the same as "absent".
        $receipts = new VerifyReceipts($this->root);
        $id = self::receiptId($receipts->attach($this->envelope('pass'), []));
        mkdir($this->root . '/src/Gone.php');

        self::assertSame(['src/Gone.php'], $receipts->check($id)['changed_since']);
    }

    #[Test]
    public function an_edited_or_unreadable_receipt_is_listed_as_such_not_hidden(): void
    {
        // Review of dev#130: a failed receipt edited to "pass" disappeared from
        // the red list, and an unreadable one was skipped.
        $receipts = new VerifyReceipts($this->root);
        $edited = self::receiptId($receipts->attach(['generated_at' => gmdate(DATE_ATOM)] + $this->envelope('fail'), []));
        $file = $this->root . '/' . VerifyReceipts::DIR . '/' . $edited . '.json';
        file_put_contents($file, str_replace('"verdict": "fail"', '"verdict": "pass"', (string) file_get_contents($file)));
        file_put_contents($this->root . '/' . VerifyReceipts::DIR . '/rcpt-20991231-000000-badbad.json', 'not json');

        $dated = self::receiptId($receipts->attach(['generated_at' => gmdate(DATE_ATOM)] + $this->envelope('fail'), []));
        $datedFile = $this->root . '/' . VerifyReceipts::DIR . '/' . $dated . '.json';
        file_put_contents($datedFile, (string) preg_replace('/"generated_at": "[^"]+"/', '"generated_at": "not-a-date"', (string) file_get_contents($datedFile), 1));

        $verdicts = array_column($receipts->unread(3600), 'verdict', 'id');
        self::assertSame('edited', $verdicts[$edited] ?? null);
        self::assertSame('edited', $verdicts[$dated] ?? null, 'an edited date must not move it out of the window');
        self::assertSame('unreadable', $verdicts['rcpt-20991231-000000-badbad'] ?? null);
    }

    #[Test]
    public function a_missing_receipt_is_not_found(): void
    {
        self::assertFalse((new VerifyReceipts($this->root))->check('rcpt-nope')['found']);
        self::assertFalse((new VerifyReceipts($this->root))->check(null)['found']);
    }

    #[Test]
    public function a_run_nobody_checked_is_unread_until_someone_checks_it(): void
    {
        $previous = getenv('SEMITEXA_AGENT_SESSION');
        putenv('SEMITEXA_AGENT_SESSION=claude-sub-1');
        try {
            $receipts = new VerifyReceipts($this->root);
            $red = self::receiptId($receipts->attach(['generated_at' => gmdate(DATE_ATOM)] + $this->envelope('fail'), []));
            $green = self::receiptId($receipts->attach(['generated_at' => gmdate(DATE_ATOM)] + $this->envelope('pass'), []));

            $unread = $receipts->unread(3600);
            self::assertEqualsCanonicalizing([$red, $green], array_column($unread, 'id'));
            self::assertSame(['agent_session' => 'claude-sub-1', 'trace' => null], $unread[0]['run_by'], 'who ran it travels with it');

            $receipts->markRead($red);
            self::assertSame([$green], array_column($receipts->unread(3600), 'id'));
        } finally {
            // Restore what the suite had, rather than unsetting it for every later test.
            putenv($previous === false ? 'SEMITEXA_AGENT_SESSION' : 'SEMITEXA_AGENT_SESSION=' . $previous);
        }
    }

    #[Test]
    public function a_window_leaves_out_older_runs(): void
    {
        $receipts = new VerifyReceipts($this->root);
        $receipts->attach(['generated_at' => '2026-01-01T00:00:00+00:00'] + $this->envelope('fail'), []);

        self::assertSame([], $receipts->unread(3600));
        self::assertCount(1, $receipts->unread(null));
    }

    /** @param array<string, mixed> $envelope */
    private static function receiptId(array $envelope): string
    {
        $meta = $envelope['receipt'] ?? null;
        self::assertIsArray($meta);
        self::assertIsString($meta['id'] ?? null);

        return $meta['id'];
    }
}
