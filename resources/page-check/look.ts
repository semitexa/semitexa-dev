import type { Page } from '@playwright/test';

/** What a person sees on a page and axe does not, for page-check.spec.ts: one line per finding. */
export async function look(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const found: string[] = [];
        // Only a page styled with the --ui tokens needs the skin that declares them.
        let usesTokens = false;
        for (const sheet of Array.from(document.styleSheets)) {
            try {
                for (const rule of Array.from(sheet.cssRules)) {
                    if (rule.cssText.includes('var(--ui-')) { usesTokens = true; break; }
                }
            } catch { /* a sheet from another origin cannot be read */ }
            if (usesTokens) break;
        }
        if (usesTokens && getComputedStyle(document.documentElement).getPropertyValue('--ui-surface-page').trim() === '') {
            found.push('no skin: the page uses --ui tokens and --ui-surface-page is not set');
        }
        const edge = (s: CSSStyleDeclaration, side: string): boolean => (parseFloat(s.getPropertyValue(`border-${side}-width`)) || 0) > 0
            && s.getPropertyValue(`border-${side}-style`) !== 'none' && s.getPropertyValue(`border-${side}-color`) !== 'rgba(0, 0, 0, 0)';
        const visible = (el: Element): boolean => {
            const s = getComputedStyle(el);
            const fill = s.backgroundColor !== 'rgba(0, 0, 0, 0)' && s.backgroundColor !== 'transparent';
            return edge(s, 'top') || fill;
        };
        // A frame around a field and its button shows where to type too. A card around a form does not, nor a
        // bar with a field somewhere in it: the frame is hardly higher than the field, and mostly the field.
        const framed = (el: Element): boolean => {
            const field = el.getBoundingClientRect();
            for (let at = el.parentElement; at !== null; at = at.parentElement) {
                const box = at.getBoundingClientRect();
                if (box.height > field.height + 48 || box.width > field.width * 2) return false;
                const s = getComputedStyle(at);
                if (['top', 'right', 'bottom', 'left'].every((side) => edge(s, side))) return true;
            }
            return false;
        };
        // A field with no edge and no fill is where a person cannot see to type; a button
        // drawn as a link is a design choice, and its text is what shows.
        for (const el of Array.from(document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=submit]):not([type=button]):not([type=file]),textarea,select'))) {
            if ((el as HTMLElement).offsetParent !== null && !visible(el) && !framed(el)) {
                const name = el.getAttribute('name');
                found.push('invisible control: ' + el.tagName.toLowerCase() + (name ? '[' + name + ']' : ''));
            }
        }
        const text = document.querySelector('main')?.querySelector('h1,h2,p,form');
        if (text && text.getBoundingClientRect().left < 8) {
            found.push('text against the window edge');
        }
        return found;
    });
}
