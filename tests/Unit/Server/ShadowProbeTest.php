<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Server\ShadowProbe;

final class ShadowProbeTest extends TestCase
{
    private const PLAIN_404 = '<!DOCTYPE html><html><head><title>404 Not Found</title></head><body><h1>Not Found</h1></body></html>';

    #[Test]
    public function a_host_that_answers_every_case_like_an_unknown_path_names_nothing(): void
    {
        $asked = [];
        $findings = ShadowProbe::run(static function (string $method, string $path) use (&$asked): array {
            $asked[] = $method . ' ' . $path;

            return $path === '/landing'
                ? ['status' => 200, 'headers' => ['content-type' => ['text/html']], 'body' => '<h1>Our shop</h1>']
                : ['status' => 404, 'headers' => ['content-type' => ['text/html; charset=utf-8']], 'body' => self::PLAIN_404];
        }, ['/landing']);

        // First the random unknown path, then every case, then each page with
        // GET and HEAD, then `/` and each page for a tag to ask again with.
        self::assertMatchesRegularExpression('~^GET /no-such-page-[0-9a-f]{12}$~', (string) array_shift($asked));
        self::assertSame([
            ...array_map(static fn (array $case): string => $case[0] . ' ' . $case[1], ShadowProbe::CASES),
            'GET /landing',
            'HEAD /landing',
            'GET /',
            'GET /landing',
        ], $asked);
        self::assertSame([], $findings);
    }

    #[Test]
    public function every_kind_of_trace_is_named(): void
    {
        $markers = ShadowProbe::markers([
            'status' => 200,
            'headers' => [
                'server' => ['swoole-http-server'],
                'x-semitexa-shell' => ['app'],
                'server-timing' => ['sx-process'],
                'allow' => ['GET, POST'],
                'vary' => ['X-Semitexa-Shell, Accept'],
                'set-cookie' => ['shop_session=1; Path=/', 'basket=3', 'XSRF-TOKEN=abc'],
                'location' => ['/__semitexa/error/500'],
            ],
            'body' => '<html data-ssr-handle="x"><script src="/assets/platform-ui/js/ui-core.js"></script>Uncaught exception</html>',
        ], 'shop_session');

        self::assertSame([
            'Server: swoole-http-server',
            'header x-semitexa-shell: app',
            'header server-timing: sx-process',
            'header allow: GET, POST',
            'Vary: X-Semitexa-Shell, Accept',
            'cookie shop_session',
            'cookie xsrf-token',
            'Location: /__semitexa/error/500',
            'body contains "data-ssr-"',
            'body contains "uncaught"',
            'body links a framework asset (/assets/platform-ui/)',
        ], $markers);
    }

    #[Test]
    public function an_ordinary_redirect_names_nothing(): void
    {
        $answer = ['status' => 302, 'headers' => ['location' => ['/login?next=%2Fcart']], 'body' => ''];

        self::assertSame(302, $answer['status']);
        self::assertSame([], ShadowProbe::markers($answer));
    }

    #[Test]
    public function a_hidden_route_that_answers_unlike_an_unknown_path_is_found(): void
    {
        $findings = ShadowProbe::run(static fn (string $method, string $path): array => $path === '/health'
            ? ['status' => 404, 'headers' => [], 'body' => '<h1>Not Found</h1>']
            : ['status' => 404, 'headers' => [], 'body' => self::PLAIN_404]);

        self::assertCount(1, $findings);
        self::assertSame('GET /health', $findings[0]['case']);
        self::assertStringContainsString('answers unlike an unknown path', $findings[0]['marker']);
    }

    #[Test]
    public function a_304_with_swooles_defaults_for_a_bodiless_answer_is_found(): void
    {
        $page = '<h1>Our shop</h1>';
        $sent = [];
        $host = static function (bool $swooleDefaults) use ($page, &$sent): \Closure {
            return static function (string $method, string $path, array $requestHeaders = []) use ($page, $swooleDefaults, &$sent): array {
                if ($path !== '/' || $method !== 'GET') {
                    return ['status' => 404, 'headers' => [], 'body' => self::PLAIN_404];
                }
                if (($requestHeaders['If-None-Match'] ?? null) === 'W/"abc"') {
                    $sent = $requestHeaders;

                    return ['status' => 304, 'headers' => $swooleDefaults
                        ? ['etag' => ['W/"abc"'], 'content-type' => ['text/html'], 'content-length' => ['0']]
                        : ['etag' => ['W/"abc"'], 'content-length' => [(string) strlen($page)]], 'body' => ''];
                }

                return ['status' => 200, 'headers' => ['etag' => ['W/"abc"'], 'content-type' => ['text/html']], 'body' => $page];
            };
        };

        $findings = ShadowProbe::run($host(true));
        self::assertSame(['If-None-Match' => 'W/"abc"', 'Accept-Encoding' => 'gzip'], $sent, 'asked as a CDN asks, compressed');
        self::assertSame([
            ['case' => 'GET / (If-None-Match)', 'status' => 304, 'marker' => 'a 304 with Content-Type: text/html'],
            ['case' => 'GET / (If-None-Match)', 'status' => 304, 'marker' => 'a 304 with Content-Length: 0 for a body of 17 bytes'],
        ], $findings);

        self::assertSame([], ShadowProbe::run($host(false)), "a 304 with the page's size and no type names nothing");

        // A 304 that is clean of the two defaults still names its server.
        $serverNamed = static function (string $method, string $path, array $requestHeaders = []): array {
            if ($path !== '/' || $method !== 'GET') {
                return ['status' => 404, 'headers' => [], 'body' => self::PLAIN_404];
            }

            return isset($requestHeaders['If-None-Match'])
                ? ['status' => 304, 'headers' => ['etag' => ['W/"abc"'], 'server' => ['swoole-http-server']], 'body' => '']
                : ['status' => 200, 'headers' => ['etag' => ['W/"abc"']], 'body' => '<h1>Our shop</h1>'];
        };
        self::assertSame([
            ['case' => 'GET / (If-None-Match)', 'status' => 304, 'marker' => 'Server: swoole-http-server'],
        ], ShadowProbe::run($serverNamed));
    }
}
