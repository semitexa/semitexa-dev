<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * One thing to execute during `ai:verify`. Deliberately simple: each target
 * names a Symfony command (or a shell-level syntax check) plus the reason it
 * was selected. The reason is surfaced in NDJSON so agents can see *why* a
 * given lint fired — a core audit requirement of Phase 4.
 *
 * `type`:
 *   - `lint`             → dispatch via Application::find()->run()
 *   - `syntax`           → `php -l` on the file
 *   - `phpunit`          → invoke project phpunit with `--filter` on the test class
 *   - `module_structure` → walk the named module dir and check it against
 *                          the rule set in MODULE_STRUCTURE.md
 *   - `phpstan_di`       → invoke PHPStan with the focused
 *                          `phpstan-ai-verify.neon` config (loads only the
 *                          Semitexa-owned DI rules) and re-emit each
 *                          diagnostic verbatim, preserving the PHPStan
 *                          identifier — single source of truth lives in
 *                          `packages/semitexa-core/src/PHPStan/Rules/`
 *   - `actionlint`       → run the pinned actionlint on a changed GitHub
 *                          workflow (`.github/workflows/*.yml|yaml` of a
 *                          package or of the project); the binary is fetched
 *                          into `var/tools/actionlint` on first use, and a
 *                          workflow it could not read is `incomplete`
 */
final readonly class VerificationTarget
{
    public const TYPE_LINT             = 'lint';
    public const TYPE_SYNTAX           = 'syntax';
    public const TYPE_PHPUNIT          = 'phpunit';
    public const TYPE_MODULE_STRUCTURE = 'module_structure';
    public const TYPE_PHPSTAN_DI       = 'phpstan_di';
    public const TYPE_LIVE_TENANCY     = 'live_tenancy';
    public const TYPE_CAPABILITY_INDEX = 'capability_index';
    public const TYPE_CAPABILITY_COVERAGE = 'capability_coverage';
    public const TYPE_SKILL_COPIES     = 'skill_copies';
    public const TYPE_SCAFFOLD_DRIFT   = 'scaffold_drift';
    public const TYPE_DOCS             = 'docs';
    /** A changed Playwright spec, run on the host; see {@see E2eSpecTargets}. */
    public const TYPE_E2E              = 'e2e';
    /** A page opened in light and dark by the host's browser ({@see PageCheckTargets}). */
    public const TYPE_PAGE             = 'page';
    /** The release's BC gate for a package whose @api file changed ({@see BcGateTargets}). */
    public const TYPE_BC_GATE          = 'bc_gate';
    /** A changed file only a dev surface shows: names the E2E specs that look at it ({@see DevSurfaceAssets}). */
    public const TYPE_DEV_SURFACE      = 'dev_surface';
    /** actionlint on a changed GitHub workflow, .github/workflows/*.yml ({@see ActionlintTargets}). */
    public const TYPE_ACTIONLINT       = 'actionlint';
    /** Where the UI flow does not close in the changed modules: a warning, never required ({@see UiFlowCheck}). */
    public const TYPE_UI_FLOW          = 'ui_flow';

    /**
     * `commandInput` key of a `module_structure` target: the project-relative
     * paths, inside that module, that the change being verified adds. A rule
     * that only warns about what already exists is an error for these.
     */
    public const INPUT_ADDED_FILES = 'added_files';

    /**
     * @param list<string> $triggeredBy relative paths of changed files that caused this target to be scheduled
     */
    public function __construct(
        public string $type,
        public string $id,
        public string $reason,
        public array $triggeredBy,
        public ?string $commandName = null,
        /**
         * Extra console input for the target's command: a docs gate needs its
         * baseline and its --check, lint:var-artifacts its --path list.
         *
         * @var array<string, string|bool|list<string>>
         */
        public array $commandInput = [],
        public ?string $filePath = null,
        public ?string $testFilter = null,
        /**
         * Those of `triggeredBy` that brought the target by their name alone, which a test or an instruction to an agent says.
         * It need not read them, so its pass is no evidence that a check read the file ({@see CoverageGap}).
         *
         * @var list<string>
         */
        public array $namedOnly = [],
    ) {}
}
