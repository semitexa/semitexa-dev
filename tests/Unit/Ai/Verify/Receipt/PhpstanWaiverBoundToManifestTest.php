<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Receipt;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\PhpstanRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\ReceiptForCommit;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyReceipts;
use Semitexa\Dev\Application\Service\Ai\Work\Task;
use Semitexa\Dev\Application\Service\Ai\Work\TaskProofs;
use Semitexa\Dev\Application\Service\Ai\Work\TaskStatus;

/**
 * A pass that skipped phpstan because composer.json did not ask for it holds only for that
 * composer.json (tk-verify-phpstan-waiver-bound-to-manifest, review of dev#391): once the manifest
 * asks for phpstan, the push gate, a task's proof and the completion gate stop taking that pass.
 */
final class PhpstanWaiverBoundToManifestTest extends TestCase
{
    private const NOW = '2026-12-19T00:00:00+00:00';
    private const WITHOUT = "{\"name\": \"probe/project\"}\n";
    private const WITH = "{\"name\": \"probe/project\", \"require-dev\": {\"phpstan/phpstan\": \"^2.1\"}}\n";
    private const CODE = ['src/A.php', 'tests/ATest.php'];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-phpstan-waiver-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o755, true);
        $this->write('composer.json', self::WITHOUT);
        $this->write('.gitignore', "/var/run/\n");
        $this->git('init -q -b main && %s add -A && %s commit -q -m init');
        $this->write('src/A.php', "<?php // A\n");
        $this->write('tests/ATest.php', "<?php // ATest\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_run_that_waived_phpstan_names_the_manifest_it_read(): void
    {
        $id = $this->run_(waived: true);

        $receipt = json_decode((string) file_get_contents($this->root . '/' . VerifyReceipts::DIR . "/{$id}.json"), true);
        self::assertIsArray($receipt);
        self::assertSame(['composer.json' => hash('sha256', self::WITHOUT)], $receipt['waived_on'] ?? null);
    }

    #[Test]
    public function the_completion_gate_stops_taking_it_once_the_manifest_asks_for_phpstan(): void
    {
        $this->run_(waived: true);
        $receipts = new VerifyReceipts($this->root);
        self::assertSame([], $receipts->uncovered(self::CODE));

        $this->write('composer.json', self::WITH);

        self::assertSame(self::CODE, $receipts->uncovered(self::CODE));
        self::assertSame(['composer.json'], $receipts->check(null)['changed_since']);
    }

    #[Test]
    public function a_task_is_no_longer_proven_by_it(): void
    {
        $id = $this->run_(waived: true);
        $task = new Task('tk-a', 'ep-a', 't', TaskStatus::IN_PROGRESS, 'fix_bug', 'low', [], null, 'tk-a', self::NOW, self::NOW);
        self::assertSame($id, (new TaskProofs($this->root))->find($task)?->receipt);

        $this->write('composer.json', self::WITH);

        self::assertNull((new TaskProofs($this->root))->find($task));
    }

    /** Review, dev#393: the push gate holds a root commit against its own manifest, not the checkout's. */
    #[Test]
    public function the_push_gate_no_longer_vouches_for_a_commit_whose_manifest_asks_for_phpstan(): void
    {
        $this->run_(waived: true);
        $this->write('composer.json', self::WITH);
        $this->git('add composer.json && %s commit -q -m "phpstan wanted"');
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        self::assertNull((new ReceiptForCommit($this->root))->find('', $this->head()));
    }

    #[Test]
    public function the_push_gate_holds_a_commit_against_its_own_manifest_not_the_checkouts(): void
    {
        $id = $this->run_(waived: true);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        $this->write('composer.json', self::WITH); // the checkout only, not the commit

        self::assertSame($id, (new ReceiptForCommit($this->root))->find('', $this->head())['id'] ?? null);
    }

    /** Review, dev#393: a committed composer.json that is a symlink is read as PHP reads it, through the link. */
    #[Test]
    public function the_push_gate_follows_a_committed_manifest_symlink(): void
    {
        rename($this->root . '/composer.json', $this->root . '/manifest.json');
        symlink('manifest.json', $this->root . '/composer.json');
        $this->git('add composer.json manifest.json && %s commit -q -m "a linked manifest"');
        $id = $this->run_(waived: true);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        self::assertSame($id, (new ReceiptForCommit($this->root))->find('', $this->head())['id'] ?? null);
    }

    /** Review, dev#393: a link through a directory and back is followed; an absolute one is nothing the commit holds. */
    #[Test]
    public function a_manifest_link_is_resolved_inside_the_repository_only(): void
    {
        $outside = $this->root . '-outside.json';
        file_put_contents($outside, self::WITHOUT);
        try {
            foreach ([$outside, '../' . basename($outside)] as $to) {
                @unlink($this->root . '/composer.json');
                symlink($to, $this->root . '/composer.json');
                $this->git('add -A composer.json && %s commit -q -m "a manifest out of the repository"');
                $id = $this->run_(waived: true);
                $this->git('add src tests && %s commit -q --allow-empty -m "the task" -m "Task: tk-a"');

                self::assertNull((new ReceiptForCommit($this->root))->find('', $this->head()), $to);
            }
        } finally {
            unlink($outside);
        }
    }

    /**
     * Review, dev#393: `..` climbs from where a directory link led, as PHP reads it. With
     * `config -> real/sub`, `config/../manifest.json` is `real/manifest.json`, not the root's.
     */
    #[Test]
    public function a_link_through_a_linked_directory_climbs_from_where_it_led(): void
    {
        $this->write('real/sub/.keep', '');
        $this->write('real/manifest.json', self::WITHOUT);
        rename($this->root . '/composer.json', $this->root . '/manifest.json');
        symlink('real/sub', $this->root . '/config');
        symlink('config/../manifest.json', $this->root . '/composer.json');
        self::assertSame(self::WITHOUT, file_get_contents($this->root . '/composer.json'));
        $this->git('add composer.json manifest.json config real && %s commit -q -m "a linked manifest"');
        $this->run_(waived: true);
        $this->write('real/manifest.json', self::WITH);
        $this->git('add real && %s commit -q -m "phpstan wanted where the link leads"');
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        self::assertNull((new ReceiptForCommit($this->root))->find('', $this->head()), 'the root manifest still matches the waiver; the one the link leads to does not');
    }

    /** Review, dev#393: a link target is a literal path, not a pathspec: `:(glob)manifest.json` is that file. */
    #[Test]
    public function a_manifest_named_like_pathspec_magic_is_that_file(): void
    {
        rename($this->root . '/composer.json', $this->root . '/:(glob)manifest.json');
        symlink(':(glob)manifest.json', $this->root . '/composer.json');
        $this->git('add -A && %s reset -q -- src tests && %s commit -q -m "a manifest with a magic name"');
        $id = $this->run_(waived: true);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        self::assertSame($id, (new ReceiptForCommit($this->root))->find('', $this->head())['id'] ?? null);
    }

    /** Review, dev#393: a manifest reached through a linked directory is found, not refused. */
    #[Test]
    public function a_manifest_behind_a_linked_directory_is_found(): void
    {
        $this->write('real/manifest.json', self::WITHOUT);
        unlink($this->root . '/composer.json');
        symlink('real', $this->root . '/config');
        symlink('config/manifest.json', $this->root . '/composer.json');
        $this->git('add -A composer.json config real && %s commit -q -m "a manifest behind a linked directory"');
        $id = $this->run_(waived: true);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        self::assertSame($id, (new ReceiptForCommit($this->root))->find('', $this->head())['id'] ?? null);
    }

    /**
     * Review, dev#393: the waiver read the checkout's bytes; a manifest git converts on checkout
     * (eol=crlf here) is compared as checked out, not as committed.
     */
    #[Test]
    public function a_manifest_converted_on_checkout_is_compared_as_checked_out(): void
    {
        $this->write('.gitattributes', "composer.json eol=crlf\n");
        $this->git('add .gitattributes composer.json && %s commit -q -m "a manifest checked out with crlf"');
        unlink($this->root . '/composer.json');
        $this->git('checkout -- composer.json');
        self::assertStringContainsString("\r\n", (string) file_get_contents($this->root . '/composer.json'), 'the checkout converted it');
        $id = $this->run_(waived: true);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        self::assertSame($id, (new ReceiptForCommit($this->root))->find('', $this->head())['id'] ?? null);
    }

    /** Review, dev#393: the conversion is the commit's own: attributes edited in the checkout since do not change it. */
    #[Test]
    public function the_manifest_is_converted_by_the_commits_attributes_not_the_checkouts(): void
    {
        $this->write('.gitattributes', "composer.json eol=lf\n");
        $this->git('add .gitattributes && %s commit -q -m "the manifest kept with lf"');
        $id = $this->run_(waived: true);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');
        $this->write('.gitattributes', "composer.json eol=crlf\n"); // edited after, not committed

        self::assertSame($id, (new ReceiptForCommit($this->root))->find('', $this->head())['id'] ?? null);
    }

    /** Review, dev#393: a conversion git cannot run is said as such, not as a missing receipt. */
    #[Test]
    public function a_manifest_git_cannot_convert_is_reported_as_that(): void
    {
        $this->write('.gitattributes', "composer.json filter=broken\n");
        $this->git('add .gitattributes && %s commit -q -m "a manifest behind a filter"');
        $this->git('config filter.broken.clean cat && %s config filter.broken.smudge false && %s config filter.broken.required true'); // cleans as is, fails to check out
        $this->run_(waived: true, skipRead: self::WITHOUT);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        try {
            (new ReceiptForCommit($this->root))->find('', $this->head());
            self::fail('a conversion that failed read as no receipt');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('ai:verify:covers cannot read composer.json of commit ' . substr($this->head(), 0, 12) . ' as a checkout would (git --attr-source, git 2.40 or later, and the filters its attributes name): ', $e->getMessage());
            self::assertStringContainsString('broken', $e->getMessage(), 'git\'s own reason is in it');
        }
    }

    /** Review, dev#393: a manifest git cannot convert does not take away a receipt that waived nothing. */
    #[Test]
    public function a_manifest_git_cannot_convert_leaves_an_unwaived_receipt_standing(): void
    {
        $this->write('.gitattributes', "composer.json filter=broken\n");
        $this->git('add .gitattributes && %s commit -q -m "a manifest behind a filter"');
        $this->git('config filter.broken.clean cat && %s config filter.broken.smudge false && %s config filter.broken.required true');
        $unwaived = $this->run_(waived: false);
        // Named a day earlier, so the waived run below is read first (newest first by file name).
        $written = glob($this->root . '/' . VerifyReceipts::DIR . '/rcpt-*.json') ?: [];
        self::assertCount(1, $written);
        rename($written[0], dirname($written[0]) . '/rcpt-20000101-000000-000000.json');
        $this->run_(waived: true, skipRead: self::WITHOUT);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        self::assertSame($unwaived, (new ReceiptForCommit($this->root))->find('', $this->head())['id'] ?? null);
    }

    /** Review, dev#393: a filter that says a lot on stderr while it converts does not stall the gate. */
    #[Test]
    public function a_filter_loud_on_stderr_does_not_stall_the_gate(): void
    {
        $this->git('config filter.loud.clean cat && %s config filter.loud.smudge ' . escapeshellarg('sh -c "yes x | head -c 262144 >&2; cat"')); // 256 KiB on stderr, then the bytes as they are
        $this->write('.gitattributes', "composer.json filter=loud\n");
        $this->git('add .gitattributes && %s commit -q -m "a manifest behind a loud filter"');
        $id = $this->run_(waived: true);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');

        self::assertSame($id, (new ReceiptForCommit($this->root))->find('', $this->head())['id'] ?? null);
    }

    /** Review, dev#393: a kept proof that no longer holds does not answer the close's own check either. */
    #[Test]
    public function a_kept_proof_resting_on_a_lost_waiver_answers_no_scenario(): void
    {
        $this->run_(waived: true);
        $task = new Task('tk-a', 'ep-a', 't', TaskStatus::IN_PROGRESS, 'fix_bug', 'low', [], null, 'tk-a', self::NOW, self::NOW);
        $closed = (new TaskProofs($this->root))->settle($task, TaskStatus::DONE);
        exec('rm -rf ' . escapeshellarg($this->root . '/' . VerifyReceipts::DIR));
        $kept = new \ReflectionMethod(TaskProofs::class, 'kept');
        self::assertSame($closed->proof, $kept->invoke(new TaskProofs($this->root), $closed));

        $this->write('composer.json', self::WITH);

        self::assertNull($kept->invoke(new TaskProofs($this->root), $closed));
    }

    /** Review, dev#393: the waiver is bound to the bytes the skip was decided on, not to a later read. */
    #[Test]
    public function the_receipt_binds_the_bytes_the_skip_read_not_the_ones_there_at_its_writing(): void
    {
        $this->write('composer.json', self::WITH); // changed after the skip, before the receipt

        $this->run_(waived: true, skipRead: self::WITHOUT);

        self::assertSame(self::CODE, (new VerifyReceipts($this->root))->uncovered(self::CODE));
    }

    /** Review, dev#393: a receipt from before waived_on that skipped phpstan holds for nothing. */
    #[Test]
    public function a_receipt_from_before_the_binding_that_waived_phpstan_holds_for_nothing(): void
    {
        $receipts = new VerifyReceipts($this->root);
        self::assertFalse($receipts->waiverHolds(['targets' => [['id' => 'phpstan_di:1-files', 'status' => 'skipped', 'signal_sha256' => hash('sha256', PhpstanRunner::NOT_IN_PROJECT)]]]));
        self::assertTrue($receipts->waiverHolds(['targets' => [['id' => 'phpstan_di:1-files', 'status' => 'pass', 'signal_sha256' => hash('sha256', '[OK] No errors')]]]));
    }

    /** Review, dev#393: a manifest the run also checked is named once. */
    #[Test]
    public function a_changed_manifest_the_run_also_checked_is_named_once(): void
    {
        $receipts = new VerifyReceipts($this->root);
        $receipts->attach([
            'generated_at' => self::NOW,
            'verdict' => 'pass',
            'changed_files' => [['path' => 'composer.json']],
            'results' => [$this->waiver()],
        ], [], $receipts->fingerprintOf(['composer.json']), 'tk-a');

        $this->write('composer.json', self::WITH);

        self::assertSame(['composer.json'], $receipts->check(null)['changed_since']);
    }

    /** Review, dev#393: a proof kept on the task after its receipt is pruned stays bound too. */
    #[Test]
    public function a_kept_proof_resting_on_a_waiver_falls_with_its_manifest(): void
    {
        $id = $this->run_(waived: true);
        $task = new Task('tk-a', 'ep-a', 't', TaskStatus::IN_PROGRESS, 'fix_bug', 'low', [], null, 'tk-a', self::NOW, self::NOW);
        $closed = (new TaskProofs($this->root))->settle($task, TaskStatus::DONE);
        self::assertSame(['composer.json' => hash('sha256', self::WITHOUT)], $closed->proof?->waivedOn);
        exec('rm -rf ' . escapeshellarg($this->root . '/' . VerifyReceipts::DIR)); // pruned

        self::assertSame($id, (new TaskProofs($this->root))->settle($closed, TaskStatus::DONE)->proof?->receipt);

        $this->write('composer.json', self::WITH);

        self::assertNull((new TaskProofs($this->root))->settle($closed, TaskStatus::DONE)->proof);
    }

    /**
     * Review, dev#393: a pass resting on a waiver its manifest no longer grants is no proof, so it
     * supersedes no earlier failure either: a reason does not close past that failure.
     */
    #[Test]
    public function a_pass_on_a_lost_waiver_does_not_supersede_an_earlier_failure(): void
    {
        $receipts = new VerifyReceipts($this->root);
        $receipts->attach([
            'generated_at' => '2026-12-18T00:00:00+00:00',
            'verdict' => 'fail',
            'changed_files' => array_map(static fn (string $path): array => ['path' => $path], self::CODE),
            'results' => [['id' => 'phpstan_di:1-files', 'type' => 'phpstan_di', 'status' => 'fail', 'exit_code' => 1, 'signal' => 'Found 1 error']],
        ], [], $receipts->fingerprintOf(self::CODE), 'tk-a');
        // Receipts are read newest first by file name, which carries the second it was written: the
        // failure is named a day earlier, so two writes in one second keep their order (review, dev#393).
        $written = glob($this->root . '/' . VerifyReceipts::DIR . '/rcpt-*.json') ?: [];
        self::assertCount(1, $written);
        rename($written[0], dirname($written[0]) . '/rcpt-20000101-000000-000000.json');
        $this->run_(waived: true);
        $task = new Task('tk-a', 'ep-a', 't', TaskStatus::IN_PROGRESS, 'fix_bug', 'low', [], null, 'tk-a', self::NOW, self::NOW);
        $proofs = new TaskProofs($this->root);
        self::assertNull($proofs->refusalToClose($task, TaskStatus::DONE, TaskProofs::because('no test can show it')), 'the waived pass superseded the failure while its waiver held');

        $this->write('composer.json', self::WITH);

        $refusal = (new TaskProofs($this->root))->refusalToClose($task, TaskStatus::DONE, TaskProofs::because('no test can show it'));
        self::assertIsString($refusal);
        self::assertStringStartsWith("task 'tk-a' ", $refusal);
        self::assertStringContainsString('failed, and neither a proof nor a reason closes past a failing run', $refusal);
    }

    #[Test]
    public function a_run_that_waived_nothing_is_not_bound_to_the_manifest(): void
    {
        $id = $this->run_(waived: false);

        $this->write('composer.json', self::WITH);

        $receipts = new VerifyReceipts($this->root);
        self::assertSame([], $receipts->uncovered(self::CODE));
        $task = new Task('tk-a', 'ep-a', 't', TaskStatus::IN_PROGRESS, 'fix_bug', 'low', [], null, 'tk-a', self::NOW, self::NOW);
        self::assertSame($id, (new TaskProofs($this->root))->find($task)?->receipt);
    }

    /** @param string|null $skipRead the manifest the skip read, when not the one there now */
    private function run_(bool $waived, ?string $skipRead = null): string
    {
        $receipts = new VerifyReceipts($this->root);
        $results = [['id' => 'phpunit:tests/ATest.php', 'type' => 'phpunit', 'status' => 'pass', 'exit_code' => 0, 'signal' => 'OK']];
        $results[] = $waived
            ? $this->waiver($skipRead)
            : ['id' => 'phpstan_di:1-files', 'type' => 'phpstan_di', 'status' => 'pass', 'exit_code' => 0, 'signal' => '[OK] No errors'];
        $envelope = $receipts->attach([
            'generated_at' => self::NOW,
            'verdict' => 'pass',
            'changed_files' => array_map(static fn (string $path): array => ['path' => $path], self::CODE),
            'results' => $results,
        ], [], $receipts->fingerprintOf(self::CODE), 'tk-a');
        $id = is_array($envelope['receipt'] ?? null) ? ($envelope['receipt']['id'] ?? null) : null;
        self::assertIsString($id, 'the receipt was not written');

        return $id;
    }

    /** @return array<string, mixed> a phpstan_di skipped on the manifest without phpstan, as the executor serializes it */
    private function waiver(?string $skipRead = null): array
    {
        // Bound to the manifest's bytes as checked out, as PhpstanRunner reads them.
        $read = $skipRead === null ? (string) hash_file('sha256', $this->root . '/composer.json') : hash('sha256', $skipRead);

        return ['id' => 'phpstan_di:1-files', 'type' => 'phpstan_di', 'status' => 'skipped', 'exit_code' => 0, 'signal' => PhpstanRunner::NOT_IN_PROJECT, 'waived_on' => ['composer.json' => $read]];
    }

    private function head(): string
    {
        return trim((string) shell_exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD'));
    }

    private function write(string $path, string $content): void
    {
        if (!is_dir(dirname($this->root . '/' . $path))) {
            mkdir(dirname($this->root . '/' . $path), 0o755, true);
        }
        file_put_contents($this->root . '/' . $path, $content);
    }

    private function git(string $commands): void
    {
        $git = 'git -C ' . escapeshellarg($this->root) . ' -c user.email=t@example.invalid -c user.name=t';
        exec($git . ' ' . str_replace('%s', $git, $commands), $out, $code);
        self::assertSame(0, $code, $commands);
    }
}
