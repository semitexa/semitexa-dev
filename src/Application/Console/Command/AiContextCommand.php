<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Ai\Context\ContextPacker;
use Semitexa\Dev\Application\Service\Ai\Recipe\CapabilitySearch;
use Semitexa\Dev\Application\Service\Ai\Recipe\Recipe;
use Semitexa\Dev\Application\Service\Ai\Recipe\RecipeRegistry;
use Semitexa\Dev\Application\Service\Ai\Recipe\ShippedTools;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceAutoAppender;
use Semitexa\Dev\Application\Service\Ai\Trace\TraceEventKind;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\BufferedOutput;

#[AsCommand(name: 'ai:context', description: 'Pack prior art + signals for a recipe (NDJSON, agent-facing)')]
final class AiContextCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected TraceAutoAppender $traceAppender;

    public function __construct()
    {
        parent::__construct('ai:context');
    }

    protected function configure(): void
    {
        $this
            ->addArgument('recipe', InputArgument::REQUIRED, 'Recipe id (see: ai:task)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit one JSON envelope containing the NDJSON records, including trace outcomes')
            ->addOption('module', null, InputOption::VALUE_OPTIONAL, 'Restrict prior art to this module')
            ->addOption('trace', null, InputOption::VALUE_REQUIRED, 'Append a context_summary event to this ai:trace id (falls back to $SEMITEXA_AI_TRACE_ID)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('json')) {
            return $this->executeStream($input, $output);
        }

        $buffer = new BufferedOutput();
        $exitCode = $this->executeStream($input, $buffer);
        $records = array_map(
            static fn(string $line): mixed => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", trim($buffer->fetch())))),
        );
        $output->writeln(json_encode([
            'artifact' => 'semitexa-dev.ai-context/v1',
            'status' => $exitCode === self::SUCCESS ? 'ok' : 'error',
            'records' => $records,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return $exitCode;
    }

    private function executeStream(InputInterface $input, OutputInterface $output): int
    {
        $recipeId = (string) $input->getArgument('recipe');
        $module = $input->getOption('module');

        $recipe = RecipeRegistry::find($recipeId);
        if ($recipe === null) {
            $output->writeln(json_encode([
                'kind'  => 'error',
                'error' => "unknown recipe: {$recipeId}",
                'hint'  => 'list known recipes with: ai:task --help, or pick one from the README.',
            ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }

        $packer = new ContextPacker($this->getProjectRoot());
        $items = $packer->pack($recipe, $module);

        $output->writeln(json_encode([
            'kind'        => 'summary',
            'recipe'      => $recipe->id,
            'module'      => $module,
            'prior_art'   => count($items),
            'risk_hint'   => $recipe->default_risk,
        ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

        $this->emitConventions($output, $recipe);

        foreach (ShippedTools::of($recipe, CapabilitySearch::catalog($this->getProjectRoot())) as $tool) {
            $output->writeln(json_encode(['kind' => 'shipped'] + $tool, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        }

        foreach ($items as $item) {
            $output->writeln(json_encode([
                'kind'   => 'prior_art',
                'path'   => $item->path,
                'module' => $item->module,
                'type'   => $item->type,
                'score'  => $item->score,
                'why'    => $item->why,
                'action' => 'read',
            ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        }

        // "We stopped looking" must never be printed as "there is nothing".
        $truncated = $packer->truncatedRoots();
        if ($truncated !== []) {
            $output->writeln(json_encode([
                'kind'   => 'note',
                'note'   => 'scan hit the per-root file cap in: ' . implode(', ', $truncated)
                    . ' — prior art below is drawn from part of that root only',
                // NOT "narrow it with --module": the packer walks both roots in
                // full before the module hint is applied, so --module changes
                // the RANKING and cannot make the scan reach further. Advice
                // that does not work is worse than none.
                'action' => 'read the listed prior art, then search the remaining root directly',
            ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        }

        if ($items === []) {
            $output->writeln(json_encode([
                'kind'   => 'note',
                'note'   => $truncated === []
                    ? 'no prior art in this project, which does not make it greenfield: check ai:ask mechanisms and ai:ask components before writing it by hand'
                    : 'no prior art found, but the scan was truncated — this is not evidence of greenfield',
                'action' => 'none',
            ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        }

        $this->appendToTrace($input, $output, $recipe, $module, $items);

        return self::SUCCESS;
    }

    /**
     * @param list<\Semitexa\Dev\Application\Service\Ai\Context\PriorArtItem> $items
     */
    private function appendToTrace(InputInterface $input, OutputInterface $output, Recipe $recipe, ?string $module, array $items): void
    {
        $top = array_slice($items, 0, 3);
        $summary = sprintf(
            'context for %s%s — %d prior-art items',
            $recipe->id,
            $module !== null ? " in module={$module}" : '',
            count($items),
        );
        $payload = [
            'artifact'    => 'semitexa-dev.ai-context/v1',
            'recipe'      => $recipe->id,
            'module'      => $module,
            'prior_art'   => count($items),
            'risk_hint'   => $recipe->default_risk,
            'top'         => array_map(static fn($i) => [
                'path'  => $i->path,
                'type'  => $i->type,
                'score' => $i->score,
            ], $top),
        ];
        $this->traceAppender->appendIfActive($input, $output, TraceEventKind::CONTEXT_SUMMARY, $summary, $payload);
    }

    private function emitConventions(OutputInterface $output, Recipe $recipe): void
    {
        if ($recipe->context_signals === []) {
            return;
        }
        $output->writeln(json_encode([
            'kind'     => 'convention',
            'signals'  => $recipe->context_signals,
            'note'     => 'files matching these path fragments are the canonical home for this recipe',
        ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
    }
}
