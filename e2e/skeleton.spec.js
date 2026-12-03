// @ts-check
const { test, expect } = require('@playwright/test');

/*
 * Smoke coverage for the installable skeleton.
 *
 * Thin on purpose: the public side is a placeholder until theming (ADR-011).
 * What this proves is that the browser layer itself works end to end —
 * Playwright boots the app, reaches it over HTTP, and can assert on rendered
 * output. The admin's standing regression test CONTRIBUTING requires (a page
 * loaded from OUTSIDE /c/{type}) lives in `admin.spec.js`.
 */

test.describe('skeleton', () => {
    test('renders and reports a booted core', async ({ page }) => {
        await page.goto('/');

        await expect(page).toHaveTitle(/Kitsune/);
        await expect(page.getByTestId('boot-status')).toHaveText('Booted');
        await expect(page.getByTestId('core-version')).not.toBeEmpty();
    });

    test('defaults to SQLite, so a fresh install needs no database server', async ({ page }) => {
        await page.goto('/');

        // ADR-026 and ADR-027: the one-command install and the resource floor
        // both depend on the default install needing no database server.
        await expect(page.getByTestId('db-driver')).toHaveText('sqlite');
    });

    test('removes only the matched strike markers in the published Markdown editor', async ({ page }) => {
        await page.goto('/');

        const cases = [
            { source: '~~**text**~~ and ~~next~~', from: [[0, 6], [0, 6]], expected: '**text** and ~~next~~', to: [[0, 4], [0, 4]] },
            { source: '**~~text~~**', from: [[0, 8], [0, 4]], expected: '**text**', to: [[0, 6], [0, 2]] },
            { source: '~~**first**\nsecond~~', from: [[1, 3], [0, 4]], expected: '**first**\nsecond', to: [[1, 3], [0, 2]] },
            { source: '~~first\nsecond~~', from: [[1, 2], [1, 2]], expected: 'first\nsecond', to: [[1, 2], [1, 2]] },
            { source: '~~a~~ ~~b~~', from: [[0, 9], [0, 9]], expected: '~~a~~ b', to: [[0, 7], [0, 7]] },
            { source: '~~a <kbd>x</kbd> b~~', from: [[0, 18], [0, 18]], expected: 'a <kbd>x</kbd> b', to: [[0, 16], [0, 16]] },
            { source: '~~*text*~~', from: [[0, 5], [0, 5]], expected: '*text*', to: [[0, 3], [0, 3]] },
            { source: 'text', from: [[0, 0], [0, 4]], expected: '~~text~~', to: [[0, 2], [0, 6]], insert: true },
        ];
        const results = await page.evaluate(async (cases) => {
            const asset = new URL('/js/filament/forms/components/markdown-editor.js', location.origin);
            await import(asset.href);
            const EasyMDE = Reflect.get(window, 'EasyMDE');

            return cases.map(({ source, from: [anchor, head], insert }) => {
                const textarea = document.createElement('textarea');
                document.body.append(textarea);
                const editor = new EasyMDE({ element: textarea, initialValue: source, spellChecker: false, toolbar: false, status: false });
                try {
                    const cm = editor.codemirror;
                    const pos = ([line, ch]) => ({ line, ch });
                    const state = () => ({
                        text: editor.value(),
                        selection: [cm.getCursor('anchor'), cm.getCursor('head')].map(({ line, ch }) => [line, ch]),
                    });
                    cm.setSelection(pos(anchor), pos(head));
                    cm.clearHistory();
                    editor.toggleStrikethrough();

                    const formatted = state();
                    cm.undo();

                    return { formatted, undone: insert ? { text: editor.value() } : state() };
                } finally {
                    editor.toTextArea();
                    editor.cleanup();
                    textarea.remove();
                }
            });
        }, cases);

        expect(results).toEqual(cases.map(({ source, from, expected, to, insert }) => ({
            formatted: { text: expected, selection: to },
            undone: insert ? { text: source } : { text: source, selection: from },
        })));
    });

    test('keeps an adjacent percent sign in the number’s bidirectional cursor run', async ({ page }) => {
        await page.goto('/');

        const cases = [
            { direction: 'rtl', text: '12%', spans: [[0, 0, 3]], steps: [0, 1, 2, 3] },
            { direction: 'rtl', text: '12%£', spans: [[0, 0, 4]], steps: [0, 1, 2, 3, 4] },
            { direction: 'rtl', text: '%12', spans: [[0, 0, 3]], steps: [0, 1, 2, 3] },
            { direction: 'rtl', text: '12 %', spans: [[1, 2, 4], [0, 0, 2]], steps: [4, 3, 2, 1, 2] },
            { direction: 'ltr', text: 'אב 12% cd', spans: [[2, 3, 6], [1, 0, 3], [0, 6, 9]] },
        ];
        const results = await page.evaluate(async (cases) => {
            const asset = new URL('/js/filament/forms/components/markdown-editor.js', location.origin);
            await import(asset.href);
            const CodeMirror = Reflect.get(window, 'CodeMirror');

            return cases.map(({ direction, text, steps: expectedSteps }) => {
                const element = document.createElement('div');
                document.body.append(element);
                const editor = CodeMirror(element, { direction, rtlMoveVisually: true, value: 'line zero\n' + text });
                try {
                    editor.refresh();
                    editor.focus();
                    editor.setCursor(1, 0);
                    editor.execCommand('goLineLeft');
                    const steps = expectedSteps?.map(() => {
                        const position = editor.getCursor();
                        editor.execCommand('goCharRight');
                        return position.ch;
                    });
                    const spans = editor.getLineHandle(1).order.map(({ level, from, to }) => [level, from, to]);
                    editor.setSelection({ line: 1, ch: 0 }, { line: 1, ch: text.length });
                    return { selection: editor.getSelection(), spans, steps };
                } finally {
                    element.remove();
                }
            });
        }, cases);

        expect(results).toEqual(cases.map(({ text, spans, steps }) => ({ selection: text, spans, steps })));
    });

    test('runs on a PHP that meets the floor', async ({ page }) => {
        await page.goto('/');

        const version = await page.getByTestId('php-version').textContent();
        const [major, minor] = (version ?? '').split('.').map(Number);

        // ADR-013 pins ^8.4.
        expect(major).toBeGreaterThanOrEqual(8);
        if (major === 8) {
            expect(minor).toBeGreaterThanOrEqual(4);
        }
    });

    test('points a visitor at the admin instead of saying there is none', async ({ page }) => {
        await page.goto('/');

        // ⚠️ The page said "There is no admin panel yet" for three phases after the admin shipped, while
        // the README sent the same visitor to /admin. Asserted by following the link, not by reading it.
        await expect(page.locator('body')).not.toContainText('no admin panel');

        const link = page.getByTestId('admin-link');
        await expect(link).toHaveAttribute('href', /\/admin$/);

        await link.click();
        await page.waitForURL(/\/admin\/login/);
        await expect(page.locator('input[type="email"]')).toBeVisible();
    });

    test('exposes a health endpoint for the installer to poll', async ({ request }) => {
        const response = await request.get('/up');
        expect(response.status()).toBe(200);
    });
});

