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
        // A colour with no alpha paints nothing, whatever it would be.
        const painted = (colour: string): boolean => !/^rgba\(.*, 0\)$|\/ 0\)$/.test(colour);
        const edge = (s: CSSStyleDeclaration, side: string): boolean => (parseFloat(s.getPropertyValue(`border-${side}-width`)) || 0) > 0
            && s.getPropertyValue(`border-${side}-style`) !== 'none' && painted(s.getPropertyValue(`border-${side}-color`));
        const visible = (el: Element): boolean => {
            const s = getComputedStyle(el);
            return edge(s, 'top') || painted(s.backgroundColor);
        };
        // A frame around a field, its button beside it or not, shows where to type too. A card around a form does
        // not, nor a bar with a field somewhere in it: the frame is hardly higher than the field, and mostly the field.
        const framed = (el: Element): boolean => {
            const field = el.getBoundingClientRect();
            const shown = getComputedStyle(el).visibility === 'visible';
            for (let at = el.parentElement; at !== null; at = at.parentElement) {
                const box = at.getBoundingClientRect();
                if (box.height > field.height + 48 || box.width > field.width * 2) return false;
                // Around the field, of which a fifth may stick out: a padding on a field as wide as its frame does that.
                const wide = Math.min(box.right, field.right) - Math.max(box.left, field.left);
                const high = Math.min(box.bottom, field.bottom) - Math.max(box.top, field.top);
                const s = getComputedStyle(at);
                if (wide >= field.width * 0.8 && high >= field.height * 0.8 && (s.visibility === 'visible' || !shown)
                    && ['top', 'right', 'bottom', 'left'].every((side) => edge(s, side))) return true;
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
