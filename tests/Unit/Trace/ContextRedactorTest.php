<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Trace;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Server\SwooleBootstrap;
use Semitexa\Dev\Application\Service\Trace\ContextRedactor;
use Semitexa\Dev\Application\Service\Trace\HydrationCapture;
use Semitexa\Dev\Application\Service\Trace\TraceBuffer;
use Swoole\Coroutine;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Swoole\Runtime;

/**
 * The redactor is the only gate between real request data and files on disk,
 * so its tests are the security tests of the whole deep-context feature: a
 * secret must die at every nesting level and under every key spelling, and
 * the bounded-size rules must hold no matter what a payload contains.
 */
final class ContextRedactorTest extends TestCase
{
    #[Test]
    public function sensitive_keys_are_masked_at_every_depth_and_spelling(): void
    {
        $out = ContextRedactor::redact([
            'password' => 'p1',
            'Password' => 'p2',
            'api_key' => 'k1',
            'X-Auth-Token' => 't1',
            'dbPassword' => 'p3',
            'user' => [
                'name' => 'taras',
                'credentials' => ['a', 'b'],
                'session_id' => 's1',
            ],
        ]);

        self::assertSame(ContextRedactor::MASK, $out['password']);
        self::assertSame(ContextRedactor::MASK, $out['Password']);
        self::assertSame(ContextRedactor::MASK, $out['api_key']);
        self::assertSame(ContextRedactor::MASK, $out['X-Auth-Token']);
        self::assertSame(ContextRedactor::MASK, $out['dbPassword']);
        self::assertSame(ContextRedactor::MASK, $out['user']['credentials'], 'a sensitive key masks its whole subtree');
        self::assertSame(ContextRedactor::MASK, $out['user']['session_id']);
        self::assertSame('taras', $out['user']['name'], 'benign values survive');
    }

    #[Test]
    public function benign_keys_containing_similar_words_are_not_masked(): void
    {
        $out = ContextRedactor::redact(['author' => 'x', 'category' => 'y']);

        self::assertSame('x', $out['author'], '`author` must not match `authorization`');
        self::assertSame('y', $out['category']);
    }

    /** What a sign-in provider sends the browser back with, and what an application sends to spend it. */
    #[Test]
    public function a_one_time_code_is_masked_with_its_state_and_a_code_of_something_else_is_not(): void
    {
        $mask = ContextRedactor::MASK;
        $callback = new class {
            public string $code = 'c-1';
            protected string $state = 's-1';
            public int $statusCode = 302;

            public function setState(string $state): void
            {
                $this->state = $state;
            }
        };
        self::assertSame(['code' => $mask, 'state' => $mask, 'statusCode' => 302], ContextRedactor::snapshot($callback));

        foreach ([
            [['code' => 'c-1', 'state' => 's-1', 'statusCode' => 302], ['code' => $mask, 'state' => $mask, 'statusCode' => 302]],
            [['answer' => ['Code' => 'c-1', 'STATE' => 's-1']], ['answer' => ['Code' => $mask, 'STATE' => $mask]]],
            [['grant_type' => 'authorization_code', 'code' => 'c-1'], ['grant_type' => 'authorization_code', 'code' => $mask]],
            [['code' => 'c-1', 'code_verifier' => 'v-1'], ['code' => $mask, 'code_verifier' => $mask]],
            [['code' => 'UA', 'countryCode' => 'UA'], ['code' => 'UA', 'countryCode' => 'UA']],
            [['state' => 'paid', 'statusCode' => 200], ['state' => 'paid', 'statusCode' => 200]],
            [['code', 'state'], ['code', 'state']],
        ] as [$given, $kept]) {
            self::assertSame($kept, ContextRedactor::redact($given));
        }
        $far = ['code' => 'c-1', ...array_fill_keys(array_map(static fn (int $i): string => "field{$i}", range(1, 30)), 'x'), 'state' => 's-1'];
        self::assertSame($mask, ContextRedactor::redact($far)['code'], 'also where the state is past what is kept');
    }

    /** Only what the snapshot shows is company for a `code`. */
    #[Test]
    public function a_state_the_snapshot_leaves_out_hides_no_code(): void
    {
        $address = new class {
            public static string $state = 'shared';
            public string $code = 'UA';
            public string $redirectUri;
            private string $codeVerifier = 'derived';

            public function derived(): string
            {
                return $this->codeVerifier;
            }
        };

        self::assertSame(['code' => 'UA'], ContextRedactor::snapshot($address));
    }

