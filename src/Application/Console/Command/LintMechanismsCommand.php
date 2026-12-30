<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Dev\Application\Service\Capability\CapabilityIndex;
use Semitexa\Dev\Application\Service\Capability\FrameworkCapabilityCatalog;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\HandRolledDeferredDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\HandRolledLiveTransportDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\HeredocPromptDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\InlineEventHandlerDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\MechanismDetectorInterface;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\MechanismFinding;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\PublicPageReadsIdentityDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\RecordsInASettingDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\RequiredOnNonNullableStringDetector;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reports application code that hand-builds something the framework already
 * does, and names the mechanism it should have used.
 *
 * This is the half of the capability work that changes behaviour. A catalog
 * answers a question someone thought to ask; this speaks at the moment the
 * mistake is made, which is the only moment the advice is obviously relevant.
 *
 * The advice text is not written here. Each finding carries a capability id and
 * the wording is read from the `#[Capability]` declaration on the attribute
 * itself — so a mechanism is always described in its own current terms, and a
 * finding cannot go stale independently of the thing it recommends.
 *
 * Reporting discipline, which matters more than coverage: findings are
 * observations with `file:line` evidence, never guesses. The cost of a rule
 * that fires on plausible-looking code is not one wrong line — it is that the
 * whole channel gets ignored, including the findings that were right.
 */
#[AsCommand(
    name: 'lint:mechanisms',
    description: 'Report application code that hand-rolls a framework mechanism, naming the capability it should use.',
)]
final class LintMechanismsCommand extends BaseCommand
{
    /** Why this check exists, and what taught us; ai:verify prints it when the lint fails. */
    public const RATIONALE = 'Why: application code that hand-builds a mechanism the framework already ships drifts from it, and the advice is only obviously relevant at the moment the code is written. Policy since 2026-07-29 (capability catalog); no incident on record.';

    #[InjectAsReadonly]
    protected ClassDiscovery $classDiscovery;

    /**
     * Where application UI code lives.
     *
     * Framework packages are excluded by design: they IMPLEMENT these
     * mechanisms, so the same pattern there is the implementation rather than a
     * duplicate of it.
     */
    private const APPLICATION_ROOTS = ['src/modules'];

