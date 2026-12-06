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

test('clears the indentation prefix when splitting a later line', async ({ page }) => {
    const header = 'A preceding line\n';
    await mountEditor(page, header + '    word');

    await page.evaluate(cursor => {
        const { editor } = Reflect.get(window, 'codeEditorFixture');
        editor.dispatch({ selection: { anchor: cursor } });
    }, header.length + 2);
    await page.getByRole('textbox').press('Enter');

    const result = await page.evaluate(() => {
        const { state } = Reflect.get(window, 'codeEditorFixture').editor;
        return { text: state.doc.toString(), cursor: state.selection.main.head };
    });
    expect(result).toEqual({ text: header + '\n    word', cursor: header.length + 5 });
});

for (const [direction, key, lines, selectedLines] of [
    ['up', 'Alt+ArrowUp', ['zero', 'two', 'one-wide', 'four', 'three-wide'], [1, 2, 4]],
    ['down', 'Alt+ArrowDown', ['one-wide', 'zero', 'three-wide', 'two', 'four'], [2, 4, 5]],
]) {
    test(`keeps the boundary range and original main range when moving lines ${direction}`, async ({ page }) => {
        await mountEditor(page, 'zero\none-wide\ntwo\nthree-wide\nfour');

        await page.evaluate(() => {
            const { editor } = Reflect.get(window, 'codeEditorFixture');
            const { doc, selection } = editor.state;
            const EditorSelection = selection.constructor;
            const middle = doc.line(3).from;
            editor.dispatch({
                selection: EditorSelection.create([
                    EditorSelection.cursor(doc.line(1).from + 1),
                    EditorSelection.range(middle + 2, middle),
                    EditorSelection.cursor(doc.line(5).from + 1),
                ], 2),
            });
        });
        await page.getByRole('textbox').press(key);

        const result = await page.evaluate(() => {
            const { doc, selection } = Reflect.get(window, 'codeEditorFixture').editor.state;
            const position = offset => {
                const line = doc.lineAt(offset);
                return [line.number, offset - line.from];
            };
            return {
                text: doc.toString(),
                main: selection.mainIndex,
                ranges: selection.ranges.map(range => [position(range.anchor), position(range.head)]),
            };
        });
        expect(result).toEqual({
            text: lines.join('\n'),
            main: 2,
            ranges: [
                [[selectedLines[0], 1], [selectedLines[0], 1]],
                [[selectedLines[1], 2], [selectedLines[1], 0]],
                [[selectedLines[2], 1], [selectedLines[2], 1]],
            ],
        });
    });
}

test('passes the RTL hover side and absolute position on a later line', async ({ page }) => {
    const language = '/__code-editor-hover.js';
    await page.route(`**${language}`, route => route.fulfill({
        contentType: 'application/javascript',
        body: `
            export default ({ view }) => {
                window.hoverReports = [];
                return view.hoverTooltip((editor, pos, side) => {
                    window.hoverReports.push({ pos, side });
                    return null;
                }, { hoverTime: 10 });
            };
        `,
    }));
    await mountEditor(page, 'Latin text on the first line\nabc אבגדה def', language);
    await page.waitForFunction(() => Array.isArray(Reflect.get(window, 'hoverReports')));

    const point = await page.evaluate(async () => {
        await document.fonts.ready;
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve(undefined))));
        const { editor } = Reflect.get(window, 'codeEditorFixture');
        const pos = editor.state.doc.line(2).from + 6;
        const rect = editor.coordsAtPos(pos);
        const y = Math.round((rect.top + rect.bottom) / 2);
        // MouseEvent client coordinates are integers. Hit-test the same pixels the browser will deliver.
        const x = [1, 2, 3, 4].map(delta => Math.ceil(rect.left) - delta)
            .find(left => left >= 0 && editor.posAtCoords({ x: left, y }) === pos);
        if (x === undefined) throw new Error('No pointer position beside the RTL character maps to the expected caret.');
        return { x, y, pos };
    });
    await page.mouse.move(point.x, point.y);
    await expect.poll(() => page.evaluate(() => Reflect.get(window, 'hoverReports').at(-1)))
        .toEqual({ pos: point.pos, side: 1 });
});

test('honours declared HTML optional-close rules and matching custom tags', async ({ page }) => {
    await mountEditor(page, '', 'html');

    const structures = await page.evaluate(() => {
        const { language } = Reflect.get(window, 'codeEditorFixture').getLanguageExtension();
        const parse = source => language.parser.parse(source).topNode;

        const paragraphs = parse('<p>first<p>second</p>').getChildren('Element');
        const list = parse('<ul><li>first<li>second</ul>').getChild('Element');
        const custom = parse('<project-card><strong>Example</strong></project-card>').getChild('Element');
        const nestedTags = tag => {
            const paragraph = parse(`<p><${tag}>Example</${tag}></p>`).getChild('Element');
            const child = paragraph.getChild('Element');

            return [Boolean(paragraph.getChild('CloseTag')), Boolean(child?.getChild('CloseTag'))];
        };

        const parseShape = source => parse(source).toString();

        return {
            paragraphs: paragraphs.length,
            listItems: list.getChildren('Element').length,
            customTagClosed: Boolean(custom.getChild('CloseTag')),
            customChildClosed: Boolean(custom.getChild('Element').getChild('CloseTag')),
            unlistedTags: ['project-card', 'constructor'].map(nestedTags),
            unlistedParentWithChild: parseShape('<constructor><name>Example</name></constructor>')
                === parseShape('<project-card><name>Example</name></project-card>'),
            unlistedParentWithoutClose: parseShape('<article><constructor>Example</article>')
                === parseShape('<article><project-card>Example</article>'),
        };
    });

    expect(structures).toEqual({
        paragraphs: 2,
        listItems: 2,
        customTagClosed: true,
        customChildClosed: true,
        unlistedTags: [[true, true], [true, true]],
        unlistedParentWithChild: true,
        unlistedParentWithoutClose: true,
    });
});

test('suggests HTML values from declared global and tag attributes', async ({ page }) => {
    await mountEditor(page, '', 'html');

    const suggestions = await page.evaluate(() => {
        const { editor } = Reflect.get(window, 'codeEditorFixture');

        const sources = [
            '<form method="|">',
            '<input dir=|>',
            '<article data-editor-label="|">',
            '<article constructor="|">',
            '<input toString=|>',
        ];

        return sources.map(source => {
            const pos = source.indexOf('|');
            editor.dispatch({ changes: { from: 0, to: editor.state.doc.length, insert: source.replace('|', '') } });

            const state = editor.state;
            const complete = state.languageDataAt('autocomplete', pos)[0];
            return complete({ state, pos, explicit: true })?.options.map(option => option.label).sort() ?? [];
        });
    });

    expect(suggestions).toEqual([['delete', 'get', 'post', 'put'], ['auto', 'ltr', 'rtl'], [], [], []]);
});
