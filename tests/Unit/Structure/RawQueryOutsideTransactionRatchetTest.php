<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Structure;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Raw SQL through getAdapter() outside the ORM, counted across the repository
 * (tk-getadapter-writes-escape-transactions).
 *
 * getAdapter() takes a pooled connection of its own. Inside a caller's
 * transaction, a write through it either commits on its own, so the caller's
 * rollback leaves it behind, or waits on the transaction's own row locks until
 * the MySQL lock timeout. Measured 2026-11-11: the Explorer sandbox POST hung
 * 50 s on exactly that. getQueryAdapter() joins the open transaction and
 * behaves the same outside one.
 *
 * A ratchet: a new site fails the build. The sites below stay on purpose. The
 * rule: join the caller's transaction, but for what must commit whatever the
 * caller does, such as a lease or a lock that other workers read.
 *
 * A site that goes away needs no edit here, so a fix in another repository
 * lands on its own: making every such fix also edit this file is the
 * cross-repository stranding that stopped the 2026-11-11 preflight. The price
 * is that a file that lost calls keeps its old ceiling until its entry is
 * lowered, so drop an entry once its fix is merged (review, dev#233).
 */
final class RawQueryOutsideTransactionRatchetTest extends TestCase
{
    /** Why this guard exists; ai:verify prints it when the guard fails (PhpunitFailureHeadline). */
    public const RATIONALE = 'Why: getAdapter() runs on a connection of its own, so inside a transaction a raw write commits alone or waits on the transaction\'s own locks. Learned 2026-11-11: the Explorer sandbox POST hung 50 s until the MySQL lock timeout.';

    /**
     * path => [calls, status]. Every getAdapter() call counts, however its
     * adapter is used next: chained, kept in a variable or a property, or
     * returned. A narrower pattern let a stored adapter through (review, dev#233).
     * Measured 2026-11-11; each left on 2026-12-30 was read and stays for the reason beside it.
     */
    private const KNOWN = [
        'packages/semitexa-api/src/Application/Db/MySQL/Repository/MachineCredentialRepository.php' => [1, 'recordUsage(): called by MachineAuthHandler alone, before the handler, so in no transaction; a use counts whatever the request does next'],
        'packages/semitexa-core/src/Container/ContainerFactory.php' => [1, 'container bootstrap, no transaction'],
        'packages/semitexa-dev/src/Application/Service/Trace/TraceGraphReader.php' => [2, 'reads the trace database, never in a transaction'],
        'packages/semitexa-ledger/src/Application/Console/Command/LedgerProbeCommand.php' => [1, 'console probe, no request transaction'],
        'packages/semitexa-ledger/src/Application/Service/LedgerBootstrap.php' => [2, 'ownership adapter taken at bootstrap'],
        'packages/semitexa-media/src/Application/Db/MySQL/Repository/MediaVariantRepository.php' => [1, 'a worker\'s lease on a variant: taken and given back in no transaction, and the other workers must see it at once'],
        'packages/semitexa-os/src/Application/Service/UpdatesReport.php' => [1, 'reads the journal of the update runner, which writes on a connection of its own'],
        'packages/semitexa-project-graph/src/Application/Service/Graph/EphemeralGraph.php' => [2, 'its own sqlite graph connection'],
        'packages/semitexa-project-graph/src/Application/Service/Support/UsesProjectGraphConnection.php' => [1, 'its own graph connection'],
        'packages/semitexa-scheduler/src/Application/Db/MySQL/Repository/ScheduledRunRepository.php' => [1, 'a worker\'s lease on a run: renewLease() is called inside a job\'s transaction, and a renewal nobody sees before the commit lets the lease run out'],
        'packages/semitexa-scheduler/src/Application/Db/MySQL/Repository/SchedulerLockRepository.php' => [1, 'a lock between workers, extended inside a job\'s transaction for the same reason'],
        'packages/semitexa-tasks/src/Application/Service/TaskStore.php' => [1, 'claimComplete(): called by TaskTicker alone, in no transaction; the other workers must see at once who announces'],
        'packages/semitexa-testing/src/Traits/RefreshesTables.php' => [1, 'test support: empties tables between tests'],
        'packages/semitexa-update/src/Application/Service/UpdateRunnerFactory.php' => [3, 'the update runner owns its connection'],
        'packages/semitexa-workflow/src/Application/Console/Command/WorkflowBackfillTenantKeyCommand.php' => [1, 'console backfill, no request transaction'],
        'src/modules/ReplicationDemo/src/Application/Service/DemoNoteStore.php' => [1, 'a page of the replication demo, reads alone'],
        'src/modules/UiPlayground/src/Application/Console/Command/SeedLeadsCommand.php' => [1, 'console seeder'],
    ];

    /** Any call, whitespace allowed wherever PHP allows it. */
    private const PATTERN = '/getAdapter\s*\(\s*\)/';

    /** In code alone: a comment saying why a repository does not use it counted as a use. */
    private static function sites(string $source): int
    {
        if (preg_match(self::PATTERN, $source) !== 1) {
            return 0;
        }
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
        }

        return (int) preg_match_all(self::PATTERN, $code);
    }

    #[Test]
    public function no_new_raw_query_runs_outside_the_callers_transaction(): void
    {
        $grown = [];
        foreach ($this->productionFiles() as $path => $source) {
            $sites = self::sites($source);
            if ($sites > (self::KNOWN[$path][0] ?? 0)) {
                $grown[] = sprintf('%s: %d (known %d)', $path, $sites, self::KNOWN[$path][0] ?? 0);
            }
        }

        self::assertSame(
            [],
            $grown,
            "Raw SQL through getAdapter() grew.\n"
            . "Use \$orm->getQueryAdapter()->execute(...): it joins the open transaction and behaves the same outside one.\n"
            . "If the statement must commit on its own whatever the caller does, record it in KNOWN with that reason.",
        );
    }

    #[Test]
    public function a_call_counts_and_a_comment_about_it_does_not(): void
    {
        self::assertSame(2, self::sites('<?php $a = $orm->getAdapter(); $orm->getAdapter /* the pool */ ()->execute($sql);'));
        self::assertSame(0, self::sites("<?php\n// getAdapter() takes its own connection\n/** not getAdapter() */\nreturn \$orm->getQueryAdapter();"));
    }

    /** An empty scan is what a clean repository looks like, so the scan has to prove it still sees the shape. */
    #[Test]
    public function the_scan_still_sees_the_repository_and_the_shape_it_counts(): void
    {
        $files = $this->productionFiles();
        self::assertGreaterThan(1000, count($files), 'the production scan found almost nothing');

        $seen = 0;
        foreach (array_keys(self::KNOWN) as $path) {
            // verify:accept-test-change the same question about the same array with the same message: isset, not assertArrayHasKey, because PHPUnit exports the whole 16 MB array on every passing assertArrayHasKey, 2.6 s per run (tk-ratchet-test-exports-a-16mb-array); it still fails when the scan misses a known path
            self::assertTrue(isset($files[$path]), "a known site is no longer scanned: {$path}");
            $seen += self::sites($files[$path]);
        }
        self::assertGreaterThan(0, $seen, 'no known site matches, so the pattern is not matching');
    }

    /** @return array<string, string> relative path => source, production code outside the ORM */
    private function productionFiles(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        // __DIR__ is packages/semitexa-dev/tests/Unit/Structure: four levels up is packages/.
        $packages = dirname(__DIR__, 4);
        $projectRoot = dirname($packages);
        $out = [];
        foreach ([$packages, $projectRoot . '/src'] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $path = str_replace($projectRoot . '/', '', $file->getPathname());
                // The ORM is where getAdapter() is defined and used on purpose.
                if (!preg_match('#(^packages/[a-z0-9-]+/src/|^src/modules/[A-Za-z0-9]+/src/)#', $path) || str_starts_with($path, 'packages/semitexa-orm/')) {
                    continue;
                }
                // Unreadable is a failure: read as empty, it would count as clean (review, dev#233).
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source, "cannot read {$path}");
                $out[$path] = $source;
            }
        }

        return $cache = $out;
    }
}
