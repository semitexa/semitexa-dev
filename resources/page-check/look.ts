import type { Page } from '@playwright/test';

/** What a person sees on a page and axe does not, for page-check.spec.ts: one line per finding. */
export async function look(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const found: string[] = [];
        // Only a page styled with the --ui tokens needs the skin that declares them. Asked of what is drawn with
        // each, not of one token: a page that linked no skin and set --ui-surface-page by hand was let through,
        // its controls with no padding, border or colour of theirs (guard, 2026-11-08).
        const everywhere = getComputedStyle(document.documentElement);
        const isSet = (style: CSSStyleDeclaration, token: string): boolean => style.getPropertyValue(token).trim() !== '';
        // The tokens a value cannot do without: one with a fallback, and what stands in the fallback, is left out.
        const needed = (value: string): string[] => {
            const tokens: string[] = [];
            const use = /var\(\s*(--[\w-]+)\s*([,)])/g;
            for (let m = use.exec(value); m !== null; m = use.exec(value)) {
                if (m[2] === ')') {
                    if (m[1].startsWith('--ui-')) tokens.push(m[1]);
                    continue;
                }
                for (let open = 1; open > 0 && use.lastIndex < value.length; use.lastIndex++) {
                    open += value[use.lastIndex] === '(' ? 1 : value[use.lastIndex] === ')' ? -1 : 0;
                }
            }
            return tokens;
        };
        let usesTokens = false;
        const unset = new Set<string>();
        const read = (rules: CSSRuleList): void => {
            for (const rule of Array.from(rules) as (CSSStyleRule & CSSGroupingRule)[]) {
                usesTokens ||= rule.cssText.includes('var(--ui-');
                // A token made of another is drawn with once something uses it.
                const drawnWith = (rule.selectorText === undefined ? '' : rule.style.cssText).split(';').filter((declaration) => !declaration.trim().startsWith('--'));
                for (const token of needed(drawnWith.join(';'))) {
                    if (unset.has(token) || isSet(everywhere, token)) continue;
                    let drawn: Element[] = [];
                    try {
                        drawn = Array.from(document.querySelectorAll(rule.selectorText.replace(/::[\w-]+(\([^)]*\))?/g, '')));
                    } catch { /* a selector with nothing before its pseudo-element */ }
                    if (drawn.some((el) => el.getClientRects().length > 0 && !isSet(getComputedStyle(el), token))) unset.add(token);
                }
                if (rule.cssRules !== undefined && rule.cssRules.length > 0) read(rule.cssRules);
            }
        };
        for (const sheet of Array.from(document.styleSheets)) {
            try {
                read(sheet.cssRules);
            } catch { /* a sheet from another origin cannot be read */ }
        }
        if (usesTokens && !isSet(everywhere, '--ui-surface-page')) unset.add('--ui-surface-page');
        if (unset.size > 0) {
            found.push(`no skin: ${unset.size} --ui token(s) this page is drawn with are not set, first ${Array.from(unset).sort()[0]}. `
                + 'Do not define them on the page, link the skin: extend a theme layout, or include partials/head/base-head.html.twig in the head');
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
