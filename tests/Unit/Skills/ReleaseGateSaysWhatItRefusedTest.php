<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Skills;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A release gate that refuses says what it refused, then ends the run. fail()
 * ends it at once, so on 2026-12-24 a cut stopped after 38 minutes on
 * "[FAIL] quality ledger: fail" and not a word more: the metric, the routes and
 * the advice stood below that line. The gates run here as release-auto-checks.sh
 * defines them, with the program each one asks replaced by its answer.
 */
final class ReleaseGateSaysWhatItRefusedTest extends TestCase
{
    private const SCRIPTS = __DIR__ . '/../../../resources/skills/release-readiness/scripts';

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/release-gate-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/root/bin', 0777, true);
        mkdir($this->dir . '/root/packages/semitexa-dev/resources/phpstan', 0777, true);
        mkdir($this->dir . '/bin');
        $this->answer('phpstan/phpstan-ceiling.json', ['ceiling' => 0, 'analyser' => '2.1.40']);
        $this->answer('phpstan/semantic-rule-counts.json', ['total' => 2, 'packages' => ['semitexa-core' => 2]]);
        // The two programs the gates ask: phpstan in the app container, and bin/semitexa ai:quality.
        $this->program('bin/docker', 'case "$*" in *--version*) echo "PHPStan 2.1.40" ;; *) cat "$ANSWER.err" >&2; cat "$ANSWER" ;; esac');
        // It answers the first question from answer.1, and so on; with no such file, always the same.
        $this->program('root/bin/semitexa', 'echo measured >>"$ANSWER.did"; one="$ANSWER.$(grep -c measured "$ANSWER.did")"; if [ -f "$one" ]; then cat "$one"; else cat "$ANSWER"; fi');
        $this->program('bin/sleep', 'echo "slept $*" >>"$ANSWER.did"');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @param list<string> $said */
    #[Test]
    #[DataProvider('refusals')]
    public function a_refusal_is_printed_to_its_last_line(string $gate, string $answer, string $stderr, array $said): void
    {
        [$status, $out] = $this->gate($gate, $answer, $stderr);

        self::assertSame($said, array_values(array_filter($out, static fn (string $line): bool => !str_starts_with($line, '[INFO]'))));
        self::assertSame(1, $status, 'a gate that refused stops the release');
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function refusals(): iterable
    {
        yield 'the quality ledger names the metric and the routes' => [
            'quality_ledger_gate',
            (string) json_encode(['verdict' => 'fail', 'metrics' => [
                ['metric' => 'requests.query-shapes', 'status' => 'worse', 'from' => 52, 'to' => 53, 'moved' => ['GET /admin/pings' => ['from' => 0, 'to' => 1]]],
                ['metric' => 'tests.skip-calls', 'status' => 'same', 'from' => 97, 'to' => 97],
            ]]),
            '',
            [
                '[FAIL] quality ledger: fail',
                '  worse requests.query-shapes 52 -> 53',
                '      GET /admin/pings 0 -> 1',
                '[FAIL] A regression: fix it, or bin/semitexa ai:quality accept --metric=<id> --reason="..." in the workspace;',
                '[FAIL]   a package\'s key is written to packages/<package>/resources/quality.json, committed with that package\'s change.',
                '[FAIL] An improvement: bin/semitexa ai:quality record --all in the workspace, and commit what it wrote (the baseline, or a package\'s resources/quality.json).',
            ],
        ];
        yield 'the semantic rules name the package and both counts' => [
            'semantic_rule_ratchet_gate',
            self::report(['packages/semitexa-core/src/A.php' => ['one', 'two'], 'packages/semitexa-os/src/B.php' => ['three']]),
            '',
            [
                '[FAIL] semantic rules: the per-package counts moved.',
                '  semitexa-os 0 -> 1',
                '[FAIL] A count that went UP is a new violation — fix it, or record it deliberately.',
                '[FAIL] A count that went DOWN is a fix — lower the entry in packages/semitexa-dev/resources/phpstan/semantic-rule-counts.json in the same commit.',
            ],
        ];
        yield 'an analysis that did not run says what phpstan said' => [
            'semantic_rule_ratchet_gate',
            'no json',
            'PHP Fatal error:  Allowed memory size exhausted',
            [
                '[FAIL] semantic rules: the analysis did not produce a judgeable report (UNREADABLE).',
                'PHP Fatal error:  Allowed memory size exhausted',
            ],
        ];
        yield 'phpstan above its ceiling says by how much and what to do' => [
            'phpstan_neutrality_gate',
            self::report(['packages/semitexa-core/src/A.php' => ['one', 'two']]),
            '',
            [
                '[OK] phpstan: baseline is in sync — every entry still matches a real error.',
                '[FAIL] phpstan: 2 errors above baseline, ceiling is 0.',
                '[FAIL] This release adds 2. Fix them, or raise "ceiling" in packages/semitexa-dev/resources/phpstan/phpstan-ceiling.json with a "deliberate" entry saying what grew.',
            ],
        ];
        yield 'a stale baseline names its entries' => [
            'phpstan_neutrality_gate',
            self::report(['packages/semitexa-core/src/A.php' => ['Ignored error pattern #x# was not matched in reported errors.']]),
            '',
            [
                '[FAIL] phpstan: 1 baseline entr(y|ies) no longer match any reported error.',
                '[FAIL] The baseline is describing errors that do not exist, and a stale count hides the next one.',
                '  - Ignored error pattern #x# was not matched in reported errors.',
                '[FAIL] Re-align with bin/phpstan/strip-unmatched.php and bin/phpstan/sync-counts.php, then re-run.',
            ],
        ];
        yield 'a baseline entry for a deleted file names the file' => [
            'phpstan_neutrality_gate',
            '',
            'Path /var/www/html/src/Gone.php is neither a directory, nor a file path, nor a fnmatch pattern.',
            [
                '[FAIL] phpstan produced no readable report — cannot judge neutrality.',
                '[FAIL] A baseline entry names a path that no longer exists:',
                '  Path /var/www/html/src/Gone.php is neither a directory, nor a file path, nor a fnmatch pattern.',
                '[FAIL] Fix with: php bin/phpstan/strip-stale-baseline.php phpstan-baseline.neon <out>',
            ],
        ];
        yield 'an analysis that failed itself says how' => [
            'phpstan_neutrality_gate',
            (string) json_encode(['totals' => ['errors' => 1, 'file_errors' => 0], 'files' => [], 'errors' => ['Child process error']]),
            '',
            [
                '[FAIL] phpstan reported 1 error(s) with no file — the analysis itself failed, not the code.',
                '  - Child process error',
            ],
        ];
    }

    /**
     * @param list<string> $did
     * @param list<string> $said
     */
    #[Test]
    #[DataProvider('measurements')]
    public function pages_with_no_answer_in_time_are_measured_again_before_a_refusal(string $first, string $then, array $did, int $status, array $said): void
    {
        file_put_contents($this->dir . '/answer.1', $first);

        self::assertSame([$status, $said], $this->gate('quality_ledger_gate', $then, ''));
        self::assertSame($did, file($this->dir . '/answer.did', FILE_IGNORE_NEW_LINES), 'a minute goes by before the pages are measured again');
    }

    /** @return iterable<string, array{string, string, list<string>, int, list<string>}> */
    public static function measurements(): iterable
    {
        $unmeasured = ['metric' => 'requests.duplicate-queries', 'status' => 'worse', 'from' => 0, 'to' => 7, 'moved' => ['(unmeasured routes)' => ['from' => 0, 'to' => 7]]];
        $slow = (string) json_encode(['verdict' => 'fail', 'metrics' => [
            $unmeasured,
            ['metric' => 'requests.query-shapes', 'status' => 'better', 'from' => 57, 'to' => 40, 'moved' => ['GET /a' => ['from' => 17, 'to' => 0]]],
        ]]);
        $again = static fn (int $done): string => "[WARN] quality ledger: pages gave no whole answer in time and nothing else rose; measuring again in a minute ({$done} of 3 done).";

        yield 'the machine was busy, then free' => [$slow, '{"verdict":"pass","metrics":[]}', ['measured', 'slept 60', 'measured'], 0, [
            $again(1),
            '[OK] quality ledger: every metric matches its baseline.',
        ]];
        yield 'the machine stays busy' => [$slow, $slow, ['measured', 'slept 60', 'measured', 'slept 60', 'measured'], 1, [
            $again(1),
            $again(2),
            '[FAIL] quality ledger: unmeasured',
            '  worse requests.duplicate-queries 0 -> 7',
            '      (unmeasured routes) 0 -> 7',
            '  better requests.query-shapes 57 -> 40',
            '      GET /a 17 -> 0',
            '[FAIL] Pages gave no whole answer in time, three times over: see what else loads this machine, then run the check again.',
            '[FAIL] On a free machine the page is the cause: it is too slow, or does more than one trace can hold.',
        ]];
        $advice = [
            '[FAIL] A regression: fix it, or bin/semitexa ai:quality accept --metric=<id> --reason="..." in the workspace;',
            '[FAIL]   a package\'s key is written to packages/<package>/resources/quality.json, committed with that package\'s change.',
            '[FAIL] An improvement: bin/semitexa ai:quality record --all in the workspace, and commit what it wrote (the baseline, or a package\'s resources/quality.json).',
        ];
        yield 'a page got worse as well' => [
            (string) json_encode(['verdict' => 'fail', 'metrics' => [$unmeasured, ['metric' => 'requests.query-shapes', 'status' => 'worse', 'from' => 1, 'to' => 2, 'moved' => ['GET /a' => ['from' => 1, 'to' => 2]]]]]),
            '{"verdict":"pass","metrics":[]}', ['measured'], 1, [
                '[FAIL] quality ledger: fail',
                '  worse requests.duplicate-queries 0 -> 7',
                '      (unmeasured routes) 0 -> 7',
                '  worse requests.query-shapes 1 -> 2',
                '      GET /a 1 -> 2',
                ...$advice,
            ],
        ];
        yield 'a page is worse when it is measured again' => [
            $slow,
            (string) json_encode(['verdict' => 'fail', 'metrics' => [['metric' => 'requests.query-shapes', 'status' => 'worse', 'from' => 1, 'to' => 2, 'moved' => ['GET /a' => ['from' => 1, 'to' => 2]]]]]),
            ['measured', 'slept 60', 'measured'], 1, [
                $again(1),
                '[FAIL] quality ledger: fail',
                '  worse requests.query-shapes 1 -> 2',
                '      GET /a 1 -> 2',
                ...$advice,
            ],
        ];
        yield 'nothing answers when it is measured again' => [
            $slow, '', ['measured', 'slept 60', 'measured'], 1, [
                $again(1),
                '[FAIL] quality ledger: unreadable',
                ...$advice,
            ],
        ];
        yield 'a metric nobody recorded' => [
            (string) json_encode(['verdict' => 'fail', 'metrics' => [$unmeasured, ['metric' => 'tests.new', 'status' => 'new', 'from' => 0, 'to' => 3, 'moved' => []]]]),
            '{"verdict":"pass","metrics":[]}', ['measured'], 1, [
                '[FAIL] quality ledger: fail',
                '  worse requests.duplicate-queries 0 -> 7',
                '      (unmeasured routes) 0 -> 7',
                '  new tests.new 0 -> 3',
                ...$advice,
            ],
        ];
    }

    /** Without Redis or MySQL the tests that need them skip themselves, and PHPUnit calls that a pass. */
    #[Test]
    public function a_test_that_skipped_itself_stops_the_release_and_says_why(): void
    {
        foreach (['semitexa-here', 'semitexa-not-installed'] as $package) {
            mkdir($this->dir . "/root/packages/{$package}/tests", 0777, true);
            file_put_contents($this->dir . "/root/packages/{$package}/composer.json", (string) json_encode(['name' => str_replace('semitexa-', 'semitexa/', $package)]));
        }
        mkdir($this->dir . '/root/vendor/semitexa/here', 0777, true);
        // jq, which the image does not have: jq -r '.name // empty' <file>
        $this->program('bin/jq', 'php -r \'echo json_decode((string) file_get_contents($argv[1]), true)["name"];\' "$3"');
        $this->program('root/bin/semitexa', 'echo "$*"; exit 3');

        self::assertSame([3, ['test:run --fail-on-skipped --display-skipped packages/semitexa-here/tests']], $this->gate('tests_gate', '', ''));
    }

    #[Test]
    public function another_analyser_is_refused_with_the_way_back(): void
    {
        $this->answer('phpstan/phpstan-ceiling.json', ['ceiling' => 0, 'analyser' => '2.0.0']);

        self::assertSame([1, [
            '[FAIL] phpstan 2.1.40 here, but the ceiling and baseline were measured with 2.0.0.',
            '[FAIL] A newer analyser infers more, so the same code measures differently and baseline entries stop matching.',
            '[FAIL] Pin it back (composer require --dev phpstan/phpstan:2.0.0 in the clone),',
            '[FAIL] or re-measure both the ceiling and the baseline on the new one and update this script deliberately.',
        ]], $this->gate('phpstan_neutrality_gate', '', ''));
    }

    #[Test]
    public function no_release_script_prints_below_the_line_that_ends_it(): void
    {
        self::assertSame(
            [2, ['fail "a" / printf b']],
            self::printedAfterTheEnd("  fail \"a\"\n  # why\n  printf b\n  exit 1\nfi\nmake it || \\\n  fail \"b\"\nok \"c\"\nfail \"d\"\n"),
            'the rule sees such a line, and only such a line',
        );

        $scripts = glob(self::SCRIPTS . '/*.sh') ?: [];
        $checked = 0;
        $found = [];
        foreach ($scripts as $script) {
            $source = (string) file_get_contents($script);
            self::assertNotSame('', $source, basename($script) . ' cannot be read');
            [$lines, $late] = self::printedAfterTheEnd($source);
            $checked += $lines;
            foreach ($late as $what) {
                $found[] = basename($script) . ': ' . $what;
            }
        }

        self::assertSame([], $found);
        self::assertGreaterThan(20, $checked, 'the scripts were read');
    }

    /**
     * What a script says below a fail() of one line: nobody ever reads it.
     *
     * @return array{int, list<string>} how many such fail() lines there are, and "<fail> / <the line below>" for each that has one
     */
    private static function printedAfterTheEnd(string $source): array
    {
        $lines = array_values(array_filter(
            array_map(trim(...), explode("\n", $source)),
            static fn (string $line): bool => $line !== '' && !str_starts_with($line, '#'),
        ));
        $checked = 0;
        $late = [];
        foreach ($lines as $i => $line) {
            // `command || \` above it: this fail() runs only when the command failed.
            if (preg_match('/^fail ".*"$/', $line) !== 1 || str_ends_with($lines[$i - 1] ?? '', '\\')) {
                continue;
            }
            ++$checked;
            if (preg_match('/^(fail|fail_line|warn|info|ok|printf|echo|cat|sed|grep)\b/', $lines[$i + 1] ?? '') === 1) {
                $late[] = $line . ' / ' . $lines[$i + 1];
            }
        }

        return [$checked, $late];
    }

    /** @param array<string, list<string>> $files */
    private static function report(array $files): string
    {
        $all = [];
        foreach ($files as $path => $messages) {
            $all['/var/www/html/' . $path] = ['messages' => array_map(static fn (string $m): array => ['message' => $m], $messages)];
        }

        return (string) json_encode(['totals' => ['errors' => 0, 'file_errors' => array_sum(array_map(count(...), $files))], 'files' => $all]);
    }

    /** @param array<string, mixed> $data */
    private function answer(string $file, array $data): void
    {
        file_put_contents($this->dir . '/root/packages/semitexa-dev/resources/' . $file, (string) json_encode($data));
    }

    private function program(string $path, string $body): void
    {
        file_put_contents($this->dir . '/' . $path, "#!/usr/bin/env bash\n" . $body . "\n");
        chmod($this->dir . '/' . $path, 0755);
    }

    /** @return array{int, list<string>} */
    private function gate(string $name, string $answer, string $stderr): array
    {
        $source = (string) file_get_contents(self::SCRIPTS . '/release-auto-checks.sh');
        $functions = '';
        foreach ([$name, ...($name === 'quality_ledger_gate' ? ['quality_ledger_verdict'] : [])] as $one) {
            self::assertSame(1, preg_match('/^' . $one . '\(\) \{\n.*?^\}\n/ms', $source, $function), "release-auto-checks.sh defines {$one}()");
            $functions .= $function[0];
        }
        self::assertSame(1, preg_match('/^PHPSTAN_CEILING_FILE=.*$/m', $source, $ceiling));
        file_put_contents($this->dir . '/answer', $answer);
        file_put_contents($this->dir . '/answer.err', $stderr === '' ? '' : $stderr . "\n");
        file_put_contents($this->dir . '/harness.sh', "set -euo pipefail\n. " . escapeshellarg(self::SCRIPTS . '/common.sh') . "\n{$ceiling[0]}\n{$functions}{$name}\n");
        exec(sprintf(
            'env -i PATH=%s HOME=%s TMPDIR=%s ANSWER=%s RELEASE_ROOT=%s RELEASE_STATE_DIR=%s bash %s 2>&1',
            escapeshellarg($this->dir . '/bin:' . dirname(PHP_BINARY) . ':/usr/local/bin:/usr/bin:/bin'),
            escapeshellarg($this->dir),
            escapeshellarg($this->dir),
            escapeshellarg($this->dir . '/answer'),
            escapeshellarg($this->dir . '/root'),
            escapeshellarg($this->dir . '/state'),
            escapeshellarg($this->dir . '/harness.sh'),
        ), $out, $status);

        return [$status, $out];
    }
}
