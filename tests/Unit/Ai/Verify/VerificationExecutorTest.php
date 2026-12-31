<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\ProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\TestDatabase;
use Semitexa\Dev\Application\Service\Ai\Verify\TimedProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationExecutor;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class VerificationExecutorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-verify-exec-' . uniqid();
        mkdir($this->root . '/src', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function test_lint_target_passes_when_command_exits_zero(): void
    {
        $app = new Application();
        $app->add($this->fakeLintCommand('lint:fake', 0, "Linting...\n[OK] all checks pass\n"));

        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_LINT, 'lint:fake', 'r', [], commandName: 'lint:fake'),
        ]);
        $results = (new VerificationExecutor($app, $this->root, new RecordingProcessRunner()))->execute($plan);

        $this->assertCount(1, $results);
        $this->assertSame(VerificationResult::STATUS_PASS, $results[0]->status);
        $this->assertSame(0, $results[0]->exitCode);
        $this->assertStringContainsString('all checks pass', $results[0]->signal);
    }

    public function test_lint_target_fails_with_signal_line_from_output(): void
    {
        $app = new Application();
        $app->add($this->fakeLintCommand('lint:fake', 1, "Linting...\n[ERROR] missing handler\n"));

        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_LINT, 'lint:fake', 'r', [], commandName: 'lint:fake'),
        ]);
        $results = (new VerificationExecutor($app, $this->root, new RecordingProcessRunner()))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        $this->assertSame(1, $results[0]->exitCode);
        $this->assertStringContainsString('missing handler', $results[0]->signal);
    }

    public function test_lint_target_fails_when_command_not_registered(): void
    {
        // This used to assert SKIPPED, which is how five lints planned under a
        // stale semitexa: prefix went unrun for months while ai:verify kept
        // reporting pass. A planned gate that does not exist is a defect in the
        // plan; the run must go red, not quietly green.
        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_LINT, 'lint:nope', 'r', [], commandName: 'lint:nope'),
        ]);
        $results = (new VerificationExecutor(new Application(), $this->root, new RecordingProcessRunner()))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $results[0]->status);
        $this->assertSame(1, $results[0]->exitCode);
        $this->assertStringContainsString('not registered', $results[0]->signal);
    }

    public function test_lint_target_fails_when_the_command_throws(): void
    {
        $app = new Application();
        $app->add(new class extends Command {
            public function __construct()
            {
                parent::__construct('lint:explodes');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                throw new \RuntimeException('lint blew up');
            }
        });

        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_LINT, 'lint:explodes', 'r', [], commandName: 'lint:explodes'),
        ]);
        $results = (new VerificationExecutor($app, $this->root, new RecordingProcessRunner()))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $results[0]->status);
        $this->assertStringContainsString('lint blew up', $results[0]->signal);
    }

    public function test_syntax_target_invokes_php_l_against_real_file_path(): void
    {
        $rel = 'src/Sample.php';
        file_put_contents($this->root . '/' . $rel, "<?php\necho 1;\n");

        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => "No syntax errors detected in {$rel}"]);
        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_SYNTAX, "syntax:{$rel}", 'r', [$rel], filePath: $rel),
        ]);
        $results = (new VerificationExecutor(new Application(), $this->root, $runner, '/usr/bin/php-fake'))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_PASS, $results[0]->status);
        $this->assertSame('/usr/bin/php-fake', $runner->calls[0]['command'][0]);
        $this->assertSame('-l', $runner->calls[0]['command'][1]);
        $this->assertSame($this->root . '/' . $rel, $runner->calls[0]['command'][2]);
        $this->assertSame($this->root, $runner->calls[0]['cwd']);
    }

    public function test_js_syntax_target_runs_node_check_and_passes(): void
    {
        $rel = 'src/app.js';
        file_put_contents($this->root . '/' . $rel, "const a = 1;\n");
        $node = $this->fakeNode();

        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => '']);
        $results = (new VerificationExecutor(new Application(), $this->root, $runner, '/usr/bin/php-fake', nodeBinary: $node))
            ->execute($this->planWith([$this->syntaxTarget($rel)]));

        $this->assertSame(VerificationResult::STATUS_PASS, $results[0]->status);
        $this->assertSame([$node, '--no-experimental-detect-module', '--check', $this->root . '/' . $rel], $runner->calls[0]['command']);
        $this->assertCount(1, $runner->calls);
        $this->assertStringContainsString('classic script', $results[0]->signal);
    }

    public function test_js_that_is_not_a_classic_script_is_checked_as_a_module_from_an_mjs_copy(): void
    {
        // node 24's own module detection exits 0 on a broken ES module .js, so
        // the module grammar is checked explicitly, from an .mjs copy.
        $rel = 'src/app.js';
        file_put_contents($this->root . '/' . $rel, "export const a = 1;\n");
        $runner = new SequencedProcessRunner([
            ['exit' => 1, 'output' => "SyntaxError: Unexpected token 'export'"],
            ['exit' => 0, 'output' => ''],
        ]);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner, nodeBinary: $this->fakeNode()))
            ->execute($this->planWith([$this->syntaxTarget($rel)]));

        $this->assertSame(VerificationResult::STATUS_PASS, $results[0]->status);
        $this->assertStringContainsString('ES module', $results[0]->signal);
        $this->assertCount(2, $runner->calls);
        $copy = $runner->calls[1]['command'][2];
        $this->assertSame('--check', $runner->calls[1]['command'][1]);
        $this->assertStringEndsWith('.mjs', $copy);
        $this->assertSame("export const a = 1;\n", $runner->seen[1], 'the module check must read the same source');
        $this->assertFileDoesNotExist($copy, 'the staged copy is removed');
    }

    public function test_js_module_with_a_syntax_error_fails_with_the_module_error(): void
    {
        $rel = 'src/app.js';
        file_put_contents($this->root . '/' . $rel, "export const a = 1;\nfunction x( {\n");
        $runner = new SequencedProcessRunner([
            ['exit' => 1, 'output' => "SyntaxError: Unexpected token 'export'"],
            ['exit' => 1, 'output' => "@COPY@:2\n\nSyntaxError: Unexpected end of input\n\nNode.js v24.18.1\n"],
        ]);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner, nodeBinary: $this->fakeNode()))
            ->execute($this->planWith([$this->syntaxTarget($rel)]));

        $this->assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        $this->assertSame("{$rel}:2 SyntaxError: Unexpected end of input", $results[0]->signal);
    }

    public function test_classic_script_with_a_syntax_error_fails_with_the_script_error(): void
    {
        $rel = 'src/app.js';
        $abs = $this->root . '/' . $rel;
        file_put_contents($abs, "(function () {\n");
        $runner = new SequencedProcessRunner([
            ['exit' => 1, 'output' => "{$abs}:1\nSyntaxError: Unexpected end of input\n"],
            ['exit' => 1, 'output' => "@COPY@:1\nSyntaxError: Unexpected end of input (module)\n"],
        ]);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner, nodeBinary: $this->fakeNode()))
            ->execute($this->planWith([$this->syntaxTarget($rel)]));

        $this->assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        $this->assertSame("{$rel}:1 SyntaxError: Unexpected end of input", $results[0]->signal);
    }

    public function test_js_syntax_error_fails_with_location_and_error_not_the_node_version(): void
    {
        $rel = 'src/app.mjs';
        $abs = $this->root . '/' . $rel;
        file_put_contents($abs, "function x( {\n");
        $output = "{$abs}:2\n\n\n\nSyntaxError: Unexpected end of input\n    at wrapSafe (node:internal/modules/cjs/loader:1804:18)\n\nNode.js v24.18.1\n";

        $runner = new RecordingProcessRunner(['exit' => 1, 'output' => $output]);
        $results = (new VerificationExecutor(new Application(), $this->root, $runner, nodeBinary: $this->fakeNode()))
            ->execute($this->planWith([$this->syntaxTarget($rel)]));

        $this->assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        $this->assertSame("{$rel}:2 SyntaxError: Unexpected end of input", $results[0]->signal);
    }

    public function test_js_syntax_without_node_is_incomplete_never_a_pass(): void
    {
        // A gate that cannot check must not pass: no node means the file was
        // not read, and the verdict has to say so.
        $rel = 'src/app.js';
        file_put_contents($this->root . '/' . $rel, "const a = 1;\n");

        $runner = new RecordingProcessRunner();
        $results = (new VerificationExecutor(new Application(), $this->root, $runner, nodeBinary: $this->root . '/no-such-node'))
            ->execute($this->planWith([$this->syntaxTarget($rel)]));

        $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $results[0]->status);
        $this->assertTrue($results[0]->required);
        $this->assertFalse($results[0]->completed());
        $this->assertStringContainsString('NOT checked', $results[0]->signal);
        $this->assertSame([], $runner->calls);
    }

    /**
     * Against the REAL node, because the defect being pinned is node's: on
     * node 24 `node --check broken-esm.js` exits 0. A stubbed runner cannot
     * notice the day that behaviour moves under this check.
     */
    public function test_real_node_fails_a_broken_es_module_js_and_passes_valid_ones(): void
    {
        $shell = new \Semitexa\Dev\Application\Service\Ai\Verify\ShellProcessRunner();
        $executor = new VerificationExecutor(new Application(), $this->root, $shell);
        $hasNode = (new \Semitexa\Dev\Application\Service\Ai\Verify\JavaScriptSyntaxCheck($shell, $this->root))->resolveNodeBinary() !== null;

        $cases = [
            'src/esm-broken.js'   => ["export const a = 1;\nfunction x( {\n", VerificationResult::STATUS_FAIL],
            'src/classic-broken.js' => ["(function () {\n", VerificationResult::STATUS_FAIL],
            'src/esm-ok.js'       => ["import { b } from './b.js';\nexport const a = b;\n", VerificationResult::STATUS_PASS],
            'src/classic-ok.js'   => ["(function () { window.x = 1; })();\n", VerificationResult::STATUS_PASS],
            'src/module-broken.mjs' => ["export const = 1;\n", VerificationResult::STATUS_FAIL],
        ];
        $targets = [];
        foreach ($cases as $rel => [$source]) {
            file_put_contents($this->root . '/' . $rel, $source);
            $targets[] = $this->syntaxTarget($rel);
        }

        $results = $executor->execute($this->planWith($targets));

        if (!$hasNode) {
            // Without node nothing was read, and nothing may claim otherwise.
            foreach ($results as $result) {
                $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status, $result->signal);
            }

            return;
        }
        foreach (array_keys($cases) as $i => $rel) {
            $this->assertSame($cases[$rel][1], $results[$i]->status, "{$rel}: {$results[$i]->signal}");
        }
        $this->assertStringContainsString('SyntaxError', $results[0]->signal);
        $this->assertStringStartsWith('src/esm-broken.js:', $results[0]->signal);
    }

    private function syntaxTarget(string $rel): VerificationTarget
    {
        return new VerificationTarget(VerificationTarget::TYPE_SYNTAX, "syntax:{$rel}", 'r', [$rel], filePath: $rel);
    }

    private function fakeNode(): string
    {
        $node = $this->root . '/fake-node';
        file_put_contents($node, "#!/bin/sh\nexit 0\n");
        chmod($node, 0755);

        return $node;
    }

    public function test_syntax_target_incomplete_when_file_missing(): void
    {
        $runner = new RecordingProcessRunner();
        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_SYNTAX, 'syntax:gone.php', 'r', ['gone.php'], filePath: 'gone.php'),
        ]);
        $results = (new VerificationExecutor(new Application(), $this->root, $runner))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $results[0]->status);
        $this->assertStringContainsString('no longer exists', $results[0]->signal);
        $this->assertSame([], $runner->calls);
    }

    public function test_phpunit_target_incomplete_without_binary(): void
    {
        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_PHPUNIT, 'phpunit:X', 'r', [], testFilter: 'XTest'),
        ]);
        $results = (new VerificationExecutor(new Application(), $this->root, new RecordingProcessRunner()))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $results[0]->status);
        $this->assertStringContainsString('phpunit binary not found', $results[0]->signal);
    }

    /**
     * An executor whose PHPUnit targets name their databases here, not from the
     * process env: the suite's other tests set and clear APP_ENV, and under
     * test:run DB_DATABASE is the test database, so an ambient read refused
     * (both names the same) or passed depending on what ran before.
     */
    private function phpunitExecutor(ProcessRunner $runner): VerificationExecutor
    {
        return new VerificationExecutor(
            new Application(),
            $this->root,
            $runner,
            testDatabase: new TestDatabase(new Application(), $this->root, $runner, liveDatabase: 'semitexa', testDatabase: 'semitexa_test', driver: 'mysql'),
        );
    }

    public function test_phpunit_target_runs_with_filter_when_binary_present(): void
    {
        $bin = $this->root . '/vendor/bin';
        mkdir($bin, 0755, true);
        $binFile = $bin . '/phpunit';
        file_put_contents($binFile, "#!/bin/sh\nexit 0\n");
        chmod($binFile, 0755);

        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => "OK (3 tests, 5 assertions)"]);
        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_PHPUNIT, 'phpunit:Foo', 'r', [], testFilter: 'FooTest'),
        ]);
        $results = $this->phpunitExecutor($runner)->execute($plan);

        $this->assertSame(VerificationResult::STATUS_PASS, $results[0]->status);
        $this->assertContains('--filter', $runner->calls[0]['command']);
        $this->assertContains('FooTest', $runner->calls[0]['command']);
        $this->assertContains('DB_DATABASE=semitexa_test', $runner->calls[0]['command'], 'a PHPUnit target runs on the test database');
        $this->assertContains('APP_ENV=test', $runner->calls[0]['command']);
    }

    public function test_phpunit_target_passes_file_path_positionally_when_planner_supplies_it(): void
    {
        $bin = $this->root . '/vendor/bin';
        mkdir($bin, 0755, true);
        $binFile = $bin . '/phpunit';
        file_put_contents($binFile, "#!/bin/sh\nexit 0\n");
        chmod($binFile, 0755);
        mkdir($this->root . '/packages/foo/tests', 0755, true);
        file_put_contents($this->root . '/packages/foo/tests/FooTest.php', '<?php class FooTest {}');

        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => 'OK (1 test, 1 assertion)']);
        $plan = $this->planWith([
            new VerificationTarget(
                VerificationTarget::TYPE_PHPUNIT,
                'phpunit:Foo',
                'r',
                [],
                filePath: 'packages/foo/tests/FooTest.php',
                testFilter: 'FooTest',
            ),
        ]);
        $this->phpunitExecutor($runner)->execute($plan);

        $this->assertContains('packages/foo/tests/FooTest.php', $runner->calls[0]['command']);
    }

    public function test_phpunit_target_fails_when_no_tests_executed_despite_zero_exit(): void
    {
        $bin = $this->root . '/vendor/bin';
        mkdir($bin, 0755, true);
        $binFile = $bin . '/phpunit';
        file_put_contents($binFile, "#!/bin/sh\nexit 0\n");
        chmod($binFile, 0755);

        $runner = new RecordingProcessRunner([
            'exit' => 0,
            'output' => "PHPUnit 10.5.x by Sebastian Bergmann.\n\nNo tests executed!\n",
        ]);
        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_PHPUNIT, 'phpunit:Foo', 'r', [], testFilter: 'FooTest'),
        ]);
        $results = $this->phpunitExecutor($runner)->execute($plan);

        $this->assertNotContains('--no-output', $runner->calls[0]['command']);
        $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $results[0]->status);
        $this->assertStringContainsString('matched no tests', $results[0]->signal);
    }

    public function test_phpunit_target_runs_on_directory_without_filter_when_planner_supplies_dir_only(): void
    {
        // Phase 6f.5: fixture-suite targets carry a directory in
        // `filePath` and no `testFilter`. The executor must run
        // `phpunit <dir>` (no `--filter`) so phpunit walks the whole
        // sub-tree and resolves any cross-file helper class
        // declarations sibling tests rely on.
        $bin = $this->root . '/vendor/bin';
        mkdir($bin, 0755, true);
        $binFile = $bin . '/phpunit';
        file_put_contents($binFile, "#!/bin/sh\nexit 0\n");
        chmod($binFile, 0755);
        mkdir($this->root . '/packages/foo/tests/Unit/Resource', 0755, true);

        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => 'OK (3 tests, 5 assertions)']);
        $plan = $this->planWith([
            new VerificationTarget(
                VerificationTarget::TYPE_PHPUNIT,
                'phpunit:packages/foo/tests/Unit/Resource',
                'fixture changed — running enclosing suite',
                [],
                filePath: 'packages/foo/tests/Unit/Resource',
                testFilter: null,
            ),
        ]);
        $results = $this->phpunitExecutor($runner)->execute($plan);

        $this->assertSame(VerificationResult::STATUS_PASS, $results[0]->status);
        $this->assertNotContains('--filter', $runner->calls[0]['command'], 'directory-scoped target must not pass --filter');
        $this->assertContains('packages/foo/tests/Unit/Resource', $runner->calls[0]['command']);
    }

    /**
     * tk-verify-stops-a-slow-suite-after-two-minutes: a suite of three minutes that passes was stopped at two on every
     * run, so its commit could never be pushed. One file is still stopped there: that long, it hangs.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['packages/foo/tests/Integration', null, 600.0])]
    #[\PHPUnit\Framework\Attributes\TestWith(['packages/foo/tests/Integration/FooTest.php', 'FooTest', null])]
    #[\PHPUnit\Framework\Attributes\TestWith([null, 'FooTest', null])]
    public function test_a_whole_suite_is_given_more_time_than_one_test(?string $path, ?string $filter, ?float $given): void
    {
        mkdir($this->root . '/vendor/bin', 0755, true);
        file_put_contents($this->root . '/vendor/bin/phpunit', "#!/bin/sh\nexit 0\n");
        chmod($this->root . '/vendor/bin/phpunit', 0755);
        mkdir($this->root . '/packages/foo/tests/Integration', 0755, true);
        file_put_contents($this->root . '/packages/foo/tests/Integration/FooTest.php', '<?php');
        $shell = new class () implements TimedProcessRunner {
            /** @var list<?float> */
            public array $given = [];

            public function run(array $command, string $cwd): array
            {
                $this->given[] = null;

                return ['exit' => 0, 'output' => 'OK (1 test, 1 assertion)'];
            }

            public function runFor(float $seconds, array $command, string $cwd): array
            {
                $this->given[] = $seconds;

                return ['exit' => 0, 'output' => 'OK (1 test, 1 assertion)'];
            }
        };
        // As the command runs it: through the runner that writes the receipt.
        $recorder = new \Semitexa\Dev\Application\Service\Ai\Verify\Receipt\RecordingProcessRunner($shell);

        $results = $this->phpunitExecutor($recorder)->execute($this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_PHPUNIT, 'phpunit:foo', 'r', [], filePath: $path, testFilter: $filter),
        ]));

        self::assertSame(VerificationResult::STATUS_PASS, $results[0]->status);
        self::assertSame([$given], $shell->given);
        self::assertCount(1, $recorder->calls(), 'and the receipt names it');
    }

    public function test_phpunit_directory_target_incomplete_when_directory_missing(): void
    {
        $bin = $this->root . '/vendor/bin';
        mkdir($bin, 0755, true);
        $binFile = $bin . '/phpunit';
        file_put_contents($binFile, "#!/bin/sh\nexit 0\n");
        chmod($binFile, 0755);

        $runner = new RecordingProcessRunner();
        $plan = $this->planWith([
            new VerificationTarget(
                VerificationTarget::TYPE_PHPUNIT,
                'phpunit:vanished/dir',
                'r',
                [],
                filePath: 'vanished/dir',
                testFilter: null,
            ),
        ]);
        $results = (new VerificationExecutor(new Application(), $this->root, $runner))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $results[0]->status);
        $this->assertStringContainsString('no longer exists', $results[0]->signal);
        $this->assertSame([], $runner->calls);
    }

    public function test_unknown_target_type_is_incomplete(): void
    {
        $plan = $this->planWith([
            new VerificationTarget('mystery', 'mystery:1', 'r', []),
        ]);
        $results = (new VerificationExecutor(new Application(), $this->root, new RecordingProcessRunner()))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_INCOMPLETE, $results[0]->status);
    }

    // ---- skill_copies ---------------------------------------------------

    public function test_skill_copies_passes_when_the_sync_check_exits_zero(): void
    {
        $this->writeSkillsSyncFixture();
        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => "All copies match.\n"]);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner))
            ->execute($this->planWith([$this->skillCopiesTarget()]));

        self::assertSame(VerificationResult::STATUS_PASS, $results[0]->status);
    }

    public function test_skill_copies_fails_and_names_the_canonical_directory_on_drift(): void
    {
        $this->writeSkillsSyncFixture();
        $runner = new RecordingProcessRunner([
            'exit' => 1,
            'output' => "DRIFT  ~/.codex/skills/codereview/scripts/pr-reply.sh\n\n1 file(s) out of sync.\n",
        ]);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner))
            ->execute($this->planWith([$this->skillCopiesTarget()]));

        self::assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        self::assertStringContainsString('DRIFT', $results[0]->signal);
        // The operator has to be told where to edit, or the obvious move is to
        // fix the copy the message just named - which is exactly the mistake.
        self::assertStringContainsString('packages/semitexa-dev/resources/skills/', $results[0]->signal);
        self::assertStringContainsString('bin/skills-sync.sh', $results[0]->signal);
    }

    public function test_skill_copies_invokes_the_project_script_with_check(): void
    {
        $this->writeSkillsSyncFixture();
        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => '']);

        (new VerificationExecutor(new Application(), $this->root, $runner))
            ->execute($this->planWith([$this->skillCopiesTarget()]));

        self::assertCount(1, $runner->calls);
        self::assertSame(
            $this->root . '/packages/semitexa-dev/resources/skills-sync.sh',
            $runner->calls[0]['command'][0],
        );
        self::assertSame('--check', $runner->calls[0]['command'][1]);
    }

    /**
     * The release gates on the ROOT phpstan baseline. phpstan-sync.sh --check
     * was written to catch a root copy that drifted from the versioned one, and
     * nothing ran it.
     */
    public function test_phpstan_copies_runs_its_own_script_and_fails_on_drift(): void
    {
        $dir = $this->root . '/packages/semitexa-dev/resources';
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/phpstan-sync.sh', "#!/usr/bin/env bash\nexit 0\n");
        chmod($dir . '/phpstan-sync.sh', 0755);
        $runner = new RecordingProcessRunner(['exit' => 1, 'output' => "DRIFT  phpstan-baseline.neon\n"]);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner))->execute($this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_SKILL_COPIES, 'phpstan_copies:project', 'r', [], filePath: 'packages/semitexa-dev/resources/phpstan-sync.sh'),
        ]));

        self::assertSame($dir . '/phpstan-sync.sh', $runner->calls[0]['command'][0]);
        self::assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        self::assertStringStartsWith('phpstan_copies → ', $results[0]->signal);
        self::assertStringContainsString('phpstan-baseline.neon', $results[0]->signal);
    }

    /**
     * The canonical shelf exists but the script is gone: a broken workspace,
     * not a consumer project — the copy gate must not read that as green.
     */
    public function test_a_copy_guard_fails_when_the_workspace_lost_its_script(): void
    {
        mkdir($this->root . '/packages/semitexa-dev/resources', 0755, true);
        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => '']);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner))->execute($this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_SKILL_COPIES, 'phpstan_copies:project', 'r', [], filePath: 'packages/semitexa-dev/resources/phpstan-sync.sh'),
        ]));

        self::assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        self::assertStringContainsString('missing from the authoring workspace', $results[0]->signal);
    }

    public function test_skill_copies_skips_when_the_project_has_no_sync_script(): void
    {
        // A consumer install: semitexa/dev sits in vendor/, so walking up from
        // the executor's own file would find a script there and run it against a
        // root with no packages/ — the script would exit non-zero and the gate
        // would fail a project that has nothing to keep in sync. No fixture is
        // written here, so the project-relative path is genuinely absent.
        $runner = new RecordingProcessRunner(['exit' => 1, 'output' => 'should never run']);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner))
            ->execute($this->planWith([$this->skillCopiesTarget()]));

        self::assertSame(VerificationResult::STATUS_SKIPPED, $results[0]->status);
        self::assertSame([], $runner->calls, 'nothing may be executed when the script is absent');
    }

    public function test_skill_copies_fails_when_the_canonical_script_is_not_executable(): void
    {
        // Present but unrunnable must not read as "nothing to check" — that is a
        // gate switching itself off while the run stays green.
        $this->writeSkillsSyncFixture(executable: false);
        $runner = new RecordingProcessRunner(['exit' => 0, 'output' => '']);

        $results = (new VerificationExecutor(new Application(), $this->root, $runner))
            ->execute($this->planWith([$this->skillCopiesTarget()]));

        self::assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        self::assertStringContainsString('not executable', $results[0]->signal);
        self::assertStringContainsString('chmod +x', $results[0]->signal);
        self::assertSame([], $runner->calls, 'an unrunnable script must not be executed');
    }

    private function writeSkillsSyncFixture(bool $executable = true): void
    {
        $dir = $this->root . '/packages/semitexa-dev/resources';
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/skills-sync.sh', "#!/usr/bin/env bash\nexit 0\n");
        chmod($dir . '/skills-sync.sh', $executable ? 0755 : 0644);
    }

    private function skillCopiesTarget(): VerificationTarget
    {
        return new VerificationTarget(
            VerificationTarget::TYPE_SKILL_COPIES,
            'skill_copies:project',
            'r',
            [],
        );
    }

    /**
     * @param list<VerificationTarget> $targets
     */
    /**
     * REGRESSION (semitexa-dev#73). A consumer project installs semitexa/dev, so
     * scaffold:sync is always FOUND there — and then refuses, because it needs the
     * installer scaffold only the authoring workspace has. It signals that refusal
     * with exit 1, the same code it uses for real drift, so the refusal was
     * reported as drift. `bin/semitexa update` replaces bin/semitexa as an ordinary
     * scaffold-sync action, and bin/semitexa is one of the paths that schedules
     * this target, so the first ai:verify after any framework update was red in
     * every consumer project.
     */
    public function test_scaffold_drift_is_skipped_when_there_is_no_installer_scaffold(): void
    {
        $app = new Application();
        // Present and failing, exactly as the real command behaves outside the
        // authoring workspace. If the guard is removed, this becomes a FAIL.
        $app->add($this->fakeScaffoldSyncCommand(1, "[ERROR] Installer scaffold not found\n"));

        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_SCAFFOLD_DRIFT, 'scaffold_drift:project', 'r', []),
        ]);
        $results = (new VerificationExecutor($app, $this->root, new RecordingProcessRunner()))->execute($plan);

        $this->assertCount(1, $results);
        $this->assertSame(VerificationResult::STATUS_SKIPPED, $results[0]->status);
        $this->assertStringContainsString('no installer scaffold', $results[0]->signal);
    }

    /** The skip is about absence only — a present scaffold still reports drift. */
    public function test_scaffold_drift_still_fails_in_the_authoring_workspace(): void
    {
        mkdir($this->root . '/packages/semitexa-installer/scaffold', 0755, true);

        $app = new Application();
        $app->add($this->fakeScaffoldSyncCommand(1, "DRIFT Dockerfile\n"));

        $plan = $this->planWith([
            new VerificationTarget(VerificationTarget::TYPE_SCAFFOLD_DRIFT, 'scaffold_drift:project', 'r', []),
        ]);
        $results = (new VerificationExecutor($app, $this->root, new RecordingProcessRunner()))->execute($plan);

        $this->assertSame(VerificationResult::STATUS_FAIL, $results[0]->status);
        $this->assertStringContainsString('DRIFT', $results[0]->signal);
    }

    /** scaffold:sync takes --check; a stand-in has to accept it or the executor's input is rejected. */
    private function fakeScaffoldSyncCommand(int $exit, string $output): Command
    {
        return new class($exit, $output) extends Command {
            public function __construct(private readonly int $exit, private readonly string $output) {
                parent::__construct('scaffold:sync');
            }
            protected function configure(): void {
                $this->addOption('check', null, InputOption::VALUE_NONE);
            }
            protected function execute(InputInterface $input, OutputInterface $sink): int {
                $sink->write($this->output);
                return $this->exit;
            }
        };
    }

    private function planWith(array $targets): VerificationPlan
    {
        return new VerificationPlan(
            scope: VerificationPlan::SCOPE_STANDARD,
            effectiveScope: VerificationPlan::SCOPE_STANDARD,
            changedFiles: [new ChangedFile('whatever.php', ChangedFile::KIND_PHP_OTHER)],
            targets: $targets,
        );
    }

    private function fakeLintCommand(string $name, int $exit, string $output): Command
    {
        return new class($name, $exit, $output) extends Command {
            public function __construct(string $name, private readonly int $exit, private readonly string $output) {
                parent::__construct($name);
            }
            protected function execute(InputInterface $input, OutputInterface $sink): int {
                $sink->write($this->output);
                return $this->exit;
            }
        };
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

final class RecordingProcessRunner implements ProcessRunner
{
    /** @var list<array{command: list<string>, cwd: string}> */
    public array $calls = [];

    public function __construct(private readonly array $stub = ['exit' => 0, 'output' => ''])
    {
    }

    public function run(array $command, string $cwd): array
    {
        $this->calls[] = ['command' => $command, 'cwd' => $cwd];
        return $this->stub;
    }
}

/** Answers each call with the next stub; `@COPY@` is replaced by the file the call was given. */
final class SequencedProcessRunner implements ProcessRunner
{
    /** @var list<array{command: list<string>, cwd: string}> */
    public array $calls = [];

    /** @var list<string|false> what the checked file held at the moment of each call */
    public array $seen = [];

    /** @param list<array{exit: int, output: string}> $stubs */
    public function __construct(private array $stubs)
    {
    }

    public function run(array $command, string $cwd): array
    {
        $this->calls[] = ['command' => $command, 'cwd' => $cwd];
        $file = $command[count($command) - 1];
        $this->seen[] = @file_get_contents($file);
        $stub = array_shift($this->stubs) ?? ['exit' => 0, 'output' => ''];
        $stub['output'] = str_replace('@COPY@', $file, $stub['output']);

        return $stub;
    }
}
