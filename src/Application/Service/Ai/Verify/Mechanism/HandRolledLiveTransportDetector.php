<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

/**
 * Finds live updates wired by hand in application JavaScript.
 *
 * Two shapes, both of which `#[WithTransport]` already provides — with cross
 * worker delivery, reconnection and per-tenant isolation that a hand-rolled
 * client does not get:
 *
 *  - a raw `new EventSource(...)` or `new WebSocket(...)`, which needs a bespoke
 *    endpoint on the other end;
 *  - `setInterval` around a `fetch`, which is polling: the same answer
 *    re-requested on a timer, paying for every viewer whether anything changed
 *    or not.
 *
 * `EventSource` is the highest-precision signal in this whole rule set — the
 * class exists for exactly one purpose, so its presence in application code is
 * not open to interpretation. Measured when written: 0 occurrences in
 * `src/modules`, 6 inside framework packages, which are the implementations of
 * the mechanism and correctly out of scope.
 */
final class HandRolledLiveTransportDetector implements MechanismDetectorInterface
{
    /**
     * Lines allowed between the timer and the request it repeats.
     *
     * A `setInterval` far away from any `fetch` is a timer, not polling —
     * an animation tick or a countdown, and reporting it would be the rule
     * inventing an intent it cannot see.
     */
    private const POLL_PROXIMITY_LINES = 15;

    /** How far a named callback's body is read for its request. */
    private const CALLBACK_BODY_LINES = 200;

    /** @return non-empty-list<string> */
    public function extensions(): array
    {
        return ['js', 'mjs'];
    }

    /**
     * @param list<string> $lines
     * @return list<MechanismFinding>
     */
    public function detect(string $file, array $lines): array
    {
        $findings = [];

        foreach ($lines as $index => $line) {
            if (preg_match('/\bnew\s+(EventSource|WebSocket)\s*\(/', $line, $m) === 1) {
                $findings[] = new MechanismFinding(
                    file: $file,
                    line: $index + 1,
                    capabilityId: 'ssr.transport',
                    evidence: sprintf('new %s(...) at line %d — a live channel opened by hand', $m[1], $index + 1),
                );
                continue;
            }

            if (preg_match('/\bsetInterval\s*\(/', $line) !== 1) {
                continue;
            }

            $fetchLine = self::fetchWithin($lines, $index, self::POLL_PROXIMITY_LINES)
                ?? self::fetchInNamedCallback($lines, $line);
            if ($fetchLine === null) {
                continue;
            }

            $findings[] = new MechanismFinding(
                file: $file,
                line: $index + 1,
                capabilityId: 'ssr.transport',
                evidence: sprintf(
                    'setInterval at line %d repeating a fetch at line %d — polling',
                    $index + 1,
                    $fetchLine,
                ),
            );
        }

        return $findings;
    }

