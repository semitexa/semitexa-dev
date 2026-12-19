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
    /** The tenant host for a route of this module, or null to open it on the base URL. */
    public static function forModule(string $module): ?string
    {
        // Two tenants serving one module both answer; the first by id is enough to open it.
        foreach (TenantModuleScopeResolver::scopesForModule($module) as $tenant) {
            $domain = getenv('TENANT_' . strtoupper($tenant) . '_DOMAIN');
            $domain = is_string($domain) ? strtolower(trim($domain)) : '';
            // Only a plain host name: it becomes a browser launch argument. A last label of digits
            // (tenant.123) reads as an IPv4 address, so a URL cannot carry it (review, dev#392).
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $domain) === 1
                && preg_match('/(?:\A|\.)\d+\z/', $domain) !== 1) {
                return $domain;
            }
        }

        return null;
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
