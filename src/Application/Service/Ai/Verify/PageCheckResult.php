<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * Reads what the browser saw on a page {@see PageCheckTargets} named.
 *
 * `bin/semitexa ai:verify` opens the pages on the host, in the e2e-runner, and
 * the page-check spec (resources/page-check) files one JSON per page under
 * var/run/verify-e2e/<run>/pages/<sha256 of the path>.json:
 *
 *     {"path": "/", "modes": {"light": {"status": 200, "html": true,
 *       "findings": ["color-contrast x3", "no skin: --ui-surface-page is not set"]}, "dark": {…}}}
 *
 * Both modes are required: on 2026-11-07 light passed and dark held light text
 * on white. A page with no result, or one the browser could not reach, is
 * incomplete and says why: a gate that cannot check must not pass.
 */
final readonly class PageCheckResult
{
    public const MODES = ['light', 'dark'];

    /** @param (\Closure(string): (string|false))|null $read how an asset manifest is read; tests give one that fails */
    public function __construct(
        private string $projectRoot,
        private ?string $runId,
        private ?\Closure $read = null,
    ) {}

    public static function fromEnvironment(string $projectRoot): self
    {
        $run = getenv(E2eSpecResultCheck::RUN_ENV);

        return new self($projectRoot, is_string($run) && $run !== '' ? $run : null);
    }

    /** The file the spec writes a page to: one per path, and per host when it is a tenant's (review, dev#392). */
    public static function fileName(string $path, string $host = ''): string
    {
        return hash('sha256', $host === '' ? $path : "{$host}\t{$path}") . '.json';
    }

    /** The tenant host a page target is opened on, '' for the base URL. */
    private static function hostOf(VerificationTarget $target): string
    {
        $host = $target->commandInput['host'] ?? '';

        return is_string($host) ? $host : '';
    }

    private static function pathOf(VerificationTarget $target): string
    {
        $path = $target->commandInput['path'] ?? '';

        return is_string($path) ? $path : '';
    }

    public function check(VerificationTarget $target): VerificationResult
    {
        $path = self::pathOf($target);
        if ($this->runId === null || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}\z/', $this->runId) !== 1) {
            return self::notRun($target, "{$path} was NOT opened: pages are opened on the host, and this verification was not started by bin/semitexa ai:verify");
        }

        $dir = $this->projectRoot . '/' . E2eSpecResultCheck::RESULTS_DIR . '/' . $this->runId;
        $onHost = self::hostOf($target);
        if ($onHost !== '' && !PageHosts::usable($onHost)) {
            return self::notRun($target, "{$path} was NOT opened: its tenant's domain {$onHost} is not a host name a URL can carry; fix TENANT_<ID>_DOMAIN");
        }
        $raw = @file_get_contents("{$dir}/pages/" . self::fileName($path, $onHost));
        $seen = self::ownStylesheets(is_string($raw) ? json_decode($raw, true) : null);
        // What the browser saw on another host is no evidence for this page (review, dev#392).
        if (is_array($seen) && ($seen['host'] ?? '') !== $onHost) {
            return self::notRun($target, "{$path} was NOT opened on " . ($onHost !== '' ? $onHost : 'the base URL') . ': the page check filed it for another host');
        }
        if (!is_array($seen) || !is_array($seen['modes'] ?? null)) {
            $host = @file_get_contents("{$dir}/pages.txt");
            $log = is_file("{$dir}/pages.log") ? 'the page check filed nothing for it; its log ends: ' . SignalText::lastLine((string) file_get_contents("{$dir}/pages.log")) : null;
            $host = is_string($host) && trim($host) !== '' ? $host : ($log ?? @file_get_contents("{$dir}/host.txt"));
            $why = is_string($host) && trim($host) !== '' ? trim($host) : 'the host filed nothing for it (the runner did not start, or the page check failed before it)';

            return self::notRun($target, "{$path} was NOT opened: {$why}");
        }

        $deliberate = $this->deliberateRedirect($path, $seen['modes'], $target->triggeredBy);
        if ($deliberate !== null) {
            return new VerificationResult($target, VerificationResult::STATUS_SKIPPED, 0, $deliberate, required: false);
        }

        $offSite = self::sentOffSite($seen['modes']);
        if ($offSite !== null) {
            // Required until settle() finds the change shown on another page.
            return self::notRun($target, "{$path} {$offSite} in light and dark: another site, which cannot show the change");
        }

        $found = [];
        $missing = [];
        $html = true;
        $fragment = true;
        $noContent = true;
        $nonHtmlModes = [];
        $htmlModes = [];
        foreach (self::MODES as $mode) {
            $view = $seen['modes'][$mode] ?? null;
            if (is_array($view) && !is_int($view['status'] ?? null)) {
                $missing[] = "a malformed result in {$mode}";
                continue;
            }
            $status = is_array($view) ? (int) $view['status'] : 0;
            if (!is_array($view) || $status === 0) {
                $missing[] = !is_array($view) ? "not opened in {$mode}" : "could not be reached in {$mode}: " . SignalText::compress((string) ($view['error'] ?? 'no response'));
                continue;
            }
            if ($status >= 400) {
                $found[] = "{$mode}: HTTP {$status}";
            }
            // A result has to say what was checked: a bare status is no evidence (review dev#216).
            if (!is_bool($view['html'] ?? null) || !is_array($view['findings'] ?? null) || !is_array($view['stylesheets'] ?? null)) {
                $missing[] = "a malformed result in {$mode}";
                continue;
            }
            // Sent elsewhere (a sign-in page, say): what was looked at is not this page. A fragment
            // reached that way is another route's answer too (review, dev#256), and so is a non-HTML
            // one: its skip is not required, so it must be this route's own (review, dev#262).
            $isFragment = ($view['fragment'] ?? false) === true;
            $landed = is_string($view['landed'] ?? null) ? $view['landed'] : $path;
            if (rtrim(rawurldecode($landed), '/') !== rtrim(rawurldecode($path), '/')) {
                $missing[] = "redirected to {$landed} in {$mode}";
                continue;
            }
            if ($view['html'] === false) {
                $html = false;
                $nonHtmlModes[] = $mode;
                $fragment = $fragment && $isFragment;
                // 204/205 by the spec's own request: Chromium aborts a navigation to one (tk-page-check-no-content).
                $noContent = $noContent && ($view['noContent'] ?? false) === true && in_array($status, [204, 205], true);
                continue;
            }
            $fragment = false;
            $noContent = false;
            $htmlModes[] = $mode;
            foreach ($view['findings'] as $finding) {
                $found[] = "{$mode}: " . (string) $finding;
            }
        }

        // 404 in both modes for a route whose declaring file is newer than the
        // running server: its workers cannot have loaded it, so the page is not
        // broken, the server is behind (tk-page-check-stale-route; a Guard run
        // read "HTTP 404" as its own bug). Without that evidence a 404 stays the
        // failure it may be: an existing route that now answers 404 is one
        // (review, dev#226).
        $notFound = 0;
        foreach (self::MODES as $mode) {
            $notFound += (int) ((($seen['modes'][$mode] ?? null)['status'] ?? null) === 404);
        }
        if ($notFound === count(self::MODES) && $this->declaredSinceServerStart((string) ($target->commandInput['declared_in'] ?? ''))) {
            // New or edited, the server answers from that file as it was when it
            // started: its answer says nothing about this change (review, dev#226).
            return self::notRun($target, "{$path} answered 404 from the running server, but the file that declares the route changed after it started: "
                . 'the server answers from the code before that change, not this one. Restart it (bin/semitexa server:restart app) and verify again');
        }

        // 404 by design: a page a site has not switched on (sign-up while registration is closed)
        // answers 404 with a page of its own, and its payload says so on a line of its own,
        // `// verify:accept-not-found <why>` (tk-page-check-deliberate-not-found). Only with the
        // server known to have loaded that file, both modes an HTML 404 and nothing else found:
        // the document's own "Failed to load resource" line once per mode, nothing more. Without
        // the line a 404 stays the failure it may be (review, dev#226).
        $declaredIn = is_string($target->commandInput['declared_in'] ?? null) ? $target->commandInput['declared_in'] : '';
        $accepted = $notFound === count(self::MODES) && $missing === [] && $nonHtmlModes === []
            ? self::acceptedNotFound($declaredIn)
            : null;
        // The answers must come from this workspace's app, started after the file was saved and
        // before the browser's first request: a configured URL may reach another instance, and a
        // restart during the check would vouch for answers its process never gave (review, dev#388).
        $openedAt = $seen['openedAt'] ?? null;
        if ($accepted !== null && self::openedHere($seen['origin'] ?? null)
            && (is_int($openedAt) || is_float($openedAt)) && $this->declaredBeforeServerStart($declaredIn, (float) $openedAt)
            && $this->savedBefore($target->triggeredBy, (float) $openedAt)
            && self::withoutOwnNotFound($found) === []
            && !$this->anyStylesheetUnloaded($target->triggeredBy, self::stylesheetsIn($seen['modes'], 'light'))
            && !$this->anyStylesheetUnloaded($target->triggeredBy, self::stylesheetsIn($seen['modes'], 'dark'))) {
            $shown = is_string($target->commandInput['path'] ?? null) ? $target->commandInput['path'] : '';

            // The page's verdict, not coverage: a declared 404 may render another template than
            // the changed one that chose the page, so it vouches for no changed file (review, dev#388).
            $verdictOnly = new VerificationTarget($target->type, $target->id, $target->reason, [], $target->commandName, $target->commandInput, $target->filePath, $target->testFilter);

            return new VerificationResult($verdictOnly, VerificationResult::STATUS_PASS, 0, sprintf('%s answers 404 by design (%s), opened in light and dark: no contrast, label or skin finding; credits no changed file', $shown, $accepted));
        }

        // A page in one mode and no page in the other is not "no page": what the other mode showed was
        // never looked at as this one, so it is no pass and no skip either (review, dev#260).
        // Said only when the other mode was a page: one not reached is reported as that (independent review).
        if ($nonHtmlModes !== [] && $htmlModes !== []) {
            $missing[] = 'not an HTML page in ' . implode(', ', $nonHtmlModes) . ' while it was one in the other mode';
        }

        if ($missing !== []) {
            // A finding already seen is a failure, whatever the other mode could not show (review dev#216).
            return $found !== []
                ? new VerificationResult($target, VerificationResult::STATUS_FAIL, 1, SignalText::compress("{$path} — " . implode('; ', $missing) . '; ' . implode('; ', array_slice($found, 0, 6)) . (count($found) > 6 ? sprintf('; and %d more', count($found) - 6) : '')))
                : self::notRun($target, "{$path} was NOT checked: " . implode('; ', $missing));
        }

        if (!$html && $found === []) {
            // An error is a failure whatever its body; a working non-HTML answer is nothing a person reads.
            // Skipped and not required: the route was opened in both modes and answered, so there is no
            // page to look at, and a required skip left the whole run incomplete with nothing anyone could
            // fix (tk-verify-skipped-page-incomplete, found by a consumer's /gallery/cards answering 204).
            return new VerificationResult($target, VerificationResult::STATUS_SKIPPED, 0, match (true) {
                $fragment => "{$path} is an HTML fragment, not a page: it is seen inside the page that loads it",
                $noContent => "{$path} answers No Content: there is no page to look at",
                default => "{$path} is not an HTML page: nothing a person reads",
            }, required: false);
        }

        // In both modes: a page may load a stylesheet for one colour scheme only (review dev#216).
        $unloaded = array_values(array_unique(array_merge(
            $this->unloaded($target->triggeredBy, $seen['modes']['light']['stylesheets'] ?? null),
            $this->unloaded($target->triggeredBy, $seen['modes']['dark']['stylesheets'] ?? null),
        )));
        // An error page loads none of the page's stylesheets: the error is the result (independent review).
        $erred = array_filter($found, static fn (string $f): bool => preg_match('/^(?:light|dark): HTTP \d+$/', $f) === 1) !== [];
        if ($unloaded !== [] && !$erred) {
            // Only stylesheets changed, and this page loads none of them: whatever it shows, it is not the change.
            return self::notRun($target, "{$path} does not load " . implode(', ', $unloaded) . ': it cannot show that change' . ($found !== [] ? ' (it has findings of its own: ' . SignalText::compress(implode('; ', array_slice($found, 0, 3))) . ')' : ''));
        }

        if ($found === []) {
            return new VerificationResult($target, VerificationResult::STATUS_PASS, 0, "{$path} opened in light and dark: no contrast, label or skin finding");
        }

        return new VerificationResult(
            target:   $target,
            status:   VerificationResult::STATUS_FAIL,
            exitCode: 1,
            signal:   SignalText::compress("{$path} — " . implode('; ', array_slice($found, 0, 6)) . (count($found) > 6 ? sprintf('; and %d more', count($found) - 6) : '')),
        );
    }

    /**
     * A page the server sends to another site (a blog that moved to the public site, 301) shows
     * nothing of a change made here: not a failed check of the change, and never a pass. It is
     * skipped and not required only when every changed file that chose it is a stylesheet that
     * another page of this run, one that passed, was seen loading in both modes ({@see loads()}).
     * Otherwise it stays incomplete (tk-verify-page-check-off-site-redirect-incomplete).
     *
     * The static chain chooses pages; only a stylesheet seen loading excuses an off-site page. A
     * changed template never does: what {@see PageUsers} reads from the templates says which page
     * to open, not what Twig rendered there (`include ['a', 'b']` renders the first that exists),
     * and nothing the browser files tells one template from another (review, dev#312).
     *
     * @param list<VerificationResult> $results
     * @return list<VerificationResult>
     */
    public function settle(array $results): array
    {
        foreach ($results as $i => $result) {
            if ($result->target->type !== VerificationTarget::TYPE_PAGE || $result->status !== VerificationResult::STATUS_INCOMPLETE) {
                continue;
            }
            $path = self::pathOf($result->target);
            $offSite = self::sentOffSite($this->modesOf($path, self::hostOf($result->target)));
            if ($offSite === null) {
                continue;
            }
            try {
                $unshown = array_values(array_filter($result->target->triggeredBy, fn (string $file): bool => !$this->shownOnAnotherPage($file, $results)));
            } catch (\RuntimeException $e) {
                // An asset manifest that could not be read: reported as the executor reports one thrown from check().
                $results[$i] = self::notRun($result->target, 'verification could not complete: ' . SignalText::compress($e->getMessage()));
                continue;
            }
            $results[$i] = $unshown === [] && $result->target->triggeredBy !== []
                ? new VerificationResult($result->target, VerificationResult::STATUS_SKIPPED, 0, "{$path} {$offSite} in light and dark: another site, which cannot show the change; another opened page showed it", required: false)
                : self::notRun($result->target, $result->signal . '; no other opened page showed ' . implode(', ', array_map('basename', $unshown !== [] ? $unshown : ['it'])));
        }

        return $results;
    }

    /** @param list<VerificationResult> $results */
    private function shownOnAnotherPage(string $file, array $results): bool
    {
        // Only a stylesheet is seen loading. A template is never shown to have rendered.
        if (!str_ends_with($file, '.css')) {
            return false;
        }
        foreach ($results as $result) {
            if ($result->target->type !== VerificationTarget::TYPE_PAGE || $result->status !== VerificationResult::STATUS_PASS || !in_array($file, $result->target->triggeredBy, true)) {
                continue;
            }
            $modes = $this->modesOf(self::pathOf($result->target), self::hostOf($result->target));
            // A pass says any changed stylesheet loaded: this one has to, in both modes.
            if (!$this->anyStylesheetUnloaded([$file], $modes['light']['stylesheets'] ?? null) && !$this->anyStylesheetUnloaded([$file], $modes['dark']['stylesheets'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the browser filed, keeping only the stylesheets this workspace's app served: those from
     * the host the page was opened on or the base URL's. One from any other host (a CDN, another
     * site) at the same path is another file, and earned the credit of the changed one, which
     * could excuse an off-site page (tk-page-check-stylesheet-credit-by-origin). By host name:
     * the spec writes absolute hrefs, and an href with no host is the page's own.
     */
    private static function ownStylesheets(mixed $seen): mixed
    {
        if (!is_array($seen) || !is_array($seen['modes'] ?? null)) {
            return $seen;
        }
        $origin = $seen['origin'] ?? null;
        $own = array_filter([
            is_string($origin) ? strtolower((string) parse_url($origin, PHP_URL_HOST)) : '',
            is_string($seen['host'] ?? null) ? strtolower($seen['host']) : '',
        ], static fn (string $host): bool => $host !== '');
        foreach ($seen['modes'] as $mode => $view) {
            if (!is_array($view) || !is_array($view['stylesheets'] ?? null)) {
                continue;
            }
            $view['stylesheets'] = array_values(array_filter($view['stylesheets'], static function (mixed $href) use ($own): bool {
                $host = is_string($href) ? parse_url($href, PHP_URL_HOST) : null;

                return $host === null || in_array(strtolower((string) $host), $own, true);
            }));
            $seen['modes'][$mode] = $view;
        }

        return $seen;
    }

    /** @return array<mixed> what the browser filed for the page, [] when nothing */
    private function modesOf(string $path, string $host): array
    {
        if ($this->runId === null || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}\z/', $this->runId) !== 1) {
            return [];
        }
        $raw = @file_get_contents($this->projectRoot . '/' . E2eSpecResultCheck::RESULTS_DIR . "/{$this->runId}/pages/" . self::fileName($path, $host));
        $seen = self::ownStylesheets(is_string($raw) ? json_decode($raw, true) : null);
        // Filed for another host, it is not this page's, in settlement as in check() (review, dev#392).
        if (!is_array($seen) || ($seen['host'] ?? '') !== $host) {
            return [];
        }

        return is_array($seen['modes'] ?? null) ? $seen['modes'] : [];
    }

    /**
     * "answers 301 to https://…" when the route's own first answer is a 3xx that ends on the
     * same address of another site in every mode; null for anything else (a bounce by script,
     * a mode not reached, a different landing per mode, a landing on this site).
     *
     * @param array<mixed> $modes
     */
    private static function sentOffSite(array $modes): ?string
    {
        $landing = null;
        $code = null;
        foreach (self::MODES as $mode) {
            $view = $modes[$mode] ?? null;
            if (!is_array($view) || isset($view['error']) || !is_int($view['firstStatus'] ?? null) || $view['firstStatus'] < 300 || $view['firstStatus'] >= 400
                || !is_string($view['landed'] ?? null) || preg_match('#^https?://#i', $view['landed']) !== 1 || ($landing !== null && $view['landed'] !== $landing)) {
                return null;
            }
            $landing = $view['landed'];
            $code = $view['firstStatus'];
        }

        // MODES is never empty: every pass either returned null or set both.
        return "answers {$code} to {$landing}";
    }

    /** Whether $file changed after the running server started (its pid file is written at start). */
    /**
     * The reason a payload gives for answering 404 by design: a line `// verify:accept-not-found
     * <why>` in the file that declares the route, the why 20 characters or more. Null without one.
     */
    private static function acceptedNotFound(string $file): ?string
    {
        $source = $file !== '' ? @file_get_contents($file) : false;
        if (!is_string($source)) {
            return null;
        }
        // A `//` comment token of PHP's own, not a line inside a /* block */ or a string that
        // looks like one, and alone on its line, not after code (review, dev#388); the reason on
        // that line, 20 characters or more.
        // PHP's own line ends: byte-mode \R also splits on 0x85, a byte inside UTF-8 letters (review, dev#388).
        $lines = preg_split('/\r\n|\r|\n/', $source) ?: [];
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || $token[0] !== T_COMMENT || !str_starts_with($token[1], '//')) {
                continue;
            }
            $line = $lines[$token[2] - 1] ?? '';
            $at = strpos($line, $token[1]);
            if ($at === false || trim(substr($line, 0, $at)) !== '') {
                continue;
            }
            if (preg_match('#\A//[ \t]*verify:accept-not-found[ \t]+([^\r\n]*)#', $token[1], $m) === 1) {
                $why = trim($m[1]);

                return mb_strlen($why) >= 20 ? $why : null;
            }
        }

        return null;
    }

    /**
     * Whether every changed file that chose the page was saved before the browser's first
     * request: a template edited after the page was looked at would take credit for a look at
     * its older bytes (review, dev#388). A file that cannot be read is no evidence.
     *
     * @param list<string> $triggers
     */
    private function savedBefore(array $triggers, float $openedAt): bool
    {
        foreach ($triggers as $file) {
            $path = is_file($file) ? $file : $this->projectRoot . '/' . ltrim($file, '/');
            $saved = @filemtime($path);
            if ($saved === false || !is_readable($path) || $saved >= (int) floor($openedAt)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The findings left once a 404's own are taken out: "HTTP 404" and one console line for the
     * document per mode. A second such line is a stylesheet or a script that is missing too.
     *
     * @param list<string> $found
     * @return list<string>
     */
    private static function withoutOwnNotFound(array $found): array
    {
        $left = [];
        $taken = [];
        foreach ($found as $finding) {
            foreach (self::MODES as $mode) {
                if ($finding === "{$mode}: HTTP 404") {
                    continue 2;
                }
                if ($finding === "{$mode}: console: Failed to load resource: the server responded with a status of 404 (Not Found)" && !isset($taken[$mode])) {
                    $taken[$mode] = true;
                    continue 2;
                }
            }
            $left[] = $finding;
        }

        return $left;
    }

    /** @param array<mixed> $modes */
    private static function stylesheetsIn(array $modes, string $mode): mixed
    {
        $view = $modes[$mode] ?? null;

        return is_array($view) ? $view['stylesheets'] ?? null : null;
    }

    /** The runner's default, inside the app's own network: loopback. A configured public URL is not. */
    private static function openedHere(mixed $origin): bool
    {
        $host = is_string($origin) ? parse_url($origin, PHP_URL_HOST) : null;

        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * Positive evidence one server process loaded the file and gave every answer: its pid file
     * strictly newer than the file and older than the browser's first request. The same second
     * is no evidence: a file saved just after the start shares it, and a server started during
     * the check never gave the answers before it (review, dev#388).
     */
    private function declaredBeforeServerStart(string $file, float $openedAt): bool
    {
        $declared = $file !== '' ? @filemtime($file) : false;
        if ($declared === false) {
            return false;
        }
        foreach (['var/run/semitexa.pid', 'var/swoole.pid'] as $pid) {
            $started = @filemtime($this->projectRoot . '/' . $pid);
            if ($started !== false) {
                // Whole seconds: a pid file of second 100 may be a start at 100.8, after a request at 100.2.
                return $declared < $started && $started < (int) floor($openedAt);
            }
        }

        return false;
    }

    private function declaredSinceServerStart(string $file): bool
    {
        $declared = $file !== '' ? @filemtime($file) : false;
        if ($declared === false) {
            return false;
        }
        foreach (['var/run/semitexa.pid', 'var/swoole.pid'] as $pid) {
            $started = @filemtime($this->projectRoot . '/' . $pid);
            if ($started !== false) {
                return $declared > $started;
            }
        }

        return false;
    }

    /**
     * Whether a changed stylesheet among the triggers is not loaded by the page: each one on
     * its own, unlike unloaded(), which counts a page as showing the change when any of them
     * loads. A redirect is skipped only when its landing shows all of them (review, dev#263).
     *
     * @param list<string> $triggers
     */
    private function anyStylesheetUnloaded(array $triggers, mixed $loaded): bool
    {
        foreach ($triggers as $file) {
            if (str_ends_with($file, '.css') && !$this->loads($file, $loaded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The changed stylesheets the page did not load, when stylesheets are all that changed.
     * A template change cannot be told from the page, so it is never reported here.
     *
     * @param list<string> $triggers
     * @return list<string> their file names
     */
    private function unloaded(array $triggers, mixed $loaded): array
    {
        if ($triggers === [] || !is_array($loaded)) {
            return [];
        }
        $missing = [];
        foreach ($triggers as $file) {
            if (!str_ends_with($file, '.css')) {
                return [];
            }
            if (!$this->loads($file, $loaded)) {
                $missing[] = basename($file);
            }
        }

        // Any changed stylesheet the page loads makes it a page that can show the change.
        return count($missing) === count($triggers) ? $missing : [];
    }

    /**
     * Whether one of the hrefs a page loaded is the changed stylesheet. The one test of that,
     * wherever a stylesheet is judged loaded: its served path, whatever the `?v=` query.
     */
    private function loads(string $file, mixed $loaded): bool
    {
        $served = $this->servedAs($file);
        foreach (is_array($loaded) ? $loaded : [] as $href) {
            if ($served !== null && str_ends_with((string) parse_url((string) $href, PHP_URL_PATH), $served)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a changed stylesheet's served URL path ends with. With an asset manifest beside it
     * (Static/assets.json), the asset module and the path: /assets/showcase-kit/css/nav.css.
     * The path alone let another module's /assets/other-kit/css/nav.css stand for it, and so
     * excuse a page for a file that never loaded (review, dev#312). The module is the
     * manifest's, not the package's name (semitexa-theme serves layouts.css as theme-base).
     * A skin is served outside its module, at /assets/skins/…, and is told by its own name. Without a manifest only the
     * path under Static/ is known, and that is compared. Null when the manifest is there and
     * names no module: the file cannot be identified, so nothing counts as it. A manifest that is
     * there and cannot be read or parsed throws: a gate does not go on past a file it could not read.
     */
    private function servedAs(string $file): ?string
    {
        if (preg_match('#/(skins/.+)$#', $file, $m) === 1) {
            return '/' . $m[1];
        }
        if (preg_match('#^(.*/(?:Static|static))/(.+)$#', $file, $m) !== 1) {
            return '/' . basename($file);
        }
        $manifest = $this->projectRoot . '/' . $m[1] . '/assets.json';
        if (!is_file($manifest)) {
            return '/' . $m[2];
        }
        // There and not readable, or not JSON: the check fails saying so. Read as empty it reported
        // "does not load nav.css", a reason that was not the page's (review, dev#312).
        $raw = $this->read !== null ? ($this->read)($manifest) : @file_get_contents($manifest);
        $assets = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($assets)) {
            throw new \RuntimeException("The page check could not read the asset manifest {$manifest}: it cannot tell whether a page loaded " . basename($file));
        }

        return is_string($assets['module'] ?? null) && $assets['module'] !== '' ? "/assets/{$assets['module']}/{$m[2]}" : null;
    }

    /**
     * A route that answers with a redirect on purpose (a home page that moved to /gallery) is
     * no page of its own; it is skipped, never passed, and only when every mode shows the
     * same thing (Fable's design, tk-page-check-intentional-redirect, found by a consumer):
     * the route's own first answer is a 3xx; it lands on the same path of this site in both
     * modes; that landing page was opened as HTML and has no finding. Anything else (a page
     * bouncing by script, a different landing per mode, a landing with a finding or an error)
     * stays "redirected to", required. Page targets are public routes only (PageRoutes::isPage),
     * so a protected page sent to sign-in never gets here.
     *
     * A changed stylesheet the landing page does not load is not shown there either, so that
     * stays required too.
     *
     * @param mixed $modes
     * @param list<string> $triggeredBy
     */
    private function deliberateRedirect(string $path, mixed $modes, array $triggeredBy): ?string
    {
        if (!is_array($modes)) {
            return null;
        }
        $landing = null;
        $code = null;
        foreach (self::MODES as $mode) {
            $view = $modes[$mode] ?? null;
            if (!is_array($view) || !is_string($view['landed'] ?? null) || !str_starts_with($view['landed'], '/')
                || ($view['html'] ?? null) !== true || !is_int($view['status'] ?? null) || $view['status'] >= 400
                || !is_int($view['firstStatus'] ?? null) || $view['firstStatus'] < 300 || $view['firstStatus'] >= 400
                || ($view['findings'] ?? null) !== [] || isset($view['error'])) {
                return null;
            }
            if (rtrim(rawurldecode($view['landed']), '/') === rtrim(rawurldecode($path), '/')) {
                return null;
            }
            if ($landing !== null && $view['landed'] !== $landing) {
                return null;
            }
            if ($this->anyStylesheetUnloaded($triggeredBy, $view['stylesheets'] ?? null)) {
                return null;
            }
            $landing = $view['landed'];
            $code = $view['firstStatus'];
        }

        return "{$path} answers {$code} to {$landing}, checked there in light and dark: no finding";
    }

    private static function notRun(VerificationTarget $target, string $why): VerificationResult
    {
        return new VerificationResult($target, VerificationResult::STATUS_INCOMPLETE, 1, $why);
    }
}
