<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Capability;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Console\Application;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Service\Ai\Intake\AppLogSignals;
use Semitexa\Dev\Application\Service\Capability\AiCommandContracts;
use Semitexa\Dev\Application\Service\Capability\RuntimeCommandCatalog;
use Semitexa\Dev\Tests\Unit\Capability\Fixtures\ContractProbeHandler;
use Semitexa\Dev\Tests\Unit\Presence\OutsideTheCallersSession;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * tk-ai-commands-declare-outputs: `ai:ask capabilities` told an agent nothing
 * about when to use 42 of the 43 ai:* commands or what their envelopes hold.
 *
 * A declaration says use_when and the envelope's top-level keys; this test
 * runs every declared command and compares, so it cannot drift. The commands
 * not declared yet are listed below, and the list may only shrink: a new ai:*
 * command comes declared, and a declared one leaves the list.
 */
final class AiCommandsDeclareOutputsTest extends TestCase
{
    use OutsideTheCallersSession;

    /** Not declared yet. Shrinks only; an entry that is declared or gone fails. */
    private const UNDECLARED = [];

    /**
     * How each declared command is run for the comparison: read-only, with
     * --json, once per envelope shape it has (ai:orient: the brief and --full);
     * a command with actions runs the one its declaration names. A run marked
     * self::SCRATCH goes in an empty project root of its own: the command
     * writes as it reads (the evidence inbox, the active trace).
     *
     * @var array<string, list<array<string, bool|string>>>
     */
    private const RUNS = [
        'ai:evidence' => [['action' => 'list', '--json' => true, self::SCRATCH => true]],
        'ai:task' => [['description' => 'add a page that lists orders', '--json' => true, self::SCRATCH => true]],
        'ai:context' => [['recipe' => 'add_html_page', '--json' => true, self::SCRATCH => true]],
        'ai:plan' => [['recipe' => 'add_html_page', '--json' => true, self::SCRATCH => true]],
        'ai:audit' => [['action' => 'list']],
        'ai:review-graph:capabilities' => [['--json' => true]],
        'ai:backlog' => [['action' => 'stats', '--json' => true]],
        'ai:trace' => [['action' => 'list', '--json' => true]],
        'ai:ask' => [['subject' => 'capabilities', '--json' => true]],
        // In a scratch root of its own: the run writes there (its receipt). Its one file is the composer.json every scratch root has.
        'ai:verify' => [['--files' => 'composer.json', '--json' => true, self::SCRATCH => true]],
        'ai:verify:covers' => [['--json' => true]],
        'ai:verify:receipt' => [['--unread' => true, '--json' => true]],
        'ai:verify:hook' => [['--json' => true, self::SCRATCH => true]],
        'ai:feature-map' => [['--json' => true, self::SCRATCH => true]],
        'ai:verify:install' => [['--hook' => 'claude', '--dry-run' => true, '--json' => true, self::SCRATCH => true]],
        'ai:invoke' => [['--handler' => ContractProbeHandler::class, '--preview' => true, '--json' => true]],
        // Both shapes: a project with no log (the note alone), and one whose log holds an error.
        'ai:work:intake' => [['--json' => true, self::SCRATCH => true], ['--json' => true, self::SCRATCH => true, self::LOG => true]],
        // --draft: written to the scratch root, never sent.
        'ai:report' => [['--title' => 'Contract probe', '--summary' => 'A probe of the declared envelope, never filed anywhere.', '--evidence' => 'bin/semitexa ai:report --draft => drafted', '--workaround' => 'none, a probe', '--draft' => true, '--json' => true, self::SCRATCH => true]],
        'ai:charter' => [['action' => 'show', '--json' => true]],
        'ai:decision' => [['action' => 'list', '--json' => true]],
        'ai:agent' => [['action' => 'list', '--json' => true]],
        'ai:quality' => [['action' => 'next', '--json' => true]],
        'ai:epic' => [['action' => 'list', '--json' => true]],
        'ai:work' => [['action' => 'list', '--json' => true]],
        'ai:make-it' => [['--with-framework' => true, '--json' => true]],
        'ai:state' => [['--with-framework' => true, '--json' => true]],
        'ai:verify:rules' => [['--json' => true]],
        'ai:orient' => [['--json' => true], ['--json' => true, '--full' => true]],
        'ai:review-graph:stats' => [['--json' => true]],
        // A core class every project's graph holds; depth 1 keeps the run short.
        'ai:review-graph:impact' => [['target' => 'Semitexa\\Core\\Request', '--depth' => '1', '--json' => true]],
        'ai:review-graph:ui-flow' => [['--json' => true]],
        // With --base only: without it diff saves the scan it compared with as
        // the next run's baseline, and a run here would move the developer's
        // own (CodeRabbit, dev#358). With it both sides are scanned from git
        // into var/tmp. The path is this package's own directory (PACKAGE_DIR).
        'ai:review-graph:diff' => [['--base' => 'HEAD', '--path' => self::PACKAGE_DIR, '--format' => 'json']],
        // Without --full: an incremental update, the refresh every graph reader
        // here already runs first. Only where the graph is built (NEEDS_THE_GRAPH),
        // so a clone is never made to build one from nothing.
        'ai:review-graph:generate' => [['--json' => true]],
        // A bare list: each item's keys are compared (AiCommandContracts `list`).
        'ai:review-graph:query' => [['--usages' => 'Semitexa\\Core\\Request', '--json' => true]],
        // These take --format=json where the others take --json.
        'ai:review-graph:context' => [['task' => 'Semitexa\\Core\\Request', '--format' => 'json']],
        'ai:review-graph:findings' => [['--format' => 'json', '--no-refresh' => true]],
        'ai:review-graph:module' => [['module' => 'Core', '--format' => 'json']],
        'ai:review-graph:show' => [['focus' => 'Semitexa\\Core\\Request', '--format' => 'json']],
        // A core event and a payload of this package: every project's graph holds both.
        'ai:review-graph:event-trace' => [['event' => 'HandlerCompleted', '--format' => 'json']],
        'ai:review-graph:flow-trace' => [['flow' => 'Semitexa\\Dev\\Application\\Payload\\Request\\ExplorerCatalogPayload', '--format' => 'json']],
        'ai:skills' => [['--json' => true]],
        'ai:tools' => [['--json' => true]],
        // No journal in the scratch root: an empty snapshot, every key still
        // printed. The journal is off outside dev; ENV turns on the monitor tier.
        'ai:observe' => [['action' => 'ps', self::SCRATCH => true]],
        // Approves the task SETUP files in the scratch root.
        'ai:work:approve' => [['--id' => 'tk-contract-probe', '--words' => 'A probe of the declared envelope', '--json' => true, self::SCRATCH => true]],
    ];

