<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFileClassifier;
use Semitexa\Dev\Application\Service\Ai\Verify\ContractMoveResolver;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\Dependencies\DependencyLint;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlanner;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;

/**
 * Target selection pinned END TO END: a real path in, the lint set it must
 * trigger out.
 *
 * The two halves were already covered separately — ChangedFileClassifierTest
 * pins path → kind, VerificationPlannerTest pins kind → lints — but not for
 * every kind, and never joined up. That split is how the Application/Service
 * defect survived: each half looked tested, and the seam between them was
 * where a service diff selected no lint:di at all and two commits shipped
 * against a green 11/11 with zero skipped.
 *
 * The failure mode has no symptom. A rule that stops matching does not error;
 * it produces a smaller plan, and a smaller plan passes faster. So this walks
 * the whole KIND_LINT_MAP from the outside, and the coverage assertion below
 * fails when a kind is added to the map without a case here — otherwise the
 * next kind is unpinned in exactly the same silence.
 */
final class VerifyTargetSelectionEndToEndTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-verify-e2e-' . uniqid();
        mkdir($this->root . '/tests', 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            foreach ((array) scandir($this->root) as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $this->root . '/' . $entry;
                is_dir($path) ? @rmdir($path) : @unlink($path);
            }
            @rmdir($this->root);
        }
    }

    /**
     * Every path is written twice — once under a package source tree, once
     * under `src/modules` — because the framework's own code lives in the first and
     * an application's in the second, and a rule that quietly matched only one
     * of them would leave half the tree unverified.
     *
     * @return array<string, array{string, string, list<string>}>
     */
    public static function selectionProvider(): array
    {
        $cases = [
            'handler' => [
                'Application/Handler/PayloadHandler/GetThingHandler.php',
                ChangedFile::KIND_HANDLER,
                // lint:mechanisms rides along here too: a handler can inline a
                // heredoc straight into an LLM call, and a diff holding only a
                // handler would otherwise pass standard verification.
                // lint:inline-script rides both locations — a handler that
                // writes a whole HTML document is where the OS apps put theirs.
                ['lint:di', 'lint:handlers', 'lint:inline-script', 'lint:mechanisms'],
            ],
            'component' => [
                'Application/Component/ThingComponent.php',
                ChangedFile::KIND_COMPONENT,
                // Its #[AsComponent] name is what templates call it by: a
                // rename here is a broken component('…') in some template.
                // Its #[AsUiContract] examples are refused when invalid.
                ['lint:components', 'lint:di', 'lint:ui-contracts'],
            ],
            'console command' => [
                'Application/Console/Command/SyncCommand.php',
                ChangedFile::KIND_COMMAND,
                // Container-managed like a service, and able to hold a prompt
                // in a heredoc like a handler. Until this kind existed it fell
                // through to the catch-all and selected nothing at all.
                ['lint:di', 'lint:mechanisms'],
            ],
            'domain listener' => [
                'Application/Handler/DomainListener/ThingChangedListener.php',
                ChangedFile::KIND_LISTENER,
                // A listener can call an LLM with an inline heredoc exactly as a
                // handler or a service can; the execution shape is what decides,
                // not the directory.
                ['lint:di', 'lint:mechanisms', 'lint:scoping'],
            ],
            'server lifecycle listener' => [
                // Ordering-sensitive: this fragment must stay ABOVE the generic
                // Application/Service/ rule or a lifecycle listener silently
                // becomes a service and loses nothing visible — both kinds
                // select lint:di, so only lint:scoping vs lint:handlers would
                // ever have shown it.
                'Application/Service/Server/Lifecycle/WireThingListener.php',
                ChangedFile::KIND_LISTENER,
                ['lint:di', 'lint:mechanisms', 'lint:scoping'],
            ],
            'payload' => [
                'Application/Payload/Request/GetThingPayload.php',
                ChangedFile::KIND_PAYLOAD,
                ['lint:access', 'lint:di', 'lint:responses', 'lint:transport-doors'],
            ],
            'resource' => [
                'Application/Resource/Response/ThingResource.php',
                ChangedFile::KIND_RESOURCE,
                // A slot resource declares deferred: true; only a template can
                // make that true, so touching either half schedules the audit.
                ['lint:deferred-slots', 'lint:responses'],
            ],
            'application service' => [
                'Application/Service/Thing/ThingCatalog.php',
                ChangedFile::KIND_SERVICE,
                ['lint:di', 'lint:mechanisms', 'lint:scoping'],
            ],
            'domain service' => [
                'Domain/Service/ThingPolicy.php',
                ChangedFile::KIND_SERVICE,
                ['lint:di', 'lint:mechanisms', 'lint:scoping'],
            ],
            'contract' => [
                // A contract change auto-expands the scope to broad, so it
                // selects EVERY lint rather than the ['lint:di'] its map entry
                // names. Pinned at the widened set on purpose: the risk with a
                // contract is a plan that narrows, and narrowing is exactly what
                // would not be noticed.
                'Domain/Contract/ThingRepositoryInterface.php',
                ChangedFile::KIND_CONTRACT,
                [
                    'lint:access',
                    'lint:components',
                    'lint:css-tokens',
                    'lint:deferred-slots',
                    'lint:deferred-twig',
                    'lint:dependencies',
                    'lint:di',
                    'lint:graph-extractors',
                    'lint:handlers',
                    'lint:inline-script',
                    'lint:locales',
                    'lint:mechanisms',
                    'lint:responses',
                    'lint:scoping',
                    'lint:shell-fallbacks',
                    'lint:templates',
                    'lint:transport-doors',
                    'lint:ui-contracts',
                ],
            ],
        ];

        $out = [];
        foreach ($cases as $name => [$suffix, $kind, $lints]) {
            // lint:mechanisms scans src/modules only, so scheduling it for a
            // package path produced a target that ran, examined nothing in the
            // diff, and passed — indistinguishable from a clean result. The two
            // locations therefore select DIFFERENT sets, and that difference is
            // the thing worth pinning.
            //
            // Broad scope is exempt, and deliberately: it schedules every lint
            // under "broad scope — every lint is required", a blanket run that
            // never claimed per-file relevance. The contract row below is pinned
            // at that widened set because the risk with a contract is a plan that
            // narrows.
            $isBroad = count($lints) === count(self::everyLint());
            $packageLints = $isBroad ? $lints : array_values(array_filter(
                $lints,
                static fn (string $lint): bool => $lint !== 'lint:mechanisms',
            ));
            // A package's own code is also read for what it loads from packages it does not require
            // (tk-lint-dependencies-gate); a module's code is no package's. Every
            // row names PHP under a package's src/, so it is expected outright,
            // not by asking the covers() the planner asks too (review, dev#355).
            if (!$isBroad) {
                self::assertStringEndsWith('.php', $suffix);
                $packageLints[] = 'lint:dependencies';
                sort($packageLints);
            }

            $out[$name . ' (package)'] = ['packages/semitexa-ssr/src/' . $suffix, $kind, $packageLints];
            $out[$name . ' (module)'] = ['src/modules/Foo/src/' . $suffix, $kind, $lints];
        }

        return $out;
    }

    /**
     * The full lint set, read from the planner so this test cannot drift from it.
     *
     * @return list<string>
     */
    private static function everyLint(): array
    {
        /** @var list<string> $all */
        $all = new \ReflectionClassConstant(VerificationPlanner::class, 'ALL_LINTS')->getValue();

        return $all;
    }

    /**
     * @param list<string> $expectedLints
     */
    #[Test]
    #[DataProvider('selectionProvider')]
    public function a_path_selects_the_lints_its_kind_is_meant_to_trigger(
        string $path,
        string $expectedKind,
        array $expectedLints,
    ): void {
        $classified = (new ChangedFileClassifier())->classify($path);
        self::assertSame($expectedKind, $classified->kind, "classification of {$path}");

        $plan = $this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD);

        $commands = $this->lintCommandNames($plan);
        sort($commands);

        self::assertSame($expectedLints, $commands, "lints selected for {$path}");
    }

    #[Test]
    public function a_stylesheet_selects_the_token_lint(): void
    {
        $classified = (new ChangedFileClassifier())->classify('src/modules/Foo/src/Application/Static/css/foo.css');
        self::assertSame(ChangedFile::KIND_STYLESHEET, $classified->kind);

        $plan = $this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD);

        self::assertContains('lint:css-tokens', array_map(static fn ($target): string => (string) ($target->commandName ?? ''), $plan->targets));
    }

    #[Test]
    public function a_template_selects_the_token_lint(): void
    {
        $classified = (new ChangedFileClassifier())->classify('src/modules/Foo/src/Application/View/templates/pages/foo.html.twig');
        self::assertSame(ChangedFile::KIND_TEMPLATE, $classified->kind);

        self::assertContains('lint:css-tokens', $this->lintCommandNames($this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD)));
    }

    /** tk-verify-reads-locale-packs: a pack was non_php, read by nothing, so its task stayed incomplete. */
    #[Test]
    public function a_locale_pack_selects_the_locale_lint_where_the_loader_reads_packs(): void
    {
        foreach (['src/modules/Marketplace/src/Application/View/locales/ka.json', 'src/modules/Legacy/Application/View/locales/en.json', 'packages/semitexa-cms/src/Application/View/locales/uk.json'] as $path) {
            $classified = (new ChangedFileClassifier())->classify($path);
            self::assertSame(ChangedFile::KIND_LOCALE_PACK, $classified->kind, $path);
            self::assertSame(['lint:locales'], $this->lintCommandNames($this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD)), $path);
        }
        // Another JSON is no pack: composer.json, a fixture, a locales directory the loader never reads.
        foreach (['packages/semitexa-cms/composer.json', 'src/modules/Foo/tests/fixtures/locales/en.json', 'resources/locales/en.json'] as $path) {
            self::assertSame(ChangedFile::KIND_NON_PHP, (new ChangedFileClassifier())->classify($path)->kind, $path);
        }
    }

    /** tk-verify-catches-review-no-classes: a shell script was non_php, so no check read the fallback that could never run. */
    #[Test]
    public function a_shell_script_selects_the_shell_fallback_lint(): void
    {
        foreach (['bin/semitexa', 'packages/semitexa-ultimate/bin/semitexa', 'packages/semitexa-installer/scaffold/bin/semitexa', 'bin/semitexa-router', 'packages/semitexa-dev/resources/skills-install.sh', '.claude/skills/codereview/scripts/commit.sh'] as $path) {
            $classified = (new ChangedFileClassifier())->classify($path);
            self::assertSame(ChangedFile::KIND_SHELL_SCRIPT, $classified->kind, $path);
            $plan = $this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD);
            self::assertSame(['lint:shell-fallbacks'], $this->lintCommandNames($plan), $path);
            // A script has no PHP to parse and no test named after it.
            self::assertSame([], array_values(array_filter($plan->targets, static fn (VerificationTarget $t): bool => in_array($t->type, [VerificationTarget::TYPE_SYNTAX, VerificationTarget::TYPE_PHPUNIT], true))), $path);
        }
        // No script: a file with an extension under bin/, a document about one, a directory that only starts with the word.
        foreach (['bin/notes.md', 'docs/semitexa.sh.md', 'packages/semitexa-dev/sbin/tool', 'cabin/semitexa'] as $path) {
            self::assertSame(ChangedFile::KIND_NON_PHP, (new ChangedFileClassifier())->classify($path)->kind, $path);
        }
        self::assertSame(ChangedFile::KIND_PHP_OTHER, (new ChangedFileClassifier())->classify('bin/tool.php')->kind);
    }

    /** Review, dev#282: a root-level script is in no directory the lint walks, so a target that names it must hand it over. */
    #[Test]
    public function the_shell_fallback_lint_is_given_the_changed_scripts(): void
    {
        $classifier = new ChangedFileClassifier();
        $scripts = [$classifier->classify('deploy.sh'), $classifier->classify('bin/semitexa')];
        $input = $this->shellLintInput(...);

        self::assertSame(['--file' => ['deploy.sh', 'bin/semitexa']], $input($scripts, VerificationPlan::SCOPE_STANDARD));
        // A broad run reads the whole project, and the changed scripts its walk would miss.
        self::assertSame(['--file' => ['deploy.sh', 'bin/semitexa'], '--all' => true], $input($scripts, VerificationPlan::SCOPE_BROAD));
        self::assertSame([], $input([$classifier->classify('src/modules/Foo/src/Domain/Service/A.php')], VerificationPlan::SCOPE_BROAD));
    }

    /**
     * tk-verify-catches-review-no-classes, class 5: an extractor is a service by its path, and by its path also gets the lint that reads it.
     * So does every other PHP file of the package (review of f2808af): a helper an extractor reaches is read like the extractor,
     * and a test is what an accept names.
     */
    #[Test]
    public function php_of_project_graph_selects_the_extractor_lint_beside_its_kinds(): void
    {
        $classifier = new ChangedFileClassifier();
        foreach (['packages/semitexa-project-graph/src/Application/Service/Extractor/TemplateRenderExtractor.php', 'packages/semitexa-project-graph/src/Application/Service/Extractor/Attribute/UiNavigationExtractor.php'] as $path) {
            $classified = $classifier->classify($path);
            self::assertSame(ChangedFile::KIND_SERVICE, $classified->kind, $path);
            $names = $this->lintCommandNames($this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD));
            sort($names);
            self::assertSame(['lint:dependencies', 'lint:di', 'lint:graph-extractors', 'lint:scoping'], $names, $path);
        }
        foreach ([
            'packages/semitexa-project-graph/src/Application/Service/Parser/ClassDeclarationReader.php' => ['lint:dependencies', 'lint:di', 'lint:graph-extractors', 'lint:scoping'],
            'packages/semitexa-project-graph/src/Application/Service/Index/IncrementalEngine.php' => ['lint:dependencies', 'lint:di', 'lint:graph-extractors', 'lint:scoping'],
            'packages/semitexa-project-graph/tests/Integration/UiFlowRefreshConvergenceTest.php' => ['lint:graph-extractors', 'lint:test-integrity'],
            // A document in the directory, a same-named directory elsewhere: each keeps what its kind selects.
            'packages/semitexa-project-graph/src/Application/Service/Extractor/NOTES.md' => [],
            'packages/semitexa-dev/src/Application/Service/Extractor/Thing.php' => ['lint:dependencies', 'lint:di', 'lint:scoping'],
            'src/modules/Shop/src/Application/Service/Extractor/Thing.php' => ['lint:di', 'lint:mechanisms', 'lint:scoping'],
        ] as $path => $expected) {
            $names = $this->lintCommandNames($this->planner()->plan([$classifier->classify($path)], VerificationPlan::SCOPE_STANDARD));
            sort($names);
            self::assertSame($expected, $names, $path);
        }
    }

    #[Test]
    public function the_extractor_lint_is_given_the_changed_files_of_the_package(): void
    {
        $classifier = new ChangedFileClassifier();
        $paths = ['packages/semitexa-project-graph/src/Application/Service/Extractor/ExtractorPipeline.php', 'packages/semitexa-project-graph/src/Application/Service/Extractor/Ast/ClassScope.php'];
        $changed = [...array_map($classifier->classify(...), $paths), $classifier->classify('packages/semitexa-dev/src/Application/Service/Index/Engine.php')];
        $other = [$classifier->classify('src/modules/Foo/src/Domain/Service/A.php')];

        // Only the package's files are handed over: the other service of the same change did not schedule it.
        self::assertSame(['--file' => $paths], $this->lintInput('lint:graph-extractors', $changed, VerificationPlan::SCOPE_STANDARD));
        self::assertSame(['--file' => $paths, '--all' => true], $this->lintInput('lint:graph-extractors', $changed, VerificationPlan::SCOPE_BROAD));
        // A broad run with no extractor changed reads the directory: no --file, so the lint's own default.
        self::assertSame([], $this->lintInput('lint:graph-extractors', $other, VerificationPlan::SCOPE_BROAD));
        self::assertNull($this->lintInput('lint:graph-extractors', $other, VerificationPlan::SCOPE_STANDARD));
        self::assertNull($this->lintInput('lint:graph-extractors', $changed, VerificationPlan::SCOPE_MINIMAL));
        // A changed test is handed over too: the lint reads every extractor for it, since an accept may name it.
        $test = 'packages/semitexa-project-graph/tests/Integration/UiFlowRefreshConvergenceTest.php';
        self::assertSame(['--file' => [$test]], $this->lintInput('lint:graph-extractors', [$classifier->classify($test)], VerificationPlan::SCOPE_STANDARD));
    }

    /**
     * Review, semitexa-dev#316: a deleted or renamed test may be the one an accept names, and a deleted
     * helper one an extractor still imports. The lint reads the project for a path with no file.
     */
    #[Test]
    public function a_deleted_or_renamed_file_of_project_graph_still_selects_the_extractor_lint(): void
    {
        $test = 'packages/semitexa-project-graph/tests/Integration/UiFlowRefreshConvergenceTest.php';
        $extractor = 'packages/semitexa-project-graph/src/Application/Service/Extractor/TemplateRenderExtractor.php';
        // A deleted test selected lint:test-integrity before this; a deleted service selected nothing.
        // A deleted package source may be a baselined one, so lint:dependencies too (review, dev#355).
        foreach ([$test => [ChangedFile::KIND_TEST, ['lint:graph-extractors', 'lint:test-integrity'], ['lint:test-integrity']], $extractor => [ChangedFile::KIND_SERVICE, ['lint:dependencies', 'lint:graph-extractors'], []]] as $path => [$kind, $expected, $minimal]) {
            $deleted = new ChangedFile($path, $kind, ChangedFile::STATUS_DELETED);
            $names = $this->lintCommandNames($this->planner()->plan([$deleted], VerificationPlan::SCOPE_STANDARD));
            sort($names);
            self::assertSame($expected, $names, $path);
            self::assertSame(['--file' => [$path]], $this->lintInput('lint:graph-extractors', [$deleted], VerificationPlan::SCOPE_STANDARD));
            self::assertSame($minimal, $this->lintCommandNames($this->planner()->plan([$deleted], VerificationPlan::SCOPE_MINIMAL)), $path);
        }

        // Renamed out of the package: the new path selects what its kind does, and the old one the lint.
        $renamed = new ChangedFile('src/modules/Shop/tests/Unit/MovedTest.php', ChangedFile::KIND_TEST, ChangedFile::STATUS_RENAMED, originalPath: $test);
        self::assertSame(['--file' => [$test]], $this->lintInput('lint:graph-extractors', [$renamed], VerificationPlan::SCOPE_STANDARD));
    }

    /** A deleted script leaves nothing to read, and the lint compares it with no other file. */
    #[Test]
    public function a_deleted_shell_script_selects_no_lint(): void
    {
        $deleted = new ChangedFile('bin/semitexa-router', ChangedFile::KIND_SHELL_SCRIPT, ChangedFile::STATUS_DELETED);

        self::assertSame([], $this->lintCommandNames($this->planner()->plan([$deleted], VerificationPlan::SCOPE_STANDARD)));
    }

    /** A deleted pack is a language gone from its directory: the lint still reads the others. */
    #[Test]
    public function a_deleted_locale_pack_still_selects_the_locale_lint(): void
    {
        $deleted = new ChangedFile('src/modules/Marketplace/src/Application/View/locales/ro.json', ChangedFile::KIND_LOCALE_PACK, ChangedFile::STATUS_DELETED);

        self::assertContains('lint:locales', $this->lintCommandNames($this->planner()->plan([$deleted], VerificationPlan::SCOPE_STANDARD)));
    }

    /** REGRESSION (review dev#216): the stylesheet holding a declaration may be the one deleted. */
    #[Test]
    public function a_deleted_stylesheet_still_selects_the_token_lint(): void
    {
        $deleted = new ChangedFile('src/modules/Foo/src/Application/Static/css/tokens.css', ChangedFile::KIND_STYLESHEET, ChangedFile::STATUS_DELETED);

        self::assertContains('lint:css-tokens', $this->lintCommandNames($this->planner()->plan([$deleted], VerificationPlan::SCOPE_STANDARD)));
    }

    #[Test]
    public function a_client_script_selects_the_mechanism_lint(): void
    {
        // The only kind decided by extension rather than by directory, and the
        // only one whose whole point is catching a framework mechanism rebuilt
        // by hand in the browser. Unpinned on both sides until now.
        $classified = (new ChangedFileClassifier())->classify('src/modules/Foo/public/js/disclosure.js');
        self::assertSame(ChangedFile::KIND_CLIENT_SCRIPT, $classified->kind);

        $plan = $this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD);

        self::assertSame(['lint:mechanisms'], $this->lintCommandNames($plan));
    }

    #[Test]
    public function a_package_that_contains_the_modules_segment_is_still_a_package(): void
    {
        // The guard is anchored, not a substring: lint:mechanisms scans the
        // REPOSITORY-ROOT src/modules, so a package path that happens to carry
        // that segment is not somewhere it looks, and scheduling it there is the
        // same empty pass the guard exists to prevent.
        $classified = (new ChangedFileClassifier())
            ->classify('packages/acme/src/modules/Foo/src/Application/Service/Thing.php');

        $plan = $this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD);

        self::assertNotContains('lint:mechanisms', $this->lintCommandNames($plan));
    }

    #[Test]
    public function a_package_client_script_does_not_schedule_a_lint_that_cannot_see_it(): void
    {
        // The same rule from the other side. lint:mechanisms takes no path from
        // the executor and scans src/modules, so for a file under packages/ it
        // would have reported a pass having examined nothing of the diff.
        $classified = (new ChangedFileClassifier())->classify('packages/semitexa-ssr/src/Application/Static/js/disclosure.js');
        self::assertSame(ChangedFile::KIND_CLIENT_SCRIPT, $classified->kind);

        $plan = $this->planner()->plan([$classified], VerificationPlan::SCOPE_STANDARD);

        self::assertSame([], $this->lintCommandNames($plan));
    }

    /**
     * The lint row above is withheld for packages/, which left a package's
     * shipped JavaScript read by no check at all: a syntax error in ui-core.js
     * planned module_structure and nothing else. Every client script, in a
     * package or a module, at every scope, gets a syntax target that reads it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function clientScriptProvider(): iterable
    {
        foreach ([
            'package static js'     => 'packages/semitexa-platform-ui/src/Application/Static/js/ui-core.js',
            'package resources js'  => 'packages/semitexa-platform-ui/resources/assets/js/ui-core.js',
            'package module script' => 'packages/semitexa-ssr/src/Application/Static/js/island.mjs',
            'module js'             => 'src/modules/Foo/src/Application/Static/js/disclosure.js',
        ] as $label => $path) {
            foreach ([VerificationPlan::SCOPE_MINIMAL, VerificationPlan::SCOPE_STANDARD, VerificationPlan::SCOPE_BROAD] as $scope) {
                yield "{$label} @ {$scope}" => [$path, $scope];
            }
        }
    }

    #[Test]
    #[DataProvider('clientScriptProvider')]
    public function every_client_script_selects_a_syntax_check_that_reads_it(string $path, string $scope): void
    {
        $classified = (new ChangedFileClassifier())->classify($path);
        self::assertSame(ChangedFile::KIND_CLIENT_SCRIPT, $classified->kind);

        $plan = $this->planner()->plan([$classified], $scope);

        $syntax = array_values(array_filter(
            $plan->targets,
            static fn (VerificationTarget $t): bool => $t->type === VerificationTarget::TYPE_SYNTAX,
        ));
        self::assertCount(1, $syntax, "no syntax target for {$path} at {$scope}");
        self::assertSame("syntax:{$path}", $syntax[0]->id);
        self::assertSame($path, $syntax[0]->filePath);
        self::assertSame([$path], $syntax[0]->triggeredBy);
    }

    #[Test]
    public function a_non_script_asset_gets_no_javascript_syntax_check(): void
    {
        // Extension-decided, so the rule must not reach a stylesheet or a map.
        foreach (['packages/semitexa-platform-ui/src/Application/Static/css/ui.css', 'packages/x/src/Application/Static/js/ui.js.map'] as $path) {
            $file = (new ChangedFileClassifier())->classify($path);
            // The subject is pinned first, so an empty plan cannot pass vacuously.
            self::assertSame($path, $file->path);
            self::assertNotSame(ChangedFile::KIND_CLIENT_SCRIPT, $file->kind, "{$path} must not classify as a client script");
            $plan = $this->planner()->plan([$file], VerificationPlan::SCOPE_STANDARD);
            $syntax = array_filter($plan->targets, static fn (VerificationTarget $t): bool => $t->type === VerificationTarget::TYPE_SYNTAX);
            self::assertCount(0, $syntax, "{$path} must not get a syntax target");
        }
    }

    #[Test]
    public function every_kind_in_the_lint_map_is_covered_here(): void
    {
        $map = new \ReflectionClassConstant(VerificationPlanner::class, 'KIND_LINT_MAP');
        /** @var array<string, list<string>> $lintMap */
        $lintMap = $map->getValue();

        $covered = [ChangedFile::KIND_CLIENT_SCRIPT, ChangedFile::KIND_STYLESHEET, ChangedFile::KIND_LOCALE_PACK, ChangedFile::KIND_SHELL_SCRIPT];
        foreach (self::selectionProvider() as [$_path, $kind, $_lints]) {
            $covered[] = $kind;
        }
        // Templates are pinned by their own dedicated suite, which knows about
        // deferred-twig; duplicating that here would drift from it.
        $covered[] = ChangedFile::KIND_TEMPLATE;

        $missing = array_values(array_diff(array_keys($lintMap), array_unique($covered)));

        self::assertSame([], $missing, sprintf(
            'KIND_LINT_MAP gained %s with no end-to-end case. An unpinned kind cannot fail loudly — '
            . 'a rule that stops matching just makes the plan smaller, and a smaller plan passes faster.',
            implode(', ', $missing),
        ));
    }

    /**
     * @param list<ChangedFile> $files
     * @return array<string, string|bool|list<string>>|null what lint:shell-fallbacks is run with; null when it is not planned
     */
    private function shellLintInput(array $files, string $scope): ?array
    {
        return $this->lintInput('lint:shell-fallbacks', $files, $scope);
    }

    /**
     * @param list<ChangedFile> $files
     * @return array<string, string|bool|list<string>>|null what the lint is run with; null when it is not planned
     */
    private function lintInput(string $lint, array $files, string $scope): ?array
    {
        foreach ($this->planner()->plan($files, $scope)->targets as $target) {
            if ($target->commandName === $lint) {
                return $target->commandInput;
            }
        }

        return null;
    }

    private function planner(): VerificationPlanner
    {
        return new VerificationPlanner(
            $this->root,
            new ChangedFileClassifier(),
            null,
            new ContractMoveResolver($this->root),
        );
    }

    /** @return list<string> */
    private function lintCommandNames(VerificationPlan $plan): array
    {
        $names = [];
        foreach ($plan->targets as $target) {
            if ($target->type === VerificationTarget::TYPE_LINT && $target->commandName !== null) {
                $names[] = $target->commandName;
            }
        }

        return array_values(array_unique($names));
    }
}
