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
    private const STOCK_DIGEST = 'da5a76e4463c3cc1033df235193f7b7a0dab1a3e0c0562be11fb31cc28503057';

    private const PATCHED_DIGEST = '042438f79160ec90be8c225508f64239683bdf03bc8428888b7017f6a6ff0951';

    public static function replace(Js $script): Js
    {
        $path = $script->getPath();
        if ($script::class !== Js::class || $script->getId() !== 'support' || $path === null) {
            return $script;
        }

        $installed = InstalledVersions::getInstallPath('filament/support');
        $stock = $installed === null ? false : realpath($installed.'/dist/index.js');
        if ($stock === false || realpath($path) !== $stock || ! is_readable($stock)
            || hash_file('sha256', $stock) !== self::STOCK_DIGEST) {
            return $script;
        }

        return new self('support', __DIR__.'/../../resources/filament/support-5.12.3.js');
    }

    public function getVersion(): string
    {
        return parent::getVersion().'-'.substr(self::PATCHED_DIGEST, 0, 12);
    }
}
