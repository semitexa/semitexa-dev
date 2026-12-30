<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/** What the page check saw of a page's own light or dark mode (resources/page-check, keepMode()). */
final class PageModes
{
    /** Looked at twice in one mode (a site that has no other names it in its HTML): said, so that nobody takes the other for checked. */
    public static function onlyOne(mixed $modes): string
    {
        $shown = self::ofEach($modes, 'shown');

        return $shown['light'] !== null && $shown['light'] === $shown['dark']
            ? ", and showed its {$shown['light']} mode both times"
            : '';
    }

    /** A finding in a mode that the page's script had not chosen: a site that has no such mode says so in its HTML. */
    public static function notChosen(mixed $modes): string
    {
        $chosen = array_filter(self::ofEach($modes, 'chosen'));

        return $chosen === [] ? '' : sprintf(
            ' (in %s its script had chosen %s; a site with that mode alone names it in the page: <html data-skin-mode="%2$s">)',
            implode(' and ', array_keys($chosen)),
            implode(' and ', array_unique($chosen)),
        );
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
