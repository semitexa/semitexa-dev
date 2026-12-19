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
        // Two tenants serving one module both answer; the first usable one by id is enough.
        foreach (TenantModuleScopeResolver::scopesForModule($module) as $tenant) {
            $domain = getenv('TENANT_' . strtoupper($tenant) . '_DOMAIN');
            $domain = is_string($domain) ? strtolower(trim($domain)) : '';
            if ($domain === '') {
                continue;
            }
            if (self::usable($domain)) {
                return $domain;
            }
            $unusable ??= (string) preg_replace('/[^a-z0-9.-]/', '?', $domain);
        }

        return $unusable;
    }

    /**
     * Whether the page check can open a page on this host: a plain host name only (it becomes a
     * browser launch argument), and not one whose last label is a number, decimal or hex
     * (tenant.123, tenant.0x1f): a URL reads that as an IPv4 address and cannot carry it.
     */
    public static function usable(string $host): bool
    {
        return preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $host) === 1
            && preg_match('/(?:\A|\.)(?:\d+|0x[0-9a-f]*)\z/', $host) !== 1;
    }

    /** One line of ai:verify --list-pages: the path, and a tab and the host when it has one. */
    public static function line(VerificationTarget $target): string
    {
        $path = $target->commandInput['path'] ?? '';
        $host = $target->commandInput['host'] ?? '';
        $path = is_string($path) ? $path : '';
        $host = is_string($host) ? $host : '';

        return $host === '' ? $path : "{$path}\t{$host}";
    }
}
