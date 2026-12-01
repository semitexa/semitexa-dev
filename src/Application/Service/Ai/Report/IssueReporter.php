<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Report;

use Semitexa\Dev\Application\Service\Ai\Verify\ProcessRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\ShellProcessRunner;

/**
 * Publishes a {@see DefectReport} to the Semitexa issue tracker through the
 * locally authenticated `gh` CLI.
 *
 * Deliberately fail-soft: when `gh` is missing or unauthenticated the report is
 * written to disk instead of being dropped. A tool built to stop losing defects
 * must not lose them itself when its transport is unavailable.
 */
final class IssueReporter
{
    /** Below what GitHub and the browsers accept for a URL (about 8 KB). */
    public const MAX_URL_LENGTH = 7000;

    private const CUT_NOTE = "\n\n… (cut to fit a URL: paste the rest from the draft in var/ai-report/)";

    /**
     * Intake for reports whose owning package the reporter cannot identify —
     * which is most of them, since an agent in a consumer project rarely knows
     * whether a defect belongs to orm, ssr or core.
     *
     * A dedicated intake repository was considered and deliberately deferred:
     * its advantages (one dedup surface, one page to read the backlog from) both
     * scale with volume, and the whole organisation has seen four issues in its
     * lifetime. An empty repository is maintenance without benefit. Revisit when
     * reports arrive often enough that they crowd out core's own issues — the
     * move is this constant plus a release.
     */
    public const string DEFAULT_REPO = 'semitexa/semitexa-core';

    public function __construct(
        private readonly string $projectRoot,
        private readonly ProcessRunner $runner = new ShellProcessRunner(),
    ) {}

    /** `gh` present AND authenticated. */
    public function canPublish(): bool
    {
        $probe = $this->runner->run(['gh', 'auth', 'status'], $this->projectRoot);

        return $probe['exit'] === 0;
    }

    /**
     * Existing open issues that look like the same defect.
     *
     * @return list<array{number: int, title: string, url: string}>
     */
    public function findDuplicates(DefectReport $report, string $repo): array
    {
        $terms = $report->searchTerms();
        if ($terms === '') {
            return [];
        }

        $result = $this->runner->run([
            'gh', 'issue', 'list',
            '--repo', $repo,
            '--state', 'open',
            '--search', $terms,
            '--limit', '5',
            '--json', 'number,title,url',
        ], $this->projectRoot);

        if ($result['exit'] !== 0) {
            return [];
        }

        $decoded = json_decode($result['output'], true);
        if (!is_array($decoded)) {
            return [];
        }

        $issues = [];
        foreach ($decoded as $row) {
            if (!is_array($row) || !isset($row['number'], $row['title'], $row['url'])) {
                continue;
            }
            $issues[] = [
                'number' => (int) $row['number'],
                'title'  => (string) $row['title'],
                'url'    => (string) $row['url'],
            ];
        }

        return $issues;
    }

    /** @return array{ok: bool, url: string, error: string} */
    public function publish(DefectReport $report, string $repo): array
    {
        $bodyFile = $this->writeTempBody($report);

        try {
            $result = $this->runner->run([
                'gh', 'issue', 'create',
                '--repo', $repo,
                '--title', $report->title,
                '--body-file', $bodyFile,
            ], $this->projectRoot);
        } finally {
            @unlink($bodyFile);
        }

        if ($result['exit'] !== 0) {
            return ['ok' => false, 'url' => '', 'error' => $result['output']];
        }

        return ['ok' => true, 'url' => trim($result['output']), 'error' => ''];
    }

    /**
     * Add this sighting to an existing issue rather than opening a duplicate.
     *
     * @return array{ok: bool, url: string, error: string}
     */
    public function addSighting(DefectReport $report, string $repo, int $issueNumber): array
    {
        $versions = $report->versions === []
            ? 'unknown versions'
            : implode(', ', array_map(
                static fn (string $name, string $v): string => $name . ' ' . $v,
                array_keys($report->versions),
                array_values($report->versions),
            ));

        // Sightings post with no operator review, so the fence has to be right
        // without anyone looking at it first.
        $fence = DefectReport::fenceFor($report->evidence);

        $body = "Seen again on {$versions}.\n\n"
            . "**Workaround applied:** {$report->workaround}\n\n"
            . "<details><summary>Evidence</summary>\n\n{$fence}\n{$report->evidence}\n{$fence}\n\n</details>";

        $result = $this->runner->run([
            'gh', 'issue', 'comment', (string) $issueNumber,
            '--repo', $repo,
            '--body', $body,
        ], $this->projectRoot);

        if ($result['exit'] !== 0) {
            return ['ok' => false, 'url' => '', 'error' => $result['output']];
        }

        return ['ok' => true, 'url' => trim($result['output']), 'error' => ''];
    }

