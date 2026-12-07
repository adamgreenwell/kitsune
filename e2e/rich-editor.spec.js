// @ts-check
const { test, expect } = require('@playwright/test');

test.beforeEach(async ({ page }) => {
    const fixture = '/__rich-editor-fixture';
    await page.route(`**${fixture}`, route => route.fulfill({
        contentType: 'text/html',
        body: '<!doctype html><div id="field"><div id="editor"></div></div>',
    }));
    await page.goto(fixture);

    await page.evaluate(async () => {
        const asset = new URL('/js/filament/forms/components/rich-editor.js', location.origin);
        const { default: create } = await import(asset.href);
        Reflect.set(window, 'Alpine', { debounce: callback => callback, raw: value => value });
        Reflect.set(window, 'mountRichEditor', async (state, hasResizableImages = false, extensions = []) => {
            const field = create({
                canAttachFiles: false,
                extensions,
                floatingToolbars: {},
                hasResizableImages,
                isDisabled: false,
                isLiveDebounced: false,
                isLiveOnBlur: false,
                key: 'fixture',
                linkProtocols: [],
                mergeTags: {},
                mentions: [],
                state,
                statePath: 'fixture',
                textColors: {},
            });
            Object.assign(field, {
                $el: document.querySelector('#field'),
                $refs: { editor: document.querySelector('#editor') },
                $wire: {},
                $watch() {},
                $dispatch() {},
                $nextTick: callback => queueMicrotask(callback),
            });
            await field.init();
            return field;
        });
    });
});

test('keeps a rehosted inline image reference through preview and editing', async ({ page }) => {
    const result = await page.evaluate(async () => {
        const previewUrl = '/storage/rehosted-inline-image.png';
        const wrapper = document.querySelector('#field');
        wrapper.dataset.kitsuneInlinePreview = btoa(JSON.stringify({ 12: previewUrl }));
        const storedBody = id => `<p>Look <img data-kitsune-media="${id}" alt="Detail"> here.</p>`;
        const extension = '/js/kitsune/core/kitsune-rich-editor-inline-media.js';
        const field = await Reflect.get(window, 'mountRichEditor')(storedBody('12'), false, [extension]);
        const editor = field.getEditor();

        try {
            const image = document.querySelector('#editor .tiptap img[data-kitsune-media="12"]');
            const hydratedType = editor.getJSON().content[0].content[1].type;
            const preview = image?.getAttribute('src') ?? null;

            editor.commands.insertContentAt(1, 'Edited ');
            await new Promise(resolve => queueMicrotask(resolve));
            const savedHtml = editor.getHTML();
            const savedState = field.state;

            editor.commands.setContent(savedHtml);
            const reparsed = editor.getJSON().content[0].content.find(node => node.type === 'kitsuneInlineMedia') ?? null;

            editor.commands.setContent(storedBody('99'));
            const unavailable = document.querySelector('#editor .tiptap img[data-kitsune-media="99"]');

            return {
                hydratedType,
                preview,
                savedHtml,
                savedState,
                reparsed,
                unavailable: unavailable && {
                    hasSrc: unavailable.hasAttribute('src'),
                    alt: unavailable.getAttribute('alt'),
                },
            };
        } finally {
            field.destroy();
        }
    });

    expect(result.hydratedType).toBe('kitsuneInlineMedia');
    expect(result.preview).toBe('/storage/rehosted-inline-image.png');
    expect(result.savedHtml).toContain('data-kitsune-media="12"');
    expect(result.savedHtml).toContain('Edited ');
    expect(result.savedHtml).not.toContain('src=');
    expect(result.savedState.content[0].content[0].text).toContain('Edited ');
    expect(result.savedState.content[0].content).toContainEqual({
        type: 'kitsuneInlineMedia', attrs: { mediaId: '12', alt: 'Detail' },
    });
    expect(result.reparsed).toEqual({
        type: 'kitsuneInlineMedia', attrs: { mediaId: '12', alt: 'Detail' },
    });
    expect(result.unavailable).toEqual({ hasSrc: false, alt: 'Detail' });
});