test('a Filament dropdown removes its window listeners on close and disposal', async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/admin/login');
    await expect(page.locator('input[type="email"]')).toBeVisible();
    await page.waitForFunction(() => !!Reflect.get(window, 'Alpine'));

    await page.evaluate(() => {
        // Track only the subscriptions that outlive a dropdown element.
        const listeners = [];
        const capture = options => typeof options === 'boolean' ? options : Boolean(options?.capture);
        const tracked = (type, options) => (type === 'click' && !capture(options)) || (type === 'keydown' && capture(options));
        const add = window.addEventListener;
        const remove = window.removeEventListener;
        window.addEventListener = function (type, callback, options) {
            if (tracked(type, options) && !listeners.some(listener => listener.type === type && listener.callback === callback)) {
                listeners.push({ type, callback });
            }
            add.call(this, type, callback, options);
        };
        window.removeEventListener = function (type, callback, options) {
            if (tracked(type, options)) {
                const index = listeners.findIndex(listener => listener.type === type && listener.callback === callback);
                if (index >= 0) listeners.splice(index, 1);
            }
            remove.call(this, type, callback, options);
        };
        Reflect.set(window, 'dropdownListenerCount', () => ({
            click: listeners.filter(listener => listener.type === 'click').length,
            escape: listeners.filter(listener => listener.type === 'keydown').length,
        }));
        document.body.insertAdjacentHTML('beforeend', `
            <div id="dropdown-fixture" x-data="filamentDropdown({isMenu:true})">
                <div class="fi-dropdown-trigger" x-on:mousedown="$event.button === 0 && toggle($event)">
                    <button type="button">Open fixture menu</button>
                </div>
                <div id="fixture-menu" x-float.placement.bottom-start="{offset:0}" x-ref="panel" role="menu">
                    <button type="button" role="menuitem">Fixture action</button>
                </div>
            </div>
        `);
    });

    const trigger = page.getByRole('button', { name: 'Open fixture menu' });
    const panel = page.locator('#fixture-menu');
    const count = () => page.evaluate(() => Reflect.get(window, 'dropdownListenerCount')());
    await expect(panel).toBeHidden();

    await trigger.click();
    await expect(panel).toBeVisible();
    expect(await count()).toEqual({ click: 1, escape: 1 });

    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    expect(await count()).toEqual({ click: 0, escape: 0 });

    await trigger.click();
    await expect(panel).toBeVisible();
    await page.locator('input[type="email"]').click();
    await expect(panel).toBeHidden();
    expect(await count()).toEqual({ click: 0, escape: 0 });

    await trigger.click();
    await expect(panel).toBeVisible();
    await page.locator('#dropdown-fixture').evaluate(menu => menu.remove());
    await expect(panel).toHaveCount(0);
    await expect.poll(count).toEqual({ click: 0, escape: 0 });
    expect(errors).toEqual([]);
});
