// @ts-check
const { expect } = require('@playwright/test');

/**
 * @param {import('@playwright/test').Page} page
 * @param {import('@playwright/test').Locator} opener
 */
async function expectEarlyEscape(page, opener) {
    await opener.focus();
    await page.keyboard.press('Tab');
    await expect(opener).not.toBeFocused();
    const next = await page.evaluateHandle(() => document.activeElement);
    await opener.focus();

    // Hold only the close request. A quick response would remove the stale
    // focus trap and could mask the problem before we press Tab.
    const isClose = request => (request.postData() ?? '').includes('unmountAction');
    let release;
    const pending = new Promise(resolve => { release = resolve; });
    await page.route(/\/livewire(?:-[^/]+)?\/update$/, async route => {
        if (isClose(route.request())) await pending;
        await route.continue();
    });

    try {
        const probe = await page.evaluateHandle(() => {
            const result = { armed: false, lateFocus: false };
            // Filament schedules the trap two frames after opening. Dispatch
            // on that same frame, before Alpine's delayed activation runs.
            window.addEventListener('x-modal-opened', () => {
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    const panel = document.querySelector('.fi-modal-window');
                    const alpine = /** @type {any} */ (window).Alpine;
                    result.armed = alpine.$data(panel).isTrapActive && !panel.contains(document.activeElement);
                    window.addEventListener('modal-closed', () => {
                        panel.addEventListener('focusin', () => { result.lateFocus = true; });
                    }, { once: true });
                    document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {
                        key: 'Escape', bubbles: true, cancelable: true,
                    }));
                }));
            }, { once: true });
            return result;
        });
        await Promise.all([page.waitForRequest(isClose), page.keyboard.press('Enter')]);
        await expect(page.locator('.fi-modal-window')).toBeHidden();
        expect(await probe.jsonValue()).toEqual({ armed: true, lateFocus: false });
        await expect(opener).toBeFocused();
        await page.keyboard.press('Tab');
        expect(await page.evaluate(el => el === document.activeElement, next)).toBe(true);
    } finally {
        release();
        await page.unrouteAll({ behavior: 'wait' });
    }

    // The unmount response can also replace the row containing the next control.
    await expect(page.locator('.fi-modal-window')).toHaveCount(0);
    expect(await page.evaluate(el => el === document.activeElement, next)).toBe(true);
}

module.exports = { expectEarlyEscape };
