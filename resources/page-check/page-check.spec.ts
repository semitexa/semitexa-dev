import { test, expect, type Page, type BrowserContext, type Response } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';
import { createHash } from 'node:crypto';
import { lookup as resolve } from 'node:dns';
import { lookup } from 'node:dns/promises';
import { request as http } from 'node:http';
import { request as https } from 'node:https';
import { mkdirSync, writeFileSync } from 'node:fs';
import { isIP } from 'node:net';
import { join } from 'node:path';

/**
 * Opens each page ai:verify named (PAGE_CHECK_PAGES, one path per line) in
 * light and dark, and files what it saw for PageCheckResult under
 * PAGE_CHECK_OUT/<sha256 of the path>.json. Run by bin/semitexa ai:verify in
 * the e2e-runner, against the app that is already running.
 *
 * axe alone is not enough, measured on 2026-11-07: on a page with no skin it
 * found nothing, so the checks below look for what a person sees and axe does
 * not (a skin never linked, a control with no edge, text against the window).
 * Light alone is not enough either: the invented token failed only in dark.
 */

// Public pages open on the public site when the project declares one apart from the E2E base URL
// (a cabinet on account.example and the site on example): on the base URL '/' was the sign-in page
// and every public page a redirect (tk-page-check-split-host-and-fragments).
const base = process.env.PLAYWRIGHT_PUBLIC_URL || process.env.PLAYWRIGHT_BASE_URL || 'http://localhost:9502';
// One page per line: its path, and a tab and the tenant host it answers on when it has one.
const entries = (process.env.PAGE_CHECK_PAGES ?? '').split('\n')
    .map((line) => { const [path, host] = line.split('\t'); return { path: (path ?? '').trim(), host: (host ?? '').trim().toLowerCase() }; })
    .filter((e) => e.path.startsWith('/'))
    // A path only: //other.example/x would open that site (review, dev#403).
    .filter((e) => new URL(e.path, base).origin === new URL(base).origin)
    // A plain host name only: it goes into a browser launch argument. Any other is not opened at
    // all, never on the base URL instead: the page is the tenant's (review, dev#392).
    .filter((e) => e.host === '' || /^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/.test(e.host))
    // A name the URL cannot carry (tenant.123 reads as an IPv4 address and is ignored) is not opened
    // at all: opened on the base host it would be filed as the tenant's page (review, dev#392).
    .filter((e) => e.host === '' || urlOf(e.path, e.host).hostname === e.host)
    // An IPv4 literal needs no resolver mapping and gets none: it is opened only when the base URL
    // is on that same address, so no other server answers for the tenant
    // (tk-page-check-stylesheet-credit-by-origin).
    .filter((e) => !isIpv4(e.host) || e.host === new URL(base).hostname);
