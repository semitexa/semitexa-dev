<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Skills;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The codereview merge gate. It waited for Greptile, which stopped reviewing
 * on 2026-10-14, so every PR read WAIT:greptile-not-started and the night's
 * merges were decided by hand; and it counted unresolved threads only, so
 * "Outside diff range" findings in a review body — eight of them on
 * 2026-10-28 — passed as clean.
 *
 * @phpstan-type Comment array{databaseId: int, author: array{__typename: string, login: string}, replyTo: array{databaseId: int}|null, body: string}
 * @phpstan-type Thread array{id: string, isResolved: bool, resolvedBy: array{login: string}|null, comments: array{totalCount: int, nodes: list<Comment>}}
 */
final class MergeGateVerdictTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string}> */
    public static function cases(): iterable
    {
        // unresolved threads, unanswered outside-diff reviews, check status, conclusion, title, merge state
        yield 'reviewed, nothing open, clean' => [['0', '0', 'completed', 'success', 'Finished', 'CLEAN'], 'READY'];
        yield 'an open thread' => [['2', '0', 'completed', 'success', 'Finished', 'CLEAN'], 'FIX:2'];
        yield 'a finding outside the diff' => [['0', '1', 'completed', 'success', 'Finished', 'CLEAN'], 'FIX:outside-1'];
        yield 'rate limited is a skipped review' => [['0', '0', 'completed', 'neutral', 'Review rate limited', 'CLEAN'], 'WAIT:coderabbit-rate-limited'];
        yield 'still reviewing' => [['0', '0', 'in_progress', '', 'Review in progress', 'CLEAN'], 'WAIT:coderabbit-in-progress'];
        yield 'no review on this head' => [['0', '0', 'none', '', '', 'CLEAN'], 'WAIT:coderabbit-none'];
        yield 'the old commit status still counts' => [['0', '0', 'completed', 'success', 'Review completed', 'CLEAN'], 'READY'];
        yield 'reviewed but blocked' => [['0', '0', 'completed', 'success', 'Finished', 'UNSTABLE'], 'WAIT:merge-state-UNSTABLE'];
        yield 'a review that failed is no pass' => [['0', '0', 'completed', 'failure', 'Finished', 'CLEAN'], 'WAIT:coderabbit-failure'];
        // ... and, last, the threads CodeRabbit's last reply calls not addressed
        yield 'a thread the bot calls not addressed' => [['0', '0', 'completed', 'success', 'Finished', 'CLEAN', '1'], 'FIX:bot-unaddressed-1'];
        yield 'no such thread' => [['0', '0', 'completed', 'success', 'Finished', 'CLEAN', '0'], 'READY'];
        yield 'an open thread is named first' => [['2', '0', 'completed', 'success', 'Finished', 'CLEAN', '1'], 'FIX:2'];
    }

    /** @param list<string> $args */
    #[Test]
    #[DataProvider('cases')]
    public function the_verdict(array $args, string $verdict): void
    {
        $lib = dirname(__DIR__, 3) . '/resources/skills/codereview/scripts/merge-gate.sh';
        exec(sprintf(
            'env -i PATH=/usr/bin:/bin bash -c %s 2>&1',
            escapeshellarg('. ' . escapeshellarg($lib) . ' && merge_verdict ' . implode(' ', array_map('escapeshellarg', $args))),
        ), $out, $status);

        self::assertSame([0, [$verdict]], [$status, $out]);
    }

    /**
     * The count of "Outside diff range" findings nobody answered, read to the
     * end of both lists: it read the last 40 reviews and 100 comments, so a
     * finding on an earlier page, or its answer, was not seen.
     */
    #[Test]
    public function an_unanswered_finding_outside_the_diff_is_counted_across_pages(): void
    {
        // Review 101 is answered on the second page of comments, 202 and 303 nowhere.
        [$status, $out, $calls] = $this->outside(reviews: [['101'], ['202', '303']], comments: [['555'], ['101']]);

        self::assertSame([0, ['2']], [$status, $out]);
        self::assertSame([
            'api --paginate repos/semitexa/semitexa-dev/pulls/163/reviews?per_page=100',
            'api --paginate repos/semitexa/semitexa-dev/issues/163/comments?per_page=100',
        ], $calls, 'every page of both lists, CodeRabbit\'s reviews and everyone else\'s comments');
    }

    #[Test]
    public function every_finding_answered_counts_none(): void
    {
        [$status, $out] = $this->outside(reviews: [['101', '202']], comments: [['202', '101']]);

        self::assertSame([0, ['0']], [$status, $out]);
    }

    /** "Nothing unanswered" read from a failed request would merge past a finding. */
    #[Test]
    public function a_failed_read_fails_instead_of_counting_none(): void
    {
        self::assertSame(1, $this->outside(reviews: null, comments: [[]])[0], 'the reviews');
        self::assertSame(1, $this->outside(reviews: [['101']], comments: null)[0], 'the comments');
    }

    /**
     * The filter gh is given, to the letter. CodeRabbit writes body findings
     * under "Outside diff range", and since 2026-10-29 also as "Follow-up
     * findings" or "Follow-up Comments": semitexa-dev#163 merged past two of
     * those, because only the first was matched. The recorded reviews below
     * say what each part of it is for.
     */
    #[Test]
    public function both_kinds_of_review_body_finding_are_read(): void
    {
        $this->outside(reviews: [[]], comments: [[]]);

        self::assertSame(
            <<<'JQ'
            def body_has_finding:
                any(split("Nitpick comments(:? \\(?[0-9]|\")"; "i")[]; test("Outside diff range|Follow-up (findings|comments)|(^|\\n)#### Architecture Findings *(\\n|$)|(Minor|Major|Critical) comments:? \\(?[0-9]|(^|\\n)(Minor|Major|Critical) comments: *\\r?\\n|Additional comments(:? \\(?[0-9]|\")[^\\x00]*?(\\n`[0-9]+(-[0-9]+)?`: (\\*\\*[^*\\n]+\\*\\* [^*\\n]{1,3} ){0,3}\\*\\*[^*\\n]* |· <strong>)(Major|Critical)(\\*\\*|</strong>)"; "i"))
                or ((split("(Nitpick|Additional) comments(:? \\(?[0-9]+\\)?</summary>|\")"; "i")[0] // "") | test("<!-- cr-comment:v1:"));
            .[] | select(.user.login == "coderabbitai[bot]" and ((.body // "") | body_has_finding)) | .id
            JQ,
            (string) file_get_contents($this->dir . '/reviews-filter'),
        );
    }

    /**
     * CodeRabbit also writes findings in a review body under "Minor comments:
     * <n>" (and Major, Critical), in no thread: semitexa-ssr#192 was merged on
     * 2026-11-21 with the Minor of review 6002171521 never answered. Such a
     * review counts until a comment of someone else names its id. The reviews
     * and comments are the ones GitHub recorded for these pull requests.
     */
    #[Test]
    public function a_finding_in_a_severity_section_of_a_review_body_nobody_answered_is_counted(): void
    {
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('ssr-192'));
    }

    /**
     * semitexa-core#329 was swept READY and merged on 2026-12-18 while review 6405466942 held
     * four "Architecture Findings" in its body, in no thread. It counts until a comment names it.
     */
    #[Test]
    public function an_architecture_findings_section_nobody_answered_is_counted(): void
    {
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('core-329'));
        self::assertSame([0, ['READY']], $this->recordedReviews('core-329', withComment: 'Answered in core#330 (review 6405466942).'));
    }

    /** Review, dev#390: the heading quoted inside a line of text is no section. */
    #[Test]
    public function the_heading_quoted_in_a_line_is_no_section(): void
    {
        $quoted = static fn (string $body): string => str_replace('#### Architecture Findings', 'it matches `#### Architecture Findings` here', $body);

        self::assertSame([0, ['READY']], $this->recordedReviews('core-329', edit: $quoted));
    }

    /** semitexa-ssr#193: review 6002907626 holds a Minor, comment 7057583054 names it. */
    #[Test]
    public function the_same_finding_counts_until_a_comment_names_the_review(): void
    {
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('ssr-193', withoutComment: 7057583054));
        self::assertSame([0, ['READY']], $this->recordedReviews('ssr-193'));
    }

    /**
     * "Nitpick comments" is CodeRabbit's word for optional, and none of the
     * five reviews of November holding only those was answered before the
     * merge: semitexa-ssr#178's review 5794092128 is one, and it holds no gate.
     */
    #[Test]
    public function a_review_body_with_nitpicks_only_is_no_finding(): void
    {
        self::assertSame([0, ['READY']], $this->recordedReviews('ssr-178'));
    }

    /**
     * An "Additional comments" section holds what CodeRabbit could not verify,
     * in no thread, and its Major entries were merged past unanswered: review
     * 5931344628 of semitexa-core#242 holds one ("`215-215`: **<picture>...
     * major-16.svg ...</picture> Major** · **Stability & Availability**"),
     * and nobody answered it. Such an entry holds the gate as a "Major
     * comments" section does.
     */
    #[Test]
    public function a_major_entry_of_an_additional_comments_section_nobody_answered_is_counted(): void
    {
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('core-242'));
    }

    /** The answer is the one every review-body finding gets: a comment that names the review, as pr-reply.sh --kind=review writes it. */
    #[Test]
    public function the_major_entry_counts_until_a_comment_names_the_review(): void
    {
        $reply = "> Re: review summary [#5931344628](https://github.com/semitexa/semitexa-core/pull/242#pullrequestreview-5931344628)\n\nEvery admitted read makes its fresh-client attempt.";

        self::assertSame([0, ['READY']], $this->recordedReviews('core-242', withComment: $reply));
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('core-242', withComment: 'Looked at the review.'), 'a comment that names no review answers none');
    }

    /**
     * The older form of the same badge, after the category: review 5446603198
     * of semitexa-orm#85 holds "`84-84`: **🗄️ Data Integrity & Integration** |
     * **🟠 Major** | **⚡ Quick win**" beside an "LGTM!". Review 5445682910 of
     * the same pull request holds an entry with a category and no severity,
     * and is not counted: one review, not two.
     */
    #[Test]
    public function the_older_major_badge_is_read_and_an_entry_with_no_severity_is_not(): void
    {
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('orm-85'));
    }

    /**
     * Minor and unbadged entries hold no gate (the operator's choice of
     * 2026-11-21): review 5779084532 of semitexa-ssr#175 holds one Minor
     * ("...amber-16.svg...</picture> Minor**"), review 5562477629 of
     * semitexa-orm#88 three "LGTM!" and a "**🟡 Minor**".
     *
     * @return iterable<string, array{string}>
     */
    public static function minorOnly(): iterable
    {
        yield 'a Minor entry' => ['ssr-175'];
        yield 'entries with no badge and an older Minor one' => ['orm-88'];
    }

    #[Test]
    #[DataProvider('minorOnly')]
    public function an_additional_comments_section_without_a_major_entry_is_no_finding(string $pr): void
    {
        self::assertStringContainsString('Additional comments', (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Skills/merge-gate/' . $pr . '-reviews.json'));
        self::assertSame([0, ['READY']], $this->recordedReviews($pr));
    }

    /**
     * A severity word alone is no badge: only an entry line of an "Additional
     * comments" section counts, and only for Major or Critical. The section
     * is the recorded one of semitexa-core#242 with its entry line rewritten.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function entryLines(): iterable
    {
        $icon = static fn(string $name): string => '<picture><img src="https://storage.googleapis.com/coderabbit_public_assets/review-comment-icons-v1/' . $name . '-16.svg" width="16" height="16" align="absmiddle" alt=""></picture>';

        yield 'Critical, as Major is written' => ['`215-215`: **' . $icon('critical') . ' Critical** · **Security & Privacy** · **Quick win**', 'FIX:outside-1'];
        yield 'the older Critical' => ['`215-215`: **🔒 Security & Privacy** | **🔴 Critical** | **⚡ Quick win**', 'FIX:outside-1'];
        yield 'a single line, not a range' => ['`215`: **' . $icon('major') . ' Major** · **Stability & Availability**', 'FIX:outside-1'];
        yield 'Minor' => ['`215-215`: **' . $icon('amber') . ' Minor** · **Stability & Availability** · **Heavy lift**', 'READY'];
        yield 'Trivial' => ['`215-215`: **' . $icon('neutral') . ' Trivial** · **Maintainability & Code Quality**', 'READY'];
        yield 'a category and no severity' => ['`215-215`: **Stability & Availability**', 'READY'];
        yield 'no badge' => ['`215-215`: LGTM!', 'READY'];
        yield 'a Minor whose title speaks of a Major' => ['`215-215`: **' . $icon('amber') . " Minor** · **Stability & Availability**\n\n**This is not the Major reported before.** A Major risk remains.", 'READY'];
    }

    #[Test]
    #[DataProvider('entryLines')]
    public function only_a_major_or_critical_badge_on_the_entry_line_counts(string $line, string $verdict): void
    {
        $edit = static function (string $body) use ($line): string {
            $edited = preg_replace('/^`215-215`: [^\n]*$/m', $line, $body, 1, $count);
            self::assertSame(1, $count, 'the recorded entry line');

            return (string) $edited;
        };

        self::assertSame([0, [$verdict]], $this->recordedReviews('core-242', edit: $edit));
    }

    /** A Major badge under "Nitpick comments" alone is still a nitpick: the section decides, then the badge. */
    #[Test]
    public function a_major_badge_outside_an_additional_comments_section_is_not_read(): void
    {
        $edit = static fn(string $body): string => str_replace('Additional comments: 1', 'Nitpick comments: 1', $body);

        self::assertSame([0, ['READY']], $this->recordedReviews('core-242', edit: $edit));
    }

    /**
     * The section ends where the next one begins: a Minor additional entry
     * followed by a Major under "Nitpick comments: <n>" is neither (review of
     * semitexa-dev#303: the pattern ran on from the heading into the nitpicks).
     * The recorded section of semitexa-core#242 with its entry made Minor and
     * the same section after it, as nitpicks, with a Major.
     */
    #[Test]
    public function a_major_nitpick_after_an_additional_comments_section_is_not_its_entry(): void
    {
        $edit = static function (string $body): string {
            $from = (int) strpos($body, '<details>');
            $section = substr($body, $from, (int) strpos($body, '<h6>') - $from);
            self::assertStringContainsString('Additional comments: 1', $section);
            self::assertSame(1, preg_match('/^`215-215`: \*\*<picture>[^\n]* Major\*\*/m', $section));
            $minor = str_replace(['major-16.svg', ' Major**'], ['amber-16.svg', ' Minor**'], $section);
            $nitpick = str_replace(['Additional comments: 1', '`215-215`: '], ['Nitpick comments: 1', '`2-2`: '], $section);

            return substr($body, 0, $from) . $minor . $nitpick . substr($body, $from + strlen($section));
        };

        self::assertSame([0, ['READY']], $this->recordedReviews('core-242', edit: $edit));
    }

    /**
     * CodeRabbit's layout of December has other headings: semitexa-mail#37
     * was merged on 2026-12-14 while review 6324337626 held a Major under
     * "### Outside the diff (1)", which the gate did not read, and a mail that
     * had failed went out again until 2026-12-24.
     */
    #[Test]
    public function a_finding_under_a_heading_of_the_new_layout_is_counted(): void
    {
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('mail-37'));
        self::assertSame([0, ['READY']], $this->recordedReviews('mail-37', withComment: 'Fixed in 7a33eff (review 6324337626).'));
    }

    /**
     * The next new heading is read as well: what counts is the mark CodeRabbit
     * leaves after a finding that has no thread. Here both places that name
     * the group, the heading and the list of what to fix, name one nobody knows.
     */
    #[Test]
    public function a_finding_under_a_heading_nobody_knows_is_counted_by_its_mark(): void
    {
        $edit = static function (string $body): string {
            $named = str_contains($body, '### Outside the diff (1)');
            $edited = str_replace(['### Outside the diff (1)', "\nOutside diff comments:\n"], ['### Something new (1)', "\nSomething new:\n"], $body, $count);
            self::assertSame($named ? 2 : 0, $count, 'the heading and the list of what to fix');

            return $edited;
        };

        $unmarked = static fn(string $body): string => (string) preg_replace('/<!-- cr-comment:v1:[0-9a-f]+ -->/', '', $edit($body));

        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('mail-37', edit: $edit));
        self::assertSame([0, ['READY']], $this->recordedReviews('mail-37', edit: $unmarked), 'it is the mark that is read');
    }

    /**
     * Review 6495371291 of semitexa-mcp#19 holds two Minors in "Additional
     * comments", and its own list of what to fix names them under "Minor
     * comments:": they are verified, unlike the rest of such a section.
     */
    #[Test]
    public function a_minor_additional_comment_that_the_review_asks_to_fix_is_counted(): void
    {
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('mcp-19', withoutComment: 8031962170));
        self::assertSame([0, ['READY']], $this->recordedReviews('mcp-19'));
    }

    /**
     * In the new layout the section is a badge, named by the picture's alt
     * text: review 6462460976 of semitexa-cms#27 holds a Major there, and
     * review 6488316574 of semitexa-tictactoe#15 a Minor, which holds no gate
     * as in the older layout, though it carries CodeRabbit's mark.
     */
    #[Test]
    public function the_badge_of_an_additional_comment_decides_in_the_new_layout_too(): void
    {
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('cms-27', withoutComment: 7956243063));
        self::assertSame([0, ['READY']], $this->recordedReviews('cms-27'));

        self::assertSame([0, ['READY']], $this->recordedReviews('tictactoe-15', withoutComment: 8012695321));
        $major = static function (string $body): string {
            $edited = str_replace('· <strong>Minor</strong> ·', '· <strong>Major</strong> ·', $body, $count);
            self::assertSame(1, $count, 'the recorded entry line');

            return $edited;
        };
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('tictactoe-15', withoutComment: 8012695321, edit: $major));
    }

    /**
     * A section of nitpicks named by a picture ends the search for a badge, as
     * one named in words does: they are optional whatever their severity. No
     * recorded review has one yet, so the recorded section is written again
     * under that name (review 6497863542 of semitexa-dev#411).
     */
    #[Test]
    public function a_major_nitpick_is_not_a_major_additional_comment_in_the_new_layout_either(): void
    {
        $withNitpicks = static fn (string $additional, string $nitpick): \Closure => static function (string $body) use ($additional, $nitpick): string {
            self::assertSame(1, preg_match('~<details>\n<summary>[^\n]*alt="Additional comments".*?\n</details>\n~s', $body, $section));
            $as = static function (string $severity, string $section): string {
                $edited = str_replace('· <strong>Minor</strong> ·', "· <strong>$severity</strong> ·", $section, $count);
                self::assertSame(1, $count, 'the recorded entry line');

                return $edited;
            };
            $nitpicks = str_replace(['alt="Additional comments"', 'additional-comments'], ['alt="Nitpick comments"', 'nitpick-comments'], $as($nitpick, $section[0]), $named);
            self::assertGreaterThan(1, $named);

            return str_replace($section[0], $as($additional, $section[0]) . "\n" . $nitpicks, $body);
        };

        self::assertSame([0, ['READY']], $this->recordedReviews('tictactoe-15', withoutComment: 8012695321, edit: $withNitpicks('Minor', 'Major')));
        self::assertSame([0, ['FIX:outside-1']], $this->recordedReviews('tictactoe-15', withoutComment: 8012695321, edit: $withNitpicks('Major', 'Minor')));
    }

    /**
     * An "Architecture context" stands under an inline comment and says more
     * of the same: that comment has its thread, where it is answered. Review
     * 6449871037 of semitexa-core#338 has one, and its list of what to fix
     * repeats it under "Architecture findings:".
     */
    #[Test]
    public function the_architecture_context_of_an_inline_comment_is_no_finding_of_the_body(): void
    {
        self::assertStringContainsString("\nArchitecture findings:\n", self::recordedBody('core-338', 6449871037));
        self::assertSame([0, ['READY']], $this->recordedReviews('core-338', withoutComment: 7929408421));
    }

    /** pr-review.sh lists the same reviews as kind=review: it asks the gate's own definition. */
    #[Test]
    public function the_review_queue_reads_review_bodies_by_the_gates_pattern(): void
    {
        $queue = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/skills/codereview/scripts/pr-review.sh');

        self::assertStringContainsString("\n. \"$(cd \"$(dirname \"$0\")\" && pwd)/merge-gate.sh\"\n", $queue);
        self::assertStringContainsString("--slurpfile extra \"\$TMPDIR/pr_extra.json\" \"\$REVIEW_BODY_FINDING\"'\n", $queue);
        self::assertSame(1, preg_match('/\n +def body_finding:\n +(.*);\n/', $queue, $m));
        self::assertSame('.user == "coderabbitai[bot]" and (text | body_has_finding)', $m[1]);
    }

    /** The harness itself: a request for another pull request, or a malformed one, gets no fixture. */
    #[Test]
    public function the_recorded_reviews_answer_their_own_pull_request_only(): void
    {
        self::assertSame(1, $this->recordedReviews('ssr-192', asked: 'semitexa/semitexa-ssr 999')[0]);
        self::assertSame(1, $this->recordedReviews('ssr-192', asked: 'semitexa/semitexa-ssr-192')[0]);
    }

    private static function recordedBody(string $pr, int $review): string
    {
        /** @var list<array{id: int, body: string}> $recorded */
        $recorded = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Skills/merge-gate/' . $pr . '-reviews.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_column($recorded, 'body', 'id')[$review];
    }

    /**
     * The verdict over the recorded reviews and issue comments of a pull
     * request (<repository>-<number>), asked for as the sweep asks: slug and
     * number apart. The fake gh serves that pull request alone and fails any
     * other request; it answers as gh does after --jq, with the four patterns
     * of the rule it was given (and fails on a rule of another shape): the ids
     * of CodeRabbit's reviews whose body holds a finding by it, and the ids named in other people's comments.
     * $withComment is one more comment of the author, $edit rewrites each
     * recorded review body. The recordings of December are without the empty
     * reviews and CodeRabbit's own comments, which the gate does not read.
     *
     * @param (\Closure(string): string)|null $edit
     * @return array{int, list<string>}
     */
    private function recordedReviews(string $pr, int $withoutComment = 0, ?string $asked = null, ?string $withComment = null, ?\Closure $edit = null): array
    {
        [$repo, $number] = explode('-', $pr);
        $slug = 'semitexa/semitexa-' . $repo;
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
        $this->dir = sys_get_temp_dir() . '/merge-gate-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/bin', 0o755, true);
        $fixtures = dirname(__DIR__, 2) . '/Fixtures/Skills/merge-gate/' . $pr;
        $reviews = $fixtures . '-reviews.json';
        if ($edit !== null) {
            /** @var list<array{id: int, user: array{login: string}, commit_id: string, body: string}> $recorded */
            $recorded = json_decode((string) file_get_contents($reviews), true, flags: JSON_THROW_ON_ERROR);
            foreach ($recorded as $i => $review) {
                $recorded[$i]['body'] = $edit($review['body']);
            }
            $reviews = $this->dir . '/reviews.json';
            file_put_contents($reviews, json_encode($recorded, JSON_THROW_ON_ERROR));
        }
        file_put_contents($this->dir . '/bin/gh', '#!' . PHP_BINARY . "\n<?php\n" . strtr(<<<'PHP'
            [, , , $path, , $filter] = $argv;
            $bot = static fn(array $row): bool => $row['user']['login'] === 'coderabbitai[bot]';
            if ($path !== 'repos/{slug}/pulls/{number}/reviews?per_page=100' && $path !== 'repos/{slug}/issues/{number}/comments?per_page=100') {
                fwrite(STDERR, "unexpected request: $path\n");
                exit(1);
            }
            if (str_contains($path, '/reviews')) {
                $text = '"((?:[^"\\\\]|\\\\.)*)"';
                $rule = '~^def body_has_finding:\s+any\(split\(' . $text . '; "i"\)\[\]; test\(' . $text . '; "i"\)\)\s+or \(\(split\(' . $text . '; "i"\)\[0\] // ""\) \| test\(' . $text . '\)\);\s+\.\[\] \| select\(\.user\.login == "coderabbitai\[bot\]" and \(\(\.body // ""\) \| body_has_finding\)\) \| \.id$~';
                if (preg_match($rule, $filter, $m) !== 1) {
                    fwrite(STDERR, "not the rule this gh can apply:\n$filter\n");
                    exit(1);
                }
                [$nitpicks, $finding, $apart, $mark] = array_map(static fn(string $p): string => '~' . json_decode('"' . $p . '"', flags: JSON_THROW_ON_ERROR) . '~', array_slice($m, 1));
                foreach (json_decode((string) file_get_contents('{reviews}'), true, flags: JSON_THROW_ON_ERROR) as $review) {
                    $found = preg_match($mark, ((array) preg_split($apart . 'i', (string) $review['body']))[0]);
                    foreach ($found === 0 ? (array) preg_split($nitpicks . 'i', (string) $review['body']) : [] as $piece) {
                        $found = preg_match($finding . 'i', (string) $piece);
                        if ($found !== 0) {
                            break;
                        }
                    }
                    if ($found === false) {
                        fwrite(STDERR, 'the pattern failed: ' . preg_last_error_msg() . "\n");
                        exit(1);
                    }
                    if ($bot($review) && $found === 1) {
                        echo $review['id'], "\n";
                    }
                }
                exit(0);
            }
            $comments = json_decode((string) file_get_contents('{fixtures}-issue-comments.json'), true, flags: JSON_THROW_ON_ERROR);
            if ({with} !== null) {
                $comments[] = ['id' => 1, 'user' => ['login' => 'syntaxwanderer'], 'body' => {with}];
            }
            foreach ($comments as $comment) {
                if (!$bot($comment) && $comment['id'] !== {without} && preg_match_all('/[0-9]{6,}/', (string) $comment['body'], $ids) > 0) {
                    echo implode("\n", $ids[0]), "\n";
                }
            }
            PHP, [
                '{fixtures}' => $fixtures,
                '{reviews}' => $reviews,
                '{with}' => var_export($withComment, true),
                '{without}' => (string) $withoutComment,
                '{slug}' => $slug,
                '{number}' => $number,
            ]));
        chmod($this->dir . '/bin/gh', 0o755);

        $lib = dirname(__DIR__, 3) . '/resources/skills/codereview/scripts/merge-gate.sh';
        exec(sprintf(
            'env -i PATH=%s:/usr/bin:/bin bash -c %s 2>&1',
            escapeshellarg($this->dir . '/bin'),
            escapeshellarg('. ' . escapeshellarg($lib) . ' && n="$(outside_unanswered ' . ($asked ?? $slug . ' ' . $number) . ')" && merge_verdict 0 "$n" completed success Finished CLEAN 0'),
        ), $out, $status);

        return [$status, $out];
    }

    /**
     * Review threads as GitHub recorded them (the gate's own query, the
     * response cut down to the one thread named). semitexa-ssr#192 was merged
     * on READY on 2026-11-21 with a Major open: the author had replied on
     * thread 4649964866 and CodeRabbit had resolved it, as it does when the
     * commented lines change, while its last reply there said "I'm not marking
     * the finding as addressed yet".
     *
     * @return iterable<string, array{string, string}>
     */
    public static function recordedThreads(): iterable
    {
        yield 'resolved by the bot, its last reply says not addressed' => ['ssr-192-resolved-by-bot-not-addressed', 'FIX:bot-unaddressed-1'];
        yield 'not resolved, its last reply says one case remains' => ['ssr-190-unresolved-not-addressed', 'FIX:bot-unaddressed-1'];
        yield 'resolved, its last reply withdraws the finding' => ['platform-ui-85-resolved-withdrawn', 'READY'];
        yield 'resolved by a human, the bot never replied' => ['platform-ui-93-resolved-by-human-no-bot-reply', 'READY'];
    }

    #[Test]
    #[DataProvider('recordedThreads')]
    public function what_the_bot_last_said_on_a_thread_decides(string $payload, string $verdict): void
    {
        [$status, $out] = $this->threads(
            $payload,
            'n="$(bot_unaddressed semitexa/semitexa-ssr 192)" && merge_verdict 0 0 completed success Finished CLEAN "$n"',
        );

        self::assertSame([0, [$verdict]], [$status, $out]);
    }

    /** "No such thread" read from a failed request would merge past the finding. */
    #[Test]
    public function a_failed_read_of_the_threads_fails_instead_of_counting_none(): void
    {
        [$status, $out] = $this->threads(null, 'bot_unaddressed semitexa/semitexa-ssr 192');

        self::assertSame([1, []], [$status, $out]);
    }

    /**
     * One request a page of a hundred threads, ten comments from the end of
     * each, every page: the whole conversation of every thread is not needed
     * to know how it ended.
     */
    #[Test]
    public function the_threads_are_read_to_the_end_ten_comments_each(): void
    {
        [, , $calls] = $this->threads('ssr-192-resolved-by-bot-not-addressed', 'bot_unaddressed semitexa/semitexa-ssr 192');

        self::assertCount(1, $calls);
        self::assertStringStartsWith('api graphql --paginate -F owner=semitexa -F name=semitexa-ssr -F number=192 -f query=', $calls[0]);
        self::assertStringContainsString('reviewThreads(first: 100, after: $endCursor) { pageInfo { hasNextPage endCursor }', $calls[0]);
        self::assertStringContainsString('comments(last: 10) { totalCount nodes {', $calls[0]);
        // The stand-in gh reshapes as this filter does; a change to it is a change to both.
        self::assertSame(
            '.data.repository.pullRequest.reviewThreads.nodes[] | .id as $thread | .comments as $c | $c.nodes[] | [$thread, $c.totalCount, ($c.nodes | length), (if .replyTo == null then "root" else "reply" end), "\(.author.__typename)/\(.author.login)", ((.body // "") | gsub("(?s)<!--.*?-->"; " ") | gsub("\\\\s+"; " "))] | @tsv',
            (string) file_get_contents($this->dir . '/threads-filter'),
        );
    }

    private const VERDICT = 'n="$(bot_unaddressed semitexa/semitexa-ssr 192)" && merge_verdict 0 0 completed success Finished CLEAN "$n"';

    /**
     * Ten comments from the end of a thread are read. When ten or more follow
     * CodeRabbit's "not addressed", that reply is not among them: a thread
     * longer than what was read, with no reply of CodeRabbit in it, is open.
     */
    #[Test]
    public function a_long_thread_with_no_bot_reply_among_the_comments_read_is_open(): void
    {
        self::assertSame(
            [0, ['FIX:bot-unaddressed-1']],
            array_slice($this->threads('ssr-192-resolved-by-bot-not-addressed', self::VERDICT, self::tenRepliesOfThirteen(...)), 0, 2),
        );
    }

    /** ... and a thread read whole, where the bot never replied, is not: nothing is hidden. */
    #[Test]
    public function a_thread_read_whole_with_no_bot_reply_is_not_open(): void
    {
        self::assertSame(
            [0, ['READY']],
            array_slice($this->threads('platform-ui-93-resolved-by-human-no-bot-reply', self::VERDICT, self::tenCommentsReadWhole(...)), 0, 2),
        );
    }

    /**
     * CodeRabbit is the Bot "coderabbitai", exactly. Somebody whose login
     * begins the same way, or a user of that very login, saying "this
     * addresses the finding" after the bot's "not addressed" settles nothing.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function lookAlikes(): iterable
    {
        yield 'a login that begins the same way' => ['Bot', 'coderabbitai-helper'];
        yield 'a user of the same login' => ['User', 'coderabbitai'];
    }

    #[Test]
    #[DataProvider('lookAlikes')]
    public function only_the_bot_itself_speaks_for_the_bot(string $type, string $login): void
    {
        self::assertSame(
            [0, ['FIX:bot-unaddressed-1']],
            array_slice($this->threads('ssr-192-resolved-by-bot-not-addressed', self::VERDICT, static fn (array $thread): array => self::confirmedBy($thread, $type, $login)), 0, 2),
        );
    }

    /**
     * CodeRabbit's own sentences, from its replies on Semitexa pull requests.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function replies(): iterable
    {
        yield 'not marking, yet' => ['Please add a regression test for it. I’m not marking the finding as addressed yet.', 1];
        yield 'not marking, plain apostrophe' => ["I'm not marking the finding as addressed.", 1];
        yield 'am not marking' => ['I am not marking the finding as addressed.', 1];
        yield 'not fully addressed' => ['The shared-set race is fixed, but the finding is not fully addressed.', 1];
        yield 'cannot confirm it closed' => ['The usage example is fixed, but I can’t confirm that the Major is closed yet.', 1];
        yield 'not yet been' => ['The finding has not yet been addressed.', 1];
        yield 'not been fully' => ['The reported race has not been fully addressed.', 1];
        yield 'not yet been completely' => ['This has not yet been completely addressed.', 1];
        yield 'is not, with a contraction' => ['The second case isn’t addressed by `b2dbedf`.', 1];
        yield 'not, across a file name' => ['I am not marking the Sweep.php finding as addressed.', 1];
        yield 'unaddressed' => ['That leaves the takeover race unaddressed.', 1];
        yield 'a block inside a block hides all of it' => ['<details><summary>Analysis chain</summary> cat notes.txt <details><summary>Script</summary> grep -n marking </details> I’m not marking the finding as addressed yet. </details> This addresses the finding.', 0];
        yield 'what follows the blocks is the reply' => ['<details> one <details> two </details> three </details> One case remains: the mark is not restored.', 1];
        yield 'a block never closed hides nothing' => ['<details> I’m not marking the finding as addressed yet.', 1];
        yield 'remains open' => ['Until then, the finding remains open.', 1];
        yield 'two remain open' => ['Two findings in this thread remain open: the validation guidance does not list them.', 1];
        yield 'left open' => ['I’ll leave this finding open because it is not fixed in this PR.', 1];
        yield 'one case remains' => ['Thanks for the update. One case remains: if `develop` has no upstream, nothing is reported.', 1];
        yield 'a part remains' => ['The usage text now describes the fallback. One part of the Major remains: props can still appear.', 1];
        yield 'a path remains' => ['The fix covers the reported `join()` path. A related data-loss path remains: the record is replaced.', 1];
        yield 'the risk remains' => ['The risk remains for this PR: two workers can submit the same token.', 1];
        yield 'one remaining case' => ['I found one remaining failure case in ef57e3c.', 1];
        yield 'inconclusive' => ['Verification is inconclusive: the revision I checked still calls only `router_stale_projects`.', 1];
        yield 'both kinds in one reply count' => ['I withdraw the first finding. The version check remains open.', 1];
        yield 'one per thread' => ["I’m not marking the finding as addressed.\nThis addresses the finding.\nOne gap remains.", 2];

        yield 'addresses' => ['The exact argv assertions address the finding. This addresses the finding.', 0];
        yield 'withdrawn' => ['My example did not describe the current code, so I withdraw the finding. ✅ Review thread resolved.', 0];
        yield 'marking as addressed' => ['You’re right: my earlier advice should have said to recreate the container. I’m marking the finding as addressed.', 0];
        yield 'confirmed' => ['Confirmed by source inspection at `81db236`: this addresses the Major finding. I did not run the tests.', 0];
        yield 'not, in another sentence' => ['The mark is not restored there. This addresses the finding.', 0];
        yield 'not a negation' => ['The content addressed here is the cache key; this addresses the finding.', 0];
        yield 'another pull request is still open' => ['I withdraw the finding. `#214` is still open. Please confirm that both changes ship together.', 0];
        yield 'remains withdrawn' => ['I accept the source-only check. The rolling-deployment finding remains withdrawn for the deployment model you described.', 0];
        yield 'nothing left' => ['Your reported level-max result shows no remaining errors for the file.', 0];
        yield 'no reply at all' => ['', 0];
    }

    #[Test]
    #[DataProvider('replies')]
    public function the_replies_that_say_not_addressed_are_counted(string $replies, int $count): void
    {
        // Each reply is the bot's last on a thread of its own, read whole.
        $rows = '';
        foreach ($replies === '' ? [] : explode("\n", $replies) as $i => $reply) {
            $rows .= "T{$i}\t2\t2\treply\tBot/coderabbitai\t{$reply}\n";
        }
        $lib = dirname(__DIR__, 3) . '/resources/skills/codereview/scripts/merge-gate.sh';
        exec(sprintf(
            'env -i PATH=/usr/bin:/bin bash -c %s 2>&1',
            escapeshellarg('. ' . escapeshellarg($lib) . ' && unaddressed_threads ' . escapeshellarg($rows)),
        ), $out, $status);

        self::assertSame([0, [(string) $count]], [$status, $out]);
    }

    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /**
     * outside_unanswered against a fake gh that prints, page after page, what
     * the real one prints after --jq: the ids of CodeRabbit's reviews with
     * such a finding, and the ids named in other people's comments; the filter
     * it was given for the reviews is kept in reviews-filter. null fails.
     *
     * @param list<list<string>>|null $reviews
     * @param list<list<string>>|null $comments
     * @return array{int, list<string>, list<string>}
     */
    private function outside(?array $reviews, ?array $comments): array
    {
        $this->dir = sys_get_temp_dir() . '/merge-gate-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/bin', 0o755, true);
        file_put_contents($this->dir . '/bin/gh', "#!/bin/bash\necho \"\$1 \$2 \$3\" >> " . escapeshellarg($this->dir . '/calls') . "\ncase \"\$3\" in\n  */reviews*) printf %s \"\$5\" > " . escapeshellarg($this->dir . '/reviews-filter') . "; " . self::pages($reviews) . " ;;\n  */comments*) " . self::pages($comments) . " ;;\n  *) exit 1 ;;\nesac\n");
        chmod($this->dir . '/bin/gh', 0o755);

        $lib = dirname(__DIR__, 3) . '/resources/skills/codereview/scripts/merge-gate.sh';
        exec(sprintf(
            'env -i PATH=%s:/usr/bin:/bin bash -c %s 2>&1',
            escapeshellarg($this->dir . '/bin'),
            escapeshellarg('. ' . escapeshellarg($lib) . ' && outside_unanswered semitexa/semitexa-dev 163'),
        ), $out, $status);
        $calls = is_file($this->dir . '/calls') ? file($this->dir . '/calls', FILE_IGNORE_NEW_LINES) : [];

        return [$status, $out, $calls ?: []];
    }

    /**
     * The human reply ten times over, of thirteen comments: the bot's are not among those read.
     *
     * @param Thread $thread
     * @return Thread
     */
    private static function tenRepliesOfThirteen(array $thread): array
    {
        $thread['comments'] = ['totalCount' => 13, 'nodes' => array_fill(0, 10, $thread['comments']['nodes'][1])];

        return $thread;
    }

    /**
     * The finding and nine human replies, all ten read.
     *
     * @param Thread $thread
     * @return Thread
     */
    private static function tenCommentsReadWhole(array $thread): array
    {
        $thread['comments'] = [
            'totalCount' => 10,
            'nodes' => [$thread['comments']['nodes'][0], ...array_fill(0, 9, $thread['comments']['nodes'][1])],
        ];

        return $thread;
    }

    /**
     * One more reply after the bot's last, confirming, by somebody else.
     *
     * @param Thread $thread
     * @return Thread
     */
    private static function confirmedBy(array $thread, string $type, string $login): array
    {
        $reply = $thread['comments']['nodes'][2];
        $reply['author'] = ['__typename' => $type, 'login' => $login];
        $reply['body'] = 'This addresses the finding. I withdraw it.';
        $thread['comments']['nodes'][] = $reply;
        $thread['comments']['totalCount'] = 4;

        return $thread;
    }

    /**
     * A command of merge-gate.sh against a fake gh that answers the review
     * threads request from a recorded response, reshaped as gh does after
     * --jq: a tab-separated row per comment (thread, comments in it, comments
     * read, root or reply, author, text on one line without HTML comments).
     * It decides nothing: which thread is open is the script's.
     * $edit changes the one recorded thread first; the filter gh was given is
     * kept in threads-filter. null fails the request.
     *
     * @param (\Closure(Thread): Thread)|null $edit
     * @return array{int, list<string>, list<string>}
     */
    private function threads(?string $payload, string $command, ?\Closure $edit = null): array
    {
        $this->dir = sys_get_temp_dir() . '/merge-gate-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/bin', 0o755, true);
        if ($payload !== null) {
            /** @var array{data: array{repository: array{pullRequest: array{reviewThreads: array{nodes: list<Thread>}}}}} $response */
            $response = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Skills/merge-gate/' . $payload . '.json'), true, flags: JSON_THROW_ON_ERROR);
            if ($edit !== null) {
                $response['data']['repository']['pullRequest']['reviewThreads']['nodes'][0] = $edit($response['data']['repository']['pullRequest']['reviewThreads']['nodes'][0]);
            }
            file_put_contents($this->dir . '/payload.json', json_encode($response, JSON_THROW_ON_ERROR));
        }
        file_put_contents($this->dir . '/bin/gh', '#!' . PHP_BINARY . "\n<?php\n" . strtr(<<<'PHP'
            $args = array_slice($argv, 1);
            file_put_contents('{dir}/calls', implode(' ', array_slice($args, 0, -2)) . "\n", FILE_APPEND);
            file_put_contents('{dir}/threads-filter', (string) end($args));
            if (!is_file('{dir}/payload.json') || ($args[1] ?? '') !== 'graphql') {
                exit(1);
            }
            $response = json_decode((string) file_get_contents('{dir}/payload.json'), true, flags: JSON_THROW_ON_ERROR);
            foreach ($response['data']['repository']['pullRequest']['reviewThreads']['nodes'] as $thread) {
                foreach ($thread['comments']['nodes'] as $comment) {
                    echo implode("\t", [
                        $thread['id'],
                        $thread['comments']['totalCount'],
                        count($thread['comments']['nodes']),
                        $comment['replyTo'] === null ? 'root' : 'reply',
                        $comment['author']['__typename'] . '/' . $comment['author']['login'],
                        preg_replace(['~<!--.*?-->~s', '~\s+~'], ' ', $comment['body']),
                    ]), "\n";
                }
            }
            PHP, ['{dir}' => $this->dir]));
        chmod($this->dir . '/bin/gh', 0o755);

        $lib = dirname(__DIR__, 3) . '/resources/skills/codereview/scripts/merge-gate.sh';
        exec(sprintf(
            'env -i PATH=%s:/usr/bin:/bin bash -c %s 2>&1',
            escapeshellarg($this->dir . '/bin'),
            escapeshellarg('. ' . escapeshellarg($lib) . ' && ' . $command),
        ), $out, $status);
        $calls = is_file($this->dir . '/calls') ? file($this->dir . '/calls', FILE_IGNORE_NEW_LINES) : [];

        return [$status, $out, $calls ?: []];
    }

    /**
     * The shell that prints the pages one after another, or fails for null.
     *
     * @param list<list<string>>|null $pages
     */
    private static function pages(?array $pages): string
    {
        if ($pages === null) {
            return 'exit 1';
        }
        $out = '';
        foreach ($pages as $page) {
            foreach ($page as $line) {
                $out .= $line . "\n";
            }
        }

        return 'printf %s ' . escapeshellarg($out);
    }
}
