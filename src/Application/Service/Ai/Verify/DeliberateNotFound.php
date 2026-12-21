<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * A page that answers 404 by design: one a site has not switched on (sign-up while registration
 * is closed) answers 404 with a page of its own, and its payload says so on a line of its own,
 * `// verify:accept-not-found <why>` (tk-page-check-deliberate-not-found).
 *
 * Accepted only with the server known to have loaded that file, an HTML 404 at the route's own
 * address in both modes, and nothing else found: the document's own "Failed to load resource"
 * line once per mode, nothing more. Without the line a 404 stays the failure it may be
 * (review, dev#226).
 */
final readonly class DeliberateNotFound
{
    private const OWN_CONSOLE_LINE = 'console: Failed to load resource: the server responded with a status of 404 (Not Found)';

    public function __construct(
        private string $projectRoot,
    ) {}

    /**
     * The payload's reason, null when the page is not such a one.
     *
     * @param array<mixed> $seen what the browser filed for the page
     */
    public function reason(VerificationTarget $target, array $seen): ?string
    {
        $path = $target->commandInput['path'] ?? null;
        $modes = $seen['modes'] ?? null;
        foreach (PageCheckResult::MODES as $mode) {
            if (!self::isCleanNotFound(is_array($modes) ? $modes[$mode] ?? null : null, is_string($path) ? $path : '')) {
                return null;
            }
        }
        $declaredIn = is_string($target->commandInput['declared_in'] ?? null) ? $target->commandInput['declared_in'] : '';
        $why = self::acceptedNotFound($declaredIn);
        // The answers must come from this workspace's app, started after the file was saved and
        // before the browser's first request: a configured URL may reach another instance, and a
        // restart during the check would vouch for answers its process never gave (review, dev#388).
        $openedAt = $seen['openedAt'] ?? null;

        return $why !== null && self::openedHere($seen['origin'] ?? null)
            && (is_int($openedAt) || is_float($openedAt)) && $this->declaredBeforeServerStart($declaredIn, (float) $openedAt)
            && $this->savedBefore($target->triggeredBy, (float) $openedAt) ? $why : null;
    }

    /**
     * An HTML 404 at the page's own address with no finding but its own console line. A second
     * such line is a stylesheet or a script that is missing too.
     */
    private static function isCleanNotFound(mixed $view, string $path): bool
    {
        if (!is_array($view) || ($view['status'] ?? null) !== 404 || ($view['html'] ?? null) !== true
            || !is_array($view['findings'] ?? null) || !is_array($view['stylesheets'] ?? null)) {
            return false;
        }
        $landed = is_string($view['landed'] ?? null) ? $view['landed'] : $path;

        return rtrim(rawurldecode($landed), '/') === rtrim(rawurldecode($path), '/')
            && in_array(array_values($view['findings']), [[], [self::OWN_CONSOLE_LINE]], true);
    }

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
}
