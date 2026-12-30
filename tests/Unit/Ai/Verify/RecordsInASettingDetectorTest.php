<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\MechanismFinding;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\RecordsInASettingDetector;

/**
 * Records in a setting (tk-guard-lint-unmapped-model). The shapes that must be found are those of a real module, whose
 * connection history and incidents were one JSON list each; the ones that must not are from other applications.
 */
final class RecordsInASettingDetectorTest extends TestCase
{
    /** @return iterable<string, array{string, string}> what the method does, and the model it is about */
    public static function lists(): iterable
    {
        yield 'put before the others, then cut' => ['$record = new ConnectionRecord(ip: $ip); array_unshift($all, $record->toArray()); $all = array_slice(array_values($all), 0, 50); $this->settings->setForUser("guard", "history", $all, $user->getId());', 'ConnectionRecord'];
        yield 'filled in a loop' => ['$rows = []; foreach ($found as $incident) { $rows[] = $incident->toArray(); } if (isset($this->settings)) { $this->settings->setForUser(self::MODULE, self::KEY, $rows, $user->getId()); }', 'ConnectionRecord or Incident'];
        yield 'mapped in the call' => ['$this->settings->set("guard", "incidents", array_map(static fn (Incident $i): array => $i->toArray(), $found));', 'Incident'];
        yield 'mapped before it' => ['$rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); $this->settings->set("guard", "incidents", json_encode($rows));', 'Incident'];
        yield 'written out' => ['$record = new Incident(id: 1); $this->settings->set("guard", "incidents", [$record->toArray(), $record->toArray()]);', 'Incident'];
        yield 'written out before it, with the others spread' => ['$record = new Incident(id: 1); $rows = [...$found, $record->toArray(),]; $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'put to the others in the call' => ['$record = new Incident(id: 1); $this->settings->set("guard", "incidents", json_encode(array_merge($found, array($record->toArray()))));', 'Incident'];
        yield 'one part of a value' => ['$this->settings->set("guard", "incidents", ["at" => time(), "rows" => array_map(static fn (Incident $i): array => $i->toArray(), $found)]);', 'Incident'];
        yield 'emptied where it may not have been' => ['$rows = []; $rows[] = $incident->toArray(); if ($user->isNew()) { $rows = []; } $this->settings->set("guard", "incidents", $rows);', 'ConnectionRecord or Incident'];
        yield 'through a name of its own' => ['$settings = $this->settings; $rows[] = $incident->toArray(); $settings->set("guard", "incidents", $rows);', 'ConnectionRecord or Incident'];
        yield 'of a class named in full' => ['$this->settings->set("guard", "incidents", array_map(static fn (\App\Modules\Shop\Domain\Model\Order|null $o): array => $o->toArray(), $found));', 'Order'];
        yield 'of another object since' => ['$record = new Summary(); $record = new Incident(id: 1); $this->settings->set("guard", "incidents", [$record->toArray()]);', 'Incident'];
        yield 'of one of two' => ['$record = new Incident(id: 1); if ($user->isNew()) { $record = new Summary(); } $this->settings->set("guard", "incidents", [$record->toArray()]);', 'Incident'];
        yield 'made before the variable became another' => ['$record = new Incident(id: 1); $rows[] = $record->toArray(); $record = new Summary(); $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'beside a function whose parameter has that name' => ['$ids = array_map(static fn (Summary $i): array => $i->toArray(), $found); $i = new Incident(id: 1); $this->settings->set("guard", "incidents", [$i->toArray()]);', 'Incident'];
        yield 'of a property' => ['$this->settings->set("guard", "incidents", [$this->last->toArray()]);', 'Incident'];
        yield 'with more in each' => ['$rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); $this->settings->set("guard", "incidents", array_map(static fn (array $row): array => $row + ["seen" => 1], $rows));', 'Incident'];
        yield 'by a function with a name' => ['$toRow = static function (Incident $i): array { return $i->toArray(); }; $this->settings->set("guard", "incidents", array_map($toRow, $found));', 'Incident'];
        yield 'filled by reference' => ['$rows = []; array_walk($found, function (Incident $i) use (&$rows): void { $rows[] = $i->toArray(); }); $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'filled after it, for the next round' => ['foreach ($found as $one) { $this->settings->set("guard", "incidents", $rows); $rows[] = $incident->toArray(); }', 'ConnectionRecord or Incident'];
        yield 'filled in one of the cases' => ['switch ($user->id) { case 1: $rows[] = $incident->toArray(); break; default: $rows = []; } $this->settings->set("guard", "incidents", $rows);', 'ConnectionRecord or Incident'];
        yield 'written whatever happens' => ['try { $rows[] = $incident->toArray(); } finally { $this->settings->set("guard", "incidents", $rows); }', 'ConnectionRecord or Incident'];
        yield 'written under a lock' => ['$rows[] = $incident->toArray(); $lock->run(function () use ($rows): void { $this->settings->set("guard", "incidents", $rows); });', 'ConnectionRecord or Incident'];
        yield 'made by a method of the class' => ['$this->settings->set("guard", "incidents", $this->rows($found)); } private function rows(array $found): array { return array_map(static fn (Incident $i): array => $i->toArray(), $found);', 'Incident'];
        yield 'of two' => ['$one = new Incident(id: 1); $other = new ConnectionRecord(ip: "::1"); $this->settings->set("guard", "incidents", [$one->toArray(), $other->toArray()]);', 'Incident or ConnectionRecord'];
        yield 'beside one of another class' => ['$other = new ConnectionRecord(ip: "::1"); $this->settings->set("guard", "state", ["last" => $other->toArray(), "all" => array_map(static fn (Incident $i): array => $i->toArray(), $found)]);', 'Incident'];
        yield 'beside one that is known' => ['$rows[] = $incident->toArray(); $rows["last"] = $this->last->toArray(); $this->settings->set("guard", "state", $rows);', 'ConnectionRecord or Incident'];
        yield 'spread into another' => ['$rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); $this->settings->set("guard", "incidents", [...$rows]);', 'Incident'];
        yield 'or one of them' => ['$rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); if ($user->isNew()) { $rows = $this->last->toArray(); } $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'filled otherwise' => ['if ($user->isNew()) { $rows = []; } else { $rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); } $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'made in a condition' => ['if (($rows = array_map(static fn (Incident $i): array => $i->toArray(), $found)) !== []) { $this->settings->set("guard", "incidents", $rows); }', 'Incident'];
        yield 'filled when that failed' => ['try { $rows = $user->rows(); } catch (\Exception) { $rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); } $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'put over one by one' => ['$all = array_map(static fn (Incident $i): array => $i->toArray(), $found); foreach ($all as $row) { $rows[] = $row; } $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'of what the loop gives under a name of before' => ['$i = new Incident(id: 1); foreach ($found as $i) { $rows[] = $i->toArray(); } $this->settings->set("guard", "incidents", $rows);', 'ConnectionRecord or Incident'];
        yield 'filled in a for' => ['for ($n = 0; $n < 9; $n++) { $this->settings->set("guard", "incidents", $rows); $rows[] = $this->last->toArray(); }', 'Incident'];
        yield 'filled in a do' => ['do { $this->settings->set("guard", "incidents", $rows); $rows[] = $this->last->toArray(); } while ($user->next());', 'Incident'];
        yield 'filled in a while' => ['while ($user->next()) { $this->settings->set("guard", "incidents", $rows); $rows[] = $this->last->toArray(); }', 'Incident'];
        yield 'emptied in a loop that may not run' => ['$rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); foreach ($found as $one) { $rows = []; } $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'with one more after them' => ['$rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); $rows += ["at" => time()]; $rows["last"] = $this->last->toArray(); $this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'by the case' => ['$this->settings->set("guard", "incidents", match ($user->id) { 1 => [], default => array_map(static fn (Incident $i): array => $i->toArray(), $found) });', 'Incident'];
        yield 'asked whether it was written' => ['$rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); $failed = !$this->settings->set("guard", "incidents", $rows);', 'Incident'];
        yield 'made by a static method of the class' => ['$this->settings->set("guard", "incidents", self::rows($found)); } private static function rows(array $found): array { return array_map(static fn (Incident $i): array => $i->toArray(), $found);', 'Incident'];
        yield 'made by a method that asks itself' => ['$this->settings->set("guard", "incidents", $this->rows($found)); } private function rows(array $found): array { return $found === [] ? $this->rows([1]) : array_map(static fn (Incident $i): array => $i->toArray(), $found);', 'Incident'];
        yield 'under its own key' => ['$rows[$incident->id] = $incident->toArray(); $this->settings->set(key: "incidents", value: $rows, moduleKey: "guard");', 'ConnectionRecord or Incident'];
    }

    #[Test]
    #[DataProvider('lists')]
    public function a_list_of_models_in_one_setting_is_found(string $body, string $model): void
    {
        $found = self::detect($body);

        self::assertCount(1, $found);
        self::assertFalse($found[0]->isRemark);
        self::assertSame('orm.persistence', $found[0]->capabilityId);
        self::assertStringContainsString("keeps a list of {$model} in one setting", $found[0]->evidence);
        self::assertSame(21, $found[0]->line);
    }

    #[Test]
    public function one_object_is_a_remark(): void
    {
        foreach ([
            '$this->settings->setForUser("guard", "profile", $profile->toArray(), $user->getId());',
            '$row = $profile->toArray(); $this->settings->set("guard", "profile", $row);',
            '$this->settings->set("guard", "profile", ["profile" => $profile->toArray(), "seen" => time()]);',
            '$row = ["seen" => 1]; $row["profile"] = $profile->toArray(); $this->settings->set("guard", "profile", $row);',
            '$this->settings->set("guard", "profile", [$profile->toArray(), time()]);',
            '$this->settings->set("guard", "profile", ["now" => $profile->toArray(), "before" => $profile->toArray()]);',
            '$this->settings->set("guard", "profile", array_map("strval", $profile->toArray()));',
            '$row = array_map("strval", $profile->toArray()); $this->settings->set("guard", "profile", json_encode($row));',
            '$this->settings->set("guard", "profile", [...$profile->toArray(), ...$found]);',
            '$this->settings->set("guard", "profile", [...$profile->toArray(), "seen" => time()]);',
            '$this->settings->set("guard", "profile", ["profile" => $profile->toArray(), "tags" => array_map(static fn (Summary $s): array => $s->toArray(), $found)]);',
            '$this->settings->set("guard", "profile", ["profile" => $profile->toArray(), "tags" => [new Summary()]]);',
            '$row[self::PROFILE] = $profile->toArray(); $this->settings->set("guard", "profile", $row);',
            '$this->settings->set("guard", "profile", $isNew ? $profile->toArray() : null);',
        ] as $write) {
            $found = self::detect('$profile = new Incident(id: 1); ' . $write);

            self::assertCount(1, $found, $write);
            self::assertTrue($found[0]->isRemark);
            self::assertStringContainsString('keeps Incident in a setting: right for a value somebody sets', $found[0]->evidence);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function others(): iterable
    {
        yield 'how many there are' => ['$record = new Incident(id: 1); $this->settings->set("guard", "n", count([$record->toArray()]));'];
        yield 'whether there are any' => ['$record = new Incident(id: 1); $this->settings->set("guard", "any", [$record->toArray()] !== []);'];
        yield 'a field of one' => ['$record = new Incident(id: 1); $this->settings->set("guard", "ip", $record->toArray()["ip"]);'];
        yield 'one field of each' => ['$rows = array_map(static fn (Incident $i): array => $i->toArray(), $found); $this->settings->set("guard", "ips", array_map(static fn (array $row): string => $row["ip"], $rows));'];
        yield 'a field of each, put to a list' => ['foreach ($found as $incident) { $ips[] = $incident->toArray()["ip"]; } $this->settings->set("guard", "ips", $ips);'];
        yield 'what another object made of it' => ['$record = new Incident(id: 1); $this->settings->set("guard", "last", $this->journal->add($record->toArray()));'];
        yield 'another object since' => ['$record = new Incident(id: 1); $record = new Summary(); $this->settings->set("guard", "rows", [$record->toArray()]);'];
        yield 'a list made where the method ends' => ['if ($found === []) { $rows[] = $incident->toArray(); return $rows; } $this->settings->set("guard", "rows", $rows);'];
        yield 'a list made where the method fails' => ['if ($found === []) { $rows[] = $incident->toArray(); throw new \Exception(json_encode($rows)); } $this->settings->set("guard", "incidents", $rows);'];
        yield 'a list a closure made for itself' => ['$rows = []; array_walk($found, function (Incident $i) use ($rows): void { $rows[] = $i->toArray(); echo count($rows); }); $this->settings->set("guard", "incidents", $rows);'];
        yield 'numbers, after a list was given back' => ['if ($found === []) { return [$this->last->toArray()]; } $this->settings->set("guard", "ports", array_map(static function (object $one): int { return $one->port; }, $found));'];
        yield 'a list that a loop empties at least once' => ['$rows[] = $incident->toArray(); do { $rows = []; } while ($user->next()); $this->settings->set("guard", "incidents", $rows);'];
        yield 'a list a function kept for later would fill' => ['$rows = []; $later = function () use (&$rows): void { $rows[] = $this->last->toArray(); }; $this->settings->set("guard", "incidents", $rows); return $later;'];
        yield 'a list functions in an array would fill' => ['$rows = []; $handlers = ["fill" => function () use (&$rows): void { $rows[] = $this->last->toArray(); }]; $this->settings->set("guard", "incidents", $rows); return $handlers;'];
        yield 'a list that is gone' => ['$rows[] = $incident->toArray(); unset($rows); $this->settings->set("guard", "incidents", $rows);'];
        yield 'a list taken from elsewhere since' => ['$rows[] = $incident->toArray(); [$rows, $n] = $user->rows(); $this->settings->set("guard", "incidents", $rows);'];
        yield 'the settings of another object' => ['$rows[] = $incident->toArray(); $user->settings->set("guard", "incidents", $rows);'];
        yield 'a method of another object' => ['$this->settings->set("guard", "incidents", $user->rows($found)); } private function rows(array $found): array { return array_map(static fn (Incident $i): array => $i->toArray(), $found);'];
        yield 'how many a method counts' => ['$this->settings->set("guard", "incidents", $this->rows($found)); } private function rows(array $found): int { $toRow = static function (Incident $i): array { return $i->toArray(); }; return count(array_map($toRow, $found));'];
        yield 'a plain value' => ['$this->settings->set("guard", "limit", 50);'];
        yield 'a list of words' => ['$this->settings->set("guard", "hosts", array_map("trim", $hosts));'];
        yield 'a model turned into an array for something else' => ['$out = $incident->toArray(); $this->settings->set("guard", "seen", $now); return $out;'];
        yield 'a list that was replaced since' => ['$rows[] = $incident->toArray(); $rows = ["plain", "words"]; $this->settings->set("guard", "hosts", $rows);'];
        yield 'a model that is no Domain/Model' => ['$this->settings->set("guard", "rows", array_map(static fn (Summary $s): array => $s->toArray(), $found));'];
        yield 'a model beside this class' => ['$this->settings->set("guard", "rows", array_map(static fn (Neighbour $s): array => $s->toArray(), $found));'];
        yield 'a write to another store of the same name' => ['} public function other(CacheInterface $settings): void { $rows[] = $incident->toArray(); $settings->set("guard", "incidents", $rows);'];
        yield 'a write to another store' => ['$rows[] = $incident->toArray(); $this->cache->set("guard", "incidents", $rows);'];
        yield 'a comment that shows it' => ['/* $rows[] = $i->toArray(); $this->settings->set("guard", "k", $rows); */ $rows = [];'];
        yield 'a list filled in another method' => ['} public function other(): void { $this->settings->set("guard", "n", $rows);'];
    }

    #[Test]
    #[DataProvider('others')]
    public function what_is_no_record_in_a_setting_is_left_alone(string $body): void
    {
        self::assertSame([], self::detect($body));
    }

    /** A method that only writes what it is given is found by the call that gives it a list. */
    #[Test]
    public function a_list_given_to_the_method_that_writes_is_found_there(): void
    {
        $found = self::detect("\$this->write(array_map(static fn (Incident \$i): array => \$i->toArray(), \$found)); \$this->write(\$this->last->toArray());\n}\nprivate function write(array \$rows): void {\n\$this->settings->set('guard', 'incidents', \$rows);");

        self::assertCount(1, $found);
        self::assertFalse($found[0]->isRemark);
        self::assertSame(24, $found[0]->line);
    }

    /** A model may write itself, through a store its constructor is given, and import others by the group. */
    #[Test]
    public function the_class_itself_and_a_group_of_imports_are_read(): void
    {
        $class = static fn (string $body): array => explode("\n", "<?php namespace App\\Domain\\Model; use App\\Domain\\{Dto\\Row, Model\\Order as Sale};\nfinal class Draft {\npublic function __construct(private readonly ?SettingsStoreInterface \$store) {}\npublic function save(array \$all, \$one): void { {$body} } }");
        $detector = new RecordsInASettingDetector(static fn (): bool => false);
        $said = static fn (string $body): array => array_map(static fn (MechanismFinding $found): string => strstr($found->evidence, ' in ', true) . ($found->isRemark ? ' (remark)' : ''), $detector->detect('Draft.php', $class($body)));

        self::assertSame(['set() at line 4 keeps Draft (remark)'], $said('$this->store->set("a", "b", $this->toArray());'));
        self::assertSame(['set() at line 4 keeps a list of Draft'], $said('$this->store->set("a", "b", array_map(static fn (self $d): array => $d->toArray(), $all));'));
        self::assertSame(['set() at line 4 keeps Order (remark)'], $said('$this->store->set("a", "b", $one->toArray());'));
    }

    /** Loops in loops, and a write in the value of another: each is gone through as often as it says something new. */
    #[Test]
    public function what_is_nested_deep_does_not_take_long(): void
    {
        $loops = str_repeat('foreach ($found as $one) { $rows[] = $this->last->toArray(); ', 24) . '$this->settings->set("guard", "incidents", $rows);' . str_repeat(' }', 24);
        $writes = str_repeat('$this->settings->set("guard", "incidents", ', 24) . '[$this->last->toArray()]' . str_repeat(')', 24) . ';';
        $from = hrtime(true);

        self::assertCount(1, self::detect($loops));
        self::assertCount(1, self::detect($writes));
        self::assertLessThan(5.0, (hrtime(true) - $from) / 1e9);
    }

    #[Test]
    public function code_that_does_not_parse_is_not_cleared(): void
    {
        $this->expectExceptionMessage('cannot read History.php: Syntax error');

        self::detect('$rows = [$incident->toArray(;');
    }

    /** The write another method makes sees only its own code. */
    #[Test]
    public function a_list_made_by_one_method_is_not_the_other_ones(): void
    {
        self::assertSame([], self::detect('$rows[] = $incident->toArray(); } public function other(array $rows): void { $this->settings->set("guard", "n", $rows);'));
    }

    #[Test]
    public function a_model_a_mapper_names_is_kept_in_a_table_already(): void
    {
        $body = '$rows[] = $incident->toArray(); $this->settings->set("guard", "incidents", $rows);';

        self::assertSame([], self::detect($body, ['App\Modules\Guard\Domain\Model\Incident', 'App\Modules\Guard\Domain\Model\ConnectionRecord']));
        self::assertStringContainsString('a list of ConnectionRecord in', self::detect($body, ['App\Modules\Guard\Domain\Model\Incident'])[0]->evidence);
    }

    /** By default the mapper is looked for in the files of the model's module, whichever directory it is in. */
    #[Test]
    public function the_mapper_is_looked_for_in_the_models_module(): void
    {
        $module = sys_get_temp_dir() . '/records-' . bin2hex(random_bytes(4)) . '/src';
        $name = 'M' . bin2hex(random_bytes(4));
        mkdir($module . '/Domain/Model', 0777, true);
        mkdir($module . '/Application/Db/MySQL/Mapper', 0777, true);
        file_put_contents("{$module}/Domain/Model/{$name}.php", "<?php\nnamespace Probe\\Domain\\Model;\nfinal class {$name} { public function toArray(): array { return []; } }\n");
        require_once "{$module}/Domain/Model/{$name}.php";
        $lines = explode("\n", "<?php\nuse Probe\\Domain\\Model\\{$name};\nfinal class S { protected SettingsStoreInterface \$settings;\nfunction keep(array \$all): void { \$this->settings->set('a', 'b', array_map(fn ({$name} \$m) => \$m->toArray(), \$all)); } }");
        try {
            self::assertCount(1, (new RecordsInASettingDetector())->detect('S.php', $lines));

            // Of one that nothing says what it is, an imported model without a toArray() is none.
            $unknown = str_replace("fn ({$name} \$m)", 'fn ($m)', $lines);
            self::assertCount(1, (new RecordsInASettingDetector())->detect('S.php', $unknown));
            $bare = 'B' . $name;
            file_put_contents("{$module}/Domain/Model/{$bare}.php", "<?php\nnamespace Probe\\Domain\\Model;\nfinal class {$bare} {}\n");
            require_once "{$module}/Domain/Model/{$bare}.php";
            self::assertSame([], (new RecordsInASettingDetector())->detect('S.php', str_replace("Model\\{$name};", "Model\\{$bare};", $unknown)));

            $mapper = "{$module}/Application/Db/MySQL/Mapper/{$name}Mapper.php";
            $use = "use Probe\\Domain\\Model\\{$name}";
            foreach ([
                'of another model' => "{$use};\n#[AsMapper(resourceModel: {$name}Row::class, domainModel: Other::class)]\nfinal class M {} // {$name}::class",
                'of another model of that name' => "use Elsewhere\\Domain\\Model\\{$name};\n#[AsMapper(resourceModel: Row::class, domainModel: {$name}::class)]\nfinal class M {}",
                'that keeps it as its row' => "{$use};\n#[AsMapper(resourceModel: {$name}::class, domainModel: Other::class)]\nfinal class M {}",
                'in another attribute' => "{$use};\n#[AsMapper(Row::class, Other::class), Shows(Row::class, {$name}::class)]\nfinal class M {}",
                'that is commented out' => "{$use};\n// #[AsMapper(resourceModel: Row::class, domainModel: {$name}::class)]\nfinal class M {}",
            ] as $what => $code) {
                file_put_contents($mapper, "<?php\n{$code}\n");
                self::assertCount(1, (new RecordsInASettingDetector())->detect('S.php', $lines), "a mapper {$what}");
            }
            foreach ([
                'on lines of its own' => "{$use};\n#[AsMapper(\n    resourceModel: {$name}Row::class,\n    domainModel: {$name}::class,\n)]\nfinal class M {}",
                'under another name' => "{$use} as Kept;\n#[AsMapper(resourceModel: Row::class, domainModel: Kept::class)]\nfinal class M {}",
                'by its place' => "{$use};\n#[Other, AsMapper(Row::class, {$name}::class)]\nfinal class M {}",
                'by its whole name' => "#[AsMapper(resourceModel: Row::class, domainModel: \\Probe\\Domain\\Model\\{$name}::class)]\nfinal class M {}",
            ] as $what => $code) {
                file_put_contents($mapper, "<?php\n{$code}\n");
                self::assertSame([], (new RecordsInASettingDetector())->detect('S.php', $lines), "a mapper that names it {$what}");
            }

            unlink($mapper);
            symlink($module . '/nowhere.php', $mapper);
            try {
                (new RecordsInASettingDetector())->detect('S.php', $lines);
                self::fail('a file that cannot be read may be the mapper');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString("cannot read {$mapper}", $e->getMessage());
            }
        } finally {
            exec('rm -rf ' . escapeshellarg(dirname($module)));
        }
    }

    /**
     * @param list<string> $mapped
     * @return list<MechanismFinding>
     */
    private static function detect(string $body, array $mapped = []): array
    {
        $source = <<<PHP
            <?php

            namespace App\\Modules\\Guard\\Domain\\Service;

            use App\\Modules\\Guard\\Domain\\Model\\ConnectionRecord;
            use App\\Modules\\Guard\\Domain\\Model\\Incident;
            use App\\Modules\\Guard\\Dto\\Summary;
            use Semitexa\\Platform\\Settings\\Domain\\Contract\\SettingsStoreInterface;

            final class History
            {
                #[InjectAsReadonly]
                protected SettingsStoreInterface \$settings;

                private Incident \$last;

                /** Two lines,
                 *  blanked and still counted. */
                public function keep(array \$found, object \$user): mixed
                {
                    {$body}
                }
            }
            PHP;

        return (new RecordsInASettingDetector(static fn (string $class): bool => in_array($class, $mapped, true)))->detect('History.php', explode("\n", $source));
    }
}
