<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFileClassifier;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedTestTargets;
use Semitexa\Dev\Application\Service\Ai\Verify\CoverageGap;
use Semitexa\Dev\Application\Service\Ai\Verify\ReferencingTests;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlanner;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;

/**
 * tk-verify-misses-a-reflection-test-of-a-command: a test written for a class
 * but not named after it is planned when its source names the class in full
 * (project-graph#50: ReviewGraphFindingsCommand, 0 tests by name, 4 that import it).
 */
final class ReferencingTestsTest extends TestCase
{
    private const COMMAND = 'packages/semitexa-foo/src/Console/FindingsCommand.php';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-verify-referencing-' . uniqid('', true);
        mkdir($this->root . '/tests', 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function write(string $relative, string $source): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $source);
    }

    private function command(): void
    {
        $this->write(self::COMMAND, "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Foo\\Console;\n\nfinal class FindingsCommand\n{\n}\n");
    }

    private function testImporting(string $relative, string $class = 'FindingsCommand'): void
    {
        $name = basename($relative, '.php');
        $this->write($relative, "<?php\n\nnamespace Acme\\Foo\\Tests;\n\nuse Acme\\Foo\\Console\\{$class};\n\nfinal class {$name}\n{\n    public function run(): string\n    {\n        return {$class}::class;\n    }\n}\n");
    }

    /** @param list<string> $changed @return list<VerificationTarget> */
    private function phpunitTargets(array $changed): array
    {
        return $this->targets(array_map(static fn (string $path): ChangedFile => new ChangedFile($path, ChangedFile::KIND_COMMAND), $changed));
    }

    public function test_a_test_that_imports_the_class_is_planned_though_it_is_named_after_something_else(): void
    {
        $this->command();
        $this->testImporting('packages/semitexa-foo/tests/Integration/OutputFormatTest.php');

        $targets = $this->phpunitTargets([self::COMMAND]);

        self::assertCount(1, $targets);
        self::assertSame(
            ['phpunit:OutputFormatTest', 'OutputFormatTest', 'packages/semitexa-foo/tests/Integration/OutputFormatTest.php', 'a test names FindingsCommand', [self::COMMAND]],
            [$targets[0]->id, $targets[0]->testFilter, $targets[0]->filePath, $targets[0]->reason, $targets[0]->triggeredBy],
        );
    }

    public function test_a_test_matched_by_name_that_also_imports_the_class_is_planned_once_with_every_file_that_asked_for_it(): void
    {
        $this->command();
        $this->write('packages/semitexa-foo/src/Console/Formatter.php', "<?php\n\nnamespace Acme\\Foo\\Console;\n\nfinal class Formatter\n{\n}\n");
        $this->write('packages/semitexa-foo/tests/Unit/FindingsCommandTest.php', "<?php\n\nnamespace Acme\\Foo\\Tests;\n\nuse Acme\\Foo\\Console\\FindingsCommand;\nuse Acme\\Foo\\Console\\Formatter;\n\nfinal class FindingsCommandTest\n{\n    public function run(): array\n    {\n        return [FindingsCommand::class, Formatter::class];\n    }\n}\n");

        $targets = $this->phpunitTargets([self::COMMAND, 'packages/semitexa-foo/src/Console/Formatter.php']);

        self::assertCount(1, $targets);
        self::assertSame('matching test found for FindingsCommand', $targets[0]->reason, 'the name match keeps its own reason');
        self::assertSame([self::COMMAND, 'packages/semitexa-foo/src/Console/Formatter.php'], $targets[0]->triggeredBy);
    }

    /**
     * tk-verify-plans-one-of-two-same-named-tests: two test files that share a
     * class name (SearchConfigTest twice in semitexa-search) were one target
     * keyed by that name, so only one of them ran. Each runs now: the first by
     * its class name, as a proof claim names it, the other by its path.
     */
    public function test_two_same_named_tests_are_both_planned_whether_matched_by_name_or_by_import(): void
    {
        $this->command();
        $this->write('packages/semitexa-foo/tests/Unit/FindingsCommandTest.php', "<?php\n\nfinal class FindingsCommandTest\n{\n}\n");
        $this->write('packages/semitexa-foo/tests/Integration/FindingsCommandTest.php', "<?php\n\nfinal class FindingsCommandTest\n{\n}\n");
        $this->testImporting('packages/semitexa-foo/tests/Unit/OutputFormatTest.php');
        $this->testImporting('packages/semitexa-foo/tests/Integration/Console/OutputFormatTest.php');

        $targets = $this->phpunitTargets([self::COMMAND]);
        $planned = array_map(static fn (VerificationTarget $target): array => [$target->id, $target->testFilter, $target->filePath], $targets);
        usort($planned, static fn (array $a, array $b): int => strcmp((string) $a[2], (string) $b[2]));

        self::assertSame([
            ['phpunit:OutputFormatTest', 'OutputFormatTest', 'packages/semitexa-foo/tests/Integration/Console/OutputFormatTest.php'],
            ['phpunit:FindingsCommandTest', 'FindingsCommandTest', 'packages/semitexa-foo/tests/Integration/FindingsCommandTest.php'],
            ['phpunit:packages/semitexa-foo/tests/Unit/FindingsCommandTest.php', 'FindingsCommandTest', 'packages/semitexa-foo/tests/Unit/FindingsCommandTest.php'],
            ['phpunit:packages/semitexa-foo/tests/Unit/OutputFormatTest.php', 'OutputFormatTest', 'packages/semitexa-foo/tests/Unit/OutputFormatTest.php'],
        ], $planned);
        foreach ($targets as $target) {
            self::assertSame([self::COMMAND], $target->triggeredBy, $target->id);
        }
    }

    public function test_a_changed_same_named_test_joins_the_path_target_its_class_already_planned(): void
    {
        $this->command();
        $this->write('packages/semitexa-foo/tests/Integration/FindingsCommandTest.php', "<?php\n\nfinal class FindingsCommandTest\n{\n}\n");
        $unit = 'packages/semitexa-foo/tests/Unit/FindingsCommandTest.php';
        $this->write($unit, "<?php\n\nfinal class FindingsCommandTest\n{\n}\n");

        // Sorted, the class comes first: found() plans the Unit file by its path, then the changed Unit test arrives.
        $plan = (new VerificationPlanner($this->root))->plan([new ChangedFile(self::COMMAND, ChangedFile::KIND_COMMAND), new ChangedFile($unit, ChangedFile::KIND_TEST)], VerificationPlan::SCOPE_STANDARD);
        $byId = [];
        foreach ($plan->targets as $target) {
            if ($target->type === VerificationTarget::TYPE_PHPUNIT) {
                $byId[$target->id] = $target->triggeredBy;
            }
        }

        self::assertSame([self::COMMAND, $unit], $byId['phpunit:' . $unit] ?? null, 'the changed test is named by the target that runs it');
        self::assertSame([self::COMMAND], $byId['phpunit:FindingsCommandTest'] ?? null);
    }

    public function test_a_short_name_alone_a_longer_name_and_another_package_do_not_select_a_test(): void
    {
        $this->command();
        // Only the short name, no import and no full name.
        $this->write('packages/semitexa-foo/tests/Unit/MentionTest.php', "<?php\n\nnamespace Acme\\Foo\\Tests;\n\nfinal class MentionTest\n{\n    /** Not the FindingsCommand of the other package. */\n}\n");
        // A class whose name merely starts with it.
        $this->write('packages/semitexa-foo/src/Console/FindingsCommandHelper.php', "<?php\n\nnamespace Acme\\Foo\\Console;\n\nfinal class FindingsCommandHelper\n{\n}\n");
        $this->testImporting('packages/semitexa-foo/tests/Unit/HelperTest.php', 'FindingsCommandHelper');
        // The same class named in full, but in another package's tests.
        $this->testImporting('packages/semitexa-bar/tests/Unit/ElsewhereTest.php');
        $this->testImporting('tests/Unit/RootTest.php');
        // Something that does mention it in full, so the plan is not empty by accident.
        $this->testImporting('packages/semitexa-foo/tests/Unit/RealUserTest.php');

        $targets = $this->phpunitTargets([self::COMMAND]);

        self::assertSame(['RealUserTest'], array_map(static fn (VerificationTarget $target): ?string => $target->testFilter, $targets));
    }

    public function test_a_leading_backslash_reference_counts_like_an_import(): void
    {
        $this->command();
        $this->write('packages/semitexa-foo/tests/Unit/QualifiedTest.php', "<?php\n\nnamespace Acme\\Foo\\Tests;\n\nfinal class QualifiedTest\n{\n    public function run(): string\n    {\n        return \\Acme\\Foo\\Console\\FindingsCommand::class;\n    }\n}\n");

        self::assertSame(['packages/semitexa-foo/tests/Unit/QualifiedTest.php' => 'QualifiedTest'], (new ReferencingTests($this->root))->of(self::COMMAND));
    }

    public function test_a_file_outside_packages_looks_in_the_projects_own_tests(): void
    {
        $this->write('src/modules/Foo/Application/Service/Thing.php', "<?php\n\nnamespace App\\Modules\\Foo\\Service;\n\nfinal class Thing\n{\n}\n");
        $this->write('tests/Unit/UsesThingTest.php', "<?php\n\nnamespace Tests;\n\nuse App\\Modules\\Foo\\Service\\Thing;\n\nfinal class UsesThingTest\n{\n    public function run(): string\n    {\n        return Thing::class;\n    }\n}\n");
        $this->write('packages/semitexa-foo/tests/Unit/OtherPackageTest.php', "<?php\n\nnamespace Tests;\n\nuse App\\Modules\\Foo\\Service\\Thing;\n\nfinal class OtherPackageTest\n{\n    public function run(): string\n    {\n        return Thing::class;\n    }\n}\n");

        self::assertSame(['tests/Unit/UsesThingTest.php' => 'UsesThingTest'], (new ReferencingTests($this->root))->of('src/modules/Foo/Application/Service/Thing.php'));
    }

    /** Scenario 4: what is not a class file is planned as before. */
    public function test_a_file_with_no_class_a_missing_file_and_a_test_add_no_referenced_test(): void
    {
        $this->command();
        $this->testImporting('packages/semitexa-foo/tests/Integration/OutputFormatTest.php');
        $this->write('packages/semitexa-foo/src/helpers.php', "<?php\n\nfunction helper(): void {}\n");
        $referencing = new ReferencingTests($this->root);

        self::assertCount(1, $referencing->of(self::COMMAND), 'the importing test is found, so the cases below are empty for a reason');
        self::assertSame([], $referencing->of('packages/semitexa-foo/src/helpers.php'), 'no class declaration');
        self::assertSame([], $referencing->of('packages/semitexa-foo/src/Deleted.php'), 'a file that is gone');

        $plan = (new VerificationPlanner($this->root))->plan([new ChangedFile('packages/semitexa-foo/tests/Integration/OutputFormatTest.php', ChangedFile::KIND_TEST)], VerificationPlan::SCOPE_STANDARD);
        $phpunit = array_values(array_filter($plan->targets, static fn (VerificationTarget $target): bool => $target->type === VerificationTarget::TYPE_PHPUNIT));
        self::assertSame(['OutputFormatTest'], array_map(static fn (VerificationTarget $target): ?string => $target->testFilter, $phpunit), 'a changed test is the only test planned');
    }

    /** Review of semitexa-dev#330: a grouped import names the class too. */
    public function test_a_grouped_import_counts_and_a_group_without_the_class_does_not(): void
    {
        $this->command();
        $grouped = static fn (string $name, string $group): string => "<?php\n\nnamespace Acme\\Foo\\Tests;\n\nuse Acme\\Foo\\Console\\{{$group}};\n\nfinal class {$name}\n{\n}\n";
        $this->write('packages/semitexa-foo/tests/Unit/GroupedTest.php', $grouped('GroupedTest', 'Other, FindingsCommand'));
        $this->write('packages/semitexa-foo/tests/Unit/OnlyThisTest.php', $grouped('OnlyThisTest', 'FindingsCommand'));
        $this->write('packages/semitexa-foo/tests/Unit/OtherGroupTest.php', $grouped('OtherGroupTest', 'Other, Another'));
        $this->write('packages/semitexa-foo/tests/Unit/LongerGroupTest.php', $grouped('LongerGroupTest', 'Other, FindingsCommandHelper'));
        $this->write('packages/semitexa-foo/tests/Unit/OtherNamespaceTest.php', "<?php\n\nuse Acme\\Bar\\{FindingsCommand};\n\nfinal class OtherNamespaceTest\n{\n}\n");
        // Round two of the review: the group prefix need not be the whole namespace, and a member may be aliased.
        $this->write('packages/semitexa-foo/tests/Unit/QualifiedGroupTest.php', "<?php\n\nuse Acme\\Foo\\{Console\\FindingsCommand, Other};\n\nfinal class QualifiedGroupTest\n{\n}\n");
        $this->write('packages/semitexa-foo/tests/Unit/AliasedGroupTest.php', "<?php\n\nuse Acme\\Foo\\{Other, Console\\FindingsCommand as Cmd};\n\nfinal class AliasedGroupTest\n{\n}\n");
        $this->write('packages/semitexa-foo/tests/Unit/QualifiedLongerTest.php', "<?php\n\nuse Acme\\Foo\\{Console\\FindingsCommandHelper};\n\nfinal class QualifiedLongerTest\n{\n}\n");
        $this->write('packages/semitexa-foo/tests/Unit/QualifiedElsewhereTest.php', "<?php\n\nuse Acme\\Bar\\{Console\\FindingsCommand};\n\nfinal class QualifiedElsewhereTest\n{\n}\n");
        $this->write('packages/semitexa-foo/tests/Unit/FunctionGroupTest.php', "<?php\n\nuse function Acme\\Foo\\Console\\{FindingsCommand};\n\nfinal class FunctionGroupTest\n{\n}\n");

        $found = array_values((new ReferencingTests($this->root))->of(self::COMMAND));
        sort($found);

        self::assertSame(['AliasedGroupTest', 'GroupedTest', 'OnlyThisTest', 'QualifiedGroupTest'], $found);
    }

    /** Review of semitexa-dev#330: a file may declare its namespace with braces. */
    public function test_a_changed_file_with_a_braced_namespace_is_found_by_its_full_name(): void
    {
        $this->write(self::COMMAND, "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Foo\\Console {\n    final class FindingsCommand\n    {\n    }\n}\n");
        $this->testImporting('packages/semitexa-foo/tests/Integration/OutputFormatTest.php');

        self::assertSame(['packages/semitexa-foo/tests/Integration/OutputFormatTest.php' => 'OutputFormatTest'], (new ReferencingTests($this->root))->of(self::COMMAND));
    }

    /** Review of semitexa-dev#330: a gate that cannot read a file fails, and says which. */
    public function test_a_file_that_exists_and_cannot_be_read_is_an_error_naming_it(): void
    {
        $this->command();
        $this->testImporting('packages/semitexa-foo/tests/Integration/OutputFormatTest.php');
        $unreadable = static fn (string $needle): \Closure => static fn (string $path): string|false => str_contains($path, $needle) ? false : (string) file_get_contents($path);

        try {
            (new ReferencingTests($this->root, $unreadable('OutputFormatTest')))->of(self::COMMAND);
            self::fail('an unreadable test file was skipped');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('cannot read ' . $this->root . '/packages/semitexa-foo/tests/Integration/OutputFormatTest.php', $e->getMessage());
        }
        try {
            (new ReferencingTests($this->root, $unreadable('FindingsCommand.php')))->of(self::COMMAND);
            self::fail('an unreadable class file was skipped');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('FindingsCommand.php: ai:verify cannot tell which tests name the changed class', $e->getMessage());
        }

        // A file that is not there is not an error; it has no class to look for.
        self::assertSame([], (new ReferencingTests($this->root, $unreadable('anything')))->of('packages/semitexa-foo/src/Deleted.php'));
    }

    /**
     * A script that was changed brought no test at all: a renamed function went out with four red tests beside it
     * (platform-ui#123, tk-verify-changed-script-brings-no-tests).
     *
     * @param array<string, string> $inTests path => source
     * @param list<string> $planned
     */
    #[DataProvider('filesWithoutAClass')]
    public function test_a_test_that_names_a_file_without_a_class_is_planned(string $changed, array $inTests, array $planned): void
    {
        $this->inTests($inTests);

        self::assertSame($planned, $this->plannedFor((new ChangedFileClassifier())->classify($changed)));
    }

    /** @return iterable<string, array{string, array<string, string>, list<string>}> */
    public static function filesWithoutAClass(): iterable
    {
        $package = 'packages/semitexa-foo/';
        $script = $package . 'src/Application/Static/js/core.js';

        yield 'by its whole name' => [$script, [
            'Unit/WiringTest.php' => "file_get_contents(__DIR__ . '/../../src/Application/Static/js/core.js')",
            'Unit/CatalogTest.php' => "['core.js']",
            'Unit/OthersTest.php' => "['ui-core.js', 'my.core.js', 'core.js.map', 'core.json', 'core-js', 'score.js']",
        ], ['CatalogTest', 'WiringTest']];
        yield 'through a harness and through a trait' => [$script, [
            'Support/run.mjs' => "readFileSync('../../src/Application/Static/js/core.js')",
            'Support/RunsTheScript.php' => "trait RunsTheScript { const SCRIPT = 'core.js'; }",
            'Support/RunsTwice.php' => 'trait RunsTwice { use RunsTheScript; }',
            'Unit/HarnessTest.php' => "exec('node ../Support/run.mjs')",
            'Unit/TraitTest.php' => 'use Acme\\Foo\\Tests\\Support\\RunsTheScript;',
            'Unit/TwoStepsAwayTest.php' => 'use RunsTwice;',
            'Unit/AnotherTraitTest.php' => 'use AlsoRunsTheScript, RunsTheScripts;',
        ], ['HarnessTest', 'TraitTest']];
        yield 'a stylesheet' => [$package . 'src/Application/Static/css/zones.css', ['Unit/ZonesTest.php' => "'css/zones.css'"], ['ZonesTest']];
        yield 'a template' => [$package . 'src/Application/View/templates/shell.html.twig', ['Unit/ShellTest.php' => "'@project-layouts-Foo/shell.html.twig'"], ['ShellTest']];
        yield 'through a harness named like a test' => [$script, ['Support/RuntimeTest.mjs' => "readFileSync('core.js')", 'Unit/HarnessTest.php' => "exec('node ../Support/RuntimeTest.mjs')"], ['HarnessTest']];
        yield 'through a class loaded by its file' => [$script, ['Support/RuntimeHarness.php' => "final class RuntimeHarness { const SCRIPT = 'core.js'; }", 'Unit/HarnessTest.php' => "require __DIR__ . '/../Support/RuntimeHarness.php'"], ['HarnessTest']];
        yield 'nothing by the name of another test' => [$script, ['Unit/WiringTest.php' => "'core.js'", 'Unit/AnotherTest.php' => "'WiringTest'", 'Unit/ThirdTest.php' => "'WiringTest.php'"], ['WiringTest']];
        yield 'a shell script' => [$package . 'resources/install.sh', ['Unit/InstallTest.php' => "'resources/install.sh'"], ['InstallTest']];
        yield 'a locale pack, by its folder' => [$package . 'src/Application/View/locales/uk.json', [
            'Unit/WordsTest.php' => "glob(__DIR__ . '/../../src/Application/View/locales/*.json')",
            'Unit/AnotherTest.php' => "'uk.json'",
        ], ['WordsTest']];
        yield 'nothing by the word of every command' => [$package . 'bin/semitexa', ['Unit/HelpTest.php' => "'bin/semitexa server:start'"], []];
        yield 'nothing for a file that no test runs' => [$package . 'composer.json', ['Unit/ManifestTest.php' => "'composer.json'"], []];
        yield 'nothing in the tests of another package' => ['packages/semitexa-bar/src/Application/Static/js/core.js', ['Unit/WiringTest.php' => "'core.js'"], []];
    }

    public function test_a_script_that_was_renamed_or_removed_brings_the_tests_that_name_it_as_it_was(): void
    {
        $this->inTests(['Unit/OldTest.php' => "'js/core.js'", 'Unit/NewTest.php' => "'js/runtime.js'"]);
        $static = 'packages/semitexa-foo/src/Application/Static/js/';

        self::assertSame(['NewTest', 'OldTest'], $this->plannedFor(new ChangedFile($static . 'runtime.js', ChangedFile::KIND_CLIENT_SCRIPT, ChangedFile::STATUS_RENAMED, $static . 'core.js')));
        self::assertSame(['OldTest'], $this->plannedFor(new ChangedFile($static . 'core.js', ChangedFile::KIND_CLIENT_SCRIPT, ChangedFile::STATUS_DELETED)));
    }

    /** What became of the file says nothing of what it was: a script that is a class now, or lies in another package. */
    #[DataProvider('files_that_were_something_else')]
    public function test_a_file_that_was_something_else_brings_the_tests_that_name_it_as_it_was(string $was, string $is): void
    {
        $this->inTests(['Unit/OldTest.php' => "['js/core.js', 'View/locales']", 'Unit/OtherTest.php' => "'js/other.js'"]);
        $this->write('packages/semitexa-bar/tests/Unit/BarTest.php', "<?php\n\n'js/core.js';\n");
        $targets = $this->targets([(new ChangedFileClassifier())->classify($is, ChangedFile::STATUS_RENAMED, $was)]);
        $planned = array_map(static fn (VerificationTarget $target): string => (string) $target->filePath, $targets);
        $times = static fn (string $test): int => count(array_keys($planned, "packages/semitexa-foo/tests/Unit/{$test}.php", true));

        self::assertSame([1, 0], [$times('OldTest'), $times('OtherTest')], implode(', ', $planned));
        $old = $targets[(int) array_search('packages/semitexa-foo/tests/Unit/OldTest.php', $planned, true)];
        self::assertSame(['a test names ' . basename($was), [$is], [$is]], [$old->reason, $old->triggeredBy, $old->namedOnly]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function files_that_were_something_else(): iterable
    {
        $package = 'packages/semitexa-foo/';
        yield 'a script of a kind no check knows' => [$package . 'src/Application/Static/js/core.js', $package . 'src/Application/Static/js/runtime.cjs'];
        yield 'a pack that is no pack any more' => [$package . 'src/Application/View/locales/en.json', $package . 'resources/en.json'];
        yield 'a class' => [$package . 'src/Application/Static/js/core.js', $package . 'src/Application/Service/Core.php'];
        yield 'a test' => [$package . 'src/Application/Static/js/core.js', $package . 'tests/Unit/CoreTest.php'];
        yield 'a file beside the tests' => [$package . 'src/Application/Static/js/core.js', $package . 'tests/Support/Core.php'];
        yield 'a script of another package' => [$package . 'src/Application/Static/js/core.js', 'packages/semitexa-bar/src/Application/Static/js/core.js'];
    }

    /** The name can stand in a comment, or in a list the test counts: what brought the test is no proof that it read the file. */
    public function test_a_file_that_only_a_test_names_counts_as_read_by_no_check(): void
    {
        $this->inTests(['Unit/WiringTest.php' => "'js/core.js'"]);
        $renamed = (new ChangedFileClassifier())->classify('packages/semitexa-foo/resources/runtime.cjs', ChangedFile::STATUS_RENAMED, 'packages/semitexa-foo/resources/js/core.js');
        $plan = (new VerificationPlanner($this->root))->plan([$renamed], VerificationPlan::SCOPE_STANDARD);
        $ran = array_map(static fn (VerificationTarget $target): VerificationResult => new VerificationResult($target, VerificationResult::STATUS_PASS, 0, ''), $plan->targets);

        self::assertContains('phpunit:WiringTest', array_map(static fn (VerificationTarget $target): string => $target->id, $plan->targets));
        $gap = CoverageGap::of($plan, $ran, $this->root);
        self::assertSame([[$renamed], 'incomplete'], [$gap->unchecked, $gap->adjust(VerificationResult::STATUS_PASS)]);
    }

    public function test_one_test_that_names_two_changed_files_is_planned_once_for_both(): void
    {
        $this->inTests(['Unit/WiringTest.php' => "['js/core.js', 'css/zones.css']"]);
        $static = 'packages/semitexa-foo/src/Application/Static/';
        $targets = $this->targets([new ChangedFile($static . 'css/zones.css', ChangedFile::KIND_STYLESHEET), new ChangedFile($static . 'js/core.js', ChangedFile::KIND_CLIENT_SCRIPT)]);

        self::assertCount(1, $targets);
        self::assertSame(
            ['packages/semitexa-foo/tests/Unit/WiringTest.php', 'a test names zones.css', [$static . 'css/zones.css', $static . 'js/core.js'], [$static . 'css/zones.css', $static . 'js/core.js']],
            [$targets[0]->filePath, $targets[0]->reason, $targets[0]->triggeredBy, $targets[0]->namedOnly],
        );
    }

    /** The test of a class that names a script too: it was found for the class, and only named the script. Whichever came first. */
    public function test_a_test_found_for_a_class_reads_the_class_and_only_names_the_script(): void
    {
        $this->command();
        $class = new ChangedFile(self::COMMAND, ChangedFile::KIND_COMMAND);
        $script = new ChangedFile('packages/semitexa-foo/src/Application/Static/js/core.js', ChangedFile::KIND_CLIENT_SCRIPT);
        $test = 'packages/semitexa-foo/tests/Unit/FindingsCommandTest.php';
        $this->write($test, "<?php\n\n'js/core.js';\n");
        $changed = new ChangedFile($test, ChangedFile::KIND_TEST);
        $of = function (ChangedFile ...$files): array {
            $targets = $this->targets(array_values($files));
            self::assertCount(1, $targets);

            return [$targets[0]->id, count($targets[0]->triggeredBy), $targets[0]->namedOnly];
        };

        self::assertSame(['phpunit:FindingsCommandTest', 2, [$script->path]], $of($class, $script));
        self::assertSame(['phpunit:FindingsCommandTest', 2, [$script->path]], $of($script, $class));
        self::assertSame(['phpunit:FindingsCommandTest', 3, [$script->path]], $of($script, $changed, $class));
    }

    /** One file brought the same test twice: as a class the test reads, and by the name of the script it was. */
    public function test_a_file_that_a_test_reads_and_names_counts_as_read(): void
    {
        $targets = ChangedTestTargets::named('tests/CoreTest.php', 'src/Core.php', 'core.js', []);
        self::assertSame(['src/Core.php'], $targets['CoreTest']->namedOnly);
        $targets = ChangedTestTargets::found('tests/CoreTest.php', 'CoreTest', 'src/Core.php', 'matching test found for Core', $targets);
        self::assertSame([['src/Core.php'], []], [$targets['CoreTest']->triggeredBy, $targets['CoreTest']->namedOnly]);
        $targets = ChangedTestTargets::named('tests/CoreTest.php', 'src/Core.php', 'core.js', $targets);
        self::assertSame([['src/Core.php'], []], [$targets['CoreTest']->triggeredBy, $targets['CoreTest']->namedOnly]);
    }

    /** The harness is read as the tests are: a check that leaves one out would plan fewer tests and pass. */
    public function test_a_harness_that_cannot_be_read_is_an_error_naming_it(): void
    {
        $this->inTests(['Support/run.mjs' => "'core.js'", 'Unit/HarnessTest.php' => "'run.mjs'"]);
        $picker = new ReferencingTests($this->root, static fn (string $path): string|false => str_ends_with($path, '.mjs') ? false : (string) file_get_contents($path));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot read ' . $this->root . '/packages/semitexa-foo/tests/Support/run.mjs');
        $picker->planned(new ChangedFile('packages/semitexa-foo/src/Application/Static/js/core.js', ChangedFile::KIND_CLIENT_SCRIPT), []);
    }

    /** @param array<string, string> $files path in the package's tests => what stands in it */
    private function inTests(array $files): void
    {
        foreach ($files as $path => $source) {
            $this->write('packages/semitexa-foo/tests/' . $path, str_ends_with($path, '.php') ? "<?php\n\n{$source};\n" : $source);
        }
    }

    /** @return list<string> the names of the tests, in the order of the plan */
    private function plannedFor(ChangedFile $changed): array
    {
        return array_map(static fn (VerificationTarget $target): string => basename((string) $target->filePath, '.php'), $this->targets([$changed]));
    }

    /**
     * @param list<ChangedFile> $changed
     *
     * @return list<VerificationTarget>
     */
    private function targets(array $changed): array
    {
        $plan = (new VerificationPlanner($this->root))->plan($changed, VerificationPlan::SCOPE_STANDARD);

        return array_values(array_filter($plan->targets, static fn (VerificationTarget $target): bool => $target->type === VerificationTarget::TYPE_PHPUNIT));
    }
}