    /** A payload that takes the code and never declared the state that was sent with it. */
    #[Test]
    public function the_snapshot_of_a_payload_goes_by_what_the_request_came_with(): void
    {
        $payload = new class {
            public string $code = 'c-1';
        };
        $captured = null;
        $hooks = (Coroutine::getOptions() ?? [])['hook_flags'] ?? null;
        try {
            Coroutine\run(static function () use ($payload, &$captured): void {
                $request = new Request();
                $request->get = ['code' => 'c-1', 'state' => 's-1'];
                Coroutine::getContext()[SwooleBootstrap::COROUTINE_CONTEXT_KEY] = [$request, new Response(), new \ReflectionClass(Server::class)->newInstanceWithoutConstructor()];
                $captured = HydrationCapture::of($payload, new TraceBuffer(0.0, 1));
            });
        } finally {
            // run() hooks the whole process, and a hooked proc_open outside a coroutine ends it in a later test.
            Runtime::enableCoroutine(0);
            Coroutine::set(['hook_flags' => $hooks]);
        }

        $mask = ContextRedactor::MASK;
        self::assertSame(['snapshot' => ['code' => $mask], 'input' => ['code' => $mask, 'state' => $mask]], $captured);
        self::assertSame(['code' => 'c-1'], ContextRedactor::snapshot($payload), 'a code alone is a country\'s');
    }

    #[Test]
    public function strings_are_truncated_and_structures_bounded(): void
    {
        $out = ContextRedactor::redact([
            'long' => str_repeat('a', 500),
            'deep' => ['l2' => ['l3' => ['l4' => ['l5' => 'too deep']]]],
            'wide' => array_fill(0, 40, 'x'),
        ]);

        self::assertSame(201, mb_strlen($out['long']), '200 chars plus the ellipsis');
        self::assertSame('[array:1]', $out['deep']['l2']['l3'], 'depth capped by collapsing, not by dropping');
        self::assertCount(26, $out['wide'], '25 items plus the +more marker');
        self::assertSame('[+15 more]', $out['wide']['…']);
    }

    #[Test]
    public function a_snapshot_reads_initialized_public_state_only(): void
    {
        $dto = new class {
            public string $email = 'a@b.c';
            public string $password = 'hunter2';
            public array $tags = ['x', 'y'];
            public string $uninitialized;
            private string $internal = 'no';

            public function internal(): string
            {
                return $this->internal;
            }
        };

        $snap = ContextRedactor::snapshot($dto);

        self::assertSame('a@b.c', $snap['email']);
        self::assertSame(ContextRedactor::MASK, $snap['password'], 'a secret payload field must not reach disk');
        self::assertSame(['x', 'y'], $snap['tags']);
        self::assertArrayNotHasKey('uninitialized', $snap, 'reading it would fatal on a typed property');
        self::assertArrayNotHasKey('internal', $snap, 'private state is not the payload contract');
    }

    #[Test]
    public function a_snapshot_reads_the_private_fields_the_hydrator_writes_through_setters(): void
    {
        $dto = new class {
            private int $perPage = 3;
            private string $apiToken = 'sk-live-123';
            private string $cache = 'derived';
            private ?string $note;

            public function setPerPage(int $perPage): void { $this->perPage = $perPage; }
            public function setApiToken(string $apiToken): void { $this->apiToken = $apiToken; }
            public function setNote(?string $note): void { $this->note = $note; }
            public static function setCache(string $cache): void {}
        };

        $snap = ContextRedactor::snapshot($dto);

        self::assertSame(3, $snap['perPage'], 'the canonical payload shape — private property + setter — is input');
        self::assertSame(ContextRedactor::MASK, $snap['apiToken'], 'a setter does not exempt a secret from redaction');
        self::assertArrayNotHasKey('cache', $snap, 'a static setX() is not a hydrator entry point');
        self::assertArrayNotHasKey('note', $snap, 'uninitialized stays out');
    }

    #[Test]
    public function positional_query_bindings_survive_as_bounded_scalars(): void
    {
        $out = ContextRedactor::redact([0 => 'w-123', 1 => 42, 2 => str_repeat('b', 300)]);

        self::assertSame('w-123', $out[0]);
        self::assertSame(42, $out[1]);
        self::assertSame(201, mb_strlen($out[2]));
    }
}
