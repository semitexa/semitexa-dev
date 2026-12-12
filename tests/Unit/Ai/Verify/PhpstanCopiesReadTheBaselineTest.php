<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\ProjectGuardTargets;

/**
 * A commit of only the phpstan baseline came back `incomplete` with every
 * check green: phpstan_copies compares that very file with its root copy, but
 * selected it for nothing, so the coverage gap said no check had read it and
 * the push gate refused the commit (11.12, the baseline entry tenancy#44 made
 * stale; and before it dev 6bb8080).
 */
final class PhpstanCopiesReadTheBaselineTest extends TestCase
{
    #[Test]
    public function the_copy_check_is_selected_by_the_phpstan_files_it_compares(): void
    {
        $changed = [
            new ChangedFile('packages/semitexa-dev/resources/phpstan/phpstan-baseline.neon', ChangedFile::KIND_NON_PHP),
            new ChangedFile('phpstan-strict.neon', ChangedFile::KIND_NON_PHP),
            new ChangedFile('packages/semitexa-core/src/A.php', ChangedFile::KIND_SERVICE),
            new ChangedFile('packages/semitexa-core/phpstan.neon', ChangedFile::KIND_NON_PHP),
            // Beside the compared pairs, so the copy check never reads them.
            new ChangedFile('packages/semitexa-dev/resources/phpstan/extra.neon', ChangedFile::KIND_NON_PHP),
            new ChangedFile('packages/semitexa-dev/resources/phpstan/phpstan-ceiling.json', ChangedFile::KIND_NON_PHP),
            new ChangedFile('phpstan-extra.neon', ChangedFile::KIND_NON_PHP),
        ];

        $copies = null;
        foreach ((new ProjectGuardTargets(sys_get_temp_dir()))->targets($changed, 'standard') as $target) {
            if ($target->id === 'phpstan_copies:project') {
                $copies = $target->triggeredBy;
            }
        }

        self::assertSame(
            ['packages/semitexa-dev/resources/phpstan/phpstan-baseline.neon', 'phpstan-strict.neon'],
            $copies,
        );
    }
}
