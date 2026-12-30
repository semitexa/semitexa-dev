import { expect, test } from '@playwright/test';
import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { meetGuest, namesCodeOfTheServer } from '../../resources/page-check/guest';
import { pagesOf } from '../../resources/page-check/pages';

/** How a guest is met at a page behind a sign-in (resources/page-check/guest.ts), of a site that this file serves by itself. */
type Answer = { status?: number; type?: string; to?: string; body?: string; again?: Answer };
const page = (body: string) => `<!doctype html><html lang="en"><title>Shop</title><main>${body}</main></html>`;
const SIGN_IN = page('<form method="post"><input name="email"><input type="password" name="password"><button>Sign in</button></form>');
const TRACE = page('<h1>401 Unauthorized</h1><pre><code>#0 /var/www/html/vendor/semitexa/core/src/Pipeline/AuthCheck.php(41): refuse()\n#1 {main}</code></pre>');

let answers: Record<string, Answer> = {};
let server: Server;
let base = '';

test.beforeAll(async () => {
    server = createServer((request, response) => {
        const path = (request.url ?? '').split('?')[0];
        const { status = 200, type = 'text/html; charset=utf-8', to, body = '', again } = answers[path] ?? { status: 404, body: page('Nothing here') };
        if (again !== undefined) answers = { ...answers, [path]: again };
        request.resume();
        response.writeHead(to === undefined ? status : 302, { 'content-type': type, ...(to === undefined ? {} : { location: to }) }).end(body);
    });
    await new Promise<void>((ready) => server.listen(0, '127.0.0.1', ready));
    base = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
});
test.afterAll(async () => {
    server.closeAllConnections();
    await new Promise((closed) => server.close(closed));
});

const MET = { status: 401, ended: 401, html: true, empty: false, trace: false, sent: '/account', landed: '/account', findings: [], stylesheets: [] };
for (const [what, given, seen] of [
    ['a sign-in in place', { '/account': { status: 401, body: SIGN_IN } }, MET],
    ['a redirect to the sign-in', { '/account': { to: '/sign-in?back=/account' }, '/sign-in': { body: SIGN_IN } }, { ...MET, status: 200, ended: 200, sent: '/sign-in', landed: '/sign-in' }],
    ['a redirect to one that is not there', { '/account': { to: '/sign-in' } }, { ...MET, status: 404, ended: 404, sent: '/sign-in', landed: '/sign-in' }],
    ['a stack trace', { '/account': { status: 401, body: TRACE } }, { ...MET, trace: true }],
    ['a stack trace after a redirect', { '/account': { to: '/sign-in' }, '/sign-in': { status: 500, body: TRACE } }, { ...MET, status: 500, ended: 500, sent: '/sign-in', landed: '/sign-in', trace: true }],
    ['the page itself', { '/account': { body: page('Your orders') } }, { ...MET, status: 200, ended: 200 }],
    ['the page, and a script that sends them on', { '/account': { body: page('Your orders<script>location.replace("/sign-in")</script>') }, '/sign-in': { body: SIGN_IN } }, { ...MET, status: 200, ended: 200, landed: '/sign-in' }],
    ['a refusal whose script sends them on', { '/account': { status: 401, body: page('<script>location.replace("/sign-in")</script>') }, '/sign-in': { body: SIGN_IN } }, { ...MET, ended: 200, landed: '/sign-in' }],
    ['a refusal whose script sends them to an error', { '/account': { status: 401, body: page('<script>location.replace("/sign-in")</script>') }, '/sign-in': { status: 500, body: page('Something went wrong') } }, { ...MET, ended: 500, landed: '/sign-in' }],
    ['a refusal whose script sends them to one that redirects', { '/account': { status: 401, body: page('<script>location.replace("/go")</script>') }, '/go': { to: '/sign-in' }, '/sign-in': { body: SIGN_IN } }, { ...MET, ended: 200, landed: '/sign-in' }],
    ['a refusal that loads itself again and is an error', { '/account': { status: 401, body: page('<script>location.reload()</script>'), again: { status: 500, body: page('Something went wrong') } } }, { ...MET, ended: 500 }],
    ['a refusal that loads itself again and is the page', { '/account': { status: 401, body: page('<script>location.reload()</script>'), again: { body: page('Your orders') } } }, { ...MET, ended: 200 }],
    ['a refusal whose script writes another address', { '/account': { status: 401, body: page('Sign in<script>history.replaceState(null, "", "/sign-in")</script>') } }, MET],
    ['a refusal for a machine', { '/account': { status: 401, type: 'application/json', body: '{"error":"Unauthorized"}' } }, { ...MET, html: false }],
    ['a refusal with nothing in it', { '/account': { status: 401, body: ' ' } }, { ...MET, empty: true }],
    ['a page with nothing on it', { '/account': { status: 401, body: page('<img alt="" src="data:,"><input type="hidden" name="back">') } }, { ...MET, empty: true }],
    ['a page nobody sees', { '/account': { status: 401, body: page('<style>body{display:none}</style>Sign in') } }, { ...MET, empty: true }],
    ['a page with a picture to press', { '/account': { status: 401, body: page('<a href="/sign-in"><img width="9" height="9" alt="" src="data:,"></a>') } }, MET],
] as [string, Record<string, Answer>, object][]) {
    test(`a guest is given ${what}`, async ({ page: tab }) => {
        answers = given;
        expect(await meetGuest(tab, new URL('/account', base))).toEqual(seen);
    });
}

test('the sign-in of another site is told by its address, without what was asked of it', async ({ page: tab }) => {
    const other = base.replace('127.0.0.1', 'localhost');
    answers = { '/account': { to: `${other}/login?state=abc` }, '/login': { body: SIGN_IN } };
    expect((await meetGuest(tab, new URL('/account', base))).landed).toBe(`${other}/login`);
});

for (const [body, names] of [
    ['#0 /var/www/html/src/Foo.php(12): Foo->bar()', true],
    ['Boom at /var/www/html/src/Foo.php:12', true],
    ['<b>Warning</b>: Undefined variable in <b>/var/www/html/src/Foo.php</b> on line <b>12</b>', true],
    ['<a href="/index.php?page=12">Sign in</a>', false],
    ['Authentication required', false],
] as [string, boolean][]) {
    test(`${names ? 'the code of the server is seen' : 'nothing of the server is seen'} in ${body.slice(0, 40)}`, () => {
        expect(namesCodeOfTheServer(body)).toBe(names);
    });
}

test('a line of the plan says who opens the page', () => {
    expect(pagesOf('/\n/account\t\tguest\n/orders\tshop.test\tguest\n/blog\tshop.test', 'http://localhost:9502')).toEqual([
        { path: '/', host: '', guest: false },
        { path: '/account', host: '', guest: true },
        { path: '/orders', host: 'shop.test', guest: true },
        { path: '/blog', host: 'shop.test', guest: false },
    ]);
});
