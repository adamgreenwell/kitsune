// @ts-check
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { selectTrigger, selectField, selectValue, openSelect } = require('./select-control');
const AxeBuilder = require('@axe-core/playwright').default;

/*
 * A relation field saves to `entry_relations` and comes back — issue #39's relational leg.
 *
 * ⚠️ THIS HAS TO BE A BROWSER TEST. The defect it guards lives in the SAVE LIFECYCLE, not
 * in the renderer. A relation's state deliberately sits outside the model's attributes
 * (ADR-015 forbids entry IDs in the `values` JSON), so the page carries it separately and
 * writes it after the entry exists. No unit test on the component tree can see whether that
 * plumbing works — and while it was broken the only symptom was three UNRELATED revision
 * tests failing, because the save they depended on had stopped working at all.
 */

const SITE = 'publisher';

const tinker = (code) => execFileSync('php', ['artisan', 'tinker', '--execute', code], {
    cwd: path.join(__dirname, '..', 'skeleton'),
    encoding: 'utf8',
}).trim();

/** The complete field keeps its chips and remove controls together across Filament versions. */
const picker = (page) => selectField(page, /Related articles/).first();
const pickerValue = (page) => selectValue(page, /Related articles/).first();

/**
 * Open the named searchable picker, fill its own visible search input, and choose a server result.
 * The opening button's role changed in Filament 5.10.2; the shared helper checks the matching
 * search role and focus transition. Field scope keeps this distinct from the global search.
 */
async function choose(page, term, optionPattern) {
    const search = await openSelect(page, /Related articles/);
    await search.fill(term);

    const option = page.getByRole('option', { name: optionPattern }).first();
    await expect(option).toBeVisible({ timeout: 10_000 });
    await option.click();
}

/**
 * Removes every selection currently in the picker, in the form only.
 *
 * ⚠️ SCOPED TO THE PICKER, because `page.locator('[aria-label^="Remove"]')` is page-wide and
 * this form is going to grow. Filament 5.10.2 moved chips beside the opening button, so
 * the field wrapper keeps both versions' remove controls together — an unscoped
 * version happens to match only one control against today's seed, and would silently start
 * clearing a neighbouring field the day one is added.
 *
 * Returns how many it removed, which is worth asserting on: a removal control only exists if
 * a value actually hydrated into a chip.
 */
async function removeSelections(page) {
    const removals = picker(page).locator('[aria-label^="Remove"]');
    const count = await removals.count();

    for (let i = count - 1; i >= 0; i--) {
        await removals.nth(i).click();
    }

    return count;
}

/**
 * Clicks Save and waits for the entry to actually be written.
 *
 * ⚠️ SCOPED TO THE NOTIFICATION, and `getByText(/Saved/i)` is the trap. This page renders a
 * revisions table whose `created_at` column is LABELLED "Saved" (`RevisionsRelationManager`),
 * and because it is sortable that label is a visible `<button>`. A page-wide text match
 * therefore resolves against a table header that was already on screen, the assertion passes
 * in ~50ms having waited for nothing, and the test races ahead of the request it was meant to
 * wait for.
 *
 * That cost three rounds chasing a hydration bug that did not exist. Timestamped against the
 * server log, the reload arrived 65ms BEFORE the write — so the reload legitimately saw an
 * empty table and the picker legitimately rendered empty. The product was correct throughout;
 * the wait was not.
 *
 * Filament only mounts `.fi-no-notification` once the save response comes back, and
 * `EditRecord::save()` commits before sending it — so this is also the point after which a
 * reload is guaranteed to see the rows.
 */
async function save(page) {
    await page.getByRole('button', { name: /^Save changes$/ }).click();

    await expect(
        page.locator('.fi-no-notification').filter({ hasText: /Saved/ }).first(),
    ).toBeVisible({ timeout: 15_000 });
}

/**
 * Leaves the picker as the suite found it.
 *
 * ⚠️ NOT TIDINESS — these specs share one seeded database with every other spec, and a
 * selection left behind CHANGED ANOTHER SPEC'S RESULT. `rtl.spec.js` audits entry edit with
 * axe; a leftover chip put a `fi-badge` on that page and the audit went red on a colour
 * contrast failure that has nothing to do with relations (tracked separately, and recorded in
 * `accessibility-inventory.md` so a green suite does not imply it is gone).
 *
 * A test that changes what another test measures is a test that reports on the run order.
 */
