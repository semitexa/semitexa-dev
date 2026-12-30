import type { BrowserContext, Locator, Page, Response } from '@playwright/test';
import { lookup as resolve } from 'node:dns';
import { lookup } from 'node:dns/promises';
import { request as http } from 'node:http';
import { request as https } from 'node:https';
import { existsSync, readFileSync } from 'node:fs';
import { BlockList, isIP } from 'node:net';
import { networkInterfaces } from 'node:os';

// A page behind a sign-in is opened as this account: the one the E2E specs use. Without it a change
// that only such a page shows never got a verdict (tk-verify-pages-behind-a-sign-in).
const EMAIL = process.env.CMS_E2E_EMAIL ?? '';
const PASSWORD = process.env.CMS_E2E_PASSWORD ?? '';

/** Whether there is an account to sign in with. */
export const hasAccount = EMAIL !== '' && PASSWORD !== '';

/** Without the account in it: a page may put what was typed into its address, console or text. */
export function scrub(text: string): string {
    for (const secret of [PASSWORD, EMAIL].filter((s) => s !== '')) {
        for (const form of new Set([secret, JSON.stringify(secret).slice(1, -1), encodeURIComponent(secret), new URLSearchParams([['', secret]]).toString().slice(1)])) text = text.replaceAll(form, '***');
    }
    return text;
}
/** The same for an address; the path that was asked for stays, since the two are compared. */
export function scrubUrl(url: string, asked = ''): string {
    const query = url.indexOf('?');
    if ((query === -1 ? url : url.slice(0, query)) !== asked) return scrub(url);
    return query === -1 ? url : url.slice(0, query) + scrub(url.slice(query));
}

type Interfaces = Record<string, { address: string; cidr: string | null }[] | undefined>;

/**
 * Whether an interface is a container's end of a pair whose other end is on a bridge of this machine, as core's
 * ThisMachine tells one: its iflink is another's index. With `--network host` a container has the interfaces of the
 * machine, the one to the office network among them. A macvlan or an ipvlan reads as a pair here, as it does there
 * (tk-thismachine-ipvlan-gateway): the kernel says nothing in the container that would tell it.
 */
export function onABridge(name: string, sys = '/sys/class/net', markers = ['/.dockerenv', '/run/.containerenv']): boolean {
    const read = (file: string): string => {
        try {
            return readFileSync(`${sys}/${name}/${file}`, 'utf8').trim();
        } catch {
            return '';
        }
    };
    const [index, peer] = [read('ifindex'), read('iflink')];

    return markers.some((marker) => existsSync(marker)) && Number(index) > 0 && Number(peer) > 0 && peer !== index;
}

/**
 * Whether the way to an address goes through nothing but this machine: it is one of its own, or, in a container, one
 * of a network of containers it is on. Another address of a home or an office network is a machine whose traffic
 * others there can read.
 */
export function staysHere(address: string, own: Interfaces = networkInterfaces(), ofContainers: (name: string) => boolean = onABridge): boolean {
    const kind = (of: string): 'ipv4' | 'ipv6' => (isIP(of) === 6 ? 'ipv6' : 'ipv4');
    const here = new BlockList();
    here.addSubnet('127.0.0.0', 8, 'ipv4');
    here.addAddress('::1', 'ipv6');
    for (const [name, of] of Object.entries(own)) {
        for (const { address: mine, cidr } of of ?? []) {
            here.addAddress(mine, kind(mine));
            if (cidr !== null && ofContainers(name)) here.addSubnet(mine, Number(cidr.split('/')[1]), kind(mine));
        }
    }

    return isIP(address) !== 0 && here.check(address, kind(address));
}

/**
 * Whether what is typed there stays unread on the way: https, or plain http to an address of this
 * machine or its containers' network. A tenant's host is the base URL's server too (hostRules()).
 */
export async function privateWay(opened: URL, base: string): Promise<boolean> {
    if (opened.protocol === 'https:') return true;
    const found = await lookup(new URL(base).hostname.replace(/^\[|\]$/g, ''), { all: true }).catch(() => []);
    return found.length > 0 && found.every(({ address }) => staysHere(address));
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
async function send(to: URL, base: string, headers: Record<string, string>, body: string): Promise<{ status: number; cookies: string[] }> {
    return new Promise((done, failed) => {
        const request = (to.protocol === 'https:' ? https : http)(to, {
            method: 'POST',
            headers: { ...headers, 'content-type': 'application/x-www-form-urlencoded', 'content-length': Buffer.byteLength(body) },
            timeout: 10_000,
            // A tenant's host is the base URL's server, as in the browser (hostRules()).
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
async function signInWhenAsked(page: Page, opened: URL, base: string): Promise<'needed' | 'refused' | 'unsafe' | { sentTo: string } | undefined> {
    const at = new URL(page.url());
    const form = at.origin !== opened.origin || at.pathname === opened.pathname ? null : await signInForm(page);
    if (form === null) return undefined;
    if (!hasAccount) return 'needed';
    if (form.method !== 'post' || new URL(form.to).origin !== opened.origin || !await privateWay(opened, base)) return 'unsafe';
    if (form.email === -1 || form.password === -1) return 'refused';
    const context = page.context();
    form.fields[form.email][1] = EMAIL;
    form.fields[form.password][1] = PASSWORD;
    const cookie = (await context.cookies(form.to)).map((c) => `${c.name}=${c.value}`).join('; ');
    try {
        const answer = await send(new URL(form.to), base, {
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

/** What answered at an address, and how its question for an account was met. */
export type Opened = { response: Response | null; signIn?: 'needed' | 'refused' | 'unsafe' | 'done' };

/**
 * Opens an address of the server at $base, and signs in when it asks for an account and there is one.
 * $signedIn is called right before the page is opened anew as that account.
 */
export async function open(page: Page, opened: URL, base: string, signedIn: () => void = () => undefined): Promise<Opened> {
    // The response once the page has loaded; a page that keeps polling never goes idle,
    // and that is no reason to call it unreachable.
    let response = await page.goto(opened.href, { waitUntil: 'load' });
    if (response?.status() === 401 && hasAccount && await signInForm(page) === null) {
        response = await findSignIn(page, opened) ?? response;
    }
    const sent = await signInWhenAsked(page, opened, base);
    if (typeof sent !== 'object') return { response, signIn: sent };
    signedIn();
    response = await page.goto(opened.href, { waitUntil: 'load' });
    // Still asked, on the sign-in page or in the page itself: nobody was let in. A page's
    // own password field (a change of password) sends elsewhere and is no such question.
    // A page that shows no form asks by its 401, and a form may refuse with a 200.
    const asks = await signInForm(page);
    const refused = response?.status() === 401 || (asks !== null && (new URL(page.url()).pathname !== opened.pathname || asks.to === sent.sentTo));

    return { response, signIn: refused ? 'refused' : 'done' };
}

/** What a picture kept as a result must not show: the account's fields and its address. */
export function accountOn(page: Page): Locator[] {
    if (EMAIL === '') return [];
    return [page.locator('input[type="email"], input[name="email"], input[type="password"]'), page.getByText(EMAIL), ...(PASSWORD !== '' ? [page.getByText(PASSWORD)] : [])];
}
