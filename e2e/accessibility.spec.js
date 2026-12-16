// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;

/*
 * Spike #12, the automatable half.
 *
 * Pillar three includes PHYSICAL accessibility, and the commitment is real
 * assistive-technology testing rather than a boilerplate conformance claim.
 * This file cannot make that claim on its own and does not try to.
 *
 * What it does: catch the WCAG violations a machine can see, on every page
 * shape the admin has, so regressions are caught continuously rather than at
 * an audit. What it cannot do: tell you whether the entry editor is usable
 * with a screen reader. That half is manual and stays open in #12.
 *
 * Scanning inherited Filament chrome is deliberate. ADR-018 asks how much
 * conformance is inherited versus built, and the answer only comes from
 * measuring what ships.
 */

const SITE = 'publisher';

/** WCAG 2.1 A and AA — the level the project is aiming at. */
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

const PAGES = [
    ['dashboard', `/admin/${SITE}`],
    ['entry list', `/admin/${SITE}/c/article`],
    // A media type's list is a grid of tiles, with buttons and images an article list has none of (ADR-042 decision 6).
    ['media list', `/admin/${SITE}/c/image`],
    ['entry create', `/admin/${SITE}/c/article/create`],
    ['entry edit', `/admin/${SITE}/c/article/1/edit`],
    ['related records', `/admin/${SITE}/c/article/1/related`],
    // ADR-040's admin half: core's one hand-built form sits in its Set modal, scanned there by `credentials.spec.js`.
    ['credentials', `/admin/${SITE}/credentials`],
    // ADR-040's entitlements page: its seeded rows put badges, filters and row actions in the scan.
    ['entitlements', `/admin/${SITE}/entitlements`],
];

test.describe('accessibility (automated half of #12)', () => {
    for (const [name, url] of PAGES) {
        test(`${name} has no critical or serious WCAG violations`, async ({ page }) => {
            await page.goto(url);

            const results = await new AxeBuilder({ page }).withTags(TAGS).analyze();

            // Critical and serious only. Minor and moderate findings are
            // recorded by the audit task rather than failing the build —
            // a gate nobody can keep green gets disabled, and this one has
            // to survive contact with inherited Filament markup.
            // Log EVERY violation before filtering. The previous version
            // logged only the blocking ones, so a minor or moderate finding
            // was neither failed nor recorded — it passed silently, which is
            // the opposite of what the surrounding comment claimed.
            if (results.violations.length > 0) {
                console.log(`\n${name} — ${results.violations.length} violation(s) at all levels:`);
                for (const v of results.violations) {
                    console.log(`  [${v.impact}] ${v.id}: ${v.help}`);
                    console.log(`    ${v.nodes.length} node(s), e.g. ${v.nodes[0]?.target?.join(' ')}`);
                }
            }

            const blocking = results.violations.filter(
                (v) => v.impact === 'critical' || v.impact === 'serious',
            );

            expect(blocking).toEqual([]);
        });
    }

    test('every admin page has a document language', async ({ page }) => {
        // Trivial for a machine, invisible to a sighted reviewer, and the
        // difference between a screen reader pronouncing content correctly
        // or not (WCAG 3.1.1).
        await page.goto(`/admin/${SITE}`);

        await expect(page.locator('html')).toHaveAttribute('lang', /.+/);
    });
});

test.describe('RTL readiness (ADR-018)', () => {
    /*
     * ⚠️ THIS IS NOT AN RTL RENDER CHECK, and the first version of this block
     * implied it was. It visited the English site and asserted dir="ltr",
     * which would stay green even if every RTL layout in the admin were
     * broken. Caught in review.
     *
     * The real render check now lives in `rtl.spec.js`, against a second
     * server running under APP_LOCALE=ar.
     *
     * ⚠️ This block used to claim that check "needs the locale switcher that
     * does not exist yet". THAT WAS WRONG, and one command disproved it:
     * Filament renders `dir` from `__('filament-panels::layout.direction')`,
     * so the app locale alone decides it and no product feature is involved.
     * The claim had been reasoned rather than measured — invariant 15, and it
     * left half of #12 sitting behind an imaginary blocker.
     *
     * What follows still earns its place, because it measures something
     * `rtl.spec.js` cannot: that block compares five layout LANDMARKS, so it
     * sees the document-level failure and not a physical offset on some inner
     * element. This counts every declaration in the sheet.
     */

    test('the shipped CSS is overwhelmingly direction-agnostic', async ({ page }) => {
        await page.goto(`/admin/${SITE}`);

        const counts = await page.evaluate(() => {
            let logical = 0;
            let physical = 0;

            for (const sheet of [...document.styleSheets]) {
                let rules;
                try {
                    rules = [...(sheet.cssRules ?? [])];
                } catch {
                    continue; // cross-origin
                }

                for (const rule of rules) {
                    const text = rule.cssText ?? '';
                    logical += (text.match(/margin-inline|padding-inline|inset-inline|border-inline|text-align:\s*(start|end)/g) ?? []).length;
                    // Direction-sensitive properties the first version missed:
                    // bare left/right and border-left/right break RTL just as
                    // surely as margin-left does.
                    physical += (text.match(/(?:^|[;{\s])(?:margin|padding|border)-(?:left|right)\s*:|(?:^|[;{\s])(?:left|right)\s*:|text-align:\s*(?:left|right)/g) ?? []).length;
                }
            }

            return { logical, physical };
        });

        console.log(`  logical: ${counts.logical}  physical: ${counts.physical}`);

        expect(counts.logical).toBeGreaterThan(0);

        // Enforce the RATIO, not merely presence. Only asserting that one
        // logical property exists would stay green if hundreds of physical
        // ones were added and RTL broke entirely — the measured value was
        // computed and then thrown away.
        //
        // Measured 2026-09-07: 535 logical, 139 physical — about 79%
        // direction-agnostic. The first version of this count reported 18
        // physical because it missed bare left/right, border-left/right and
        // text-align, which made the CSS look far more RTL-ready than it is.
        // 0.4 is a regression guard with headroom, not a target.
        expect(counts.physical).toBeLessThan(counts.logical * 0.4);
    });
});

// Filament queues focus activation as its window becomes visible. Escape in that
// interval must leave the keyboard usable even before Livewire removes the dialog.
for (const [path, button] of [
    ['entitlements', 'Comp'],
    ['credentials', 'Set Browser-test payment key (test mode)'],
]) {
    test(`early Escape returns focus and Tab continues from ${button}`, async ({ page }) => {
        await page.goto(`/admin/${SITE}/${path}`);
        const opener = page.getByRole('button', { name: button, exact: true });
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
    });
}
