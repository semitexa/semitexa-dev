import { expect, test, type Browser } from '@playwright/test';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { compare } from '../../resources/page-check/compare';
import { hasAccount } from '../../resources/page-check/sign-in';
import { directoryOf, file, inWords, take, type Compared } from '../../resources/page-check/snapshots';

/** The pictures of a change (resources/page-check/snapshots.ts), of a site that this file serves by itself. */
const PARAGRAPH = '<p style="height:60px;margin:0 0 20px">A room by the sea, from Monday to Friday.</p>';
const BUTTON = (colour: string) => `<button style="display:block;width:160px;height:48px;border:0;background:${colour}">Book</button>`;
const BANNER = '<div style="height:96px;background:#fd0">Closed on the first of January</div>';
const page = (body: string) => `<!doctype html><html lang="en"><title>Shop</title><style>body{margin:0;font:16px sans-serif}@media(prefers-color-scheme:dark){body{background:#111;color:#eee}}</style><main>${body}</main></html>`;

let answer: (request: { url: string; method: string; cookie: string }) => { status?: number; type?: string; headers?: Record<string, string>; body?: string };
let server: Server;
let base = '';
let out = '';

test.beforeEach(async () => {
    out = mkdtempSync(join(tmpdir(), 'page-snapshots-'));
    server = createServer((request, response) => {
        const { status = 200, type = 'text/html; charset=utf-8', headers = {}, body = '' } = answer({ url: request.url ?? '', method: request.method ?? '', cookie: request.headers.cookie ?? '' });
        request.resume();
        response.writeHead(status, { 'content-type': type, ...headers }).end(body);
    });
    await new Promise<void>((ready) => server.listen(0, '127.0.0.1', ready));
    base = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
});
test.afterEach(async () => {
    server.closeAllConnections();
    await new Promise((closed) => server.close(closed));
    rmSync(out, { recursive: true, force: true });
});

/** Both sides of /shop, whose body is $before and then $after. */
async function change(browser: Browser, before: string, after: string): Promise<Compared> {
    const entry = { path: '/shop', host: '' };
    answer = () => ({ body: page(before) });
    await take(browser, entry, 'before', base, out);
    answer = () => ({ body: page(after) });
    await take(browser, entry, 'after', base, out);

    return file(browser, entry, out);
}

/** The width and height that a picture under $out says it has. */
function sizeOf(picture: string | undefined): number[] {
    const png = readFileSync(join(out, picture ?? 'none'));
    return [png.readUInt32BE(16), png.readUInt32BE(20)];
}

/** The colour of one pixel of a picture. */
async function pixel(browser: Browser, png: string, x: number, y: number): Promise<number[]> {
    const page = await browser.newPage();
    const colour = await page.evaluate(async ([data, left, top]) => {
        const image = new Image();
        image.src = `data:image/png;base64,${data}`;
        await image.decode();
        const context = Object.assign(document.createElement('canvas'), { width: image.width, height: image.height }).getContext('2d') as CanvasRenderingContext2D;
        context.drawImage(image, 0, 0);
        return Array.from(context.getImageData(Number(left), Number(top), 1, 1).data).slice(0, 3);
    }, [png, x, y] as const);
    await page.close();

    return colour;
}

test('a button of another colour is what is marked, in both modes', async ({ browser }) => {
    const seen = await change(browser, PARAGRAPH + BUTTON('#246') + PARAGRAPH, PARAGRAPH + BUTTON('#a24') + PARAGRAPH);

    for (const mode of ['light', 'dark'] as const) {
        expect(seen[mode]).toMatchObject({ changed: true, areas: [{ x: 0, y: 80, width: 160, height: 48 }] });
        for (const picture of [seen[mode].before?.picture, seen[mode].after?.picture, seen[mode].marked]) expect(existsSync(join(out, picture ?? 'none'))).toBe(true);
    }
    const pictures = ['light-after', 'dark-after', 'light-marked'].map((name) => readFileSync(join(out, directoryOf(seen), `${name}.png`)).toString('base64'));
    expect(new Set(pictures).size, 'light, dark and marked are three pictures').toBe(3);
    expect(await pixel(browser, pictures[2], 2, 100), 'the edge of what changed').toEqual([230, 0, 109]);
    expect(sizeOf(seen.light.small), 'as wide as an answer may carry').toEqual([640, 400]);
});

test('what a banner pushed down has not changed', async ({ browser }) => {
    const rest = PARAGRAPH + BUTTON('#246') + PARAGRAPH.replace('sea', 'lake').repeat(12);
    const seen = await change(browser, rest, BANNER + rest);

    expect(seen.light.areas).toEqual([{ x: 0, y: 0, width: 1280, height: 96 }]);
});

