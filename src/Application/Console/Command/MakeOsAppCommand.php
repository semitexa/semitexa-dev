<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Dev\Application\Service\Generation\Builder\OsAppPlanBuilder;
use Semitexa\Dev\Application\Service\Generation\Data\GenerationResult;
use Semitexa\Dev\Application\Service\Generation\Support\GenerationExitCode;
use Semitexa\Dev\Application\Service\Generation\Support\GenerationOutcomeRenderer;
use Semitexa\Dev\Application\Service\Generation\Support\GenerationPreflight;
use Semitexa\Dev\Application\Service\Generation\Support\JsonResultFormatter;
use Semitexa\Dev\Application\Service\Generation\Support\ModuleNamespace;
use Semitexa\Dev\Application\Service\Generation\Support\NameInflector;
use Semitexa\Dev\Application\Service\Generation\Support\ReplayArgBuilder;
use Semitexa\Dev\Application\Service\Generation\Support\TakenOsApp;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateRenderer;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateResolver;
use Semitexa\Dev\Application\Service\Generation\Verifier\PostWriteLinter;
use Semitexa\Dev\Application\Service\Generation\Writer\SafeFileWriter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * make:os-app — an OS console app isolated per account, built from the UI
 * kit, and reachable by button, assistant and outside agent alike.
 */
#[AsCommand(name: 'make:os-app', description: 'Scaffold an OS app: per-account data, a form and a live grid in its window, one action behind a button and a tool, and its isolation test')]
final class MakeOsAppCommand extends BaseCommand
{
    /** {@see MakeServiceCommand::REQUIRED_OPTIONS} */
    public const REQUIRED_OPTIONS = ['module', 'name'];

    /** The --json rejection reason when a package the app stands on is not installed. */
    public const REASON_MISSING_PACKAGE = 'missing_package';

    /**
     * What the generated code stands on, by name: semitexa/dev must not
     * require them, a project without them is told what to install.
     */
    /** The package each generated app stands on, and a class that shows it is installed. */
    public const NEEDS = [
        'semitexa/os' => 'Semitexa\\Os\\Domain\\Contract\\OsMemberSurfaceInterface',
        'semitexa/crud' => 'Semitexa\\Crud\\Attribute\\AsCollectionFeed',
        // The one that asks the site about the app of a form before the form writes.
        'semitexa/platform-ui' => 'Semitexa\\PlatformUi\\Application\\Service\\Access\\UiAppAccess',
        'semitexa/testing' => 'Semitexa\\Testing\\Traits\\ActsAsAccount',
        // Releases that have the limits and usage counters the generated add() calls (2026.12.16.0831)
        // and an app a site may turn off; an older one is always installed, so the key is a
        // constraint composer takes.
        'semitexa/core:>=2026.12.22.1750' => 'Semitexa\\Core\\Tool\\PartOfApp',
        'semitexa/platform-user:>=2026.12.22.1750' => 'Semitexa\\Platform\\User\\Application\\Service\\CurrentAppAccess',
    ];

    /**
     * What a project missing $packages is told; each one is quoted for the shell, as a
     * constraint (`semitexa/core:>=…`) would otherwise be a redirection (review, dev#389).
     *
     * @param list<string> $packages
     */
    public static function installHint(array $packages): string
    {
        return sprintf(
            'An OS app is built on %s, which this project does not have. Install it first: composer require %s',
            implode(', ', $packages),
            implode(' ', array_map('escapeshellarg', $packages)),
        );
    }

