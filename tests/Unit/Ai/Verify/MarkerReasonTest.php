<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\MarkerReason;

final class MarkerReasonTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function written(): iterable
    {
        yield 'after a colon' => [': the caller wants it', 'the caller wants it'];
        yield 'after a dash, in a file of Windows' => [" — the caller wants it\r", 'the caller wants it'];
        yield 'letters that share a byte with a dash' => ['— “є те”, на що чекає оператор —', '“є те”, на що чекає оператор'];
        yield 'blanks of any kind between its words' => ["the  caller\t\x0B wants\u{00A0}it", 'the caller wants it'];
        yield 'separators between its words' => ['read-only: the caller - wants it', 'read-only: the caller - wants it'];
        yield 'one letter' => ['x', 'x'];
        yield 'separators alone' => [" \t:—- ", ''];
        yield 'nothing' => ['', ''];
        yield 'no text at all' => ["the caller wants \xD0", ''];
    }

    #[Test]
    #[DataProvider('written')]
    public function it_is_what_stands_between_the_separators(string $written, string $reason): void
    {
        self::assertSame($reason, MarkerReason::of($written));
    }
}
