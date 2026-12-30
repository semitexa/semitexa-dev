import type { Browser, BrowserContextOptions } from '@playwright/test';
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { compare, type Area } from './compare';
import { keepMode } from './mode';
import { urlOf, type Entry } from './pages';
import { accountOn, open, scrub, scrubUrl } from './sign-in';

export type Side = 'before' | 'after';
/** What was seen of a page in one mode: a picture, or why there is none. */
type Shot = { status: number; picture?: string; landed?: string; note?: string };
type Taken = { url: string; at: number; light: Shot; dark: Shot };
type Seen = { before?: Shot; after?: Shot; changed?: boolean; areas?: Area[]; marked?: string; small?: string; note?: string };
export type Compared = { path: string; host: string; light: Seen; dark: Seen };

const MODES = ['light', 'dark'] as const;
const WINDOW = { width: 1280, height: 800 };
const NOTES = {
    needed: 'the page asks for a sign-in, and no account is set (CMS_E2E_EMAIL and CMS_E2E_PASSWORD)',
    refused: 'the page asks for a sign-in, and refused the account it was given',
    unsafe: 'the page asks for a sign-in, and the account was not sent: not over plain http, nor to another site',
};

/** The directory of a page's pictures: its path as far as a file name can carry it, and never that of another page. */
export function directoryOf({ path, host }: Entry): string {
    const name = `${host} ${path}`.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 48);
    return `${name === '' ? 'home' : name}-${createHash('sha256').update(`${host}\t${path}`).digest('hex').slice(0, 8)}`;
}

/** Signed in once for each site, not once for each picture: a sign-in form counts how often it is asked. */
const signedIn = new Map<string, BrowserContextOptions['storageState']>();

/** Takes the pictures of one page on one side, light and dark, and files them under $out. */
export async function take(browser: Browser, entry: Entry, side: Side, base: string, out: string): Promise<Taken> {
    const directory = directoryOf(entry);
    mkdirSync(join(out, directory), { recursive: true });
    for (const mode of MODES) for (const old of [side, 'marked', 'small']) rmSync(join(out, directory, `${mode}-${old}.png`), { force: true });
    const before = side === 'after' ? taken(out, directory, 'before') : undefined;
    const at = Date.now();
    const shots = {} as Record<(typeof MODES)[number], Shot>;
    for (const mode of MODES) shots[mode] = await shoot(browser, entry, mode, base, join(directory, `${mode}-${side}.png`), out, before?.at ?? at);
    const all = { url: new URL(base).origin, at, ...shots };
    writeFileSync(join(out, directory, `${side}.json`), JSON.stringify(all, null, 1));

    return all;
}

async function shoot(browser: Browser, { path, host }: Entry, mode: (typeof MODES)[number], base: string, picture: string, out: string, now: number): Promise<Shot> {
    const opened = urlOf(path, host, base);
    const context = await browser.newContext({
        colorScheme: mode, reducedMotion: 'reduce', viewport: WINDOW, storageState: signedIn.get(opened.origin),
    });
    try {
        await context.addInitScript(keepMode, mode);
        // A clock on the page is no change of it: both sides are seen at one moment, as far as the page's own script tells the time.
        await context.clock.setFixedTime(now);
        const page = await context.newPage();
        const { response, signIn } = await open(page, opened, base);
        if (signIn === 'done') signedIn.set(opened.origin, await context.storageState());
        const status = response?.status() ?? 0;
        if (!(response?.headers()['content-type'] ?? '').includes('text/html')) return { status, note: 'the address answers with no page' };
        // To the end and back: a picture further down is loaded when somebody gets there.
        await page.evaluate(async () => {
            for (let y = 0; y < Math.min(document.documentElement.scrollHeight, 30_000); y += innerHeight) {
                scrollTo({ top: y, behavior: 'instant' });
                await new Promise((next) => setTimeout(next, 50));
            }
            scrollTo({ top: 0, behavior: 'instant' });
        });
        await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => undefined);
        await page.evaluate(() => document.fonts.ready.then(() => undefined));
        await page.screenshot({ path: join(out, picture), fullPage: true, animations: 'disabled', mask: accountOn(page) });
        const end = new URL(page.url());
        const landed = end.href === opened.href ? undefined : scrubUrl(end.origin === opened.origin ? end.pathname + end.search : end.href, opened.pathname);
        const note = signIn !== undefined && signIn !== 'done' ? NOTES[signIn] : undefined;

        return { status, picture, landed, note };
    } catch (e) {
        return { status: 0, note: scrub(String(e)).split('\n')[0].slice(0, 200) };
    } finally {
        await context.close();
    }
}

function taken(out: string, directory: string, side: Side): Taken | undefined {
    const file = join(out, directory, `${side}.json`);
    return existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) as Taken : undefined;
}

/** The two sides of one page: whether it changed, where, and the later picture with that marked. */
async function compared(browser: Browser, entry: Entry, out: string): Promise<Compared> {
    const directory = directoryOf(entry);
    const [before, after] = [taken(out, directory, 'before'), taken(out, directory, 'after')];
    const result = { ...entry } as Compared;
    for (const mode of MODES) {
        const [was, is] = [before?.[mode], after?.[mode]];
        const seen: Seen = { before: was, after: is };
        result[mode] = seen;
        if (was?.picture === undefined || is?.picture === undefined) {
            if (before !== undefined && after !== undefined) seen.note = 'not compared: there is no picture of one side';
            continue;
        }
        // Two pictures of the sign-in page say nothing of the page behind it.
        const unseen = is.note ?? was.note;
        if (unseen !== undefined) {
            seen.note = `not compared: ${unseen}`;
            continue;
        }
        const pictures = [readFileSync(join(out, was.picture)), readFileSync(join(out, is.picture))] as const;
        const context = await browser.newContext();
        try {
            const { areas, marked, small } = pictures[0].equals(pictures[1]) ? { areas: [], marked: undefined, small: undefined } : await compare(await context.newPage(), ...pictures, WINDOW.height);
            seen.areas = areas;
            seen.changed = areas.length > 0;
            if (!seen.changed || marked === undefined) continue;
            writeFileSync(join(out, seen.marked = join(directory, `${mode}-marked.png`)), marked);
            writeFileSync(join(out, seen.small = join(directory, `${mode}-small.png`)), small);
        } catch (e) {
            seen.note = `not compared: ${String(e).split('\n')[0].slice(0, 200)}`;
        } finally {
            await context.close();
        }
    }

    return result;
}

/** The pages $out/index.json tells of. */
export function filed(out: string): Compared[] {
    const index = join(out, 'index.json');
    return existsSync(index) ? (JSON.parse(readFileSync(index, 'utf8')) as { pages: Compared[] }).pages : [];
}

/** Compares the two sides of a page and puts it into $out/index.json, beside the pages that are there. */
export async function file(browser: Browser, entry: Entry, out: string): Promise<Compared> {
    const page = await compared(browser, entry, out);
    const others = filed(out).filter((other) => other.path !== entry.path || other.host !== entry.host);
    writeFileSync(join(out, 'index.json'), JSON.stringify({ pages: [...others, page] }, null, 1));

    return page;
}

/** One line about a page, for whoever ran it. */
export function inWords({ path, host, light, dark }: Compared): string {
    const said = (seen: Seen): string => seen.note ?? (seen.changed === undefined ? 'nothing to compare with'
        : (seen.changed ? `changed in ${seen.areas?.length} place(s)` : 'the same'));
    return `${host}${path}: light ${said(light)}, dark ${said(dark)}`;
}
