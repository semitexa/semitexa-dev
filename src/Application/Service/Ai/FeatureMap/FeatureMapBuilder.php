<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\FeatureMap;

/**
 * A short map of Semitexa's non-obvious mechanisms, for an agent to grep from.
 *
 * Built from the capability index alone: an entry's `replaces` is what makes it
 * worth a line (the thing a model would hand-roll instead), and its grep
 * anchor is derived from where it is declared, never written by hand. One line
 * per entry, `id — what | grep anchor | instead of`, mechanisms first, cut to a
 * byte budget so the map stays something an agent reads whole.
 */
final class FeatureMapBuilder
{
    public const BUDGET_BYTES = 3072;

    public const HEADER = "# Semitexa feature map (generated: bin/semitexa ai:feature-map)\n"
        . "id — what | grep this | before writing this. Details: bin/semitexa ai:ask mechanisms --id=<id>\n\n";

    /** Packages that are a showcase or a distribution, not something an application calls. */
    private const EXCLUDED_PACKAGES = ['semitexa/demo', 'semitexa/installer', 'semitexa/essential', 'semitexa/ultimate'];

    private const WHAT_MAX = 40;

    private const INSTEAD_MAX = 38;

    /**
     * @param list<array<string, mixed>> $capabilities entries of the capability index
     * @param callable(string): bool $installed whether a declaring class is installed here
     * @return array{text: string, lines: int, omitted: int}
     */
    public static function build(array $capabilities, callable $installed): array
    {
        $rows = [];
        foreach ($capabilities as $capability) {
            $row = self::row($capability, $installed);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a['rank'], $a['id']] <=> [$b['rank'], $b['id']]);

        $text = self::HEADER;
        $lines = 0;
        $omitted = 0;
        foreach ($rows as $row) {
            if ($omitted > 0 || strlen($text) + strlen($row['line']) + 1 > self::BUDGET_BYTES - 48) {
                $omitted++;
                continue;
            }
            $text .= $row['line'] . "\n";
            $lines++;
        }
        if ($omitted > 0) {
            $text .= sprintf("\n%d more: bin/semitexa ai:ask mechanisms\n", $omitted);
        }

        return ['text' => $text, 'lines' => $lines, 'omitted' => $omitted];
    }

    /**
     * @param array<string, mixed> $capability
     * @param callable(string): bool $installed
     * @return array{rank: int, id: string, line: string}|null
     */
    private static function row(array $capability, callable $installed): ?array
    {
        $id = self::text($capability['id'] ?? null);
        $summary = self::text($capability['summary'] ?? null);
        $declaredBy = self::text($capability['declared_by'] ?? null);
        $package = self::text($capability['package'] ?? null);
        $replaces = $capability['replaces'] ?? [];
        $instead = is_array($replaces) ? self::text(reset($replaces)) : '';
        if ($id === '' || $summary === '' || $declaredBy === '' || $instead === ''
            || in_array($package, self::EXCLUDED_PACKAGES, true) || !$installed($declaredBy)) {
            return null;
        }
        $mechanism = ($capability['kind'] ?? null) === 'mechanism';

        return [
            'rank' => $mechanism ? 0 : 1,
            'id' => $id,
            'line' => sprintf('%s — %s | %s | %s', $id, self::clip(self::firstClause($summary), self::WHAT_MAX), self::anchor($declaredBy, $summary, $mechanism), self::clip($instead, self::INSTEAD_MAX)),
        ];
    }

    /**
     * A mechanism is declared by its attribute, so the attribute is what to grep.
     * A package is declared by its Capabilities class: the first attribute its
     * summary names, or else its namespace.
     */
    private static function anchor(string $declaredBy, string $summary, bool $mechanism): string
    {
        $short = substr((string) strrchr('\\' . $declaredBy, '\\'), 1);
        if ($mechanism) {
            return $short;
        }
        if (preg_match('/#\[([A-Z][A-Za-z0-9]*)\]/', $summary, $m) === 1) {
            return $m[1];
        }
        // Without the trailing backslash: `grep Semitexa\\Cache\\` fails on it.
        $namespace = rtrim(substr($declaredBy, 0, max(0, strlen($declaredBy) - strlen($short))), '\\');

        return $namespace !== '' ? $namespace : $declaredBy;
    }

    private static function firstClause(string $summary): string
    {
        $cut = preg_split('/(?<=[a-z0-9)\]])(?:\. |: |; | - | — )/u', $summary, 2);

        return rtrim(is_array($cut) ? (string) $cut[0] : $summary, '.');
    }

    private static function clip(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, ' ,;:') . '…';
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
