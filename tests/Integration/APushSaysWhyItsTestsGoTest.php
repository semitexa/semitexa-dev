<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\TestsGoneUnsaid;

/**
 * The reason for a deleted test counted wherever the run found it, also where no push would take it
 * (tk-verify-removed-test-reason-outside-the-commit). On a real repository with a real remote branch,
 * whose commits hold what each case names: file => contents, null for a file it takes away.
 */
final class APushSaysWhyItsTestsGoTest extends TestCase
{
    private const AT = 'packages/semitexa-x';

    private const TEST = "<?php\nfinal class PriceTest extends TestCase\n{\n    public function test_total(): void\n    {\n        self::assertSame(1999, \$cart->total());\n    }\n}\n";

    private const WHY = '// verify:accept-test-change the cart has no total of its own any more';

    private const GONE = ['packages/semitexa-x/tests/PriceTest.php'];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-push-says-why-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/' . self::AT, 0777, true);
        file_put_contents($this->root . '/' . self::AT . '/composer.json', '{"name": "semitexa/x"}');
        $this->git('init', '-q', '-b', 'main');
        $this->commit(['src/Price.php' => "<?php\n", 'tests/PriceTest.php' => self::TEST, 'tests/EmptyTest.php' => "<?php\nfinal class EmptyTest extends TestCase {}\n", 'src/Old.php' => "<?php\n" . self::WHY . "\n"]);
        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param list<string> $unsaid
     * @param array<string, ?string> ...$commits
     */
    #[Test]
    #[DataProvider('pushes')]
    public function a_test_goes_with_a_reason_in_the_push(array $unsaid, array ...$commits): void
    {
        $sent = array_map($this->commit(...), array_values($commits));

        self::assertSame($unsaid, $this->unsaid(...array_reverse($sent)));
    }

    /** @return iterable<string, array<int, list<string>|array<string, ?string>>> */
    public static function pushes(): iterable
    {
        $gone = ['tests/PriceTest.php' => null];
        $said = ['src/Price.php' => "<?php\n" . self::WHY . "\n"];

        yield 'nothing goes' => [[], ['src/Price.php' => "<?php\n\n"]];
        yield 'it goes without a word' => [self::GONE, $gone + ['src/Price.php' => "<?php\n\n"]];
        yield 'the commit says why' => [[], $gone + $said];
        yield 'a later commit says why' => [[], $gone, $said];
        yield 'an earlier commit says why' => [[], $said, $gone];
        yield 'the marker was there before' => [self::GONE, $gone + ['src/Old.php' => "<?php\n\n\n" . self::WHY . "\n"]];
        yield 'the marker goes too' => [self::GONE, $gone + ['src/Old.php' => null]];
        yield 'a marker with no reason' => [self::GONE, $gone + ['src/Price.php' => "<?php\n// verify:accept-test-change obsolete\n"]];
        yield 'a marker in a string' => [self::GONE, $gone + ['src/Price.php' => "<?php\n\$x = '" . self::WHY . "';\n"]];
        yield 'a test that checked nothing' => [[], ['tests/EmptyTest.php' => null]];
        yield 'renamed' => [[], $gone + ['tests/TotalTest.php' => self::TEST]];
        yield 'renamed in two commits' => [[], $gone, ['tests/TotalTest.php' => self::TEST]];
        yield 'renamed to what no suite runs' => [self::GONE, $gone + ['tests/PriceCheck.php' => self::TEST]];
        yield 'brought back' => [[], $gone, ['tests/PriceTest.php' => self::TEST]];
        yield 'never pushed before' => [[], ['tests/NewTest.php' => self::TEST], ['tests/NewTest.php' => null]];
    }

    /** What a remote branch took away, its own push answered for; the merge answers for what it takes away itself. */
    #[Test]
    public function a_merge_answers_for_its_own(): void
    {
        $other = "<?php\nnamespace Shop;\n\n/** Nothing like the test above, or git would take one for the other renamed. */\nclass OtherTest extends Base\n{\n    #[Test]\n    public function a_name_is_kept(): void\n    {\n        \$this->assertTrue(\$this->person->isNamed('Ann'));\n    }\n}\n";
        $this->git('checkout', '-qb', 'other');
        $this->commit(['tests/PriceTest.php' => null, 'src/Price.php' => "<?php\n" . self::WHY . "\n", 'tests/OtherTest.php' => $other]);
        $this->git('update-ref', 'refs/remotes/origin/other', 'HEAD');
        $this->git('checkout', '-q', 'main');
        $this->commit(['tests/MoreTest.php' => self::TEST]);
        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');

        $this->git('merge', '-q', '--no-commit', 'other');
        self::assertSame([], $this->unsaid($this->commit([])));

        $this->git('reset', '-q', '--hard', 'origin/main');
        $this->git('merge', '-q', '--no-commit', 'other');
        self::assertSame(['packages/semitexa-x/tests/MoreTest.php'], $this->unsaid($this->commit(['tests/MoreTest.php' => null])), 'the reason of the other branch is for the test of that branch');

        $this->git('reset', '-q', '--hard', 'origin/main');
        $this->git('merge', '-q', '--no-commit', 'other');
        self::assertSame(['packages/semitexa-x/tests/OtherTest.php'], $this->unsaid($this->commit(['tests/OtherTest.php' => null])), 'main never had this one, and the other branch did');

        $this->git('reset', '-q', '--hard', 'origin/main');
        $this->git('merge', '-q', '--no-commit', 'other');
        self::assertEqualsCanonicalizing(['packages/semitexa-x/tests/MoreTest.php', 'packages/semitexa-x/tests/OtherTest.php'], $this->unsaid($this->commit(['tests/MoreTest.php' => null, 'tests/OtherTest.php' => null])));

        $this->git('reset', '-q', '--hard', 'origin/main');
        $this->git('merge', '-q', '--no-commit', 'other');
        self::assertSame([], $this->unsaid($this->commit(['tests/OtherTest.php' => null, 'tests/OfOthersTest.php' => $other])), 'renamed');

        $this->git('reset', '-q', '--hard', 'origin/main');
        $this->git('merge', '-q', '--no-commit', 'other');
        self::assertSame([], $this->unsaid($this->commit(['tests/MoreTest.php' => null, 'src/More.php' => "<?php\n" . self::WHY . "\n"])));
    }

