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

    private PageStylesheets $stylesheets;

    /** @param (\Closure(string): (string|false))|null $read how an asset manifest is read; tests give one that fails */
    public function __construct(
        private string $projectRoot,
        private ?string $runId,
        ?\Closure $read = null,
    ) {
        $this->stylesheets = new PageStylesheets($projectRoot, $read);
    }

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
        $unopened = $target->commandInput['unopened'] ?? null;
        if (is_string($unopened)) {
            return ($target->commandInput['blocks'] ?? true) === true
                ? self::notRun($target, $unopened)
                : new VerificationResult($target, VerificationResult::STATUS_SKIPPED, 0, $unopened, required: false);
        }
        if ($this->runId === null || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}\z/', $this->runId) !== 1) {
            return self::notRun($target, "{$path} was NOT opened: pages are opened on the host, and this verification was not started by bin/semitexa ai:verify");
        }

        $dir = $this->projectRoot . '/' . E2eSpecResultCheck::RESULTS_DIR . '/' . $this->runId;
        $onHost = self::hostOf($target);
        if ($onHost !== '' && !PageHosts::usable($onHost)) {
            return self::notRun($target, "{$path} was NOT opened: its tenant's domain {$onHost} is not a host name a URL can carry; fix TENANT_<ID>_DOMAIN");
        }
        $raw = @file_get_contents("{$dir}/pages/" . self::fileName($path, $onHost));
        $seen = PageStylesheets::own(is_string($raw) ? json_decode($raw, true) : null);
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

        if (($target->commandInput['guest'] ?? false) === true) {
            return $this->staleServer($target, $path, $seen['modes']) ?? GuestAnswer::judge($target, $path, $seen['modes']);
        }

        $deliberate = $this->deliberateRedirect($path, $seen['modes'], $target->triggeredBy);
        if ($deliberate !== null) {
            $signIn = self::behindSignIn($seen['modes']);
            if (($target->commandInput['named'] ?? false) === true && !$signIn) {
                // The record that was named was not looked at, whatever the page it moved to shows.
                return self::notRun($target, "{$deliberate}, and that is another address than " . NamedPages::SETTING . ' names');
            }
            $templates = self::templatesIn($target->triggeredBy);
            if ($templates !== [] && !$signIn) {
                // Required until settle() finds a page that passed for the same template.
                return self::notRun($target, "{$deliberate}, which does not say that " . implode(', ', array_map('basename', $templates)) . ' was shown');
            }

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
            $signIn = $view['signIn'] ?? null;
            if ($status === 403 && $signIn === 'done') {
                $missing[] = "HTTP 403 in {$mode} (the account of CMS_E2E_EMAIL may not open it: give the check one that may)";
                continue;
            }
            // A page that answers 401 is what sent the check to sign in: refused there, that is the reason, said below.
            if ($status >= 400 && !($status === 401 && in_array($signIn, ['refused', 'unsafe'], true))) {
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
            if (!PageAddress::same($path, $landed)) {
                $missing[] = "redirected to {$landed} in {$mode}" . match ($signIn) {
                    'needed' => ' (a sign-in form: set CMS_E2E_EMAIL and CMS_E2E_PASSWORD to an account of this site, and the check signs in)',
                    'refused' => ' (it did not let the account of CMS_E2E_EMAIL in)',
                    'unsafe' => ' (a sign-in form the account of CMS_E2E_EMAIL was not sent to: it has to POST to this same origin, over https or on this machine)',
                    default => '',
                };
                continue;
            }
            // The page itself still asks for the password: what was looked at is its question, not its content.
            if ($signIn === 'refused') {
                $missing[] = "asks to sign in, in {$mode} (it did not let the account of CMS_E2E_EMAIL in)";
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

        if (($stale = $this->staleServer($target, $path, $seen['modes'])) !== null) {
            return $stale;
        }

        // 404 by design, said by the payload ({@see DeliberateNotFound}): judged as the page it shows.
        $byDesign = (new DeliberateNotFound($this->projectRoot))->reason($target, $seen);
        if ($byDesign !== null) {
            if ($this->stylesheets->unloadedIn($target->triggeredBy, $seen['modes'])) {
                // The page of a closed feature may load none of the open one's styles: no failure of the
                // change, and no look at it. Required until settle() finds it shown on another page.
                return self::notRun($target, "{$path} answers 404 by design ({$byDesign}) and does not load every changed stylesheet: it cannot show the change");
            }

            return new VerificationResult(self::creditingNothing($target), VerificationResult::STATUS_PASS, 0, sprintf('%s answers 404 by design (%s), opened in light and dark: no contrast, label or skin finding; credits no changed file', $path, $byDesign));
        }

        if (self::isNotFound($seen['modes']) && ($target->commandInput['named'] ?? false) === true) {
            // Another database has other records: this 404 is no verdict on the change, and no look at it either.
            return self::notRun($target, "{$path} answers 404: the record it names is not in this database, or the change took the page away (" . NamedPages::SETTING . ' names it)');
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
            $answer = match (true) {
                $fragment => "{$path} is an HTML fragment, not a page: it is seen inside the page that loads it",
                $noContent => "{$path} answers No Content: there is no page to look at",
                default => "{$path} is not an HTML page: nothing a person reads",
            };

            // Whoever named it believes a page is checked there: that is put right in the setting.
            return ($target->commandInput['named'] ?? false) === true
                ? self::notRun($target, $answer . ' (' . NamedPages::SETTING . ' names it)')
                : new VerificationResult($target, VerificationResult::STATUS_SKIPPED, 0, $answer, required: false);
        }

        // In both modes: a page may load a stylesheet for one colour scheme only (review dev#216).
        $unloaded = $this->stylesheets->missing($target->triggeredBy, $seen['modes']);
        // An error page loads none of the page's stylesheets: the error is the result (independent review).
        $erred = array_filter($found, static fn (string $f): bool => preg_match('/^(?:light|dark): HTTP \d+$/', $f) === 1) !== [];
        if ($unloaded !== [] && !$erred) {
            // Only stylesheets changed, and this page loads none of them: whatever it shows, it is not the change.
            return self::notRun($target, "{$path} does not load " . implode(', ', $unloaded) . ': it cannot show that change' . ($found !== [] ? ' (it has findings of its own: ' . SignalText::compress(implode('; ', array_slice($found, 0, 3))) . ')' : ''));
        }

        if ($found === []) {
            return new VerificationResult($target, VerificationResult::STATUS_PASS, 0, "{$path} opened in light and dark" . PageModes::onlyOne($seen['modes']) . ': no contrast, label or skin finding');
        }

        return new VerificationResult(
            target:   $target,
            status:   VerificationResult::STATUS_FAIL,
            exitCode: 1,
            signal:   SignalText::compress("{$path} — " . implode('; ', array_slice($found, 0, 6)) . (count($found) > 6 ? sprintf('; and %d more', count($found) - 6) : '') . PageModes::besideFindings($seen['modes'])),
        );
    }

    /**
     * A page the server sends to another site (a blog that moved to the public site, 301) shows
     * nothing of a change made here: not a failed check of the change, and never a pass. It is
     * skipped and not required only when every changed file that chose it is a stylesheet that
     * another page of this run, one that passed, was seen loading in both modes ({@see PageStylesheets}).
     * Otherwise it stays incomplete (tk-verify-page-check-off-site-redirect-incomplete).
     *
     * The static chain chooses pages; only a stylesheet seen loading excuses an off-site page. A
     * changed template never does: what {@see PageUsers} reads from the templates says which page
     * to open, not what Twig rendered there (`include ['a', 'b']` renders the first that exists),
     * and nothing the browser files tells one template from another (review, dev#312).
     *
     * A page that answers 404 by design is settled the same way when it does not load a changed
     * stylesheet: the 404 page of a closed feature cannot show the open one's styles
     * (tk-os-signup-accept-not-found). So is a deliberate redirect to a page of this site that
     * does not load it ({@see deliberateRedirect()}), and an ordinary page that does not, when
     * nothing else is wrong with it: the static chain opens the windows of the OS for its shell's
     * stylesheet (tk-verify-page-without-the-stylesheet-blocks).
     *
     * @param list<VerificationResult> $results
     * @return list<VerificationResult>
     */
    public function settle(array $results): array
    {
        // The setting is known to whoever used it for a page of this run.
        $named = array_filter($results, static fn (VerificationResult $result): bool => ($result->target->commandInput['named'] ?? false) === true) !== [];
        foreach ($results as $i => $result) {
            if ($result->target->type !== VerificationTarget::TYPE_PAGE || $result->status !== VerificationResult::STATUS_INCOMPLETE) {
                continue;
            }
            $path = self::pathOf($result->target);
            $seen = $this->seen($path, self::hostOf($result->target));
            $modes = self::modesIn($seen);
            $offSite = self::sentOffSite($modes);
            $byDesign = $offSite === null ? (new DeliberateNotFound($this->projectRoot))->reason($result->target, $seen) : null;
            // A redirect on purpose to a clean page of this site shows that page, not this one: the same case. A page
            // behind a sign-in did not move: nobody saw it, so nothing says what it loads. And one that was named is
            // asked for by its address, which no other page can show.
            $moved = $offSite === null && $byDesign === null && ($result->target->commandInput['named'] ?? false) !== true && !self::behindSignIn($modes)
                ? $this->deliberateRedirect($path, $modes, []) : null;
            if ($offSite === null && $byDesign === null && $moved === null && $this->check(self::creditingNothing($result->target))->status !== VerificationResult::STATUS_PASS) {
                continue;
            }
            // A 404 by design is judged by the stylesheets alone: it passes for a changed template, crediting nothing.
            // A page that moved is not: nothing says the template it was opened for was ever shown (review, dev#406),
            // unless another page that passed was opened for it too.
            $toShow = $byDesign === null ? $result->target->triggeredBy : array_values(array_filter($result->target->triggeredBy, static fn (string $file): bool => str_ends_with($file, '.css')));
            $templates = $moved !== null ? self::templatesIn($toShow) : [];
            try {
                $unloaded = $this->stylesheets->unloadedIn($toShow, $modes);
                if ($offSite === null && !$unloaded) {
                    if ($templates === []) {
                        continue; // incomplete for a reason of its own
                    }
                    $toShow = $templates; // the page it moved to loads the stylesheets
                }
                $unshown = array_values(array_filter($toShow, fn (string $file): bool => in_array($file, $templates, true)
                    ? !self::passedFor($file, $results)
                    : !$this->shownOnAnotherPage($file, $results)));
            } catch (\RuntimeException $e) {
                // An asset manifest that could not be read: reported as the executor reports one thrown from check().
                $results[$i] = self::notRun($result->target, 'verification could not complete: ' . SignalText::compress($e->getMessage()));
                continue;
            }
            $results[$i] = $unshown === [] && $toShow !== []
                ? new VerificationResult($offSite !== null ? $result->target : self::creditingNothing($result->target), VerificationResult::STATUS_SKIPPED, 0, $offSite !== null
                    ? "{$path} {$offSite} in light and dark: another site, which cannot show the change; another opened page showed it"
                    : ($moved ?? "{$path} " . ($byDesign !== null ? "answers 404 by design ({$byDesign})" : 'has no finding')) . ($unloaded
                        ? ' and does not load every changed stylesheet; another opened page showed them'
                        : '; another page that passed was opened for ' . implode(', ', array_map('basename', $templates))), required: false)
                : self::notRun($result->target, $result->signal . '; no other opened page showed ' . implode(', ', array_map('basename', $unshown !== [] ? $unshown : ['it']))
                    . (array_filter($unshown, static fn (string $file): bool => str_ends_with($file, '.css')) !== [] && !$named ? '. A page that needs a record in its address is opened once ' . NamedPages::SETTING . ' names one' : ''));
        }

        return $results;
    }

    /**
     * Whether another page was opened for the template and passed: as much as a pass ever says of a template.
     *
     * @param list<VerificationResult> $results
     */
    private static function passedFor(string $template, array $results): bool
    {
        foreach ($results as $result) {
            if ($result->target->type === VerificationTarget::TYPE_PAGE && $result->status === VerificationResult::STATUS_PASS && in_array($template, $result->target->triggeredBy, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private static function templatesIn(array $files): array
    {
        return array_values(array_filter($files, static fn (string $file): bool => str_ends_with($file, '.twig')));
    }

    /**
     * Whether a mode ended at a sign-in form that the check had no account for.
     *
     * @param array<mixed> $modes
     */
    private static function behindSignIn(array $modes): bool
    {
        foreach (self::MODES as $mode) {
            if (is_array($modes[$mode] ?? null) && ($modes[$mode]['signIn'] ?? null) === 'needed') {
                return true;
            }
        }

        return false;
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
            $modes = self::modesIn($this->seen(self::pathOf($result->target), self::hostOf($result->target)));
            // A pass says any changed stylesheet loaded: this one has to, in both modes.
            if (!$this->stylesheets->unloadedIn([$file], $modes)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<mixed> what the browser filed for the page, [] when nothing */
    private function seen(string $path, string $host): array
    {
        if ($this->runId === null || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}\z/', $this->runId) !== 1) {
            return [];
        }
        $raw = @file_get_contents($this->projectRoot . '/' . E2eSpecResultCheck::RESULTS_DIR . "/{$this->runId}/pages/" . self::fileName($path, $host));
        $seen = PageStylesheets::own(is_string($raw) ? json_decode($raw, true) : null);

        // Filed for another host, it is not this page's, in settlement as in check() (review, dev#392).
        return is_array($seen) && ($seen['host'] ?? '') === $host ? $seen : [];
    }

    /**
     * @param array<mixed> $seen
     * @return array<mixed>
     */
    private static function modesIn(array $seen): array
    {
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

    /**
     * The target of a page's verdict that is no coverage: a declared 404 may render another template
     * than the changed one that chose the page, so it vouches for no changed file (review, dev#388).
     */
    public static function creditingNothing(VerificationTarget $target): VerificationTarget
    {
        return new VerificationTarget($target->type, $target->id, $target->reason, [], $target->commandName, $target->commandInput, $target->filePath, $target->testFilter);
    }

    /** @param array<mixed> $modes */
    private static function isNotFound(array $modes): bool
    {
        foreach (self::MODES as $mode) {
            $view = $modes[$mode] ?? null;
            if (!is_array($view) || ($view['status'] ?? null) !== 404) {
                return false;
            }
        }

        return true;
    }

    /**
     * 404 in both modes for a route whose declaring file is newer than the running server: its workers
     * cannot have loaded it, so the page is not broken, the server is behind (tk-page-check-stale-route; a
     * Guard run read "HTTP 404" as its own bug). Without that evidence a 404 stays the failure it may be: an
     * existing route that now answers 404 is one (review, dev#226).
     *
     * @param array<mixed> $modes
     */
    private function staleServer(VerificationTarget $target, string $path, array $modes): ?VerificationResult
    {
        // New or edited, the server answers from that file as it was when it started: nothing about this change (review, dev#226).
        $declaredIn = $target->commandInput['declared_in'] ?? '';

        return self::isNotFound($modes) && is_string($declaredIn) && $this->declaredSinceServerStart($declaredIn)
            ? self::notRun($target, "{$path} answered 404 from the running server, but the file that declares the route changed after it started: "
                . 'the server answers from the code before that change, not this one. Restart it (bin/semitexa server:restart app) and verify again')
            : null;
    }

    /** Whether $file changed after the running server started (its pid file is written at start). */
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
     * A route that answers with a redirect on purpose (a home page that moved to /gallery) is
     * no page of its own; it is skipped, never passed, and only when every mode shows the
     * same thing (Fable's design, tk-page-check-intentional-redirect, found by a consumer):
     * the route's own first answer is a 3xx; it lands on the same path of this site in both
     * modes; that landing page was opened as HTML and has no finding. Anything else (a page
     * bouncing by script, a different landing per mode, a landing with a finding or an error)
     * stays "redirected to", required. So does a sign-in form that did not let the check's account
     * in. With no account given the page is skipped as before, saying how to have it opened: most
     * projects give none, and a page behind their sign-in is no fault of the change.
     *
     * A changed stylesheet the landing page does not load is not shown there either, so that
     * stays required too. So does a changed template, until another page that was opened for it
     * passed: {@see settle()}.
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
                || ($view['findings'] ?? null) !== [] || isset($view['error'])
                || in_array($view['signIn'] ?? null, ['refused', 'unsafe'], true)) {
                return null;
            }
            if (PageAddress::same($path, $view['landed'])) {
                return null;
            }
            if ($landing !== null && $view['landed'] !== $landing) {
                return null;
            }
            if ($this->stylesheets->anyUnloaded($triggeredBy, $view['stylesheets'] ?? null)) {
                return null;
            }
            $landing = $view['landed'];
            $code = $view['firstStatus'];
        }

        return "{$path} answers {$code} to {$landing}, checked there in light and dark: no finding"
            . (self::behindSignIn($modes) ? '; to have the page itself opened, set CMS_E2E_EMAIL and CMS_E2E_PASSWORD to an account of this site' : '');
    }

    private static function notRun(VerificationTarget $target, string $why): VerificationResult
    {
        return new VerificationResult($target, VerificationResult::STATUS_INCOMPLETE, 1, $why);
    }
}
