<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

use Semitexa\Core\Support\Str;

/**
 * The one-line `signal` every verification result carries: whitespace folded,
 * cut, between two characters, to a length a terminal line and an NDJSON reader both survive.
 */
final class SignalText
{
    private const MAX = 240;

    public static function compress(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return strlen($value) > self::MAX ? Str::cut($value, self::MAX - 3) . '...' : $value;
    }

    /**
     * The last non-empty line of a command's output, console tags removed.
     *
     * A console block (`[OK]`, `[ERROR]`, `[WARNING]`) wraps a long sentence
     * onto indented lines; its last line alone read 'build.' or 'rendering.'.
     * When the last line continues such a block, the whole block is the line.
     */
    public static function lastLine(string $output): string
    {
        $lines = preg_split('/\r\n|\n|\r/', rtrim($output)) ?: [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if (trim($lines[$i]) === '') {
                continue;
            }
            $from = self::blockStart($lines, $i) ?? $i;
            $text = implode(' ', array_map('trim', array_slice($lines, $from, $i - $from + 1)));

            return self::compress(trim(preg_replace('/\[[a-zA-Z]+\]/', '', $text) ?? ''));
        }

        return '';
    }

    /**
     * Where the console block that line $last continues starts, or null when
     * $last is a line of its own.
     *
     * A block line is ` [TAG] text`; its wrapped lines are indented to where
     * the text starts, which is how SymfonyStyle writes them. An indented
     * line under anything else (`[INFO] context` then `    detail`), or a
     * last line that is itself a tag line, is not a continuation.
     *
     * @param list<string> $lines
     */
    private static function blockStart(array $lines, int $last): ?int
    {
        if (self::tagWidth($lines[$last]) !== null) {
            return null;
        }
        $indent = strspn($lines[$last], ' ');
        if ($indent === 0) {
            return null;
        }
        for ($j = $last - 1; $j >= 0; $j--) {
            if (trim($lines[$j]) === '') {
                return null;
            }
            $width = self::tagWidth($lines[$j]);
            if ($width !== null) {
                return $width === $indent ? $j : null;
            }
            if (strspn($lines[$j], ' ') !== $indent) {
                return null;
            }
        }

        return null;
    }

    /** Where the text of a ` [TAG] text` line starts, or null for any other line. */
    private static function tagWidth(string $line): ?int
    {
        return preg_match('/^( ?\[[A-Z]+\] )\S/', $line, $m) === 1 ? strlen($m[1]) : null;
    }
}
