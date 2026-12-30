<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * Whether a page loaded the stylesheets a change is in: {@see PageCheckResult} credits a page with a
 * changed stylesheet only then. What the browser loaded is the `stylesheets` of each mode, as hrefs.
 */
final readonly class PageStylesheets
{
    /** @param (\Closure(string): (string|false))|null $read how an asset manifest is read; tests give one that fails */
    public function __construct(
        private string $projectRoot,
        private ?\Closure $read = null,
    ) {}

    /**
     * What the browser filed, keeping only the stylesheets this workspace's app served: those from
     * the host the page was opened on or the base URL's. One from any other host (a CDN, another
     * site) at the same path is another file, and earned the credit of the changed one, which
     * could excuse an off-site page (tk-page-check-stylesheet-credit-by-origin). By host name:
     * the spec writes absolute hrefs, and an href with no host is the page's own.
     */
    public static function own(mixed $seen): mixed
    {
        if (!is_array($seen) || !is_array($seen['modes'] ?? null)) {
            return $seen;
        }
        $origin = $seen['origin'] ?? null;
        $own = array_filter([
            is_string($origin) ? strtolower((string) parse_url($origin, PHP_URL_HOST)) : '',
            is_string($seen['host'] ?? null) ? strtolower($seen['host']) : '',
        ], static fn (string $host): bool => $host !== '');
        foreach ($seen['modes'] as $mode => $view) {
            if (!is_array($view) || !is_array($view['stylesheets'] ?? null)) {
                continue;
            }
            $view['stylesheets'] = array_values(array_filter($view['stylesheets'], static function (mixed $href) use ($own): bool {
                $host = is_string($href) ? parse_url($href, PHP_URL_HOST) : null;

                return $host === null || in_array(strtolower((string) $host), $own, true);
            }));
            $seen['modes'][$mode] = $view;
        }

        return $seen;
    }

    /**
     * Whether a changed stylesheet is not loaded in one of the modes.
     *
     * @param list<string> $triggers
     * @param array<mixed> $modes
     */
    public function unloadedIn(array $triggers, array $modes): bool
    {
        foreach (PageCheckResult::MODES as $mode) {
            $view = $modes[$mode] ?? null;
            if ($this->anyUnloaded($triggers, is_array($view) ? $view['stylesheets'] ?? null : null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a changed stylesheet among the triggers is not loaded by the page: each one on
     * its own, unlike unloaded(), which counts a page as showing the change when any of them
     * loads. A redirect is skipped only when its landing shows all of them (review, dev#263).
     *
     * @param list<string> $triggers
     */
    public function anyUnloaded(array $triggers, mixed $loaded): bool
    {
        foreach ($triggers as $file) {
            if (str_ends_with($file, '.css') && !$this->loads($file, $loaded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What unloaded() names in either mode.
     *
     * @param list<string> $triggers
     * @param array<mixed> $modes
     * @return list<string> their file names
     */
    public function missing(array $triggers, array $modes): array
    {
        $names = [];
        foreach (PageCheckResult::MODES as $mode) {
            $view = $modes[$mode] ?? null;
            array_push($names, ...$this->unloaded($triggers, is_array($view) ? $view['stylesheets'] ?? null : null));
        }

        return array_values(array_unique($names));
    }

    /**
     * The changed stylesheets the page did not load, when stylesheets are all that changed.
     * A template change cannot be told from the page, so it is never reported here.
     *
     * @param list<string> $triggers
     * @return list<string> their file names
     */
    private function unloaded(array $triggers, mixed $loaded): array
    {
        if ($triggers === [] || !is_array($loaded)) {
            return [];
        }
        $missing = [];
        foreach ($triggers as $file) {
            if (!str_ends_with($file, '.css')) {
                return [];
            }
            if (!$this->loads($file, $loaded)) {
                $missing[] = basename($file);
            }
        }

        // Any changed stylesheet the page loads makes it a page that can show the change.
        return count($missing) === count($triggers) ? $missing : [];
    }

    /**
     * Whether one of the hrefs a page loaded is the changed stylesheet. The one test of that,
     * wherever a stylesheet is judged loaded: its served path, whatever the `?v=` query.
     */
    private function loads(string $file, mixed $loaded): bool
    {
        $served = $this->servedAs($file);
        foreach (is_array($loaded) ? $loaded : [] as $href) {
            if ($served !== null && is_string($href) && str_ends_with((string) parse_url($href, PHP_URL_PATH), $served)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a changed stylesheet's served URL path ends with. With an asset manifest beside it
     * (Static/assets.json), the asset module and the path: /assets/showcase-kit/css/nav.css.
     * The path alone let another module's /assets/other-kit/css/nav.css stand for it, and so
     * excuse a page for a file that never loaded (review, dev#312). The module is the
     * manifest's, not the package's name (semitexa-theme serves layouts.css as theme-base).
     * A skin is served outside its module, at /assets/skins/…, and is told by its own name. Without a manifest only the
     * path under Static/ is known, and that is compared. Null when the manifest is there and
     * names no module: the file cannot be identified, so nothing counts as it. A manifest that is
     * there and cannot be read or parsed throws: a gate does not go on past a file it could not read.
     */
    private function servedAs(string $file): ?string
    {
        if (preg_match('#/(skins/.+)$#', $file, $m) === 1) {
            return '/' . $m[1];
        }
        if (preg_match('#^(.*/(?:Static|static))/(.+)$#', $file, $m) !== 1) {
            return '/' . basename($file);
        }
        $manifest = $this->projectRoot . '/' . $m[1] . '/assets.json';
        if (!is_file($manifest)) {
            return '/' . $m[2];
        }
        // There and not readable, or not JSON: the check fails saying so. Read as empty it reported
        // "does not load nav.css", a reason that was not the page's (review, dev#312).
        $raw = $this->read !== null ? ($this->read)($manifest) : @file_get_contents($manifest);
        $assets = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($assets)) {
            throw new \RuntimeException("The page check could not read the asset manifest {$manifest}: it cannot tell whether a page loaded " . basename($file));
        }

        return is_string($assets['module'] ?? null) && $assets['module'] !== '' ? "/assets/{$assets['module']}/{$m[2]}" : null;
    }
}