    /**
     * The environment a command's runs need, restored after each.
     *
     * @var array<string, array<string, string>>
     */
    private const ENV = [
        'ai:observe' => ['SEMITEXA_OBSERVATORY_MODE' => 'monitor'],
    ];

    /**
     * What runs first, in the same scratch root, for a command that needs
     * something to act on; each must exit 0.
     *
     * @var array<string, list<array{string, array<string, bool|string>}>>
     */
    private const SETUP = [
        'ai:work:approve' => [
            ['ai:epic', ['action' => 'start', '--id' => 'ep-contract-probe', '--title' => 'Contract probe', '--json' => true]],
            ['ai:work', ['action' => 'start', '--id' => 'tk-contract-probe', '--epic' => 'ep-contract-probe', '--title' => 'Contract probe', '--json' => true]],
        ],
    ];

    /**
     * Commands that answer only once ai:review-graph:generate has built the
     * project's graph. Where it is not built (a clone, a fresh checkout) their
     * run cannot be compared, and the test says so as incomplete instead of
     * passing (CodeRabbit, dev#350). A scratch root's own graph is no way out:
     * its first generate stops in the SQLite schema sync, in-process.
     */
    private const NEEDS_THE_GRAPH = [
        'ai:review-graph:capabilities', 'ai:review-graph:context', 'ai:review-graph:event-trace', 'ai:review-graph:findings', 'ai:review-graph:flow-trace',
        'ai:review-graph:generate', 'ai:review-graph:impact', 'ai:review-graph:module', 'ai:review-graph:query', 'ai:review-graph:show',
        'ai:review-graph:ui-flow',
    ];