    /**
     * Neither is the branch that is checked out: a push may send any. And each is asked from where it left what is
     * pushed: the main branch, which one of them left later, has lost a test since, and said why.
     */
    #[Test]
    public function every_branch_of_a_push_is_asked(): void
    {
        $this->commit(['tests/MoreTest.php' => self::TEST]);
        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        $this->git('checkout', '-qb', 'early');
        $early = $this->commit(['tests/PriceTest.php' => null]);
        $this->git('checkout', '-q', 'main');
        $this->commit(['tests/PriceTest.php' => null, 'src/Price.php' => "<?php\n" . self::WHY . "\n"]);
        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        $this->git('checkout', '-qb', 'late');
        $late = $this->commit(['tests/MoreTest.php' => null]);
        $this->git('checkout', '-q', 'main');

        $more = 'packages/semitexa-x/tests/MoreTest.php';
        self::assertSame([[$more], self::GONE], [$this->unsaid($late), $this->unsaid($early)]);
        foreach ([[$late, $early], [$early, $late]] as $both) {
            self::assertEqualsCanonicalizing([$more, ...self::GONE], $this->unsaid(...$both));
        }
    }

    /** It shares no commit with what is pushed, so nobody misses a test of it. */
    #[Test]
    public function a_branch_with_a_beginning_of_its_own_takes_nothing_away(): void
    {
        $this->git('checkout', '-q', '--orphan', 'other');
        $first = $this->commit(['src/More.php' => "<?php\n"]);
        $second = $this->commit(['tests/PriceTest.php' => null]);
        $this->git('checkout', '-q', 'main');

        self::assertSame([], $this->unsaid($second, $first));
    }

    /**
     * More than what is read of one command, and the reason is after it.
     *
     * @param array<string, string> $files
     */
    #[Test]
    #[DataProvider('large')]
    public function a_large_push_is_read_for_its_reason(array $files, string $reason): void
    {
        self::assertSame([], $this->unsaid($this->commit(['tests/PriceTest.php' => null, ...$files, 'src/Price.php' => $reason])));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function large(): iterable
    {
        yield 'in a file before it' => [['data.csv' => str_repeat("1,2,3\n", 800_000)], "<?php\n" . self::WHY . "\n"];
        yield 'in the same file' => [[], "<?php\n" . str_repeat("// data\n", 600_000) . self::WHY . "\n"];
    }

    #[Test]
    public function a_repository_no_remote_has_takes_nothing_away_from_anybody(): void
    {
        $this->git('update-ref', '-d', 'refs/remotes/origin/main');

        self::assertSame([], $this->unsaid($this->commit(['tests/PriceTest.php' => null])));
    }

    /** @return list<string> */
    private function unsaid(string ...$commits): array
    {
        return (new TestsGoneUnsaid($this->root))->in(self::AT, array_values($commits));
    }

    /** @param array<string, ?string> $files */
    private function commit(array $files): string
    {
        foreach ($files as $file => $contents) {
            $at = $this->root . '/' . self::AT . '/' . $file;
            if ($contents === null) {
                unlink($at);
                continue;
            }
            is_dir(dirname($at)) || mkdir(dirname($at), 0777, true);
            file_put_contents($at, $contents);
        }
        $this->git('add', '-A');
        $this->git('commit', '-q', '--allow-empty', '-m', 'a commit');

        return $this->git('rev-parse', 'HEAD');
    }

    private function git(string ...$arguments): string
    {
        exec('git -c user.name=t -c user.email=t@example.test -c commit.gpgsign=false -C ' . escapeshellarg($this->root . '/' . self::AT) . ' ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $out, $exit);
        self::assertSame(0, $exit, implode(' ', $arguments) . ': ' . implode("\n", $out));

        return implode("\n", $out);
    }
}
