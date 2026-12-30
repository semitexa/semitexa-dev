import { expect, test } from '@playwright/test';
import { look } from '../../resources/page-check/look';

/** What ai:verify's page check says of the fields on a page (resources/page-check/look.ts). */
const BARE = 'border:0;outline:0;background:transparent;height:24px';
const FRAME = 'display:flex;align-items:center;gap:12px;width:400px;padding:10px';
const EDGE = 'border:1px solid #88a';
const field = (style = '', name = 'q') => `<input name="${name}" style="${BARE};${style}">`;
const button = '<button style="width:42px;height:42px">Go</button>';

for (const [what, html, said] of [
    ['with an edge', field(EDGE), []],
    ['with a red edge', field('border:1px solid #f00'), []],
    ['with a fill', field('background:#eee'), []],
    ['with neither', field(), ['invisible control: input[q]']],
    ['with an edge nobody can see', field('border:1px solid transparent'), ['invisible control: input[q]']],
    ['with a red edge and fill of no alpha', field('border:1px solid rgba(255,0,0,0);background:rgba(255,0,0,0)'), ['invisible control: input[q]']],
    ['with such an edge in newer words', field('border:1px solid color(srgb 1 0 0 / 0)'), ['invisible control: input[q]']],
    ['that is not shown', `<div hidden>${field()}</div>`, []],
    ['and its button in one frame', `<div style="${FRAME};${EDGE}">${field('flex:1')}${button}</div>`, []],
    ['in a wrapper in such a frame', `<div style="${FRAME};${EDGE}"><span style="flex:1;display:flex">${field('flex:1')}</span>${button}</div>`, []],
    ['alone in a frame', `<div style="${FRAME};${EDGE}">${field('flex:1')}</div>`, []],
    ['in a frame with no edge at a side', `<div style="${FRAME};${EDGE};border-left:0">${field('flex:1')}${button}</div>`, ['invisible control: input[q]']],
    ['in a frame nobody can see', `<div style="${FRAME};border:1px solid transparent">${field('flex:1')}${button}</div>`, ['invisible control: input[q]']],
    ['in a hidden frame', `<div style="${FRAME};${EDGE};visibility:hidden">${field('flex:1;visibility:visible')}${button}</div>`, ['invisible control: input[q]']],
    ['in a closed menu, in a frame', `<div style="visibility:hidden"><div style="${FRAME};${EDGE}">${field('flex:1')}${button}</div></div>`, []],
    ['in a closed menu, in none', `<div style="visibility:hidden">${field()}</div>`, ['invisible control: input[q]']],
    ['a little wider than its frame', `<div style="${EDGE};width:300px;overflow:hidden;border-radius:99px">${field('display:block;width:100%;padding:0 16px')}</div>`, []],
    ['a little higher than its frame', `<div style="${EDGE};width:300px;height:20px;display:flex;align-items:center">${field('flex:1')}</div>`, []],
    ...[['left', 100], ['right', 100], ['top', 10], ['bottom', 10]].map(([side, by]) => [`far past the ${side} edge of its frame`, `<div style="${EDGE};width:250px">${field(`display:block;width:240px;position:relative;${side}:-${by}px`)}</div>`, ['invisible control: input[q]']]),
    ['in a card', `<div style="${EDGE};width:400px;padding:16px"><p style="margin:0 0 16px">Name</p>${field('width:100%')}</div>`, ['invisible control: input[q]']],
    ['somewhere in a bar', `<div style="${FRAME};${EDGE}">${button}${field('width:120px')}</div>`, ['invisible control: input[q]']],
    ['in a frame in a card without one', `<div style="${EDGE};width:400px;padding:16px"><div style="${FRAME};width:auto">${field('flex:1')}</div></div>`, ['invisible control: input[q]']],
] as [string, string, string[]][]) {
    test(`a field ${what}`, async ({ page }) => {
        await page.setContent(`<!doctype html><title>Fields</title><main style="padding:24px">${html}</main>`);
        await expect(page.locator('input')).toHaveCount(1);
        expect(await look(page)).toEqual(said);
    });
}

test('each field is told of by itself', async ({ page }) => {
    await page.setContent(`<!doctype html><title>Fields</title><main style="padding:24px"><div style="${FRAME};${EDGE}">${field('flex:1', 'from')}${field('flex:1', 'to')}</div><textarea style="${BARE}"></textarea></main>`);
    // Two in one frame of which neither is most: nothing shows where the one ends.
    expect(await look(page)).toEqual(['invisible control: input[from]', 'invisible control: input[to]', 'invisible control: textarea']);
});