    /**
     * Fallback when publishing is impossible. Returns the path written.
     */
    public function saveDraft(DefectReport $report, string $repo): string
    {
        $dir = $this->projectRoot . '/var/ai-report';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $report->fingerprint());
        $slug = trim($slug, '-');
        $slug = $slug === '' ? 'report' : mb_substr($slug, 0, 60);

        // The fingerprint is title-derived and deliberately collision-prone —
        // that is what makes de-duplication work. Reusing it verbatim as a
        // filename turned the same property into silent data loss: a second
        // unpublished draft would overwrite the first. Suffix instead.
        $path = sprintf('%s/%s.md', $dir, $slug);
        for ($n = 2; file_exists($path); $n++) {
            $path = sprintf('%s/%s-%d.md', $dir, $slug, $n);
        }

        // A developer whose company lives on GitLab has neither gh nor a GitHub
        // login (dec-projects-are-host-neutral): the browser is the way that
        // needs neither. gh stays the second way, for those who have it.
        $contents = "# {$report->title}\n\n"
            . "> Draft — not published.\n"
            . "> 1. Check it is not filed already: " . $this->searchUrl($report, $repo) . "\n"
            . "> 2. File it in a browser (title and body filled in, nothing is sent until you submit): " . $this->newIssueUrl($report, $repo) . "\n"
            . "> Or, with the gh CLI: `gh issue create --repo {$repo} --title \"{$report->title}\" --body-file " . $path . "`\n\n"
            . $report->toMarkdown() . "\n";

        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * The tracker's new-issue form with the report filled in, for a browser:
     * it needs no gh and no token, and the person sees the issue and submits
     * it, so nothing reaches the public tracker without them.
     *
     * A browser and GitHub both refuse a very long URL, so a body that does
     * not fit is cut and says where the rest is.
     */
    public function newIssueUrl(DefectReport $report, string $repo): string
    {
        $body = $report->toMarkdown();
        $url = self::issueFormUrl($repo, $report->title, $body);
        $cut = $body;
        while (strlen($url) > self::MAX_URL_LENGTH && $cut !== '') {
            $cut = self::shorter($cut, strlen($url) - self::MAX_URL_LENGTH);
            $url = self::issueFormUrl($repo, $report->title, $cut . self::CUT_NOTE);
        }
        // The title has no length limit of its own, and a body cut to nothing
        // still left a long one over the limit (review, dev#323): it is cut too.
        $title = $report->title;
        while (strlen($url) > self::MAX_URL_LENGTH && $title !== '') {
            $title = self::shorter($title, strlen($url) - self::MAX_URL_LENGTH);
            $url = self::issueFormUrl($repo, $title . '…', self::CUT_NOTE);
        }

        return $url;
    }

    /** The tracker's issue search for this report's terms: the duplicate check, without gh. */
    public function searchUrl(DefectReport $report, string $repo): string
    {
        return 'https://github.com/' . $repo . '/issues?' . http_build_query(['q' => 'is:issue ' . $report->searchTerms()], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The text cut by about as many characters as $over encoded bytes take.
     * A character costs 1 to 12 bytes once encoded, so its share is read from
     * the text itself: Cyrillic at 6 a character was cut to nothing in one step
     * when every character was counted as 3.
     */
    private static function shorter(string $text, int $over): string
    {
        $chars = mb_strlen($text);
        $perChar = max(1.0, strlen(rawurlencode($text)) / max(1, $chars));

        return mb_substr($text, 0, max(0, $chars - (int) ceil($over / $perChar) - 1));
    }

    private static function issueFormUrl(string $repo, string $title, string $body): string
    {
        return 'https://github.com/' . $repo . '/issues/new?' . http_build_query(['title' => $title, 'body' => $body], '', '&', PHP_QUERY_RFC3986);
    }

    private function writeTempBody(DefectReport $report): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'semitexa-report-');
        file_put_contents($file, $report->toMarkdown());

        return $file;
    }
}
