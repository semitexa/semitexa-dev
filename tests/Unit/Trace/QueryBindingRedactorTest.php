<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Trace;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Trace\ContextRedactor;
use Semitexa\Dev\Application\Service\Trace\QueryBindingRedactor;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Query\InsertQuery;

final class QueryBindingRedactorTest extends TestCase
{
    private const M = ContextRedactor::MASK;

    #[Test]
    public function an_insert_masks_the_value_of_a_sensitive_column_by_its_position(): void
    {
        // What InsertQuery sends: the keys say v0, v1, never "password".
        [$sql, $params] = self::insertAsTheOrmBuildsIt(['email' => 'a@b.c', 'password_hash' => '$2y$10$secret', 'api_token' => 't0k']);

        self::assertSame(
            ['v0' => 'a@b.c', 'v1' => self::M, 'v2' => self::M],
            QueryBindingRedactor::redact($sql, $params),
        );
    }

    #[Test]
    public function a_batch_insert_and_its_upsert_clause_are_matched_row_by_row(): void
    {
        $sql = 'INSERT INTO `users` (`email`, `password`) VALUES (:v0_0, :v0_1), (:v1_0, :v1_1)'
            . ' ON DUPLICATE KEY UPDATE `password` = :__u0';

        self::assertSame(
            ['v0_0' => 'a', 'v0_1' => self::M, 'v1_0' => 'b', 'v1_1' => self::M, '__u0' => self::M],
            QueryBindingRedactor::redact($sql, ['v0_0' => 'a', 'v0_1' => 'p1', 'v1_0' => 'b', 'v1_1' => 'p2', '__u0' => 'p3']),
        );
    }

    #[Test]
    public function comparisons_lists_ranges_and_sets_are_matched_to_their_column(): void
    {
        $sql = 'UPDATE `users` SET `name` = :p_name_1, `remember_token` = :p_t_2'
            . ' WHERE `u`.`id` IN (:in0, :in1) AND created_at BETWEEN :f AND :t AND "secret_answer" LIKE :w0';

        self::assertSame(
            ['p_name_1' => 'Ann', 'p_t_2' => self::M, 'in0' => 1, 'in1' => 2, 'f' => '2026-01-01', 't' => '2026-02-01', 'w0' => self::M],
            QueryBindingRedactor::redact($sql, ['p_name_1' => 'Ann', 'p_t_2' => 'r', 'in0' => 1, 'in1' => 2, 'f' => '2026-01-01', 't' => '2026-02-01', 'w0' => 'blue']),
        );
    }

    #[Test]
    public function positional_placeholders_count_past_a_question_mark_inside_a_literal(): void
    {
        $sql = "SELECT * FROM users WHERE note = 'why?' AND email = ? AND password = ?";

        self::assertSame([0 => 'a@b.c', 1 => self::M], QueryBindingRedactor::redact($sql, ['a@b.c', 'hunter2']));
    }

    #[Test]
    public function a_binding_whose_column_the_statement_does_not_say_is_masked(): void
    {
        $sql = 'SELECT * FROM users WHERE LOWER(email) = :raw0 LIMIT :l';

        self::assertSame(['raw0' => self::M, 'l' => self::M], QueryBindingRedactor::redact($sql, ['raw0' => 'a@b.c', 'l' => 10]));
    }

