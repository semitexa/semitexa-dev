<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

use Semitexa\Dev\Application\Console\Command\ScaffoldSyncDocsCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\PhpstanExcludedPaths;
use Semitexa\Dev\Application\Service\Ai\Verify\Structure\ModuleStructureTargetResolver;
use Semitexa\Dev\Application\Service\Capability\CapabilityIndex;

/**
 * Deterministic planner: changed file list + requested scope → VerificationPlan.
 *
 * Scope contract:
 *   - `minimal`  syntax only (`php -l` per .php, `node --check` per client .js/.mjs)
 *   - `standard` syntax + kind-mapped lints + related test files
 *   - `broad`    all lints + syntax + related tests
 *
 * Auto-expansion (standard → broad):
 *   - any changed file is under `/Domain/Contract/` (contracts ripple)
 *   - total changed-file count ≥ `AUTO_EXPAND_FILE_THRESHOLD`
 *
 * Deliberately conservative: expansions are listed in the plan so the NDJSON
 * report explains *why* the scope widened. Callers always see what they asked
 * for plus any bumps.
 */
final class VerificationPlanner
{
    private const AUTO_EXPAND_FILE_THRESHOLD = 15;

    /**
     * Kind → list<command-name>. The `@all` marker means "every lint" — used
     * only when scope is effectively `broad`.
     */
    private const KIND_LINT_MAP = [
        // lint:mechanisms sits on the handler row as well as the service row: a handler can
        // inline a heredoc straight into an LLM call, and a diff holding only a handler would
        // otherwise pass until some unrelated service change happened to schedule the lint.
        ChangedFile::KIND_HANDLER  => ['lint:handlers', 'lint:di', 'lint:mechanisms', 'lint:inline-script'],
        // A domain listener can call an LLM with an inline heredoc exactly as a
        // handler or a service can, so lint:mechanisms rides this row too — the
        // execution shape is what matters, not which directory it sits in.
        ChangedFile::KIND_LISTENER => ['lint:di', 'lint:scoping', 'lint:mechanisms'],
        // A payload declares routes: lint:transport-doors keeps /__ traffic to KISS and HUG,
        // and lint:access checks its access attributes before its first request does.
        ChangedFile::KIND_PAYLOAD  => ['lint:responses', 'lint:di', 'lint:transport-doors', 'lint:access'],
        // A slot resource is where `deferred: true` is written, and the only
        // thing that makes it true is a template calling layout_slot_deferred.
        // The two live in different files, so a diff touching either one is
        // where the disagreement can be caught.
        ChangedFile::KIND_RESOURCE => ['lint:responses', 'lint:deferred-slots'],
        // lint:mechanisms joined the service row when the prompt.catalog detector
        // landed: every measured case of a prompt compiled into PHP was a service
        // holding it in a heredoc const. A detector that no kind schedules never
        // runs and reads exactly like a passing check.
        ChangedFile::KIND_SERVICE  => ['lint:di', 'lint:scoping', 'lint:mechanisms'],
        ChangedFile::KIND_CONTRACT => ['lint:di'],
        // A console command is container-managed, so lint:di applies for the
        // same reason it applies to a service; and it can hold a prompt in a
        // heredoc, which is the gap lint:mechanisms exists to report and which
        // no kind reached until this one.
        ChangedFile::KIND_COMMAND  => ['lint:di', 'lint:mechanisms'],
        // lint:deferred-twig belongs here because a deferred slot template is rendered
        // TWICE - by Twig on the server and by semitexa-twig.js on the client - and the
        // client subset has no functions, no filters beyond |raw and no ternary. Anything
        // outside it renders as an EMPTY STRING with no error, so the divergence is
        // invisible until someone notices missing text. The command already existed and
        // was wired into no gate at all; it was red on a real template when connected.
        // lint:inline-script rides the template and handler rows because those are
        // the two places a `<script>` gets written by hand. It fails on a
        // package emission only: a nonce-less inline script in a package is a
        // defect no consumer can fix, and it fails in the BROWSER, never on the
        // server, so nothing else in this plan can see it.
        // lint:ui-contracts refuses the #[AsUiContract] examples the runtime only drops.
        ChangedFile::KIND_TEMPLATE => ['lint:css-tokens', 'lint:templates', 'lint:mechanisms', 'lint:deferred-twig', 'lint:inline-script', 'lint:deferred-slots', 'lint:components', 'lint:ui-contracts'],
        ChangedFile::KIND_COMPONENT => ['lint:di', 'lint:components', 'lint:ui-contracts'],
        // Client JavaScript is where a framework mechanism gets hand-rolled:
        // a region fetched and injected instead of declared deferred. (Parsing is a syntax target, see plan().)
        ChangedFile::KIND_CLIENT_SCRIPT => ['lint:mechanisms'],
        ChangedFile::KIND_STYLESHEET => ['lint:css-tokens'], ChangedFile::KIND_SHELL_SCRIPT => ['lint:shell-fallbacks'], // sh: a fallback the shell never reaches
        ChangedFile::KIND_LOCALE_PACK => ['lint:locales'], // a pack fails silently (tk-verify-reads-locale-packs)
        // No KIND_PHP_OTHER row, and the reason is measured: it wedged the
        // suite at ~427/8500 — see ChangedFile::KIND_COMMAND, the narrower kind
        // that replaced it.
    ];

