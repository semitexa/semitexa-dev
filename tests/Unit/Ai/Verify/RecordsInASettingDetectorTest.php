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
        self::assertSame(19, $found[0]->line);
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
            '$this->settings->set("guard", "profile", $names[$profile->toArray()["name"]]);',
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

            $mapper = "{$module}/Application/Db/MySQL/Mapper/{$name}Mapper.php";
            $use = "use Probe\\Domain\\Model\\{$name}";
            foreach ([
                'of another model' => "{$use};\n#[AsMapper(resourceModel: {$name}Row::class, domainModel: Other::class)]\nfinal class M {} // {$name}::class",
                'of another model of that name' => "use Elsewhere\\Domain\\Model\\{$name};\n#[AsMapper(resourceModel: Row::class, domainModel: {$name}::class)]\nfinal class M {}",
                'that keeps it as its row' => "{$use};\n#[AsMapper(resourceModel: {$name}::class, domainModel: Other::class)]\nfinal class M {}",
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
