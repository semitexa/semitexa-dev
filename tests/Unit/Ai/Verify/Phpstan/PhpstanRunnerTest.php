<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Phpstan;

use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\PhpstanRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\PhpstanRunResult;
use Semitexa\Dev\Application\Service\Ai\Verify\ProcessRunner;

class PhpstanRunnerTest extends TestCase
{
    public function test_clean_phpstan_output_yields_pass_with_zero_diagnostics(): void
    {
        $cleanJson = json_encode([
            'totals' => ['errors' => 0, 'file_errors' => 0],
            'files'  => new \stdClass(),
            'errors' => [],
        ]);

        $runner = $this->runnerWithFakeProcess(0, (string) $cleanJson);
        $result = $runner->run(['packages/foo/src/Foo.php']);

        $this->assertSame(PhpstanRunResult::STATUS_PASS, $result->status);
        $this->assertSame([], $result->diagnostics);
    }

    public function test_phpstan_message_is_re_emitted_with_identifier_verbatim(): void
    {
        // Mirrors the real `semitexa.injectionViaConstructor` shape — the
        // identifier must flow through verbatim so NDJSON consumers can route
        // on the same key the project's `composer phpstan` uses.
        $json = json_encode([
            'totals' => ['errors' => 0, 'file_errors' => 1],
            'files'  => [
                '/var/www/html/packages/semitexa-api/src/Application/Console/Command/DumpOpenApiCommand.php' => [
                    'errors'   => 1,
                    'messages' => [
                        [
                            'message'    => 'Constructor injection is not the DI channel on container-managed Foo. ...',
                            'line'       => 26,
                            'ignorable'  => true,
                            'identifier' => 'semitexa.injectionViaConstructor',
                            'tip'        => null,
                        ],
                    ],
                ],
            ],
            'errors' => [],
        ]);

        $runner = $this->runnerWithFakeProcess(1, (string) $json, projectRoot: '/var/www/html');
        $result = $runner->run(['packages/semitexa-api/src/Application/Console/Command/DumpOpenApiCommand.php']);

        $this->assertSame(PhpstanRunResult::STATUS_FAIL, $result->status);
        $this->assertCount(1, $result->diagnostics);
        $diag = $result->diagnostics[0];
        $this->assertSame('phpstan_di', $diag['check']);
        $this->assertSame('error', $diag['severity']);
        $this->assertSame('semitexa.injectionViaConstructor', $diag['rule']);
        $this->assertSame('semitexa.injectionViaConstructor', $diag['identifier']);
        $this->assertSame(
            'packages/semitexa-api/src/Application/Console/Command/DumpOpenApiCommand.php',
            $diag['path'],
        );
        $this->assertSame(26, $diag['line']);
        $this->assertStringContainsString('Constructor injection', (string) $diag['message']);
        $this->assertStringContainsString('#[InjectAsReadonly]', (string) $diag['suggested_fix']);
    }

    public function test_a_semitexa_rule_rationale_reaches_the_violation_and_the_signal(): void
    {
        // The rule attaches its RATIONALE as the PHPStan tip; ai:verify must
        // forward it where the agent reads: the violation and the one-line signal.
        $why = 'Why: the container never passes constructor parameters. Learned 2026-04-30: 18 legacy classes.';
        $json = json_encode([
            'totals' => ['errors' => 0, 'file_errors' => 2],
            'files'  => [
                '/var/www/html/src/Foo.php' => [
                    'errors'   => 2,
                    'messages' => [
                        ['message' => 'Constructor injection on Foo.', 'line' => 7, 'ignorable' => true, 'identifier' => 'semitexa.injectionViaConstructor', 'tip' => $why],
                        ['message' => 'Class Bar not found.', 'line' => 9, 'ignorable' => true, 'identifier' => 'class.notFound', 'tip' => 'Learn more at https://phpstan.org/user-guide/discovering-symbols'],
                    ],
                ],
            ],
            'errors' => [],
        ]);

        $result = $this->runnerWithFakeProcess(1, (string) $json, projectRoot: '/var/www/html')->run(['src/Foo.php']);

        $this->assertSame($why, $result->diagnostics[0]['rationale']);
        $this->assertSame($why, $result->diagnostics[0]['tip']);
        $this->assertSame('semitexa.brokenFqcn', $result->diagnostics[1]['identifier']);
        $this->assertSame('', $result->diagnostics[1]['rationale'], 'a PHPStan help link is not the history of a rule');
        $this->assertSame('phpstan_di → 2 violation(s); first: semitexa.injectionViaConstructor src/Foo.php — ' . $why, $result->rawSignal);
    }

