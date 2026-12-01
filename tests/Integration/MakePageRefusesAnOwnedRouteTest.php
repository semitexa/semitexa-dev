<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Dev\Application\Console\Command\MakePageCommand;
use Semitexa\Dev\Application\Service\Ai\Similarity\SimilarityIndexBuilder;
use Semitexa\Dev\Application\Service\Ai\Similarity\IndexedArtifact;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * make:page writes a payload, and took a route another payload already owned:
 * one of the two lost it, and the next console boot failed on a handler with
 * no route (seen 2026-12-01 in a project; tk-make-page-takes-an-owned-route).
 * make:payload refuses that through DuplicateGate; make:page ran no gate.
 *
 * Against this workspace's own payloads, as a dry run: nothing is written.
 */
final class MakePageRefusesAnOwnedRouteTest extends TestCase
{
    #[Test]
    public function a_route_another_payload_owns_is_refused_with_its_owner_named(): void
    {
        $owner = $this->anOwnedGetRoute();

        [$exit, $display] = $this->makePage((string) $owner->extras['route_path']);

        self::assertSame(1, $exit, $display);
        $refusal = json_decode(trim($display), true);
        self::assertIsArray($refusal, $display);
        self::assertSame('route_already_bound', $refusal['reason']);
        self::assertNull($refusal['override_flag'], 'no flag passes it');
        self::assertStringContainsString($owner->className, (string) $refusal['how_to_override']);
    }

    #[Test]
    public function a_free_route_still_plans_the_page(): void
    {
        [$exit, $display] = $this->makePage('/owned-route-probe-' . bin2hex(random_bytes(3)));

        self::assertSame(0, $exit, $display);
        $planned = json_decode(trim($display), true);
        self::assertIsArray($planned, $display);
        self::assertSame('dry_run', $planned['result']['status'] ?? null, 'the page was planned, not refused');
    }

    private function anOwnedGetRoute(): IndexedArtifact
    {
        $root = dirname(__DIR__, 4);
        foreach ((new SimilarityIndexBuilder($root))->build()->ofKind('payload') as $artifact) {
            if (($artifact->extras['route_method'] ?? '') === 'GET' && str_starts_with((string) ($artifact->extras['route_path'] ?? ''), '/')) {
                return $artifact;
            }
        }
        self::fail('the workspace has no payload bound to a GET route to collide with');
    }

    /** @return array{int, string} */
    private function makePage(string $path): array
    {
        $command = new MakePageCommand();
        $discovery = new ClassDiscovery();
        $discovery->initialize();
        (new ReflectionProperty(MakePageCommand::class, 'classDiscovery'))->setValue($command, $discovery);
        $command->setName('make:page');
        $app = new Application();
        $app->add($command);

        $tester = new CommandTester($app->find('make:page'));
        // Dry run is the default: nothing is written.
        $exit = $tester->execute([
            '--module' => 'UiPlayground',
            '--name' => 'OwnedRouteProbe',
            '--path' => $path,
            '--method' => 'GET',
            '--json' => true,
        ]);

        return [$exit, $tester->getDisplay()];
    }
}
