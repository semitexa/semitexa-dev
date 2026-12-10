<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Quality;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Quality\RequestCostProbe;

/**
 * tk-request-cost-probe-app-alias: with apps on the shared router's network,
 * the service name "app" can answer with another project's app, and the probe
 * measured it without a word. With no server at 127.0.0.1 the probe now says
 * so, and names only the addresses it tried.
 */
final class RequestCostProbeBaseUrlTest extends TestCase
{
    private string|false $port;

    private string|false $base;

    protected function setUp(): void
    {
        $this->port = getenv('SWOOLE_PORT');
        $this->base = getenv('SEMITEXA_QUALITY_BASE_URL');
        // Port 1: nothing listens there, so 127.0.0.1 is refused at once.
        putenv('SWOOLE_PORT=1');
        putenv('SEMITEXA_QUALITY_BASE_URL');
    }

    protected function tearDown(): void
    {
        putenv($this->port === false ? 'SWOOLE_PORT' : 'SWOOLE_PORT=' . $this->port);
        putenv($this->base === false ? 'SEMITEXA_QUALITY_BASE_URL' : 'SEMITEXA_QUALITY_BASE_URL=' . $this->base);
    }

    #[Test]
    public function the_shared_service_name_app_is_never_tried(): void
    {
        $baseUrl = new \ReflectionMethod(RequestCostProbe::class, 'baseUrl');

        try {
            $baseUrl->invoke(null);
            self::fail('no server at 127.0.0.1:1, yet a base URL was returned');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('no running server at http://127.0.0.1:1', $e->getMessage());
            self::assertStringNotContainsString('http://app:', $e->getMessage());
        }
    }
}