    /**
     * A run whose full envelope comes with another exit code. ai:verify in a
     * scratch root: no check there reads composer.json, so the verdict is
     * incomplete and the exit 1, the report whole.
     *
     * @var array<string, int>
     */
    private const EXIT = ['ai:verify' => 1];

    private const SCRATCH = '@scratch-root';

    /** An option value: this package's directory, which --base needs inside a git repository. */
    private const PACKAGE_DIR = '@package-dir';

    /** With SCRATCH: the root's application log holds one error. */
    private const LOG = '@scratch-log';

    private const LOG_LINE = '{"timestamp":"2026-12-02T12:00:00+00:00","level":"error","message":"Order total could not be computed","context":{"exception":"DomainException","message":"no price for sku 42"},"channel":"app"}';

    private static ?Application $application = null;

    private static function application(): Application
    {
        return self::$application ??= new Application();
    }

    /** @return list<string> */
    private static function aiCommands(): array
    {
        $names = [];
        foreach ((new RuntimeCommandCatalog())->all(self::application()) as $capability) {
            if ($capability->name === 'ai' || str_starts_with($capability->name, 'ai:')) {
                $names[] = $capability->name;
            }
        }

        return $names;
    }

    #[Test]
    public function every_ai_command_is_declared_or_listed_as_not_yet(): void
    {
        $commands = self::aiCommands();
        $declared = AiCommandContracts::all();

        self::assertSame([], array_values(array_diff($commands, array_keys($declared), self::UNDECLARED)), 'a new ai:* command comes with its declaration in AiCommandContracts');
        self::assertSame([], array_values(array_intersect(self::UNDECLARED, array_keys($declared))), 'declared now: remove it from UNDECLARED');
        self::assertSame([], array_values(array_diff(self::UNDECLARED, $commands)), 'no such command any more: remove it from UNDECLARED');
        self::assertSame([], array_values(array_diff(array_keys($declared), $commands)), 'a declaration for a command that does not exist');
    }

    #[Test]
    public function a_declaration_is_never_empty_and_the_catalog_shows_it(): void
    {
        $catalog = [];
        foreach ((new RuntimeCommandCatalog())->all(self::application()) as $capability) {
            $catalog[$capability->name] = $capability;
        }
        self::assertNotSame([], AiCommandContracts::all(), 'the contracts list holds commands');
        self::assertNotSame([], array_filter(AiCommandContracts::all(), static fn (array $c): bool => isset($c['no_json'])), 'some commands say why they print no JSON');
        foreach (AiCommandContracts::all() as $name => $contract) {
            self::assertNotSame('', trim($contract['use_when']), $name . ': use_when');
            if (isset($contract['no_json'])) {
                self::assertNotSame('', trim($contract['no_json']), $name . ': no_json says why');
                self::assertSame([], $contract['outputs'], $name . ': a command with no JSON declares no outputs');
                // Held, not trusted: a command that gains a JSON option is declared.
                $definition = self::application()->find($name)->getDefinition();
                self::assertFalse($definition->hasOption('json'), $name . ' has --json now: declare its outputs');
                if ($definition->hasOption('format')) {
                    // The description lists the formats: an empty one would hide a json.
                    $formats = strtolower($definition->getOption('format')->getDescription());
                    self::assertStringContainsString('text', $formats, $name . ': --format names its formats');
                    self::assertStringNotContainsString('json', $formats, $name . ' prints JSON now: declare its outputs');
                }
                continue;
            }
            self::assertNotSame([], $contract['outputs'], $name . ': outputs');
            self::assertSame([], array_values(array_diff($contract['optional'] ?? [], array_keys($contract['outputs']))), $name . ': an optional key is one of its outputs');
            self::assertSame($contract['use_when'], $catalog[$name]->use_when, $name);
            self::assertSame($contract['outputs'], $catalog[$name]->outputs, $name);
        }
    }

