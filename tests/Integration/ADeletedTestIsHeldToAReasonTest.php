<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Container\PropertyInjector;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiVerifyCommand;
use Semitexa\Dev\Application\Console\Command\AiVerifyCoversCommand;
use Semitexa\Dev\Application\Console\Command\LintTestIntegrityCommand;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceAutoAppender;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceStore;
use Semitexa\Dev\Tests\Support\ArrayContainer;
use Semitexa\Dev\Tests\Unit\Presence\OutsideTheCallersSession;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A test deleted in a commit was asked about by nobody (tk-verify-deleted-test-unseen-after-commit):
 * a run over the commit's other files passed, `--files=<the deleted test>` was refused as a typo,
 * and the push gate skipped deletions. From ai:verify through its receipt to that gate, on a real
 * repository with a real remote branch.
 */
final class ADeletedTestIsHeldToAReasonTest extends TestCase
{
    use OutsideTheCallersSession;

    private const AT = 'packages/semitexa-x/';

    private const CODE = 'src/Domain/Model/Price.php';

    private string $root;

    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->root = sys_get_temp_dir() . '/semitexa-deleted-test-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/modules', 0777, true);
        mkdir($this->root . '/' . self::AT . 'src/Domain/Model', 0777, true);
        mkdir($this->root . '/' . self::AT . 'tests', 0777, true);
        file_put_contents($this->root . '/composer.json', '{}');
        file_put_contents($this->root . '/' . self::AT . 'composer.json', '{"name": "semitexa/x"}');
        $this->write(self::CODE, "<?php\n");
        $this->write('tests/PriceTest.php', "<?php\nfinal class PriceTest extends TestCase\n{\n    public function test_total(): void\n    {\n        self::assertSame(1999, \$cart->total());\n    }\n}\n");
        $this->git('init', '-q', '-b', 'main');
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'first');
        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        chdir($this->root);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        ProjectRoot::reset();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function the_gate_lets_it_through_only_with_a_run_that_was_told_and_a_reason_in_the_change(): void
    {
        $this->write(self::CODE, "<?php\n\nfinal class Price {}\n");
        $this->git('rm', '-q', 'tests/PriceTest.php');
        $this->git('commit', '-qam', 'gone');

        self::assertSame(['pass', null], $this->verify(self::CODE), 'nothing in this selection says that a test went');
        $sha = substr($this->git('rev-parse', 'HEAD'), 0, 12);
        self::assertSame([1, "{$sha}  NO passing ai:verify receipt checked these bytes\n              it takes tests away, and --files has to name them as well: packages/semitexa-x/tests/PriceTest.php"], $this->gate());

        [$verdict, $said] = $this->verify(self::CODE, 'tests/PriceTest.php');
        self::assertSame('fail', $verdict);
        self::assertStringStartsWith('lint:test-integrity → 1 test change(s) check less than HEAD or the last pushed commit: restore the checks, or say why', (string) $said);
        self::assertSame(1, $this->gate()[0]);

        $this->write(self::CODE, "<?php\n\n// verify:accept-test-change the cart has no total of its own any more\nfinal class Price {}\n");
        $this->git('commit', '-qa', '--amend', '--no-edit');
        self::assertSame(['pass', 'lint:test-integrity → 1 weakening(s) accepted with a reason in the diff: the cart has no total of its own any more'], $this->verify(self::CODE, 'tests/PriceTest.php'));
        [$exit, $said] = $this->gate();
        self::assertMatchesRegularExpression('/\A[0-9a-f]{12}  rcpt-[0-9a-f-]+\z/', $said, 'and of the tests nothing: it was asked');
        self::assertSame(0, $exit);
    }

    /** The run finds the reason in the working tree; who reads the push finds none. */
    #[Test]
    public function a_reason_that_stays_out_of_the_push_is_no_reason(): void
    {
        $this->git('rm', '-q', 'tests/PriceTest.php');
        $this->write(self::CODE, "<?php\n\n// verify:accept-test-change the cart has no total of its own any more\nfinal class Price {}\n");
        $this->git('commit', '-qm', 'gone', '--', 'tests/PriceTest.php');
        self::assertSame('pass', $this->verify(self::CODE, 'tests/PriceTest.php')[0]);

        [$exit, $said] = $this->gate(advice: true);
        self::assertSame(1, $exit);
        self::assertMatchesRegularExpression('~\A[0-9a-f]{12}  rcpt-[0-9a-f-]+\n\nTests go, and no line these commits add says why, so whoever reads them is not told: packages/semitexa-x/tests/PriceTest\.php\. The reason may be .+: write // verify:accept-test-change <reason> on a line that one of these commits adds\.\z~', $said);
        self::assertSame([1, false, ['packages/semitexa-x/tests/PriceTest.php']], $this->gateInJson());

        $this->git('commit', '-qa', '--amend', '--no-edit');
        self::assertSame([0, true, []], $this->gateInJson());
    }

    /** `git mv` and a commit: the run compared the test with its old self, so its receipt answers for the old name. */
    #[Test]
    public function a_run_over_a_renamed_test_answers_for_the_name_it_had(): void
    {
        $this->git('mv', 'tests/PriceTest.php', 'tests/TotalTest.php');
        self::assertSame(['pass', 'lint:test-integrity → no test checks less than HEAD'], $this->verify());
        $this->git('commit', '-qm', 'renamed');

        self::assertSame(0, $this->gate()[0]);
    }

    /** @return array{string, ?string} the verdict, and what the lint said where it ran */
    private function verify(string ...$files): array
    {
        $appender = new TraceAutoAppender();
        PropertyInjector::inject($appender, new ArrayContainer([TraceStore::class => new TraceStore()]));
        $command = new AiVerifyCommand();
        PropertyInjector::inject($command, new ArrayContainer([TraceAutoAppender::class => $appender]));
        $app = new Application();
        $app->add($command);
        $app->add(new LintTestIntegrityCommand());
        $tester = new CommandTester($app->find('ai:verify'));
        $tester->execute(['--scope' => 'minimal', '--json' => true] + ($files === [] ? ['--dirty' => true] : ['--files' => array_map(static fn (string $file): string => self::AT . $file, $files)]));
        $report = json_decode($tester->getDisplay(), true);
        self::assertIsArray($report);
        self::assertIsArray($report['results'] ?? null);

        $said = array_column($report['results'], 'signal', 'id')['lint:test-integrity'] ?? null;

        return [is_string($report['verdict'] ?? null) ? $report['verdict'] : '', is_string($said) ? $said : null];
    }

    /** @return array{int, string} what `ai:verify:covers` answers the pre-push hook about the last commit, without its advice unless asked for */
    private function gate(bool $advice = false): array
    {
        $tester = new CommandTester(new AiVerifyCoversCommand());
        $exit = $tester->execute(['commits' => [$this->git('rev-parse', 'HEAD')], '--repo' => rtrim(self::AT, '/')]);
        $said = trim($tester->getDisplay());

        return [$exit, $advice ? $said : explode("\n\n", $said)[0]];
    }

    /** @return array{int, mixed, mixed} the exit code, whether the push is covered, and the tests it takes away without a word */
    private function gateInJson(): array
    {
        $tester = new CommandTester(new AiVerifyCoversCommand());
        $exit = $tester->execute(['commits' => [$this->git('rev-parse', 'HEAD')], '--repo' => rtrim(self::AT, '/'), '--json' => true]);
        $said = json_decode($tester->getDisplay(), true);
        self::assertIsArray($said);

        return [$exit, $said['covered'] ?? null, $said['tests_gone_unsaid'] ?? null];
    }

    private function write(string $file, string $contents): void
    {
        file_put_contents($this->root . '/' . self::AT . $file, $contents);
    }

    private function git(string ...$arguments): string
    {
        exec('git -c user.name=t -c user.email=t@example.test -c commit.gpgsign=false -C ' . escapeshellarg($this->root . '/' . rtrim(self::AT, '/')) . ' ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $out, $exit);
        self::assertSame(0, $exit, implode(' ', $arguments) . ': ' . implode("\n", $out));

        return implode("\n", $out);
    }
}
