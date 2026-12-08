<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Server;

/**
 * Asks a shadow host (tk-shadow-host-gate) every question a scanner asks, and
 * lists each answer that names the framework, Swoole or PHP: a header, a
 * cookie, a body marker, or a refusal that differs from an unknown path's.
 *
 * The fetch is given in, so the cases and the markers are tested without a
 * server; ShadowProbeCommand fetches over HTTP.
 */
final class ShadowProbe
{
    /** What a scanner tries: framework surfaces, wrong methods, files that must not exist. */
    public const CASES = [
        ['GET', '/health'],
        ['GET', '/metrics'],
        ['GET', '/__semitexa_kiss'],
        ['GET', '/__semitexa/error/500'],
        ['GET', '/os'],
        ['GET', '/assets/ssr/js/semitexa-twig.js'],
        ['GET', '/assets/platform-ui/js/ui-core.js'],
        ['GET', '/.env'],
        ['GET', '/.git/config'],
        ['GET', '/composer.json'],
        ['GET', '/server.php'],
        ['GET', '/index.php'],
        ['OPTIONS', '/'],
        ['DELETE', '/'],
        ['PUT', '/'],
        ['PATCH', '/'],
        ['TRACE', '/'],
        ['GET', '/%2e%2e/%2e%2e/etc/passwd'],
    ];

    /** Body text that names the stack. Matched without case. */
    private const BODY_MARKERS = [
        'semitexa', 'swoole', 'x-powered-by', 'data-ssr-', 'data-ui-', '__semitexa',
        'php warning', 'php notice', 'fatal error', 'stack trace', 'uncaught',
    ];

    private const FRAMEWORK_COOKIES = ['semitexa_session', 'xsrf-token', 'locale'];

    /**
     * @param \Closure(string $method, string $path): array{status: int, headers: array<string, list<string>>, body: string} $fetch
     *        headers keyed in lower case
     * @param list<string> $pages the app's own paths on the host, scanned for markers too
     * @return list<array{case: string, status: int, marker: string}>
     */
    public static function run(\Closure $fetch, array $pages = [], string $sessionCookie = 'semitexa_session'): array
    {
        $findings = [];
        $unknownPath = '/' . 'no-such-page-' . bin2hex(random_bytes(6));
        $unknown = $fetch('GET', $unknownPath);
        foreach (self::markers($unknown, $sessionCookie) as $marker) {
            $findings[] = ['case' => 'GET ' . $unknownPath, 'status' => $unknown['status'], 'marker' => $marker];
        }

        foreach (self::CASES as [$method, $path]) {
            $answer = $fetch($method, $path);
            $case = $method . ' ' . $path;
            foreach (self::markers($answer, $sessionCookie) as $marker) {
                $findings[] = ['case' => $case, 'status' => $answer['status'], 'marker' => $marker];
            }
            // A framework path that exists must look like one that does not.
            if ($answer['status'] !== $unknown['status'] || $answer['body'] !== $unknown['body']) {
                $findings[] = ['case' => $case, 'status' => $answer['status'], 'marker' => sprintf(
                    'answers unlike an unknown path (%d, %d bytes; unknown: %d, %d bytes)',
                    $answer['status'],
                    strlen($answer['body']),
                    $unknown['status'],
                    strlen($unknown['body']),
                )];
            }
        }

        foreach ($pages as $path) {
            foreach (['GET', 'HEAD'] as $method) {
                $answer = $fetch($method, $path);
                foreach (self::markers($answer, $sessionCookie) as $marker) {
                    $findings[] = ['case' => $method . ' ' . $path, 'status' => $answer['status'], 'marker' => $marker];
                }
            }
        }

        return $findings;
    }

    /**
     * What in one answer names the stack.
     *
     * @param array{status: int, headers: array<string, list<string>>, body: string} $answer
     * @return list<string>
     */
    public static function markers(array $answer, string $sessionCookie = 'semitexa_session'): array
    {
        $found = [];
        foreach ($answer['headers'] as $name => $values) {
            $name = strtolower($name);
            $joined = implode(', ', $values);
            if ($name === 'server' && preg_match('~swoole|php|semitexa|openswoole~i', $joined) === 1) {
                $found[] = 'Server: ' . $joined;
            } elseif ($name === 'x-powered-by' || $name === 'server-timing' || $name === 'allow' || str_starts_with($name, 'x-semitexa-')) {
                $found[] = 'header ' . $name . ': ' . $joined;
            } elseif ($name === 'location' && preg_match('~semitexa|swoole|/__|\.php\b|/assets/(ssr|platform-ui|core|theme|showcase-kit)/~i', $joined) === 1) {
                // A redirect to a framework surface names it as well as a body would.
                $found[] = 'Location: ' . $joined;
            } elseif ($name === 'vary' && stripos($joined, 'x-semitexa') !== false) {
                $found[] = 'Vary: ' . $joined;
            } elseif ($name === 'set-cookie') {
                $framework = array_unique([strtolower($sessionCookie), ...self::FRAMEWORK_COOKIES]);
                foreach ($values as $cookie) {
                    $cookieName = strtolower(trim(explode('=', $cookie, 2)[0]));
                    if (in_array($cookieName, $framework, true)) {
                        $found[] = 'cookie ' . $cookieName;
                    }
                }
            }
        }

        $body = strtolower($answer['body']);
        foreach (self::BODY_MARKERS as $marker) {
            if (str_contains($body, $marker)) {
                $found[] = 'body contains "' . $marker . '"';
            }
        }
        if (preg_match('~/assets/(ssr|platform-ui|core|theme|showcase-kit|semitexa-[a-z-]+)/~', $body, $m) === 1) {
            $found[] = 'body links a framework asset (/assets/' . $m[1] . '/)';
        }

        return $found;
    }
}
