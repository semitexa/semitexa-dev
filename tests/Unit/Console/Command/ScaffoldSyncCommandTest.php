<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Console\Command;

use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\ScaffoldSyncCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * scaffold:sync before and after step 2 of one source for bin/semitexa, when
 * semitexa/update stops shipping its own copy of the runtime files and reads
 * them, with their manifest, from semitexa/installer.
 *
 * The check used to diff every installer file against update's copy; after the
 * switch it would have called each one missing. It now asks update's rebuild
 * --check, and the installer's own tools answer for the manifest update reads.
 * From step 2.5 the installer's tools/build-manifest.php writes that manifest,
 * after update's rebuild, which still writes it until 2.5b.
 * The sibling commands and the tools are stand-ins that record how they ran,
 * in order, in one log.
 */
final class ScaffoldSyncCommandTest extends TestCase
{
    private const INFRA = ['bin/semitexa', 'Dockerfile', 'docker-compose.yml', 'docker-compose.ollama.yml', 'docker-compose.worker.yml'];

    private string $root = '';
    private ?string $originalCwd = null;

    /** The root ProjectRoot held before this test, put back as it was (review, dev#291). */
    private ?string $savedProjectRoot = null;

    // verify:accept-test-change the derive tool and update's runtime entries are gone (installer bbf0566, step 2d of tk-one-source-for-bin-semitexa); the tests of that branch go with it

