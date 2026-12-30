<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * The pages a changed template or stylesheet shows on, one target each.
 *
 * On 2026-11-07 every test passed on a page a person called awful: a base
 * layout linked no skin, and a token that existed nowhere put light text on
 * white in dark mode. No check opened the page. `bin/semitexa ai:verify` asks
 * for this list (`--list-pages`), opens each page in light and dark in the
 * e2e-runner, and files what it saw where {@see PageCheckResult} reads it.
 *
 * Which pages: public GET routes with no parameter, and those with one at the addresses the project
 * names for them ({@see NamedPages}). First the pages whose
 * templates are known to show the file ({@see PageUsers}): those that render a
 * changed template, or use a package that has no route. When none is known, a
 * file of a local module picks that module's pages, a package's file that
 * package's pages; only one whose package has no page of its own (the theme, a
 * layout) and a project file outside a module pick the project's pages. A file only a dev surface shows
 * (the graph viewer's stylesheet) picks no page: {@see DevSurfaceAssets}. Capped: a browser is the dearest check there is, so not at
 * minimal scope either. The pages the project names are counted by themselves: they take no other page's place.
 *
 * Pages behind a sign-in need an account (CMS_E2E_EMAIL, CMS_E2E_PASSWORD). Without one those a changed template shows on
 * are opened as a guest, up to {@see GUEST_LIMIT}: what a guest is given there is judged, and the change is said to be unseen.
 *
 * What the check does not open is said in its report ({@see unopened()}): a page with a parameter that renders a
 * changed template and has no named address, a named address no page answers at, and a page whose address the router
 * gives to another route, or to none, on the host it is opened on.
 */
final class PageCheckTargets
{
    public const LIMIT = 8;
    public const GUEST_LIMIT = 3;

    /**
     * @param list<ChangedFile> $changedFiles
     * @param list<array{path: string, module: string, file?: string, template?: string, slots?: list<string>, sources?: list<string>, named?: bool, hidden?: string, guest?: bool, problem?: string, blocks?: bool}> $routes the pages, as {@see PageRoutes::of()} lists them
     * @param PageUsers|null $users what the templates say about which pages to open: a choice, never proof that one showed the file
     *
     * @return list<VerificationTarget>
     */
    public static function of(array $changedFiles, string $effectiveScope, array $routes, ?PageUsers $users = null): array
    {
        if ($effectiveScope === VerificationPlan::SCOPE_MINIMAL) {
            return [];
        }

        // Opened as a guest, one of these shows nothing of the change: it stands for no other page and is no fallback.
        $guests = array_values(array_filter($routes, static fn (array $route): bool => $route['guest'] ?? false));
        $routes = array_values(array_filter($routes, static fn (array $route): bool => !($route['guest'] ?? false)));

        // A page is a path on a host: two tenants' '/' are two pages, each with its own route,
        // module and declaring file, never one target that stands for both (review, dev#392).
        /** @var array<string, list<string>> $pages "host<TAB>path" => the files that put it here */
        $pages = [];
        /** @var array<string, array{path: string, host: string, declared_in: string}> $pageOf the page each key stands for */
        $pageOf = [];
        /** @var array<string, true> $first the pages the templates chose, not a fallback */
        $first = [];
        /** @var array<string, bool> $named the pages at an address the project named => whether the check knows that page without it too */
        $named = [];
        /** @var array<string, array{path: string, host: string, why: string, files: list<string>}> $hidden the pages the router shows nobody */
        $hidden = [];
        /** @var list<string> $shown the changed files a page may show */
        $shown = [];
        /** @var array<string, list<string>> $devSurfaces surface => the files it alone shows */
        $devSurfaces = [];
        foreach ($changedFiles as $file) {
            if ($file->status === ChangedFile::STATUS_DELETED || !in_array($file->kind, [ChangedFile::KIND_TEMPLATE, ChangedFile::KIND_STYLESHEET], true)) {
                continue;
            }
            $surface = DevSurfaceAssets::surfaceOf($file->path);
            if ($surface !== null) {
                $devSurfaces[$surface][] = $file->path;
                continue;
            }
            $shown[] = $file->path;
            [$chosenRoutes, $chosen] = self::pagesOf($file->path, $routes, $users);
            foreach ($chosenRoutes as $route) {
                $host = PageHosts::forModule($route['module']) ?? '';
                $key = "{$host}\t{$route['path']}";
                if (isset($route['hidden'])) {
                    $why = $route['hidden'];
                    $hidden["{$key}\t{$why}"] ??= ['path' => $route['path'], 'host' => $host, 'why' => $why, 'files' => []];
                    $hidden["{$key}\t{$why}"]['files'][] = $file->path;
                    continue;
                }
                $pages[$key][] = $file->path;
                $pageOf[$key] ??= ['path' => $route['path'], 'host' => $host, 'declared_in' => $route['file'] ?? ''];
                $first += $chosen ? [$key => true] : [];
                $named += ($route['named'] ?? false) ? [$key => $route['known'] ?? false] : [];
            }
        }

        $targets = [];
        // The pages the templates chose before any file's fallback pages: eight of those must not push the exact page out.
        $ordered = array_intersect_key($pages, $first) + $pages;
        $asked = array_slice(array_intersect_key($ordered, $named), 0, self::LIMIT, true);
        // One left out of the named ones is still a page like any other, when it would be one with no name.
        $left = array_diff_key($ordered, $asked, array_filter($named, static fn (bool $known): bool => !$known));
        $opened = $asked + array_slice($left, 0, self::LIMIT, true);
        foreach ($opened as $key => $files) {
            ['path' => $path, 'host' => $host, 'declared_in' => $declared] = $pageOf[$key];
            $targets[] = new VerificationTarget(
                type: VerificationTarget::TYPE_PAGE,
                id: $host === '' ? "page:{$path}" : "page:{$host}{$path}",
                reason: 'a changed template or stylesheet shows here — opened in light and dark in the e2e-runner, against the running app',
                triggeredBy: array_values(array_unique($files)),
                // Opened on the host of the tenant that serves its module (idea-verify-page-check-needs-tenant-origin).
                commandInput: ['path' => $path, 'declared_in' => $declared] + ($host !== '' ? ['host' => $host] : []) + (isset($asked[$key]) ? ['named' => true] : []),
            );
        }
        foreach (array_diff_key(array_intersect_key($ordered, $named), $opened) as $key => $files) {
            $targets[] = self::unopenedTarget($pageOf[$key]['path'], $pageOf[$key]['host'], NamedPages::SETTING . ' names it, and one run opens the first ' . self::LIMIT . ' of the named pages a change shows on', $files, false);
        }
        foreach (array_slice($hidden, 0, self::LIMIT) as ['path' => $path, 'host' => $host, 'why' => $why, 'files' => $files]) {
            $targets[] = self::hiddenTarget($path, $host, $why, $files);
        }
        $settingChanged = in_array('composer.json', array_map(static fn (ChangedFile $file): string => $file->path, $changedFiles), true);

        return [...$targets, ...self::asGuest($shown, $guests, $routes, $users), ...self::unopened($shown, $routes, $users, $settingChanged), ...DevSurfaceAssets::targets($devSurfaces)];
    }

    /**
     * The pages behind a sign-in whose templates hold a changed one, when the check has no account to see them with: each is
     * opened as a guest ({@see GuestAnswer}). One the project names says by itself that it needs an account.
     *
     * @param list<string> $shown the changed templates and stylesheets
     * @param list<array{path: string, module: string, file?: string, guest?: bool}> $guests
     * @param list<array{path: string, module: string, problem?: string}> $routes the others
     * @return list<VerificationTarget>
     */
    private static function asGuest(array $shown, array $guests, array $routes, ?PageUsers $users): array
    {
        $said = array_column(array_filter($routes, static fn (array $route): bool => isset($route['problem'])), 'path');
        $asked = [];
        foreach ($guests !== [] ? $shown : [] as $file) {
            foreach ($users?->renderingRoutes($file) ?? [] as $route) {
                if (!in_array($route, $guests, true) || in_array($route['path'], $said, true)) {
                    continue;
                }
                $host = PageHosts::forModule($route['module']) ?? '';
                $asked["{$host}\t{$route['path']}"] ??= ['path' => $route['path'], 'host' => $host, 'declared_in' => $route['file'] ?? '', 'files' => []];
                $asked["{$host}\t{$route['path']}"]['files'][] = $file;
            }
        }
        // A site has one gate, and its pages are met there alike: the shortest paths stand for the rest.
        uasort($asked, static fn (array $a, array $b): int => [substr_count($a['path'], '/'), $a['path']] <=> [substr_count($b['path'], '/'), $b['path']]);

        return array_values(array_map(static fn (array $page): VerificationTarget => new VerificationTarget(
            type: VerificationTarget::TYPE_PAGE,
            id: "page:{$page['host']}{$page['path']}",
            reason: 'a changed template shows here, behind a sign-in the check has no account for — opened as a guest in light and dark: it has to ask them to sign in',
            triggeredBy: $page['files'],
            commandInput: ['path' => $page['path'], 'declared_in' => $page['declared_in'], 'guest' => true] + ($page['host'] !== '' ? ['host' => $page['host']] : []),
        ), array_slice($asked, 0, self::GUEST_LIMIT)));
    }

    /** Whether the browser is sent there; the other page targets only say why it is not. */
    public static function isOpened(VerificationTarget $target): bool
    {
        return $target->type === VerificationTarget::TYPE_PAGE && !isset($target->commandInput['unopened']);
    }

    /**
     * The pages a person would expect opened and that are not. A named address no page answers at leaves the run
     * incomplete until it is put right: whoever named it believes the page is checked. One that needs a record and has
     * no address named is said and blocks nobody, as before it could be named.
     *
     * @param list<string> $shown the changed templates and stylesheets
     * @param list<array{path: string, module: string, file?: string, template?: string, slots?: list<string>, sources?: list<string>, named?: bool, hidden?: string, guest?: bool, problem?: string, blocks?: bool}> $routes
     * @param bool $settingChanged composer.json is among the changed files: what it names is told at once
     * @return list<VerificationTarget>
     */
    private static function unopened(array $shown, array $routes, ?PageUsers $users, bool $settingChanged): array
    {
        $targets = [];
        foreach ($shown !== [] || $settingChanged ? $routes : [] as $route) {
            if (isset($route['problem'])) {
                $targets[] = self::unopenedTarget($route['path'], PageHosts::forModule($route['module']) ?? '', NamedPages::SETTING . " names it, and {$route['problem']}", $shown !== [] ? $shown : ['composer.json'], $route['blocks'] ?? true);
            }
        }
        $needing = [];
        foreach ($shown as $file) {
            $rendering = $users?->renderingRoutes($file) ?? [];
            $declaredIn = array_column(array_filter($rendering, static fn (array $r): bool => !str_contains($r['path'], '{')), 'file');
            foreach ($rendering as $route) {
                if (str_contains($route['path'], '{') && self::isPage(strtr($route['path'], '{}', '  ')) && !in_array($route['file'] ?? '', $declaredIn, true)) {
                    // Two tenants may have a page each at one address.
                    $needing[(PageHosts::forModule($route['module']) ?? '') . "\t" . $route['path'] . "\t" . ($route['hidden'] ?? '')][] = $file;
                }
            }
        }
        foreach (array_slice($needing, 0, self::LIMIT, true) as $page => $files) {
            [$host, $path, $hidden] = explode("\t", $page, 3);
            $targets[] = $hidden !== '' ? self::hiddenTarget($path, $host, $hidden, $files) : self::unopenedTarget($path, $host, 'it renders ' . implode(', ', array_map('basename', $files)) . ', and its address needs a record. Name one that exists here in ' . NamedPages::SETTING, $files, false);
        }

        return $targets;
    }

    /** @param list<string> $files */
    private static function hiddenTarget(string $path, string $host, string $why, array $files): VerificationTarget
    {
        return self::unopenedTarget($path, $host, 'it would show ' . implode(', ', array_map('basename', $files)) . ", but {$why}", $files, false);
    }

    /** @param list<string> $files */
    private static function unopenedTarget(string $path, string $host, string $why, array $files, bool $blocks): VerificationTarget
    {
        return new VerificationTarget(
            type: VerificationTarget::TYPE_PAGE,
            id: "page:{$host}{$path}",
            reason: 'a page that would show the change, or that the project names, and that cannot be opened',
            triggeredBy: $files,
            commandInput: ['path' => $path, 'unopened' => $path . ($host === '' ? '' : " on {$host}") . " was NOT opened: {$why}", 'blocks' => $blocks],
        );
    }

    /**
     * @param list<array{path: string, module: string, file?: string, template?: string, slots?: list<string>, sources?: list<string>, named?: bool, hidden?: string, guest?: bool, problem?: string, blocks?: bool}> $routes
     *
     * @return array{list<array{path: string, module: string, file?: string, named?: bool, known?: bool, hidden?: string}>, bool} the routes to open, and whether the
     *         templates chose them (a choice of what to open, never proof of what rendered)
     */
    private static function pagesOf(string $file, array $routes, ?PageUsers $users): array
    {
        $usable = array_values(array_filter($routes, static fn (array $r): bool => !isset($r['problem']) && self::isPage($r['path'])));
        $of = static fn (?string $module): array => $module === null ? [] : array_values(array_filter($usable, static fn (array $r): bool => $r['module'] === $module));
        $package = preg_match('#^(?:packages/semitexa-|vendor/semitexa/)([^/]+)/#', $file, $p) === 1 ? 'semitexa-' . $p[1] : null;
        $module = preg_match('#^src/modules/([^/]+)/#', $file, $m) === 1 ? $m[1] : null;
        // Its own pages first: six other modules' pages passing said nothing about a demo template (review dev#216).
        $own = $of($module ?? $package);
        // The pages whose templates hold the changed one, or use its package when that has no route:
        // a package's eight shortest paths were its blog, which answers from another site.
        // PageUsers names the routes themselves, so of two tenants' routes on one path only the
        // one whose chain matched is opened (review, dev#392).
        $in = static fn (array $matched): array => array_values(array_filter($usable, static fn (array $r): bool => in_array($r, $matched, true)));
        $rendering = $users !== null ? $in($users->renderingRoutes($file)) : [];
        $using = $rendering !== [] || $users === null ? [] : $in($users->builtOnRoutes($file));
        $chosen = $rendering !== [] ? $rendering : self::given($using);
        $mine = $chosen !== [] ? $chosen : self::given($own);
        if ($mine === [] && $module === null) {
            $mine = self::given(array_values(array_filter($usable, static fn (array $r): bool => !str_starts_with($r['module'], 'semitexa-'))));
        }
        if ($rendering === []) {
            // A page nobody gets is told of, and stands for none that somebody does.
            array_push($mine, ...array_filter([...$own, ...$using], static fn (array $r): bool => isset($r['hidden'])));
        }
        // One route per path and module; the shortest paths first: a section's front page shows more of its layout than a leaf.
        $unique = [];
        foreach ($mine as $r) {
            $key = $r['module'] . "\t" . $r['path'];
            // '/about', named too, is the named one, and known without its name: the routes are listed before the names.
            $unique[$key] = ($r['named'] ?? false) ? ['known' => isset($unique[$key])] + $r : $unique[$key] ?? $r;
        }
        $mine = array_values($unique);
        usort($mine, static fn (array $a, array $b): int => [substr_count($a['path'], '/'), strlen($a['path']), $a['path'], $a['module']] <=> [substr_count($b['path'], '/'), strlen($b['path']), $b['path'], $b['module']]);

        return [$mine, $chosen !== []];
    }

    /**
     * Those that a visitor gets at their address.
     *
     * @param list<array{path: string, module: string, file?: string, template?: string, slots?: list<string>, sources?: list<string>, named?: bool, hidden?: string, problem?: string, blocks?: bool}> $routes
     * @return list<array{path: string, module: string, file?: string, template?: string, slots?: list<string>, sources?: list<string>, named?: bool, hidden?: string, problem?: string, blocks?: bool}>
     */
    private static function given(array $routes): array
    {
        return array_values(array_filter($routes, static fn (array $r): bool => !isset($r['hidden'])));
    }

    /** A page a browser can open as it is: no parameter, not a dev surface, not an API. */
    public static function isPage(string $path): bool
    {
        return $path !== '' && !str_contains($path, '{') && preg_match('#^/(?:__|api(?:/|$))#', $path) !== 1;
    }
}
