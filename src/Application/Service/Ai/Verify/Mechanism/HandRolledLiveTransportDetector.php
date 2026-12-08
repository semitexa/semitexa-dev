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
        $name = preg_quote($m[1], '/');
        $declaration = '/\\bfunction\\s+' . $name . '\\s*\\(|\\b(?:const|let|var)\\s+' . $name . '\\s*=\\s*(?:async\\s+)?(?:function\\b|\\([^)]*\\)\\s*=>|[A-Za-z_$][\\w$]*\\s*=>)/';

        $found = [];
        foreach ($lines as $index => $line) {
            if (preg_match($declaration, $line) === 1) {
                $found[] = $index;
            }
        }
        // Two declarations of the name are two scopes; which one the timer
        // reaches is not read from lines, so neither is reported.
        if (count($found) !== 1) {
            return null;
        }

        return self::fetchInBody($lines, $found[0]);
    }

    /**
     * The request inside the declaration on $from: an expression arrow
     * (`const load = () => fetch(...)`) up to the end of its statement, any
     * other body up to its closing brace. Braces are counted in code only:
     * string literals and comments are dropped from each line first, so a
     * `'}'` in a message does not end the body. A string or comment that
     * spans lines is not followed; the cap bounds what that can stretch.
     *
     * @param list<string> $lines
     */
    private static function fetchInBody(array $lines, int $from): ?int
    {
        $expressionArrow = preg_match('/=>\\s*(?!\\{)\\S/', self::code($lines[$from])) === 1;
        $depth = 0;
        $opened = false;
        $last = min(count($lines) - 1, $from + self::CALLBACK_BODY_LINES);
        for ($i = $from; $i <= $last; $i++) {
            $code = self::code($lines[$i]);
            if (preg_match('/\\bfetch\\s*\\(|\\bXMLHttpRequest\\b/', $code) === 1) {
                return $i + 1;
            }
            if ($expressionArrow) {
                if ($depth <= 0 && str_ends_with(rtrim($code), ';')) {
                    return null;
                }
                $depth += substr_count($code, '(') - substr_count($code, ')');
                continue;
            }
            $depth += substr_count($code, '{') - substr_count($code, '}');
            $opened = $opened || str_contains($code, '{');
            if ($opened && $depth <= 0) {
                return null;
            }
        }

        return null;
    }

    /** One line without its string literals and comments. */
    private static function code(string $line): string
    {
        $line = preg_replace('/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|`(?:\\\\.|[^`\\\\])*`|\/\*.*?\*\//', '""', $line) ?? $line;

        return preg_replace('/\/\/.*$/', '', $line) ?? $line;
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
