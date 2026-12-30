<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

use Semitexa\Core\Support\TenantModuleScopeResolver;

/**
 * The host a page is opened on in the page check. A route of a module that a tenant serves
 * (TENANT_<ID>_MODULES) answers only on that tenant's host (TENANT_<ID>_DOMAIN): opened on the
 * bare base URL, '/' was another site's fallback page and /blog a 404 (found in a project with
 * four tenant domains, idea-verify-page-check-needs-tenant-origin). A module no tenant names,
 * or a tenant with no domain, keeps the base URL.
 */
final class PageHosts
{
    /**
     * The tenant host for a route of this module, or null to open it on the base URL. A domain
     * that is set but no URL can carry is still returned, with anything but letters, digits, dots
     * and hyphens as '?': the page is the tenant's, so it is never opened on the base URL instead,
     * and the result gate leaves it incomplete (review, dev#392).
     */
    public static function forModule(string $module): ?string
    {
        $unusable = null;
        $address = null;
        // Two tenants serving one module both answer; the first usable one by id is enough. A host
        // name before an IPv4 literal: the spec opens a literal only when the base URL is on it, so
        // a literal chosen first could leave a module whose other tenant was there unopened
        // (review, dev#395).
        foreach (TenantModuleScopeResolver::scopesForModule($module) as $tenant) {
            $domain = getenv('TENANT_' . strtoupper($tenant) . '_DOMAIN');
            $domain = is_string($domain) ? strtolower(trim($domain)) : '';
            if ($domain === '') {
                continue;
            }
            if (self::ipv4Literal($domain)) {
                // Of two addresses, the one the base URL is on: the spec opens no other
                // (tk-page-check-ip-tenant-matching-base-host).
                $address = $address === null || ($domain === self::baseHost() && $address !== $domain) ? $domain : $address;
                continue;
            }
            if (self::usable($domain)) {
                return $domain;
            }
            $unusable ??= (string) preg_replace('/[^a-z0-9.-]/', '?', $domain);
        }

        return $address ?? $unusable;
    }

    /**
     * Whose host it is, null standing for the base URL's: the tenant with that domain, or the first label under
     * TENANCY_BASE_DOMAIN. '' when it is no tenant's: a name without a dot, or an address. Null when the environment
     * does not say, as where a project keeps the hosts of its tenants in a database.
     */
    public static function tenantOf(?string $host): ?string
    {
        $host ??= self::baseHost();
        $dotted = null;
        foreach ($host === '' ? [] : (getenv() ?: []) as $name => $domains) {
            if (preg_match('/^TENANT_([A-Z0-9_]+?)_(?:PUBLIC_)?DOMAINS?$/', (string) $name, $m) !== 1) {
                continue;
            }
            foreach (explode(',', (string) $domains) as $written) {
                if (self::asCompared($written) !== $host) {
                    continue;
                }
                // As DomainStrategy: of `shop.test` and `shop.test.` the one written plainly has the host.
                if (!str_ends_with(explode(':', trim($written), 2)[0], '.')) {
                    return strtolower($m[1]);
                }
                $dotted ??= strtolower($m[1]);
            }
        }
        if ($dotted !== null) {
            return $dotted;
        }
        $under = self::asCompared((string) getenv('TENANCY_BASE_DOMAIN'));
        if ($under !== '' && str_ends_with($host, '.' . $under)) {
            $tenant = substr($host, 0, -strlen($under) - 1);

            return str_contains($tenant, '.') ? null : $tenant;
        }

        return $host !== '' && ($host === $under || !str_contains($host, '.') || self::ipv4Literal($host)) ? '' : null;
    }

    /** A configured host as the running site compares it: without its port, and without the dot that says it is complete. */
    private static function asCompared(string $host): string
    {
        return rtrim(explode(':', strtolower(trim($host)), 2)[0], '.');
    }

    /**
     * Whether the page check can open a page on this host: a plain host name only (it becomes a
     * browser launch argument), and not one whose last label is a number, decimal or hex
     * (tenant.123, tenant.0x1f): a URL reads that as an IPv4 address and cannot carry it. A
     * canonical IPv4 literal is the exception: it is that address already.
     */
    public static function usable(string $host): bool
    {
        // A canonical IPv4 literal is carried as it is: the spec opens it without a resolver
        // mapping, and only when the base URL is on that same address
        // (tk-page-check-stylesheet-credit-by-origin).
        if (self::ipv4Literal($host)) {
            return true;
        }

        return preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $host) === 1
            && preg_match('/(?:\A|\.)(?:\d+|0x[0-9a-f]*)\z/', $host) !== 1;
    }

    /**
     * The host of the URL the page check opens pages on, read as the spec reads it:
     * PLAYWRIGHT_PUBLIC_URL, then PLAYWRIGHT_BASE_URL, then http://localhost:9502.
     *
     * One form only: http(s)://, a host of letters, digits, dots and hyphens, an optional port,
     * then a path, query or fragment or nothing. A host this reads is the one new URL() reads, so
     * an address here is compared as written, and only a canonical one matches a tenant. Any
     * other form (an address spelled 127.1 or 0x7f.0.0.1, %-encoded, user information, a
     * backslash) is read as no host: the first tenant by id is listed, as before this choice
     * existed, rather than a second parser guessing what the browser makes of it (review, dev#397).
     */
    private static function baseHost(): string
    {
        // Absent only when unset or empty, as JavaScript's || reads it: '0' is a value there (review, dev#397).
        $base = 'http://localhost:9502';
        foreach (['PLAYWRIGHT_PUBLIC_URL', 'PLAYWRIGHT_BASE_URL'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                $base = $value;
                break;
            }
        }
        $base = trim($base);

        // A port past 65535 is no URL to new URL() either (review, dev#397).
        return preg_match('~\Ahttps?://([a-z0-9.-]+)(?::(\d{1,5}))?(?:[/?#][^\\\\]*)?\z~i', $base, $m) === 1 && (int) ($m[2] ?? 0) <= 65535 ? strtolower($m[1]) : '';
    }

    /** Four decimal parts of 0 to 255, none with a leading zero: 127.0.0.1, not 127.1 or 010.0.0.1. */
    public static function ipv4Literal(string $host): bool
    {
        return preg_match('/\A(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\z/', $host) === 1;
    }

    /** One line of ai:verify --list-pages: the path, a tab and the host when it has one, and a tab and "guest" for a page opened as one. */
    public static function line(VerificationTarget $target): string
    {
        $path = $target->commandInput['path'] ?? '';
        $host = $target->commandInput['host'] ?? '';
        $path = is_string($path) ? $path : '';
        $host = is_string($host) ? $host : '';

        return match (true) {
            ($target->commandInput['guest'] ?? false) === true => "{$path}\t{$host}\tguest",
            $host === '' => $path,
            default => "{$path}\t{$host}",
        };
    }
}
