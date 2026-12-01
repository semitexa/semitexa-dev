<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Similarity;

use Semitexa\Dev\Application\Service\Ai\Similarity\DuplicateQuery;
use Semitexa\Dev\Application\Service\Ai\Similarity\DuplicateDetector;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Similarity\SimilarityIndexBuilder;

class SimilarityIndexBuilderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-similarity-index-' . uniqid();
        mkdir($this->root . '/src/modules/Foo/src/Application/Handler/PayloadHandler', 0755, true);
        mkdir($this->root . '/src/modules/Foo/src/Application/Handler/DomainListener', 0755, true);
        mkdir($this->root . '/src/modules/Foo/src/Application/Payload/Request', 0755, true);
        mkdir($this->root . '/src/modules/Foo/src/Application/Resource/Response', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function test_indexes_each_kind_under_module(): void
    {
        file_put_contents($this->root . '/src/modules/Foo/src/Application/Payload/Request/GetThingPayload.php', <<<PHP
<?php
namespace Semitexa\\Modules\\Foo\\Application\\Payload\\Request;
use Semitexa\\Authorization\\Attribute\\AsProtectedPayload;
#[AsProtectedPayload(path: '/foo/{id}', methods: ['GET'])]
final class GetThingPayload {}
PHP);
        file_put_contents($this->root . '/src/modules/Foo/src/Application/Resource/Response/GetThingResponse.php', <<<PHP
<?php
namespace Semitexa\\Modules\\Foo\\Application\\Resource\\Response;
final class GetThingResponse {}
PHP);
        file_put_contents($this->root . '/src/modules/Foo/src/Application/Handler/PayloadHandler/GetThingHandler.php', <<<PHP
<?php
namespace Semitexa\\Modules\\Foo\\Application\\Handler\\PayloadHandler;
use Semitexa\\Core\\Attribute\\AsPayloadHandler;
use Semitexa\\Modules\\Foo\\Application\\Payload\\Request\\GetThingPayload;
use Semitexa\\Modules\\Foo\\Application\\Resource\\Response\\GetThingResponse;
#[AsPayloadHandler(payload: GetThingPayload::class, resource: GetThingResponse::class)]
final class GetThingHandler {}
PHP);
        file_put_contents($this->root . '/src/modules/Foo/src/Application/Handler/DomainListener/OnUserRegistered.php', <<<PHP
<?php
namespace Semitexa\\Modules\\Foo\\Application\\Handler\\DomainListener;
use Semitexa\\Core\\Attribute\\AsEventListener;
use Semitexa\\Modules\\Bar\\Domain\\Event\\UserRegistered;
#[AsEventListener(event: UserRegistered::class)]
final class OnUserRegistered {}
PHP);

        $index = (new SimilarityIndexBuilder($this->root, ['src/modules']))->build();

        $payloads = $index->ofKindInModule('payload', 'Foo');
        $this->assertCount(1, $payloads);
        $this->assertSame('GetThingPayload', $payloads[0]->className);
        $this->assertSame('Semitexa\\Modules\\Foo\\Application\\Payload\\Request\\GetThingPayload', $payloads[0]->fqcn);
        $this->assertSame('/foo/{id}', $payloads[0]->extras['route_path']);
        $this->assertSame('GET', $payloads[0]->extras['route_method']);

        $handlers = $index->ofKindInModule('handler', 'Foo');
        $this->assertCount(1, $handlers);
        $this->assertSame('Semitexa\\Modules\\Foo\\Application\\Payload\\Request\\GetThingPayload', $handlers[0]->extras['payload_fqcn']);
        $this->assertSame('Semitexa\\Modules\\Foo\\Application\\Resource\\Response\\GetThingResponse', $handlers[0]->extras['resource_fqcn']);

        $listeners = $index->ofKindInModule('listener', 'Foo');
        $this->assertCount(1, $listeners);
        $this->assertSame('Semitexa\\Modules\\Bar\\Domain\\Event\\UserRegistered', $listeners[0]->extras['event_fqcn']);

        $this->assertCount(1, $index->ofKindInModule('resource', 'Foo'));
    }

    public function test_ignores_files_outside_known_fragments(): void
    {
        mkdir($this->root . '/src/modules/Foo/src/Domain/Service', 0755, true);
        file_put_contents($this->root . '/src/modules/Foo/src/Domain/Service/Whatever.php', "<?php\nclass Whatever {}\n");

        $index = (new SimilarityIndexBuilder($this->root, ['src/modules']))->build();
        $this->assertSame([], $index->all());
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    /**
     * Review of semitexa-dev#327: an unreadable payload was skipped, so the
     * duplicate gate never saw the route it owns and make:page could write a
     * second owner. The index refuses to build instead.
     */
    public function test_an_unreadable_artifact_stops_the_build_instead_of_being_skipped(): void
    {
        $file = $this->root . '/src/modules/Foo/src/Application/Payload/Request/GetThingPayload.php';
        file_put_contents($file, "<?php\nnamespace Semitexa\\Modules\\Foo\\Application\\Payload\\Request;\nfinal class GetThingPayload {}\n");
        chmod($file, 0000);
        clearstatcache();
        // The stack runs as uid 1000; root reads every file whatever its mode.
        self::assertFalse(is_readable($file), 'the file is unreadable for this user, as the test needs');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('src/modules/Foo/src/Application/Payload/Request/GetThingPayload.php');
            (new SimilarityIndexBuilder($this->root))->build();
        } finally {
            chmod($file, 0644);
        }
    }

    /** Review of semitexa-dev#327: an owner of ['GET', 'POST'] owns POST too. */
    public function test_every_method_a_payload_declares_is_indexed(): void
    {
        file_put_contents($this->root . '/src/modules/Foo/src/Application/Payload/Request/OrdersPayload.php', <<<PHP
<?php
namespace Semitexa\\Modules\\Foo\\Application\\Payload\\Request;
use Semitexa\\Core\\Attribute\\AsPublicPayload;
#[AsPublicPayload(path: '/orders', methods: ['GET', 'post'])]
final class OrdersPayload {}
PHP);

        $index = (new SimilarityIndexBuilder($this->root, ['src/modules']))->build();
        $detector = new DuplicateDetector($index);
        $query = static fn (string $method): DuplicateQuery => new DuplicateQuery(
            kind: 'payload',
            module: 'Foo',
            className: 'CreateOrderPayload',
            fqcn: 'Semitexa\\Modules\\Foo\\Application\\Payload\\Request\\CreateOrderPayload',
            relativePath: 'src/modules/Foo/src/Application/Payload/Request/CreateOrderPayload.php',
            extras: ['route_path' => '/orders', 'route_method' => $method],
        );
        $rules = static fn (array $findings): array => array_map(static fn ($f) => $f->rule, $findings);

        self::assertContains('payload.route_already_bound', $rules($detector->check($query('POST'))));
        self::assertContains('payload.route_already_bound', $rules($detector->check($query('GET'))));
        // verify:accept-test-change the two assertContains above show the same detector finds this owner; a method it does not declare must find nothing, which is an empty list by design
        self::assertNotContains('payload.route_already_bound', $rules($detector->check($query('DELETE'))));
    }
}
