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
    private const IDENT = '(?:`(?:[^`]|``)+`|"(?:[^"]|"")+"|[A-Za-z_][A-Za-z0-9_$]*)';
    private const COLUMN = '(' . self::IDENT . '(?:\s*\.\s*' . self::IDENT . ')*)';
    // Possessive: a name followed by an operator must not give back its last
    // character and pass for a shorter one (:w10 + 1 read as :w1, CodeRabbit).
    private const PLACEHOLDER = '(?<![:\w]):([A-Za-z_][A-Za-z0-9_]*+)';
    // The column must open an operand: after the start, '(', ',' or a keyword.
    // Without it a word in front of the operator passed for the column:
    // `api_token COLLATE utf8mb4_bin = ?`, `token || salt = :a` (Fable, dev#360).
    private const OPENS = '(?:^|[(,]|\b(?:WHERE|AND|OR|XOR|NOT|ON|SET|UPDATE|HAVING|WHEN|BINARY)\b)\s*';
    private const COMPARE = '(?:<=>|!=|<>|<=|>=|=|<|>|\b(?:NOT\s+)?I?LIKE\b|\bIS\s+(?:NOT\s+)?DISTINCT\s+FROM\b)';
    // What the ORM's own placeholder expander skips: strings, quoted names,
    // comments. A positional `?` is counted only outside them.
    private const SKIPPED = <<<'REGEX'
    /'(?:[^'\\]|\\.|'')*'|"(?:[^"\\]|\\.|"")*"|`(?:[^`]|``)*`|--[^\n]*|#[^\n]*|\/\*.*?\*\/|\?|(?<![:\w]):([A-Za-z_][A-Za-z0-9_]*+)/s
    REGEX;

    /**
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    public static function redact(string $sql, array $params): array
    {
        $columns = self::columnsByPlaceholder($sql);
        $positional = 0;
        foreach (array_keys($columns) as $name) {
            $positional += str_starts_with($name, '__pos') ? 1 : 0;
        }
        // The statement is read with MySQL's quoting rules; a backslash in a
        // string or a [bracketed] name, read by SQLite's, could hide a use of a
        // name or shift the `?` count (CodeRabbit). Then nothing is trusted, and
        // no `?` is when the count does not add up.
        $ambiguous = str_contains($sql, '\\') || str_contains($sql, '[');
        $trustPositions = !array_is_list($params) || $positional === count($params);
        $out = [];
        foreach ($params as $key => $value) {
            $name = is_int($key) ? '__pos' . $key : ltrim($key, ':');
            $boundTo = $ambiguous || (is_int($key) && !$trustPositions) ? [] : $columns[$name] ?? [];
            // '' is an occurrence whose column the statement does not say.
            $sensitive = $boundTo === [] || in_array('', $boundTo, true) || (is_string($key) && ContextRedactor::isSensitiveKey($key));
            foreach ($boundTo as $column) {
                $sensitive = $sensitive || ContextRedactor::isSensitiveKey($column);
            }
            $out[$key] = $sensitive ? ContextRedactor::MASK : ContextRedactor::redact([$value])[0];
        }

        return $out;
    }

    /**
     * Placeholder name (a positional `?` as `__pos<N>`) to the column of each
     * of its occurrences, '' for one whose column the statement does not say:
     * a name used twice is only as safe as its least clear use (CodeRabbit).
     *
     * @return array<string, list<string>>
     */
    public static function columnsByPlaceholder(string $sql): array
    {
        $names = [];
        $sql = self::normalized($sql, $names);
        $map = [];
        // Only a slot that is one placeholder and nothing else is bound to the
        // column: in `SHA2(:pw, 256)` or `LOWER(:e)` the statement does not say.
        $add = static function (string $column, string $slot) use (&$map): void {
            $column = self::lastSegment($column);
            if ($column !== '' && preg_match('/^\s*' . self::PLACEHOLDER . '\s*$/', $slot, $one) === 1) {
                $map[$one[1]][] = $column;
            }
        };

        if (preg_match('/^\s*(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+' . self::COLUMN . '\s*\(([^()]*)\)\s*VALUES?\s*/i', $sql, $insert) === 1) {
            $insertColumns = self::topLevel($insert[2]);
            foreach (self::tuples(substr($sql, strlen($insert[0]))) as $tuple) {
                foreach (self::topLevel($tuple) as $i => $slot) {
                    if (isset($insertColumns[$i])) {
                        $add($insertColumns[$i], $slot);
                    }
                }
            }
        }

        $ph = self::PLACEHOLDER;
        $open = self::OPENS . self::COLUMN;
        preg_match_all('/' . $open . '\s*' . self::COMPARE . '\s*(' . $ph . ')(?!\s*(?:[-+*\/%|&^.(]|::))/i', $sql, $compared, PREG_SET_ORDER);
        preg_match_all('/' . $open . '\s+(?:NOT\s+)?IN\s*\(([^()]*)\)/i', $sql, $lists, PREG_SET_ORDER);
        preg_match_all('/' . $open . '\s+(?:NOT\s+)?BETWEEN\s+(' . $ph . ')\s+AND\s+(' . $ph . ')/i', $sql, $ranges, PREG_SET_ORDER);
        foreach ($compared as $m) {
            $add($m[1], $m[2]);
        }
        foreach ($lists as $m) {
            foreach (self::topLevel($m[2]) as $slot) {
                $add($m[1], $slot);
            }
        }
        foreach ($ranges as $m) {
            $add($m[1], $m[2]);
            $add($m[1], $m[4]);
        }

        $columns = [];
        foreach ($names as $tag => $name) {
            $columns[$name][] = $map[$tag][0] ?? '';
        }

        return array_map(static fn (array $c): array => array_values(array_unique($c)), $columns);
    }

    /**
     * Strings emptied and comments dropped; a quoted name kept only when it is
     * a plain name (anything else reads as no column); each placeholder
     * occurrence outside them renamed `:o<K>`, its own name in $names[o<K>]
     * (a positional `?` as `__pos<N>`, N counting from 0).
     *
     * @param array<string, string> $names
     */
    private static function normalized(string $sql, array &$names): string
    {
        $n = 0;

        return (string) preg_replace_callback(self::SKIPPED, static function (array $m) use (&$n, &$names): string {
            $token = $m[0];
            if ($token === '?' || $token[0] === ':') {
                $tag = 'o' . count($names);
                $names[$tag] = $token === '?' ? '__pos' . $n++ : substr($token, 1);

                return ':' . $tag;
            }

            return match ($token[0]) {
                "'" => "''",
                '"', '`' => preg_match('/^.[A-Za-z_][A-Za-z0-9_$]*.$/', $token) === 1 ? $token : ' ',
                default => ' ',
            };
        }, $sql);
    }

    /**
     * The parenthesised rows after VALUES, each the text inside its outermost
     * parentheses; reading stops at the first thing that is not a row.
     *
     * @return list<string>
     */
    private static function tuples(string $rest): array
    {
        $tuples = [];
        $depth = 0;
        $from = 0;
        $length = strlen($rest);
        for ($i = 0; $i < $length; $i++) {
            $char = $rest[$i];
            if ($char === '(') {
                if ($depth++ === 0) {
                    $from = $i + 1;
                }
            } elseif ($char === ')') {
                if (--$depth === 0) {
                    $tuples[] = substr($rest, $from, $i - $from);
                } elseif ($depth < 0) {
                    break;
                }
            } elseif ($depth === 0 && !ctype_space($char) && $char !== ',') {
                break;
            }
        }

        return $tuples;
    }

    /**
     * A list split on the commas outside parentheses.
     *
     * @return list<string>
     */
    private static function topLevel(string $list): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        foreach (str_split($list) as $char) {
            if ($char === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $depth += match ($char) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            $current .= $char;
        }
        $parts[] = trim($current);

        return $parts;
    }

    private static function lastSegment(string $column): string
    {
        preg_match_all('/' . self::IDENT . '/', $column, $parts);
        $last = $parts[0] === [] ? $column : $parts[0][count($parts[0]) - 1];

        return trim($last, '`"[] ');
    }
}
