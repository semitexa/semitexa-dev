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
    ['with a fill', field('background:#eee'), []],
    ['with neither', field(), ['invisible control: input[q]']],
    ['with an edge nobody can see', field('border:1px solid transparent'), ['invisible control: input[q]']],
    ['that is not shown', `<div hidden>${field()}</div>`, []],
    ['and its button in one frame', `<div style="${FRAME};${EDGE}">${field('flex:1')}${button}</div>`, []],
    ['in a wrapper in such a frame', `<div style="${FRAME};${EDGE}"><span style="flex:1;display:flex">${field('flex:1')}</span>${button}</div>`, []],
    ['in a frame with no edge at a side', `<div style="${FRAME};${EDGE};border-left:0">${field('flex:1')}${button}</div>`, ['invisible control: input[q]']],
    ['in a frame nobody can see', `<div style="${FRAME};border:1px solid transparent">${field('flex:1')}${button}</div>`, ['invisible control: input[q]']],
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
