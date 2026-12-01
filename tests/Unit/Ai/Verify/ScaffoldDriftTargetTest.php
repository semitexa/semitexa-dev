<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Console\Command\ScaffoldSyncDocsCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlanner;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;

/**
 * The installer scaffold is a single source propagated into four copies, and
 * the failure this target exists for is the PARTIAL ritual: touch the source,
 * forget a copy — or hand-edit a copy, which the next sync overwrites without
 * a word.
 *
 * Triggered by path, unlike the agent-skill copies. Those live outside any git
 * repository, so an edit to one can never appear in a changed-file list and the
 * gate has to run always; these copies are version-controlled, so the paths are
 * exactly the signal.
 *
 * MEASURED 2026-09-06: a one-line change to the scaffold's
 * docker-compose.test.yml left semitexa-update's checksum manifest stale, and
 * only that package's own test noticed. This generalises the catch.
 */
final class ScaffoldDriftTargetTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function scaffoldPaths(): array
    {
        return [
            'the source of truth' => ['packages/semitexa-installer/scaffold/docker-compose.test.yml'],
            // update reads it from vendor/semitexa/installer from step 2 of one source for bin/semitexa.
            'the installer manifest' => ['packages/semitexa-installer/resources/scaffold-manifest.json'],
            // Since step 4 of one source for bin/semitexa ultimate keeps only
            // the mirrored guidance docs.
            'the ultimate docs mirror' => ['packages/semitexa-ultimate/AGENTS.md'],
            'the root launcher'   => ['bin/semitexa'],
            // The fourth copy: scaffold:sync mirrors these into ultimate
            // byte-for-byte, so an edit to one is the same partial-ritual risk.
            'root guidance: AGENTS.md'    => ['AGENTS.md'],
            'root guidance: CLAUDE.md'    => ['CLAUDE.md'],
            'root guidance: AI_ENTRY.md'  => ['AI_ENTRY.md'],
            'root guidance: README.md'    => ['README.md'],
        ];
    }

    /**
     * The mirrored list is read from the command that owns it, so a file added
     * there is covered here without anyone remembering to update a second copy.
     */
    #[Test]
    public function every_mirrored_guidance_file_schedules_the_check(): void
    {
        foreach (ScaffoldSyncDocsCommand::MIRRORED_FILES as $file) {
            self::assertTrue($this->plans($file), $file . ' is mirrored into ultimate and must schedule the check');
        }
    }

    #[Test]
    #[DataProvider('scaffoldPaths')]
    public function a_touched_scaffold_copy_schedules_the_drift_check(string $path): void
    {
        self::assertTrue(
            $this->plans($path),
            $path . ' must schedule the scaffold drift check',
        );
    }

    /** @return array<string, array{string}> */
    public static function unrelatedPaths(): array
    {
        return [
            'ordinary source'      => ['packages/semitexa-media/src/Application/Service/MediaService.php'],
            'a test'               => ['packages/semitexa-os/tests/Unit/Service/ProviderHealthCacheTest.php'],
            'an app module'        => ['src/modules/CmsDemo/src/Application/Service/DemoArticleEditor.php'],
            'a similarly named package' => ['packages/semitexa-installer/src/Installer.php'],
            // The prefix 'resources/scaffold' also claims this one; the
            // boundary is the directory separator.
            'a sibling of the scaffold dir' => ['packages/semitexa-installer/scaffold-notes.md'],
            'a sibling of the manifest'     => ['packages/semitexa-installer/resources/scaffold-manifest.json.bak'],
            // verify:accept-test-change step 7c of one source for bin/semitexa: semitexa-update ships no scaffold copy and no manifest any more, so these paths are no copy of anything; the siblings above moved to the installer, whose copy is the one left
            'update\'s former scaffold copy'     => ['packages/semitexa-update/resources/scaffold/Dockerfile'],
            'update\'s former manifest'          => ['packages/semitexa-update/resources/scaffold-manifest.json'],
            // Named in the command as deliberately NOT mirrored.
            'a root doc that diverges on purpose' => ['AI_NOTES.md'],
            'a doc that is not root guidance'     => ['docs/SOMETHING.md'],
            // ultimate's own files: no copy of anything since step 4.
            'ultimate\'s own composer.json'       => ['packages/semitexa-ultimate/composer.json'],
            'ultimate\'s own module'              => ['packages/semitexa-ultimate/src/modules/Hello/src/Application/Resource/Slot/GuideOneSlot.php'],
            'a doc deeper in ultimate'           => ['packages/semitexa-ultimate/docs/AGENTS.md'],
        ];
    }

    #[Test]
    #[DataProvider('unrelatedPaths')]
    public function an_unrelated_file_does_not_schedule_it(string $path): void
    {
        self::assertFalse(
            $this->plans($path),
            $path . ' must not drag in a scaffold check it has nothing to do with',
        );
    }

    /** CodeRabbit on dev#320: a mirrored doc renamed away from ultimate still schedules the check. */
    #[Test]
    public function a_mirrored_doc_renamed_away_schedules_it(): void
    {
        $planner = new VerificationPlanner(getcwd() ?: '.');
        $plan = $planner->plan(
            [new ChangedFile('packages/semitexa-ultimate/OTHER.md', ChangedFile::KIND_NON_PHP, ChangedFile::STATUS_RENAMED, originalPath: 'packages/semitexa-ultimate/AGENTS.md')],
            VerificationPlan::SCOPE_MINIMAL,
        );
        $drift = array_values(array_filter($plan->targets, static fn ($t): bool => $t->type === VerificationTarget::TYPE_SCAFFOLD_DRIFT));

        self::assertCount(1, $drift);
        self::assertContains('packages/semitexa-ultimate/AGENTS.md', $drift[0]->triggeredBy);
    }

    private function plans(string $path): bool
    {
        $planner = new VerificationPlanner(getcwd() ?: '.');
        $plan = $planner->plan(
            [new ChangedFile($path, ChangedFile::KIND_NON_PHP, ChangedFile::STATUS_MODIFIED)],
            VerificationPlan::SCOPE_MINIMAL,
        );

        foreach ($plan->targets as $target) {
            if ($target->type === VerificationTarget::TYPE_SCAFFOLD_DRIFT) {
                return true;
            }
        }

        return false;
    }
}
