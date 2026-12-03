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
            'stock' => '4282a7d6e33809d18634859240b7502c9cbef51dd588567dd6d5adbcccf3f9db',
            'patched' => '78eabf30aa420ee142dd5ed310f2eb09ed7ed320e96f6f7c766d16ba4626d161',
            'file' => 'file-upload-5.12.3.js',
        ],
        'markdown-editor' => [
            'stock' => '29d131ef50287d5e9c62f166dc15802e1553a9bcaa03e61c4ff705d30668c26b',
            'patched' => 'bd67d691d901586f4ab037b1f6cb008ef02cce6391692d4820df2b0520853e7b',
            'file' => 'markdown-editor-5.12.3.js',
        ],
        'code-editor' => [
            'stock' => '158e20e29925487a50f0b46701dc445b23a8dc543c3c350c945d6d31077a000d',
            'patched' => 'b39551fca22e96675addf265baea987d8cb613f8009ea9b94ca32978664e983a',
            'file' => 'code-editor-5.12.3.js',
        ],
        'rich-editor' => [
            'stock' => '31462fc7e681b09d3612a653e21871b8601b56ff7b811fcf8f0650be7191d0fd',
            'patched' => '5122f7020fe6af15ce51e14821758dcf97dcd68cc63c4693caf614625bb16684',
            'file' => 'rich-editor-5.12.3.js',
        ],
    ];

    public static function replace(AlpineComponent $asset): AlpineComponent
    {
        if ($asset::class !== AlpineComponent::class) {
            return $asset;
        }

        $id = $asset->getId();
        $path = $asset->getPath();
        $replacement = self::ASSETS[$id] ?? null;
        if ($replacement === null || $path === null) {
            return $asset;
        }

        $installed = InstalledVersions::getInstallPath('filament/forms');
        $stock = $installed === null ? false : realpath($installed.'/dist/components/'.$id.'.js');
        if ($stock === false || realpath($path) !== $stock || ! is_readable($stock)
            || hash_file('sha256', $stock) !== $replacement['stock']) {
            return $asset;
        }

        return new self($id, __DIR__.'/../../resources/filament/'.$replacement['file']);
    }

    public function getVersion(): string
    {
        return parent::getVersion().'-'.substr(self::ASSETS[$this->getId()]['patched'], 0, 12);
    }
}
