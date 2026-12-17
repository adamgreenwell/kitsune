<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

/**
 * File metadata supplied by a reader before Core maps the source type.
 * DraftSourceProjection validates it with the same rules as a media manifest.
 *
 * @internal
 */
final readonly class SourceMediaAsset
{
    public function __construct(
        public string $sourceType,
        public string $sourceId,
        public string $path,
        public string $originalName,
        public int $size,
        public string $sha256,
    ) {}
}
