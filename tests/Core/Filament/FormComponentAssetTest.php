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
use Kitsune\Core\Filament\PatchedFormComponent;
use Livewire\LivewireServiceProvider;

it('publishes a versioned form component replacement on install and repeated asset publication', function (
    string $componentId,
    string $stockDigest,
    string $patchedDigest,
): void {
    $filament = InstalledVersions::getInstallPath('filament/forms');
    $version = InstalledVersions::getVersion('filament/forms');
    $stock = $filament.'/dist/components/'.$componentId.'.js';
    expect(hash_file('sha256', $stock))->toBe($stockDigest, "Requalify or retire the packaged fix when the Filament {$componentId} asset changes.");

    $assets = new AssetManager;
    app()->instance(AssetManager::class, $assets);
    FilamentAsset::clearResolvedInstance(AssetManager::class);
    app()->register(LivewireServiceProvider::class);
    app()->register(FormsServiceProvider::class);

    $registered = $assets->getAlpineComponents(['filament/forms']);
    $component = array_find($registered, static fn (AlpineComponent $asset): bool => $asset->getId() === $componentId);
    $neighbor = array_find($registered, static fn (AlpineComponent $asset): bool => $asset->getId() === 'color-picker');

    $scratch = sys_get_temp_dir().'/kitsune-form-assets-'.bin2hex(random_bytes(8));
    $public = public_path();
    app()->usePublicPath($scratch);
    $files = app(Filesystem::class);
    $files->ensureDirectoryExists($scratch);

    try {
        $outside = $scratch.'/host-'.$componentId.'.js';
        $files->copy($stock, $outside);
        $custom = AlpineComponent::make($componentId, $outside);

        expect($component)->toBeInstanceOf(PatchedFormComponent::class)
            ->and($custom::class)->toBe(AlpineComponent::class)
            ->and($custom->getPath())->toBe($outside)
            ->and($neighbor::class)->toBe(AlpineComponent::class);

        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(AssetsCommand::class));
        $suffix = substr($patchedDigest, 0, 12);
        $destination = $component->getPublicPath();
        $url = $assets->getAlpineComponentSrc($componentId, 'filament/forms');

        expect($component->getRelativePublicPath())->toBe("js/filament/forms/components/{$componentId}.js")
            ->and($url)->toEndWith("/js/filament/forms/components/{$componentId}.js?v={$version}-{$suffix}")
            ->and($kernel->call('filament:assets'))->toBe(0)
            ->and(hash_file('sha256', $destination))->toBe($patchedDigest)
            ->and(hash_file('sha256', $neighbor->getPublicPath()))->toBe(hash_file('sha256', $neighbor->getPath()));

        $files->copy($stock, $destination);
        expect(hash_file('sha256', $destination))->toBe($stockDigest)
            ->and($kernel->call('filament:assets'))->toBe(0)
            ->and(hash_file('sha256', $destination))->toBe($patchedDigest)
            ->and($assets->getAlpineComponentSrc($componentId, 'filament/forms'))->toBe($url);
    } finally {
        app()->usePublicPath($public);
        $files->deleteDirectory($scratch);
    }
})->with([
    'File Upload' => [
        'file-upload',
        '4282a7d6e33809d18634859240b7502c9cbef51dd588567dd6d5adbcccf3f9db',
        '78eabf30aa420ee142dd5ed310f2eb09ed7ed320e96f6f7c766d16ba4626d161',
    ],
    'Markdown Editor' => [
        'markdown-editor',
        '29d131ef50287d5e9c62f166dc15802e1553a9bcaa03e61c4ff705d30668c26b',
        'bd67d691d901586f4ab037b1f6cb008ef02cce6391692d4820df2b0520853e7b',
    ],
    'Code Editor' => [
        'code-editor',
        '158e20e29925487a50f0b46701dc445b23a8dc543c3c350c945d6d31077a000d',
        'b39551fca22e96675addf265baea987d8cb613f8009ea9b94ca32978664e983a',
    ],
    'Rich Editor' => [
        'rich-editor',
        '31462fc7e681b09d3612a653e21871b8601b56ff7b811fcf8f0650be7191d0fd',
        '5122f7020fe6af15ce51e14821758dcf97dcd68cc63c4693caf614625bb16684',
    ],
]);