    #[Test]
    public function ai_orient_says_how_to_get_more_only_in_the_brief(): void
    {
        // `brief` is optional because --full has none; the review of dev#334
        // asked that both directions be held, not only allowed.
        self::assertArrayHasKey('brief', $this->envelope('ai:orient', ['--json' => true]));
        $full = $this->envelope('ai:orient', ['--json' => true, '--full' => true]);
        self::assertSame('semitexa.ai-orient/v1', $full['artifact'] ?? null, 'the full envelope was printed');
        self::assertArrayNotHasKey('brief', $full);
    }

    #[Test]
    public function ai_tools_prints_its_artifact_and_a_list_of_tools(): void
    {
        // The generic run compares key names only: {"artifact":null,"tools":null}
        // would pass it (review of dev#372).
        $input = new ArrayInput(['--json' => true]);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        self::assertSame(0, self::application()->find('ai:tools')->run($input, $output));
        // Decoded without associative arrays: `{}` stays an object here and fails, `[]` passes.
        $envelope = json_decode($output->fetch());
        self::assertInstanceOf(\stdClass::class, $envelope);
        self::assertSame('semitexa.tools/v1', $envelope->artifact ?? null);
        self::assertObjectHasProperty('tools', $envelope);
        self::assertIsArray($envelope->tools, 'tools is a JSON array, not an object');
    }

    #[Test]
    public function ai_work_intake_prints_every_key_with_a_log_and_only_the_note_without(): void
    {
        // CodeRabbit, dev#341: with every log-backed key optional, a project
        // with no log satisfied the comparison alone. Both shapes are held.
        $declared = array_keys(AiCommandContracts::all()['ai:work:intake']['outputs']);

        [$exit, $text] = self::runIn(true, 'ai:work:intake', ['--json' => true]);
        self::assertSame(0, $exit, $text);
        self::assertSame(['artifact', 'mode', 'source', 'note'], array_keys((array) json_decode($text, true)));

        [$exit, $text] = self::runIn(true, 'ai:work:intake', ['--json' => true], true);
        self::assertSame(0, $exit, $text);
        $envelope = (array) json_decode($text, true);
        self::assertSame(array_values(array_diff($declared, ['note'])), array_keys($envelope), $text);
        self::assertSame(1, $envelope['signals'], 'the one error in the log is one signal');
    }

    #[Test]
    public function ai_report_prints_the_whole_drafted_form_and_the_error_form(): void
    {
        // CodeRabbit, dev#343: with every form's own keys optional, a draft that
        // lost its path still satisfied the comparison; and the error form
        // (no repo, an error) was not declared. Both are held whole here. The
        // published and sighting forms need a live tracker; they are not run.
        $draft = array_diff_key(self::RUNS['ai:report'][0], [self::SCRATCH => true]);
        [$exit, $text] = self::runIn(true, 'ai:report', $draft);
        self::assertSame(0, $exit, $text);
        $envelope = (array) json_decode($text, true);
        self::assertSame(['artifact', 'status', 'reason', 'path', 'repo', 'search_url', 'new_issue_url'], array_keys($envelope), $text);
        self::assertSame('drafted', $envelope['status']);
        self::assertNotSame('', $envelope['path']);

        [$exit, $text] = self::runIn(true, 'ai:report', ['--evidence' => 'too short'] + $draft);
        self::assertSame(1, $exit, $text);
        self::assertSame(['artifact', 'status', 'error'], array_keys((array) json_decode($text, true)), $text);
        self::assertSame([], array_values(array_diff(['artifact', 'status', 'error'], array_keys(AiCommandContracts::all()['ai:report']['outputs']))), 'the error form is declared');
    }

