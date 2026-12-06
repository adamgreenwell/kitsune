<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament;

use Composer\InstalledVersions;
use Filament\Support\Assets\Js;

/** @internal */
final class PatchedSupportScript extends Js
{
    private const ASSETS = [
        'da5a76e4463c3cc1033df235193f7b7a0dab1a3e0c0562be11fb31cc28503057' => [
            'patched' => '042438f79160ec90be8c225508f64239683bdf03bc8428888b7017f6a6ff0951',
            'file' => 'support-5.12.3.js',
        ],
        '691f0733450205b4d38bf4e38ab1e5f05662f96caf5eada0480a0f85a64bae08' => [
            'patched' => 'f482c3e7c1b273dbeb390540e1da3cce91b514b5b270f418d1611037d5e1aacd',
            'file' => 'support-5.12.5.js',
        ],
    ];

    private ?string $patchedDigest = null;

    public static function replace(Js $script): Js
    {
        $path = $script->getPath();
        if ($script::class !== Js::class || $script->getId() !== 'support' || $path === null) {
            return $script;
        }

        $installed = InstalledVersions::getInstallPath('filament/support');
        $stock = $installed === null ? false : realpath($installed.'/dist/index.js');
        if ($stock === false || realpath($path) !== $stock || ! is_readable($stock)) {
            return $script;
        }

        $replacement = self::ASSETS[hash_file('sha256', $stock)] ?? null;
        if ($replacement === null) {
            return $script;
        }

        $patched = new self('support', __DIR__.'/../../resources/filament/'.$replacement['file']);
        $patched->patchedDigest = $replacement['patched'];

        return $patched;
    }

    public function getVersion(): string
    {
        return parent::getVersion().($this->patchedDigest === null ? '' : '-'.substr($this->patchedDigest, 0, 12));
    }
}
