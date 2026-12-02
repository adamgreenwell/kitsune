<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use Filament\Forms\FormsServiceProvider;
use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Assets\AssetManager;
use Filament\Support\Commands\AssetsCommand;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Kitsune\Core\Filament\PatchedEditorComponent;
use Livewire\LivewireServiceProvider;

it('publishes a versioned editor replacement on install and repeated asset publication', function (
    string $editor,
    string $stockDigest,
    string $patchedDigest,
): void {
    $filament = InstalledVersions::getInstallPath('filament/forms');
    $version = InstalledVersions::getVersion('filament/forms');
    $stock = $filament.'/dist/components/'.$editor.'.js';
    expect(hash_file('sha256', $stock))->toBe($stockDigest, "Requalify or retire the packaged fix when the Filament {$editor} asset changes.");

    $assets = new AssetManager;
    app()->instance(AssetManager::class, $assets);
    FilamentAsset::clearResolvedInstance(AssetManager::class);
    app()->register(LivewireServiceProvider::class);
    app()->register(FormsServiceProvider::class);

    $registered = $assets->getAlpineComponents(['filament/forms']);
    $component = array_find($registered, static fn (AlpineComponent $asset): bool => $asset->getId() === $editor);
    $neighbor = array_find($registered, static fn (AlpineComponent $asset): bool => $asset->getId() === 'color-picker');

    $scratch = sys_get_temp_dir().'/kitsune-editor-assets-'.bin2hex(random_bytes(8));
    $public = public_path();
    app()->usePublicPath($scratch);
    $files = app(Filesystem::class);
    $files->ensureDirectoryExists($scratch);

    try {
        $outside = $scratch.'/host-'.$editor.'.js';
        $files->copy($stock, $outside);
        $custom = AlpineComponent::make($editor, $outside);

        expect($component)->toBeInstanceOf(PatchedEditorComponent::class)
            ->and($custom::class)->toBe(AlpineComponent::class)
            ->and($custom->getPath())->toBe($outside)
            ->and($neighbor::class)->toBe(AlpineComponent::class);

        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(AssetsCommand::class));
        $suffix = substr($patchedDigest, 0, 12);
        $destination = $component->getPublicPath();
        $url = $assets->getAlpineComponentSrc($editor, 'filament/forms');

        expect($component->getRelativePublicPath())->toBe("js/filament/forms/components/{$editor}.js")
            ->and($url)->toEndWith("/js/filament/forms/components/{$editor}.js?v={$version}-{$suffix}")
            ->and($kernel->call('filament:assets'))->toBe(0)
            ->and(hash_file('sha256', $destination))->toBe($patchedDigest)
            ->and(hash_file('sha256', $neighbor->getPublicPath()))->toBe(hash_file('sha256', $neighbor->getPath()));

        $files->copy($stock, $destination);
        expect(hash_file('sha256', $destination))->toBe($stockDigest)
            ->and($kernel->call('filament:assets'))->toBe(0)
            ->and(hash_file('sha256', $destination))->toBe($patchedDigest)
            ->and($assets->getAlpineComponentSrc($editor, 'filament/forms'))->toBe($url);
    } finally {
        app()->usePublicPath($public);
        $files->deleteDirectory($scratch);
    }
})->with([
    'Markdown Editor' => [
        'markdown-editor',
        '29d131ef50287d5e9c62f166dc15802e1553a9bcaa03e61c4ff705d30668c26b',
        'a0cfb9e47abb06a73ac33f73955ab4a6e4e4cb169f43816014f527eb6c5805c9',
    ],
    'Code Editor' => [
        'code-editor',
        '158e20e29925487a50f0b46701dc445b23a8dc543c3c350c945d6d31077a000d',
        '8e55ab0dbef4def84100030d17ac88a2316c5c968a5d8ebc709d0673ad5ad15f',
    ],
    'Rich Editor' => [
        'rich-editor',
        '31462fc7e681b09d3612a653e21871b8601b56ff7b811fcf8f0650be7191d0fd',
        '5122f7020fe6af15ce51e14821758dcf97dcd68cc63c4693caf614625bb16684',
    ],
]);