    /**
     * Lints that read the WHOLE TREE rather than the changed file.
     *
     * The distinction only matters for a DELETED file: there is no source to
     * hand these, and they never wanted one — they compare two halves of a
     * declaration that live in different files, so the deletion of one half is
     * the event worth checking, not a reason to check nothing.
     */
    private const CROSS_FILE_LINTS = [
        'lint:deferred-slots',
        'lint:components',
        'lint:ui-contracts',
        // A deleted stylesheet may have held the only declaration an unchanged template uses; a deleted pack leaves its siblings to read; a deleted or renamed project-graph test may be the one an accept names, a deleted helper one an extractor still imports.
        'lint:css-tokens', 'lint:locales', 'lint:graph-extractors',
        // A deleted or renamed file may be a baselined one: the baseline entry is then stale (review, dev#355).
        'lint:dependencies',
    ];

    private const ALL_LINTS = [
        'lint:handlers',
        'lint:di',
        'lint:scoping',
        'lint:responses',
        'lint:templates',
        'lint:mechanisms',
        'lint:deferred-twig',
        'lint:inline-script',
        'lint:deferred-slots',
        'lint:components',
        'lint:ui-contracts',
        'lint:transport-doors',
        'lint:access',
        'lint:css-tokens', 'lint:locales', 'lint:shell-fallbacks', 'lint:graph-extractors',
        'lint:dependencies',
    ];

    private readonly ModuleStructureTargetResolver $targetResolver;

    private readonly ContractMoveResolver $contractMoveResolver;
    private readonly ReferencingTests $referencingTests;

    public function __construct(
        private readonly string $projectRoot,
        private readonly ChangedFileClassifier $classifier = new ChangedFileClassifier(),
        ?ModuleStructureTargetResolver $targetResolver = null,
        ?ContractMoveResolver $contractMoveResolver = null,
        /** @var list<array{path: string, module: string, file?: string, template?: string}> public parameterless GET routes, for {@see PageCheckTargets} */
        private readonly array $pageRoutes = [],
    ) {
        $this->targetResolver = $targetResolver ?? new ModuleStructureTargetResolver($projectRoot);
        $this->contractMoveResolver = $contractMoveResolver ?? new ContractMoveResolver($projectRoot);
        $this->referencingTests = new ReferencingTests($projectRoot);
    }

