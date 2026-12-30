import { expect, test, type Browser } from '@playwright/test';
import { keepMode } from '../../resources/page-check/mode';

/** What a page shows when it is opened for one mode (resources/page-check/mode.ts). */
async function opened(browser: Browser, mode: 'light' | 'dark', html: string): Promise<{ shown: string | null; chosen: string | null; writes: number }> {
    const context = await browser.newContext({ colorScheme: mode });
    try {
        await context.addInitScript(keepMode, mode);
        const page = await context.newPage();
        await page.route('http://mode.test/', (route) => route.fulfill({ contentType: 'text/html', body: `<!doctype html>${html}` }));
        await page.goto('http://mode.test/');
        await page.waitForTimeout(100);

        return await page.evaluate(() => ({
            shown: document.documentElement.getAttribute('data-skin-mode'),
            chosen: (window as unknown as { __chosenMode?: string }).__chosenMode ?? null,
            writes: (window as unknown as { writes?: number }).writes ?? 0,
        }));
    } finally {
        await context.close();
    }
}
const says = (mode: string) => `<script>document.documentElement.setAttribute('data-skin-mode', '${mode}')</script>`;

test('a mode that a script chose gives way to the one looked at', async ({ browser }) => {
    expect(await opened(browser, 'dark', `<html>${says('light')}`)).toMatchObject({ shown: 'dark', chosen: 'light' });
    expect(await opened(browser, 'dark', `<html data-skin-mode="dark">${says('light')}`)).toMatchObject({ shown: 'dark', chosen: 'light' });
});

test('a mode that the server names stays, also when a script says it once more', async ({ browser }) => {
    expect(await opened(browser, 'dark', '<html data-skin-mode="light">')).toMatchObject({ shown: 'light', chosen: null });
    expect(await opened(browser, 'dark', `<html data-skin-mode="light">${says('light')}`)).toMatchObject({ shown: 'light', chosen: null });
});

test('a script that puts its own back is given way to in the end', async ({ browser }) => {
    const back = `<html data-mode="dark"><script>
        const root = document.documentElement; window.writes = 0;
        new MutationObserver(() => { if (root.getAttribute('data-mode') !== 'dark') { window.writes++; root.setAttribute('data-mode', 'dark'); } }).observe(root, { attributes: true });
    </script>${says('light')}`;

    expect(await opened(browser, 'light', back)).toMatchObject({ shown: 'light', writes: 50 });
});
