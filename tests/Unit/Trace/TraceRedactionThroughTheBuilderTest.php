<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Trace;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Trace\QueryBindingRedactor;
use Semitexa\Orm\Adapter\QueryRecorder;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Query\InsertQuery;
use Semitexa\Orm\Query\UpdateQuery;

/**
 * A trace's query entry is the SQL text the ORM recorded plus the bindings
 * QueryBindingRedactor lets through: exactly what RequestTracer's observer
 * keeps. Two leaks were closed in two packages. A secret bound to a column
 * named for what it holds was kept under its placeholder (:v1, :s0). A secret
 * written into the statement as a literal was kept in the text (orm#134,
 * semitexa/orm 2026.12.09.0946).
 *
 * The unit tests of each side use hand-written SQL. This one runs the
 * statements the ORM's own builders write, through a real adapter, and reads
 * what an observer receives (tk-dev-trace-redaction-builder-test).
 */
final class TraceRedactionThroughTheBuilderTest extends TestCase
{
    private const SECRETS = ['HASH-SECRET', 'TOKEN-SECRET', 'NEW-HASH-SECRET', 'LITERAL-SECRET'];

    #[Test]
    public function a_trace_keeps_neither_a_sensitive_binding_nor_a_literal(): void
    {
        // QueryRecorder is process-global with one observer slot. Starting
        // from no session means stop() below puts it back exactly as it was:
        // not recording, no observer, an empty log. A session left open by
        // an earlier test would have its observer replaced, so it fails here,
        // before the first statement could reach that session's log.
        self::assertFalse(QueryRecorder::isRecording(), 'a QueryRecorder session was left open before this test');

        $db = new SqliteAdapter('sqlite::memory:');
        $db->execute('CREATE TABLE trace_users (id INTEGER PRIMARY KEY, email VARCHAR(64), password_hash VARCHAR(64), api_token VARCHAR(64))');

        /** @var list<array{sql: string, bindings: array<array-key, mixed>}> $entries */
        $entries = [];
        QueryRecorder::start();
        try {
            QueryRecorder::observe(static function (string $sql, array $params) use (&$entries): void {
                $entries[] = ['sql' => $sql, 'bindings' => QueryBindingRedactor::redact($sql, $params)];
            });

            // A sensitive column by position in an INSERT's column list.
            (new InsertQuery('trace_users', $db))->execute(['email' => 'ada@example.test', 'password_hash' => 'HASH-SECRET', 'api_token' => 'TOKEN-SECRET']);
            // A sensitive column in a SET, with the row picked by a readable one.
            (new UpdateQuery('trace_users', $db))->where('email', '=', 'ada@example.test')->executeWhere(['password_hash' => 'NEW-HASH-SECRET']);
            // A secret written into the statement, not bound.
            (new UpdateQuery('trace_users', $db))->whereRaw("api_token = 'LITERAL-SECRET'")->executeWhere(['email' => 'ada@example.test']);
        } finally {
            QueryRecorder::stop();
        }

        self::assertFalse(QueryRecorder::isRecording(), 'the recorder is back to no session');
        self::assertCount(3, $entries, 'the observer saw every statement the builders wrote');
        // The writes ran: the secrets are in the table, so their absence below is the trace's doing.
        self::assertSame('NEW-HASH-SECRET', $db->query('SELECT password_hash FROM trace_users')->fetchAll()[0]['password_hash']);

        $seen = (string) json_encode($entries, JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('ada@example.test', $seen, 'a binding of a plain column stays readable');
        self::assertStringContainsString('UPDATE', $seen);
        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $seen, $secret . ' reached the trace');
        }
    }
}