    /**
     * @param list<ChangedFile> $changedFiles
     */
    public function plan(array $changedFiles, string $requestedScope, bool $isRepoWide = false, ?string $baseRef = null): VerificationPlan
    {
        [$effectiveScope, $expansions] = $this->resolveEffectiveScope($requestedScope, $changedFiles);
        $contractMoves = $this->contractMoveResolver->resolve($changedFiles);
        foreach ($contractMoves as $move) {
            $expansions[] = $move->reason();
        }

        $lintsByCommand = [];
        $syntaxTargets = [];
        $phpunitTargets = [];

        foreach ($changedFiles as $file) {
            if ($file->status === ChangedFile::STATUS_DELETED) {
                // Almost nothing applies to a file that is gone — there is no
                // source to syntax-check or lint. A WHOLE-TREE audit is the
                // exception, and skipping those was a hole in exactly the case
                // they exist for: delete the template that called
                // layout_slot_deferred and the resource still declaring
                // deferred: true is now a lie, with no file left to notice it.
                if ($effectiveScope !== VerificationPlan::SCOPE_MINIMAL) {
                    $this->collectLintsForFile($file, $effectiveScope, $lintsByCommand, onlyCrossFile: true);
                    $phpunitTargets = $this->referencingTests->planned($file, $phpunitTargets); // a script a test still names
                }

                continue;
            }

            // A RENAME is a deletion of the old path as well as a change to the
            // new one, and only the new one gets classified. Rename the
            // template that held the sole layout_slot_deferred() call to
            // something that is not a template and the cross-file audit was
            // never scheduled — the same hole as a plain deletion, wearing a
            // different status.
            $this->collectCrossFileLintsForVanishedPath($file, $effectiveScope, $lintsByCommand);

            // Client JS is parsed wherever it lives: lint:mechanisms is withheld
            // for packages/, so without this a package's shipped JS was read by
            // no check at all and a syntax error in it could not fail a run.
            $isScript = $file->kind === ChangedFile::KIND_CLIENT_SCRIPT;
            if ($isScript || str_ends_with($file->path, '.php')) {
                $syntaxTargets[$file->path] = new VerificationTarget(
                    type: VerificationTarget::TYPE_SYNTAX,
                    id: "syntax:{$file->path}",
                    reason: $isScript ? 'javascript syntax check on changed client script (node --check)' : 'php syntax check on changed file',
                    triggeredBy: [$file->path],
                    filePath: $file->path,
                );
            }

            if ($effectiveScope !== VerificationPlan::SCOPE_MINIMAL) {
                $this->collectLintsForFile($file, $effectiveScope, $lintsByCommand);
                $this->collectPhpunitForFile($file, $phpunitTargets);
            }
        }

        if ($effectiveScope === VerificationPlan::SCOPE_BROAD) {
            foreach (self::ALL_LINTS as $lint) {
                $lintsByCommand[$lint] ??= [
                    'triggeredBy' => [],
                    'reason'      => 'broad scope — every lint is required',
                ];
            }
        }

        $targets = array_values($syntaxTargets);
        foreach ($lintsByCommand as $commandName => $meta) {
            $targets[] = new VerificationTarget(
                type: VerificationTarget::TYPE_LINT,
                id: "lint:{$commandName}",
                reason: $meta['reason'],
                triggeredBy: array_values(array_unique($meta['triggeredBy'])),
                commandName: $commandName,
                commandInput: LintTargetInput::of($commandName, array_values(array_unique($meta['triggeredBy'])), $effectiveScope === VerificationPlan::SCOPE_BROAD),
            );
        }
        foreach ($phpunitTargets as $target) {
            $targets[] = $target;
        }

        // Module structure runs at every scope (including `minimal`):
        // structure violations are cheap to detect and are the worst kind of
        // drift to leave for later, so they are non-optional.
        foreach ($this->moduleStructureTargets($changedFiles) as $target) {
            $targets[] = $target;
        }

        // PHPStan DI verification is expensive. We skip it in `minimal` scope
        // unless this is a repo-wide run (where we want full assurance).
        if ($effectiveScope !== VerificationPlan::SCOPE_MINIMAL || $isRepoWide) {
            $phpstanTarget = $this->phpstanDiTarget($changedFiles, $contractMoves);
            if ($phpstanTarget !== null) {
                $targets[] = $phpstanTarget;
            }
        }

        $liveTenancyTarget = $this->liveTenancyTarget($changedFiles);
        if ($liveTenancyTarget !== null) {
            $targets[] = $liveTenancyTarget;
        }

        $capabilityIndexTarget = $this->capabilityIndexTarget($changedFiles);
        if ($capabilityIndexTarget !== null) {
            $targets[] = $capabilityIndexTarget;
        }

        $capabilityCoverageTarget = $this->capabilityCoverageTarget($changedFiles);
        if ($capabilityCoverageTarget !== null) {
            $targets[] = $capabilityCoverageTarget;
        }

        // Scheduled on every run, deliberately, where every other target here is
        // triggered by a matching changed file.
        //
        // The codereview helper scripts exist as one canonical copy in
        // semitexa-dev's resources and four fan-out copies, and the failure mode
        // is someone editing a *copy*. Those copies live in bin/ and in the agent
        // skill directories — none of which is inside a git repository, because
        // the project root is not one. So the edit that this gate exists to catch
        // is precisely the edit that can never appear in a changed-file list.
        // Triggering on paths would guard only the case that was never the
        // problem.
        //
        // It costs a cmp over ~26 small files and skips itself outside the
        // monorepo, so an always-on target is affordable here in a way it would
        // not be for phpunit or phpstan.
        // The scaffold's copies, unlike the skills', ARE in git: ultimate's docs
        // mirror (all it keeps since step 4), the root bin/semitexa and guidance docs, and
        // the installer's scaffold with its checksum manifest (semitexa-update kept a
        // copy until step 7c of one source for bin/semitexa). An
        // edit to any of them shows up in a changed-file list, so this triggers
        // on paths instead of running on every invocation — and the paths
        // include the copies, because editing a copy is the failure this exists
        // for: the next scaffold:sync overwrites it without a word.
        $scaffoldTriggers = [];
        foreach ($changedFiles as $file) {
            foreach (array_filter([$file->path, $file->originalPath]) as $path) {
                // Both paths of a rename. The root guidance docs: scaffold:sync mirrors
                // them into ultimate byte-for-byte, so editing one is the partial-ritual
                // case; the list is the owning command's, never a second copy of it.
                if (in_array($path, ScaffoldSyncDocsCommand::MIRRORED_FILES, true)) {
                    $scaffoldTriggers[] = $path;
                    continue;
                }

                // Boundaries, not prefixes. 'packages/semitexa-installer/resources/scaffold-manifest'
                // as a prefix also claims scaffold-notes.md and any other sibling
                // that happens to start with the word — a file dragged into a rule
                // it has nothing to do with.
                if (str_starts_with($path, 'packages/semitexa-installer/scaffold/')
                    || $path === 'packages/semitexa-installer/resources/scaffold-manifest.json'
                    || in_array(preg_replace('#^packages/semitexa-ultimate/#', '', $path, 1, $inUltimate), $inUltimate === 1 ? ScaffoldSyncDocsCommand::MIRRORED_FILES : [], true)
                    || $path === 'bin/semitexa'
                ) {
                    $scaffoldTriggers[] = $path;
                }
            }
        }

        if ($scaffoldTriggers !== []) {
            $targets[] = new VerificationTarget(
                type: VerificationTarget::TYPE_SCAFFOLD_DRIFT,
                id: 'scaffold_drift:project',
                reason: 'the installer scaffold and the guidance docs are propagated into their copies (the root bin/semitexa and Dockerfile, ultimate\'s docs, update\'s scaffold and manifest); a partial sync ships drift, and a hand-edited copy is silently overwritten by the next one',
                triggeredBy: $scaffoldTriggers,
                filePath: null,
            );
        }

        array_push($targets, ...(new ProjectGuardTargets($this->projectRoot, $baseRef))->targets($changedFiles, $effectiveScope), ...E2eSpecTargets::of($changedFiles, $effectiveScope), ...PageCheckTargets::of($changedFiles, $effectiveScope, $this->pageRoutes, new PageUsers($this->projectRoot, $this->pageRoutes)), ...BcGateTargets::of($changedFiles, $effectiveScope, $this->projectRoot), ...UiFlowTargets::of($changedFiles, $effectiveScope), ...ActionlintTargets::of($changedFiles));

        // Not at minimal scope: `docs:reference` regenerates the whole
        // reference (class discovery across every package plus a console boot)
        // to diff it, which puts it with phpstan_di in the expensive tier the
        // minimal contract explicitly excludes — see AiVerifyCommandTest's
        // minimal-scope pin.
        if ($effectiveScope !== VerificationPlan::SCOPE_MINIMAL) {
            foreach (DocsTargets::of($changedFiles, $this->projectRoot) as $docsTarget) {
                $targets[] = $docsTarget;
            }
        }

        return new VerificationPlan(
            scope: $requestedScope,
            effectiveScope: $effectiveScope,
            changedFiles: $changedFiles,
            targets: $targets,
            expansions: $expansions,
        );
    }

