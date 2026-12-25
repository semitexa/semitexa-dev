<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Skills;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * make-it's two limits: one open PR per repository (a second change on develop
 * joins the PR under review and starts it over), and at most MAKE_IT_WIP in
 * review at once (more only fills CodeRabbit's queue ahead of time).
 */
final class MakeItWipTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    #[Test]
    public function it_lists_what_is_open_and_how_many_slots_are_left(): void
    {
        [$status, $out] = $this->wip(['semitexa/semitexa-docs 109', 'semitexa/semitexa-core 200'], []);

        self::assertSame(0, $status);
        self::assertSame(['semitexa/semitexa-core#200', 'semitexa/semitexa-docs#109', 'open=2 limit=3 free=1'], $out);
    }

    #[Test]
    public function a_repository_with_an_open_pr_cannot_take_another(): void
    {
        [$status, $out] = $this->wip(['semitexa/semitexa-core 200'], ['--can-open', 'semitexa-core']);

        self::assertSame([1, ['no: semitexa/semitexa-core already has semitexa/semitexa-core#200 in review']], [$status, $out]);
    }

    #[Test]
    public function no_new_pr_opens_when_every_slot_is_taken(): void
    {
        [$status, $out] = $this->wip(['semitexa/semitexa-docs 109', 'semitexa/semitexa-core 200'], ['--can-open', 'semitexa/semitexa-orm'], wip: 2);

        self::assertSame([1, ['no: 2 of 2 review slots are taken']], [$status, $out]);
    }

    #[Test]
    public function a_free_repository_with_a_free_slot_may_open_one(): void
    {
        [$status, $out] = $this->wip(['semitexa/semitexa-docs 109'], ['--can-open', 'semitexa-orm']);

        self::assertSame([0, ['yes: semitexa/semitexa-orm has no open PR, 2 of 3 slots free']], [$status, $out]);
    }

    #[Test]
    public function a_failed_search_says_so_instead_of_reporting_nothing_open(): void
    {
        [$status, $out] = $this->wip(null, ['--can-open', 'semitexa-orm']);

        self::assertSame([2, ['ERROR listing open PRs failed for owner semitexa; nothing is known about what is open']], [$status, $out]);
    }

    /** GitHub names are case-insensitive, so a differently cased name is the same busy repository. */
    #[Test]
    public function a_repository_named_in_another_case_is_the_same_repository(): void
    {
        [$status, $out] = $this->wip(['semitexa/semitexa-core 200'], ['--can-open', 'Semitexa/Semitexa-Core']);

        self::assertSame([1, ['no: Semitexa/Semitexa-Core already has semitexa/semitexa-core#200 in review']], [$status, $out]);
    }

    /** A mistyped option was read as "list" and answered a --can-open question with exit 0. */
    #[Test]
    public function an_unknown_option_is_refused(): void
    {
        self::assertSame([2, ['unknown option: --can_open (usage: wip.sh [--can-open <repo>])']], $this->wip([], ['--can_open', 'semitexa-orm']));
        self::assertSame([2, ['usage: wip.sh --can-open <repo>']], $this->wip([], ['--can-open']));
        self::assertSame([2, ['usage: wip.sh [--can-open <repo>]']], $this->wip([], ['', 'x']));
    }

    /** Bash arithmetic reads 010 as 8 and stops on "three" with no slot state printed. */
    #[Test]
    public function a_slot_limit_that_is_not_a_plain_number_is_refused(): void
    {
        foreach (['three', '010', '-1'] as $wip) {
            self::assertSame([2, ['ERROR MAKE_IT_WIP must be a whole number without leading zeros, got: ' . $wip]], $this->wip([], [], wip: $wip), $wip);
        }
    }

    /** A package's directory is not always called as its repository is: gh says which one its origin is. */
    // verify:accept-test-change: the script reads no address any more, gh does (its forms are gh's to know); what gh names, or does not, for the origin is checked instead.
    #[Test]
    public function a_package_is_asked_about_by_its_directory(): void
    {
        $this->package('semitexa-platform-user', 'semitexa/platform-user');

        foreach (['packages/semitexa-platform-user', 'semitexa-platform-user'] as $asked) {
            self::assertSame([1, ['no: semitexa/platform-user already has semitexa/platform-user#35 in review']], $this->wip(['semitexa/platform-user 35'], ['--can-open', $asked]), $asked);
            self::assertSame([0, ['yes: semitexa/platform-user has no open PR, 3 of 3 slots free']], $this->wip([], ['--can-open', $asked]), $asked);
        }
    }

    /** The directory is asked, though a repository has its name: both ways of asking are about one repository. */
    #[Test]
    public function a_package_called_as_another_repository_is_the_one_gh_names(): void
    {
        $this->package('semitexa-core', 'semitexa/platform-user');

        foreach (['semitexa-core', 'packages/semitexa-core'] as $asked) {
            self::assertSame([1, ['no: semitexa/platform-user already has semitexa/platform-user#77 in review']], $this->wip(['semitexa/platform-user 77'], ['--can-open', $asked]), $asked);
        }
    }

    /** create-review-pr.sh asks about the repository it will push to: no directory may answer for it. */
    #[Test]
    public function a_name_with_an_owner_is_the_repository_whatever_the_disk_has(): void
    {
        $this->package('semitexa-core', 'semitexa/platform-user');
        $this->package('../semitexa/semitexa-core', 'semitexa/platform-user');
        $this->package('semitexa/semitexa-core', 'semitexa/platform-user');

        self::assertSame([1, ['no: semitexa/semitexa-core already has semitexa/semitexa-core#200 in review']], $this->wip(['semitexa/semitexa-core 200'], ['--can-open', 'semitexa/semitexa-core']));
        self::assertSame([0, ['yes: semitexa/semitexa-core has no open PR, 2 of 3 slots free']], $this->wip(['semitexa/platform-user 77'], ['--can-open', 'semitexa/semitexa-core']));
    }

    /** The PR is pushed to origin: gh by itself would take the remote called upstream. */
    #[Test]
    public function a_package_with_an_upstream_is_the_repository_of_its_origin(): void
    {
        $this->package('semitexa-core', 'semitexa/platform-user', 'semitexa/semitexa-core');

        self::assertSame([1, ['no: semitexa/platform-user already has semitexa/platform-user#77 in review']], $this->wip(['semitexa/platform-user 77'], ['--can-open', 'semitexa-core']));
        self::assertSame([0, ['yes: semitexa/platform-user has no open PR, 2 of 3 slots free']], $this->wip(['semitexa/semitexa-core 200'], ['--can-open', 'packages/semitexa-core']));
    }

    /** The PR's commits go to the push address, when origin has one of its own. */
    #[Test]
    public function a_package_is_the_repository_its_origin_is_pushed_to(): void
    {
        $this->package('semitexa-core', 'semitexa/semitexa-core');
        exec('git -C ' . escapeshellarg($this->dir() . '/packages/semitexa-core') . ' remote set-url --push origin git@github.com:semitexa/platform-user.git', $out, $status);
        self::assertSame([0, []], [$status, $out]);

        self::assertSame([1, ['no: semitexa/platform-user already has semitexa/platform-user#77 in review']], $this->wip(['semitexa/platform-user 77'], ['--can-open', 'semitexa-core']));
    }

    /** Asked with an empty address, gh would choose a repository itself. A git of its own, since only some versions print one. */
    #[Test]
    public function a_package_whose_origin_has_no_address_is_not_known(): void
    {
        $this->package('semitexa-orm', 'semitexa/semitexa-orm');
        file_put_contents($this->dir() . '/bin/git', "#!/bin/bash\necho\n");
        chmod($this->dir() . '/bin/git', 0o755);

        self::assertSame([2, ['ERROR gh names no repository for the origin of packages/semitexa-orm; whether it may get a PR is not known']], $this->wip([], ['--can-open', 'semitexa-orm']));
    }

    /** Never GitHub's repository of the same name. */
    #[Test]
    public function a_package_gh_names_no_repository_for_is_not_known(): void
    {
        $this->package('semitexa-core', null);
        $this->package('semitexa-docs', '');
        $this->package('semitexa-orm', 'elsewhere');
        // No repository of its own, inside one: git by itself would answer with the project's origin.
        $this->package('..', 'semitexa/semitexa-orm');
        mkdir($this->dir() . '/packages/semitexa-mail/.git', 0o755, true);

        $reasons = [
            'semitexa-core' => ["error: No such remote 'origin'"],
            'semitexa-docs' => [],
            'semitexa-orm' => ['no known GitHub host'],
            'semitexa-mail' => ["fatal: not a git repository: 'packages/semitexa-mail/.git'"],
        ];
        foreach ($reasons as $package => $why) {
            foreach ([$package, 'packages/' . $package] as $asked) {
                self::assertSame([2, [...$why, "ERROR gh names no repository for the origin of packages/{$package}; whether it may get a PR is not known"]], $this->wip([], ['--can-open', $asked]), $asked);
            }
        }
    }

    #[Test]
    public function a_name_no_repository_has_is_no_repository_without_an_open_pr(): void
    {
        $this->package('semitexa-orm', 'semitexa/semitexa-orm');
        $this->package('semitexa-mine', 'somebody/mine');

        foreach (['semitexa-omr' => 'semitexa/semitexa-omr', 'other/semitexa-orm' => 'other/semitexa-orm', 'packages/semitexa-omr' => 'packages/semitexa-omr', 'semitexa-mine' => 'somebody/mine'] as $asked => $named) {
            self::assertSame([2, ["ERROR {$named} is none of the 4 repositories of semitexa; whether it may get a PR is not known"]], $this->wip([], ['--can-open', $asked]), $asked);
        }
    }

    /** A search that came back full (1000) may have left open PRs out of the list. */
    #[Test]
    public function a_repository_with_more_open_prs_than_a_page_says_nothing_is_known(): void
    {
        // verify:accept-test-change: the 1000-result search limit is gone with the search (tk-wip-count-misses-just-opened-prs); the listing's own page limit is guarded instead.
        self::assertSame([2, ['ERROR semitexa/semitexa-x has more than 100 open PRs; nothing is known about what is open']], $this->wip(['semitexa/semitexa-core 7', 'TRUNCATED semitexa/semitexa-x'], ['--can-open', 'semitexa-orm']));
    }

    /** tk-wip-count-misses-just-opened-prs: the listing is the API's, which a PR opened seconds ago is already in. */
    #[Test]
    public function the_listing_is_the_apis_not_the_search_index(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/skills/make-it/scripts/wip.sh');
        self::assertStringNotContainsString('gh search', $script);
        self::assertStringContainsString('pullRequests(states: OPEN, first: 100)', $script);
        self::assertStringContainsString('repositories(first: 100, after: $endCursor, isArchived: false)', $script);
    }

    /** @param string|null $origin the repository gh names for its origin: '' for none, 'elsewhere' when gh fails; null without an origin */
    private function package(string $directory, ?string $origin, ?string $upstream = null): void
    {
        $path = escapeshellarg($this->dir() . '/packages/' . $directory);
        $made = "git init -q {$path}";
        foreach (['origin' => $origin, 'upstream' => $upstream] as $remote => $repository) {
            $made .= $repository === null ? '' : " && git -C {$path} remote add {$remote} " . escapeshellarg("git@github.com:{$repository}.git");
        }
        exec($made . ' 2>&1', $out, $status);
        self::assertSame([0, []], [$status, $out]);
    }

    private function dir(): string
    {
        if ($this->dir === '') {
            $this->dir = sys_get_temp_dir() . '/make-it-wip-' . bin2hex(random_bytes(4));
            mkdir($this->dir . '/bin', 0o755, true);
        }

        return $this->dir;
    }

    /**
     * Runs scripts/wip.sh in a project against a fake gh that answers the API listing as the
     * real one does after --jq, or fails it when $open is null.
     *
     * @param list<string>|null $open "<owner/repo> <number>"
     * @param list<string> $args
     * @return array{int, list<string>}
     */
    private function wip(?array $open, array $args, int|string $wip = 3): array
    {
        $repositories = ['REPO semitexa/semitexa-core', 'REPO semitexa/semitexa-docs', 'REPO semitexa/semitexa-orm', 'REPO semitexa/platform-user'];
        $answer = $open === null ? 'exit 1' : 'printf %s ' . escapeshellarg(implode("\n", [...$repositories, ...$open]) . "\n");
        // Only the paginated API listing for the owner is answered, as gh prints it after
        // --jq: without --paginate a second page of repositories would be dropped. And which
        // repository an address is; asked with none, gh would choose among the remotes itself.
        file_put_contents($this->dir() . '/bin/gh', "#!/bin/bash\ncase \" \$* \" in\n  ' api graphql --paginate -f owner=semitexa '*) {$answer} ;;\n"
            . "  ' repo view git@github.com:elsewhere.git '*) echo 'no known GitHub host' >&2; exit 1 ;;\n"
            . "  ' repo view git@github.com:'*'.git --json nameWithOwner --jq .nameWithOwner ') name=\${3#git@github.com:}; printf '%s' \"\${name%.git}\" ;;\n  *) echo \"unexpected gh \$*\" >&2; exit 1 ;;\nesac\n");
        chmod($this->dir . '/bin/gh', 0o755);

        $script = dirname(__DIR__, 3) . '/resources/skills/make-it/scripts/wip.sh';
        exec(sprintf(
            'cd %s && env -i PATH=%s:/usr/bin:/bin MAKE_IT_WIP=%s bash %s %s 2>&1',
            escapeshellarg($this->dir),
            escapeshellarg($this->dir . '/bin'),
            escapeshellarg((string) $wip),
            escapeshellarg($script),
            implode(' ', array_map('escapeshellarg', $args)),
        ), $out, $status);

        return [$status, $out];
    }
}