test('the small picture of a long page is small too, and that of a small one is not blown up', async ({ browser }) => {
    const [width, height] = sizeOf((await change(browser, PARAGRAPH.repeat(60), BANNER + PARAGRAPH.repeat(60))).light.small);
    expect(height).toBe(1280);
    expect(width).toBeLessThan(400);

    const page = await browser.newPage();
    const [was, is] = [await page.screenshot({ clip: { x: 0, y: 0, width: 300, height: 200 } }), await page.setContent('<h1>Open</h1>').then(() => page.screenshot({ clip: { x: 0, y: 0, width: 300, height: 200 } }))];
    const { small } = await compare(await browser.newPage(), was, is, 100);
    expect([small.readUInt32BE(16), small.readUInt32BE(20)]).toEqual([300, 200]);
});

test('a part that moved is marked where it is, with a line where it was', async ({ browser }) => {
    const rest = ['lake', 'river', 'forest'].map((place) => PARAGRAPH.replace('sea', place)).join('');
    const seen = await change(browser, PARAGRAPH + rest + BUTTON('#246'), rest + PARAGRAPH + BUTTON('#246'));

    const [line, part, ...more] = seen.light.areas ?? [];
    expect(more).toEqual([]);
    expect(line).toMatchObject({ x: 0, width: 1280, height: 0 });
    expect(line.y).toBeLessThan(24);
    expect(part.y).toBeGreaterThanOrEqual(240 - 8);
    expect(part.y + part.height).toBeLessThanOrEqual(320 + 8);
});

test('what was taken away under an empty beginning has its line too', async ({ browser }) => {
    const empty = '<div style="height:40px"></div>';
    const seen = await change(browser, empty + BANNER + empty + PARAGRAPH, empty + empty + PARAGRAPH);

    expect(seen.light).toMatchObject({ changed: true, areas: [{ x: 0, width: 1280, height: 0 }] });
});

test('where something was taken away there is a line', async ({ browser }) => {
    const seen = await change(browser, PARAGRAPH + BUTTON('#246') + PARAGRAPH.replace('sea', 'lake').repeat(12), PARAGRAPH + PARAGRAPH.replace('sea', 'lake').repeat(12));

    expect(seen.light).toMatchObject({ changed: true });
    expect(seen.light.areas).toHaveLength(1);
    expect(seen.light.areas?.[0]).toMatchObject({ x: 0, width: 1280, height: 0 });
    expect(seen.light.areas?.[0].y).toBeGreaterThan(20);
    expect(seen.light.areas?.[0].y).toBeLessThanOrEqual(100);
});

test('content that ended where the window did is no empty end of the longer page', async ({ browser }) => {
    const seen = await change(browser, '<div style="height:900px;background:#c00"></div>', '<div style="height:800px;background:#c00"></div>');

    expect(seen.light).toMatchObject({ changed: true });
    expect(seen.light.areas).toHaveLength(1);
    expect(seen.light.areas?.[0].height).toBe(0);
});

test('a page that got shorter than its window, or longer, has not changed at its empty end', async ({ browser }) => {
    const empty = '<div style="height:40px"></div>';
    const [end, few, many] = [PARAGRAPH.replace('sea', 'lake') + empty, BUTTON('#246'), BUTTON('#246').repeat(12)];
    const shorter = await change(browser, PARAGRAPH.repeat(3) + many + end, PARAGRAPH.repeat(3) + few + end);
    const longer = await change(browser, PARAGRAPH.repeat(3) + few + end, PARAGRAPH.repeat(3) + many + end);

    expect(shorter.light.areas).toHaveLength(1);
    expect(shorter.light.areas?.[0]).toMatchObject({ x: 0, width: 1280, height: 0 });
    expect(shorter.light.areas?.[0].y, 'above the last paragraph').toBeLessThanOrEqual(240 + 48);
    expect(longer.light.areas).toHaveLength(1);
    expect(longer.light.areas?.[0]).toMatchObject({ x: 0, width: 1280 });
    expect((longer.light.areas?.[0].y ?? 0) + (longer.light.areas?.[0].height ?? 0), 'above the last paragraph').toBeLessThanOrEqual(240 + 12 * 48 + 8);
});

test('what was taken away beside a shade nobody sees has its line', async ({ browser }) => {
    const strip = (colour: string) => `<div style="height:80px;background:${colour}"></div>`;
    const seen = await change(browser, PARAGRAPH + strip('rgb(100,100,100)') + strip('#c00') + PARAGRAPH, PARAGRAPH + strip('rgb(101,100,100)') + PARAGRAPH);

    expect(seen.light).toMatchObject({ changed: true, areas: [{ x: 0, y: 160, width: 1280, height: 0 }] });
});

test('a page that no longer goes past the right edge has a line there', async ({ browser }) => {
    const half = (width: number) => `<div style="width:${width}px;height:100px;background:linear-gradient(90deg,#246 1280px,#c00 1280px)"></div>`;
    const seen = await change(browser, half(1600), half(1280));

    expect(seen.light).toMatchObject({ changed: true, areas: [{ x: 1280, y: 0, width: 0, height: 800 }] });
});