    public function test_static_container_access_identifier_is_recognised(): void
    {
        $json = json_encode([
            'totals' => ['errors' => 0, 'file_errors' => 1],
            'files'  => [
                '/root/Foo.php' => [
                    'errors'   => 1,
                    'messages' => [
                        [
                            'message'    => 'Static ContainerFactory:: access is forbidden in application code (App\\Foo). Use #[InjectAs*] property injection instead.',
                            'line'       => 12,
                            'identifier' => 'semitexa.staticContainerAccess',
                        ],
                    ],
                ],
            ],
            'errors' => [],
        ]);

        $runner = $this->runnerWithFakeProcess(1, (string) $json, projectRoot: '/root');
        $result = $runner->run(['Foo.php']);

        $this->assertSame(PhpstanRunResult::STATUS_FAIL, $result->status);
        $this->assertSame('semitexa.staticContainerAccess', $result->diagnostics[0]['identifier']);
        $this->assertStringContainsString('ContainerFactory::', (string) $result->diagnostics[0]['suggested_fix']);
    }

    public function test_top_level_phpstan_errors_are_propagated(): void
    {
        $json = json_encode([
            'totals' => ['errors' => 1, 'file_errors' => 0],
            'files'  => new \stdClass(),
            'errors' => ['Configuration option foo is not defined.'],
        ]);

        $runner = $this->runnerWithFakeProcess(1, (string) $json);
        $result = $runner->run(['Foo.php']);

        $this->assertSame(PhpstanRunResult::STATUS_ERROR, $result->status);
        $this->assertCount(1, $result->diagnostics);
        $this->assertSame('phpstan.error', $result->diagnostics[0]['identifier']);
    }

    /**
     * PHPStan's cache lives in sys_get_temp_dir()/phpstan, shared by every
     * user: one run as root left it 0755 and the gate errored for everyone
     * else until the container was recreated (2026-10-02).
     */
    public function test_phpstan_runs_with_a_temp_dir_of_its_own_user(): void
    {
        $process = new class implements ProcessRunner {
            /** @var list<string> */
            public array $command = [];
            public function run(array $command, string $cwd): array
            {
                $this->command = $command;
                return ['exit' => 0, 'output' => (string) json_encode(['totals' => ['errors' => 0, 'file_errors' => 0], 'files' => new \stdClass(), 'errors' => []])];
            }
        };
        (new PhpstanRunner(projectRoot: '/var/www/html', processRunner: $process, phpstanBinary: __FILE__, configPath: __FILE__))->run(['Foo.php']);

        $uid = PhpstanRunner::processUid(function_exists('posix_geteuid'));
        $this->assertSame('env', $process->command[0]);
        // The per-uid directory, or a private suffixed one when someone else got there first.
        $this->assertMatchesRegularExpression('~^TMPDIR=' . preg_quote(sys_get_temp_dir() . '/semitexa-phpstan-' . $uid, '~') . '(-[0-9a-f]{8})?$~', $process->command[1]);
        $this->assertSame([__FILE__, 'analyse'], array_slice($process->command, 2, 2));
        $tmpDir = substr($process->command[1], strlen('TMPDIR='));
        $this->assertSame($uid, fileowner($tmpDir));
        $this->assertSame(0700, fileperms($tmpDir) & 0777, 'nobody else writes into it, nobody else is locked out of theirs');
    }

