// @ts-check
const { test, expect } = require('@playwright/test');

/*
 * Version history, driven the way a person drives it.
 *
 * The restore is the reason this is a browser test rather than only a PHP
 * one: the database was correct and the FORM was not. Restoring left the
 * pre-restore values sitting in the form above, so the next "Save changes"
 * wrote them back and silently undid the restore the user had just watched
 * succeed. A feature test cannot see that, because it never renders the form
 * the restore left behind.
 */

const EDIT = '/admin/publisher/c/article/1/edit';

/*
 * Click save and wait for the write to land.
 *
 * ⚠️ NOT `expect(getByText('Saved'))`. The History table has a column headed
 * "Saved", so that assertion passed instantly against the header while the
 * save was still in flight — a test that waited for nothing and then measured
 * a count that had not changed yet.
 */
async function save(page) {
    await Promise.all([
        // `livewire`, not `/livewire/`: the endpoint is hash-obfuscated in
        // this app — `/livewire-d936e517/update` — so the slashed form never
        // matched and the wait timed out instead of waiting.
        page.waitForResponse((r) => r.url().includes('livewire') && r.request().method() === 'POST'),
        page.getByRole('button', { name: 'Save changes' }).click(),
    ]);
}

async function openHistory(page) {
    await page.goto(EDIT);
    await showHistory(page);
}

async function showHistory(page) {
    // The relation manager is a lazy Livewire component below the fold, so
    // it never mounts at 1280x720 unless something scrolls.
    await page.getByRole('button', { name: 'Save changes' }).scrollIntoViewIfNeeded();
    await page.mouse.wheel(0, 1200);
    // The sidebar's "Stock and history" link is visible before this lazy component mounts.
    await expect(page.getByRole('heading', { name: 'History', exact: true })).toBeVisible();
}

test.describe('revisions', () => {
    test('shows a version for the entry as it stands', async ({ page }) => {
        await openHistory(page);

        await expect(page.getByRole('button', { name: 'Restore' }).first()).toBeVisible();
    });

    test('records a new version when the entry is edited', async ({ page }) => {
        await openHistory(page);
        const before = await page.getByRole('button', { name: 'Restore' }).count();

        await page.getByLabel('Title').fill('Edited in a browser');
        await save(page);

        await openHistory(page);

        expect(await page.getByRole('button', { name: 'Restore' }).count()).toBe(before + 1);
        await expect(page.getByText('Edited in a browser').first()).toBeVisible();
    });

    test('shows the new version under the form without a reload', async ({ page }) => {
        /*
         * ⚠️ THE TEST ABOVE RELOADS BEFORE IT COUNTS, AND THAT IS WHAT HID THIS. The History is its own
         * Livewire component, so a save recorded its version and the table under the form went on listing
         * the old ones until the page was reloaded. Found by the alpha's local smoke test.
         *
         * By row rather than by count: the table shows ten versions a page, so once an entry has ten the
         * count stops moving whether or not the table redrew.
         *
         * ⚠️ A TITLE NO EARLIER ATTEMPT WROTE. With a fixed title, a retry opened the History already holding
         * the first attempt's row and passed with the fix reverted — CI retries, so that is a green run.
         */
        const title = `Seen without a reload ${Date.now()}`;
        await openHistory(page);

        await page.getByLabel('Title').fill(title);
        await save(page);

        await expect(page.getByRole('row', { name: title })).toBeVisible();
    });

    test('restoring puts the value back IN THE FORM, not only in the database', async ({ page }) => {
        await page.goto(EDIT);
        await page.getByLabel('Title').fill('Before restore');
        await save(page);

        await page.getByLabel('Title').fill('After restore');
        await save(page);

        await openHistory(page);

        // The second row is the "Before restore" version.
        await page.getByRole('row', { name: /Before restore/ }).getByRole('button', { name: 'Restore' }).first().click();
        await page.getByRole('button', { name: 'Confirm' }).click();

        // ⚠️ The assertion that matters. Without the redirect the form still
        // held "After restore", and saving would have undone the restore.
        await expect(page.getByLabel('Title')).toHaveValue('Before restore');
    });

    test('keeps the versions that came after the one restored', async ({ page }) => {
        await openHistory(page);
        const before = await page.getByRole('button', { name: 'Restore' }).count();

        await page.getByRole('button', { name: 'Restore' }).nth(1).click();
        // Restore redirects to the same URL. Wait for that navigation before opening the lazy History.
        await Promise.all([
            page.waitForEvent('framenavigated', frame => frame === page.mainFrame() && new URL(frame.url()).pathname === EDIT),
            page.getByRole('button', { name: 'Confirm' }).click(),
        ]);

        await showHistory(page);

        // Restoring ADDS a version. Rewriting history would make "what did
        // this say last Tuesday" unanswerable, which is the whole point.
        expect(await page.getByRole('button', { name: 'Restore' }).count()).toBe(before + 1);
    });

    test('offers no way to delete a version', async ({ page }) => {
        await openHistory(page);

        // Erasure goes through redactField(), which replaces a value in place
        // so the history of WHAT CHANGED WHEN survives an erasure of WHAT IT
        // SAID (ADR-020). Deleting a revision destroys both.
        await expect(page.getByRole('button', { name: 'Delete selected' })).toHaveCount(0);
    });
});
