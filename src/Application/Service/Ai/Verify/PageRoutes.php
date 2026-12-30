<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Attribute\RouteExposure;
use Semitexa\Core\Attribute\TransportType;
use Semitexa\Core\Auth\PayloadAccessType;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Support\TenantModuleScopeResolver;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\OrganizationLayer;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Ssr\Application\Service\Layout\LayoutSlotRegistry;

/**
 * The routes a browser can open as they are, for {@see PageCheckTargets}:
 * GET, public (protected too when the check has an account), no parameter in the path, producing HTML when they say what they
 * produce, and not one whose last segment names an action: a GET that logs out,
 * starts a sign-in or submits does it on every check, twice (review dev#216). A sign-in path whose resource has a
 * template shows a form and does nothing: it is a page, and the only one a changed sign-in template shows on
 * (tk-verify-never-opens-a-changed-sign-in-page). Each named by the module it belongs
 * to, as routes:list names it ("semitexa-demo" for a package, the module's own
 * name for one under src/modules).
 *
 * A protected page is listed when the check has no account too, marked `guest`: {@see GuestAnswer}.
 *
 * A page with a parameter is listed with it, for {@see PageCheckTargets} to say that it was not opened, and once more at
 * each address the project names for it ({@see NamedPages}). A named address no page answers at is listed with the reason.
 */
final class PageRoutes
{
    private const ACTIONS = '#/(?:log-?out|sign-?out|start|callback|submit|delete|remove|unsubscribe|confirm|verify|reset|export|download)$#i';
    private const SIGN_IN = '#/(?:log-?in|sign-?in)$#i';

    /**
     * @param list<string> $named the addresses the project names, {@see NamedPages::of()}
     * @return list<array{path: string, module: string, file: string, template: string, slots: list<string>, sources: list<string>, named?: true, hidden?: string, guest?: true, problem?: string, blocks?: bool}>
     */
    public static function of(?AttributeDiscovery $discovery, ?ModuleRegistry $modules, bool $signedIn = false, array $named = []): array
    {
        if ($discovery === null) {
            return [];
        }

        $routes = [];
        // Enriched: with the response class and the handlers, whose files sourcesOf() reads.
        $all = $discovery->getEnrichedRoutes();
        foreach ($all as $route) {
            $path = is_string($route['path'] ?? null) ? $route['path'] : '';
            if (self::isPage(['path' => (string) preg_replace('/\{[^}]*\}/', '1', $path)] + $route, $signedIn)) {
                $routes[] = self::described($route, $path, $modules) + self::hiddenBy($route, $path, $all, $modules);
            } elseif (self::isOpened($route, true) && self::hiddenBy($route, $path, $all, $modules) === []) {
                // Behind a sign-in, and the check has no account: it can see how a guest is met there.
                $routes[] = self::described($route, $path, $modules) + ['guest' => true];
            }
        }
        foreach ($named as $address) {
            array_push($routes, ...self::namedRoutes($address, $all, $modules, $signedIn));
        }

        return $routes;
    }

