// @ts-check

/**
 * Filament's revealable password component loads asynchronously. In 5.10.1 the input already has
 * type=password before Alpine and wire:model initialize, so filling it immediately can be overwritten by
 * hydration. Wait for the real component, rather than a delay or a retry of an invalid sign-in.
 * @param {import('@playwright/test').Page} page
 */
async function waitForAdminPassword(page) {
    await page.waitForFunction(adminPasswordReady);
}

// This predicate runs in the browser, both before and after the controlled script delay.
function adminPasswordReady() {
    const input = document.querySelector('input[type="password"]');
    const wrapper = input?.closest('[x-data]');
    const alpine = /** @type {any} */ (window).Alpine;

    return Boolean(wrapper && alpine && typeof alpine.$data(wrapper).isPasswordRevealed === 'boolean');
}

/** @param {import('@playwright/test').Page} page */
function staffThrottleToast(page) {
    return page.getByText('Too many login attempts', { exact: true }).first();
}

/**
 * Classify the normal staff setup response while a short-lived refusal is visible.
 * @param {import('@playwright/test').Page} page
 * @param {import('@playwright/test').TestInfo} testInfo
 */
async function submitStaffSetupSignIn(page, testInfo) {
    const statuses = [];
    const recordStatus = (response) => {
        if (statuses.length < 16 && response.request().method() === 'POST'
            && /\/livewire(?:-[^/]+)?\/update$/.test(new URL(response.url()).pathname)) {
            statuses.push(response.status());
        }
    };
    page.on('response', recordStatus);

    try {
        const timeout = 30_000;
        const result = Promise.any([
            page.waitForURL((url) => url.pathname.startsWith('/admin/') && !url.pathname.endsWith('/login'), { timeout })
                .then(() => 'signed-in'),
            staffThrottleToast(page).waitFor({ timeout }).then(() => 'throttled'),
            page.getByText('These credentials do not match our records.', { exact: true }).first()
                .waitFor({ timeout }).then(() => 'rejected'),
        ]).catch(() => 'no-completion');
        await page.locator('form').getByRole('button', { name: 'Sign in' }).click();
        const outcome = await result;

        if (outcome !== 'signed-in') {
            await testInfo.attach('staff-setup-sign-in', {
                contentType: 'application/json',
                body: Buffer.from(JSON.stringify({ outcome, update_statuses: statuses })),
            });
            throw new Error('Staff setup sign-in: ' + outcome);
        }
    } finally {
        page.off('response', recordStatus);
    }
}

/**
 * One last-observed phase per authentication request, in start order. An empty
 * list means no matching request was observed. A start alone does not prove
 * the server received it. Never attach the request or its failure details.
 * @param {import('@playwright/test').Page} page
 */
function observeAuthentication(page) {
    const { requestCallsMethod } = require('./select-control');
    const requests = new WeakMap();
    const authentication_requests = [];
    const update_statuses = [];
    const started = (request) => {
        if (authentication_requests.length >= 16 || !requestCallsMethod(request, 'authenticate')) return;
        const entry = { phase: 'started' };
        requests.set(request, entry);
        authentication_requests.push(entry);
    };
    const response = (reply) => {
        const entry = requests.get(reply.request());
        if (!entry || entry.status !== undefined) return;
        if (entry.phase === 'started') entry.phase = 'headers';
        entry.status = reply.status();
        // Keep the original response-order list for existing reports.
        update_statuses.push(entry.status);
    };
    const end = (phase) => (request) => {
        const entry = requests.get(request);
        if (entry) entry.phase = phase;
    };
    const finished = end('finished');
    const failed = end('failed');
    page.on('request', started);
    page.on('response', response);
    page.on('requestfinished', finished);
    page.on('requestfailed', failed);
    return () => {
        page.off('request', started);
        page.off('response', response);
        page.off('requestfinished', finished);
        page.off('requestfailed', failed);
        return { authentication_requests, update_statuses };
    };
}

module.exports = { observeAuthentication, adminPasswordReady, waitForAdminPassword, staffThrottleToast, submitStaffSetupSignIn };
