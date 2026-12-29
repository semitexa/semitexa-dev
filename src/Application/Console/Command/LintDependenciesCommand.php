<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\Dependencies\DependencyLint;
use Semitexa\Dev\Application\Service\Ai\Verify\Dependencies\DependencyScan;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Fail on a workspace package that loads another package's class without requiring it ({@see DependencyLint}). */
#[AsCommand(name: 'lint:dependencies', description: 'Fail when a Semitexa package under packages/ loads another package\'s class (new, a static call, ::class, extends, implements, a trait) without requiring that package, or when semitexa/core loads any other package\'s class; today\'s cases are a baseline that only shrinks')]
final class LintDependenciesCommand extends BaseCommand
{
    /** Why this check exists, and what taught us; ai:verify prints it when the lint fails. */
    public const RATIONALE = 'Why: an edge nobody declared works only while every package is installed together, and breaks the first install that takes a package alone. Learned 2026-12-04: the dependency audit found platform-ui using semitexa/orm in 48 places and api in 21 without requiring it.';

    private const NOTHING = 'this project has no Semitexa package under packages/';

    public function __construct()
    {
        parent::__construct('lint:dependencies');
    }

    protected function configure(): void
    {
        $this->addOption('file', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Check only the packages these paths (relative to the project root) belong to');
        $this->addOption('shrink-baseline', null, InputOption::VALUE_NONE, 'Remove from the baseline every entry that no longer loads the class; it never adds one');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Emit one JSON envelope');
        $this->setHelp(
            "Reads " . implode(', ', DependencyScan::DIRECTORIES) . " of every package under packages/ with PHP's tokenizer.\n\n"
            . "A name loads its class after new, before :: (::class too), after extends or implements, and as a trait.\n"
            . "Not a load: a type, instanceof, catch, anything inside #[...], a string, a comment.\n"
            . "Guarded, so not a load: a class the same file asks class_exists() (interface_, trait_, enum_exists) or a container's has() about.\n\n"
            . "A function that the installed polyfill of its extension does not have, such as mb_strcut(), needs the extension in require,\n"
            . "or function_exists() in the same file. That rule has no baseline.\n\n"
            . "The baseline is resources/lint/dependencies-baseline.json in semitexa/dev.",
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = $this->getProjectRoot();
        $files = array_values(array_filter((array) $input->getOption('file'), is_string(...)));
        try {
            $packages = $files === [] ? [] : DependencyLint::packagesOf($root, $files);
            $outside = $files !== [] && $packages === [];
            $result = $outside
                ? ['problems' => [], 'stale' => [], 'breaches' => [], 'scanned' => 0]
                : DependencyLint::check($root, $packages);
            $shrunk = 0;
            if ((bool) $input->getOption('shrink-baseline')) {
                // Over every package: a scan of some would read the rest's entries as fixed.
                $shrunk = DependencyLint::shrink(DependencyLint::check($root, [])['breaches']);
            }
        } catch (\RuntimeException $e) {
            // A file it could not read, or a baseline it could not write: a failure, never a pass (review, dev#355).
            $output->writeln((bool) $input->getOption('json')
                ? (string) json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : 'lint:dependencies → ' . $e->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }
        $ok = $result['problems'] === [];
        $nothing = $result['scanned'] === 0 ? ($outside ? 'none of the files is in a package under packages/' : self::NOTHING) : null;

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(
                ['ok' => $ok, 'problems' => $result['problems'], 'stale_baseline' => $result['stale'], 'scanned_packages' => $result['scanned']]
                    + ($shrunk > 0 ? ['baseline_removed' => $shrunk] : [])
                    + ($nothing !== null ? ['scanned' => 'nothing: ' . $nothing] : []),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ), OutputInterface::OUTPUT_RAW);

            return $ok ? self::SUCCESS : self::FAILURE;
        }
        foreach ($result['problems'] as $problem) {
            $output->writeln('  ' . $problem);
        }
        if ($result['stale'] !== [] && $shrunk === 0) {
            $output->writeln(sprintf('  %d baseline entr%s no longer load the class; remove them with --shrink-baseline: %s', count($result['stale']), count($result['stale']) === 1 ? 'y' : 'ies', implode('; ', $result['stale'])));
        }
        if ($shrunk > 0) {
            $output->writeln(sprintf('  removed %d fixed entr%s from the baseline', $shrunk, $shrunk === 1 ? 'y' : 'ies'));
        }
        $output->writeln(match (true) {
            !$ok => sprintf('lint:dependencies → %d use(s) of what the package does not require, first: %s', count($result['problems']), $result['problems'][0]),
            $nothing !== null => 'lint:dependencies → nothing to scan: ' . $nothing,
            default => sprintf('lint:dependencies → %d package(s): every class loaded from another package is required, or in the baseline', $result['scanned']),
        });

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