    /**
     * Schedule one `module_structure` target per affected module. Runs at every
     * scope (including `minimal`): structure violations are cheap to detect and
     * are the worst kind of drift to leave for later, so they are non-optional.
     *
     * @param list<ChangedFile> $files
     * @return list<VerificationTarget>
     */
    private function moduleStructureTargets(array $files): array
    {
        $modules = $this->targetResolver->resolve($files);
        $targets = [];
        foreach ($modules as $module) {
            $triggeredBy = [];
            $added = [];
            foreach ($files as $f) {
                if (str_starts_with('/' . ltrim($f->path, '/'), '/' . $module->relativePath . '/')
                    || ltrim($f->path, '/') === $module->relativePath
                ) {
                    $triggeredBy[] = $f->path;
                    if ($f->status === ChangedFile::STATUS_ADDED) {
                        $added[] = ltrim($f->path, '/');
                    }
                }
            }
            $targets[] = new VerificationTarget(
                type: VerificationTarget::TYPE_MODULE_STRUCTURE,
                id: "module_structure:{$module->relativePath}",
                reason: "validate module structure of {$module->relativePath} against MODULE_STRUCTURE.md",
                triggeredBy: array_values(array_unique($triggeredBy)),
                // What the change adds: job_wrong_location only warns about a file that already exists.
                commandInput: $added === [] ? [] : [VerificationTarget::INPUT_ADDED_FILES => array_values(array_unique($added))],
                filePath: $module->relativePath,
            );
        }
        return $targets;
    }