    /**
     * What a named address opens, host by host: the route the router takes there, or why it is not opened. That blocks when the address is a page on no host. Behind a sign-in it blocks nobody: without an
     * account a protected page is never opened, named or not.
     *
     * @param list<array<string, mixed>> $all
     * @return non-empty-list<array{path: string, module: string, file: string, template: string, slots: list<string>, sources: list<string>, named?: true, problem?: string, blocks?: bool}>
     */
    private static function namedRoutes(string $address, array $all, ?ModuleRegistry $modules, bool $signedIn): array
    {
        $malformed = NamedPages::malformed($address);
        $path = NamedPages::pathOf($address);
        $answering = [];
        $there = $malformed === null ? NamedPages::answering($path, $all) : [];
        foreach ($there as $route) {
            $host = PageHosts::forModule(self::moduleOf($route, $modules));
            $taken = self::takenOn($host, $there, $route);
            // One taken on the base URL that belongs to the tenant whose host that is, is listed on that host.
            if ($taken !== null && PageHosts::forModule(self::moduleOf($taken, $modules)) === $host) {
                $answering[$host ?? ''] ??= ['path' => $path] + $taken;
            }
        }
        if ($answering === []) {
            return [self::notOpened($address, '', $malformed ?? ($there === [] ? 'no GET route answers there' : self::nobodyOpens($there[0])), true)];
        }
        $somewhere = array_filter($answering, static fn (array $route): bool => self::isOpened($route, true)) !== [];

        return array_map(static fn (array $route): array => match (true) {
            self::isOpened($route, $signedIn) => self::described($route, $address, $modules) + ['named' => true],
            self::isOpened($route, true) => self::notOpened($address, self::moduleOf($route, $modules), 'it is behind a sign-in: set CMS_E2E_EMAIL and CMS_E2E_PASSWORD to an account of this site, and the check signs in', false),
            default => self::notOpened($address, self::moduleOf($route, $modules), 'what answers there is no page the check opens (it streams, gives no HTML, acts when opened, or is for a machine)', !$somewhere),
        }, array_values($answering));
    }

    /**
     * The route the router takes on the host among those that match the address; `$else` where it is not known whose
     * host it is.
     *
     * @param list<array<string, mixed>> $there in the router's order
     * @param array<string, mixed> $else
     * @return array<string, mixed>|null
     */
    private static function takenOn(?string $host, array $there, array $else): ?array
    {
        $tenant = PageHosts::tenantOf($host);
        if ($tenant === null) {
            return $else;
        }
        $context = new DefaultTenantContext();
        if ($tenant !== '') {
            $context->setLayer(new OrganizationLayer(), new OrganizationValue($tenant));
        }

        return TenantModuleScopeResolver::selectRoutesForTenant($there, $context)[0] ?? null;
    }

