/**
 * The page in the mode it is opened for. A page of Semitexa names its mode on <html>, and its script takes the one that
 * the signed-in account or this browser has kept, or goes by the hour: both openings showed one mode then, and the other
 * was never looked at (tk-verify-sees-one-mode-twice-with-an-account-theme). What a script says is put right before it is
 * painted, and kept for the result. What the server's own HTML says is the site's: such a page has one mode, also when
 * its script says the same once more.
 */
export function keepMode(mode: string): void {
    const seen = window as unknown as { __chosenMode?: string };
    let byScript = false;
    let left = 50; // a script that puts its own back at once would never let the page load
    new MutationObserver((changes) => {
        const root = document.documentElement;
        const said = root.getAttribute('data-skin-mode');
        byScript ||= changes.some((change) => change.target === root && change.attributeName === 'data-skin-mode' && change.oldValue !== said);
        if (!byScript || (said !== 'light' && said !== 'dark')) return;
        const put = (write: () => void): void => { if (left-- > 0) write(); };
        if (said !== mode) put(() => {
            seen.__chosenMode = said;
            root.setAttribute('data-skin-mode', mode);
        });
        if (root.hasAttribute('data-mode') && root.getAttribute('data-mode') !== mode) put(() => root.setAttribute('data-mode', mode));
        if (root.style.colorScheme !== '' && root.style.colorScheme !== mode) put(() => { root.style.colorScheme = mode; });
    }).observe(document, { attributes: true, attributeOldValue: true, attributeFilter: ['data-skin-mode', 'data-mode', 'style'], subtree: true });
}