    /**
     * Schedule a single `phpstan_di` target covering every eligible changed
     * PHP file. PHPStan owns the DI rules — `ai:verify` is the AI-facing
     * orchestrator that asks PHPStan about *just these files* and reports
     * back. Skips deleted files (no source to analyse), test classes and
     * fixtures (DI rules apply to production code only), templates, and
     * non-PHP entries.
     *
     * Batched (one PHPStan invocation per verify run) instead of per-file
     * because PHPStan bootstrap + autoloader is the dominant cost — twenty
     * `phpstan analyse FileN.php` invocations would multiply that by twenty
     * for no extra coverage.
     *
     * Layer-1 blast-radius expansion: if any changed file is a deleted /
     * renamed contract whose FQCN is still referenced elsewhere in the
     * project graph, those dependent files are added to the scan input.
     * Composer's classmap supplies the FQCN → file mapping, so the joined
     * paths are repo-canonical even when our packages are symlinked from
     * vendor/. Without this, a vendor DDD rename can ship green because
     * `phpstan_di` never sees the orphaned consumer files.
     *
     * @param list<ChangedFile>          $files
     * @param list<ContractMoveExpansion> $contractMoves
     */
    private function phpstanDiTarget(array $files, array $contractMoves = []): ?VerificationTarget
    {
        $excluded = PhpstanExcludedPaths::forProject($this->projectRoot);
        $eligible = [];
        foreach ($files as $file) {
            if ($file->status === ChangedFile::STATUS_DELETED || !str_ends_with($file->path, '.php')) {
                continue;
            }
            if (self::isPhpstanDiIneligibleKind($file->kind) || $excluded->excludes($file->path)) {
                continue;
            }
            $eligible[] = $file->path;
        }

        $eligibleSeen = array_flip($eligible);
        foreach ($contractMoves as $move) {
            foreach ($move->dependentFiles as $dependent) {
                if (isset($eligibleSeen[$dependent]) || !str_ends_with($dependent, '.php')) {
                    continue;
                }
                // Apply the SAME production-only eligibility as the changed files:
                // a dependent test/fixture/template (.php) must not be injected
                // into phpstan_di, or it produces noisy non-actionable DI failures.
                if (self::isPhpstanDiIneligibleKind($this->classifier->classify($dependent)->kind) || $excluded->excludes($dependent)) {
                    continue;
                }
                $eligible[]              = $dependent;
                $eligibleSeen[$dependent] = true;
            }
        }

        if ($eligible === []) {
            return null;
        }

        $reason = $contractMoves === []
            ? 'validate Semitexa attribute-only DI via PHPStan rules (semitexa.injectionViaConstructor + siblings)'
            : sprintf(
                'validate Semitexa DI rules + broken-FQCN guard on consumers of %d removed/renamed contract(s) (ep-ai-verify-broken-fqcn-guard)',
                count($contractMoves),
            );

        return new VerificationTarget(
            type: VerificationTarget::TYPE_PHPSTAN_DI,
            id: 'phpstan_di:' . count($eligible) . '-files',
            reason: $reason,
            triggeredBy: $eligible,
            filePath: null,
            testFilter: null,
        );
    }

    /**
     * Schedule the cross-package live-tenancy join whenever production PHP
     * changed. The guard is a single cheap discovery scan, but the defect it
     * catches — a live-bound resource with no declared tenancy posture —
     * is a silent cross-tenant read, so it runs at every scope, like
     * `module_structure`. The join is global by nature (a payload in one
     * package watches a resource in another), so there is no meaningful
     * per-file narrowing.
     *
     * @param list<ChangedFile> $files
     */
    private function liveTenancyTarget(array $files): ?VerificationTarget
    {
        $triggeredBy = [];
        foreach ($files as $file) {
            if ($file->status === ChangedFile::STATUS_DELETED || !str_ends_with($file->path, '.php')) {
                continue;
            }
            if (self::isPhpstanDiIneligibleKind($file->kind)) {
                continue;
            }
            $triggeredBy[] = $file->path;
        }

        if ($triggeredBy === []) {
            return null;
        }

        return new VerificationTarget(
            type: VerificationTarget::TYPE_LIVE_TENANCY,
            id: 'live_tenancy:project',
            reason: 'every live-bound resource (#[WatchScopes]/watchScopes) must declare #[TenantScoped] or #[TenantExempt]; watched scopes must be backed',
            triggeredBy: $triggeredBy,
            filePath: null,
        );
    }