const SAYS = (count: number, first: string): string[] => [`no skin: ${count} --ui token(s) this page is drawn with are not set, first ${first}. `
    + 'Do not define them on the page, link the skin: extend a theme layout, or include partials/head/base-head.html.twig in the head'];
const CARD = '.card{padding:var(--ui-space-4);color:var(--ui-text-primary)}';

// tk-guard-layout-without-skin: a page linked no skin and set the one token the check named, by hand; every control on it stayed bare.
for (const [what, css, said] of [
    ['no token at all', '.card{padding:16px}', []],
    ['tokens, and no skin', CARD, SAYS(3, '--ui-space-4')],
    ['the token the check named, set by hand', `:root{--ui-surface-page:#fff}${CARD}`, SAYS(2, '--ui-space-4')],
    ['a skin', `:root{--ui-surface-page:#fff;--ui-space-4:16px;--ui-text-primary:#111}${CARD}`, []],
    ['a skin on the body', `body{--ui-space-4:16px;--ui-text-primary:#111}:root{--ui-surface-page:#fff}${CARD}`, []],
    ['a token with a value to fall back to', ':root{--ui-surface-page:#fff}.card{padding:var(--ui-space-4, 16px);color:var(--ui-text-primary, var(--ui-ink))}', []],
    ['a sum to fall back to, with a token in it', ':root{--ui-surface-page:#fff}.card{padding:var(--ui-space-4, calc(4px * (1 + 1) + var(--ui-gap)))}', []],
    ['one after such', ':root{--ui-surface-page:#fff}.card{padding:var(--ui-space-4, calc(4px * 4)) var(--ui-space-6)}', SAYS(1, '--ui-space-6')],
    ['a token in a rule for nothing on the page', ':root{--ui-surface-page:#fff}.table{padding:var(--ui-space-4)}', []],
    ['a token in a rule for something hidden', ':root{--ui-surface-page:#fff}.menu{padding:var(--ui-space-4)}', []],
    ['a token made of one that is not there', ':root{--ui-surface-page:#fff;--ui-a:var(--ui-b)}.card{padding:16px}', []],
    ['a token used in a media query and a layer', `:root{--ui-surface-page:#fff}@layer ui{@media (min-width:1px){${CARD}}}`, SAYS(2, '--ui-space-4')],
    ['a token of a pseudo-element', ':root{--ui-surface-page:#fff}.card::before{content:"";color:var(--ui-text-muted)}', SAYS(1, '--ui-text-muted')],
    ['a token a pseudo-element sets for itself', ':root{--ui-surface-page:#fff}.card::before{--ui-ink:#111;content:"x";color:var(--ui-ink)}', []],
    ['a token of a pseudo-element with no content', ':root{--ui-surface-page:#fff}.card::before{color:var(--ui-text-muted)}', []],
    ['a token in a declaration another one overrides', ':root{--ui-surface-page:#fff}.card{padding:var(--ui-gap)}.card{padding:16px}', []],
    ['a token in one that overrides another', ':root{--ui-surface-page:#fff}.card{padding:16px}.card{padding:var(--ui-gap)}', SAYS(1, '--ui-gap')],
    ['a token in a part of a shorthand that stays', ':root{--ui-surface-page:#fff}.card{padding:var(--ui-gap)}.card{padding-left:16px}', SAYS(1, '--ui-gap')],
    ['a width below the least one', ':root{--ui-surface-page:#fff}.card{min-width:100px;width:var(--ui-width)}', SAYS(1, '--ui-width')],
    ['two tokens in one declaration', ':root{--ui-surface-page:#fff}.card{padding:var(--ui-a) var(--ui-b)}', SAYS(2, '--ui-a')],
    ['two of two kinds', ':root{--ui-surface-page:#fff}.card{border:var(--ui-width) solid var(--ui-colour)}', SAYS(2, '--ui-colour')],
    ['two in one that is overridden', ':root{--ui-surface-page:#fff}.card{padding:var(--ui-a) var(--ui-b)}main .card{padding:16px}', []],
    ['two of which the skin has one', ':root{--ui-surface-page:#fff;--ui-a:4px}.card{padding:var(--ui-a) var(--ui-b)}', SAYS(1, '--ui-b')],
    ['a font of four', ':root{--ui-surface-page:#fff}.card{font:var(--ui-w) var(--ui-s)/var(--ui-l) var(--ui-f)}', SAYS(4, '--ui-f')],
    ['one overridden and one not in one rule', ':root{--ui-surface-page:#fff}.card{color:var(--ui-ink);padding:var(--ui-gap)}main .card{color:#111}', SAYS(1, '--ui-gap')],
    ['one that wins as important', ':root{--ui-surface-page:#fff}.card{color:var(--ui-ink)!important}main .card{color:#111}', SAYS(1, '--ui-ink')],
    ['one after a semicolon in a value', ':root{--ui-surface-page:#fff}.card{--a:";";background:url(data:image/gif;base64,R0lGODlhAQABAAAAACw=) var(--ui-x);color:#111}', SAYS(1, '--ui-x')],
    ['a text that shows how one is used', ':root{--ui-surface-page:#fff}.card::before{content:"var(--ui-gap)"}', []],
    ['an address with one in it', ':root{--ui-surface-page:#fff}.card{background:url("data:,var(--ui-gap)")}', []],
    ['a text with a declaration in it, kept for later', ':root{--ui-surface-page:#fff}.card{--a:"x;color:var(--ui-ink)";color:#111}', []],
    ['a token for print alone', ':root{--ui-surface-page:#fff}@media print{:root{--ui-gap:1cm}.card{padding:var(--ui-gap)}}', []],
    ['a token for a browser that is not this one', ':root{--ui-surface-page:#fff}@supports (nothing: such){.card{padding:var(--ui-gap)}}', []],
    ['a token under a pointer alone', ':root{--ui-surface-page:#fff}.card:hover{color:var(--ui-accent)}', []],
    ['a token of what changes slowly', ':root{--ui-surface-page:#fff}.card{transition:all 9s;color:var(--ui-ink)}', SAYS(1, '--ui-ink')],
    ...[['a colour', 'background:var(--ui-x)'], ['a border', 'border:var(--ui-x)'], ['the colour of a border', 'border:1px solid var(--ui-x)'], ['a style of a border', 'border-style:var(--ui-x)'], ['a corner', 'border-radius:var(--ui-x)'],
        ['a shadow', 'box-shadow:var(--ui-x)'], ['a font', 'font-family:var(--ui-x)'], ['a font with its size', 'font:var(--ui-x)'], ['a weight', 'font-weight:var(--ui-x)'], ['a height of a line', 'line-height:var(--ui-x)'],
        ['a layer', 'position:relative;z-index:var(--ui-x)'], ['an opacity', 'opacity:var(--ui-x)'], ['parts of a colour', 'color:rgba(var(--ui-x), .5)'], ['a part of a sum', 'padding:calc(var(--ui-x) * 2)'], ['a picture', 'background-image:var(--ui-x)'],
        ['a turn', 'transform:var(--ui-x)'], ['a blur', 'filter:var(--ui-x)'], ['columns', 'display:grid;grid-template-columns:var(--ui-x) 1fr'], ['a mixed colour', 'background:color-mix(in srgb, var(--ui-x) 40%, white)']]
        .map(([kind, css]) => [`a token for ${kind}`, `:root{--ui-surface-page:#fff}.card{${css}}`, SAYS(1, '--ui-x')]),
] as [string, string, string[]][]) {
    test(`a page styled with ${what}`, async ({ page }) => {
        await page.setContent(`<!doctype html><title>Skin</title><style>${css}</style><main style="padding:24px"><div class="card">Card</div><div class="menu" hidden>Menu</div></main>`);
        const before = await page.locator('.card').evaluate((card) => getComputedStyle(card).color + getComputedStyle(card).padding);
        const rules = await page.evaluate(() => Array.from(document.styleSheets[0].cssRules).map((rule) => rule.cssText).join());
        expect(await look(page)).toEqual(said);
        // What it tried is gone from the page.
        expect(await page.locator('.card').evaluate((card) => getComputedStyle(card).color + getComputedStyle(card).padding)).toBe(before);
        expect(await page.evaluate(() => document.adoptedStyleSheets.length)).toBe(0);
        expect(await page.evaluate(() => Array.from(document.styleSheets[0].cssRules).map((rule) => rule.cssText).join())).toBe(rules);
    });
}
