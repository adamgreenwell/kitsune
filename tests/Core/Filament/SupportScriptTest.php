<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use Filament\Support\Assets\AssetManager;
use Filament\Support\Assets\Js;
use Filament\Support\Commands\AssetsCommand;
use Filament\Support\SupportServiceProvider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Kitsune\Core\Filament\PatchedSupportScript;
use Livewire\LivewireServiceProvider;

it('publishes versioned Filament support assets and preserves host scripts', function (): void {
    $installed = InstalledVersions::getInstallPath('filament/support');
    $version = InstalledVersions::getVersion('filament/support');
    $stock = $installed.'/dist/index.js';
    $stockDigest = 'da5a76e4463c3cc1033df235193f7b7a0dab1a3e0c0562be11fb31cc28503057';
    $patchedDigest = '042438f79160ec90be8c225508f64239683bdf03bc8428888b7017f6a6ff0951';
    expect(hash_file('sha256', $stock))->toBe($stockDigest, 'Requalify or retire the support patch when the Filament script changes.');

    app()->register(LivewireServiceProvider::class);
    app()->register(SupportServiceProvider::class);

    $assets = app(AssetManager::class);
    $scripts = $assets->getScripts(['filament/support']);
    $support = array_find($scripts, static fn (Js $script): bool => $script->getId() === 'support');
    $public = public_path();
    $scratch = sys_get_temp_dir().'/kitsune-support-script-'.bin2hex(random_bytes(8));
    $files = app(Filesystem::class);
    $files->ensureDirectoryExists($scratch);
    app()->usePublicPath($scratch);

    try {
        $hostPath = $scratch.'/host-support.js';
        $files->copy($stock, $hostPath);
        $custom = Js::make('support', $hostPath)->async();
        $other = Js::make('other', $stock);

        expect($support)->toBeInstanceOf(PatchedSupportScript::class)
            ->and($support->getRelativePublicPath())->toBe('js/filament/support/support.js')
            ->and($custom::class)->toBe(Js::class)
            ->and($custom->getPath())->toBe($hostPath)
            ->and($custom->isAsync())->toBeTrue()
            ->and($other::class)->toBe(Js::class);

        $url = $assets->getScriptSrc('support', 'filament/support');
        $suffix = substr($patchedDigest, 0, 12);
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(AssetsCommand::class));
        $destination = $support->getPublicPath();

        expect($url)->toEndWith("/js/filament/support/support.js?v={$version}-{$suffix}")
            ->and($kernel->call('filament:assets'))->toBe(0)
            ->and(hash_file('sha256', $destination))->toBe($patchedDigest);
        $files->copy($stock, $destination);
        expect(hash_file('sha256', $destination))->toBe($stockDigest)
            ->and($kernel->call('filament:assets'))->toBe(0)
            ->and(hash_file('sha256', $destination))->toBe($patchedDigest)
            ->and($assets->getScriptSrc('support', 'filament/support'))->toBe($url);
    } finally {
        app()->usePublicPath($public);
        $files->deleteDirectory($scratch);
    }
});
