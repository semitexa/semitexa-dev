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
     */
    private static function baseHost(): string
    {
        $base = getenv('PLAYWRIGHT_PUBLIC_URL') ?: getenv('PLAYWRIGHT_BASE_URL') ?: 'http://localhost:9502';
        // new URL() strips the spaces around it and writes an address the canonical way (127.1 is
        // 127.0.0.1): compared raw, the base URL's address never matched the tenant's (review, dev#397).
        $host = parse_url(trim((string) $base), PHP_URL_HOST);

        return is_string($host) ? self::canonicalAddress(strtolower($host)) : '';
    }

    /**
     * An IPv4 host as a URL writes it: one to four parts, each decimal, octal (a leading 0) or hex
     * (0x), the last one filling the bytes the others left (WHATWG URL, IPv4 parser). A host whose
     * last part is no number is a name and comes back as it is; so does one no URL accepts.
     */
    private static function canonicalAddress(string $host): string
    {
        $parts = explode('.', $host);
        if (count($parts) > 1 && end($parts) === '') {
            array_pop($parts);
        }
        if ($parts === [] || count($parts) > 4) {
            return $host;
        }
        $numbers = [];
        foreach ($parts as $part) {
            $number = match (true) {
                preg_match('/\A0x[0-9a-f]*\z/', $part) === 1 => (int) hexdec(substr($part, 2) ?: '0'),
                preg_match('/\A0[0-7]+\z/', $part) === 1 => (int) octdec(substr($part, 1)),
                preg_match('/\A\d+\z/', $part) === 1 && strlen($part) <= 10 => (int) $part,
                default => null,
            };
            if ($number === null) {
                return $host;
            }
            $numbers[] = $number;
        }
        $last = array_pop($numbers);
        foreach ($numbers as $number) {
            if ($number > 255) {
                return $host;
            }
        }
        if ($last >= 256 ** (4 - count($numbers))) {
            return $host;
        }
        $address = $last;
        foreach ($numbers as $i => $number) {
            $address += $number * 256 ** (3 - $i);
        }

        return long2ip((int) $address);
    }

    /** Four decimal parts of 0 to 255, none with a leading zero: 127.0.0.1, not 127.1 or 010.0.0.1. */
    public static function ipv4Literal(string $host): bool
    {
        return preg_match('/\A(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\z/', $host) === 1;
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
