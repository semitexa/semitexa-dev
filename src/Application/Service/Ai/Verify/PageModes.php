<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/** What the page check saw of a page's own light or dark mode (resources/page-check, keepMode()). */
final class PageModes
{
    /** Looked at twice in one mode (a site that has no other names it in its HTML): said, so that nobody takes the other for checked. */
    public static function onlyOne(mixed $modes): string
    {
        $only = self::theOnly($modes);

        return $only === null ? '' : ", and showed its {$only} mode both times";
    }

    /**
     * What to know of the modes beside a finding: one that the page's script had not chosen (a site that has no such
     * mode says so in its HTML), or that both openings showed the same one.
     */
    public static function besideFindings(mixed $modes): string
    {
        $chosen = array_filter(self::ofEach($modes, 'chosen'));
        if ($chosen === []) {
            $only = self::theOnly($modes);

            return $only === null ? '' : " (it showed its {$only} mode both times)";
        }
        $said = implode(', and ', array_map(static fn (string $mode, string $other): string => "in {$mode} its script had chosen {$other}", array_keys($chosen), $chosen));

        return count(array_unique($chosen)) > 1 ? " ({$said})" : sprintf(
            ' (in %s its script had chosen %s; a site with that mode alone names it in the page: <html data-skin-mode="%2$s">)',
            implode(' and ', array_keys($chosen)),
            array_values($chosen)[0],
        );
    }

    private static function theOnly(mixed $modes): ?string
    {
        $shown = self::ofEach($modes, 'shown');

        return $shown['light'] === $shown['dark'] ? $shown['light'] : null;
    }

    /** @return array{light: ?string, dark: ?string} */
    private static function ofEach(mixed $modes, string $what): array
    {
        $of = static function (string $mode) use ($modes, $what): ?string {
            $said = is_array($modes) && is_array($modes[$mode] ?? null) ? $modes[$mode][$what] ?? null : null;

            return in_array($said, PageCheckResult::MODES, true) ? $said : null;
        };

        return ['light' => $of('light'), 'dark' => $of('dark')];
    }
}