    public function __construct()
    {
        parent::__construct('lint:mechanisms');
    }

    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Scan this directory instead of the application modules')
            ->addOption('file', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Scan only these files (ai:verify passes the changed ones)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON envelope');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = ProjectRoot::get();

        $override = $input->getOption('path');
        $roots = is_string($override) && $override !== ''
            ? [$override]
            : self::APPLICATION_ROOTS;

        $findings = [];
        // ai:verify asks about the files a change touched: a finding already in the project is not
        // the change's, and failing every task on it left a whole project unproven after an update
        // (13.11: 13 findings, none in the changed files; tk-verify-red-on-preexisting-mechanisms).
        $only = array_values(array_filter((array) $input->getOption('file'), 'is_string'));
        if ($only !== [] && is_string($override) && $override !== '') {
            $output->writeln('lint:mechanisms → --file and --path ask different questions: give one');

            return Command::FAILURE;
        }
        $sources = [];
        $notThere = [];
        foreach ($only as $relative) {
            $file = str_starts_with($relative, '/') ? $relative : $root . '/' . $relative;
            if (!file_exists($file) && !is_link($file)) {
                // Gone (a deletion ai:verify was handed as a plain path): no source, nothing hand-rolled.
                $notThere[] = $relative;
                continue;
            }
            $contents = is_file($file) ? @file_get_contents($file) : false;
            if ($contents === false) {
                // There and unreadable: a file the gate could not read is not a file it cleared (review, dev#251).
                $output->writeln("lint:mechanisms → --file {$relative} could not be read");

                return Command::FAILURE;
            }
            $sources[$file] = $contents;
        }
        try {
            foreach ($only === [] ? [] : self::detectors() as $detector) {
                foreach ($sources as $file => $contents) {
                    if (in_array(pathinfo($file, PATHINFO_EXTENSION), $detector->extensions(), true)) {
                        array_push($findings, ...$detector->detect(self::relativise($file, $root), explode("\n", $contents)));
                    }
                }
            }
            foreach ($only === [] ? $roots : [] as $relative) {
                $dir = str_starts_with($relative, '/') ? $relative : $root . '/' . $relative;
                foreach (self::detectors() as $detector) {
                    foreach (self::filesWithExtensions($dir, $detector->extensions()) as $file) {
                        $contents = @file_get_contents($file);
                        if ($contents === false) {
                            throw new \RuntimeException('cannot read ' . self::relativise($file, $root));
                        }
                        $lines = explode("\n", $contents);
                        foreach ($detector->detect(self::relativise($file, $root), $lines) as $finding) {
                            $findings[] = $finding;
                        }
                    }
                }
            }
        } catch (\RuntimeException $e) {
            // Of the file itself, or of one a detector asks about it (the mapper that may keep a model).
            $output->writeln('lint:mechanisms → ' . $e->getMessage() . ': nothing was cleared', OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }

        usort(
            $findings,
            static fn (MechanismFinding $a, MechanismFinding $b): int
                => [$a->file, $a->line] <=> [$b->file, $b->line],
        );

        $catalog = $this->catalog();
        $installed = static fn (MechanismFinding $f): bool
            => $catalog === null || array_key_exists($f->capabilityId, $catalog);
        $counts = self::partitionByInstalled(
            array_values(array_map(static fn (MechanismFinding $f): string => $f->capabilityId, array_filter($findings, static fn (MechanismFinding $f): bool => !$f->isRemark))),
            $catalog,
        );
        $remarks = array_values(array_filter($findings, static fn (MechanismFinding $f): bool => $f->isRemark));

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode([
                'artifact' => 'semitexa.dev.mechanism-lint/v1',
                'not_there' => $notThere,
                'count' => count($findings),
                'actionable' => $counts['actionable'],
                'notes' => $counts['notes'],
                'remarks' => count($remarks),
                'findings' => array_map(
                    fn (MechanismFinding $f): array => self::describe($f, $catalog) + [
                        'installed' => $installed($f),
                        'remark' => $f->isRemark,
                    ],
                    $findings,
                ),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return $counts['actionable'] === 0 ? Command::SUCCESS : Command::FAILURE;
        }

        foreach ($notThere as $relative) {
            $output->writeln("lint:mechanisms → --file {$relative} is not there; nothing to scan");
        }
        if ($findings === []) {
            $output->writeln('<info>[OK]</info> No hand-rolled framework mechanisms found.');

            return Command::SUCCESS;
        }

        foreach ($findings as $finding) {
            $described = self::describe($finding, $catalog);
            $isInstalled = $installed($finding);
            $output->writeln(sprintf('<comment>%s:%d</comment>', $finding->file, $finding->line));
            $output->writeln('  ' . $described['evidence']);

            if ($finding->isRemark) {
                $output->writeln(sprintf('  <info>A remark, nothing fails.</info> bin/semitexa ai:ask mechanisms --id=%s', $finding->capabilityId));
                $output->writeln('');
                continue;
            }

            if (!$isInstalled) {
                // Named, not demanded: the package this pattern belongs to is
                // not installed here, and this command never tells a project to
                // install anything.
                $output->writeln(sprintf(
                    '  <info>Note:</info> %s is what %s declares. Not installed here, so this is a remark, not a failure.',
                    $finding->capabilityId,
                    self::packageOf($finding->capabilityId) ?? 'another Semitexa package',
                ));
                $output->writeln('');
                continue;
            }

            $output->writeln(sprintf('  <info>Use instead:</info> %s  #[%s]', $finding->capabilityId, $described['declared_by_short']));
            if ($described['summary'] !== '') {
                $output->writeln('  ' . $described['summary']);
            }
            if ($described['avoid_when'] !== '') {
                $output->writeln('  <info>But not when:</info> ' . $described['avoid_when']);
            }
            $output->writeln(sprintf('  <info>Details:</info> bin/semitexa ai:ask mechanisms --id=%s', $finding->capabilityId));
            $output->writeln('');
        }

        // ai:verify shows the last line of a lint that passed: a remark has to be in it to be read.
        if ($counts['actionable'] === 0 && $remarks !== []) {
            $output->writeln(sprintf(
                '<info>[OK]</info> Nothing fails; %d remark(s), the first: %s: %s',
                count($remarks),
                $remarks[0]->file,
                $remarks[0]->evidence,
            ));

            return Command::SUCCESS;
        }

        if ($counts['actionable'] === 0) {
            $output->writeln(sprintf(
                '<info>[OK]</info> %d remark(s) about mechanisms this project does not install; nothing actionable here.',
                $counts['notes'],
            ));

            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            '<error>[FAIL]</error> %d hand-rolled mechanism(s).%s',
            $counts['actionable'],
            $counts['notes'] > 0
                ? sprintf(' (%d further remark(s) about uninstalled packages did not fail this run.)', $counts['notes'])
                : '',
        ));

        return Command::FAILURE;
    }

    /**
     * Which Semitexa package declares a capability that is not installed here.
     *
     * Read from the shipped ecosystem index, because the live catalog by
     * definition cannot answer for a package that is absent. Null when the index
     * is unreadable or does not know the id — the note then names no package
     * rather than guessing one.
     */
    private static function packageOf(string $capabilityId): ?string
    {
        $index = CapabilityIndex::read(CapabilityIndex::path(ProjectRoot::get()));

        if (!is_array($index)) {
            return null;
        }

        foreach ((array) ($index['capabilities'] ?? []) as $capability) {
            if (!is_array($capability) || ($capability['id'] ?? null) !== $capabilityId) {
                continue;
            }

            $package = $capability['package'] ?? null;

            return is_string($package) && $package !== '' ? $package : null;
        }

        return null;
    }

    /**
     * Split findings into the ones this project can act on and the ones it cannot.
     *
     * A capability absent from the installed catalog is declared by a package
     * this project does not have. The observation still stands — the code really
     * does hand-roll the pattern — but there is no fix available here, so it is
     * reported as a note and does not fail the run. Only actionable findings set
     * the exit code.
     *
     * @param list<string> $capabilityIds
     * @param array<string, mixed>|null $catalog installed capabilities, or null when unbuildable
     * @return array{actionable: int, notes: int}
     */
    private static function partitionByInstalled(array $capabilityIds, ?array $catalog): array
    {
        // No catalog means nothing was classified. Treat every finding as
        // actionable rather than inventing a reason to ignore it.
        if ($catalog === null) {
            return ['actionable' => count($capabilityIds), 'notes' => 0];
        }

        $actionable = 0;
        $notes = 0;

        foreach ($capabilityIds as $id) {
            if (array_key_exists($id, $catalog)) {
                $actionable++;
                continue;
            }

            $notes++;
        }

        return ['actionable' => $actionable, 'notes' => $notes];
    }

    /**
     * @param array<string, array{summary: string, avoid_when: string, declared_by_short: string}>|null $catalog
     * @return array{file: string, line: int, capability: string, evidence: string, summary: string,
     *               avoid_when: string, declared_by_short: string, details_command: string}
     */
    private static function describe(MechanismFinding $finding, ?array $catalog): array
    {
        // A finding whose capability is not installed still reports: the
        // observation stands on its own, only the advice is unavailable.
        $entry = ($catalog[$finding->capabilityId] ?? null)
            ?? ['summary' => '', 'avoid_when' => '', 'declared_by_short' => ''];

        return [
            'file' => $finding->file,
            'line' => $finding->line,
            'capability' => $finding->capabilityId,
            'evidence' => $finding->evidence,
            'summary' => $entry['summary'],
            'avoid_when' => $entry['avoid_when'],
            'declared_by_short' => $entry['declared_by_short'],
            'details_command' => 'ai:ask mechanisms --id=' . $finding->capabilityId,
        ];
    }

    /**
     * The installed capabilities, or null when the catalog could not be built.
     *
     * The distinction matters: an EMPTY catalog is a real answer ("this project
     * installs no mechanism packages"), while a FAILED one is no answer at all.
     * Returning [] for both would let a discovery hiccup read as "nothing is
     * installed" and silently downgrade every finding to a note — turning the
     * lint green precisely when it can see least.
     *
     * @return array<string, array{summary: string, avoid_when: string, declared_by_short: string}>|null
     */
    private function catalog(): ?array
    {
        // The advice half of a finding, not the finding itself. `describe()`
        // already reports what it saw when the catalog has nothing to add, so
        // a catalog that cannot be built must degrade to that rather than take
        // the whole lint down — the observations are the part somebody acts on.
        try {
            $entries = (new FrameworkCapabilityCatalog($this->classDiscovery))->all();
        } catch (\Throwable) {
            return null;
        }

        $out = [];
        foreach ($entries as $entry) {
            $out[(string) $entry['id']] = [
                'summary' => (string) $entry['summary'],
                'avoid_when' => (string) $entry['avoid_when'],
                'declared_by_short' => (string) $entry['declared_by_short'],
            ];
        }

        return $out;
    }

    /**
     * The active detector set.
     *
     * @return list<MechanismDetectorInterface>
     */
    private static function detectors(): array
    {
        return [
            new HandRolledDeferredDetector(),
            new HandRolledLiveTransportDetector(),
            new InlineEventHandlerDetector(),
            new HeredocPromptDetector(),
            new PublicPageReadsIdentityDetector(),
            new RequiredOnNonNullableStringDetector(),
            new RecordsInASettingDetector(),
        ];
    }

    /**
     * @param non-empty-list<string> $extensions
     * @return list<string>
     */
    private static function filesWithExtensions(string $dir, array $extensions): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile() && in_array($entry->getExtension(), $extensions, true)) {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relativise(string $file, string $root): string
    {
        return str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file;
    }
}
