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
    array $replacements,
): void {
    $filament = InstalledVersions::getInstallPath('filament/forms');
    $version = InstalledVersions::getVersion('filament/forms');
    $stock = $filament.'/dist/components/'.$componentId.'.js';
    $stockDigest = (string) hash_file('sha256', $stock);
    expect(array_key_exists($stockDigest, $replacements))->toBeTrue("Requalify or retire the packaged fix when the Filament {$componentId} asset changes.");
    $patchedDigest = $replacements[$stockDigest]['digest'];
    expect(hash_file('sha256', __DIR__.'/../../../packages/core/resources/filament/'.$replacements[$stockDigest]['file']))->toBe($patchedDigest);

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
        [
            '4282a7d6e33809d18634859240b7502c9cbef51dd588567dd6d5adbcccf3f9db' => ['digest' => '78eabf30aa420ee142dd5ed310f2eb09ed7ed320e96f6f7c766d16ba4626d161', 'file' => 'file-upload-5.12.3.js'],
            'afef87793128047cc1b6a253f83e01abc6284d4b664c6c127bfba5ca33faf2ad' => ['digest' => '21495fce267552ce38c83a8e6236c4cbf04399dc86374d8bdb69a17f136ac569', 'file' => 'file-upload-5.12.5.js'],
            '52669e6888fe550c780440cf825961621f19ef1e20d9080d1a6ff2104576586a' => ['digest' => '636fe88c52e30ee03d14ff689fcda1c6b86454202f22fff024441316633ae1db', 'file' => 'file-upload-5.12.6.js'],
            'e5a0f3b1e6be3db19e7dfc5ee17b8bb8ff90bf5518fef6739baebcc220984860' => ['digest' => '506c4fa6fc3d5ecb9bd700fdbd43f51f2dd307e686d77d27b7f0abaa003b4af9', 'file' => 'file-upload-5.12.7.js'],
        ],
    ],
    'Markdown Editor' => [
        'markdown-editor',
        [
            '29d131ef50287d5e9c62f166dc15802e1553a9bcaa03e61c4ff705d30668c26b' => ['digest' => 'bd67d691d901586f4ab037b1f6cb008ef02cce6391692d4820df2b0520853e7b', 'file' => 'markdown-editor-5.12.3.js'],
            '7427006770abe0f4639c53ec34a1014facec67747dc317ce3b43058edbe012c2' => ['digest' => '69de726ed730d4bb4ba3471bc03a406dd8dc1b06170b1d58990b146fc8aed547', 'file' => 'markdown-editor-5.12.5.js'],
        ],
    ],
    'Code Editor' => [
        'code-editor',
        [
            '158e20e29925487a50f0b46701dc445b23a8dc543c3c350c945d6d31077a000d' => ['digest' => 'b39551fca22e96675addf265baea987d8cb613f8009ea9b94ca32978664e983a', 'file' => 'code-editor-5.12.3.js'],
            '502311c9f5cccfe9cbdd61b40782e800ef5279aa5e94ec01ba299bf00c5a0f32' => ['digest' => 'cbe7aff84576f8f7705ffac9098115a087b9f4930adafee6324c86b71fc03c7f', 'file' => 'code-editor-5.12.5.js'],
        ],
    ],
    'Rich Editor' => [
        'rich-editor',
        [
            '31462fc7e681b09d3612a653e21871b8601b56ff7b811fcf8f0650be7191d0fd' => ['digest' => '5122f7020fe6af15ce51e14821758dcf97dcd68cc63c4693caf614625bb16684', 'file' => 'rich-editor-5.12.3.js'],
            '2154c493ad44edd88533c5495493e6e7fc4c160b3e4479d344bedf59997ff703' => ['digest' => 'ef40a13f62be2612a6dd965f7347dafa10cc725547332769efccfd3097788f48', 'file' => 'rich-editor-5.12.5.js'],
        ],
    ],
]);