    /**
     * Schedule the capability-index freshness check when package code changed.
     *
     * The index is the only artifact that tells a consumer project about a
     * package it has NOT installed, and it is a snapshot — it goes stale the
     * moment a `#[Capability]` is added, edited or removed, with nothing in the
     * working copy looking any different. `--check` existed from the start and
     * was wired into nothing, which is the same as not existing.
     *
     * Scoped to `packages/`: that is where the declarations the index carries
     * live, and it is also what makes this a monorepo-only gate. A consumer has
     * no `packages/` directory, so the target is never planned there — which is
     * the point, since a consumer cannot regenerate the file and failing their
     * verify over it would be a bug.
     *
     * @param list<ChangedFile> $files
     */
    private function capabilityIndexTarget(array $files): ?VerificationTarget
    {
        $triggeredBy = [];
        foreach ($files as $file) {
            $path = ltrim($file->path, '/');
            if (!str_starts_with($path, 'packages/')) {
                continue;
            }
            // The index file itself counts: a hand-edit is exactly the drift
            // the content hash is there to catch.
            if (!str_ends_with($path, '.php') && $path !== CapabilityIndex::RELATIVE_PATH) {
                continue;
            }
            $triggeredBy[] = $file->path;
        }

        if ($triggeredBy === []) {
            return null;
        }

        return new VerificationTarget(
            type: VerificationTarget::TYPE_CAPABILITY_INDEX,
            id: 'capability_index:project',
            reason: 'the shipped capability index must match what the packages declare — it is how a consumer learns about packages it has not installed',
            triggeredBy: $triggeredBy,
            filePath: null,
        );
    }

    /**
     * Schedule the coverage guard when a package is added, renamed, or loses
     * its declaration.
     *
     * Narrower than the freshness gate next to it, and deliberately so. That
     * one has to react to any `#[Capability]` edit anywhere; this one only has
     * to catch a package appearing without a declaration, or an existing one
     * being deleted — so a `composer.json` (a package is born, or renamed) and
     * the declaration file itself are the whole trigger set. Running it on
     * every package `.php` change would add a passing line to almost every
     * verify in the monorepo, and a gate that always appears and always passes
     * is one people stop reading.
     *
     * Monorepo-scoped for the same reason as the freshness gate: a consumer has
     * no `packages/` tree, so the target is never planned there.
     *
     * @param list<ChangedFile> $files
     */
    private function capabilityCoverageTarget(array $files): ?VerificationTarget
    {
        $triggeredBy = [];
        foreach ($files as $file) {
            $path = ltrim($file->path, '/');
            if (!str_starts_with($path, 'packages/')) {
                continue;
            }

            $isManifest = str_ends_with($path, '/composer.json');
            $isDeclaration = str_ends_with($path, '/' . CapabilityIndex::DECLARATION_PATH);
            if (!$isManifest && !$isDeclaration) {
                continue;
            }

            $triggeredBy[] = $file->path;
        }

        if ($triggeredBy === []) {
            return null;
        }

        return new VerificationTarget(
            type: VerificationTarget::TYPE_CAPABILITY_COVERAGE,
            id: 'capability_coverage:project',
            reason: 'every Composer package must declare what it offers — a package that declares nothing is invisible to any project that has not installed it',
            triggeredBy: $triggeredBy,
            filePath: null,
        );
    }

    /** A kind excluded from the production-only `phpstan_di` target. */
    private static function isPhpstanDiIneligibleKind(string $kind): bool
    {
        return in_array($kind, [ChangedFile::KIND_TEST, ChangedFile::KIND_TEST_FIXTURE, ChangedFile::KIND_TEMPLATE,
            ChangedFile::KIND_NON_PHP, ChangedFile::KIND_CLIENT_SCRIPT, ChangedFile::KIND_EXAMPLE, ChangedFile::KIND_LOCALE_PACK, ChangedFile::KIND_SHELL_SCRIPT], true);
    }

    /**
     * @param list<ChangedFile> $files
     * @return array{0: string, 1: list<string>}
     */
    private function resolveEffectiveScope(string $requested, array $files): array
    {
        $scope = in_array($requested, [
            VerificationPlan::SCOPE_MINIMAL,
            VerificationPlan::SCOPE_STANDARD,
            VerificationPlan::SCOPE_BROAD,
        ], true) ? $requested : VerificationPlan::SCOPE_STANDARD;

        $expansions = [];
        if ($scope === VerificationPlan::SCOPE_STANDARD) {
            foreach ($files as $f) {
                if ($f->kind === ChangedFile::KIND_CONTRACT) {
                    $scope = VerificationPlan::SCOPE_BROAD;
                    $expansions[] = "contract changed ({$f->path}) — contracts ripple, expanding to broad scope";
                    break;
                }
            }
        }
        if ($scope === VerificationPlan::SCOPE_STANDARD && count($files) >= self::AUTO_EXPAND_FILE_THRESHOLD) {
            $scope = VerificationPlan::SCOPE_BROAD;
            $expansions[] = sprintf(
                '%d files changed (≥ %d threshold) — expanding to broad scope',
                count($files),
                self::AUTO_EXPAND_FILE_THRESHOLD,
            );
        }

        return [$scope, $expansions];
    }

