// @ts-check
const { expect } = require('@playwright/test');

/**
 * @param {import('@playwright/test').Page} page
 * @param {import('@playwright/test').Locator} opener
 * @param {{item: import('@playwright/test').Locator, timing: string}} [menu]
 */
async function expectEarlyEscape(page, opener, menu) {
    const item = menu?.item;
    const waitForMenu = menu?.timing === 'after';
    await opener.focus();
    await page.keyboard.press('Tab');
    await expect(opener).not.toBeFocused();
    const next = await page.evaluateHandle(() => document.activeElement);
    await opener.focus();

    // Hold the close request. A quick response would remove the stale
    // focus trap and could mask the problem before we press Tab.
    const isClose = request => (request.postData() ?? '').includes('unmountAction');
    let release;
    const pending = new Promise(resolve => { release = resolve; });
    let allowMount;
    const menuClosed = new Promise(resolve => { allowMount = resolve; });
    await page.route(/\/livewire(?:-[^/]+)?\/update$/, async route => {
        if (waitForMenu && route.request().postData()?.includes('"mountAction"')) {
            await menuClosed;
        }
        if (isClose(route.request())) await pending;
        await route.continue();
    });

    try {
        // Check the menu both before the dialog listener runs and at Escape.
        // A fast fade must not let the "during" case pass without exercising the race.
        const menuExpanded = item && await opener.evaluateHandle(el => {
            const state = { expanded: null, atEscape: null };
            window.addEventListener('x-modal-opened', () => {
                state.expanded = el.getAttribute('aria-expanded');
                window.addEventListener('keydown', () => {
                    state.atEscape = el.getAttribute('aria-expanded');
                }, { once: true, capture: true });
            }, { once: true, capture: true });
            return state;
        });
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
        if (item) {
            await opener.press('Enter');
            await expect(item).toBeVisible();
            if (!waitForMenu) {
                // Keep the menu fading until the dialog opens, even with a slow response.
                await item.evaluate(el => el.closest('.fi-dropdown-panel').style.setProperty('transition-duration', '5s', 'important'));
            }
        }
        const open = async () => {
            await (item ?? opener).press('Enter');
            if (waitForMenu) {
                await expect(opener).toHaveAttribute('aria-expanded', 'false');
                allowMount();
            }
        };
        await Promise.all([page.waitForRequest(isClose), open()]);
        await expect(page.locator('.fi-modal-window')).toBeHidden();
        if (menuExpanded) expect(await menuExpanded.jsonValue()).toEqual({ expanded: String(!waitForMenu), atEscape: 'false' });
        expect(await probe.jsonValue()).toEqual({ armed: true, lateFocus: false });
        await expect(opener).toBeFocused();
        await page.keyboard.press('Tab');
        expect(await page.evaluate(el => el === document.activeElement, next)).toBe(true);
    } finally {
        allowMount();
        release();
        await page.unrouteAll({ behavior: 'wait' });
    }

    // The unmount response can also replace the row containing the next control.
    await expect(page.locator('.fi-modal-window')).toHaveCount(0);
    expect(await page.evaluate(el => el === document.activeElement, next)).toBe(true);
}

module.exports = { expectEarlyEscape };
