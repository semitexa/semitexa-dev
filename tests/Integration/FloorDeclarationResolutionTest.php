<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Tests\Support\AnswersAsGitHub;

/**
 * An author declares WHICH dependency needs a floor; the release writes WHEN.
 *
 * A floor is a guess about a date until the tag exists, and the guess goes stale
 * the moment a release slips — measured 2026-09-16, when semitexa/os floored
 * semitexa/prompt at the day the author expected the cut, review ran a day past
 * it, and preflight died on "that tag is not in semitexa-prompt".
 *
 * Run against the shipped script through its RELEASE_ROOT seam, so this tests
 * what the release actually executes rather than a copy of its rule.
 */
final class FloorDeclarationResolutionTest extends TestCase
{
    use AnswersAsGitHub;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-floors-' . uniqid('', true);
        mkdir($this->root . '/packages/semitexa-ssr', 0777, true);
        mkdir($this->root . '/packages/semitexa-core', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function git(string $dir, string $command): void
    {
        exec(sprintf('git -C %s %s 2>&1', escapeshellarg($dir), $command), $output, $exit);
        self::assertSame(0, $exit, "git {$command} failed: " . implode("\n", (array) $output));
    }

    /** A git hook, as the only seam that runs inside the script's own git calls. */
    private function hook(string $package, string $name, string $body): void
    {
        $path = $this->root . '/packages/' . $package . '/.git/hooks/' . $name;
        file_put_contents($path, $body . PHP_EOL);
        chmod($path, 0755);
    }

    /**
     * A package checkout, released or not.
     *
     * The release set is DERIVED from "master HEAD carries no release tag", the
     * same rule the tagger uses, so a fixture of plain directories would test a
     * different script than the one that runs.
     */
    private function checkout(string $name, bool $alreadyReleased): void
    {
        $dir = $this->root . '/packages/' . $name;
        $this->git($dir, 'init -q -b master');
        $this->git($dir, 'config user.email test@example.com');
        $this->git($dir, 'config user.name Test');
        $this->git($dir, 'add -A');
        $this->git($dir, 'commit -q -m state');

        if ($alreadyReleased) {
            $this->git($dir, 'tag 2026.09.17.1037');
        }
    }

    /**
     * @param array<string, mixed> $composer
     * @param bool $providerIsBeingTagged false leaves semitexa/core already released
     */
    private function writePackage(array $composer, bool $providerIsBeingTagged = true): void
    {
        file_put_contents(
            $this->root . '/packages/semitexa-ssr/composer.json',
            json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL,
        );
        file_put_contents(
            $this->root . '/packages/semitexa-core/composer.json',
            json_encode(['name' => 'semitexa/core'], JSON_PRETTY_PRINT) . PHP_EOL,
        );

        $this->checkout('semitexa-ssr', false);
        $this->checkout('semitexa-core', !$providerIsBeingTagged);
    }

    /** @return array{exit: int, output: string} */
    private function resolve(string $mode, string $version = '', string $set = '', bool $signedIn = true): array
    {
        $script = dirname(__DIR__, 2) . '/resources/skills/release-readiness/scripts/release-resolve-floors.php';

        $command = sprintf(
            'PATH=%s RELEASE_ROOT=%s RELEASE_VERSION=%s RELEASE_SET=%s php %s %s 2>&1',
            escapeshellarg($signedIn ? $this->pathWithGitHub($this->root) : $this->pathWithGitHub($this->root, null)),
            escapeshellarg($this->root),
            escapeshellarg($version),
            escapeshellarg($set),
            escapeshellarg($script),
            $mode,
        );

        $output = [];
        $exit = 0;
        exec($command, $output, $exit);

        return ['exit' => $exit, 'output' => implode("\n", $output)];
    }

    /** @return array<string, mixed> */
    private function readPackage(): array
    {
        $json = json_decode((string) file_get_contents($this->root . '/packages/semitexa-ssr/composer.json'), true);
        self::assertIsArray($json);

        return $json;
    }

    /** @return array<string, mixed> */
    private function declaringPackage(): array
    {
        return [
            'name' => 'semitexa/ssr',
            'require' => ['semitexa/core' => '*'],
            'extra' => ['semitexa' => ['floors' => ['semitexa/core' => 'next']]],
        ];
    }

    /**
     * THE POINT OF THE WHOLE THING: the version is written once, by the release,
     * and the declaration records what it resolved to.
     */
    #[Test]
    public function the_release_dates_a_declared_floor(): void
    {
        $this->writePackage($this->declaringPackage());

        $result = $this->resolve('--confirm', '2026.09.18.1500');

        self::assertSame(0, $result['exit'], $result['output']);

        $composer = $this->readPackage();
        self::assertSame('>=2026.09.18.1500 || dev-master', $composer['require']['semitexa/core']);
        self::assertSame('2026.09.18.1500', $composer['extra']['semitexa']['floors']['semitexa/core']);
    }

    /**
     * `|| dev-master` is not decoration. Packages are developed as path
     * repositories, where composer takes the version from the branch, and a
     * branch version satisfies no date floor — so a floor without the escape
     * makes the workspace uninstallable while protecting nobody.
     */
    #[Test]
    public function the_written_floor_admits_the_local_checkout(): void
    {
        $this->writePackage($this->declaringPackage());

        $this->resolve('--confirm', '2026.09.18.1500');

        self::assertStringContainsString('|| dev-master', $this->readPackage()['require']['semitexa/core']);
    }

    /** Resolving twice is a no-op: `next` means the cut it was resolved in, not the newest one. */
    #[Test]
    public function a_dated_floor_is_not_moved_by_the_next_release(): void
    {
        $this->writePackage($this->declaringPackage());
        $this->resolve('--confirm', '2026.09.18.1500');

        $result = $this->resolve('--check', '2026.09.19.0900');

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame('>=2026.09.18.1500 || dev-master', $this->readPackage()['require']['semitexa/core']);
    }

    /**
     * A dependency that is not being tagged cannot have grown the API the floor
     * is for, so the declaration is an authoring mistake. Resolving it anyway
     * would write a floor at a version that says nothing about the class or
     * method it was meant to guard.
     */
    #[Test]
    public function a_floor_on_a_package_outside_the_release_set_is_refused(): void
    {
        $this->writePackage($this->declaringPackage(), providerIsBeingTagged: false);

        $result = $this->resolve('--confirm', '2026.09.18.1500');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('is not being tagged', $result['output']);
        self::assertSame('*', $this->readPackage()['require']['semitexa/core'], 'a refused resolution writes nothing');
    }

    /**
     * Preflight runs --check as a soft stage, and a soft stage that exits
     * non-zero fails the whole preflight — before the finalize step that dates
     * the floor. So a pending declaration finalize CAN date is reported, not
     * failed.
     */
    #[Test]
    public function check_reports_a_pending_declaration_without_failing_preflight(): void
    {
        $this->writePackage($this->declaringPackage());

        $result = $this->resolve('--check', '2026.09.18.1500');

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('finalize will date them', $result['output']);
        self::assertSame('*', $this->readPackage()['require']['semitexa/core'], 'check changes nothing');
    }

    /** A declaration finalize can NOT date still fails the check. */
    #[Test]
    public function check_still_fails_on_a_provider_outside_the_release_set(): void
    {
        $this->writePackage($this->declaringPackage(), providerIsBeingTagged: false);

        $result = $this->resolve('--check', '2026.09.18.1500');

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('is not being tagged', $result['output']);
    }

    /**
     * A floor on a dependency the package only needs for development stays in
     * require-dev. Writing it into require handed every consumer a production
     * dependency the package never had.
     */
    #[Test]
    public function a_dev_only_dependency_is_floored_in_require_dev(): void
    {
        $this->writePackage([
            'name' => 'semitexa/ssr',
            'require-dev' => ['semitexa/core' => '*'],
            'extra' => ['semitexa' => ['floors' => ['semitexa/core' => 'next']]],
        ]);

        $result = $this->resolve('--confirm', '2026.09.18.1500');

        self::assertSame(0, $result['exit'], $result['output']);
        $package = $this->readPackage();
        self::assertSame('>=2026.09.18.1500 || dev-master', $package['require-dev']['semitexa/core']);
        self::assertArrayNotHasKey('require', $package, 'no production dependency was invented');
    }

    /**
     * And on develop, where there is no version yet, the same state is reported
     * as what it is rather than resolved to something invented.
     */
    #[Test]
    public function without_a_release_version_it_says_so_and_writes_nothing(): void
    {
        $this->writePackage($this->declaringPackage());

        $result = $this->resolve('--check');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('RELEASE_VERSION is not set', $result['output']);
        self::assertSame('*', $this->readPackage()['require']['semitexa/core']);
    }

    /** A tree with nothing declared is silent and successful. */
    #[Test]
    public function a_package_that_declares_no_floor_is_left_alone(): void
    {
        $this->writePackage(['name' => 'semitexa/ssr', 'require' => ['semitexa/core' => '*']]);

        $result = $this->resolve('--check', '2026.09.18.1500');

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame('*', $this->readPackage()['require']['semitexa/core']);
    }

    /**
     * WRITING THE FLOOR IS NOT LANDING IT. bump-packages.php tags each package
     * after `git reset --hard origin/master`, so an edit left in the working
     * tree is discarded before the tag: the release ships the old constraint
     * while the operator watched the new one being written.
     */
    #[Test]
    public function writing_without_committing_says_the_edit_will_not_survive(): void
    {
        $this->writePackage($this->declaringPackage());

        $result = $this->resolve('--confirm', '2026.09.18.1500');

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('NOT COMMITTED', $result['output']);
        self::assertStringContainsString('reset --hard origin/master', $result['output']);
    }

    /** With --commit the floor reaches origin/master, which is where the tag is cut from. */
    #[Test]
    public function commit_puts_the_resolved_floor_on_origin_master(): void
    {
        $this->writePackage($this->declaringPackage());

        $remote = $this->root . '/origin-ssr.git';
        exec(sprintf('git init -q --bare %s', escapeshellarg($remote)));
        $this->git($this->root . '/packages/semitexa-ssr', 'remote add origin ' . escapeshellarg($remote));
        $this->git($this->root . '/packages/semitexa-ssr', 'push -q origin HEAD:master');

        $result = $this->resolve('--confirm --commit', '2026.09.18.1500');

        self::assertSame(0, $result['exit'], $result['output']);

        $onRemote = shell_exec(sprintf(
            'git -C %s show master:composer.json 2>/dev/null',
            escapeshellarg($remote),
        ));
        $composer = json_decode((string) $onRemote, true);

        self::assertIsArray($composer);
        self::assertSame(
            '>=2026.09.18.1500 || dev-master',
            $composer['require']['semitexa/core'],
            'the tagger resets to origin/master, so this is the only copy that counts',
        );
        $signed = 'Cut Er <4242+cut-er@users.noreply.github.com>';
        self::assertSame("{$signed}|{$signed}", trim((string) shell_exec(sprintf('git -C %s log -1 --format="%%an <%%ae>|%%cn <%%ce>" master', escapeshellarg($remote)))), 'never the address of the machine');
    }

    #[Test]
    public function commit_without_a_github_account_to_sign_it_writes_nothing(): void
    {
        $this->writePackage($this->declaringPackage());
        $this->withRemote();

        $result = $this->resolve('--confirm --commit', '2026.09.18.1500', signedIn: false);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('gh auth status', $result['output']);
        self::assertSame($this->declaringPackage(), $this->readPackage());
    }

    /**
     * And it refuses to commit anywhere but master: the tag is cut from master,
     * so a commit on another branch is not in the release however green it looks.
     */
    #[Test]
    public function commit_refuses_a_checkout_that_is_not_on_master(): void
    {
        $this->writePackage($this->declaringPackage());
        $this->git($this->root . '/packages/semitexa-ssr', 'checkout -q -b develop');

        $result = $this->resolve('--confirm --commit', '2026.09.18.1500');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('not master', $result['output']);
    }

    /**
     * The set of packages being tagged is DERIVED — "master HEAD carries no
     * release tag", the same rule the tagger uses. It was an environment
     * variable nothing set, so the empty value meant "assume everything is being
     * released" and the refusal above could never fire.
     */
    #[Test]
    public function the_release_set_is_derived_rather_than_assumed(): void
    {
        $this->writePackage($this->declaringPackage(), providerIsBeingTagged: false);

        $result = $this->resolve('--confirm', '2026.09.18.1500');

        self::assertSame(1, $result['exit'], 'core carries a tag on HEAD, so it is not being released');
        self::assertStringContainsString('semitexa/core is not being tagged', $result['output']);
    }

    /**
     * A commit that carries somebody else's work to master.
     *
     * `git add composer.json` would stage an unrelated edit to the same file
     * along with the floor, and an unrestricted `git commit` would sweep in
     * anything already in the index. Both reach master, where the tag is cut.
     */
    #[Test]
    public function a_dirty_repository_is_refused_before_anything_is_written(): void
    {
        $this->writePackage($this->declaringPackage());
        $this->withRemote();

        file_put_contents($this->root . '/packages/semitexa-ssr/UNRELATED.md', "someone else's work\n");
        $this->git($this->root . '/packages/semitexa-ssr', 'add -A');

        $result = $this->resolve('--confirm --commit', '2026.09.18.1500');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('uncommitted changes', $result['output']);
        self::assertSame(
            'next',
            $this->readPackage()['extra']['semitexa']['floors']['semitexa/core'],
            'refusing before the first write is what leaves nothing behind',
        );
    }

    /**
     * A push that fails must leave the declaration PENDING. Dated-but-unpushed
     * is the worst state available: a retry finds no `next`, reports success,
     * and finalize then resets the file away — so the release ships the old
     * constraint with nothing left to show why.
     */
    #[Test]
    public function a_failed_push_restores_the_declaration_for_a_retry(): void
    {
        // Tracked at the base commit, so the cleanliness check passes and the
        // hook below has something of somebody else's to put at risk.
        file_put_contents($this->root . '/packages/semitexa-ssr/README.md', "as committed\n");

        $this->writePackage($this->declaringPackage());
        $this->withRemote();

        // THE RACE, MADE DETERMINISTIC. `pre-push` is the one hook that runs
        // after the cleanliness check and before the push succeeds, which is
        // exactly the window in which another process can touch a tracked file.
        // It edits README.md and fails the push; a `reset --hard` rollback would
        // then throw that edit away while undoing the floor commit.
        $this->hook('semitexa-ssr', 'pre-push', <<<'SH'
            #!/bin/sh
            printf 'edited mid-flight\n' > "$(git rev-parse --show-toplevel)/README.md"
            exit 1
            SH);

        $result = $this->resolve('--confirm --commit', '2026.09.18.1500');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('git push failed', $result['output']);

        $composer = $this->readPackage();
        self::assertSame('next', $composer['extra']['semitexa']['floors']['semitexa/core'], 'still pending');
        self::assertSame('*', $composer['require']['semitexa/core'], 'and the constraint is back');

        self::assertSame(
            "edited mid-flight\n",
            file_get_contents($this->root . '/packages/semitexa-ssr/README.md'),
            'the rollback undoes the floor commit, not every tracked file in the repository',
        );

        $log = shell_exec(sprintf(
            'git -C %s log --oneline 2>/dev/null',
            escapeshellarg($this->root . '/packages/semitexa-ssr'),
        ));
        self::assertIsString($log, 'without the log there is nothing to assert against');
        self::assertNotSame('', trim($log));
        self::assertStringNotContainsString('Date the declared internal floors', $log, 'the local commit is undone too');

        $staged = shell_exec(sprintf(
            'git -C %s diff --cached --name-only 2>/dev/null',
            escapeshellarg($this->root . '/packages/semitexa-ssr'),
        ));
        self::assertSame('', trim((string) $staged), 'and it leaves nothing staged for the retry to trip over');
    }

    /**
     * A clean master can still be the wrong master. The push is `HEAD:master`,
     * so a local commit that never reached origin rides to master under a
     * message about dating floors — the same "somebody else's work on master"
     * failure as a dirty tree, wearing a clean `git status`.
     */
    #[Test]
    public function commit_refuses_a_master_that_is_ahead_of_origin(): void
    {
        $this->writePackage($this->declaringPackage());
        $this->withRemote();
        $this->git($this->root . '/packages/semitexa-ssr', 'commit -q --allow-empty -m "unpushed work"');

        $result = $this->resolve('--confirm --commit', '2026.09.18.1500');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('is not origin/master', $result['output']);
        self::assertStringContainsString('1 ahead', $result['output']);
        self::assertSame(
            'next',
            $this->readPackage()['extra']['semitexa']['floors']['semitexa/core'],
            'refused before the first write, so nothing is left dated locally',
        );
    }

    /**
     * And it will not guess when it cannot look: a repository with no origin has
     * nowhere to push the floor, and --commit exists only to land it there.
     */
    #[Test]
    public function commit_refuses_a_repository_without_an_origin(): void
    {
        $this->writePackage($this->declaringPackage());

        $result = $this->resolve('--confirm --commit', '2026.09.18.1500');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('no "origin" remote', $result['output']);
        self::assertSame('*', $this->readPackage()['require']['semitexa/core']);
    }

    /**
     * Membership comes from MASTER, not the checked-out HEAD. A provider sitting
     * on an untagged develop while origin/master is already released would
     * otherwise join the release set, and a consumer floor would be dated
     * against a provider this cut never tags.
     */
    #[Test]
    public function a_provider_checked_out_on_another_branch_is_judged_by_its_master(): void
    {
        $this->writePackage($this->declaringPackage(), providerIsBeingTagged: false);
        $this->git($this->root . '/packages/semitexa-core', 'checkout -q -b develop');
        $this->git($this->root . '/packages/semitexa-core', 'commit -q --allow-empty -m "work in progress"');

        $result = $this->resolve('--confirm', '2026.09.18.1500');

        self::assertSame(1, $result['exit'], 'master carries the tag, so core is not being released');
        self::assertStringContainsString('semitexa/core is not being tagged', $result['output']);
    }

    private function withRemote(): void
    {
        $remote = $this->root . '/origin-ssr.git';
        exec(sprintf('git init -q --bare %s', escapeshellarg($remote)));
        $this->git($this->root . '/packages/semitexa-ssr', 'remote add origin ' . escapeshellarg($remote));
        $this->git($this->root . '/packages/semitexa-ssr', 'push -q origin HEAD:master');
    }
}