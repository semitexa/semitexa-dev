<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Trace;

/**
 * Redacts a query's bindings by the column each one is bound to, read from the
 * statement itself (tk-trace-insert-bindings-dodge-redaction).
 *
 * ContextRedactor judges a value by its key, and a binding's key is the
 * placeholder the ORM chose: `:v0` for an INSERT, `:w0`, `:in0`, `?`. None of
 * them says `password`, so `INSERT INTO users (email, password_hash) VALUES
 * (:v0, :v1)` reached the trace with the hash in it. Here a placeholder is
 * matched to its column: by position in an INSERT's column list, and by the
 * column in front of a comparison, an IN list, a BETWEEN or a SET. A binding
 * whose column, or key, is sensitive is masked.
 *
 * A binding whose column cannot be read, one inside a function call or a raw
 * expression, is masked too: the statement does not say what it holds, and a
 * value lost from a trace is a shrug where a leaked one is an incident.
 */
final class QueryBindingRedactor
{
    private const IDENT = '(?:`(?:[^`]|``)+`|"(?:[^"]|"")+"|\[[^\]]+\]|[A-Za-z_][A-Za-z0-9_$]*)';
    private const COLUMN = '(' . self::IDENT . '(?:\s*\.\s*' . self::IDENT . ')*)';
    private const PLACEHOLDER = '(?<![:\w]):([A-Za-z_][A-Za-z0-9_]*)';
    private const COMPARE = '(?:<=>|!=|<>|<=|>=|=|<|>|(?:NOT\s+)?I?LIKE\b|IS\s+(?:NOT\s+)?DISTINCT\s+FROM\b)';

    /**
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    public static function redact(string $sql, array $params): array
    {
        $columns = self::columnsByPlaceholder($sql);
        $out = [];
        foreach ($params as $key => $value) {
            $name = is_int($key) ? '__pos' . $key : ltrim($key, ':');
            $boundTo = $columns[$name] ?? [];
            $sensitive = $boundTo === [] || (is_string($key) && ContextRedactor::isSensitiveKey($key));
            foreach ($boundTo as $column) {
                $sensitive = $sensitive || ContextRedactor::isSensitiveKey($column);
            }
            $out[$key] = $sensitive ? ContextRedactor::MASK : ContextRedactor::redact([$value])[0];
        }

        return $out;
    }

    /**
     * Placeholder name (a positional `?` as `__pos<N>`) to the columns it is
     * bound to.
     *
     * @return array<string, list<string>>
     */
    public static function columnsByPlaceholder(string $sql): array
    {
        $sql = self::named(self::withoutLiterals($sql));
        $map = [];
        $add = static function (string $column, string $placeholders) use (&$map): void {
            preg_match_all('/' . self::PLACEHOLDER . '/', $placeholders, $found);
            foreach ($found[1] as $name) {
                $map[$name][] = self::lastSegment($column);
            }
        };

        if (preg_match('/^\s*(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+' . self::COLUMN . '\s*\(([^()]*)\)\s*VALUES\s*(.*)$/is', $sql, $insert) === 1) {
            $insertColumns = array_map('trim', explode(',', $insert[2]));
            preg_match_all('/\(([^()]*)\)/', preg_split('/\b(?:ON\s+DUPLICATE|ON\s+CONFLICT|RETURNING)\b/i', $insert[3])[0] ?? '', $tuples);
            foreach ($tuples[1] as $tuple) {
                foreach (explode(',', $tuple) as $i => $slot) {
                    if (isset($insertColumns[$i])) {
                        $add($insertColumns[$i], $slot);
                    }
                }
            }
        }

        $ph = self::PLACEHOLDER;
        preg_match_all('/' . self::COLUMN . '\s*' . self::COMPARE . '\s*(' . $ph . ')/i', $sql, $compared, PREG_SET_ORDER);
        preg_match_all('/' . self::COLUMN . '\s+(?:NOT\s+)?IN\s*\(([^()]*)\)/i', $sql, $lists, PREG_SET_ORDER);
        preg_match_all('/' . self::COLUMN . '\s+(?:NOT\s+)?BETWEEN\s+(' . $ph . ')\s+AND\s+(' . $ph . ')/i', $sql, $ranges, PREG_SET_ORDER);
        foreach ($compared as $m) {
            $add($m[1], $m[2]);
        }
        foreach ($lists as $m) {
            $add($m[1], $m[2]);
        }
        foreach ($ranges as $m) {
            $add($m[1], $m[2] . ' ' . $m[4]);
        }

        return array_map(static fn (array $c): array => array_values(array_unique($c)), $map);
    }

    /** String literals blanked, so a ':x' or '?' inside one is not a placeholder. */
    private static function withoutLiterals(string $sql): string
    {
        return (string) preg_replace_callback(
            "/'(?:[^'\\\\]|\\\\.|'')*'/s",
            static fn (array $m): string => "'" . str_repeat(' ', max(0, strlen($m[0]) - 2)) . "'",
            $sql,
        );
    }

    /** Each positional `?` named `:__pos<N>`, N counting from 0. */
    private static function named(string $sql): string
    {
        $n = 0;

        return (string) preg_replace_callback('/\?/', static function () use (&$n): string {
            return ':__pos' . $n++;
        }, $sql);
    }

    private static function lastSegment(string $column): string
    {
        preg_match_all('/' . self::IDENT . '/', $column, $parts);
        $last = $parts[0] === [] ? $column : $parts[0][count($parts[0]) - 1];

        return trim($last, '`"[] ');
    }
}
