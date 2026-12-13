<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\FeatureMap;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\AiFeatureMapCommand;
use Semitexa\Dev\Application\Service\Ai\FeatureMap\FeatureMapBuilder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class FeatureMapTest extends TestCase
{
    private string $root;

    private ?string $rootBefore = null;

    private string|false $cwd = false;

    protected function setUp(): void
    {
        $before = (new \ReflectionProperty(ProjectRoot::class, 'root'))->getValue();
        $this->rootBefore = is_string($before) ? $before : null;
        $this->root = sys_get_temp_dir() . '/feature-map-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/modules', 0777, true);
        file_put_contents($this->root . '/composer.json', '{}');
        $this->cwd = getcwd();
        chdir($this->root);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        if ($this->cwd !== false) {
            chdir($this->cwd);
        }
        (new \ReflectionProperty(ProjectRoot::class, 'root'))->setValue(null, $this->rootBefore);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** One line per entry; the anchor comes from where it is declared, never from prose written for it. */
    #[Test]
    public function a_line_names_the_entry_its_grep_anchor_and_what_it_replaces(): void
    {
        $map = FeatureMapBuilder::build([
            self::entry('ssr.deferred', 'mechanism', 'Semitexa\\Ssr\\Attribute\\AsSlotResource', 'Renders a slot after the main page. More text.', 'a fetch() to a JSON route'),
            self::entry('api.external', 'package', 'Semitexa\\Api\\Capabilities', 'An external API surface: #[ExternalApi] routes.', 'a parallel set of controllers'),
            self::entry('cache.store', 'package', 'Semitexa\\Cache\\Capabilities', 'A tenant-aware cache.', 'a hand-rolled Redis client'),
        ], static fn (): bool => true)['text'];

        self::assertStringContainsString("ssr.deferred — Renders a slot after the main page | AsSlotResource | a fetch() to a JSON route\n", $map);
        self::assertStringContainsString("api.external — An external API surface | ExternalApi | a parallel set of controllers\n", $map);
        self::assertStringContainsString("cache.store — A tenant-aware cache | Semitexa\\Cache\\ | a hand-rolled Redis client\n", $map);
        self::assertLessThan(strpos($map, 'api.external'), strpos($map, 'ssr.deferred'), 'mechanisms come first');
    }

    #[Test]
    public function an_entry_not_installed_without_a_replacement_or_from_a_demo_is_left_out(): void
    {
        $map = FeatureMapBuilder::build([
            self::entry('kept.one', 'mechanism', 'Kept\\AsKept', 'Kept.', 'a hand-written thing'),
            self::entry('missing.one', 'mechanism', 'Missing\\AsMissing', 'Not installed.', 'something'),
            self::entry('plain.one', 'mechanism', 'Kept\\AsPlain', 'Replaces nothing.', ''),
            self::entry('demo.showcase', 'package', 'Kept\\Capabilities', 'The showcase.', 'a demo', 'semitexa/demo'),
        ], static fn (string $class): bool => str_starts_with($class, 'Kept\\'));

        self::assertSame(1, $map['lines']);
        self::assertStringContainsString('kept.one — ', $map['text']);
        foreach (['missing.one', 'plain.one', 'demo.showcase'] as $id) {
            self::assertStringNotContainsString($id, $map['text']);
        }
    }

    #[Test]
    public function the_map_stays_within_its_byte_budget_and_says_how_many_it_left_out(): void
    {
        $entries = [];
        for ($i = 0; $i < 120; $i++) {
            $entries[] = self::entry(sprintf('pkg.entry-%03d', $i), 'package', 'Kept\\Capabilities', str_repeat('word ', 20), str_repeat('other ', 20));
        }
        $map = FeatureMapBuilder::build($entries, static fn (): bool => true);

        self::assertLessThanOrEqual(FeatureMapBuilder::BUDGET_BYTES, strlen($map['text']));
        self::assertGreaterThan(20, $map['lines']);
        self::assertSame(120 - $map['lines'], $map['omitted']);
        self::assertStringContainsString(sprintf("%d more: bin/semitexa ai:ask mechanisms\n", $map['omitted']), $map['text']);
    }

    /** Written under var/, a second run changes nothing, and --check tells a current file from a stale or missing one. */
    #[Test]
    public function the_command_writes_the_map_and_check_tells_fresh_from_stale(): void
    {
        $file = $this->root . '/' . AiFeatureMapCommand::RELATIVE_PATH;
        $tester = new CommandTester(new AiFeatureMapCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['--check' => true, '--json' => true]));
        self::assertStringContainsString('"result": "stale"', $tester->getDisplay());
        self::assertFileDoesNotExist($file);

        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $envelope = json_decode($tester->getDisplay(), true);
        self::assertIsArray($envelope);
        $written = (string) file_get_contents($file);
        self::assertSame('semitexa-dev.feature-map/v1', $envelope['artifact'] ?? null);
        self::assertSame(AiFeatureMapCommand::RELATIVE_PATH, $envelope['file'] ?? null);
        self::assertSame('written', $envelope['result'] ?? null);
        self::assertSame(strlen($written), $envelope['bytes'] ?? null);
        self::assertSame(substr_count($written, ' — ') - substr_count(FeatureMapBuilder::HEADER, ' — '), $envelope['lines'] ?? null);
        self::assertIsInt($envelope['omitted'] ?? null);
        self::assertIsString($envelope['message'] ?? null);
        self::assertNotSame('', $envelope['message']);
        self::assertStringStartsWith(FeatureMapBuilder::HEADER, $written);
        self::assertStringContainsString(' | AsSlotResource | ', $written, 'built from the shipped capability index');
        self::assertLessThanOrEqual(FeatureMapBuilder::BUDGET_BYTES, strlen($written));

        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        self::assertStringContainsString('"result": "unchanged"', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute(['--check' => true, '--json' => true]));
        self::assertStringContainsString('"result": "fresh"', $tester->getDisplay());

        file_put_contents($file, $written . "edited by hand\n");
        self::assertSame(Command::FAILURE, $tester->execute(['--check' => true, '--json' => true]));
        self::assertStringContainsString('"result": "stale"', $tester->getDisplay());
        self::assertStringEndsWith("edited by hand\n", (string) file_get_contents($file), '--check writes nothing');
    }

    /** An index it cannot read never yields an empty map: nothing is written, and --check fails. */
    #[Test]
    public function an_unreadable_capability_index_is_refused_not_mapped_empty(): void
    {
        mkdir($this->root . '/packages/semitexa-dev/resources', 0777, true);
        file_put_contents($this->root . '/packages/semitexa-dev/resources/capability-index.json', 'not json');
        $file = $this->root . '/' . AiFeatureMapCommand::RELATIVE_PATH;
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, "an earlier map\n");

        $tester = new CommandTester(new AiFeatureMapCommand());
        foreach ([['--json' => true], ['--check' => true, '--json' => true], ['--stdout' => true]] as $options) {
            self::assertSame(Command::FAILURE, $tester->execute($options), (string) json_encode($options));
            self::assertStringContainsString('missing or unreadable; nothing written', $tester->getDisplay());
        }
        self::assertSame("an earlier map\n", file_get_contents($file));
    }

    #[Test]
    public function stdout_with_check_or_json_is_refused(): void
    {
        $tester = new CommandTester(new AiFeatureMapCommand());
        self::assertSame(Command::INVALID, $tester->execute(['--check' => true, '--stdout' => true]));
        self::assertSame(Command::INVALID, $tester->execute(['--stdout' => true, '--json' => true]));
        self::assertIsArray(json_decode($tester->getDisplay(), true), 'the refusal under --json is a JSON envelope');
        self::assertSame(Command::SUCCESS, $tester->execute(['--stdout' => true]));
        self::assertStringStartsWith(FeatureMapBuilder::HEADER, $tester->getDisplay());
        self::assertFileDoesNotExist($this->root . '/' . AiFeatureMapCommand::RELATIVE_PATH);
    }

    /** @return array<string, mixed> */
    private static function entry(string $id, string $kind, string $declaredBy, string $summary, string $replaces, string $package = 'semitexa/x'): array
    {
        return ['id' => $id, 'kind' => $kind, 'declared_by' => $declaredBy, 'summary' => $summary, 'replaces' => $replaces === '' ? [] : [$replaces], 'package' => $package];
    }
}
