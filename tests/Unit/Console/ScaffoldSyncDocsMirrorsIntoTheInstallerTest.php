<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Console\Command\ScaffoldSyncDocsCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Step 7b of one source for bin/semitexa: semitexa/installer ships the agent
 * docs to projects, so scaffold:sync-docs keeps its copies; from step 7d the
 * installer's are the only ones (ultimate's go in 7e).
 * Fable's review of the plan: without this leg the installer's copy goes
 * stale, and since update#130 that stale copy wins in a project.
 */
final class ScaffoldSyncDocsMirrorsIntoTheInstallerTest extends TestCase
{
    private string $root;
    private string|false $cwd = false;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sync-docs-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/packages/semitexa-ultimate', 0777, true);
        mkdir($this->root . '/packages/semitexa-installer/scaffold', 0777, true);
        foreach (ScaffoldSyncDocsCommand::MIRRORED_FILES as $file) {
            file_put_contents($this->root . '/' . $file, "> Edit root, then bin/semitexa scaffold:sync-docs.\n\n# {$file}\n");
        }
        $this->cwd = getcwd();
        chdir($this->root);
    }

    protected function tearDown(): void
    {
        if ($this->cwd !== false) {
            chdir($this->cwd);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function the_agent_docs_go_to_the_installer_only_and_readme_only_to_ultimate(): void
    {
        $tester = new CommandTester(new ScaffoldSyncDocsCommand());
        $exit = $tester->execute(['--json' => true], ['interactive' => false]);

        self::assertSame(0, $exit, $tester->getDisplay());
        foreach (ScaffoldSyncDocsCommand::INSTALLER_FILES as $doc) {
            self::assertFileEquals($this->root . '/' . $doc, $this->root . '/packages/semitexa-installer/scaffold/' . $doc);
            // Step 7d: ultimate's copies go in 7e; nothing writes them now.
            self::assertFileDoesNotExist($this->root . '/packages/semitexa-ultimate/' . $doc);
        }
        self::assertFileExists($this->root . '/packages/semitexa-ultimate/README.md');
        self::assertFileDoesNotExist($this->root . '/packages/semitexa-installer/scaffold/README.md', 'README.md has no policy row in the installer');
        self::assertSame(['README.md'], array_values(array_diff(ScaffoldSyncDocsCommand::MIRRORED_FILES, ScaffoldSyncDocsCommand::INSTALLER_FILES)));
    }

    /** Review of semitexa-dev#324: an installer-only sync no longer says it wrote into ultimate. */
    #[Test]
    public function an_installer_only_sync_says_where_it_wrote(): void
    {
        (new CommandTester(new ScaffoldSyncDocsCommand()))->execute([], ['interactive' => false]);
        file_put_contents($this->root . '/packages/semitexa-installer/scaffold/CLAUDE.md', "stale\n");

        $tester = new CommandTester(new ScaffoldSyncDocsCommand());
        $exit = $tester->execute([], ['interactive' => true]);

        self::assertSame(0, $exit);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('SYNCED: packages/semitexa-installer/scaffold/CLAUDE.md', $display);
        self::assertStringContainsString('1 file(s) synced from root to packages/semitexa-installer/scaffold.', $display);
        self::assertStringNotContainsString('synced from root to packages/semitexa-ultimate', $display);
    }

    #[Test]
    public function no_installer_scaffold_is_a_failure_not_a_clean_run(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root . '/packages/semitexa-installer'));
        $tester = new CommandTester(new ScaffoldSyncDocsCommand());

        self::assertSame(1, $tester->execute(['--json' => true], ['interactive' => false]));
        self::assertStringContainsString('packages/semitexa-installer/scaffold', $tester->getDisplay());
    }

    #[Test]
    public function a_stale_installer_copy_is_drift_under_check(): void
    {
        (new CommandTester(new ScaffoldSyncDocsCommand()))->execute([], ['interactive' => false]);
        file_put_contents($this->root . '/packages/semitexa-installer/scaffold/CLAUDE.md', "stale\n");

        $tester = new CommandTester(new ScaffoldSyncDocsCommand());
        $exit = $tester->execute(['--check' => true, '--json' => true], ['interactive' => false]);

        self::assertSame(1, $exit);
        $display = $tester->getDisplay();
        $report = json_decode(substr($display, (int) strpos($display, '{')), true);
        self::assertIsArray($report);
        self::assertSame(['packages/semitexa-installer/scaffold/CLAUDE.md'], $report['drift']);
        self::assertSame("stale\n", file_get_contents($this->root . '/packages/semitexa-installer/scaffold/CLAUDE.md'), 'check writes nothing');
    }
}
