<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament;

use Composer\InstalledVersions;
use Filament\Support\Assets\AlpineComponent;

/** @internal */
final class PatchedFormComponent extends AlpineComponent
{
    private const ASSETS = [
        'file-upload' => [
            '4282a7d6e33809d18634859240b7502c9cbef51dd588567dd6d5adbcccf3f9db' => [
                'patched' => '78eabf30aa420ee142dd5ed310f2eb09ed7ed320e96f6f7c766d16ba4626d161',
                'file' => 'file-upload-5.12.3.js',
            ],
            'afef87793128047cc1b6a253f83e01abc6284d4b664c6c127bfba5ca33faf2ad' => [
                'patched' => '21495fce267552ce38c83a8e6236c4cbf04399dc86374d8bdb69a17f136ac569',
                'file' => 'file-upload-5.12.5.js',
            ],
            '52669e6888fe550c780440cf825961621f19ef1e20d9080d1a6ff2104576586a' => [
                'patched' => '636fe88c52e30ee03d14ff689fcda1c6b86454202f22fff024441316633ae1db',
                'file' => 'file-upload-5.12.6.js',
            ],
            'e5a0f3b1e6be3db19e7dfc5ee17b8bb8ff90bf5518fef6739baebcc220984860' => [
                'patched' => '506c4fa6fc3d5ecb9bd700fdbd43f51f2dd307e686d77d27b7f0abaa003b4af9',
                'file' => 'file-upload-5.12.7.js',
            ],
        ],
        'markdown-editor' => [
            '29d131ef50287d5e9c62f166dc15802e1553a9bcaa03e61c4ff705d30668c26b' => [
                'patched' => 'bd67d691d901586f4ab037b1f6cb008ef02cce6391692d4820df2b0520853e7b',
                'file' => 'markdown-editor-5.12.3.js',
            ],
            '7427006770abe0f4639c53ec34a1014facec67747dc317ce3b43058edbe012c2' => [
                'patched' => '69de726ed730d4bb4ba3471bc03a406dd8dc1b06170b1d58990b146fc8aed547',
                'file' => 'markdown-editor-5.12.5.js',
            ],
        ],
        'code-editor' => [
            '158e20e29925487a50f0b46701dc445b23a8dc543c3c350c945d6d31077a000d' => [
                'patched' => 'b39551fca22e96675addf265baea987d8cb613f8009ea9b94ca32978664e983a',
                'file' => 'code-editor-5.12.3.js',
            ],
            '502311c9f5cccfe9cbdd61b40782e800ef5279aa5e94ec01ba299bf00c5a0f32' => [
                'patched' => 'cbe7aff84576f8f7705ffac9098115a087b9f4930adafee6324c86b71fc03c7f',
                'file' => 'code-editor-5.12.5.js',
            ],
        ],
        'rich-editor' => [
            '31462fc7e681b09d3612a653e21871b8601b56ff7b811fcf8f0650be7191d0fd' => [
                'patched' => '5122f7020fe6af15ce51e14821758dcf97dcd68cc63c4693caf614625bb16684',
                'file' => 'rich-editor-5.12.3.js',
            ],
            '2154c493ad44edd88533c5495493e6e7fc4c160b3e4479d344bedf59997ff703' => [
                'patched' => 'ef40a13f62be2612a6dd965f7347dafa10cc725547332769efccfd3097788f48',
                'file' => 'rich-editor-5.12.5.js',
            ],
        ],
    ];

    private ?string $patchedDigest = null;

    public static function replace(AlpineComponent $asset): AlpineComponent
    {
        if ($asset::class !== AlpineComponent::class) {
            return $asset;
        }

        $id = $asset->getId();
        $path = $asset->getPath();
        if (! isset(self::ASSETS[$id]) || $path === null) {
            return $asset;
        }

        $installed = InstalledVersions::getInstallPath('filament/forms');
        $stock = $installed === null ? false : realpath($installed.'/dist/components/'.$id.'.js');
        if ($stock === false || realpath($path) !== $stock || ! is_readable($stock)) {
            return $asset;
        }

        $replacement = self::ASSETS[$id][hash_file('sha256', $stock)] ?? null;
        if ($replacement === null) {
            return $asset;
        }

        $patched = new self($id, __DIR__.'/../../resources/filament/'.$replacement['file']);
        $patched->patchedDigest = $replacement['patched'];

        return $patched;
    }

    public function getVersion(): string
    {
        return parent::getVersion().($this->patchedDigest === null ? '' : '-'.substr($this->patchedDigest, 0, 12));
    }
}