    /**
     * The refusal capabilities' use_when names: {"error"} alone and exit 1,
     * apart from the success envelope. --category is checked before the graph
     * is read, so this holds where the graph is not built (CodeRabbit, dev#350).
     */
    #[Test]
    public function review_graph_capabilities_refuses_an_unknown_category_with_the_error_alone(): void
    {
        [$exit, $text] = self::runIn(false, 'ai:review-graph:capabilities', ['--json' => true, '--category' => 'bogus']);

        self::assertSame(1, $exit, $text);
        $envelope = json_decode($text, true);
        self::assertIsArray($envelope, 'one JSON object: ' . $text);
        self::assertSame(['error'], array_keys($envelope));
        self::assertIsString($envelope['error']);
        self::assertStringContainsString('bogus', $envelope['error']);
    }

    #[Test]
    public function ai_work_approve_prints_the_whole_approved_form_and_the_error_form(): void
    {
        // With every form's own keys optional, a run that lost one would still
        // pass the comparison; both forms are held whole here.
        $run = array_diff_key(self::RUNS['ai:work:approve'][0], [self::SCRATCH => true]);
        [$exit, $text] = self::runIn(true, 'ai:work:approve', $run, false, self::SETUP['ai:work:approve']);
        self::assertSame(0, $exit, $text);
        $envelope = (array) json_decode($text, true);
        self::assertSame(['artifact', 'status', 'action', 'changed', 'unchanged', 'spec_changed', 'failed'], array_keys($envelope), $text);
        self::assertSame(['tk-contract-probe'], $envelope['changed']);

        [$exit, $text] = self::runIn(true, 'ai:work:approve', ['--id' => 'tk-contract-probe', '--json' => true]);
        self::assertSame(1, $exit, $text);
        self::assertSame(['artifact', 'status', 'error'], array_keys((array) json_decode($text, true)), $text);
    }

    /**
     * @param array<string, bool|string> $options
     * @return array<string, mixed>
     */
    private function envelope(string $name, array $options): array
    {
        $input = new ArrayInput($options);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        self::assertSame(0, self::application()->find($name)->run($input, $output));
        $envelope = json_decode($output->fetch(), true);
        self::assertIsArray($envelope);
        /** @var array<string, mixed> $envelope a JSON object decodes with string keys */

        return $envelope;
    }

    #[Test]
    public function a_declared_envelope_has_the_keys_a_real_run_prints(): void
    {
        $compared = array_filter(AiCommandContracts::all(), static fn (array $contract): bool => !isset($contract['no_json']));
        self::assertSame([], array_values(array_diff(array_keys($compared), array_keys(self::RUNS))), 'every declared command has a run here');

        $notCompared = [];
        // Asked once, before any run: without a built graph module refuses a
        // module it cannot see and context answers with nothing, neither with
        // "Graph is empty" (CodeRabbit, dev#358).
        $graphBuilt = self::graphBuilt();
        foreach ($compared as $name => $contract) {
            foreach (self::RUNS[$name] as $options) {
                if (in_array(self::PACKAGE_DIR, $options, true)) {
                    $dir = dirname(__DIR__, 3);
                    if (!is_dir($dir . '/.git') && !is_file($dir . '/.git')) {
                        // Installed from a release, not cloned: no git repository to diff in.
                        $notCompared[] = $name . ' (' . $dir . ' is no git checkout)';
                        continue;
                    }
                    $options = array_map(static fn (bool|string $v): bool|string => $v === self::PACKAGE_DIR ? $dir : $v, $options);
                }
                $run = $name . ' ' . implode(' ', array_map(static fn (string $k, bool|string $v): string => is_string($v) ? $v : $k, array_keys($options), $options));
                if (!$graphBuilt && in_array($name, self::NEEDS_THE_GRAPH, true)) {
                    $notCompared[] = $run;
                    continue;
                }
                [$exit, $text] = self::runIn(isset($options[self::SCRATCH]), $name, array_diff_key($options, [self::SCRATCH => true, self::LOG => true]), isset($options[self::LOG]), self::SETUP[$name] ?? []);
                // verify:accept-test-change a run that needs the project graph is listed and the test marked incomplete where the graph is not built; every other run is checked as before (CodeRabbit, dev#350)
                if ($exit !== 0 && in_array($name, self::NEEDS_THE_GRAPH, true) && str_contains($text, 'Graph is empty')) {
                    $notCompared[] = $run;
                    continue;
                }
                self::assertSame(self::EXIT[$name] ?? 0, $exit, $run . " exited {$exit}: " . $text);
                $envelope = json_decode($text, true);
                self::assertIsArray($envelope, $run . ' printed no JSON envelope: ' . $text);

                $declared = array_keys($contract['outputs']);
                $optional = $contract['optional'] ?? [];
                $items = [$envelope];
                if ($contract['list'] ?? false) {
                    // A list of none would compare nothing.
                    self::assertTrue(array_is_list($envelope) && $envelope !== [], $run . ' printed no non-empty list: ' . substr($text, 0, 300));
                    $items = $envelope;
                }
                foreach ($items as $item) {
                    self::assertIsArray($item, $run . ': an item that is no object');
                    $printed = array_keys($item);
                    self::assertSame([], array_values(array_diff($printed, $declared)), $run . ': printed but not declared');
                    self::assertSame([], array_values(array_diff($declared, $printed, $optional)), $run . ': declared but not printed');
                }
            }
        }
        if ($notCompared !== []) {
            self::markTestIncomplete('Not compared (the project graph is not built, ai:review-graph:generate, or no git checkout to diff in): ' . implode('; ', $notCompared));
        }
    }

