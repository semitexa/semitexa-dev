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
        type Place = { el: Element; pseudo: string | null };
        type Use = { tokens: string[]; longhands: string[] };
        const asked: { rule: CSSStyleRule; uses: Use[]; places: Place[] }[] = [];
        const blank = document.createElement('i').style;
        const longhandsOf = (property: string): string[] => {
            blank.cssText = `${property}:initial`;
            return Array.from(blank);
        };
        const read = (rules: CSSRuleList): void => {
            for (const rule of Array.from(rules) as (CSSStyleRule & CSSGroupingRule)[]) {
                usesTokens ||= rule.cssText.includes('var(--ui-');
                const uses: Use[] = [];
                // A token made of another is drawn with once something uses it. What a text or an address says is no value.
                const said = rule.selectorText === undefined ? '' : rule.style.cssText.replace(/"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'|url\([^)"']*\)/g, '""');
                for (const [, property, value] of said.matchAll(/(?<=^|;)\s*(?!--)([\w-]+)\s*:([^;]*)/g)) {
                    const tokens = needed(value).filter((token) => !isSet(everywhere, token));
                    // Not seen: a shorthand of which the same rule sets one side again. The browser gives it back without the token's name.
                    if (tokens.length > 0) uses.push({ tokens, longhands: longhandsOf(property) });
                }
                if (uses.length > 0) {
                    const pseudos = [null, ...(rule.selectorText.match(/::[\w-]+(\([^)]*\))?/g) ?? [])];
                    let matched: Element[] = [];
                    try {
                        matched = Array.from(document.querySelectorAll(rule.selectorText.replace(/::[\w-]+(\([^)]*\))?/g, '')));
                    } catch { /* a selector with nothing before its pseudo-element */ }
                    asked.push({ rule, uses, places: matched.filter((el) => el.getClientRects().length > 0).flatMap((el) => pseudos.map((pseudo) => ({ el, pseudo }))) });
                }
                if (rule.cssRules !== undefined && rule.cssRules.length > 0) read(rule.cssRules);
            }
        };
        // A rule that names a token is not yet a page drawn with it: the rule may be for print, or another one may win.
        // So the same rule is put after it with one value and then with another, and where that is seen, it is drawn.
        // Two values may be seen as one, such as widths below a min-width: what is there without them is looked at too.
        const PAIRS = [['7px', '9px'], ['rgb(1, 2, 3)', 'rgb(4, 5, 6)'], ['0.3', '0.6'], ['3', '5'], ['serif', 'monospace'], ['dotted', 'dashed'], ['1px 2px 3px rgb(1, 2, 3)', '4px 5px 6px rgb(1, 2, 3)'],
            ['none', 'linear-gradient(rgb(1, 2, 3), rgb(4, 5, 6))'], ['scale(0.3)', 'scale(0.6)'], ['blur(3px)', 'blur(5px)'], ['"a"', '"b"'], ['block', 'flex'], ['underline', 'overline'], ['uppercase', 'lowercase'], ['left', 'right']];
        const pairs = new Map<string, string[] | undefined>();
        const pairOf = (longhand: string): string[] | undefined => {
            if (!pairs.has(longhand)) pairs.set(longhand, PAIRS.find((pair) => pair.every((value) => CSS.supports(longhand, value))));
            return pairs.get(longhand);
        };
        const drawn = ({ el, pseudo }: Place, longhands: string[]): string => {
            const style = getComputedStyle(el, pseudo);
            // A ::before with no content is not made, whatever else it says.
            return /^::(before|after)$/.test(pseudo ?? '') && style.content === 'none' ? '' : longhands.map((longhand) => style.getPropertyValue(longhand)).join('\n');
        };
        const unset = new Set<string>();
        const ask = ({ rule, uses, places }: (typeof asked)[number]): void => {
            const open = uses.map(({ tokens, longhands }) => ({ longhands, at: places.map((place) => ({ place, missing: tokens.filter((token) => !isSet(getComputedStyle(place.el, place.pseudo), token)) })).filter(({ missing }) => missing.length > 0) }));
            if (open.every(({ at }) => at.length === 0)) return;
            const parent = (rule.parentRule ?? rule.parentStyleSheet) as CSSGroupingRule;
            const after = Array.from(parent.cssRules).indexOf(rule) + 1;
            const seen = [-1, 0, 1].map((which) => {
                const values = (which < 0 ? [] : uses).flatMap(({ longhands }) => longhands).filter((longhand) => pairOf(longhand) !== undefined)
                    .map((longhand) => `${longhand}:${pairOf(longhand)?.[which]}${rule.style.getPropertyPriority(longhand) === '' ? '' : '!important'}`);
                parent.insertRule(`${rule.selectorText}{${values.join(';')}}`, after);
                try {
                    return open.map(({ longhands, at }) => at.map(({ place }) => drawn(place, longhands)));
                } finally {
                    parent.deleteRule(after);
                }
            });
            open.forEach(({ at }, use) => at.forEach(({ missing }, i) => {
                if (new Set(seen.map((as) => as[use][i])).size > 1) missing.forEach((token) => unset.add(token));
            }));
        };
        for (const sheet of Array.from(document.styleSheets)) {
            try {
                read(sheet.cssRules);
            } catch { /* a sheet from another origin cannot be read */ }
        }
        // A transition would show the old value first, and go on after the rule is gone.
        const still = new CSSStyleSheet();
        still.replaceSync('*,*::before,*::after{transition:none!important}');
        document.adoptedStyleSheets = [...document.adoptedStyleSheets, still];
        try {
            asked.forEach(ask);
        } finally {
            document.documentElement.getBoundingClientRect();
            document.adoptedStyleSheets = document.adoptedStyleSheets.filter((sheet) => sheet !== still);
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