    /**
     * `setInterval(refresh, 2000)` or `setInterval(() => refresh(), 2000)`
     * with `function refresh() { fetch(...) }` declared anywhere in the file:
     * the request usually sits above the timer, out of the window below it.
     * Opus's event-live.js (ai-back-off 2026-12-03) had its fetch at line 66
     * and setInterval(refresh) at line 86, and passed. A callback whose body
     * has no request is a timer, still not reported.
     *
     * @param list<string> $lines
     * @return int|null 1-based line of the request in the callback's body
     */
    private static function fetchInNamedCallback(array $lines, string $timerLine): ?int
    {
        if (preg_match('/\bsetInterval\s*\(\s*(?:(?:async\s*)?\(\s*\)\s*=>\s*(?:await\s+)?)?([A-Za-z_$][\w$]*)\s*(?:\(\s*\))?\s*[,)]/', $timerLine, $m) !== 1) {
            return null;
        }
        $code = self::code(implode("\n", $lines));
        $name = preg_quote($m[1], '/');
        $declaration = '/\bfunction\s+' . $name . '\s*\(|\b(?:const|let|var)\s+' . $name . '\s*=\s*(?:async\s+)?(?:function\b|\([^)]*\)\s*=>|[A-Za-z_$][\w$]*\s*=>)/';

        // Two declarations of the name, on one line or many, are two scopes;
        // which one the timer reaches is not read here, so neither is reported.
        if (preg_match_all($declaration, $code, $all, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$header, $at] = $all[0][0];
        $body = self::body($code, $at + strlen($header), str_ends_with($header, '=>'));
        if ($body === null || preg_match('/\bfetch\s*\(|\bXMLHttpRequest\b/', $body[0], $request, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return substr_count($code, "\n", 0, $body[1] + $request[0][1]) + 1;
    }

    /**
     * The body that follows a declaration's header, with its offset: a braced
     * block to its matching brace, or an expression arrow's expression to the
     * end of its statement (a `;`, or a line break outside brackets that does
     * not continue the expression). Read on code with strings and comments
     * blanked, and capped, so an unmatched brace cannot run on forever.
     *
     * @return array{string, int}|null
     */
    private static function body(string $code, int $from, bool $afterArrow): ?array
    {
        $rest = substr($code, $from);
        if ($afterArrow && preg_match('/^\s*(?!\{)\S/', $rest, $lead) === 1) {
            $start = $from + strlen($lead[0]) - 1;
            $depth = 0;
            $lines = 0;
            for ($i = $start, $n = strlen($code); $i < $n; $i++) {
                $char = $code[$i];
                $depth += match ($char) { '(', '[', '{' => 1, ')', ']', '}' => -1, default => 0 };
                $endsHere = $char === ';'
                    || ($char === "\n" && !self::continues(substr($code, $start, $i - $start), substr($code, $i + 1)));
                if ($depth < 0 || ($depth === 0 && $endsHere) || ($char === "\n" && ++$lines > self::CALLBACK_BODY_LINES)) {
                    break;
                }
            }

            return [substr($code, $start, $i - $start), $start];
        }

        // Past the parameter list first: a destructured or defaulted
        // parameter (`function load({id} = {})`) has braces of its own.
        $open = strpos($code, '{', self::pastParameters($code, $from));
        if ($open === false) {
            return null;
        }
        $depth = 0;
        $lines = 0;
        for ($i = $open, $n = strlen($code); $i < $n; $i++) {
            $depth += match ($code[$i]) { '{' => 1, '}' => -1, default => 0 };
            if ($depth === 0 || ($code[$i] === "\n" && ++$lines > self::CALLBACK_BODY_LINES)) {
                break;
            }
        }

        return [substr($code, $open, $i - $open + 1), $open];
    }

    /**
     * Where a parameter list that opens at or after $from closes: the header
     * of `function name(` ends inside it, `function` of `= function (...)` just
     * before it. $from itself when no list follows.
     */
    private static function pastParameters(string $code, int $from): int
    {
        $start = $from;
        if (!str_ends_with(substr($code, 0, $from), '(')) {
            if (preg_match('/\G\s*\w*\s*\(/', $code, $m, 0, $from) !== 1) {
                return $from;
            }
            $start = $from + strlen($m[0]);
        }
        $depth = 1;
        for ($i = $start, $n = strlen($code); $i < $n && $depth > 0; $i++) {
            $depth += match ($code[$i]) { '(' => 1, ')' => -1, default => 0 };
        }

        return $i;
    }

    /** Does the expression go on past this line break: an operator ends the line, or one starts the next? */
    private static function continues(string $before, string $after): bool
    {
        return preg_match('/(?:[.,(\[{+\-*\/%&|^!?:=<>]|=>)\s*$/', $before) === 1
            || preg_match('/^\s*(?:[.?:*\/%&|^=<>,]|\+(?!\+)|-(?!-))/', $after) === 1;
    }

    /**
     * The file with its string literals and comments blanked, line breaks
     * kept, so braces and requests are read in code only: a `'{'` in a
     * message or a brace in a block comment opens nothing, and a commented-out
     * fetch is no request. A regex literal is not told apart.
     */
    private static function code(string $source): string
    {
        return preg_replace_callback(
            '/\/\*.*?(?:\*\/|$)|\/\/[^\n]*|"(?:\\\\.|[^"\\\\\n])*"|\'(?:\\\\.|[^\'\\\\\n])*\'|`(?:\\\\.|[^`\\\\])*`/s',
            static fn (array $m): string => ($m[0][0] === '/' ? '' : '""') . str_repeat("\n", substr_count($m[0], "\n")),
            $source,
        ) ?? $source;
    }

    /**
     * @param list<string> $lines
     * @return int|null 1-based line of the repeated request
     */
    private static function fetchWithin(array $lines, int $from, int $window): ?int
    {
        $last = min(count($lines) - 1, $from + $window);
        for ($i = $from; $i <= $last; $i++) {
            if (preg_match('/\bfetch\s*\(|\bXMLHttpRequest\b/', $lines[$i]) === 1) {
                return $i + 1;
            }
        }

        return null;
    }
}
