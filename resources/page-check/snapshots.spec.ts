import { test, expect } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { hostRules, pagesOf } from './pages';
import { file, filed, inWords, take, type Side } from './snapshots';

/**
 * Pictures of the pages a change shows on, in light and dark, before it and after it, and what differs between them
 * (tk-preview-visual-snapshots). Run by bin/semitexa preview:snapshots in the e2e-runner, once for each side, because
 * one tenant's host name leads to one server in one browser. SNAPSHOT_OUT/index.json says what there is.
 */
const base = process.env.SNAPSHOT_URL || process.env.PLAYWRIGHT_PUBLIC_URL || process.env.PLAYWRIGHT_BASE_URL || 'http://localhost:9502';
const side: Side = process.env.SNAPSHOT_SIDE === 'before' ? 'before' : 'after';
const out = process.env.SNAPSHOT_OUT ?? '';
// With none named, those that were taken before.
const entries = pagesOf(process.env.SNAPSHOT_PAGES || filed(out).map(({ path, host }) => `${path}\t${host}`).join('\n'), base);
const rules = hostRules(entries, base);
if (rules.length > 0) test.use({ launchOptions: { args: rules } });
if (out !== '') mkdirSync(out, { recursive: true });

test('there are pages to take', () => {
    expect(out, 'SNAPSHOT_OUT names where the pictures go').not.toBe('');
    expect(entries.length, 'SNAPSHOT_PAGES names at least one page').toBeGreaterThan(0);
});

for (const entry of entries) {
    test(`${side} ${entry.path}${entry.host !== '' ? ` on ${entry.host}` : ''}`, async ({ browser }) => {
        const shots = await take(browser, entry, side, base, out);
        const seen = await file(browser, entry, out);
        if (side === 'after') console.log(inWords(seen));
        // A page that answers with an error has its picture and is said to be one; what differs is no failure.
        expect([shots.light, shots.dark].filter((shot) => shot.picture === undefined).map((shot) => shot.note), 'a picture in both modes').toEqual([]);
    });
}
