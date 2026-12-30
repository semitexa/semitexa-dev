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
        self::assertSame(18, $found[0]->line);
    }

    #[Test]
    public function one_object_is_a_remark(): void
    {
        foreach (['$this->settings->setForUser("guard", "profile", $profile->toArray(), $user->getId());', '$row = $profile->toArray(); $this->settings->set("guard", "profile", $row);'] as $write) {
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

            file_put_contents("{$module}/Application/Db/MySQL/Mapper/OtherMapper.php", "<?php\n#[AsMapper(resourceModel: {$name}Row::class, domainModel: Other::class)]\nfinal class OtherMapper {} // {$name}::class\n");
            self::assertCount(1, (new RecordsInASettingDetector())->detect('S.php', $lines));

            file_put_contents("{$module}/Application/Db/MySQL/Mapper/{$name}Mapper.php", "<?php\n#[AsMapper(\n    resourceModel: {$name}Row::class,\n    domainModel: {$name}::class,\n)]\nfinal class {$name}Mapper {}\n");
            self::assertSame([], (new RecordsInASettingDetector())->detect('S.php', $lines));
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
