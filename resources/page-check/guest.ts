import type { Page } from '@playwright/test';
import { scrubUrl } from './sign-in';

/**
 * What a guest got at an address of a page behind a sign-in, as GuestAnswer reads it: `sent` is where the server's own
 * redirects ended and answered, `landed` where they are then, which a script of the page may have changed.
 */
export type GuestView = { status: number; html: boolean; empty: boolean; trace: boolean; sent: string; landed: string; findings: string[]; stylesheets: string[] };

/** A file of the server's code and a line in it, as a stack trace (`x.php(12)`), a log (`x.php:12`) and PHP itself (`x.php on line 12`) write it. */
export function namesCodeOfTheServer(body: string): boolean {
    return /[\w-]\.php(?:<\/b>)?(?:\(\d+\)|:\d+| on line (?:<b>)?\d+)/.test(body);
}

/** Opens the page as somebody who never signed in: nothing is looked at but how they are met. */
export async function meetGuest(page: Page, opened: URL): Promise<GuestView> {
    const response = await page.goto(opened.href, { waitUntil: 'load' });
    // A page that sends them on by its own script does it by now.
    await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => undefined);
    // The browser forgets the answer of a page whose script has moved on: what they see by then is read instead.
    const body = response === null ? '' : await response.text().catch(() => page.content());
    // No query: a sign-in is asked to bring them back, and that is not worth telling apart.
    const at = (url: string): string => {
        const { origin, pathname } = new URL(url);

        return scrubUrl(origin === opened.origin ? pathname : origin + pathname, opened.pathname);
    };

    return {
        status: response?.status() ?? 0,
        html: (response?.headers()['content-type'] ?? '').includes('text/html'),
        empty: body.trim() === '',
        trace: namesCodeOfTheServer(body),
        sent: at(response?.url() ?? opened.href),
        landed: at(page.url()),
        findings: [],
        stylesheets: [],
    };
}
