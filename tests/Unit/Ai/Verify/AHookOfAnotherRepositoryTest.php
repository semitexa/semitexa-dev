<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Evidence\VarArtifactScan;
use Semitexa\Dev\Application\Service\Ai\Verify\DirtyWorkspaceScanner;
use Semitexa\Dev\Application\Service\Ai\Verify\GitRefChanges;
use Semitexa\Dev\Application\Service\Ai\Verify\ShellProcessRunner;
use Semitexa\Dev\Application\Service\InheritedGit;
use Semitexa\Dev\Tests\Support\GitCalls;

/**
 * REGRESSION (tk-verify-git-follows-an-inherited-git-dir): git names the repository of a hook in the environment, and
 * that goes before `git -C`. ai:verify started from a hook, on a host with PHP, asked that one of every package.
 */
final class AHookOfAnotherRepositoryTest extends TestCase
{
    private const array LOCATION = ['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_PREFIX'];

    private string $root = '';

    /** @var array<string, string|false> */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::LOCATION as $name) {
            $this->before[$name] = getenv($name);
            putenv($name);
        }
        $this->root = (string) realpath(sys_get_temp_dir()) . '/a-hook-' . bin2hex(random_bytes(4));
        foreach (['/of', '/project/packages/semitexa-one'] as $repository) {
            mkdir($this->root . $repository, 0o755, true);
            file_put_contents($this->root . $repository . '/Kept.php', "<?php\n");
            exec('cd ' . escapeshellarg($this->root . $repository) . ' && git init -q && git add . && git -c user.name=a -c user.email=a@example.test -c commit.gpgsign=false commit -qm one 2>&1', $said, $code);
            self::assertSame(0, $code, implode("\n", $said));
        }
        file_put_contents($this->root . '/project/packages/semitexa-one/Kept.php', "<?php // edited\n");
        // As git sets it for a hook of "of", which has nothing uncommitted.
        putenv("GIT_DIR={$this->root}/of/.git");
        putenv("GIT_WORK_TREE={$this->root}/of");
        putenv("GIT_INDEX_FILE={$this->root}/of/.git/index");
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function what_is_not_committed_is_asked_of_each_repository(): void
    {
        self::assertSame(['packages/semitexa-one/Kept.php'], array_column((new DirtyWorkspaceScanner($this->root . '/project'))->changedFiles(), 'path'));
    }

    #[Test]
    public function so_is_what_changed_since_a_commit(): void
    {
        self::assertSame(['packages/semitexa-one/Kept.php'], array_column(GitRefChanges::in($this->root . '/project/packages/semitexa-one', 'HEAD', 'packages/semitexa-one'), 'path'));
    }

    #[Test]
    public function and_what_git_would_commit(): void
    {
        file_put_contents($this->root . '/of/.git/info/exclude', "var/\n");

        self::assertSame(['packages/semitexa-one/var/shot.png'], array_column(VarArtifactScan::committable($this->root . '/project', ['packages/semitexa-one/var/shot.png']), 'path'));
    }

    /** A suite or a tool ai:verify starts has git calls of its own. */
    #[Test]
    public function what_it_starts_is_told_nothing_of_the_hook(): void
    {
        $said = (new ShellProcessRunner())->run([PHP_BINARY, '-r', 'echo json_encode(array_filter(array_map(getenv(...), ' . var_export(self::LOCATION, true) . ')));'], $this->root);

        self::assertSame([0, '[]'], [$said['exit'], trim($said['output'])]);
    }

    /** One line where it is needed, so whoever starts git in a new place is told of it. */
    #[Test]
    public function every_class_that_starts_git_forgets_the_hook_first(): void
    {
        $starting = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 4) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            self::assertIsString($code, 'cannot be read: ' . $file->getPathname());
            $calls = GitCalls::in($code);
            if ($calls === []) {
                // verify:accept-test-change read by tokens now, and each method that starts a process answers for itself
                $starting[$file->getBasename('.php')] = preg_match('~(?:->processRunner|new ShellProcessRunner\(\)\))->run\(~', $code) === 1;
            }
            foreach ($calls ?? [] as $method => $forgets) {
                $starting[$file->getBasename('.php') . '::' . $method] = $forgets;
            }
        }

        self::assertGreaterThan(10, count($starting));
        self::assertSame([], array_keys(array_filter($starting, static fn (bool $forgets): bool => !$forgets)), 'call ' . InheritedGit::class . '::forget() before git is started');
    }
}
