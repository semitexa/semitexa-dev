<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\ExplicitFiles;

/**
 * A --files path that does not exist is refused, not verified as modified
 * (tk-verify-missing-path-is-not-modified): a typo came back status M with a
 * red "file no longer exists", and the agent hunted its own mistake through
 * the receipts for a dozen steps.
 */
final class ExplicitFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-explicit-files-' . bin2hex(random_bytes(4));
        $package = $this->root . '/packages/semitexa-x';
        mkdir($package . '/src/Payload/Request', 0o755, true);
        file_put_contents($package . '/composer.json', '{"name": "semitexa/x"}');
        file_put_contents($package . '/src/Payload/Request/LoginPayload.php', "<?php\n");
        file_put_contents($package . '/src/Gone.php', "<?php\n");
        $git = 'git -C ' . escapeshellarg($package) . ' -c user.email=t@example.invalid -c user.name=t';
        exec("{$git} init -q && {$git} add -A && {$git} commit -q -m init", $out, $code);
        self::assertSame(0, $code, 'git is needed to tell a deletion from a typo');
        unlink($package . '/src/Gone.php');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_file_on_disk_is_modified_and_a_deleted_tracked_one_is_deleted(): void
    {
        $files = new ExplicitFiles($this->root);

        self::assertSame(ChangedFile::STATUS_MODIFIED, $files->resolve('packages/semitexa-x/src/Payload/Request/LoginPayload.php')['status']);
        self::assertSame(ChangedFile::STATUS_DELETED, $files->resolve('packages/semitexa-x/src/Gone.php')['status']);
        self::assertSame(ChangedFile::STATUS_DELETED, $files->resolve('./packages/semitexa-x/src/Gone.php')['status'], 'written from the current directory too');
    }

    /** After the commit neither HEAD nor the index has it: the push gate asks about a deleted test, so it has to be nameable. */
    #[Test]
    public function what_a_commit_that_waits_for_a_push_deleted_is_a_deletion_until_then(): void
    {
        $package = $this->root . '/packages/semitexa-x';
        $git = 'git -C ' . escapeshellarg($package) . ' -c user.email=t@example.invalid -c user.name=t';
        $files = new ExplicitFiles($this->root);
        $said = [];
        foreach ([
            'no remote known' => "{$git} commit -qam gone",
            'waiting' => "{$git} update-ref refs/remotes/origin/main HEAD~1",
            'pushed' => "{$git} update-ref refs/remotes/origin/main HEAD",
            'written and deleted while waiting' => "echo '<?php' > " . escapeshellarg($package . '/src/Gone.php') . " && {$git} add -A && {$git} commit -qm back && {$git} rm -q src/Gone.php && {$git} commit -qm gone",
            'pushed as well' => "{$git} update-ref refs/remotes/origin/main HEAD",
            'left out of a merge' => "{$git} checkout -q -b other && echo '<?php' > " . escapeshellarg($package . '/src/Gone.php') . " && {$git} add -A && {$git} commit -qm other && {$git} update-ref refs/remotes/origin/other HEAD"
                . " && {$git} checkout -q - && {$git} commit -q --allow-empty -m here && {$git} merge -q --no-commit other && {$git} rm -qf src/Gone.php && {$git} commit -qm merged",
            'no remote has any of it' => "{$git} update-ref -d refs/remotes/origin/other && {$git} update-ref refs/remotes/origin/main \$({$git} commit-tree -m other \$({$git} hash-object -t tree -w /dev/null))",
        ] as $when => $command) {
            exec("({$command}) 2>&1", $out, $code);
            self::assertSame(0, $code, $when . ': ' . implode("\n", $out));
            foreach (['Gone.php', 'G*.php'] as $name) {
                try {
                    $said[$when][] = $files->resolve('packages/semitexa-x/src/' . $name)['status'];
                } catch (\RuntimeException $refused) {
                    self::assertStringEndsWith(' does not exist, and git knows no such file', $refused->getMessage());
                    $said[$when][] = 'refused';
                }
            }
        }

        self::assertSame([
            'no remote known' => ['refused', 'refused'],
            'waiting' => [ChangedFile::STATUS_DELETED, 'refused'],
            'pushed' => ['refused', 'refused'],
            'written and deleted while waiting' => [ChangedFile::STATUS_DELETED, 'refused'],
            'pushed as well' => ['refused', 'refused'],
            'left out of a merge' => [ChangedFile::STATUS_DELETED, 'refused'],
            'no remote has any of it' => [ChangedFile::STATUS_DELETED, 'refused'],
        ], $said);
    }

    /** Review, dev#239: a dangling link is present; a glob in a typo matches nothing in the index. */
    #[Test]
    public function a_dangling_symlink_is_modified_and_a_glob_is_read_literally(): void
    {
        $link = $this->root . '/packages/semitexa-x/src/Link.php';
        symlink($this->root . '/nowhere.php', $link);
        $files = new ExplicitFiles($this->root);

        self::assertSame(ChangedFile::STATUS_MODIFIED, $files->resolve('packages/semitexa-x/src/Link.php')['status']);
        try {
            $files->resolve('packages/semitexa-x/src/G*.php');
            self::fail('a glob matched the deleted src/Gone.php in the index');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('does not exist', $e->getMessage());
        }
    }

    #[Test]
    public function a_path_neither_on_disk_nor_in_git_is_refused_with_the_file_it_probably_meant(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('packages/semitexa-x/src/Payload/LoginPayload.php does not exist, and git knows no such file. A file of that name: packages/semitexa-x/src/Payload/Request/LoginPayload.php');

        (new ExplicitFiles($this->root))->resolve('packages/semitexa-x/src/Payload/LoginPayload.php');
    }
}
