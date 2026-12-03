// @ts-check
const { test, expect } = require('@playwright/test');

test.beforeEach(async ({ page }) => {
    const path = '/__file-upload-fixture';
    await page.route(`**${path}`, route => route.fulfill({
        contentType: 'text/html',
        body: '<!doctype html><input type="file">',
    }));
    await page.goto(path);
    await page.evaluate(async () => {
        const asset = new URL('/js/filament/forms/components/file-upload.js', location.origin);
        await import(asset.href);
    });
});

test('a cancelled upload rejects before the next attempt succeeds', async ({ page }) => {
    const result = await page.evaluate(async () => {
        const { create } = Reflect.get(window, 'FilePond');
        const attempts = [];
        const pond = create(document.querySelector('input'), {
            instantUpload: false,
            allowMinimumUploadDuration: false,
            server: {
                process(_name, _file, _metadata, load, _error, _progress, abort) {
                    attempts.push(load);
                    return { abort };
                },
            },
        });
        const item = await pond.addFile(new File(['content'], 'file.txt', { type: 'text/plain' }));
        const waitForAttempt = async count => {
            while (attempts.length < count) {
                await new Promise(resolve => requestAnimationFrame(resolve));
            }
        };
        const outcomes = [];
        const process = () => pond.processFile(item.id).then(
            () => outcomes.push('uploaded'),
            result => outcomes.push(result.error.body),
        );
        process();
        await waitForAttempt(1);
        await item.abortProcessing();

        const retry = process();
        await waitForAttempt(2);
        const afterAbort = [...outcomes];
        attempts[1]('uploaded-file-id');
        await retry;
        pond.destroy();
        return { afterAbort, outcomes };
    });

    expect(result).toEqual({
        afterAbort: ['Upload cancelled'],
        outcomes: ['Upload cancelled', 'uploaded'],
    });
});

test('a cropped image retains its crop and records its average colour', async ({ page }) => {
    const metadata = await page.evaluate(async () => {
        const { create } = Reflect.get(window, 'FilePond');
        const pond = create(document.querySelector('input'), {
            instantUpload: false,
            imagePreviewCalculateAverageImageColor: true,
        });
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 8;
        const context = canvas.getContext('2d');
        if (!context) throw new Error('Canvas did not initialize');
        context.fillStyle = 'rgb(223,49,87)';
        context.fillRect(0, 0, 8, 8);
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
        const item = await pond.addFile(new File([blob], 'image.png', { type: 'image/png' }));
        const crop = { zoom: 1.2, rotation: 0, center: { x: 0.3, y: 0.4 } };
        item.setImageCrop(crop);
        await new Promise(resolve => {
            const check = () => {
                if (item.getMetadata('color')) resolve(undefined);
                else requestAnimationFrame(check);
            };
            check();
        });

        const metadata = { crop: item.getMetadata('crop'), color: item.getMetadata('color') };
        pond.destroy();
        return metadata;
    });

    expect(metadata).toEqual({
        crop: { zoom: 1.2, rotation: 0, center: { x: 0.3, y: 0.4 } },
        color: { r: 223, g: 49, b: 87 },
    });
});

for (const activeSeek of [false, true]) {
    const state = activeSeek ? 'during a seek' : 'while idle';
    test(`destroying an audio preview detaches its listeners ${state}`, async ({ page }) => {
        const result = await page.evaluate(async activeSeek => {
            const { create } = Reflect.get(window, 'FilePond');
            const registrations = [];
            const add = EventTarget.prototype.addEventListener;
            const remove = EventTarget.prototype.removeEventListener;
            const capture = options => typeof options === 'boolean' ? options : Boolean(options?.capture);
            const tracked = (target, type) => (type === 'timeupdate' && target instanceof HTMLAudioElement)
                || (target === window && ['mousemove', 'mouseup'].includes(type));
            const live = event => !event.removed && !event.signal?.aborted;
            EventTarget.prototype.addEventListener = function (type, callback, options) {
                if (tracked(this, type)) {
                    registrations.push({
                        target: this, type, callback, capture: capture(options), signal: options?.signal,
                    });
                }
                add.call(this, type, callback, options);
            };
            EventTarget.prototype.removeEventListener = function (type, callback, options) {
                const event = registrations.find(event => live(event) && event.target === this
                    && event.type === type && event.callback === callback && event.capture === capture(options));
                if (event) event.removed = true;
                remove.call(this, type, callback, options);
            };

            const bytes = new Uint8Array(16044);
            const header = new DataView(bytes.buffer);
            for (const [offset, label] of [[0, 'RIFF'], [8, 'WAVE'], [12, 'fmt '], [36, 'data']]) {
                bytes.set(new TextEncoder().encode(String(label)), Number(offset));
            }
            for (const [offset, value] of [[4, 16036], [16, 16], [24, 8000], [28, 16000], [40, 16000]]) {
                header.setUint32(offset, value, true);
            }
            for (const [offset, value] of [[20, 1], [22, 1], [32, 2], [34, 16]]) {
                header.setUint16(offset, value, true);
            }

            const pond = create(document.querySelector('input'), { instantUpload: false, allowAudioPreview: true });
            try {
                await pond.addFile(new File([bytes], 'audio.wav', { type: 'audio/wav' }));
                while (!document.querySelector('audio') || !registrations.some(event => event.type === 'timeupdate')) {
                    await new Promise(resolve => requestAnimationFrame(resolve));
                }

                const audio = document.querySelector('audio');
                const count = () => ({
                    updates: registrations.filter(event => event.target === audio && live(event)).length,
                    seek: registrations.filter(event => event.target === window && live(event)).length,
                });
                if (activeSeek) {
                    document.querySelector('.playhead').dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
                }
                const beforeTeardown = count();
                pond.destroy();
                await new Promise(resolve => requestAnimationFrame(() => resolve(undefined)));
                return { beforeTeardown, afterTeardown: count(), detached: !audio.isConnected };
            } finally {
                EventTarget.prototype.addEventListener = add;
                EventTarget.prototype.removeEventListener = remove;
            }
        }, activeSeek);

        expect(result).toEqual({
            beforeTeardown: { updates: activeSeek ? 0 : 1, seek: activeSeek ? 2 : 1 },
            afterTeardown: { updates: 0, seek: 0 },
            detached: true,
        });
    });
}
