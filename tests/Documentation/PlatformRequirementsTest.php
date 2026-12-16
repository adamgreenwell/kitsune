<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

it('publishes Core’s Filament and Livewire requirements together in the platform table', function (): void {
    $root = dirname(__DIR__, 2);
    $requires = json_decode(file_get_contents($root.'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR)['require'];
    $policy = file($root.'/docs/versioning-and-upgrades.md', FILE_IGNORE_NEW_LINES);
    $row = array_find($policy, static fn (string $line): bool => str_starts_with($line, '| Filament / Livewire |'));

    expect($row)->toContain('`'.$requires['filament/filament'].'`', '`'.$requires['livewire/livewire'].'`');
});

it('directs installation and planning readers to the same platform requirements', function (string $file): void {
    $policy = ($file === 'README.md' ? 'docs/' : '').'versioning-and-upgrades.md#platforms-declared-requirements-versus-qualified-combinations';

    expect(file_get_contents(dirname(__DIR__, 2).'/'.$file))->toContain(']('.$policy.')');
})->with(['README.md', 'docs/architecture.md', 'docs/roadmap.md', 'docs/upgrades.md']);