    /**
     * The whole-tree lints the OLD side of a rename still deserves.
     *
     * @param array<string, array{triggeredBy: list<string>, reason: string}> $lintsByCommand
     */
    private function collectCrossFileLintsForVanishedPath(
        ChangedFile $file,
        string $effectiveScope,
        array &$lintsByCommand,
    ): void {
        $original = $file->originalPath;
        if ($original === null || $original === $file->path || $effectiveScope === VerificationPlan::SCOPE_MINIMAL) {
            return;
        }

        $vanished = new ChangedFile(
            path: $original,
            kind: $this->classifier->classify($original)->kind,
            status: ChangedFile::STATUS_DELETED,
        );

        $this->collectLintsForFile($vanished, $effectiveScope, $lintsByCommand, onlyCrossFile: true);
    }

    /**
     * @param array<string, array{triggeredBy: list<string>, reason: string}> $lintsByCommand
     */
    private function collectLintsForFile(
        ChangedFile $file,
        string $effectiveScope,
        array &$lintsByCommand,
        bool $onlyCrossFile = false,
    ): void {
        $lints = [
            ...(self::KIND_LINT_MAP[$file->kind] ?? []),
            // By path, not kind: PHP of the package (an extractor, a helper it reaches, a test an accept names) keeps its kind's lints.
            ...(GraphExtractor\GraphExtractorScan::covers($file->path) ? ['lint:graph-extractors'] : []),
            // A package's code or manifest: whether it loads a package it does not require (tk-lint-dependencies-gate).
            ...(Dependencies\DependencyLint::covers($file->path) ? ['lint:dependencies'] : []),
        ];
        foreach ($lints as $lint) {
            if ($onlyCrossFile && !in_array($lint, self::CROSS_FILE_LINTS, true)) {
                continue;
            }

            // lint:mechanisms scans APPLICATION code only — LintMechanismsCommand's
            // APPLICATION_ROOTS is ['src/modules'] — because framework packages
            // IMPLEMENT the mechanisms it reports, so the same pattern there is the
            // implementation rather than a duplicate of it. It takes no path from
            // the executor, so scheduling it for a change under packages/ produced
            // a target that ran, examined nothing in the diff, and passed: exactly
            // the "gate that reads like a clean result" this row was added to
            // guard against. Broad scope still runs it, under its own blanket
            // reason, which never claimed per-file relevance.
            // Anchored, not a substring: the command scans the REPOSITORY-ROOT
            // src/modules, so a package that happens to contain that segment —
            // packages/acme/src/modules/... — is not somewhere the lint will
            // look, and scheduling it there is the same empty pass this guard
            // exists to prevent.
            if ($lint === 'lint:mechanisms' && !str_starts_with($file->path, 'src/modules/')) {
                continue;
            }
            if (!isset($lintsByCommand[$lint])) {
                $lintsByCommand[$lint] = [
                    'triggeredBy' => [],
                    'reason'      => match ($lint) {
                        'lint:graph-extractors' => 'project-graph change requires lint:graph-extractors',
                        'lint:dependencies' => 'package code or manifest change requires lint:dependencies',
                        default => "{$file->kind} change requires {$lint}",
                    },
                ];
            }
            $lintsByCommand[$lint]['triggeredBy'][] = $file->path;
        }
    }

    /**
     * @param array<string, VerificationTarget> $phpunitTargets
     */
    private function collectPhpunitForFile(ChangedFile $file, array &$phpunitTargets): void
    {
        $phpunitTargets = $this->referencingTests->planned($file, $phpunitTargets);
        if ($file->kind === ChangedFile::KIND_TEST) {
            $className = $this->testClassFromPath($file->path);
            if ($className === null) {
                return;
            }
            $phpunitTargets = ChangedTestTargets::with($file, $className, $phpunitTargets);
            return;
        }

        if (in_array($file->kind, [ChangedFile::KIND_NON_PHP, ChangedFile::KIND_LOCALE_PACK, ChangedFile::KIND_SHELL_SCRIPT, ChangedFile::KIND_CLIENT_SCRIPT, ChangedFile::KIND_STYLESHEET, ChangedFile::KIND_TEMPLATE], true)) {
            $phpunitTargets = RatchetRecordTargets::with($file, $phpunitTargets, $this->projectRoot);
            return;
        }

        if ($file->kind === ChangedFile::KIND_TEST_FIXTURE) {
            $this->scheduleEnclosingTestSuite($file, $phpunitTargets);
            return;
        }

        foreach ($this->findMatchingTests($file->path) + $this->referencingTests->of($file->path) as $testPath => $testClass) {
            $reason = (str_contains(basename($testPath), $this->classNameFromPath($file->path)) ? 'matching test found for ' : 'a test names ') . $this->classNameFromPath($file->path);
            $phpunitTargets = ChangedTestTargets::found($testPath, $testClass, $file->path, $reason, $phpunitTargets);
        }
    }

