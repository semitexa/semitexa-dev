import type { Page, Response } from '@playwright/test';
import { scrubUrl } from './sign-in';

/**
 * What a guest got at an address of a page behind a sign-in, as GuestAnswer reads it: `sent` is where the server's own
 * redirects ended and answered, `landed` where the last page they were given is from, to which a script of the first may
 * have sent them; `status` is the first one's answer and `ended` the last one's. `html`, `empty` and `trace` are of what they see at the end.
 */
export type GuestView = { status: number; ended: number; html: boolean; empty: boolean; trace: boolean; sent: string; landed: string; findings: string[]; stylesheets: string[] };

/** A file of the server's code and a line in it, as a stack trace (`x.php(12)`), a log (`x.php:12`) and PHP itself (`x.php on line 12`) write it. */
export function namesCodeOfTheServer(body: string): boolean {
    return /[\w-]\.php(?:<\/b>)?(?:\(\d+\)|:\d+| on line (?:<b>)?\d+)/.test(body);
}

/** Whether there is nothing on the page for a person: no word, and nothing to press or fill in. */
function isBlank(page: Page): Promise<boolean> {
    return page.evaluate(() => {
        const shown = (el: Element): boolean => el.getClientRects().length > 0 && getComputedStyle(el).visibility === 'visible';

        // The text of a body that is not drawn is given with all that is hidden in it.
        return !(shown(document.body) && document.body.innerText.trim() !== '')
            && !Array.from(document.querySelectorAll('a[href],button,input,select,textarea,iframe')).some(shown);
    });
}

/** Opens the page as somebody who never signed in: nothing is looked at but how they are met. */
export async function meetGuest(page: Page, opened: URL): Promise<GuestView> {
    let last: Response | null = null;
    page.on('response', (answer) => {
        if (answer.request().isNavigationRequest() && answer.frame() === page.mainFrame()) last = answer;
    });
    const response = await page.goto(opened.href, { waitUntil: 'load' });
    // A page that sends them on by its own script does it by now.
    await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => undefined);
    const ended = (last as Response | null) ?? response;
    // No query: a sign-in is asked to bring them back, and that is not worth telling apart.
    const at = (url: string): string => {
        const { origin, pathname } = new URL(url);

        return scrubUrl(origin === opened.origin ? pathname : origin + pathname, opened.pathname);
    };

    return {
        status: response?.status() ?? 0,
        ended: ended?.status() ?? 0,
        html: (ended?.headers()['content-type'] ?? '').includes('text/html'),
        empty: await isBlank(page),
        trace: namesCodeOfTheServer(await page.content()),
        sent: at(response?.url() ?? opened.href),
        landed: at(ended?.url() ?? opened.href),
        findings: [],
        stylesheets: [],
    };
}
