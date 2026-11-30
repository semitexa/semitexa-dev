<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\MakeCiCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * make:ci writes the pipeline of the one host the user names, and nothing else
 * (dec-projects-are-host-neutral): the scaffold ships no CI file, and a project
 * that wants one asks for its own host's.
 */
final class MakeCiCommandTest extends TestCase
{
    private string $tmpRoot;
    private ?string $originalCwd = null;
    private ?string $originalRoot = null;

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir() . '/semitexa-dev-make-ci-' . uniqid();
        mkdir($this->tmpRoot . '/src/modules', 0755, true);
        file_put_contents($this->tmpRoot . '/composer.json', '{"name":"temp/project"}');
        $this->originalCwd = getcwd() ?: null;
        $this->originalRoot = self::rootSlot()->getValue();
        chdir($this->tmpRoot);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        if ($this->originalCwd !== null) {
            chdir($this->originalCwd);
        }
        // The root cached before this test, null included, not a fresh lookup.
        self::rootSlot()->setValue(null, $this->originalRoot);
        $this->removeDir($this->tmpRoot);
    }

    private static function rootSlot(): \ReflectionProperty
    {
        return new \ReflectionProperty(ProjectRoot::class, 'root');
    }

    /** @return iterable<string, array{string, string}> */
    public static function hosts(): iterable
    {
        yield 'github' => ['github', '.github/workflows/semitexa.yml'];
        yield 'gitlab' => ['gitlab', '.gitlab-ci.yml'];
    }

    #[DataProvider('hosts')]
    public function test_the_named_host_gets_a_pipeline_that_runs_install_then_test_run(string $host, string $path): void
    {
        $tester = new CommandTester(new MakeCiCommand());
        $exit = $tester->execute(['--host' => $host, '--write' => true, '--json' => true]);

        $this->assertSame(0, $exit, $tester->getDisplay());
        $decoded = json_decode(trim($tester->getDisplay()), true);
        $this->assertSame([$path], $decoded['result']['created']);

        $pipeline = (string) file_get_contents($this->tmpRoot . '/' . $path);
        $this->assertStringNotContainsString("\t", $pipeline, 'YAML refuses a tab in indentation');
        $this->assertSame(
            ['bin/semitexa install', 'bin/semitexa test:run'],
            self::commandsOf($host, $pipeline),
            'the pipeline runs the same two commands as a developer, in that order',
        );
        if ($host === 'github') {
            $this->assertMatchesRegularExpression('/^ +persist-credentials: false$/m', $pipeline, 'install and tests run with no git token left in .git/config');
        }
        $this->assertSame([$path], self::filesUnder($this->tmpRoot, ['composer.json']), 'nothing for any other host');
    }

    public function test_a_dry_run_is_the_default_and_writes_nothing(): void
    {
        $tester = new CommandTester(new MakeCiCommand());
        $exit = $tester->execute(['--host' => 'github', '--json' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame('dry_run', json_decode(trim($tester->getDisplay()), true)['result']['status']);
        $this->assertFileDoesNotExist($this->tmpRoot . '/.github/workflows/semitexa.yml');
    }

    public function test_an_existing_pipeline_is_left_alone_without_force(): void
    {
        mkdir($this->tmpRoot . '/.github/workflows', 0755, true);
        file_put_contents($this->tmpRoot . '/.github/workflows/semitexa.yml', "# mine\n");

        $tester = new CommandTester(new MakeCiCommand());
        $tester->execute(['--host' => 'github', '--write' => true, '--json' => true]);

        $decoded = json_decode(trim($tester->getDisplay()), true);
        $this->assertSame('conflict', $decoded['result']['status']);
        $this->assertContains('--write', $decoded['result']['replay_args'], 'the --force retry it suggests must write, not dry-run');
        $this->assertSame("# mine\n", file_get_contents($this->tmpRoot . '/.github/workflows/semitexa.yml'));
    }

    public function test_a_host_it_does_not_write_for_is_refused_with_the_ones_it_does(): void
    {
        $tester = new CommandTester(new MakeCiCommand());
        $exit = $tester->execute(['--host' => 'bitbucket', '--write' => true, '--json' => true]);

        $this->assertSame(1, $exit);
        $decoded = json_decode(trim($tester->getDisplay()), true);
        $this->assertSame('invalid_option', $decoded['result']['errors'][0]['reason']);
        $this->assertStringContainsString('github, gitlab', $decoded['result']['errors'][0]['detail']);
        $this->assertSame([], self::filesUnder($this->tmpRoot, ['composer.json']));
    }

    public function test_a_missing_host_names_the_hosts(): void
    {
        $tester = new CommandTester(new MakeCiCommand());
        $exit = $tester->execute(['--write' => true, '--json' => true]);

        $this->assertSame(1, $exit);
        $error = json_decode(trim($tester->getDisplay()), true)['result']['errors'][0];
        $this->assertSame('missing_option', $error['reason']);
        $this->assertSame(['github', 'gitlab'], $error['allowed']);
    }

    /**
     * The commands the job runs, read the way each host reads them: a step's
     * `run:` on GitHub, an item of the job's `script:` on GitLab.
     *
     * @return list<string>
     */
    private static function commandsOf(string $host, string $pipeline): array
    {
        $pattern = $host === 'gitlab' ? '/^    - (\S.*)$/m' : '/^        run: (\S.*)$/m';
        preg_match_all($pattern, $pipeline, $matches);

        return $matches[1];
    }

    /**
     * @param list<string> $ignore
     * @return list<string>
     */
    private static function filesUnder(string $root, array $ignore): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relative = substr($file->getPathname(), strlen($root) + 1);
                if (!in_array($relative, $ignore, true)) {
                    $files[] = $relative;
                }
            }
        }
        sort($files);

        return $files;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
