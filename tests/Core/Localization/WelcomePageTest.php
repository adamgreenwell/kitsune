<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

it('reserves welcome diagnostics and the panel link for development', function (string $environment, bool $details): void {
    app()->detectEnvironment(static fn (): string => $environment);
    app()->setLocale('ar');

    $html = view()->file(dirname(__DIR__, 3).'/skeleton/resources/views/welcome.blade.php', [
        'version' => 'example-core-version',
        'adminUrl' => 'https://example.test/operator-panel',
        'direction' => 'rtl',
    ])->render();

    expect($html)->toContain('<html lang="ar" dir="rtl">', '<main lang="en" dir="ltr">', 'This public page is a placeholder.');
    expect(str_contains($html, 'Editors manage content in the admin. This page does not display entries.'))->toBe(! $details);

    foreach ([
        '<dl>',
        'data-testid="core-version"',
        'data-testid="admin-link"',
        'example-core-version',
        config('database.default'),
        PHP_VERSION,
        'Booted',
        '<a ',
        'https://example.test/operator-panel',
    ] as $detail) {
        expect(str_contains($html, $detail))->toBe($details, $detail);
    }
})->with([
    ['production', false],
    ['staging', false],
    ['preview', false],
    ['local', true],
    ['testing', true],
]);
