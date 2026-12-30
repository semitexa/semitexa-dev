import { test, expect } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';
import { createHash } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { meetGuest } from './guest';
import { look } from './look';
import { keepMode } from './mode';
import { hostRules, pagesOf, urlOf } from './pages';
import { accountOn, open, scrub, scrubUrl, type Opened } from './sign-in';

/**
 * Opens each page ai:verify named (PAGE_CHECK_PAGES, one path per line) in
 * light and dark, and files what it saw for PageCheckResult under
 * PAGE_CHECK_OUT/<sha256 of the path>.json. Run by bin/semitexa ai:verify in
 * the e2e-runner, against the app that is already running.
 *
 * axe alone is not enough, measured on 2026-11-07: on a page with no skin it
 * found nothing, so look() looks for what a person sees and axe does
 * not (a skin never linked, a control with no edge, text against the window).
 * Light alone is not enough either: the invented token failed only in dark.
 */

// Public pages open on the public site when the project declares one apart from the E2E base URL
// (a cabinet on account.example and the site on example): on the base URL '/' was the sign-in page
// and every public page a redirect (tk-page-check-split-host-and-fragments).
const base = process.env.PLAYWRIGHT_PUBLIC_URL || process.env.PLAYWRIGHT_BASE_URL || 'http://localhost:9502';
const entries = pagesOf(process.env.PAGE_CHECK_PAGES ?? '', base);
const pages = entries.map((e) => e.path);
const out = process.env.PAGE_CHECK_OUT ?? '';
const rules = hostRules(entries, base);
if (rules.length > 0) test.use({ launchOptions: { args: rules } });
const AXE_RULES = ['color-contrast', 'label', 'button-name', 'link-name', 'document-title', 'html-has-lang'];

type View = { status: number; html: boolean; fragment?: boolean; noContent?: boolean; findings: string[]; stylesheets: string[]; landed?: string; firstStatus?: number; signIn?: Opened['signIn']; error?: string; screenshot?: string; shown?: string | null; chosen?: string | null };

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

for (const { path, host, guest } of entries) {
    const opened = urlOf(path, host, base);
    test(`page ${path}${host !== '' ? ` on ${host}` : ''}${guest === true ? ' as a guest' : ''}`, async ({ browser }) => {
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
            await context.addInitScript(keepMode, mode);
            const page = await context.newPage();
            const errors: string[] = [];
            page.on('console', (m) => { if (m.type() === 'error') errors.push(scrub(m.text()).slice(0, 120)); });
            page.on('pageerror', (e) => errors.push(scrub(String(e)).slice(0, 120)));
            try {
                // A page behind a sign-in, and no account: only how a guest is met there is judged (GuestAnswer).
                if (guest) {
                    modes[mode] = await meetGuest(page, opened);
                    continue;
                }
                const { response, signIn } = await open(page, opened, base, () => { errors.length = 0; });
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
                // The mode it names, and the one its script had chosen instead of the one it was opened for.
                const { shown, chosen } = html ? await page.evaluate(() => ({
                    shown: document.documentElement.getAttribute('data-skin-mode'),
                    chosen: (window as unknown as { __chosenMode?: string }).__chosenMode ?? null,
                })) : { shown: null, chosen: null };
                // Where it ended: a redirect to a sign-in page shows that page, not this one. The query
                // and the origin count too: /shop?view=other or another host is another page.
                const end = new URL(page.url());
                const landed = scrubUrl(end.origin !== opened.origin ? end.href : end.pathname + end.search, opened.pathname);
                const screenshot = join(out, `${file}-${mode}.png`);
                if (html) await page.screenshot({ path: screenshot, fullPage: true, mask: accountOn(page) }).catch(() => undefined);
                // The route's own first answer, before any redirect it gave: a 3xx is the server
                // sending the visitor on, which a page bouncing there by script is not
                // (tk-page-check-intentional-redirect).
                let first = response?.request() ?? null;
                while (first?.redirectedFrom()) first = first.redirectedFrom();
                const firstStatus = (await first?.response())?.status() ?? status;
                modes[mode] = { status, html, fragment, findings, stylesheets, landed, firstStatus, signIn, screenshot: html ? screenshot : undefined, shown, chosen };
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

        // What a guest was given is GuestAnswer's to judge, from what was filed: a refusal is no finding here.
        if (guest) return;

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
