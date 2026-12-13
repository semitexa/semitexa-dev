<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Ai\FeatureMap\FeatureMapBuilder;
use Semitexa\Dev\Application\Service\Capability\CapabilityIndex;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes the project's feature map: a few dozen lines naming Semitexa's
 * non-obvious mechanisms, what to grep for each, and what an agent would
 * otherwise hand-roll.
 *
 * Per project, under var/: the installed packages decide what is in it, so the
 * static AGENTS.md cannot carry it. --check says whether the file on disk is
 * what this build would write, the same idea as docs:reference.
 */
#[AsCommand(name: 'ai:feature-map', description: 'Write var/ai/feature-map.md: Semitexa\'s non-obvious mechanisms with a grep anchor and what each replaces, for an agent to read whole (--check: is it current)')]
final class AiFeatureMapCommand extends BaseCommand
{
    public const RELATIVE_PATH = 'var/ai/feature-map.md';

    public function __construct()
    {
        parent::__construct('ai:feature-map');
    }

    protected function configure(): void
    {
        $this
            ->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing; exit 1 when the file is missing or not what this build would write')
            ->addOption('stdout', null, InputOption::VALUE_NONE, 'Print the map instead of writing it')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit one JSON envelope');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $empty = ['text' => '', 'lines' => 0, 'omitted' => 0];
        if ((bool) $input->getOption('stdout') && ((bool) $input->getOption('check') || (bool) $input->getOption('json'))) {
            return $this->report($input, $output, 'refused', $empty, '--stdout prints the map itself, so it goes with neither --check nor --json.', self::INVALID);
        }
        $root = $this->getProjectRoot();
        $index = CapabilityIndex::read(CapabilityIndex::path($root));
        // An index it cannot read is no reason to write an empty map, or to call
        // the one on disk fresh against it.
        if (!is_array($index['capabilities'] ?? null) || $index['capabilities'] === []) {
            return $this->report($input, $output, 'refused', $empty, sprintf('The capability index (%s) is missing or unreadable; nothing written.', CapabilityIndex::RELATIVE_PATH), self::FAILURE);
        }
        /** @var list<array<string, mixed>> $capabilities */
        $capabilities = array_values(array_filter($index['capabilities'], 'is_array'));
        $map = FeatureMapBuilder::build(
            $capabilities,
            static function (string $class): bool {
                // A declaring class whose parent is gone throws from the autoloader:
                // that entry is not installed, not a reason to die.
                try {
                    return class_exists($class) || interface_exists($class);
                } catch (\Throwable) {
                    return false;
                }
            },
        );

        if ((bool) $input->getOption('stdout')) {
            $output->write($map['text'], false, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $file = $root . '/' . self::RELATIVE_PATH;
        $current = is_file($file) ? @file_get_contents($file) : false;
        $same = $current === $map['text'];

        if ((bool) $input->getOption('check')) {
            return $same
                ? $this->report($input, $output, 'fresh', $map, sprintf('%s is current.', self::RELATIVE_PATH), self::SUCCESS)
                : $this->report($input, $output, 'stale', $map, sprintf('%s is %s; run bin/semitexa ai:feature-map.', self::RELATIVE_PATH, $current === false ? 'missing' : 'out of date'), self::FAILURE);
        }
        if ($same) {
            return $this->report($input, $output, 'unchanged', $map, sprintf('%s is already current.', self::RELATIVE_PATH), self::SUCCESS);
        }
        if ((!is_dir(dirname($file)) && !@mkdir(dirname($file), 0775, true) && !is_dir(dirname($file)))
            || @file_put_contents($file, $map['text']) !== strlen($map['text'])) {
            return $this->report($input, $output, 'refused', $map, sprintf('Could not write %s.', self::RELATIVE_PATH), self::FAILURE);
        }

        return $this->report($input, $output, 'written', $map, sprintf('Wrote %s: %d lines, %d bytes%s.', self::RELATIVE_PATH, $map['lines'], strlen($map['text']), $map['omitted'] > 0 ? sprintf(', %d more over the budget', $map['omitted']) : ''), self::SUCCESS);
    }

    /** @param array{text: string, lines: int, omitted: int} $map */
    private function report(InputInterface $input, OutputInterface $output, string $result, array $map, string $message, int $exit): int
    {
        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode([
                'artifact' => 'semitexa-dev.feature-map/v1',
                'file' => self::RELATIVE_PATH,
                'result' => $result,
                'lines' => $map['lines'],
                'bytes' => strlen($map['text']),
                'omitted' => $map['omitted'],
                'message' => $message,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
        } else {
            $output->writeln($message);
        }

        return $exit;
    }
}
