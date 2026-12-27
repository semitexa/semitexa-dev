<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * One entry in the set of files to verify. `kind` is resolved by
 * {@see ChangedFileClassifier} from the path alone — lint decisions should
 * never require reading the file.
 *
 * `status` mirrors `git diff --name-status` letters: A(added), M(modified),
 * D(deleted), R(renamed). Deleted files can't be linted or syntax-checked;
 * the planner filters them from execution but keeps them in the plan so the
 * caller sees them in the NDJSON report.
 */
final readonly class ChangedFile
{
    public const STATUS_ADDED    = 'A';
    public const STATUS_MODIFIED = 'M';
    public const STATUS_DELETED  = 'D';
    public const STATUS_RENAMED  = 'R';

    public const KIND_HANDLER      = 'handler';
    public const KIND_LISTENER     = 'listener';
    public const KIND_PAYLOAD      = 'payload';
    public const KIND_RESOURCE     = 'resource';
    public const KIND_SERVICE      = 'service';
    public const KIND_CONTRACT     = 'contract';

    /**
     * A console command in a module or a package.
     *
     * Narrow on purpose. lint:mechanisms belongs on any code that can inline a
     * prompt into an LLM call, and a module console command does exactly that
     * — but putting the lint on KIND_PHP_OTHER to reach it was MEASURED and
     * rejected: that kind is what the verify tooling's own fixtures classify
     * as, so plans built inside tests began executing a real shell-out lint
     * and the suite wedged at ~427 of 8500 with no CPU. A kind that names the
     * directory reaches the same code and cannot reach the fixtures.
     */
    public const KIND_COMMAND      = 'command';
    /**
     * An SSR component class (`Application/Component/`). Its #[AsComponent]
     * name is what templates call it by, so a rename here is a broken
     * component('…') somewhere else — the reason it has a row of its own and
     * does not fall to KIND_PHP_OTHER (see KIND_COMMAND for why that one
     * cannot carry a lint).
     */
    public const KIND_COMPONENT    = 'component';
    public const KIND_TEMPLATE     = 'template';
    /**
     * Browser-side script shipped by a module or package.
     *
     * Split out of KIND_NON_PHP so an edit to client JavaScript can trigger the
     * checks that only make sense for it, without a README change dragging the
     * same work along. No structural expansion, as for KIND_NON_PHP; its PHPUnit
     * targets are the tests that name it, as for a stylesheet, a template, a
     * locale pack and a `*.sh` ({@see ReferencingTests::planned()}).
     */
    public const KIND_CLIENT_SCRIPT = 'client_script';
    /** A stylesheet: nothing fails on a token that does not exist, so a lint reads it. */
    public const KIND_STYLESHEET = 'stylesheet';
    /**
     * A module's or package's locale pack (View/locales/*.json): it fails silently, so a lint
     * reads it (tk-verify-reads-locale-packs), and the tests that name its folder.
     */
    public const KIND_LOCALE_PACK = 'locale_pack';
    /**
     * A shell script: any `*.sh`, and a file without an extension in a `bin`
     * directory (`bin/semitexa`). The path cannot say which shell runs it, so
     * lint:shell-fallbacks reads the shebang, and the tests that name a `*.sh`.
     */
    public const KIND_SHELL_SCRIPT = 'shell_script';
    public const KIND_TEST         = 'test';
    /**
     * Phase 6f.5: support classes that live under a `tests/` tree but
     * are not themselves PHPUnit test cases — fixtures, stubs,
     * helpers, traits, builders. Distinguishing them from
     * {@see self::KIND_TEST} prevents the planner from invoking
     * `phpunit` on a class that does not extend `TestCase`. Changes
     * to fixtures still flow through the related-tests path so the
     * suites that actually load the fixture get re-run.
     */
    public const KIND_TEST_FIXTURE = 'test_fixture';
    /**
     * A documentation snippet (`*.example.php`, e.g. semitexa-demo's
     * resources/examples): shown to readers, never loaded. It lives in a
     * fictional App\ namespace, so a rule that resolves class names —
     * phpstan_di's brokenFqcn above all — fails on every such file for a
     * reason no edit can remove. Syntax is still checked.
     */
    public const KIND_EXAMPLE      = 'example';
    public const KIND_PHP_OTHER    = 'php_other';
    public const KIND_NON_PHP      = 'non_php';

    public function __construct(
        public string $path,
        public string $kind,
        public string $status = self::STATUS_MODIFIED,
        // For STATUS_RENAMED, the pre-rename (old) repo-relative path. The
        // broken-FQCN guard resolves the OLD FQCN from this so consumers of the
        // renamed symbol's previous name are still queried. Null otherwise.
        public ?string $originalPath = null,
    ) {}
}