    /** Whether the project's graph holds nodes of the current code. */
    private static function graphBuilt(): bool
    {
        [$exit, $text] = self::runIn(false, 'ai:review-graph:stats', ['--json' => true]);
        $stats = json_decode($text, true);

        return $exit === 0 && is_array($stats) && is_int($stats['live_nodes'] ?? null) && $stats['live_nodes'] > 0;
    }

    /**
     * @param array<string, bool|string> $options
     * @param list<array{string, array<string, bool|string>}> $setup run first, in the same root
     * @return array{int, string}
     */
    private static function runIn(bool $scratch, string $name, array $options, bool $log = false, array $setup = []): array
    {
        $cwd = (string) getcwd();
        $root = null;
        $sink = getenv('LOG_SINK');
        if ($scratch) {
            // The log goes to a file in a scratch root whatever the caller's
            // sink: under LOG_SINK=stderr there is no file to read, and the
            // logged run would print the no-log shape (CodeRabbit, dev#341).
            putenv('LOG_SINK=file');
            $root = sys_get_temp_dir() . '/semitexa-ai-contract-' . bin2hex(random_bytes(4));
            mkdir($root . '/src/modules', 0755, true);
            file_put_contents($root . '/composer.json', '{}');
            // Where the command reads it: LOG_FILE moves it (var/log/test.log under tests).
            $logFile = $log ? AppLogSignals::locate($root) : null;
            if ($logFile !== null) {
                @mkdir(dirname($logFile), 0755, true);
                file_put_contents($logFile, self::LOG_LINE . "\n");
            }
            chdir($root);
            ProjectRoot::reset();
        }
        $restore = [];
        foreach (self::ENV[$name] ?? [] as $key => $value) {
            $restore[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        try {
            foreach ($setup as [$before, $beforeOptions]) {
                $input = new ArrayInput($beforeOptions);
                $input->setInteractive(false);
                $output = new BufferedOutput();
                $exit = self::application()->find($before)->run($input, $output);
                if ($exit !== 0) {
                    return [$exit, "setup {$before} failed: " . $output->fetch()];
                }
            }
            $input = new ArrayInput($options);
            $input->setInteractive(false);
            $output = new BufferedOutput();
            $exit = self::application()->find($name)->run($input, $output);

            return [$exit, $output->fetch()];
        } finally {
            foreach ($restore as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            if ($root !== null) {
                putenv($sink === false ? 'LOG_SINK' : 'LOG_SINK=' . $sink);
                chdir($cwd);
                ProjectRoot::reset();
                self::remove($root);
            }
        }
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            rmdir($path);

            return;
        }
        @unlink($path);
    }
}