    protected function configure(): void
    {
        $this
            ->addOption('module', null, InputOption::VALUE_REQUIRED, 'Target module name')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'App name (e.g. Reading): its class, window route /os/app/<name> and table')
            ->addOption('item', null, InputOption::VALUE_REQUIRED, 'What one row is called (default: Item)')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'The app\'s name for people (default: from --name)')
            ->addOption('icon', null, InputOption::VALUE_REQUIRED, 'A Lucide icon name for the launcher (default: box)')
            ->addOption('no-test', null, InputOption::VALUE_NONE, 'Skip the isolation test and the page check')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show planned files without writing (explicit)')
            ->addOption('write', null, InputOption::VALUE_NONE, 'Actually create files (dry-run is the default)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite existing files')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rejected = GenerationPreflight::check($input, $output, 'make:os-app', self::REQUIRED_OPTIONS, $this->getProjectRoot());
        if ($rejected !== null) {
            return $rejected;
        }
        $needs = self::NEEDS;
        if ($input->getOption('no-test')) {
            unset($needs['semitexa/testing']); // only the isolation test stands on it
        }
        $missing = array_keys(array_filter($needs, static fn (string $class): bool => !class_exists($class) && !interface_exists($class) && !trait_exists($class)));
        if ($missing !== []) {
            return GenerationPreflight::reject(
                $input,
                $output,
                'make:os-app',
                self::REASON_MISSING_PACKAGE,
                self::installHint($missing),
            );
        }

        try {
            $plan = (new OsAppPlanBuilder(new NameInflector(), new TemplateResolver(), new TemplateRenderer()))->build([
                'module' => self::option($input, 'module') ?? '',
                'name' => self::option($input, 'name') ?? '',
                'item' => self::option($input, 'item'),
                'title' => self::option($input, 'title'),
                'icon' => self::option($input, 'icon'),
                'noTest' => (bool) $input->getOption('no-test'),
                'dryRun' => $input->getOption('dry-run') || !$input->getOption('write'),
            ]);
        } catch (\InvalidArgumentException $e) {
            GenerationPreflight::reject($input, $output, 'make:os-app', GenerationPreflight::REASON_INVALID_OPTION, $e->getMessage());

            return self::INVALID;
        }

        $inflector = new NameInflector();
        $app = $inflector->toStudly(self::option($input, 'name') ?? '');
        $entry = '/os/app/' . $inflector->toKebab($app);
        $own = ModuleNamespace::of($inflector->toStudly(self::option($input, 'module') ?? '')) . "\\Application\\Service\\{$app}App";
        $taken = TakenOsApp::problem($app, $entry, $own, (new ClassDiscovery())->findClassesWithAttribute(AsApp::class));
        if ($taken !== null) {
            GenerationPreflight::reject($input, $output, 'make:os-app', GenerationPreflight::REASON_INVALID_OPTION, $taken);

            return self::INVALID;
        }
        $replayArgs = ReplayArgBuilder::fromInput($input, ['module', 'name', 'item', 'title', 'icon'], ['no-test']);
        $steps = [
            'bin/semitexa orm:sync (creates the table), then bin/semitexa server:restart',
            "Open the console and the app's tile, or {$entry} in a signed-in browser",
            'bin/semitexa ai:verify --dirty',
        ];

        if ($plan->dryRun) {
            $planned = new GenerationResult('make:os-app', 'dry_run', array_map(static fn ($f): string => $f->path, $plan->files), next_steps: ['Re-run with --write to create files', ...$steps], replay_args: $replayArgs);
            if ($input->getOption('json')) {
                $output->writeln((new JsonResultFormatter())->format($planned));

                return self::SUCCESS;
            }
            $io->title('Dry Run — Planned Files');
            foreach ($plan->files as $file) {
                $io->section($file->path);
                $output->writeln($file->content);
            }

            return self::SUCCESS;
        }

        $result = (new SafeFileWriter($this->getProjectRoot(), 'make:os-app'))->write($plan->files, (bool) $input->getOption('force'));
        $result = (new PostWriteLinter($this->getApplication()))->lintAfterWrite($result)->withReplayArgs($replayArgs)->withNextSteps($steps);
        if ($input->getOption('json')) {
            $output->writeln((new JsonResultFormatter())->format($result));

            return GenerationExitCode::forResult($result);
        }
        if ($result->created) {
            $io->success('Created: ' . implode(', ', $result->created));
            $io->listing($result->next_steps);
        }
        GenerationOutcomeRenderer::renderProblems($io, $result);

        return GenerationExitCode::forResult($result);
    }

    private static function option(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return is_string($value) ? $value : null;
    }
}