    /**
     * Why the route's own address does not show it: on its host the router takes another route there, or none.
     *
     * @param array<string, mixed> $route
     * @param list<array<string, mixed>> $all
     * @return array{hidden?: string}
     */
    private static function hiddenBy(array $route, string $path, array $all, ?ModuleRegistry $modules): array
    {
        $there = NamedPages::answering($path, $all);
        if (str_contains($path, '{')) {
            // Another route of this very address is in front of this one only where it takes every value this one takes.
            $there = array_values(array_filter($there, static fn (array $other): bool => array_diff_assoc(self::asksOf($other), self::asksOf($route)) === []));
        }
        $taken = self::takenOn(PageHosts::forModule(self::moduleOf($route, $modules)), $there, $route);
        if ($taken === null) {
            return ['hidden' => self::nobodyOpens($route)];
        }
        $class = is_string($taken['class'] ?? null) ? $taken['class'] : '';

        return $class === ($route['class'] ?? '') ? [] : ['hidden' => 'the router gives that address to ' . ($class !== '' ? $class : 'another route')];
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, string> parameter => what its value has to look like
     */
    private static function asksOf(array $route): array
    {
        $asks = [];
        foreach (is_array($route['requirements'] ?? null) ? $route['requirements'] : [] as $name => $pattern) {
            if (is_string($pattern)) {
                $asks[(string) $name] = $pattern;
            }
        }

        return $asks;
    }

    /** @param array<string, mixed> $route */
    private static function nobodyOpens(array $route): string
    {
        $tenants = array_filter((array) ($route['tenantScopes'] ?? []), 'is_string');

        return $tenants === []
            ? 'its payload is not served on this site (isServedOn())'
            : 'it answers only for ' . implode(', ', $tenants) . ', and no address here is known as theirs: set TENANT_' . strtoupper(array_values($tenants)[0]) . '_DOMAIN';
    }

    /**
     * Whether the check opens it: by what the route says, and by its path, as the plan asks. An API may say nothing of what it gives.
     *
     * @param array<string, mixed> $route at the address's own path
     */
    private static function isOpened(array $route, bool $account): bool
    {
        return self::isPage($route, $account) && is_string($route['path'] ?? null) && PageCheckTargets::isPage($route['path']);
    }

    /** @return array{path: string, module: string, file: string, template: string, slots: list<string>, sources: list<string>, problem: string, blocks: bool} */
    private static function notOpened(string $address, string $module, string $problem, bool $blocks): array
    {
        return ['path' => $address, 'module' => $module, 'file' => '', 'template' => '', 'slots' => [], 'sources' => [], 'problem' => $problem, 'blocks' => $blocks];
    }

    /** @param array<string, mixed> $route */
    private static function moduleOf(array $route, ?ModuleRegistry $modules): string
    {
        return $modules?->getModuleNameForClass(is_string($route['class'] ?? null) ? $route['class'] : '') ?? 'project';
    }

    /**
     * @param array<string, mixed> $route
     * @return array{path: string, module: string, file: string, template: string, slots: list<string>, sources: list<string>}
     */
    private static function described(array $route, string $path, ?ModuleRegistry $modules): array
    {
        $class = is_string($route['class'] ?? null) ? $route['class'] : '';

        return [
            'path' => $path,
            'module' => self::moduleOf($route, $modules),
            // Where the route is declared: a page check tells a server that has
            // not loaded it yet from a route that answers 404 (tk-page-check-stale-route).
            'file' => class_exists($class) ? (string) (new \ReflectionClass($class))->getFileName() : '',
            // What the page renders: a changed template opens the pages that render it,
            // not its package's shortest paths (tk-verify-page-check-off-site-redirect-incomplete).
            'template' => self::templateOf($route['responseClass'] ?? $route['responseWith'] ?? null),
            // And what its slots render: a slot's template is named by the slot, not by the page's
            // template (tk-verify-page-targeting-misses-slot-templates).
            'slots' => self::slotTemplatesOf($route['responseClass'] ?? $route['responseWith'] ?? null),
            // And the PHP that answers it: a handler hands its resource a template by name, which no
            // template and no attribute says (tk-verify-page-plan-misses-the-page-a-demo-template-renders).
            'sources' => self::sourcesOf($route),
        ];
    }

    /** The template the route's resource names in #[AsResource], '' when it names none. */
    public static function templateOf(mixed $resource): string
    {
        if (!is_string($resource) || !class_exists($resource)) {
            return '';
        }
        foreach ((new \ReflectionClass($resource))->getAttributes(AsResource::class) as $attribute) {
            return (string) $attribute->newInstance()->template;
        }

        return '';
    }

    /**
     * The templates of the slots registered under the handle of the route's resource, skeletons
     * included: what `layout_slot()` and `layout_slot_deferred()` render on that page. Read from
     * the slot registry, which discovery fills from #[AsSlotResource] and the layout slots alike.
     * A slot under the global handle or a layout's is on no one page and is left to the fallback.
     *
     * @return list<string>
     */
    public static function slotTemplatesOf(mixed $resource): array
    {
        if (!is_string($resource) || !class_exists($resource)) {
            return [];
        }
        $templates = [];
        foreach ((new \ReflectionClass($resource))->getAttributes(AsResource::class) as $attribute) {
            $handle = (string) $attribute->newInstance()->handle;
            foreach ($handle === '' ? [] : LayoutSlotRegistry::getSlotsForHandle($handle) as $entries) {
                foreach ($entries as $entry) {
                    array_push($templates, $entry['template'], (string) ($entry['skeletonTemplate'] ?? ''));
                }
            }
            break;
        }

        return array_values(array_unique(array_filter($templates, static fn (string $template): bool => $template !== '')));
    }

    /**
     * The files of the route's handlers and of its resource: the PHP that may name a template the
     * page renders (`->withResultPreviewTemplate('@alias/…/x.html.twig')`). {@see PageUsers} reads
     * their string literals. A class that cannot be loaded or has no file gives none.
     *
     * @param array<string, mixed> $route as route discovery gives it
     * @return list<string> absolute paths
     */
    public static function sourcesOf(array $route): array
    {
        $classes = [$route['responseClass'] ?? $route['responseWith'] ?? null];
        foreach (is_array($route['handlers'] ?? null) ? $route['handlers'] : [] as $handler) {
            $classes[] = is_array($handler) ? $handler['class'] ?? null : $handler;
        }
        $files = [];
        foreach ($classes as $class) {
            $file = is_string($class) && $class !== '' && class_exists($class) ? (new \ReflectionClass($class))->getFileName() : false;
            if (is_string($file)) {
                $files[] = $file;
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Whether the page check was given an account of this site: in the app's own environment, or by
     * the caller, which bin/semitexa says without passing the account itself.
     */
    public static function signedIn(): bool
    {
        $set = static fn (string $name): bool => (string) getenv($name) !== '';

        return $set('SEMITEXA_VERIFY_ACCOUNT') || ($set('CMS_E2E_EMAIL') && $set('CMS_E2E_PASSWORD'));
    }

    /**
     * @param array<string, mixed> $route as route discovery gives it
     * @param bool $signedIn the check has an account: a protected page is one it can open
     */
    public static function isPage(array $route, bool $signedIn = false): bool
    {
        $methods = $route['methods'] ?? [$route['method'] ?? 'GET'];
        $access = $route['accessType'] ?? null;
        $access = $access instanceof PayloadAccessType ? $access->value : $access;
        $path = is_string($route['path'] ?? null) ? $route['path'] : '';
        if (!in_array('GET', (array) $methods, true) || !in_array($access, $signedIn ? ['public', 'protected'] : ['public'], true) || $path === '' || str_contains($path, '{') || preg_match(self::ACTIONS, rtrim($path, '/')) === 1) {
            return false;
        }
        if (preg_match(self::SIGN_IN, rtrim($path, '/')) === 1 && self::templateOf($route['responseClass'] ?? $route['responseWith'] ?? null) === '') {
            return false; // it sends the visitor on to where the sign-in is
        }
        // Reached only by name through HUG: no address opens it, whatever path it has.
        if (($route['exposure'] ?? null) === RouteExposure::Hug->value) {
            return false;
        }
        // A route that streams (an SSE feed, a raw stream) answers a live connection, not a document; it says so in its transport.
        $transport = $route['transport'] ?? null;
        if (in_array($transport instanceof TransportType ? $transport->value : $transport, [TransportType::Sse->value, TransportType::Stream->value], true) || self::isCollectionFeed($route['class'] ?? null)) {
            return false;
        }
        $produces = array_filter((array) ($route['produces'] ?? []), 'is_string');

        return $produces === [] || array_filter($produces, static fn (string $type): bool => str_contains($type, 'html')) !== [];
    }

    /**
     * A collection feed answers rows for a grid, not a page, though its route says
     * nothing it produces (a produces list would answer an SSE or browser request
     * 406). Read as HTML, a feed whose source refuses an anonymous visitor answered
     * 403 as a broken page (a consumer's team directory and activity feeds,
     * 2026-11-16). By name: semitexa-dev does not depend on crud. #[AsCrud], whose
     * route is the screen itself, stays a page. A feed says who may read it in its
     * attribute's name since crud#13 (#[AsProtectedFeed], #[AsPublicFeed]), and those
     * are feeds as much as #[AsCollectionFeed] is.
     */
    private const FEED_ATTRIBUTES = [
        'Semitexa\\Crud\\Attribute\\AsCollectionFeed',
        'Semitexa\\Crud\\Attribute\\AsProtectedFeed',
        'Semitexa\\Crud\\Attribute\\AsPublicFeed',
    ];

    private static function isCollectionFeed(mixed $class): bool
    {
        if (!is_string($class) || $class === '' || !class_exists($class)) {
            return false;
        }

        // Matched by name: the attribute class itself need not be loadable.
        $reflection = new \ReflectionClass($class);
        foreach (self::FEED_ATTRIBUTES as $attribute) {
            if ($reflection->getAttributes($attribute) !== []) {
                return true;
            }
        }

        return false;
    }
}