test('a page that tells the time has not changed by it', async ({ browser }) => {
    const clock = '<p id="now"></p><script>now.textContent = new Date().toISOString() + " " + Date.now()</script>';
    const seen = await change(browser, PARAGRAPH + clock, PARAGRAPH + clock);

    expect(seen.light).toMatchObject({ changed: false, areas: [] });
    expect(seen.light.marked).toBeUndefined();
    expect(existsSync(join(out, directoryOf(seen), 'light-marked.png'))).toBe(false);
});

test('the index holds each page once, as it was seen last', async ({ browser }) => {
    const index = (): Compared[] => JSON.parse(readFileSync(join(out, 'index.json'), 'utf8')).pages;
    const first = await change(browser, PARAGRAPH, PARAGRAPH + BUTTON('#246'));
    expect(index()).toEqual([JSON.parse(JSON.stringify(first))]);
    const other = { path: '/shop', host: 'shop.example.test' };
    await file(browser, other, out);
    const drawn = ['light-marked.png', 'light-small.png'].map((name) => join(out, directoryOf(first), name));
    expect(drawn.map((marked) => existsSync(marked))).toEqual([true, true]);

    await change(browser, PARAGRAPH, PARAGRAPH);
    expect(index().map(({ host, light }) => [host, light.changed])).toEqual([['shop.example.test', undefined], ['', false]]);
    expect(drawn.map((marked) => existsSync(marked)), 'the marks of the run before').toEqual([false, false]);
});

test('a picture further down is waited for', async ({ browser }) => {
    const asked: string[] = [];
    answer = ({ url }) => {
        asked.push(url);
        return url === '/far.svg' ? { type: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="#c00"/></svg>' }
            : { body: page('<div style="height:9000px"></div><img src="/far.svg" loading="lazy" alt="" width="80" height="80">') };
    };
    await take(browser, { path: '/shop', host: '' }, 'after', base, out);

    expect(asked.filter((url) => url === '/far.svg'), 'in each mode').toHaveLength(2);
});

test('a page that breaks, one that is none and one that is not reached are each said to be so', async ({ browser }) => {
    answer = ({ url }) => (url === '/feed' ? { type: 'application/json', body: '{}' } : { status: 500, body: page('Out of order') });
    const [broken, feed] = [await take(browser, { path: '/shop', host: '' }, 'after', base, out), await take(browser, { path: '/feed', host: '' }, 'after', base, out)];
    expect(broken.light).toMatchObject({ status: 500, picture: expect.stringContaining('light-after.png') });
    expect(feed.light).toEqual({ status: 200, note: 'the address answers with no page' });

    const nobody = await take(browser, { path: '/shop', host: '' }, 'before', 'http://127.0.0.1:1', out);
    expect(nobody.dark.picture).toBeUndefined();
    expect(nobody.dark.note).toContain('ERR_');
    expect((await file(browser, { path: '/shop', host: '' }, out)).dark).toMatchObject({ note: 'not compared: there is no picture of one side' });
});

test('two pictures of a sign-in page do not say that the page behind it is the same', async ({ browser }) => {
    test.skip(hasAccount, 'an account would be sent, and refused');
    answer = ({ url }) => (url === '/login' ? { body: page('<form method="post" action="/login"><input type="password" name="password"></form>') } : { status: 302, headers: { location: '/login' } });
    const desk = { path: '/desk', host: '' };
    for (const side of ['before', 'after'] as const) await take(browser, desk, side, base, out);
    const seen = await file(browser, desk, out);

    expect(seen.light.changed).toBeUndefined();
    expect(inWords(seen)).toContain('/desk: light not compared: the page asks for a sign-in');
    expect(existsSync(join(out, seen.light.after?.picture ?? 'none')), 'the picture stays, to see why').toBe(true);
});

test('a site is signed in to once', async ({ browser }) => {
    test.skip(!hasAccount, 'no account to sign in with');
    let times = 0;
    answer = ({ url, method, cookie }) => {
        if (method === 'POST') { times++; return { status: 303, headers: { location: '/desk', 'set-cookie': 'who=me; Path=/; HttpOnly' } }; }
        if (url === '/login') return { body: page('<form method="post" action="/login"><input type="email" name="email"><input type="password" name="password"><button>Sign in</button></form>') };
        return cookie.includes('who=me') ? { body: page(`<div>${process.env.CMS_E2E_EMAIL}</div><h1>The desk</h1>`) } : { status: 302, headers: { location: '/login' } };
    };
    const desk = await take(browser, { path: '/desk', host: '' }, 'after', base, out);
    const bills = await take(browser, { path: '/bills', host: '' }, 'after', base, out);

    expect(times).toBe(1);
    for (const shot of [desk.light, desk.dark, bills.light, bills.dark]) expect(shot).toEqual({ status: 200, picture: expect.any(String) });
    const desk1 = readFileSync(join(out, desk.light.picture ?? '')).toString('base64');
    expect(await pixel(browser, desk1, 4, 4), 'who is signed in is covered').toEqual([255, 0, 255]);
});
