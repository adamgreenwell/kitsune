// @ts-check
const { test, expect } = require('@playwright/test');

async function mountEditor(page, source, language = null) {
    const fixture = '/__code-editor-fixture';
    await page.route(`**${fixture}`, route => route.fulfill({
        contentType: 'text/html',
        body: '<!doctype html><div id="field" style="width: 900px"><div id="editor"></div></div>',
    }));
    await page.goto(fixture);

    await page.evaluate(async ({ source, language }) => {
        const asset = new URL('/js/filament/forms/components/code-editor.js', location.origin);
        const { default: create } = await import(asset.href);
        // Exercise the published component with a standalone field and no Livewire requests.
        Reflect.set(window, 'Alpine', { debounce: callback => callback });
        const field = create({ canWrap: false, isDisabled: false, isLive: false, language, state: source });
        field.$refs = { editor: document.getElementById('editor') };
        field.$el = document.getElementById('field');
        field.$watch = () => {};
        field.$dispatch = () => {};
        field.init();
        Reflect.set(window, 'codeEditorFixture', field);
    }, { source, language });
}

test('keeps offset-based rectangular selections inside each row', async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await mountEditor(page, ['a'.repeat(2400), 'short', 'c'.repeat(2400)].join('\n'));

    const points = await page.evaluate(async () => {
        const { editor } = Reflect.get(window, 'codeEditorFixture');
        const { doc } = editor.state;
        const first = doc.line(1).from + 2040;
        const third = doc.line(3).from + 2080;
        const afterLayout = () => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        editor.scrollDOM.scrollLeft = editor.defaultCharacterWidth * 2010;
        await afterLayout();
        editor.scrollDOM.scrollLeft += editor.coordsAtPos(first).left - 270;
        await afterLayout();

        return [first, third].map(offset => {
            const rect = editor.coordsAtPos(offset);
            return { x: rect.left, y: (rect.top + rect.bottom) / 2 };
        });
    });

    await page.keyboard.down('Alt');
    await page.mouse.move(points[0].x, points[0].y);
    await page.mouse.down();
    await page.mouse.move(points[1].x, points[1].y, { steps: 8 });
    await page.mouse.up();
    await page.keyboard.up('Alt');

    const ranges = await page.evaluate(() => {
        const { doc, selection } = Reflect.get(window, 'codeEditorFixture').editor.state;
        return selection.ranges.map(({ from, to }) => {
            const line = doc.lineAt(from);
            return [line.number, from - line.from, to - line.from];
        });
    });

    expect(errors).toEqual([]);
    expect(ranges).toEqual([[1, 2040, 2080], [2, 5, 5], [3, 2040, 2080]]);
});

test('recognizes 8 and 9 in PHP hex escapes and heredoc labels', async ({ page }) => {
    const escapes = [String.raw`\x89`, String.raw`\u{1F389}`, String.raw`\123`];
    const heredoc = '<<<END89\nbody\nEND89';
    const source = '<?php\n$x = "' + escapes.join('') + '8";\n$y = ' + heredoc + ';\n';
    await mountEditor(page, source, 'php');

    const tokens = await page.evaluate(() => {
        const field = Reflect.get(window, 'codeEditorFixture');
        const source = field.editor.state.doc.toString();
        const parser = field.getLanguageExtension().language.parser;
        const escapes = [];
        const heredocs = [];
        parser.parse(source).iterate({
            enter(node) {
                const text = source.slice(node.from, node.to);
                if (node.name === 'EscapeSequence') {
                    escapes.push(text);
                }
                if (node.name === 'HeredocString') {
                    heredocs.push(text);
                }
            },
        });

        return { escapes, heredocs };
    });

    expect(tokens).toEqual({ escapes, heredocs: [heredoc] });
});

test('uses a mapped completion result after an edit outside its range', async ({ page }) => {
    const language = '/__code-editor-completion.js';
    await page.route(`**${language}`, route => route.fulfill({
        contentType: 'application/javascript',
        body: `
            export default ({ state }) => {
                const autocomplete = context => {
                    const word = context.matchBefore(/[a-z]+/);
                    if (!word || !word.text.startsWith('ab')) return null;
                    return {
                        from: word.from,
                        to: word.to,
                        options: [{ label: 'about-original', detail: 'Original metadata' }],
                        validFor: /^[a-z]*$/,
                        map: (result, changes) => ({
                            ...result,
                            from: changes.mapPos(result.from),
                            to: changes.mapPos(result.to, 1),
                            options: [{ label: 'about-mapped', detail: 'Mapped metadata' }],
                        }),
                    };
                };
                return state.EditorState.languageData.of(() => [{ autocomplete }]);
            };
        `,
    }));
    await mountEditor(page, 'header\nab\nfooter', language);

    await page.evaluate(() => {
        const { editor } = Reflect.get(window, 'codeEditorFixture');
        editor.dispatch({ selection: { anchor: 9 } });
        editor.focus();
    });
    await page.waitForFunction(() => Reflect.get(window, 'codeEditorFixture')
        .editor.state.languageDataAt('autocomplete', 9).length === 1);
    await page.getByRole('textbox').press('Control+Space');
    await expect(page.getByRole('option')).toContainText('about-original');

    await page.evaluate(() => {
        const { editor } = Reflect.get(window, 'codeEditorFixture');
        editor.dispatch({ changes: { from: 0, insert: '++' } });
    });
    const option = page.getByRole('option');
    await expect(option).toContainText('about-mapped');
    await expect(option).toContainText('Mapped metadata');
    await option.click();

    const text = await page.evaluate(() => Reflect.get(window, 'codeEditorFixture').editor.state.doc.toString());
    expect(text).toBe('++header\nabout-mapped\nfooter');
});
