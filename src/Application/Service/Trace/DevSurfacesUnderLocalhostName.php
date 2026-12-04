<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Trace;

use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Http\ThisMachine;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\PipelineListenerInterface;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Request;

/**
 * Sends a developer who opened a /__ surface at http://localhost:<port> to the
 * same page under http://<project>.localhost:<port>.
 *
 * From the Docker gateway the dev surfaces refuse a bare localhost or a
 * loopback literal, because a same-host proxy's upstream has that name too
 * (core ThisMachine, tk-dev-surfaces-behind-a-proxy-without-xff). Without
 * this, the developer got the 404 a stranger gets and no hint why.
 *
 * ThisMachine::localhostUrl() answers only for a request that would be let in
 * under the new name: a visitor through nginx's default upstream (HTTP/1.0),
 * another machine, or a forwarded visitor get no redirect and keep the 404.
 * Dev mode only. Only top-level page loads: GET or HEAD whose Sec-Fetch-Mode
 * is navigate and whose Sec-Fetch-Dest is document, or a client that sends
 * neither (curl). A script, a fetch or a frame inside a localhost page is
 * never redirected across origins (review, dev#353: a frame navigates too).
 *
 * Only the developer tools: this package's own /__ routes and platform-ui's
 * Workbench. The other /__ paths are the application's (ssr's SSE endpoints
 * /__semitexa_kiss and /__semitexa_hug, its error pages) and are left alone
 * (tk-dev-localhost-redirect-only-dev-surfaces).
 *
 * Before the route's own access listeners (authorization is 0).
 */
#[AsPipelineListener(phase: AuthCheck::class, priority: -10)]
final class DevSurfacesUnderLocalhostName implements PipelineListenerInterface
{
    public function handle(RequestPipelineContext $context): void
    {
        if ($context->reRun || !self::isDevSurface($context->requestDto::class, $context->request->getServedPath())) {
            return;
        }
        $location = self::target($context->request);
        if ($location !== null) {
            throw new DevSurfaceMovedException($location);
        }
    }

    /** Whether the route is one of the developer tools, by its payload class and path. */
    public static function isDevSurface(string $payloadClass, string $path): bool
    {
        if (!str_starts_with($path, '/__')) {
            return false;
        }

        return str_starts_with($payloadClass, 'Semitexa\\Dev\\')
            || $path === '/__ui/workbench' || str_starts_with($path, '/__ui/workbench/');
    }

    /** The URL to send this request to, or null to leave it alone. */
    public static function target(Request $request): ?string
    {
        if (!str_starts_with($request->getServedPath(), '/__') || !ObservatoryMode::full()) {
            return null;
        }
        if (!in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return null;
        }
        $mode = $request->getHeader('Sec-Fetch-Mode');
        if (is_string($mode) && $mode !== '' && strtolower($mode) !== 'navigate') {
            return null;
        }
        $dest = $request->getHeader('Sec-Fetch-Dest');
        if (is_string($dest) && $dest !== '' && strtolower($dest) !== 'document') {
            return null;
        }

        return ThisMachine::localhostUrl($request);
    }
}
