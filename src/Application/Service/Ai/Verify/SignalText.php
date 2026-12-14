<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * The one-line `signal` every verification result carries: whitespace folded,
 * cut to a length a terminal line and an NDJSON reader both survive.
 */
final class SignalText
{
    private const MAX = 240;

    public static function compress(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return strlen($value) > self::MAX ? substr($value, 0, self::MAX - 3) . '...' : $value;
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
        $lines = preg_split('/\R/', rtrim($output)) ?: [];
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
     * @param list<string> $lines
     */
    private static function blockStart(array $lines, int $last): ?int
    {
        if (preg_match('/^\s/', $lines[$last]) !== 1) {
            return null;
        }
        for ($j = $last - 1; $j >= 0; $j--) {
            if (trim($lines[$j]) === '') {
                return null;
            }
            if (preg_match('/^\s*\[[A-Z]+\]\s/', $lines[$j]) === 1) {
                return $j;
            }
            if (preg_match('/^\s/', $lines[$j]) !== 1) {
                return null;
            }
        }

        return null;
    }
}