const pages = entries.map((e) => e.path);
const out = process.env.PAGE_CHECK_OUT ?? '';
// A tenant's page answers only on its host (idea-verify-page-check-needs-tenant-origin): on the bare
// base URL '/' was another site's fallback and /blog a 404. The browser opens http://<host>:<port>
// and reaches the base URL's server: the host names resolve there, so cookies and redirects keep it.
// Only the checked endpoint is mapped: <host>:<the base URL's port>. The same name on another port
// resolves as it would without the check (review, dev#392).
const hosts = [...new Set(entries.map((e) => e.host).filter((h) => h !== '' && !isIpv4(h)))];
if (hosts.length > 0) {
    const baseUrl = new URL(base);
    const port = baseUrl.port !== '' ? baseUrl.port : (baseUrl.protocol === 'https:' ? '443' : '80');
    test.use({ launchOptions: { args: [`--host-resolver-rules=${hosts.map((h) => `MAP ${h}:${port} ${baseUrl.hostname}`).join(', ')}`] } });
}
/** A canonical IPv4 literal: PageHosts::ipv4Literal(). */
function isIpv4(host: string): boolean {
    return /^((25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)$/.test(host);
}
/** Where a page is opened: the base URL, on its tenant's host when it has one. */
function urlOf(path: string, host: string): URL {
    const url = new URL(path, base);
    if (host !== '') url.hostname = host;
    return url;
}
const AXE_RULES = ['color-contrast', 'label', 'button-name', 'link-name', 'document-title', 'html-has-lang'];

type View = { status: number; html: boolean; fragment?: boolean; noContent?: boolean; findings: string[]; stylesheets: string[]; landed?: string; firstStatus?: number; signIn?: 'needed' | 'refused' | 'unsafe' | 'done'; error?: string; screenshot?: string };

// A page behind a sign-in is opened as this account: the one the E2E specs use. Without it a change
// that only such a page shows never got a verdict (tk-verify-pages-behind-a-sign-in).
const EMAIL = process.env.CMS_E2E_EMAIL ?? '';
const PASSWORD = process.env.CMS_E2E_PASSWORD ?? '';

/** Without the account in it: a page may put what was typed into its address, console or text. */
function scrub(text: string): string {
    for (const secret of [PASSWORD, EMAIL].filter((s) => s !== '')) {
        for (const form of new Set([secret, JSON.stringify(secret).slice(1, -1), encodeURIComponent(secret), new URLSearchParams([['', secret]]).toString().slice(1)])) text = text.replaceAll(form, '***');
    }
    return text;
}
/** The same for an address; the path that was asked for stays, since the two are compared. */
function scrubUrl(url: string, asked = ''): string {
    const query = url.indexOf('?');
    if ((query === -1 ? url : url.slice(0, query)) !== asked) return scrub(url);
    return query === -1 ? url : url.slice(0, query) + scrub(url.slice(query));
}

/**
 * Whether what is typed there stays unread on the way: https, or plain http to an address of this
 * machine or its containers' network. A tenant's host is the base URL's server too (see `hosts`).
 */
async function privateWay(opened: URL): Promise<boolean> {
    if (opened.protocol === 'https:') return true;
    const found = await lookup(new URL(base).hostname.replace(/^\[|\]$/g, ''), { all: true }).catch(() => []);
    return found.length > 0 && found.every(({ address }) => /^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/.test(address) || address === '::1' || /^f[cd]/i.test(address));
}

/** The form that asks for a password, as the browser would send it, with nothing typed into it. */
async function signInForm(page: Page): Promise<{ to: string; method: string; fields: [string, string][]; email: number; password: number; agent: string } | null> {
    return page.evaluate(() => {
        const asks = Array.from(document.querySelectorAll('form input[type="password"]')) as HTMLInputElement[];
        const form = asks.length === 1 ? asks[0].form : null;
        if (form === null) return null;
        // The button's own formaction and formmethod win over the form's; with no type it submits too.
        const button = form.querySelector<HTMLElement>('button:not([type="button"]):not([type="reset"]), input[type="submit"]');
        // Which entry is which, told by the control and not by its name: two may share one. Disabled or unnamed, it has none.
        const named = Array.from(form.elements).filter((el) => (el as HTMLInputElement).name !== '' && (el === button || !el.matches(':disabled, button, [type="submit"], [type="reset"], [type="button"], [type="image"], [type="file"]'))) as HTMLInputElement[];
        // How many entries a control gives: an unticked box none, a list one per choice.
        const gives = (el: HTMLInputElement): number => el.matches('[type="checkbox"], [type="radio"]') ? Number(el.checked)
            : (el instanceof HTMLSelectElement ? Array.from(el.selectedOptions).filter((o) => !o.matches(':disabled')).length : 1);
        const at = (field: Element | null): number => {
            const same = named.filter((el) => el.name === (field as HTMLInputElement | null)?.name);
            const place = same.indexOf(field as HTMLInputElement);
            if (place === -1) return -1;
            const nth = same.slice(0, place).reduce((sum, el) => sum + gives(el), 0);
            return fields.map(([name], i) => (name === same[place].name ? i : -1)).filter((i) => i !== -1)[nth] ?? -1;
        };
        const fields = Array.from(new FormData(form, button).entries()).filter((e): e is [string, string] => typeof e[1] === 'string');
        return {
            to: new URL(button?.getAttribute('formaction') ?? form.getAttribute('action') ?? '', document.baseURI).href,
            method: (button?.getAttribute('formmethod') ?? form.getAttribute('method') ?? 'get').toLowerCase(),
            fields,
            email: at(form.querySelector('input[type="email"], input[name="email"]')),
            password: at(asks[0]),
            agent: navigator.userAgent,
        };
    });
}

/** Posts the form to the base URL's server, follows no redirect, and answers with its status and the cookies it set. */
async function send(to: URL, headers: Record<string, string>, body: string): Promise<{ status: number; cookies: string[] }> {
    return new Promise((done, failed) => {
        const request = (to.protocol === 'https:' ? https : http)(to, {
            method: 'POST',
            headers: { ...headers, 'content-type': 'application/x-www-form-urlencoded', 'content-length': Buffer.byteLength(body) },
            timeout: 10_000,
            // A tenant's host is the base URL's server, as in the browser (see `hosts`).
            lookup: (_name, options, found) => resolve(new URL(base).hostname.replace(/^\[|\]$/g, ''), options, found),
        }, (response) => { response.resume(); done({ status: response.statusCode ?? 0, cookies: response.headers['set-cookie'] ?? [] }); });
        request.on('timeout', () => request.destroy(new Error('no answer to the sign-in')));
        request.on('error', failed);
        request.end(body);
    });
}

/**
 * When the page asked for sent the visitor to a sign-in form, signs in there. The account is never
 * typed into the page: the form is read, and sent from here, by one POST to the origin the check
 * opened. So no script, popup, socket or redirect of the page can carry it elsewhere, and no picture
 * shows it (review, dev#403). Undefined when the page is no sign-in form; 'unsafe' when the account
 * was not sent because of where it would have gone; else where it was sent.
 */
async function signInWhenAsked(page: Page, opened: URL): Promise<'needed' | 'refused' | 'unsafe' | { sentTo: string } | undefined> {
    const at = new URL(page.url());
    const form = at.origin !== opened.origin || at.pathname === opened.pathname ? null : await signInForm(page);
    if (form === null) return undefined;
    if (EMAIL === '' || PASSWORD === '') return 'needed';
    if (form.method !== 'post' || new URL(form.to).origin !== opened.origin || !await privateWay(opened)) return 'unsafe';
    if (form.email === -1 || form.password === -1) return 'refused';
    const context = page.context();
    form.fields[form.email][1] = EMAIL;
    form.fields[form.password][1] = PASSWORD;
    const cookie = (await context.cookies(form.to)).map((c) => `${c.name}=${c.value}`).join('; ');
    try {
        const answer = await send(new URL(form.to), {
            origin: opened.origin, referer: at.origin + at.pathname, 'user-agent': form.agent, 'sec-fetch-site': 'same-origin', ...(cookie !== '' ? { cookie } : {}),
        }, new URLSearchParams(form.fields).toString());
        if (answer.status >= 400) return 'refused';
        for (const line of answer.cookies) await keepCookie(context, line, new URL(form.to));
    } catch {
        return 'refused';
    }
    return { sentTo: form.to };
}

/**
 * A page that answers 401 and shows no form (a window of an app, which its shell signs in for) does
 * not say where to sign in. The nearest sign-in page above its path is taken: for /os/app/users
 * /os/app/login, then /os/login, then /login. None found, the page is opened again, and that answer
 * is the one to judge.
 */
async function findSignIn(page: Page, opened: URL): Promise<Response | null> {
    const parts = opened.pathname.split('/').slice(1, -1);
    for (let depth = parts.length; depth >= 0; depth--) {
        const at = new URL(['', ...parts.slice(0, depth), 'login'].join('/'), opened);
        const answer = await page.goto(at.href, { waitUntil: 'load' }).catch(() => null);
        if (answer !== null && answer.ok() && new URL(page.url()).origin === opened.origin && await signInForm(page) !== null) return null;
    }
    return page.goto(opened.href, { waitUntil: 'load' });
}

/** One Set-Cookie line of an answer from there, kept as the browser would have kept it. */
async function keepCookie(context: BrowserContext, line: string, from: URL): Promise<void> {
    const [pair, ...rest] = line.split(';');
    const name = pair.slice(0, pair.indexOf('=')).trim();
    const has = new Map(rest.map((part) => { const [key, ...value] = part.split('='); return [key.trim().toLowerCase(), value.join('=').trim()] as const; }));
    const age = has.has('max-age') ? Date.now() / 1000 + Number(has.get('max-age')) : (has.has('expires') ? Date.parse(has.get('expires') ?? '') / 1000 : NaN);
    // One for another site is dropped, as the browser drops it; an address has no subdomains (RFC 6265, 5.3).
    const site = (has.get('domain') ?? '').replace(/^\./, '').toLowerCase();
    if (site !== '' && site !== from.hostname && (isIP(from.hostname.replace(/^\[|\]$/g, '')) !== 0 || !from.hostname.endsWith('.' + site))) return;
    const domain = site === '' || isIP(site.replace(/^\[|\]$/g, '')) !== 0 ? from.hostname : '.' + site;
    // With no path of its own, the directory of what was asked (RFC 6265, 5.1.4).
    const path = has.get('path')?.startsWith('/') ? has.get('path') as string : from.pathname.slice(0, from.pathname.lastIndexOf('/')) || '/';
    if (age <= Date.now() / 1000) return context.clearCookies({ name, domain, path });
    const sameSite = { strict: 'Strict', none: 'None' }[(has.get('samesite') ?? '').toLowerCase()] ?? 'Lax';
    await context.addCookies([{
        name,
        value: pair.slice(pair.indexOf('=') + 1).trim(),
        domain,
        path,
        expires: Number.isFinite(age) ? age : -1,
        httpOnly: has.has('httponly'),
        secure: has.has('secure'),
        sameSite: sameSite as 'Strict' | 'None' | 'Lax',
    }]);
}

async function look(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const found: string[] = [];
        // Only a page styled with the --ui tokens needs the skin that declares them.
        let usesTokens = false;
        for (const sheet of Array.from(document.styleSheets)) {
            try {
                for (const rule of Array.from(sheet.cssRules)) {
                    if (rule.cssText.includes('var(--ui-')) { usesTokens = true; break; }
                }
            } catch { /* a sheet from another origin cannot be read */ }
            if (usesTokens) break;
        }
        if (usesTokens && getComputedStyle(document.documentElement).getPropertyValue('--ui-surface-page').trim() === '') {
            found.push('no skin: the page uses --ui tokens and --ui-surface-page is not set');
        }
        const visible = (el: Element): boolean => {
            const s = getComputedStyle(el);
            const edge = (parseFloat(s.borderTopWidth) || 0) > 0 && s.borderTopStyle !== 'none' && s.borderTopColor !== 'rgba(0, 0, 0, 0)';
            const fill = s.backgroundColor !== 'rgba(0, 0, 0, 0)' && s.backgroundColor !== 'transparent';
            return edge || fill;
        };
        // A field with no edge and no fill is where a person cannot see to type; a button
        // drawn as a link is a design choice, and its text is what shows.
        for (const el of Array.from(document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=submit]):not([type=button]):not([type=file]),textarea,select'))) {
            if ((el as HTMLElement).offsetParent !== null && !visible(el)) {
                const name = el.getAttribute('name');
                found.push('invisible control: ' + el.tagName.toLowerCase() + (name ? '[' + name + ']' : ''));
            }
        }
        const text = document.querySelector('main')?.querySelector('h1,h2,p,form');
        if (text && text.getBoundingClientRect().left < 8) {
            found.push('text against the window edge');
        }
        return found;
    });
}