    public function test_without_posix_the_uid_is_the_process_not_the_script_owner(): void
    {
        // getmyuid() names the owner of the running script: under another user
        // (root in the container, a second developer) it chose a directory
        // that user could not write (review of dev#126).
        $probe = tempnam(sys_get_temp_dir(), 'uid-owner-');
        $owner = fileowner($probe);
        unlink($probe);

        $this->assertSame($owner, PhpstanRunner::processUid(false));
        if (function_exists('posix_geteuid')) {
            $this->assertSame($owner, PhpstanRunner::processUid(true));
        }
    }

    public function test_a_per_uid_dir_someone_else_owns_is_not_reused(): void
    {
        // Another user created semitexa-phpstan-<uid> first: PHPStan could not
        // write its cache there (review of dev#126). Simulated by asking for a
        // uid that does not own the directory this process creates.
        $base = sys_get_temp_dir() . '/phpstan-tmpdir-test-' . bin2hex(random_bytes(4));
        mkdir($base, 0700);
        $own = (int) fileowner($base);
        $foreign = $own + 4242;
        mkdir($base . '/semitexa-phpstan-' . $foreign, 0700);

        try {
            $dir = PhpstanRunner::tmpDir($base, $foreign);
            $this->assertNotNull($dir);
            $this->assertNotSame($base . '/semitexa-phpstan-' . $foreign, $dir);
            $this->assertMatchesRegularExpression('~^' . preg_quote($base, '~') . '/semitexa-phpstan-' . $foreign . '-[0-9a-f]{8}$~', $dir);
            $this->assertSame($own, fileowner($dir));
            $this->assertSame(0700, fileperms($dir) & 0777);

            $this->assertSame($base . '/semitexa-phpstan-' . $own, PhpstanRunner::tmpDir($base, $own), 'its own directory is reused');
        } finally {
            exec('rm -rf ' . escapeshellarg($base));
        }
    }

    public function test_an_own_per_uid_dir_open_to_others_is_not_reused(): void
    {
        // Others could replace the result cache in a 0777 directory (review of dev#126).
        $base = sys_get_temp_dir() . '/phpstan-tmpdir-test-' . bin2hex(random_bytes(4));
        mkdir($base, 0700);
        $own = (int) fileowner($base);
        $open = $base . '/semitexa-phpstan-' . $own;
        mkdir($open);
        chmod($open, 0777);

        try {
            $dir = PhpstanRunner::tmpDir($base, $own);
            $this->assertMatchesRegularExpression('~^' . preg_quote($open, '~') . '-[0-9a-f]{8}$~', (string) $dir);
            $this->assertSame(0700, fileperms((string) $dir) & 0777);
        } finally {
            exec('rm -rf ' . escapeshellarg($base));
        }
    }

    public function test_no_temp_dir_at_all_is_null_not_an_unusable_path(): void
    {
        // A base nothing can be created under (a regular file): returning the
        // unusable per-uid path handed PHPStan a TMPDIR it could not write.
        $base = (string) tempnam(sys_get_temp_dir(), 'phpstan-base-');

        try {
            $this->assertNull(PhpstanRunner::tmpDir($base, (int) fileowner($base)));
        } finally {
            unlink($base);
        }
    }

    public function test_unparseable_output_is_reported_as_error(): void
    {
        $runner = $this->runnerWithFakeProcess(0, "not JSON at all\nsome garbage\n");
        $result = $runner->run(['Foo.php']);

        $this->assertSame(PhpstanRunResult::STATUS_ERROR, $result->status);
        $this->assertSame([], $result->diagnostics);
        $this->assertStringContainsString('not valid JSON', $result->rawSignal);
    }

    /** What the process said is shown in one line, cut between two letters. */
    public function test_a_long_unparseable_output_is_cut_between_two_letters(): void
    {
        $result = $this->runnerWithFakeProcess(0, 'a' . str_repeat('х', 200))->run(['Foo.php']);

        $this->assertSame('phpstan output was not valid JSON: a' . str_repeat('х', 118) . '...', $result->rawSignal);
    }