test('finds the nearest ancestor that matches the requested attributes', async ({ page }) => {
    const ancestors = await page.evaluate(() => {
        const { Editor, Node } = Reflect.get(window, 'FilamentRichEditor').tiptap.core;
        const editor = new Editor({
            element: document.querySelector('#editor'),
            extensions: [
                Node.create({ name: 'doc', topNode: true, content: 'block+' }),
                Node.create({ name: 'paragraph', group: 'block', content: 'inline*', renderHTML: () => ['p', 0] }),
                Node.create({ name: 'text', group: 'inline' }),
                Node.create({
                    name: 'section',
                    group: 'block',
                    content: 'block+',
                    addAttributes: () => ({ role: { default: null }, region: { default: null } }),
                    renderHTML: () => ['section', 0],
                }),
            ],
            content: {
                type: 'doc',
                content: [{
                    type: 'section',
                    attrs: { role: 'article', region: 'outer' },
                    content: [{
                        type: 'section',
                        attrs: { role: 'article', region: 'inner' },
                        content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Example' }] }],
                    }],
                }],
            },
        });

        try {
            const node = editor.$doc.querySelector('paragraph');
            const find = (type, attrs) => node.closest(type, attrs)?.node.attrs.region ?? null;
            return {
                default: find('section'),
                closest: find('section', { role: 'article' }),
                outer: find('section', { role: 'article', region: 'outer' }),
                missing: find('section', { role: 'navigation' }),
            };
        } finally {
            editor.destroy();
        }
    });

    expect(ancestors).toEqual({ default: 'inner', closest: 'inner', outer: 'outer', missing: null });
});

test('detaches the update listener when a resized image is removed', async ({ page }) => {
    const result = await page.evaluate(async () => {
        const image = {
            type: 'image',
            attrs: {
                src: 'data:image/gif;base64,R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==',
                width: 32,
                height: 32,
            },
        };
        const text = { type: 'text', text: 'Editable content' };
        const documentWith = content => ({ type: 'doc', content: [{ type: 'paragraph', content }] });
        const field = await Reflect.get(window, 'mountRichEditor')(documentWith([text]), true);
        const editor = field.getEditor();
        const listeners = () => editor.callbacks.update?.length ?? 0;
        const afterFrame = () => new Promise(resolve => requestAnimationFrame(resolve));
        const handles = element => element.querySelectorAll('[data-resize-handle]').length;

        try {
            await afterFrame();
            const initial = listeners();
            editor.commands.setContent(documentWith([image, text]));
            await afterFrame();
            const view = document.querySelector('[data-resize-container]');
            const attached = listeners();
            editor.commands.deleteRange({ from: 1, to: 2 });
            await afterFrame();
            const removed = listeners();
            const previousHandles = handles(view);
            editor.setEditable(false);
            const readOnlyHandles = handles(view);
            editor.setEditable(true);
            return { initial, attached, removed, connected: view.isConnected, previousHandles, readOnlyHandles, finalHandles: handles(view) };
        } finally {
            field.destroy();
        }
    });

    expect(result.attached).toBe(result.initial + 1);
    expect(result.removed).toBe(result.initial);
    expect(result.connected).toBe(false);
    expect(result.previousHandles).toBeGreaterThan(0);
    expect(result.readOnlyHandles).toBe(result.previousHandles);
    expect(result.finalHandles).toBe(result.previousHandles);
});

test('clips a pasted rowspan to the selected destination rows', async ({ page }) => {
    const result = await page.evaluate(async () => {
        const paragraph = text => ({ type: 'paragraph', content: [{ type: 'text', text }] });
        const row = index => ({
            type: 'tableRow',
            content: Array.from({ length: 3 }, (_, column) => ({ type: 'tableCell', content: [paragraph(`D${index}${column}`)] })),
        });
        const field = await Reflect.get(window, 'mountRichEditor')({
            type: 'doc',
            content: [{ type: 'table', content: [row(0), row(1)] }],
        });
        const editor = field.getEditor();

        try {
            const cells = [];
            editor.state.doc.descendants((node, pos) => {
                if (node.type.name === 'tableCell') cells.push(pos);
            });
            editor.commands.setCellSelection({ anchorCell: cells[0], headCell: cells.at(-1) });
            editor.view.focus();
            const clipboard = new DataTransfer();
            clipboard.setData('text/html',
                '<table><tr><td rowspan="3" colspan="2">A</td><td>B0</td></tr><tr><td>B1</td></tr><tr><td>B2</td></tr></table>');
            const paste = new ClipboardEvent('paste', { clipboardData: clipboard, bubbles: true, cancelable: true });
            editor.view.dom.dispatchEvent(paste);
            const rows = Array.from(document.querySelectorAll('#editor tr'), row =>
                Array.from(row.cells, cell => [cell.textContent, cell.rowSpan, cell.colSpan]));
            return { handled: paste.defaultPrevented, rows };
        } finally {
            field.destroy();
        }
    });

    expect(result).toEqual({
        handled: true,
        rows: [[['A', 2, 2], ['B0', 1, 1]], [['B1', 1, 1]]],
    });
});