/** A partial: opens with an element (after comments) and carries no doctype, html, head, body or title. */
function isFragment(body: string): boolean {
    const start = body.replace(/^\s*(?:<!--[\s\S]*?-->\s*)*/, '');
    return /^<(?!html\b|head\b|body\b|!doctype\b)[a-z][\w-]*[\s>/]/i.test(start)
        && !/<!doctype\b|<(?:html|head|body|title)[\s>]/i.test(body);
}

// Each page on its own: one page failing must not keep the others from being opened.
if (out !== '') mkdirSync(out, { recursive: true });

test('the page check has pages to open', () => {
    expect(out, 'PAGE_CHECK_OUT names where the results go').not.toBe('');
    expect(pages.length, 'PAGE_CHECK_PAGES names at least one page').toBeGreaterThan(0);
});

for (const { path, host } of entries) {
    const opened = urlOf(path, host);
    test(`page ${path}${host !== '' ? ` on ${host}` : ''}`, async ({ browser }) => {
        const modes: Record<string, View> = {};
        // One file per path, and per host for a tenant's page: PageCheckResult::fileName() (review, dev#392).
        const file = createHash('sha256').update(host !== '' ? `${host}\t${path}` : path).digest('hex');
        // Before the first request: a server started after this did not give every answer below (review, dev#388).
        const openedAt = Date.now() / 1000;
        for (const mode of ['light', 'dark'] as const) {
            // Certificates are checked as before, on a tenant host too: an HTTPS base URL whose server
            // has no certificate for the tenant's name leaves that page incomplete, never passed, and
            // no other request of the page loses its check (review, dev#392).
            const context = await browser.newContext({ colorScheme: mode, viewport: { width: 1100, height: 800 } });
            const page = await context.newPage();
            const errors: string[] = [];
            page.on('console', (m) => { if (m.type() === 'error') errors.push(scrub(m.text()).slice(0, 120)); });
            page.on('pageerror', (e) => errors.push(scrub(String(e)).slice(0, 120)));
            try {
                // The response once the page has loaded; a page that keeps polling never goes idle,
                // and that is no reason to call it unreachable.
                let response = await page.goto(opened.href, { waitUntil: 'load' });
                if (response?.status() === 401 && EMAIL !== '' && PASSWORD !== '' && await signInForm(page) === null) {
                    response = await findSignIn(page, opened) ?? response;
                }
                const sent = await signInWhenAsked(page, opened);
                let signIn: View['signIn'] = typeof sent === 'object' ? 'done' : sent;
                if (typeof sent === 'object') {
                    errors.length = 0;
                    response = await page.goto(opened.href, { waitUntil: 'load' });
                    // Still asked, on the sign-in page or in the page itself: nobody was let in. A page's
                    // own password field (a change of password) sends elsewhere and is no such question.
                    const asks = await signInForm(page);
                    if (asks !== null && (new URL(page.url()).pathname !== opened.pathname || asks.to === sent.sentTo)) signIn = 'refused';
                }
                await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => undefined);
                const status = response?.status() ?? 0;
                // An HTML fragment (a partial a page loads into itself, /gallery/cards) is no page: it has
                // no title or lang of its own, and is seen where it is shown. Only on positive evidence: it
                // opens with an element and holds no part of a document; <html> and the doctype are optional
                // in HTML, so their absence alone is none (review, dev#256). An unreadable body goes to the
                // error path below, an empty one is a finding.
                const isHtml = (response?.headers()['content-type'] ?? '').includes('text/html');
                const body = isHtml && response !== null ? await response.text() : '';
                const fragment = isHtml && isFragment(body);
                const html = isHtml && !fragment;
                const findings: string[] = [];
                if (html && body.trim() === '') findings.push('an empty HTML response');
                if (html) {
                    // The page was reached: a check that breaks on it is a finding, not "not reached".
                    try {
                        const axe = await new AxeBuilder({ page }).withRules(AXE_RULES).analyze();
                        findings.push(...axe.violations.map((v) => `${v.id} x${v.nodes.length}`));
                        findings.push(...await look(page));
                    } catch (e) {
                        findings.push('the check itself failed on this page: ' + scrub(String(e)).split('\n')[0].slice(0, 160));
                    }
                    findings.push(...errors.slice(0, 3).map((c) => 'console: ' + c));
                }
                // Which stylesheets apply to this screen: one the page does not load, or loads for print or
                // disabled, cannot show the change.
                const stylesheets = html ? await page.evaluate(() => Array.from(document.querySelectorAll('link[rel~="stylesheet"]'))
                    // Applied, not only linked: an alternate stylesheet has a sheet that is disabled.
                    .filter((l) => { const link = l as HTMLLinkElement; return link.sheet !== null && !link.sheet.disabled && (!link.media || matchMedia(link.media).matches); })
                    .map((l) => (l as HTMLLinkElement).href)).then((hrefs) => hrefs.map((href) => scrubUrl(href))) : [];
                // Where it ended: a redirect to a sign-in page shows that page, not this one. The query
                // and the origin count too: /shop?view=other or another host is another page.
                const end = new URL(page.url());
                const landed = scrubUrl(end.origin !== opened.origin ? end.href : end.pathname + end.search, opened.pathname);
                const screenshot = join(out, `${file}-${mode}.png`);
                // The account's fields and its address are covered: the picture is kept as a result.
                const mask = EMAIL !== '' ? [page.locator('input[type="email"], input[name="email"], input[type="password"]'), page.getByText(EMAIL), ...(PASSWORD !== '' ? [page.getByText(PASSWORD)] : [])] : [];
                if (html) await page.screenshot({ path: screenshot, fullPage: true, mask }).catch(() => undefined);
                // The route's own first answer, before any redirect it gave: a 3xx is the server
                // sending the visitor on, which a page bouncing there by script is not
                // (tk-page-check-intentional-redirect).
                let first = response?.request() ?? null;
                while (first?.redirectedFrom()) first = first.redirectedFrom();
                const firstStatus = (await first?.response())?.status() ?? status;
                modes[mode] = { status, html, fragment, findings, stylesheets, landed, firstStatus, signIn, screenshot: html ? screenshot : undefined };
            } catch (e) {
                // A 204 or 205 has no body to show, and Chromium aborts the navigation to one
                // (net::ERR_ABORTED): asked again without a browser, it is an answer, not an
                // unreachable page (tk-page-check-no-content, found by ../apartmens' /gallery/cards).
                // Only an aborted navigation is asked again: a reset or a timeout stays the failure it was,
                // and is never turned into a skip by a second answer (independent review, dev#260).
                const answered = String(e).includes('net::ERR_ABORTED')
                    // Asked of the base URL with the tenant's Host: this client does not use the browser's host rules.
                    ? await context.request.get(new URL(path, base).href, { maxRedirects: 0, headers: host !== '' ? { Host: opened.host } : {} }).then((r) => r.status()).catch(() => 0)
                    : 0;
                modes[mode] = answered === 204 || answered === 205
                    ? { status: answered, html: false, noContent: true, findings: [], stylesheets: [] }
                    : { status: 0, html: true, findings: [], stylesheets: [], error: scrub(String(e)).split('\n')[0].slice(0, 200) };
            } finally {
                await context.close();
            }
        }
        // The origin it opened: a 404 a payload declares is judged only on this workspace's own app (review, dev#388).
        writeFileSync(join(out, `${file}.json`), JSON.stringify({ path, origin: new URL(base).origin, host, openedAt, modes }, null, 1));

        // A mode never reached is no pass either: PageCheckResult reads it as incomplete, and the log says so.
        const norm = (p: string) => { try { return decodeURIComponent(p).replace(/\/+$/, ''); } catch { return p.replace(/\/+$/, ''); } };
        const all = Object.entries(modes).flatMap(([mode, v]) => (v.status === 0 ? [`${mode}: not reached: ${v.error ?? 'no response'}`] : [])
            // A fragment reached by a redirect is another route's answer, not this one's (review, dev#256).
            .concat((v.html || v.fragment === true) && v.landed !== undefined && norm(v.landed) !== norm(path) ? [`${mode}: redirected to ${v.landed}`] : [])
            .concat(v.status >= 400 ? [`${mode}: HTTP ${v.status}`] : [])
            .concat(v.findings.map((f) => `${mode}: ${f}`)));
        expect(all, `${path} as a person sees it`).toEqual([]);
    });
}
