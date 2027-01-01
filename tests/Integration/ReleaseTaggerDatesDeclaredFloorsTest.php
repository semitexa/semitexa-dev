<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Tests\Support\AnswersAsGitHub;

/**
 * The tagger dates a declared floor itself, into the tree its tag is cut from.
 *
 * Dating used to be a manual step between preflight and finalize, and the
 * tagger resets to origin/master, so a floor written but not committed was not
 * in the release. The resolver that did commit put the floor on master only:
 * measured 2026-09-22, semitexa-ssr and semitexa-webhooks were tagged with dated
 * floors while develop still read `next` and the stale constraint.
 *
 * Runs the shipped bump-packages.php in library mode, in a child process —
 * every refusal in it is an exit(), and those are exactly what is under test.
 */
final class ReleaseTaggerDatesDeclaredFloorsTest extends TestCase
{
    private const VERSION = '2026.09.23.1000';

    use AnswersAsGitHub;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-tagger-floors-' . uniqid('', true);
        mkdir($this->root . '/packages', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function git(string $dir, string $command): string
    {
        exec(sprintf('git -C %s %s 2>&1', escapeshellarg($dir), $command), $output, $exit);
        self::assertSame(0, $exit, "git {$command} failed: " . implode("\n", $output));

        return implode("\n", $output);
    }

    private function dir(string $package): string
    {
        return $this->root . '/packages/' . $package;
    }

    /**
     * A package the way the release clone holds it: master and develop on an
     * origin, develop equal to master (the release PRs are merged), checked out
     * on develop so the tagger has to move it.
     *
     * @param array<string, mixed> $composer
     * @param array<string, string> $files further files in the first commit, by name
     */
    private function package(string $package, array $composer, array $files = []): void
    {
        $dir = $this->dir($package);
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        foreach ($files as $name => $contents) {
            file_put_contents($dir . '/' . $name, $contents);
        }

        $this->git($dir, 'init -q -b master');
        $this->git($dir, 'config user.email test@example.com');
        $this->git($dir, 'config user.name Test');
        $this->git($dir, 'add -A');
        $this->git($dir, 'commit -q -m state');

        $origin = $this->root . '/origin-' . $package . '.git';
        exec(sprintf('git init -q --bare %s', escapeshellarg($origin)));
        $this->git($dir, 'remote add origin ' . escapeshellarg($origin));
        $this->git($dir, 'push -q origin master');
        $this->git($dir, 'checkout -q -b develop');
        $this->git($dir, 'push -q origin develop');
    }

    private function declaring(): void
    {
        $this->package('semitexa-ssr', [
            'name' => 'semitexa/ssr',
            'require' => ['semitexa/core' => '*'],
            'extra' => ['semitexa' => ['floors' => ['semitexa/core' => 'next']]],
        ]);
        $this->package('semitexa-core', ['name' => 'semitexa/core']);
    }

    /**
     * @param list<string> $packages the candidates of this run, by directory
     * @return array{exit: int, output: string}
     */
    private function release(array $packages, bool $noPush, bool $tag = true, string $version = self::VERSION): array
    {
        $candidates = array_map(fn (string $package): array => [
            'name' => 'semitexa/' . substr($package, strlen('semitexa-')),
            'version' => $version,
            'package_dir' => $this->dir($package),
            'composer_path' => $this->dir($package) . '/composer.json',
            'info' => [],
        ], $packages);

        $input = $this->root . '/input.json';
        file_put_contents($input, json_encode(['candidates' => $candidates, 'noPush' => $noPush, 'tag' => $tag, 'version' => $version]));

        $driver = $this->root . '/driver.php';
        file_put_contents($driver, <<<'PHP'
            <?php
            define('BUMP_PACKAGES_LIBRARY_MODE', true);
            require $argv[1];
            $in = json_decode((string) file_get_contents($argv[2]), true);
            $candidates = dateDeclaredFloors($in['candidates'], $in['version'], $in['noPush']);
            if ($in['tag']) {
                foreach ($candidates as $candidate) {
                    releaseMasterHead($candidate, $in['version'], $in['noPush']);
                }
            }
            PHP);

        $script = dirname(__DIR__, 2) . '/resources/skills/release-readiness/scripts/bump-packages.php';
        // SEMITEXA_DEV_ROOT pinned inside the fixture: the tagger syncs the
        // matching authoring checkout after a floor commit, and an inherited
        // value would point it at the real workspace.
        exec(sprintf(
            'SEMITEXA_DEV_ROOT=%s php %s %s %s 2>&1',
            escapeshellarg($this->root . '/authoring'),
            escapeshellarg($driver),
            escapeshellarg($script),
            escapeshellarg($input),
        ), $output, $exit);

        return ['exit' => $exit, 'output' => implode("\n", $output)];
    }

    /** @return array<mixed> */
    private function manifestAt(string $repo, string $revision): array
    {
        $json = json_decode($this->git($repo, 'show ' . escapeshellarg($revision . ':composer.json')), true);
        self::assertIsArray($json);

        return $json;
    }

    /** THE POINT: the tag itself carries the dated floor, with nobody running a step by hand. */
    #[Test]
    public function the_tag_carries_the_floor_the_release_dated(): void
    {
        $this->declaring();

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        $tagged = $this->manifestAt($this->root . '/origin-semitexa-ssr.git', self::VERSION);
        self::assertSame('>=2026.09.23.1000 || dev-master', $tagged['require']['semitexa/core']);
        self::assertSame(self::VERSION, $tagged['extra']['semitexa']['floors']['semitexa/core']);
    }

    /**
     * A reference page written from a source checkout says verified_against:
     * next; the release names itself there, in the tree the tag names and on
     * develop (tk-reference-stamp-ahead-of-release).
     */
    #[Test]
    public function the_tag_carries_the_reference_pages_dated_at_this_release(): void
    {
        $page = "---\ntitle: x\nverified_against: next\n---\nbody\n";
        $old = "---\ntitle: y\nverified_against: 2026.09.01.0000\n---\nbody\n";
        $this->package('semitexa-docs', ['name' => 'semitexa/docs'], ['README.md' => 'docs']);
        $dir = $this->dir('semitexa-docs');
        mkdir($dir . '/docs/en/reference', 0777, true);
        file_put_contents($dir . '/docs/en/reference/attributes-core.md', $page);
        file_put_contents($dir . '/docs/en/reference/attributes-old.md', $old);
        // A BOM before the front matter: found, dated, never shipped as next (Fable review, semitexa-dev#231).
        file_put_contents($dir . '/docs/en/reference/attributes-bom.md', "\xEF\xBB\xBF" . $page);
        $this->git($dir, 'add -A');
        $this->git($dir, 'commit -q -m pages');
        $this->git($dir, 'push -q origin develop');
        $this->git($dir, 'checkout -q master');
        $this->git($dir, 'merge -q --ff-only develop');
        $this->git($dir, 'push -q origin master');
        $this->git($dir, 'checkout -q develop');

        $result = $this->release(['semitexa-docs'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        $origin = $this->root . '/origin-semitexa-docs.git';
        foreach ([self::VERSION, 'develop'] as $revision) {
            $dated = $this->git($origin, 'show ' . escapeshellarg($revision . ':docs/en/reference/attributes-core.md'));
            self::assertStringContainsString('verified_against: ' . self::VERSION, $dated, $revision);
            self::assertStringNotContainsString('verified_against: next', $dated, $revision);
        }
        self::assertStringContainsString('verified_against: 2026.09.01.0000', $this->git($origin, 'show ' . escapeshellarg(self::VERSION . ':docs/en/reference/attributes-old.md')), 'a dated page keeps its date');
        self::assertStringContainsString('verified_against: ' . self::VERSION, $this->git($origin, 'show ' . escapeshellarg(self::VERSION . ':docs/en/reference/attributes-bom.md')), 'a BOM page is dated too');
        self::assertStringContainsString('reference page(s) verified_against: next', $result['output']);
    }

    /**
     * A floor and a next-stamped page in one package are dated in one commit,
     * and a CRLF page is found and keeps its line ending (review, semitexa-dev#231).
     */
    #[Test]
    public function a_floor_and_a_crlf_reference_page_are_dated_together(): void
    {
        $this->package('semitexa-core', ['name' => 'semitexa/core']);
        $this->package('semitexa-docs', [
            'name' => 'semitexa/docs',
            'require' => ['semitexa/core' => '*'],
            'extra' => ['semitexa' => ['floors' => ['semitexa/core' => 'next']]],
        ]);
        $dir = $this->dir('semitexa-docs');
        mkdir($dir . '/docs/en/reference', 0777, true);
        // An example in the body says next too: only the front matter's field is the stamp (review, semitexa-dev#231).
        file_put_contents($dir . '/docs/en/reference/attributes-core.md', "---\r\ntitle: x\r\nverified_against: next\r\n---\r\nbody\r\n```\r\nverified_against: next\r\n```\r\n");
        file_put_contents($dir . '/docs/en/reference/guide.md', "---\ntitle: g\nverified_against: 2026.09.01.0000\n---\n```\nverified_against: next\n```\n");
        $this->git($dir, 'add -A');
        $this->git($dir, 'commit -q -m pages');
        $this->git($dir, 'push -q origin develop');
        $this->git($dir, 'checkout -q master');
        $this->git($dir, 'merge -q --ff-only develop');
        $this->git($dir, 'push -q origin master');
        $this->git($dir, 'checkout -q develop');

        $result = $this->release(['semitexa-docs', 'semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        $origin = $this->root . '/origin-semitexa-docs.git';
        self::assertSame(self::VERSION, $this->manifestAt($origin, self::VERSION)['extra']['semitexa']['floors']['semitexa/core']);
        // shell_exec, not exec: exec trims each line's trailing whitespace, \r included.
        $page = (string) shell_exec('git -C ' . escapeshellarg($origin) . ' show ' . escapeshellarg(self::VERSION . ':docs/en/reference/attributes-core.md'));
        self::assertStringContainsString('verified_against: ' . self::VERSION . "\r\n", $page, 'dated, its CRLF kept');
        self::assertStringContainsString("```\r\nverified_against: next\r\n```", $page, 'the example in the body is left as written');
        $guide = (string) shell_exec('git -C ' . escapeshellarg($origin) . ' show ' . escapeshellarg(self::VERSION . ':docs/en/reference/guide.md'));
        self::assertStringContainsString("verified_against: 2026.09.01.0000\n", $guide, 'a page whose front matter is dated is not a next page');
    }

    /**
     * A master that moves after the release scanned it is refused before that
     * package's commit: the writer would date only what the scan saw and push
     * a commit carrying a page or floor nobody looked at (review, semitexa-dev#231).
     */
    #[Test]
    public function a_master_that_moved_after_the_scan_is_refused_before_its_commit(): void
    {
        $this->declaring();
        $this->package('semitexa-docs', ['name' => 'semitexa/docs']);
        $docs = $this->dir('semitexa-docs');
        mkdir($docs . '/docs/en', 0777, true);
        file_put_contents($docs . '/docs/en/a.md', "---\nverified_against: next\n---\n");
        $this->git($docs, 'add -A');
        $this->git($docs, 'commit -q -m page');
        $this->git($docs, 'push -q origin develop');
        $this->git($docs, 'checkout -q master');
        $this->git($docs, 'merge -q --ff-only develop');
        $this->git($docs, 'push -q origin master');
        $this->git($docs, 'checkout -q develop');

        // Another checkout lands a second next page on docs' master the moment
        // ssr (committed first) makes its release commit.
        $other = $this->root . '/other-docs';
        exec(sprintf('git clone -q %s %s 2>&1', escapeshellarg($this->root . '/origin-semitexa-docs.git'), escapeshellarg($other)));
        $this->git($other, 'config user.email test@example.com');
        $this->git($other, 'config user.name Test');
        $hook = $this->dir('semitexa-ssr') . '/.git/hooks/post-commit';
        file_put_contents($hook, "#!/bin/sh\nset -e\ncd " . escapeshellarg($other) . "\ngit checkout -q master\nprintf -- '---\\nverified_against: next\\n---\\n' > docs/en/b.md\ngit add -A\ngit commit -q -m late\ngit push -q origin master master:develop\n");
        chmod($hook, 0755);

        $result = $this->release(['semitexa-ssr', 'semitexa-core', 'semitexa-docs'], noPush: false);

        self::assertNotSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('master moved from', $result['output']);
        $docsMaster = $this->git($this->root . '/origin-semitexa-docs.git', 'log -1 --format=%s master');
        self::assertSame('late', $docsMaster, 'no release commit reached docs: the page b.md stays to be dated by a re-run');
    }

    /** And develop has it too — the half the old master-only commit left behind. */
    #[Test]
    public function develop_carries_the_floor_as_well_as_master(): void
    {
        $this->declaring();

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        $origin = $this->root . '/origin-semitexa-ssr.git';
        self::assertSame(
            $this->git($origin, 'rev-parse master'),
            $this->git($origin, 'rev-parse develop'),
            'the floor commit is made on develop and master is fast-forwarded to it',
        );
        self::assertSame(
            '>=2026.09.23.1000 || dev-master',
            $this->manifestAt($origin, 'develop')['require']['semitexa/core'],
        );
    }

    /**
     * --no-push is how the release is rehearsed, so it must tag what a real run
     * would: the floor commit exists only locally, and resetting to origin/master
     * before tagging would take it back out.
     */
    #[Test]
    public function a_rehearsal_tags_the_local_floor_commit_and_publishes_nothing(): void
    {
        $this->declaring();

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: true);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(
            '>=2026.09.23.1000 || dev-master',
            $this->manifestAt($this->dir('semitexa-ssr'), self::VERSION)['require']['semitexa/core'],
        );
        self::assertSame(
            'next',
            $this->manifestAt($this->root . '/origin-semitexa-ssr.git', 'master')['extra']['semitexa']['floors']['semitexa/core'],
            'nothing reaches origin in a rehearsal',
        );
    }

    /**
     * A run filtered to one package cannot date a floor against a provider it is
     * not tagging — and refuses before committing anything, so no tree is left
     * half-dated.
     */
    #[Test]
    public function a_provider_outside_this_run_is_refused_before_any_commit(): void
    {
        $this->declaring();
        $before = $this->git($this->root . '/origin-semitexa-ssr.git', 'rev-parse master');

        $result = $this->release(['semitexa-ssr'], noPush: false);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('semitexa/core is not being tagged', $result['output']);
        self::assertSame($before, $this->git($this->root . '/origin-semitexa-ssr.git', 'rev-parse master'));
        self::assertSame('', $this->git($this->dir('semitexa-ssr'), 'tag --list'));
    }

    /**
     * Develop carrying work master does not have cannot be fast-forwarded; a
     * merge here would publish unreviewed commits under a message about floors.
     */
    #[Test]
    public function develop_ahead_of_master_is_refused_without_a_tag(): void
    {
        $this->declaring();
        $ssr = $this->dir('semitexa-ssr');
        file_put_contents($ssr . '/README.md', "unreviewed\n");
        $this->git($ssr, 'add README.md');
        $this->git($ssr, 'commit -q -m unreviewed');
        $this->git($ssr, 'push -q origin develop');

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('develop contains commits that are not in origin/master', $result['output']);
        self::assertSame('', $this->git($ssr, 'tag --list'));
        self::assertSame(
            'next',
            $this->manifestAt($this->root . '/origin-semitexa-ssr.git', 'master')['extra']['semitexa']['floors']['semitexa/core'],
        );
    }

    /**
     * Every refusal comes before the first commit. With two packages to date
     * and the SECOND one refused, the first must not have pushed a floor dated
     * at a release that is then never cut.
     */
    #[Test]
    public function a_refusal_on_any_package_comes_before_the_first_commit(): void
    {
        $this->declaring();
        $this->package('semitexa-os', [
            'name' => 'semitexa/os',
            'require' => ['semitexa/core' => '*'],
            'extra' => ['semitexa' => ['floors' => ['semitexa/core' => 'next']]],
        ]);
        $os = $this->dir('semitexa-os');
        file_put_contents($os . '/README.md', "unreviewed\n");
        $this->git($os, 'add README.md');
        $this->git($os, 'commit -q -m unreviewed');
        $this->git($os, 'push -q origin develop');

        $result = $this->release(['semitexa-ssr', 'semitexa-os', 'semitexa-core'], noPush: false);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('develop contains commits that are not in origin/master', $result['output']);
        $origin = $this->root . '/origin-semitexa-ssr.git';
        self::assertSame('next', $this->manifestAt($origin, 'master')['extra']['semitexa']['floors']['semitexa/core']);
        self::assertSame('next', $this->manifestAt($origin, 'develop')['extra']['semitexa']['floors']['semitexa/core']);
    }

    /**
     * The scan's origin/master can be stale by the time floors are read. A
     * declaration that reached master after it must still be dated — and the
     * tag must be cut from that master, not the stale one.
     */
    #[Test]
    public function a_declaration_that_reached_master_after_the_scan_is_dated(): void
    {
        $this->package('semitexa-ssr', ['name' => 'semitexa/ssr', 'require' => ['semitexa/core' => '*']]);
        $this->package('semitexa-core', ['name' => 'semitexa/core']);

        $other = $this->root . '/other-ssr';
        exec(sprintf('git clone -q %s %s 2>&1', escapeshellarg($this->root . '/origin-semitexa-ssr.git'), escapeshellarg($other)));
        $this->git($other, 'config user.email test@example.com');
        $this->git($other, 'config user.name Test');
        file_put_contents($other . '/composer.json', json_encode([
            'name' => 'semitexa/ssr',
            'require' => ['semitexa/core' => '*'],
            'extra' => ['semitexa' => ['floors' => ['semitexa/core' => 'next']]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        $this->git($other, 'commit -q -am declare');
        $this->git($other, 'push -q origin HEAD:master HEAD:develop');

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(
            '>=2026.09.23.1000 || dev-master',
            $this->manifestAt($this->root . '/origin-semitexa-ssr.git', self::VERSION)['require']['semitexa/core'],
        );
    }

    /**
     * develop and master go to the remote together or not at all. A push that
     * moved develop and then failed on master left the release commit on
     * origin/develop only, and the next run refused the package as
     * "develop ahead of master" instead of retrying.
     */
    #[Test]
    public function a_rejected_master_push_leaves_develop_unmoved_too(): void
    {
        $this->declaring();
        $origin = $this->root . '/origin-semitexa-ssr.git';
        $developBefore = $this->git($origin, 'rev-parse develop');
        $masterBefore = $this->git($origin, 'rev-parse master');
        // Server side, and master only. A client-side pre-push hook aborts the
        // whole push before any ref is sent, --atomic or not, so it could not
        // tell the two apart; an update hook rejects one ref and lets the rest
        // through unless the push is atomic.
        $hook = $origin . '/hooks/update';
        file_put_contents($hook, "#!/bin/sh\n[ \"\$1\" = refs/heads/master ] && exit 1\nexit 0\n");
        chmod($hook, 0755);

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertNotSame(0, $result['exit'], $result['output']);
        self::assertSame($masterBefore, $this->git($origin, 'rev-parse master'));
        self::assertSame($developBefore, $this->git($origin, 'rev-parse develop'), 'develop moved without master');
    }

    /**
     * The floor commit reaches the authoring checkout too. Without the sync a
     * clean checkout kept `"next"`, and its next push proposed the floor again.
     */
    #[Test]
    public function the_authoring_checkout_receives_the_dated_floor(): void
    {
        $this->declaring();
        $authoring = $this->root . '/authoring/packages/semitexa-ssr';
        mkdir(dirname($authoring), 0777, true);
        exec(sprintf('git clone -q -b develop %s %s 2>&1', escapeshellarg($this->root . '/origin-semitexa-ssr.git'), escapeshellarg($authoring)));

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        $origin = $this->root . '/origin-semitexa-ssr.git';
        self::assertSame($this->git($origin, 'rev-parse develop'), $this->git($authoring, 'rev-parse develop'));
        self::assertSame(
            '>=2026.09.23.1000 || dev-master',
            json_decode((string) file_get_contents($authoring . '/composer.json'), true)['require']['semitexa/core'],
        );
    }

    /**
     * The sync fast-forwards or leaves the branch alone. An authoring checkout
     * holding an unpushed commit used to be reset to origin, and the commit was
     * gone from the branch although the release succeeded.
     */
    #[Test]
    public function an_unpushed_authoring_commit_survives_the_sync(): void
    {
        $this->declaring();
        $authoring = $this->root . '/authoring/packages/semitexa-ssr';
        mkdir(dirname($authoring), 0777, true);
        exec(sprintf('git clone -q -b develop %s %s 2>&1', escapeshellarg($this->root . '/origin-semitexa-ssr.git'), escapeshellarg($authoring)));
        $this->git($authoring, 'config user.email test@example.com');
        $this->git($authoring, 'config user.name Test');
        file_put_contents($authoring . '/WIP.md', "unpushed\n");
        $this->git($authoring, 'add WIP.md');
        $this->git($authoring, 'commit -q -m wip');
        $wip = $this->git($authoring, 'rev-parse HEAD');

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame($wip, $this->git($authoring, 'rev-parse develop'));
        self::assertStringContainsString('left it as it is', $result['output']);
    }

    /** No declaration, no commit: the tag lands on master exactly as it was. */
    #[Test]
    public function a_package_without_a_declaration_is_tagged_as_it_stands(): void
    {
        $this->package('semitexa-core', ['name' => 'semitexa/core']);
        $origin = $this->root . '/origin-semitexa-core.git';
        $before = $this->git($origin, 'rev-parse master');

        $result = $this->release(['semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame($before, $this->git($origin, 'rev-parse master'));
        self::assertSame($before, $this->git($origin, 'rev-list -n 1 ' . self::VERSION));
    }

    private const CHANGELOG = <<<'MD'
        # Changelog

        ## Unreleased

        ### Changed
        - **A consumer can see this.**

        ## 2026.09.22.1020 — 2026-09-22

        ### Added
        - Older entry.

        MD;

    /**
     * The Unreleased entry is renamed to the release in the tree the tag names —
     * core's Content-Type note shipped twice labelled Unreleased, and the update
     * flow skips that label, so nobody upgrading was shown it.
     */
    #[Test]
    public function the_tag_carries_the_changelog_stamped_with_its_version(): void
    {
        $this->package('semitexa-core', ['name' => 'semitexa/core'], ['CHANGELOG.md' => self::CHANGELOG]);
        $origin = $this->root . '/origin-semitexa-core.git';

        $result = $this->release(['semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        $tagged = $this->git($origin, 'show ' . escapeshellarg(self::VERSION . ':CHANGELOG.md'));
        self::assertStringNotContainsString('## Unreleased', $tagged);
        self::assertStringContainsString("## 2026.09.23.1000 — 2026-09-23\n\n### Changed\n- **A consumer can see this.**", $tagged);
        self::assertStringContainsString('## 2026.09.22.1020 — 2026-09-22', $tagged, 'older sections are untouched');
        self::assertSame($this->git($origin, 'rev-parse master'), $this->git($origin, 'rev-parse develop'));
        self::assertSame('Stamp the changelog at ' . self::VERSION, $this->git($origin, 'log -1 --format=%s master'));
    }

    /** Floors and changelog land in ONE release commit, so the tag names both. */
    #[Test]
    public function floors_and_changelog_share_one_release_commit(): void
    {
        $this->package('semitexa-ssr', [
            'name' => 'semitexa/ssr',
            'require' => ['semitexa/core' => '*'],
            'extra' => ['semitexa' => ['floors' => ['semitexa/core' => 'next']]],
        ], ['CHANGELOG.md' => self::CHANGELOG]);
        $this->package('semitexa-core', ['name' => 'semitexa/core']);
        $origin = $this->root . '/origin-semitexa-ssr.git';
        $before = $this->git($origin, 'rev-parse master');

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame($before, $this->git($origin, 'rev-parse ' . self::VERSION . '~1'), 'exactly one release commit');
        self::assertSame(self::VERSION, $this->manifestAt($origin, self::VERSION)['extra']['semitexa']['floors']['semitexa/core']);
        $tagged = $this->git($origin, 'show ' . escapeshellarg(self::VERSION . ':CHANGELOG.md'));
        self::assertStringNotContainsString('## Unreleased', $tagged);
        // Positive too: an empty or truncated file would satisfy the line above.
        self::assertStringContainsString("## 2026.09.23.1000 — 2026-09-23\n\n### Changed\n- **A consumer can see this.**", $tagged);
    }

    /** An empty Unreleased section is not an entry: no commit, tag as it stands. */
    #[Test]
    public function an_empty_unreleased_section_is_not_stamped(): void
    {
        $this->package('semitexa-core', ['name' => 'semitexa/core'], [
            'CHANGELOG.md' => "# Changelog\n\n## Unreleased\n\n## 2026.09.22.1020 — 2026-09-22\n\n- Older.\n",
        ]);
        $origin = $this->root . '/origin-semitexa-core.git';
        $before = $this->git($origin, 'rev-parse master');

        $result = $this->release(['semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame($before, $this->git($origin, 'rev-list -n 1 ' . self::VERSION));
    }

    /** A rehearsal stamps the local commit it tags and publishes nothing. */
    #[Test]
    public function a_rehearsal_stamps_locally_and_publishes_nothing(): void
    {
        $this->package('semitexa-core', ['name' => 'semitexa/core'], ['CHANGELOG.md' => self::CHANGELOG]);

        $result = $this->release(['semitexa-core'], noPush: true);

        self::assertSame(0, $result['exit'], $result['output']);
        $local = $this->git($this->dir('semitexa-core'), 'show ' . escapeshellarg(self::VERSION . ':CHANGELOG.md'));
        self::assertStringNotContainsString('## Unreleased', $local);
        self::assertStringContainsString("## 2026.09.23.1000 — 2026-09-23\n\n### Changed\n- **A consumer can see this.**", $local);
        self::assertStringContainsString(
            '## Unreleased',
            $this->git($this->root . '/origin-semitexa-core.git', 'show master:CHANGELOG.md'),
            'nothing reaches origin in a rehearsal',
        );
    }

    /**
     * A run filtered to one package leaves the skeletons pinning the old set, so
     * its tag reaches no consumer: six such cuts on 2026-09-22 said nothing. The
     * notice names the recovery that works, for every skeleton of the clone.
     */
    #[Test]
    public function a_filtered_run_says_the_skeletons_were_left_behind(): void
    {
        $driver = $this->root . '/notice.php';
        file_put_contents($driver, <<<'PHP'
            <?php
            define('BUMP_PACKAGES_LIBRARY_MODE', true);
            require $argv[1];
            echo json_encode([
                'filtered' => skeletonsLeftBehindNotice('semitexa/ssr', ['semitexa/core', 'semitexa/ultimate', 'semitexa/essential']),
                'without essential' => skeletonsLeftBehindNotice('semitexa/ssr', ['semitexa/core', 'semitexa/ultimate']),
                'unfiltered' => skeletonsLeftBehindNotice(null, ['semitexa/ultimate']),
                'ultimate' => skeletonsLeftBehindNotice('semitexa/ultimate', ['semitexa/ultimate']),
            ]);
            PHP);
        $script = dirname(__DIR__, 2) . '/resources/skills/release-readiness/scripts/bump-packages.php';
        exec(sprintf('php %s %s 2>&1', escapeshellarg($driver), escapeshellarg($script)), $output, $exit);

        self::assertSame(0, $exit, implode("\n", $output));
        $notice = json_decode(implode("\n", $output), true);
        self::assertIsArray($notice);
        self::assertIsString($notice['filtered']);
        self::assertStringContainsString('NOT re-pinned: semitexa/essential, semitexa/ultimate', $notice['filtered']);
        self::assertStringContainsString('filtered to semitexa/ssr', $notice['filtered']);
        self::assertStringContainsString('an unfiltered cut', $notice['filtered']);
        self::assertMatchesRegularExpression('#bump-packages\.php semitexa/essential .*\n.*bump-packages\.php semitexa/ultimate #', $notice['filtered'], 'both, ultimate last');
        self::assertIsString($notice['without essential']);
        self::assertStringContainsString('bump-packages.php semitexa/ultimate', $notice['without essential']);
        self::assertStringNotContainsString('semitexa/essential', $notice['without essential'], 'a clone without it is not sent to a command that fails');
        self::assertNull($notice['unfiltered']);
        self::assertNull($notice['ultimate']);
    }

    /**
     * The whole script, not the function alone: it was once handed a list the
     * filter had already emptied, and the notice was never printed (review, dev#441).
     */
    #[Test]
    public function the_notice_is_printed_by_a_filtered_run_and_again_after_its_tags(): void
    {
        $this->package('semitexa-core', ['name' => 'semitexa/core']);
        foreach (['ultimate', 'essential'] as $skeleton) {
            $this->package('semitexa-' . $skeleton, ['name' => 'semitexa/' . $skeleton, 'require' => ['semitexa/core' => '2026.09.01.1000']]);
        }

        $preview = $this->script('semitexa/core --dry-run');
        self::assertSame(1, substr_count($preview, 'NOT re-pinned: semitexa/essential, semitexa/ultimate'), $preview);

        $cut = $this->script('semitexa/core --no-push --yes');
        self::assertStringContainsString('Released 1 package(s)', $cut);
        self::assertSame(2, substr_count($cut, 'NOT re-pinned: semitexa/essential, semitexa/ultimate'), $cut);
        self::assertGreaterThan(strpos($cut, 'Released 1 package(s)'), strrpos($cut, 'NOT re-pinned'), 'the second time after the tags, where it is read');
        self::assertStringNotContainsString('Warning', $cut);

        $whole = $this->script('--no-push --yes', '2026.09.23.1100');
        self::assertStringContainsString('Released 2 package(s)', $whole, 'both skeletons, pinned to the tag of the cut before');
        self::assertStringNotContainsString('NOT re-pinned', $whole);
        self::assertStringNotContainsString('Warning', $whole);
    }

    /** The public reads them, and the machine's git settings may hold an address that is not for it. */
    #[Test]
    public function what_a_release_creates_is_signed_with_the_private_address_of_its_github_account(): void
    {
        $this->declaring();
        $this->package('semitexa-ultimate', ['name' => 'semitexa/ultimate', 'require' => ['semitexa/ssr' => '2026.09.01.1000', 'semitexa/core' => '2026.09.01.1000']]);

        $this->script('--no-push --yes');

        $signed = 'Cut Er <4242+cut-er@users.noreply.github.com>';
        foreach (['ssr' => 'Date the declared', 'ultimate' => 'Pin internal'] as $package => $subject) {
            $clone = $this->dir('semitexa-' . $package);
            self::assertStringStartsWith("{$signed}|{$signed}|{$subject}", $this->git($clone, 'log -1 --format="%an <%ae>|%cn <%ce>|%s" ' . self::VERSION));
            self::assertSame($signed, $this->git($clone, 'for-each-ref --format="%(taggername) %(taggeremail)" refs/tags/' . self::VERSION));
        }
        self::assertSame('test@example.com', $this->git($this->dir('semitexa-ssr'), 'config user.email'), 'the settings of the repository stay');
    }

    /** Else the release would be signed with whatever the machine's git says. */
    #[Test]
    public function a_release_nobody_can_sign_stops_before_its_first_commit(): void
    {
        $this->declaring();
        // The scan moves a local master that is behind: that is a change too.
        $this->git($this->dir('semitexa-ssr'), 'checkout -q master');
        $this->git($this->dir('semitexa-ssr'), 'commit -q --allow-empty -m later');
        $this->git($this->dir('semitexa-ssr'), 'push -q origin master');
        $this->git($this->dir('semitexa-ssr'), 'reset -q --hard HEAD~1');
        $before = $this->git($this->dir('semitexa-ssr'), 'for-each-ref');

        $said = $this->script('--no-push --yes', account: null, exit: 1);

        self::assertStringContainsString('gh auth status', $said);
        self::assertSame($before, $this->git($this->dir('semitexa-ssr'), 'for-each-ref'));
        self::assertSame('', $this->git($this->dir('semitexa-ssr'), 'status --porcelain'));
        self::assertSame('', $this->git($this->dir('semitexa-core'), 'tag --points-at HEAD'));
    }

    /** The shipped script over this test's clone: a copy whose pinned release root is the fixture. */
    private function script(string $arguments, string $version = self::VERSION, ?string $account = '{"id":4242,"login":"cut-er","name":"Cut Er"}', int $exit = 0): string
    {
        $scripts = $this->root . '/scripts';
        if (!is_dir($scripts)) {
            mkdir($scripts);
            foreach (glob(dirname(__DIR__, 2) . '/resources/skills/release-readiness/scripts/*.php') ?: [] as $file) {
                copy($file, $scripts . '/' . basename($file));
            }
            $pinned = '$expectedRootDir = \'/home/taras/Documents/Projects/semitexa.rls\';';
            $script = (string) file_get_contents($scripts . '/bump-packages.php');
            self::assertSame(1, substr_count($script, $pinned));
            file_put_contents($scripts . '/bump-packages.php', str_replace($pinned, '$expectedRootDir = ' . var_export($this->root, true) . ';', $script));
        }
        exec(sprintf(
            // No token: a run that pushes would ask the real Packagist, and wait for it.
            'PACKAGIST_API_TOKEN= PATH=%s RELEASE_ROOT=%s SEMITEXA_DEV_ROOT=%s RELEASE_VERSION=%s php -d display_errors=1 -d error_reporting=-1 %s %s 2>&1',
            escapeshellarg($this->pathWithGitHub($this->root, $account)),
            escapeshellarg($this->root),
            escapeshellarg($this->root . '/authoring'),
            escapeshellarg($version),
            escapeshellarg($scripts . '/bump-packages.php'),
            $arguments,
        ), $output, $ended);
        self::assertSame($exit, $ended, implode("\n", $output));

        return implode("\n", $output);
    }

    /** A beta cut carries a channel suffix; the stamp must accept it, not crash the preview. */
    #[Test]
    public function a_beta_cut_stamps_the_changelog_too(): void
    {
        $this->package('semitexa-core', ['name' => 'semitexa/core'], ['CHANGELOG.md' => self::CHANGELOG]);

        $result = $this->release(['semitexa-core'], noPush: false, version: '2026.09.23.1000-beta');

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString(
            '## 2026.09.23.1000-beta — 2026-09-23',
            $this->git($this->root . '/origin-semitexa-core.git', 'show ' . escapeshellarg('2026.09.23.1000-beta:CHANGELOG.md')),
        );
    }

    /** PackageChangelogReader splits on \R, so a CRLF file must be stamped, not skipped. */
    #[Test]
    public function a_crlf_changelog_is_stamped(): void
    {
        $this->package('semitexa-core', ['name' => 'semitexa/core'], [
            'CHANGELOG.md' => str_replace("\n", "\r\n", self::CHANGELOG),
        ]);

        $result = $this->release(['semitexa-core'], noPush: false);

        self::assertSame(0, $result['exit'], $result['output']);
        // shell_exec, not the git() helper: exec() drops each line's trailing \r.
        $tagged = (string) shell_exec(sprintf(
            'git -C %s show %s',
            escapeshellarg($this->root . '/origin-semitexa-core.git'),
            escapeshellarg(self::VERSION . ':CHANGELOG.md'),
        ));
        self::assertStringNotContainsString('## Unreleased', $tagged);
        self::assertStringContainsString("## 2026.09.23.1000 — 2026-09-23\r\n", $tagged);
    }

    /**
     * Two Unreleased sections cannot be stamped as one, and the refusal must
     * come before ANY package is committed — here the other package has a
     * floor to date, and origin must not move.
     */
    #[Test]
    public function two_unreleased_sections_are_refused_before_any_commit(): void
    {
        $this->declaring();
        file_put_contents($this->dir('semitexa-core') . '/CHANGELOG.md', "# Changelog\n\n## Unreleased\n\n## Unreleased\n\n- b\n");
        $this->git($this->dir('semitexa-core'), 'add CHANGELOG.md');
        $this->git($this->dir('semitexa-core'), 'commit -q -m changelog');
        $this->git($this->dir('semitexa-core'), 'push -q origin develop');
        $this->git($this->dir('semitexa-core'), 'push -q origin develop:master');
        $ssrBefore = $this->git($this->root . '/origin-semitexa-ssr.git', 'rev-parse master');

        $result = $this->release(['semitexa-ssr', 'semitexa-core'], noPush: false);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('2 "## Unreleased" sections', $result['output']);
        self::assertSame($ssrBefore, $this->git($this->root . '/origin-semitexa-ssr.git', 'rev-parse master'), 'no floor pushed');
    }
}
