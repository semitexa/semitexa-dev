<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

use Semitexa\Core\Attribute\RouteExposure;
use Semitexa\Core\Http\RoutePathPattern;

/**
 * The addresses a project names for the page check, because they need a record: an editor opened with ?ref=…, an
 * article at /news/{slug}. Only the project knows which records it has, so it says so in its composer.json:
 *
 *     "extra": {"semitexa": {"verify": {"pages": ["/os/app/cms?ref=pages:home", "/news/first"]}}}
 *
 * Each is opened as any page of its route is, when a changed template or stylesheet chooses that route
 * (tk-verify-opens-a-page-with-its-record).
 */
final class NamedPages
{
    public const SETTING = 'composer.json, extra.semitexa.verify.pages';

    /**
     * @return list<string> as written; what is no text is given as its JSON, which {@see malformed()} refuses
     * @throws \RuntimeException when the file is there and says nothing that can be read: a run without its pages would pass
     */
    public static function of(string $projectRoot): array
    {
        $file = $projectRoot . '/composer.json';
        if (!file_exists($file) && !is_link($file)) { // a link to what cannot be reached is there and says nothing
            return [];
        }
        $read = json_decode((string) @file_get_contents($file), true);
        if (!is_array($read)) {
            throw new \RuntimeException("{$file} cannot be read as JSON, so the pages it names for the check are not known. Put it right and run ai:verify again.");
        }
        foreach (['extra', 'semitexa', 'verify', 'pages'] as $key) {
            $read = is_array($read) ? $read[$key] ?? null : null;
        }
        if ($read === null) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (mixed $page): string => is_string($page) ? $page : (string) json_encode($page, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            is_array($read) ? array_values($read) : [$read],
        )));
    }

    /** Why it is no address of this site a browser can be sent to, null when it is one. */
    public static function malformed(string $address): ?string
    {
        // A browser takes "." and ".." out of a path before it asks: another route would answer than the one looked at here.
        if (preg_match('~/(?:\.|%2e){1,2}(?:/|\z)~i', self::pathOf($address)) === 1) {
            return 'a browser shortens a path with "." or ".." in it: write the one it comes to';
        }

        // One line of --list-pages each, with a tab before its host: no white space. A fragment never reaches the server.
        return preg_match('~\A/(?![/\\\\])[^\s\x00-\x1F\x7F{}#\\\\]*\z~u', $address) === 1
            ? null
            : 'it has to be a path of this site, with its query when it needs one: "/news/first", "/editor?ref=1"';
    }

    /** The path the router is asked for. */
    public static function pathOf(string $address): string
    {
        return explode('?', $address, 2)[0];
    }

    /**
     * The GET routes that answer at the path, in the router's order: one declared for this very path, then those with a
     * parameter. A route reached only by name (HUG) answers at none.
     *
     * @param list<array<string, mixed>> $routes as route discovery gives them
     * @return list<array<string, mixed>>
     */
    public static function answering(string $path, array $routes): array
    {
        $exact = [];
        $matched = [];
        foreach ($routes as $route) {
            $declared = $route['path'] ?? null;
            if (!is_string($declared) || !in_array('GET', (array) ($route['methods'] ?? [$route['method'] ?? 'GET']), true) || ($route['exposure'] ?? null) === RouteExposure::Hug->value) {
                continue;
            }
            if ($declared === $path) {
                $exact[] = $route;
            } elseif (str_contains($declared, '{') && preg_match(RoutePathPattern::compile($declared, is_array($route['requirements'] ?? null) ? $route['requirements'] : [])['regex'], $path) === 1) {
                $matched[] = $route;
            }
        }

        return [...$exact, ...$matched];
    }
}
