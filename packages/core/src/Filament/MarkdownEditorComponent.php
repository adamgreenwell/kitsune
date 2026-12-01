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
final class MarkdownEditorComponent extends AlpineComponent
{
    private const STOCK_SHA256 = '29d131ef50287d5e9c62f166dc15802e1553a9bcaa03e61c4ff705d30668c26b';

    private const PATCHED_SHA256 = 'a0cfb9e47abb06a73ac33f73955ab4a6e4e4cb169f43816014f527eb6c5805c9';

    public static function replace(AlpineComponent $asset): AlpineComponent
    {
        if ($asset::class !== AlpineComponent::class || $asset->getId() !== 'markdown-editor'
            || $asset->getPath() === null) {
            return $asset;
        }

        $installed = InstalledVersions::getInstallPath('filament/forms');
        $stock = $installed === null ? false : realpath($installed.'/dist/components/markdown-editor.js');
        if ($stock === false || realpath($asset->getPath()) !== $stock || ! is_readable($stock)
            || hash_file('sha256', $stock) !== self::STOCK_SHA256) {
            return $asset;
        }

        return new self($asset->getId(), __DIR__.'/../../resources/filament/markdown-editor-5.12.3.js');
    }

    public function getVersion(): string
    {
        return parent::getVersion().'-'.substr(self::PATCHED_SHA256, 0, 12);
    }
}
