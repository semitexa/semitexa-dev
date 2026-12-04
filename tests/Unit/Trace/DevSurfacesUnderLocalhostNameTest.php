<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Trace;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\ThisMachine;
use Semitexa\Core\Request;
use Semitexa\Dev\Application\Service\Trace\DevSurfaceMovedException;
use Semitexa\Dev\Application\Service\Trace\DevSurfacesUnderLocalhostName;

/**
 * tk-dev-surfaces-behind-a-proxy-without-xff: a developer who opens a /__
 * surface at http://localhost:<port> is sent to <project>.localhost, and a
 * stranger through a proxy is not sent anywhere. The peer is the bridge
 * gateway 172.18.0.1, set up as core's ThisMachineTest does.
 */
final class DevSurfacesUnderLocalhostNameTest extends TestCase
{
    private const ENV = ['APP_ENV', 'COMPOSE_PROJECT_NAME', 'SEMITEXA_DEV_SURFACES', 'DEV_LOCAL_GATEWAYS'];

    /** @var array<string, string|false> */
    private array $saved = [];

    private string $routeFile = '';

    /** @var array<string, string> ThisMachine's overrides as they came in, put back after (review, dev#353) */
    private array $machine = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $key) {
            $this->saved[$key] = getenv($key);
            putenv($key . '=');
        }
        putenv('APP_ENV=dev');
        foreach (['routeFile', 'containerMarker', 'sysNet'] as $property) {
            $this->machine[$property] = (string) (new \ReflectionProperty(ThisMachine::class, $property))->getValue();
        }
        $this->routeFile = (string) tempnam(sys_get_temp_dir(), 'route');
        file_put_contents($this->routeFile, "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\n"
            . "eth0\t00000000\t010012AC\t0003\t0\t0\t0\t00000000\n");
        ThisMachine::useRouteFile($this->routeFile);
        ThisMachine::useContainerMarker($this->routeFile);
        @mkdir($this->routeFile . '.net/eth0', 0777, true);
        file_put_contents($this->routeFile . '.net/eth0/ifindex', "2\n");
        file_put_contents($this->routeFile . '.net/eth0/iflink', "291\n");
        ThisMachine::useSysNet($this->routeFile . '.net');
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        @unlink($this->routeFile . '.net/eth0/ifindex');
        @unlink($this->routeFile . '.net/eth0/iflink');
        @rmdir($this->routeFile . '.net/eth0');
        @rmdir($this->routeFile . '.net');
        @unlink($this->routeFile);
        ThisMachine::useRouteFile($this->machine['routeFile']);
        ThisMachine::useContainerMarker($this->machine['containerMarker']);
        ThisMachine::useSysNet($this->machine['sysNet']);
    }

    /** @return iterable<string, array{string, string, array<string, string>, ?string, 4?: string}> */
    public static function requests(): iterable
    {
        yield 'a browser on the host opens localhost:<port>/__observatory' => ['GET', '/__observatory', ['Host' => 'localhost:9507', 'Sec-Fetch-Mode' => 'navigate'], 'http://app.localhost:9507/__observatory'];
        yield 'curl from the host (no Sec-Fetch-Mode)' => ['GET', '/__ui/workbench', ['Host' => '127.0.0.1:9507'], 'http://app.localhost:9507/__ui/workbench'];
        yield 'HEAD is a page load too' => ['HEAD', '/__observatory', ['Host' => 'localhost:9507'], 'http://app.localhost:9507/__observatory'];
        yield 'a script a localhost page loads' => ['GET', '/__toolbar/toolbar.js', ['Host' => 'localhost:9507', 'Sec-Fetch-Mode' => 'no-cors'], null];
        yield 'a frame inside a localhost page' => ['GET', '/__observatory', ['Host' => 'localhost:9507', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'iframe'], null];
        yield 'a top-level document' => ['GET', '/__observatory', ['Host' => 'localhost:9507', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'], 'http://app.localhost:9507/__observatory'];
        yield 'a fetch' => ['GET', '/__observatory/feed', ['Host' => 'localhost:9507', 'Sec-Fetch-Mode' => 'cors'], null];
        yield 'a POST' => ['POST', '/__observatory/stage', ['Host' => 'localhost:9507'], null];
        yield 'not a dev surface' => ['GET', '/about', ['Host' => 'localhost:9507'], null];
        yield 'a stranger through nginx defaults (HTTP/1.0)' => ['GET', '/__observatory', ['Host' => '127.0.0.1:9507'], null, 'HTTP/1.0'];
        yield 'a visitor a proxy forwards' => ['GET', '/__observatory', ['Host' => 'localhost:9507', 'X-Forwarded-For' => '203.0.113.9'], null];
        yield 'already under its name' => ['GET', '/__observatory', ['Host' => 'shop.localhost:9507'], null];
    }

    /** @param array<string, string> $headers */
    #[Test]
    #[DataProvider('requests')]
    public function sends_a_bare_localhost_page_load_to_the_localhost_name(string $method, string $path, array $headers, ?string $expected, string $protocol = 'HTTP/1.1'): void
    {
        $request = new Request($method, $path, $headers, [], [], ['remote_addr' => '172.18.0.1', 'server_protocol' => $protocol], []);

        self::assertSame($expected, DevSurfacesUnderLocalhostName::target($request));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function surfaces(): iterable
    {
        yield 'the Observatory' => ['Semitexa\\Dev\\Application\\Payload\\Request\\ObservatoryPayload', '/__observatory', true];
        yield 'the Workbench' => ['Semitexa\\PlatformUi\\Application\\Payload\\Request\\WorkbenchPayload', '/__ui/workbench', true];
        yield 'under the Workbench' => ['Semitexa\\PlatformUi\\Application\\Payload\\Request\\WorkbenchPayload', '/__ui/workbench/forms', true];
        yield "ssr's SSE stream" => ['Semitexa\\Ssr\\Application\\Payload\\Request\\SseKissPayload', '/__semitexa_kiss', false];
        yield "ssr's hug endpoint" => ['Semitexa\\Ssr\\Application\\Payload\\Request\\HugEventPayload', '/__semitexa_hug', false];
        yield "ssr's error page" => ['Semitexa\\Ssr\\Application\\Payload\\Request\\DefaultNotFoundPagePayload', '/__semitexa/error/404', false];
        yield 'a name that only starts like the Workbench' => ['App\\Payload\\Workbenches', '/__ui/workbenches', false];
        yield "the dev package's page outside /__" => ['Semitexa\\Dev\\Application\\Payload\\Request\\SomePayload', '/about', false];
    }

    #[Test]
    #[DataProvider('surfaces')]
    public function only_the_developer_tools_are_redirected(string $payloadClass, string $path, bool $expected): void
    {
        self::assertSame($expected, DevSurfacesUnderLocalhostName::isDevSurface($payloadClass, $path));
    }

    #[Test]
    public function outside_dev_mode_nothing_is_sent_anywhere(): void
    {
        $request = new Request('GET', '/__observatory', ['Host' => 'localhost:9507'], [], [], ['remote_addr' => '172.18.0.1', 'server_protocol' => 'HTTP/1.1'], []);
        self::assertSame('http://app.localhost:9507/__observatory', DevSurfacesUnderLocalhostName::target($request), 'dev: sent');

        putenv('APP_ENV=prod');
        self::assertNull(DevSurfacesUnderLocalhostName::target($request), 'prod: left alone');
    }

    #[Test]
    public function the_answer_is_a_302_with_the_location(): void
    {
        $moved = new DevSurfaceMovedException('http://app.localhost:9507/__observatory');

        self::assertSame(HttpStatus::Found, $moved->getStatusCode());
        self::assertSame(['Location' => 'http://app.localhost:9507/__observatory'], $moved->headers());
    }
}