async function leaveClean(page) {
    if ((await removeSelections(page)) > 0) {
        await save(page);
    }
}

/** The direction the browser resolved for an element, not the attribute it carries. */
async function resolvedDirection(locator) {
    return locator.evaluate((el) => getComputedStyle(el).direction);
}

test.describe('a relation field round-trips through entry_relations', () => {
    for (const change of ['clearing', 'replacing']) {
        test(`ignores a pending search after ${change} the query`, async ({ page }) => {
            await page.goto(`/admin/${SITE}/c/article/1/edit`);
            const input = await openSelect(page, /Related articles/);
            const field = picker(page);

            const select = field.locator('[x-load-src][x-data]').filter({ has: input }).last();
            await select.evaluate((node) => {
                const alpine = /** @type {{ Alpine: { $data: (node: Element) => { select: any } } }} */ (/** @type {unknown} */ (window));
                const widget = alpine.Alpine.$data(node).select;
                const search = widget.getSearchResultsUsing;
                widget.getSearchResultsUsing = async function (query) {
                    const values = await search.call(this, query);
                    if (query === 'week 3') {
                        // Snapshot this response before the next result can replace its options.
                        requestAnimationFrame(() => {
                            const stale = widget.options.some(({ label }) => label.includes('week 3'));
                            node.setAttribute('data-stale-search-visible', String(stale));
                        });
                    }
                    return values;
                };
            });

            const endpoint = (url) => /\/livewire(?:-[^/]+)?\/update$/.test(url.pathname);
            const firstQuery = (request) => (request.postData() ?? '').includes('"search":"week 3"');
            let release;
            const firstResponseHeld = new Promise((resolve) => {
                release = resolve;
            });
            const deferFirstSearch = async (route) => {
                if (!firstQuery(route.request())) {
                    await route.fallback();
                    return;
                }

                await firstResponseHeld;
                await route.continue();
            };
            await page.route(endpoint, deferFirstSearch);

            try {
                const sent = page.waitForRequest((request) => endpoint(new URL(request.url())) && firstQuery(request));
                await input.fill('week 3');
                await sent;

                await input.fill(change === 'clearing' ? '' : 'week 4');
                const oldResponse = page.waitForResponse((response) =>
                    endpoint(new URL(response.url())) && firstQuery(response.request()));
                release();
                expect((await oldResponse).ok()).toBe(true);
                await expect(select).toHaveAttribute('data-stale-search-visible', 'false');
                await expect(field.getByRole('option', { name: /week 3/ })).toBeHidden();

                if (change === 'clearing') await input.fill('week 4');
                await expect(field.getByRole('option', { name: /week 4/ })).toBeVisible();
                await expect(pickerValue(page)).not.toContainText(/week [34]/);
            } finally {
                release();
                await page.unroute(endpoint, deferFirstSearch);
            }
        });
    }

    test('saves a selection and hydrates it again after a reload', async ({ page }) => {
        await page.goto(`/admin/${SITE}/c/article/1/edit`);
        await expect(picker(page)).toBeVisible();

        /*
         * ⚠️ Cleared first so the suite survives a re-run without re-seeding. Filament hides
         * an already-selected option, so on a second run `choose()` would time out looking
         * for an option that is missing precisely BECAUSE the last run passed — a green test
         * that fails the second time for a reason unrelated to what it checks.
         */
        await removeSelections(page);
        await choose(page, 'week 3', /week 3/);
        await save(page);

        /*
         * ⚠️ RELOADED, and asserted on the CONTROL rather than the page. An in-page
         * assertion passes on state that never reached the database — which is precisely the
         * bug class here — and `getByText` does not match a value rendered inside the
         * selected-value display, which is how my first version of this failed against a working
         * feature.
         */
        await page.reload();
        await expect(pickerValue(page)).toContainText('week 3');

        await leaveClean(page);
    });

    test.describe('read-only relation view', () => {
        const fixtureSite = `
            $site = \\Kitsune\\Core\\Models\\Site::withoutScopeBecause('The exact disposable relation view Site', fn ($query) => $query->where('slug', 'publisher')->sole());
            app(\\Kitsune\\Core\\Tenancy\\Context::class)->setSite($site);
        `;
        /** @type {{ source: number, zebra: number, albatross: number } | null} */
        let fixture = null;

        test.afterEach(() => {
            if (!fixture) return;

            const { source, zebra, albatross } = fixture;
            fixture = null;
            tinker(fixtureSite + `
                foreach ([${source}, ${zebra}, ${albatross}] as $id) {
                    \\Kitsune\\Core\\Models\\Entry::query()->find($id)?->forceDelete();
                }
            `);
        });

        test('shows saved relations in order on the read-only entry page', async ({ browser, baseURL }) => {
            fixture = JSON.parse(tinker(fixtureSite + `
                echo json_encode(DB::transaction(function () {
                    $type = \\Kitsune\\Core\\Models\\EntryType::query()->where('handle', 'article')->sole();
                    $storage = \\Kitsune\\Core\\Models\\FieldStorage::query()->where('handle', 'related_articles')->sole();
                    $source = \\Kitsune\\Core\\Models\\Entry::create(['entry_type_id' => $type->id, 'title' => 'Source for relation View']);
                    $albatross = \\Kitsune\\Core\\Models\\Entry::create(['entry_type_id' => $type->id, 'title' => 'Albatross relation target']);
                    $zebra = \\Kitsune\\Core\\Models\\Entry::create(['entry_type_id' => $type->id, 'title' => 'Zebra relation target']);
                    $source->syncFieldRelations($storage, [$zebra->id, $albatross->id]);

                    return ['source' => $source->id, 'zebra' => $zebra->id, 'albatross' => $albatross->id];
                }));
            `));

            const viewer = await browser.newContext({
                baseURL,
                storageState: path.join(__dirname, '..', '.playwright', 'admin-viewer-auth.json'),
            });

            try {
                const page = await viewer.newPage();
                const response = await page.goto(`/admin/${SITE}/c/article/${fixture.source}`);
                expect(response?.status()).toBe(200);
                await expect(page.getByRole('heading', { name: 'View Article' })).toBeVisible();
                await expect(selectTrigger(page, /Related articles/).first()).toBeDisabled();
                await expect(pickerValue(page)).toContainText(/Zebra relation target.*Albatross relation target/s);
                await expect(page.getByRole('link', { name: /^Edit$/ })).toHaveCount(0);
            } finally {
                await viewer.close();
            }
        });
    });

    test('can follow a translation group or pin its current entry', async ({ page }) => {
        const title = `Translation group sample ${Date.now()}`;
        const { source, target } = JSON.parse(tinker(`
            $site = \\Kitsune\\Core\\Models\\Site::withoutGlobalScopes()->where('slug', 'publisher')->firstOrFail();
            app(\\Kitsune\\Core\\Tenancy\\Context::class)->setSite($site);
            $seed = \\Kitsune\\Core\\Models\\Entry::findOrFail(1);
            $source = \\Kitsune\\Core\\Models\\Entry::create(['entry_type_id' => $seed->entry_type_id, 'title' => 'Mixed relations source']);
            $target = \\Kitsune\\Core\\Models\\Entry::create([
                'entry_type_id' => $source->entry_type_id, 'title' => '${title}',
                'translation_group' => (string) \\Illuminate\\Support\\Str::uuid(),
            ]);
            echo json_encode(['source' => $source->id, 'target' => $target->id]);
        `));
        expect(target).toBeGreaterThan(0);

        await page.goto(`/admin/${SITE}/c/article/${source}/edit`);
        await choose(page, title, /Follow translations/);
        await page.keyboard.press('Escape');
        await choose(page, title, /Pin this entry/);
        await save(page);
        await page.reload();

        await expect(pickerValue(page)).toContainText('Follow translations');
        await expect(pickerValue(page)).toContainText('Pinned entry');
        const stored = JSON.parse(tinker(`echo DB::table('entry_relations')->where('source_entry_id', ${source})
            ->where(function ($query) { $query->where('target_entry_id', ${target})->orWhereNotNull('target_group_id'); })
            ->orderBy('ordering')->get(['target_entry_id', 'target_group_id'])->toJson();`));
        expect(stored).toEqual([
            { target_entry_id: null, target_group_id: expect.any(Number) },
            { target_entry_id: target, target_group_id: null },
        ]);

        tinker(`
            $site = \\Kitsune\\Core\\Models\\Site::withoutGlobalScopes()->where('slug', 'publisher')->firstOrFail();
            app(\\Kitsune\\Core\\Tenancy\\Context::class)->setSite($site);
            \\Kitsune\\Core\\Models\\Entry::findOrFail(${target})->delete();
        `);
        await page.reload();
        await expect(pickerValue(page)).toContainText('Translation unavailable on this Site');
        await page.getByLabel('Title').first().fill('Mixed relations source edited');
        await save(page);
        await page.reload();
        await expect(pickerValue(page)).toContainText('Translation unavailable on this Site');
    });

    test('clearing the field actually clears it', async ({ page }) => {
        /*
         * ⚠️ The half a naive implementation gets wrong. An empty selection is a legitimate
         * edit, and a sync treating "no value" as "no change" would make clearing impossible
         * — the author would watch the value reappear after every save, which reads as the
         * admin ignoring them.
         */
        await page.goto(`/admin/${SITE}/c/article/2/edit`);
        await expect(picker(page)).toBeVisible();

        await removeSelections(page);
        await choose(page, 'week 4', /week 4/);
        await save(page);
        await page.reload();
        await expect(pickerValue(page)).toContainText('week 4');

        expect(await removeSelections(page)).toBeGreaterThan(0);

        await save(page);
        await page.reload();
        await expect(pickerValue(page)).toContainText('Select an option');
    });

    test('a relation survives the CREATE path, not just edit', async ({ page }) => {
        /*
         * ⚠️ THE HALF THIS SUITE ORIGINALLY MISSED, and the miss hid a real defect through a
         * whole review round. `CreateEntry` already declared `mutateFormDataBeforeCreate()`,
         * and PHP prefers a class method over a trait method SILENTLY — so the trait's
         * relation cleanup never ran on create, `relations` reached the insert, and every
         * create of a type with a relation field died on `no such column: relations` while
         * edit worked perfectly. Three tests covering edit could not see it.
         *
         * `RelationHookOwnershipTest` is the cheap structural guard. This is the one that
         * proves the whole create lifecycle, which is what the guard cannot do.
         */
        await page.goto(`/admin/${SITE}/c/article/create`);
        await expect(picker(page)).toBeVisible();

        await page.getByLabel('Title').first().fill(`Created with a relation ${Date.now()}`);
        await choose(page, 'week 3', /week 3/);
        await page.getByRole('button', { name: /^Create$/ }).click();

        /*
         * ⚠️ Filament lands on the RECORD page after a create — no `/edit`, and no
         * "Save changes" on it — so the id comes from the URL and the assertion is made where
         * the form actually lives. A create that dies on `no such column: relations` never
         * reaches any record page, so arriving here at all is half the assertion.
         */
        await page.waitForURL(/\/c\/article\/\d+/, { timeout: 15_000 });

        const id = (page.url().match(/\/c\/article\/(\d+)/) ?? [])[1];

        expect(id, 'the create did not land on a record URL').toBeTruthy();

        await page.goto(`/admin/${SITE}/c/article/${id}/edit`);
        await expect(picker(page)).toBeVisible();
        await expect(pickerValue(page)).toContainText('week 3');

        /*
         * ⚠️ DELETED rather than merely cleared, because this test adds a row the seed did not
         * have. Every spec here shares one seeded database, and an extra entry changes what an
         * entry-list assertion or an axe audit sees — the cross-spec coupling that took
         * `rtl.spec.js` red once already.
         *
         * ⚠️ The confirmation is SCOPED TO THE MODAL. A page-wide `/^Delete$/` also matches
         * every repeater item's remove control — the seeded `keywords` field has four — so an
         * unscoped `.last()` clicked a keyword's delete button while the modal swallowed the
         * pointer events. Filament puts the confirmation in `.fi-modal-window`.
         */
        await page.getByRole('button', { name: /^Delete$/ }).first().click();
        await page.locator('.fi-modal-window').getByRole('button', { name: /^Delete$/ }).click();
        await expect(page).toHaveURL(/\/c\/article(\?|$)/, { timeout: 15_000 });
    });

    test('a SELECTED chip has no critical or serious WCAG violations', async ({ page }) => {
        /*
         * ⚠️ THE AUDIT THAT WOULD HAVE CAUGHT #55, and the reason it lives here rather than in
         * `accessibility.spec.js`: the violation only exists once something is SELECTED. Filament
         * renders a selection as a badge, and `Color::Amber`'s stock 600-on-50 pairing measured
         * **3.08:1** at 12px against a 4.5:1 threshold — so every audit of an empty form passed
         * while every author who picked a target saw unreadable text.
         *
         * `ContrastSafeRampTest` checks the arithmetic in PHP. This checks the browser: real
         * computed colours, the real badge, axe's own judgement rather than my converter's.
         *
         * ⚠️ Scoped to critical and serious, matching `accessibility.spec.js` — the same bar the
         * rest of the suite holds, so this does not quietly hold a different one.
         */
        await page.goto(`/admin/${SITE}/c/article/1/edit`);
        await expect(picker(page)).toBeVisible();

        await removeSelections(page);
        await choose(page, 'week 3', /week 3/);

        /*
         * ⚠️ THE DROPDOWN IS CLOSED FIRST, because leaving it open audits a state no author sits
         * in — and it has its own violation. Filament's open select dropdown reports a CRITICAL
         * `aria-required-children` on the listbox, which is inherited chrome rather than anything
         * this control does, and folding it in here would make this test fail for a reason it is
         * not about. Recorded separately rather than swallowed.
         */
        const openDropdowns = page.locator('.fi-select-input-ctn .fi-dropdown-panel:visible');
        await expect(openDropdowns).toHaveCount(1);
        await page.keyboard.press('Escape');

        /*
         * ⚠️ COUNTED RATHER THAN ASSERTED HIDDEN, because the page-wide locator stopped resolving to one
         * element. The article type has a SECOND relation field now — `related_products`, seeded so the
         * permission specs can drive a target the copy-editor may not view — so `toBeHidden()` on every
         * select dropdown was a strict-mode violation rather than a failed assertion. What this line means
         * is "nothing is open", and counting the visible ones says exactly that however many selects the
         * form grows. Same lesson as `removeSelections()` one docblock up, on the day it predicted.
         */
        await expect(openDropdowns).toHaveCount(0);

        const results = await new AxeBuilder({ page })
            .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
            .analyze();

        const blocking = results.violations.filter(
            (v) => v.impact === 'critical' || v.impact === 'serious',
        );

        if (blocking.length > 0) {
            for (const v of blocking) {
                console.log(`  [${v.impact}] ${v.id}: ${v.help}`);
                console.log(`    ${v.nodes.length} node(s), e.g. ${v.nodes[0]?.target?.join(' ')}`);
                console.log(`    ${v.nodes[0]?.failureSummary?.replace(/\n/g, ' ')}`);
            }
        }

        expect(blocking).toEqual([]);

        // Nothing was saved, so there is nothing to clean up — the selection lives only in the
        // unsaved form. Asserted rather than assumed, because a stray save would pollute the
        // fixture the way it did before `leaveClean()` existed.
        await page.reload();
        await expect(pickerValue(page)).toContainText('Select an option');
    });

    test('an Arabic-titled target resolves right-to-left in the picker', async ({ page }) => {
        /*
         * The picker's own direction, on a real value rather than a placeholder — this is the
         * control `Control::EntryPicker` marks `Auto` because it shows entry TITLES, and the
         * related-records table was one of the two places #39 originally missed.
         */
        await page.goto(`/admin/${SITE}/c/article/3/edit`);
        await expect(picker(page)).toBeVisible();

        await removeSelections(page);
        await choose(page, 'صيانة', /صيانة الملاعب/);
        const label = pickerValue(page)
            .locator('.fi-select-input-value-label, .fi-badge-label')
            .filter({ hasText: 'صيانة الملاعب' });
        await expect(label).toHaveAttribute('dir', 'auto');
        expect(await resolvedDirection(label)).toBe('rtl');

        await save(page);
        await page.reload();
        await expect(pickerValue(page)).toContainText('صيانة الملاعب');

        /*
         * ⚠️ MEASURED, not asserted from the attribute. `dir="auto"` can be present and
         * resolve the wrong way — the mistake the original RTL check made — so the thing
         * under test is what the browser actually resolved.
         *
         * This is also the case the documented `<select>` residual does NOT cover. An empty
         * picker resolves LTR because Filament emits "Select an option" first, so the first
         * strong directional character is Latin however Arabic the options are. Once a value
         * is chosen the placeholder is gone and the Arabic title is all that is left.
         */
        await expect(label).toBeVisible();
        await expect(label).toHaveAttribute('dir', 'auto');
        expect(await resolvedDirection(label)).toBe('rtl');

        await leaveClean(page);
    });
});
