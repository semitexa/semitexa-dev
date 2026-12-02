<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command\DevGraph;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Capability\RuntimeCommandCatalog;
use Semitexa\Dev\Application\Service\Generation\Data\CapabilityManifest;
use Semitexa\Dev\Application\Service\Generation\Data\CommandCapability;
use Semitexa\Dev\Application\Service\Generation\Support\CapabilityManifestFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'dev:graph:capabilities', description: 'List the commands this build actually has; --json gives an index with when to use each, --name one command\'s inputs and outputs')]
final class DevGraphCapabilitiesCommand extends BaseCommand
{
    /** The list: name, kind, summary and use_when per command. */
    public const INDEX_ARTIFACT = 'semitexa.ai-capabilities-index/v1';

    /** One command in full (--name), the shape every entry had before the index. */
    public const MANIFEST_ARTIFACT = 'semitexa.ai-capabilities/v1';

    public function __construct()
    {
        parent::__construct('dev:graph:capabilities');
    }

    protected function configure(): void
    {
        $this
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON manifest')
            ->addOption('search', null, InputOption::VALUE_REQUIRED, 'Only the commands with this word in their name, summary or advice')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'One command in full: its inputs, outputs, flags, follow-ups and when not to use it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $application = $this->getApplication();

        if ($application === null) {
            // Only reachable if someone runs this command outside a console
            // application. Saying so beats emitting an empty manifest that
            // reads as "this installation has no commands".
            $io->error('The command catalog is derived from the running console application, and there is none here.');

            return self::FAILURE;
        }

        $capabilities = (new RuntimeCommandCatalog())->all($application);

        // A name is exact, so it is looked up in every command: --search
        // narrows a list, and must not hide the command a name asks for.
        $name = $input->getOption('name');
        if (is_string($name) && $name !== '') {
            return $this->one($capabilities, $name, (bool) $input->getOption('json'), $output, $io);
        }

        // The whole manifest is 150 KB of JSON: more than an agent reads to find one command.
        $search = $input->getOption('search');
        if (is_string($search) && $search !== '') {
            $capabilities = array_values(array_filter(
                $capabilities,
                static fn (object $cap): bool => array_filter(
                    [$cap->name, $cap->summary, $cap->use_when],
                    static fn (string $field): bool => mb_stripos($field, $search) !== false,
                ) !== [],
            ));
        }


        if ($input->getOption('json')) {
            // The index, not the manifest: every command in full was 171 KB of
            // JSON, mostly empty inputs, for an agent choosing one command
            // (tk-ai-commands-declare-outputs). The rest is one --name away.
            $output->writeln((string) json_encode([
                'artifact' => self::INDEX_ARTIFACT,
                'generated_at' => date('c'),
                'detail' => 'bin/semitexa ai:ask capabilities --name=<command> --json: its inputs, outputs, flags and when not to use it',
                'commands' => array_map(static fn (CommandCapability $cap): array => [
                    'name' => $cap->name,
                    'kind' => $cap->kind,
                    'summary' => $cap->summary,
                    'use_when' => $cap->use_when,
                ], $capabilities),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($capabilities === []) {
            $io->text(sprintf('No command mentions "%s".', OutputFormatter::escape((string) $search)));

            return self::SUCCESS;
        }

        $io->title('Semitexa Dev — Available Commands');

        // Grouped and compact. The list used to be eighteen hand-written
        // entries and printing each in full was reasonable; it is a hundred and
        // seventy-three derived ones now, and a wall of sections with empty
        // «Use when:» lines is less readable than no list at all. When to use
        // each is in --json, one command's inputs in --name=<command> --json.
        $byKind = [];
        foreach ($capabilities as $cap) {
            $byKind[$cap->kind][] = $cap;
        }
        ksort($byKind);

        $guided = 0;
        foreach ($byKind as $kind => $group) {
            $io->section($kind . ' (' . count($group) . ')');
            $rows = [];
            foreach ($group as $cap) {
                $guided += $cap->use_when !== '' ? 1 : 0;
                $rows[] = [$cap->name, self::clip($cap->summary, 86)];
            }
            $io->table([], $rows);
        }

        $io->text(sprintf(
            '%d command(s); %d carry written guidance. `--json` lists when to use each; `--name=<command> --json` gives its inputs, outputs and when NOT to use it.',
            count($capabilities),
            $guided,
        ));

        return self::SUCCESS;
    }

    /**
     * One command in full, by its exact name. An unknown name fails and lists
     * the commands whose name contains it, so a near miss finds its way.
     *
     * @param list<CommandCapability> $capabilities
     */
    private function one(array $capabilities, string $name, bool $json, OutputInterface $output, SymfonyStyle $io): int
    {
        foreach ($capabilities as $cap) {
            if ($cap->name !== $name) {
                continue;
            }
            if ($json) {
                $output->writeln((new CapabilityManifestFormatter())->format(new CapabilityManifest(
                    artifact: self::MANIFEST_ARTIFACT,
                    generated_at: date('c'),
                    commands: [$cap],
                )), OutputInterface::OUTPUT_RAW);

                return self::SUCCESS;
            }
            $io->title($cap->name);
            $io->text(OutputFormatter::escape($cap->summary));
            foreach (['Use when' => $cap->use_when, 'Avoid when' => $cap->avoid_when] as $label => $text) {
                if ($text !== '') {
                    $io->text($label . ': ' . OutputFormatter::escape($text));
                }
            }
            $io->text('Inputs, outputs and flags: --json.');

            return self::SUCCESS;
        }

        $near = array_values(array_map(
            static fn (CommandCapability $cap): string => $cap->name,
            array_filter($capabilities, static fn (CommandCapability $cap): bool => mb_stripos($cap->name, $name) !== false),
        ));
        $message = sprintf('No command "%s".', $name) . ($near === [] ? '' : ' Did you mean: ' . implode(', ', array_slice($near, 0, 10)) . '?');
        if ($json) {
            $output->writeln((string) json_encode(['kind' => 'error', 'error' => $message, 'did_you_mean' => array_slice($near, 0, 10)], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        } else {
            $io->error($message);
        }

        return self::FAILURE;
    }

    /** A summary long enough to choose by, short enough to scan a hundred of. */
    private static function clip(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : mb_substr($text, 0, $max - 1) . '…';
    }
}
