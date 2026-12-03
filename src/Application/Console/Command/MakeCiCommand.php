<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Generation\Builder\CiPlanBuilder;
use Semitexa\Dev\Application\Service\Generation\Data\GenerationResult;
use Semitexa\Dev\Application\Service\Generation\Support\GenerationExitCode;
use Semitexa\Dev\Application\Service\Generation\Support\GenerationOutcomeRenderer;
use Semitexa\Dev\Application\Service\Generation\Support\GenerationPreflight;
use Semitexa\Dev\Application\Service\Generation\Support\JsonResultFormatter;
use Semitexa\Dev\Application\Service\Generation\Support\ReplayArgBuilder;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateRenderer;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateResolver;
use Semitexa\Dev\Application\Service\Generation\Writer\SafeFileWriter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** make:ci — a CI pipeline for the host the user names; the scaffold ships none. */
#[AsCommand(name: 'make:ci', description: 'Write a CI pipeline for your git host (github, gitlab) that runs bin/semitexa install and test:run')]
final class MakeCiCommand extends BaseCommand
{
    /** {@see MakeServiceCommand::REQUIRED_OPTIONS} */
    public const REQUIRED_OPTIONS = ['host'];

    protected function configure(): void
    {
        $this
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Where the project lives: ' . implode(', ', array_keys(CiPlanBuilder::HOSTS)))
            ->addOption('runner', null, InputOption::VALUE_REQUIRED, 'GitLab only: dind (default; the docker executor with a docker:dind service) or shell (a shell executor on a host with Docker)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the planned file without writing (explicit)')
            ->addOption('write', null, InputOption::VALUE_NONE, 'Actually create the file (dry-run is the default)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite an existing pipeline file')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rejected = GenerationPreflight::check($input, $output, 'make:ci', self::REQUIRED_OPTIONS, $this->getProjectRoot());
        if ($rejected !== null) {
            return $rejected;
        }
        $host = $input->getOption('host');
        $host = is_string($host) ? $host : '';
        if (!isset(CiPlanBuilder::HOSTS[$host])) {
            return GenerationPreflight::reject(
                $input,
                $output,
                'make:ci',
                GenerationPreflight::REASON_INVALID_OPTION,
                sprintf('--host %s is not a host make:ci writes for (one of: %s).', json_encode($host), implode(', ', array_keys(CiPlanBuilder::HOSTS))),
            );
        }

        $runner = $input->getOption('runner');
        $runner = is_string($runner) ? $runner : null;
        if ($runner !== null && !isset(CiPlanBuilder::RUNNERS[$host][$runner])) {
            $runners = CiPlanBuilder::RUNNERS[$host] ?? [];

            return GenerationPreflight::reject(
                $input,
                $output,
                'make:ci',
                GenerationPreflight::REASON_INVALID_OPTION,
                $runners === []
                    ? sprintf('--runner is for gitlab; the %s pipeline runs on the host\'s own runners.', $host)
                    : sprintf('--runner %s is not one make:ci writes for %s (one of: %s).', json_encode($runner), $host, implode(', ', array_keys($runners))),
            );
        }

        $plan = (new CiPlanBuilder(new TemplateResolver(), new TemplateRenderer()))->build([
            'host' => $host,
            'runner' => $runner,
            'dryRun' => $input->getOption('dry-run') || !$input->getOption('write'),
        ]);
        // A conflict suggests the same command with --force; without --write that
        // replay would be a dry run and change nothing (review, dev#322).
        $replayArgs = ReplayArgBuilder::fromInput($input, ['host', 'runner'], $plan->dryRun ? [] : ['write']);
        $steps = [
            'Commit ' . $plan->files[0]->path . ' and push: the pipeline runs bin/semitexa install, then bin/semitexa test:run',
        ];

        if ($plan->dryRun) {
            $planned = new GenerationResult('make:ci', 'dry_run', array_map(static fn ($f): string => $f->path, $plan->files), next_steps: ['Re-run with --write to create the file', ...$steps], replay_args: $replayArgs);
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

        $result = (new SafeFileWriter($this->getProjectRoot(), 'make:ci'))->write($plan->files, (bool) $input->getOption('force'))
            ->withReplayArgs($replayArgs)
            ->withNextSteps($steps);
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
}