    /**
     * Phase 6f.5: a changed test fixture / stub / helper is not a
     * PHPUnit test class on its own — invoking phpunit on the file
     * directly fails with "does not extend TestCase". Instead, find
     * the smallest enclosing directory that contains real `*Test.php`
     * files and schedule a single directory-scoped phpunit target.
     * Running phpunit on the directory loads every sibling Test.php
     * in one process, which is both more efficient than N per-file
     * invocations and resilient to cross-file helper class
     * declarations the existing test corpus relies on.
     *
     * @param array<string, VerificationTarget> $phpunitTargets
     */
    private function scheduleEnclosingTestSuite(ChangedFile $file, array &$phpunitTargets): void
    {
        $enclosingDirRel = $this->findEnclosingTestDir($file->path);
        if ($enclosingDirRel === null) {
            return;
        }

        $key = "phpunit-dir:{$enclosingDirRel}";
        if (isset($phpunitTargets[$key])) {
            $phpunitTargets[$key] = new VerificationTarget(
                type: VerificationTarget::TYPE_PHPUNIT,
                id: $phpunitTargets[$key]->id,
                reason: $phpunitTargets[$key]->reason,
                triggeredBy: array_values(array_unique([...$phpunitTargets[$key]->triggeredBy, $file->path])),
                filePath: $enclosingDirRel,
                testFilter: null,
            );
            return;
        }

        $phpunitTargets[$key] = new VerificationTarget(
            type: VerificationTarget::TYPE_PHPUNIT,
            id: "phpunit:{$enclosingDirRel}",
            reason: "test fixture changed — running enclosing test suite ({$enclosingDirRel})",
            triggeredBy: [$file->path],
            filePath: $enclosingDirRel,
            testFilter: null,
        );
    }

    /**
     * Walk up from the fixture's directory until an ancestor contains
     * at least one `*Test.php` file (recursively). Return that
     * ancestor's repo-relative path. Walking stops at the project
     * root or at a non-existent ancestor; returns `null` if the
     * fixture has no enclosing test sub-tree.
     */
    private function findEnclosingTestDir(string $changedRelPath): ?string
    {
        $relDir = dirname($changedRelPath);
        while ($relDir !== '' && $relDir !== '.' && $relDir !== '/') {
            $abs = $this->projectRoot . '/' . ltrim($relDir, '/');
            if (is_dir($abs) && $this->dirContainsTests($abs)) {
                return $relDir;
            }
            $relDir = dirname($relDir);
        }
        return null;
    }

    private function dirContainsTests(string $absDir): bool
    {
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absDir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iter as $entry) {
            if (!$entry instanceof \SplFileInfo || !$entry->isFile()) {
                continue;
            }
            if (str_ends_with((string) $entry->getRealPath(), 'Test.php')) {
                return true;
            }
        }
        return false;
    }

    private function testClassFromPath(string $relPath): ?string
    {
        if (!str_ends_with($relPath, '.php')) {
            return null;
        }
        $base = basename($relPath, '.php');
        return $base === '' ? null : $base;
    }

    private function classNameFromPath(string $relPath): string
    {
        return basename($relPath, '.php');
    }

    /**
     * @return array<string, string> relative test path => test class name
     */
    private function findMatchingTests(string $changedRelPath): array
    {
        $base = $this->classNameFromPath($changedRelPath);
        if ($base === '') {
            return [];
        }
        $results = [];
        foreach ($this->candidateTestRoots() as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $iter = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iter as $entry) {
                if (!$entry instanceof \SplFileInfo || !$entry->isFile()) {
                    continue;
                }
                $entryPath = (string) $entry->getRealPath();
                if (!str_ends_with($entryPath, 'Test.php')) {
                    continue;
                }
                if (str_contains(basename($entryPath), $base)) {
                    $rel = ltrim(str_replace($this->projectRoot, '', $entryPath), '/');
                    $results[$rel] = basename($entryPath, '.php');
                }
            }
        }
        // By path, in path order: which of two same-named files keeps the
        // class-name target must not depend on the directory walk.
        ksort($results);
        return $results;
    }

    /**
     * @return list<string>
     */
    private function candidateTestRoots(): array
    {
        $roots = [$this->projectRoot . '/tests'];
        $packagesDir = $this->projectRoot . '/packages';
        if (is_dir($packagesDir)) {
            foreach (scandir($packagesDir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $maybe = $packagesDir . '/' . $entry . '/tests';
                if (is_dir($maybe)) {
                    $roots[] = $maybe;
                }
            }
        }
        return $roots;
    }
}