    public function test_empty_path_list_returns_immediate_pass(): void
    {
        $process = new class implements ProcessRunner {
            public bool $called = false;
            public function run(array $command, string $cwd): array
            {
                $this->called = true;
                return ['exit' => 0, 'output' => '{}'];
            }
        };
        $runner = new PhpstanRunner(
            projectRoot: '/var/www/html',
            processRunner: $process,
            phpstanBinary: '/var/www/html/vendor/bin/phpstan-fake',
            configPath: __FILE__, // any extant file — just to satisfy the existence check
        );

        $result = $runner->run([]);

        $this->assertSame(PhpstanRunResult::STATUS_PASS, $result->status);
        $this->assertFalse($process->called, 'PHPStan must not be spawned for an empty file list');
    }

    public function test_missing_phpstan_binary_yields_error_with_actionable_signal(): void
    {
        $runner = new PhpstanRunner(
            projectRoot: sys_get_temp_dir() . '/no-phpstan-here',
            processRunner: $this->stubProcess(0, '{}'),
            // explicit null → discoverPhpstanBinary will fail to find one
            phpstanBinary: null,
            configPath: __FILE__,
        );

        $result = $runner->run(['Foo.php']);
        $this->assertSame(PhpstanRunResult::STATUS_ERROR, $result->status);
        $this->assertStringContainsString('phpstan binary not found', $result->rawSignal);
    }

    public function testEmptyObjectsAndInconsistentPayloadsNeverPass(): void
    {
        foreach (['{}', '{"totals":{"errors":0,"file_errors":0},"files":{},"errors":{}}', '{"totals":{"errors":0,"file_errors":1},"files":{},"errors":[]}'] as $json) {
            foreach ([0, 1, 2, 124] as $exit) {
                // Empty JSON object and empty JSON array both decode to [];
                // that is compatible for empty errors/files, but not totals.
                $result = $this->runnerWithFakeProcess($exit, $json)->run(['Foo.php']);
                if ($exit === 0 && str_contains($json, '"file_errors":0')) {
                    self::assertSame(PhpstanRunResult::STATUS_PASS, $result->status);
                } else {
                    self::assertSame(PhpstanRunResult::STATUS_ERROR, $result->status, $json);
                    self::assertNotSame(0, $result->exitCode);
                }
            }
        }
    }

    public function testCleanPayloadWithNonzeroExitIsAnInfrastructureError(): void
    {
        $json = '{"totals":{"errors":0,"file_errors":0},"files":{},"errors":[]}';
        foreach ([1, 2, 124, 137] as $exit) {
            $result = $this->runnerWithFakeProcess($exit, $json)->run(['Foo.php']);
            self::assertSame(PhpstanRunResult::STATUS_ERROR, $result->status);
            self::assertSame($exit, $result->exitCode);
        }
    }

    public function testMalformedDiagnosticCannotBeSilentlyDropped(): void
    {
        $json = '{"totals":{"errors":0,"file_errors":1},"files":{"Foo.php":{"errors":1,"messages":[null]}},"errors":[]}';
        self::assertSame(PhpstanRunResult::STATUS_ERROR, $this->runnerWithFakeProcess(1, $json)->run(['Foo.php'])->status);
    }

    private function runnerWithFakeProcess(int $exit, string $output, string $projectRoot = '/var/www/html'): PhpstanRunner
    {
        return new PhpstanRunner(
            projectRoot: $projectRoot,
            processRunner: $this->stubProcess($exit, $output),
            // pretend the binary exists by pointing at __FILE__ — PhpstanRunner
            // only checks file_exists + executable, so any extant file works
            // for the unit-test-process that never actually shells out.
            phpstanBinary: __FILE__,
            configPath: __FILE__,
        );
    }

    private function stubProcess(int $exit, string $output): ProcessRunner
    {
        return new class($exit, $output) implements ProcessRunner {
            public function __construct(
                private readonly int $exit,
                private readonly string $output,
            ) {}

            public function run(array $command, string $cwd): array
            {
                return ['exit' => $this->exit, 'output' => $this->output];
            }
        };
    }
}
