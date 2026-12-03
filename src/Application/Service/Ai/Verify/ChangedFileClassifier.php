<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * Pure path → kind classifier. Never reads the file — the point is for the
 * planner to decide lint scope from just a git diff name list, without
 * autoloading anything.
 *
 * The fragment table mirrors {@see \Semitexa\Dev\Application\Service\Ai\Similarity\SimilarityIndexBuilder}
 * so the two stay aligned: if the similarity index recognises a path, the
 * verifier does too.
 */
final class ChangedFileClassifier
{
    private const PHP_FRAGMENT_RULES = [
        '/Application/Handler/PayloadHandler/' => ChangedFile::KIND_HANDLER,
        '/Application/Handler/DomainListener/' => ChangedFile::KIND_LISTENER,
        '/Application/Payload/Request/'        => ChangedFile::KIND_PAYLOAD,
        '/Application/Resource/Response/'      => ChangedFile::KIND_RESOURCE,
        // More specific than the generic Application/Service/ rule below, so it
        // must stay above it: first match wins.
        '/Application/Service/Server/Lifecycle/' => ChangedFile::KIND_LISTENER,
        // Container-managed services live here by MODULE_STRUCTURE convention.
        // Without this rule every #[AsService] class fell through to
        // KIND_PHP_OTHER and never selected lint:di, so a service-only diff
        // verified green while violating DI rules outright.
        '/Application/Service/'                => ChangedFile::KIND_SERVICE,
        '/Domain/Service/'                     => ChangedFile::KIND_SERVICE,
        // A scheduled job is #[AsService] too (the worker builds it through the
        // container), so its canonical home keeps the same checks a job under
        // Application/Service/ gets.
        '/Application/Job/'                    => ChangedFile::KIND_SERVICE,
        // So is a form under Application/Ui/Form (#[AsService] #[ExecutionScoped]).
        '/Application/Ui/Form/'                => ChangedFile::KIND_SERVICE,
        '/Domain/Contract/'                    => ChangedFile::KIND_CONTRACT,
        // Console commands are container-managed like a service and can inline
        // a prompt like a handler, so they need a row of their own rather than
        // falling through to KIND_PHP_OTHER — see ChangedFile::KIND_COMMAND for
        // why the catch-all could not carry it.
        '/Application/Console/Command/'        => ChangedFile::KIND_COMMAND,
        '/Application/Component/'              => ChangedFile::KIND_COMPONENT,
    ];

    /**
     * Path-segment names that mark a sub-tree of `tests/` as fixture /
     * stub / support code. A `.php` file under any of these — at any
     * depth below `/tests/` — is classified as
     * {@see ChangedFile::KIND_TEST_FIXTURE} regardless of its own
     * filename. The planner uses that to skip direct `phpunit`
     * invocation for files that are not real PHPUnit cases.
     */
    private const FIXTURE_DIR_SEGMENTS = [
        '/Fixtures/',
        '/Fixture/',
        '/Stubs/',
        '/Stub/',
        '/Support/',
        '/Helpers/',
        '/Helper/',
        '/Traits/',
        '/Builders/',
        '/Builder/',
        '/Doubles/',
        '/Mocks/',
    ];

    /**
     * `$originalPath` belongs to the constructor, not to a later assignment:
     * ChangedFile is a readonly class, so `$file->originalPath = ...` on the
     * returned object is a fatal `Cannot modify readonly property`. Every
     * rename reaching `--git-ref` took that path. Found while wiring renames
     * through `--dirty` in review of dev#84.
     */
    public function classify(
        string $path,
        string $status = ChangedFile::STATUS_MODIFIED,
        ?string $originalPath = null,
    ): ChangedFile {
        $kind = $this->resolveKind($path);
        return new ChangedFile($path, $kind, $status, $originalPath);
    }

    private function resolveKind(string $path): string
    {
        $normalised = '/' . ltrim($path, '/');

        if (str_ends_with($path, '.twig')) {
            return ChangedFile::KIND_TEMPLATE;
        }
        if (str_ends_with($path, '.js') || str_ends_with($path, '.mjs')) {
            return ChangedFile::KIND_CLIENT_SCRIPT;
        }
        if (str_ends_with($path, '.css')) {
            return ChangedFile::KIND_STYLESHEET;
        }
        // Where JsonFileLoader reads packs from: src/Application/View/locales or Application/View/locales.
        if (str_ends_with($path, '.json') && preg_match('~/Application/View/locales/[^/]+\.json$~', $normalised) === 1) {
            return ChangedFile::KIND_LOCALE_PACK;
        }
        // bin/semitexa has no extension: a file without one in a bin directory is taken for a script, and the lint reads its shebang.
        if (str_ends_with($path, '.sh') || preg_match('~/bin/[^/.]+$~', $normalised) === 1) {
            return ChangedFile::KIND_SHELL_SCRIPT;
        }
        if (!str_ends_with($path, '.php')) {
            return ChangedFile::KIND_NON_PHP;
        }
        if (str_ends_with($path, '.example.php')) {
            return ChangedFile::KIND_EXAMPLE;
        }
        if ($this->isTest($normalised)) {
            return $this->isFixtureLike($normalised)
                ? ChangedFile::KIND_TEST_FIXTURE
                : ChangedFile::KIND_TEST;
        }
        foreach (self::PHP_FRAGMENT_RULES as $fragment => $kind) {
            if (str_contains($normalised, $fragment)) {
                return $kind;
            }
        }
        return ChangedFile::KIND_PHP_OTHER;
    }

    /**
     * A path is "test-tree" if it lives under `/tests/` OR if its
     * basename ends in `Test.php`. Both branches still land in the
     * test family; the fixture sub-classification narrows it.
     */
    private function isTest(string $normalised): bool
    {
        if (str_contains($normalised, '/tests/')) {
            return true;
        }
        return str_ends_with($normalised, 'Test.php');
    }

    /**
     * Within a `/tests/` tree, files that do NOT end in `Test.php`
     * AND that live under a fixture-like sub-directory (Fixtures/,
     * Stubs/, Support/, Helpers/, Traits/, Builders/, Doubles/,
     * Mocks/, …) are fixtures. Files that DO end in `Test.php` are
     * always real test classes regardless of where they live.
     *
     * The pure-path basis is intentional: the classifier never reads
     * the file, so `class extends TestCase` is not consulted. The
     * filename + segment check is conservative — it would only
     * misclassify a `*Test.php` placed inside a `Fixtures/` directory,
     * which would be a project convention violation in any case.
     */
    private function isFixtureLike(string $normalised): bool
    {
        if (str_ends_with($normalised, 'Test.php')) {
            return false;
        }
        foreach (self::FIXTURE_DIR_SEGMENTS as $segment) {
            if (str_contains($normalised, $segment)) {
                return true;
            }
        }
        // Any other `.php` file under `/tests/` whose basename does
        // NOT end in `Test.php` is also support code (TestCase base
        // classes, abstract test scaffolding, helper traits placed
        // directly under tests/Unit/, …) — treat as fixture so the
        // planner doesn't try to phpunit-invoke it.
        return str_contains($normalised, '/tests/');
    }
}
