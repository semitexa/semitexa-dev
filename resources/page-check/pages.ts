export type Entry = { path: string; host: string; guest?: boolean };

/** One page per line: its path, a tab and the tenant host it answers on when it has one, and a tab and "guest" when it is opened as one. */
export function pagesOf(lines: string, base: string): Entry[] {
    return lines.split('\n')
        .map((line) => { const [path, host, as] = line.split('\t'); return { path: (path ?? '').trim(), host: (host ?? '').trim().toLowerCase(), guest: as?.trim() === 'guest' }; })
        .filter((e) => e.path.startsWith('/'))
        // A path only: //other.example/x would open that site (review, dev#403).
        .filter((e) => new URL(e.path, base).origin === new URL(base).origin)
        // A plain host name only: it goes into a browser launch argument. Any other is not opened at
        // all, never on the base URL instead: the page is the tenant's (review, dev#392).
        .filter((e) => e.host === '' || /^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/.test(e.host))
        // A name the URL cannot carry (tenant.123 reads as an IPv4 address and is ignored) is not opened
        // at all: opened on the base host it would be filed as the tenant's page (review, dev#392).
        .filter((e) => e.host === '' || urlOf(e.path, e.host, base).hostname === e.host)
        // An IPv4 literal needs no resolver mapping and gets none: it is opened only when the base URL
        // is on that same address, so no other server answers for the tenant
        // (tk-page-check-stylesheet-credit-by-origin).
        .filter((e) => !isIpv4(e.host) || e.host === new URL(base).hostname);
}

/**
 * A tenant's page answers only on its host (idea-verify-page-check-needs-tenant-origin): on the bare
 * base URL '/' was another site's fallback and /blog a 404. The browser opens http://<host>:<port>
 * and reaches the base URL's server: the host names resolve there, so cookies and redirects keep it.
 * Only the checked endpoint is mapped: <host>:<the base URL's port>. The same name on another port
 * resolves as it would without the check (review, dev#392).
 */
export function hostRules(entries: Entry[], base: string): string[] {
    const hosts = [...new Set(entries.map((e) => e.host).filter((h) => h !== '' && !isIpv4(h)))];
    if (hosts.length === 0) return [];
    const baseUrl = new URL(base);
    const port = baseUrl.port !== '' ? baseUrl.port : (baseUrl.protocol === 'https:' ? '443' : '80');
    return [`--host-resolver-rules=${hosts.map((h) => `MAP ${h}:${port} ${baseUrl.hostname}`).join(', ')}`];
}

/** A canonical IPv4 literal: PageHosts::ipv4Literal(). */
function isIpv4(host: string): boolean {
    return /^((25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)$/.test(host);
}

/** Where a page is opened: the base URL, on its tenant's host when it has one. */
export function urlOf(path: string, host: string, base: string): URL {
    const url = new URL(path, base);
    if (host !== '') url.hostname = host;
    return url;
}