    /** @return iterable<string, array{string, array<array-key, mixed>, array<array-key, mixed>}> */
    public static function handWrittenStatements(): iterable
    {
        // Fable's review of dev#360: each of these wrote the secret unmasked.
        yield 'a function inside a VALUES row' => [
            'INSERT INTO users (id, email, password_hash) VALUES (:id, :email, SHA2(:pw, 256))',
            ['id' => 7, 'email' => 'a@b.c', 'pw' => 'PLAIN'],
            ['id' => 7, 'email' => 'a@b.c', 'pw' => self::M],
        ];
        yield 'a comma inside a quoted column name' => [
            'INSERT INTO t (`a,b`, password) VALUES (:v0, :v1)',
            ['v0' => 'x', 'v1' => 'PLAIN'],
            ['v0' => self::M, 'v1' => self::M],
        ];
        yield 'COLLATE in front of the operator' => [
            'SELECT * FROM t WHERE api_token COLLATE utf8mb4_bin = :raw0',
            ['raw0' => 'PLAIN'],
            ['raw0' => self::M],
        ];
        yield 'a cast' => ['SELECT * FROM t WHERE password_hash::text = :t', ['t' => 'PLAIN'], ['t' => self::M]];
        yield 'RLIKE' => ['SELECT * FROM t WHERE token RLIKE :c', ['c' => 'PLAIN'], ['c' => self::M]];
        yield 'a concatenation' => ['SELECT * FROM t WHERE token || salt = :a', ['a' => 'PLAIN'], ['a' => self::M]];
        yield 'an expression after the placeholder' => ['SELECT * FROM t WHERE id = :a || :b', ['a' => 1, 'b' => 2], ['a' => self::M, 'b' => self::M]];
        yield 'a question mark in a double-quoted string and a comment' => [
            "SELECT * FROM users WHERE note = \"why?\" /* or? */ AND id = ? AND token = ?",
            [5, 'PLAIN'],
            [5, self::M],
        ];
        // CodeRabbit's review of dev#360.
        yield 'a shorter name inside a longer one' => [
            'SELECT * FROM t WHERE id = :w10 + 1 AND password = LOWER(:w1)',
            ['w10' => 1, 'w1' => 'PLAIN'],
            ['w10' => self::M, 'w1' => self::M],
        ];
        yield 'a backslash that SQLite does not read as an escape' => [
            "SELECT * FROM users WHERE note = 'x\\' AND password = ? AND note2 = 'y' AND email = ?",
            ['PLAIN', 'a@b.c'],
            [self::M, self::M],
        ];
        yield 'a question mark in a bracketed name' => [
            'SELECT [a?] FROM users WHERE id = ? AND token = ?',
            [5, 'PLAIN'],
            [self::M, self::M],
        ];
        yield 'one name, one clear use and one unclear' => [
            'SELECT * FROM t WHERE username = :x OR api_token COLLATE utf8mb4_bin = :x',
            ['x' => 'PLAIN'],
            ['x' => self::M],
        ];
        yield 'a named use hidden by a backslash SQLite does not read as an escape' => [
            "SELECT * FROM users WHERE note = 'x\\' AND password = :x AND note2 = 'y' AND email = :x",
            ['x' => 'PLAIN'],
            ['x' => self::M],
        ];
        yield 'a named use hidden by a quote in a bracketed name' => [
            "SELECT [a'] FROM users WHERE password = :x AND note2 = 'y' AND email = :x",
            ['x' => 'PLAIN'],
            ['x' => self::M],
        ];
        yield 'fewer question marks than values' => ['SELECT * FROM t WHERE id = ?', [5, 'PLAIN'], [self::M, self::M]];
    }

    #[Test]
    public function a_name_used_twice_with_clear_columns_stays_readable(): void
    {
        self::assertSame(['x' => 'ann'], QueryBindingRedactor::redact('SELECT * FROM t WHERE username = :x OR login = :x', ['x' => 'ann']));
    }

    /**
     * @param array<array-key, mixed> $params
     * @param array<array-key, mixed> $expected
     */
    #[Test]
    #[DataProvider('handWrittenStatements')]
    public function a_value_the_statement_does_not_tie_to_a_plain_column_is_masked(string $sql, array $params, array $expected): void
    {
        self::assertSame($expected, QueryBindingRedactor::redact($sql, $params));
    }

    #[Test]
    public function a_sensitive_key_is_masked_whatever_its_column(): void
    {
        self::assertSame(['password' => self::M], QueryBindingRedactor::redact('SELECT * FROM t WHERE id = :password', ['password' => 5]));
    }

    /**
     * @param array<string, mixed> $row
     * @return array{string, array<array-key, mixed>}
     */
    private static function insertAsTheOrmBuildsIt(array $row): array
    {
        $adapter = new class () implements DatabaseAdapterInterface {
            public string $sql = '';
            /** @var array<string, mixed> */
            public array $params = [];

            public function execute(string $sql, array $params = []): QueryResult
            {
                $this->sql = $sql;
                $this->params = $params;

                return new QueryResult([], 1, '1');
            }

            public function supports(ServerCapability $capability): bool
            {
                return false;
            }

            public function getServerVersion(): string
            {
                return '0';
            }

            public function query(string $sql): QueryResult
            {
                throw new \LogicException('not used');
            }

            public function lastInsertId(): string
            {
                return '1';
            }
        };
        (new InsertQuery('users', $adapter))->execute($row);

        return [$adapter->sql, $adapter->params];
    }
}