    /** @var list<string> how each sibling ran, e.g. "scaffold:sync-docs --check" */
    private array $siblingRuns = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-dev-scaffold-sync-' . bin2hex(random_bytes(4));
        // composer.json and src/modules are what ProjectRoot takes for a project:
        // without both it falls back to the workspace, and a write would sync that.
        mkdir($this->root . '/src/modules', 0755, true);
        file_put_contents($this->root . '/composer.json', '{"name":"temp/project"}');
        // The installer's scaffold only: from step 4 of one source for
        // bin/semitexa, ultimate holds no copy that scaffold:sync keeps.
        foreach (self::INFRA as $file) {
            $this->write('packages/semitexa-installer/scaffold/' . $file, "# {$file}\n");
        }
        $this->write('bin/semitexa', "# bin/semitexa\n");
        $this->write('Dockerfile', "# Dockerfile\n");
        // A repository with no release tag yet: an answer, unlike git failing.
        exec('git -C ' . escapeshellarg($this->root . '/packages/semitexa-installer') . ' init -q -b develop 2>&1', $gitOutput, $gitStatus);
        self::assertSame(0, $gitStatus, implode("\n", $gitOutput));
        $saved = (new \ReflectionProperty(ProjectRoot::class, 'root'))->getValue();
        $this->savedProjectRoot = is_string($saved) ? $saved : null;
        $this->originalCwd = getcwd() ?: null;
        chdir($this->root);
        ProjectRoot::reset();
        self::assertSame(realpath($this->root), realpath(ProjectRoot::get()), 'the command would run on another project than the fixture');
    }

    protected function tearDown(): void
    {
        if ($this->originalCwd !== null) {
            chdir($this->originalCwd);
        }
        (new \ReflectionProperty(ProjectRoot::class, 'root'))->setValue(null, $this->savedProjectRoot);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_a_check_runs_the_docs_mirror_and_the_installer_tools_alone(): void
    {
        // verify:accept-test-change step 7c of one source for bin/semitexa: update ships no copy of the agent docs and no update:scaffold:rebuild, so a check runs the docs mirror and the installer's two tools only (step 7d)
        $this->tool('build-manifest.php', 0, 'scaffold-manifest.json is current (5 files).');
        $this->tool('check-manifest.php', 0, 'describes scaffold/');

        [$status, $display] = $this->sync(['--check' => true]);

        self::assertSame(0, $status, $display);
        self::assertStringNotContainsString('semitexa-update mirror', $display);
        // Both siblings in check mode, and nothing else: a docs run without
        // --check would write in a check (review, dev#291).
        self::assertSame(['scaffold:sync-docs --check'], $this->siblingRuns);
        self::assertStringContainsString('ok     installer manifest: build-manifest.php --check: scaffold-manifest.json is current', $display);
        self::assertStringContainsString('ok     installer manifest: check-manifest.php', $display);
        self::assertSame(['sibling scaffold:sync-docs', 'ran build-manifest.php --check', 'ran check-manifest.php'], $this->toolRuns(), 'the builder only asked, it wrote nothing');
    }

    /** Step 2.5c: the installer's builder says the manifest is stale. */
    public function test_a_manifest_the_installer_builder_would_rewrite_is_drift(): void
    {
        $this->tool('build-manifest.php', 1, 'scaffold-manifest.json is stale: run php tools/build-manifest.php');
        $this->tool('check-manifest.php', 0, 'describes scaffold/');

        [$status, $display] = $this->sync(['--check' => true]);

        self::assertSame(1, $status, $display);
        self::assertStringContainsString('DRIFT installer manifest: build-manifest.php --check exited 1', $display);
        self::assertStringContainsString('scaffold-manifest.json is stale', $display);
        self::assertStringContainsString('1 scaffold copy is out of sync', $display);
    }

    public function test_a_check_without_the_installer_build_tool_is_drift(): void
    {
        $this->tool('check-manifest.php', 0, 'describes scaffold/');

        [$status, $display] = $this->sync(['--check' => true]);

        self::assertSame(1, $status, $display);
        self::assertStringContainsString('DRIFT installer manifest: could not build: packages/semitexa-installer/tools/build-manifest.php is missing', $display);
    }

    public function test_a_manifest_the_installer_check_refuses_is_drift_with_its_findings(): void
    {
        $this->tool('build-manifest.php', 0, 'scaffold-manifest.json is current (5 files).');
        $this->tool('check-manifest.php', 1, 'bin/semitexa: the file hashes to 1111, the manifest says 2222.');

        [$status, $display] = $this->sync(['--check' => true]);

        self::assertSame(1, $status, $display);
        self::assertStringContainsString('DRIFT installer manifest: check-manifest.php exited 1', $display);
        self::assertStringContainsString('bin/semitexa: the file hashes to 1111', $display);
    }

    public function test_tags_git_cannot_list_are_drift_not_an_installer_without_releases(): void
    {
        $this->tool('build-manifest.php', 0, 'scaffold-manifest.json is current (5 files).');
        $this->tool('check-manifest.php', 0, 'describes scaffold/');
        exec('rm -rf ' . escapeshellarg($this->root . '/packages/semitexa-installer/.git'));

        [$status, $display] = $this->sync(['--check' => true]);

        self::assertSame(1, $status, $display);
        self::assertStringContainsString('DRIFT installer manifest: could not check: git could not list the release tags', $display);
        // verify:accept-test-change step 7d: update:scaffold:rebuild is no longer run
        self::assertSame(['sibling scaffold:sync-docs', 'ran build-manifest.php --check'], $this->toolRuns(), 'the check did not run without the history it could not read');
    }

    public function test_a_check_without_the_installer_check_tool_is_drift(): void
    {
        $this->tool('build-manifest.php', 0, 'scaffold-manifest.json is current (5 files).');

        [$status, $display] = $this->sync(['--check' => true]);

        self::assertSame(1, $status, $display);
        self::assertStringContainsString('check-manifest.php is missing', $display);
    }

    /**
     * Step 7d: a workspace whose semitexa/update still has update:scaffold:rebuild
     * (one before 7c) does not have it run: the installer's manifest is the one
     * update reads, and the old command would write a manifest nobody reads.
     */
    public function test_an_older_updates_rebuild_command_is_never_run(): void
    {
        // verify:accept-test-change step 7c of one source for bin/semitexa removed update's copy; a refusing rebuild was drift, and now the command is not run at all, check or write
        $this->tool('build-manifest.php', 0, 'scaffold-manifest.json is current (5 files).');
        $this->tool('check-manifest.php', 0, 'describes scaffold/');

        [$status, $display] = $this->sync(['--check' => true], rebuildExit: 1);
        self::assertSame(0, $status, $display);
        self::assertStringContainsString('All scaffold copies match', $display);

        [$status, $display] = $this->sync([], rebuildExit: 1);
        self::assertSame(0, $status, $display);
        self::assertStringContainsString('and the installer manifest regenerated', $display);
        self::assertNotContains('update:scaffold:rebuild --check', $this->siblingRuns);
        self::assertNotContains('update:scaffold:rebuild', $this->siblingRuns);
        self::assertStringNotContainsString('update:scaffold:rebuild', implode("\n", $this->toolRuns()));
    }

    /** Step 4b of one source for bin/semitexa: ultimate's copies are neither required nor written. */
    public function test_ultimate_holds_no_copy_and_a_stale_one_is_left_alone(): void
    {
        $this->tool('build-manifest.php', 0, 'scaffold-manifest.json is current (5 files).');
        $this->tool('check-manifest.php', 0, 'describes scaffold/');

        [$status, $display] = $this->sync(['--check' => true]);
        self::assertSame(0, $status, $display);
        self::assertStringContainsString('All scaffold copies match', $display);
        self::assertStringNotContainsString('ultimate/', $display, 'no copy in ultimate is asked for');

        $this->write('packages/semitexa-ultimate/bin/semitexa', "# an old copy\n");
        [$status, $display] = $this->sync([]);
        self::assertSame(0, $status, $display);
        self::assertSame("# an old copy\n", file_get_contents($this->root . '/packages/semitexa-ultimate/bin/semitexa'), 'nor written: 4c deletes it');
        self::assertFileDoesNotExist($this->root . '/packages/semitexa-ultimate/Dockerfile');
    }

    /**
     * Step 2.5c: the installer's builder writes its manifest, after the docs
     * mirror, so it hashes the new agent docs; a write runs no check.
     */
    public function test_a_write_runs_the_installer_builder_after_the_docs_mirror(): void
    {
        // verify:accept-test-change step 7d: no update:scaffold:rebuild runs between the docs mirror and the builder
        $this->tool('build-manifest.php', 0, 'scaffold-manifest.json written (5 files).');
        $this->tool('check-manifest.php', 0, 'describes scaffold/');

        [$status, $display] = $this->sync([]);

        self::assertSame(0, $status, $display);
        self::assertSame(['sibling scaffold:sync-docs', 'ran build-manifest.php'], $this->toolRuns());
        self::assertStringContainsString('ok     installer manifest: build-manifest.php: scaffold-manifest.json written (5 files).', $display);
        self::assertMatchesRegularExpression('/Everything already in sync|Scaffold propagated/', $display, 'the write said how it ended');
    }

    /** A scaffold file with no policy row stops the installer's builder, and the sync with it. */
    public function test_a_write_the_installer_builder_refuses_fails_with_its_reason(): void
    {
        $this->tool('build-manifest.php', 2, 'scaffold/docker-compose.nats.yml has no policy row in resources/scaffold-policy.php');

        [$status, $display] = $this->sync([]);

        self::assertSame(1, $status, $display);
        self::assertStringContainsString('DRIFT installer manifest: build-manifest.php exited 2', $display);
        self::assertStringContainsString('docker-compose.nats.yml has no policy row', $display);
        self::assertStringContainsString('The installer could not build its manifest.', $display);
    }

    public function test_a_write_without_the_installer_build_tool_fails(): void
    {
        [$status, $display] = $this->sync([]);

        self::assertSame(1, $status, $display);
        self::assertStringContainsString('build-manifest.php is missing', $display);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{int, string}
     */
    private function sync(array $input, int $rebuildExit = 0): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->add($this->sibling('scaffold:sync-docs', 0));
        $application->add($this->sibling('update:scaffold:rebuild', $rebuildExit));
        // Semitexa's #[AsCommand] is read by its own registry, not by Symfony's constructor.
        $application->add((new ScaffoldSyncCommand())->setName('scaffold:sync'));
        $tester = new CommandTester($application->find('scaffold:sync'));
        $status = $tester->execute($input, ['interactive' => false, 'decorated' => false]);

        return [$status, preg_replace('/\s+\n/', "\n", $tester->getDisplay()) ?? $tester->getDisplay()];
    }

    private function sibling(string $name, int $exit): Command
    {
        $record = function (string $run): void {
            $this->siblingRuns[] = $run;
        };

        $log = $this->root . '/tool-runs.log';
        $record = function (string $run) use ($record, $log): void {
            $record($run);
            file_put_contents($log, 'sibling ' . explode(' ', $run)[0] . "\n", FILE_APPEND);
        };

        return new class ($name, $exit, $record) extends Command {
            /** @param \Closure(string): void $record */
            public function __construct(string $name, private readonly int $exit, private readonly \Closure $record)
            {
                parent::__construct($name);
            }

            protected function configure(): void
            {
                $this->addOption('check', null, InputOption::VALUE_NONE);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                ($this->record)(trim((string) $this->getName() . ($input->getOption('check') ? ' --check' : '')));

                return $this->exit;
            }
        };
    }

    /** A stand-in installer tool: logs how it ran, then answers $message with $exit. */
    private function tool(string $name, int $exit, string $message): void
    {
        $log = var_export($this->root . '/tool-runs.log', true);
        $stream = $exit === 0 ? 'STDOUT' : 'STDERR';
        $this->write('packages/semitexa-installer/tools/' . $name, sprintf(
            "<?php\nfile_put_contents(%s, 'ran ' . trim(basename(__FILE__) . ' ' . implode(' ', array_slice(\$argv, 1))) . \"\\n\", FILE_APPEND);\nfwrite(%s, %s . \"\\n\");\nexit(%d);\n",
            $log,
            $stream,
            var_export($message, true),
            $exit,
        ));
    }

    /** @return list<string> the siblings and installer tools, in the order they ran */
    private function toolRuns(): array
    {
        $log = $this->root . '/tool-runs.log';

        return is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $content);
    }
}
