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

    #[Test]
    public function the_push_gate_no_longer_vouches_for_a_commit_with_it(): void
    {
        $id = $this->run_(waived: true);
        $this->git('add src tests && %s commit -q -m "the task" -m "Task: tk-a"');
        $sha = trim((string) shell_exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD'));
        self::assertSame($id, (new ReceiptForCommit($this->root))->find('', $sha));

        $this->write('composer.json', self::WITH);

        self::assertNull((new ReceiptForCommit($this->root))->find('', $sha));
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

    private function run_(bool $waived): string
    {
        $receipts = new VerifyReceipts($this->root);
        $results = [['id' => 'phpunit:tests/ATest.php', 'type' => 'phpunit', 'status' => 'pass', 'exit_code' => 0, 'signal' => 'OK']];
        $results[] = $waived
            ? ['id' => 'phpstan_di:1-files', 'type' => 'phpstan_di', 'status' => 'skipped', 'exit_code' => 0, 'signal' => PhpstanRunner::NOT_IN_PROJECT]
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
