<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use InvalidArgumentException;

/**
 * Materialized reader output. Source files and transactions have already closed.
 * Row blockers use one-based positions in records. Report an omitted row in blockers.
 *
 * @internal
 *
 * @phpstan-import-type Finding from ImportPlan
 *
 * @phpstan-type Diagnostics array{blockers: list<Finding>, notices: list<Finding>, row_blockers?: array<array-key, list<array{code: string, field?: string}>>}
 */
final readonly class DraftSourceProjection implements MigrationSnapshot
{
    /** @var list<ImportMediaAsset> */
    public array $media;

    /**
     * @param  list<array<string, mixed>>  $records
     * @param  list<SourceMediaAsset|ImportMediaAsset>  $media
     * @param  Diagnostics  $diagnostics
     */
    public function __construct(
        public string $adapter,
        public string $fingerprint,
        public array $records,
        array $media,
        public array $diagnostics,
        public bool $mediaIncluded,
        public ?string $sourceAddress = null,
        public ?SourceReview $sourceReview = null,
    ) {
        $this->media = self::mediaAssets($media);
    }

    /**
     * Check the runtime values supplied by installed PHP readers.
     *
     * @param  array<array-key, mixed>  $media
     * @return list<ImportMediaAsset>
     */
    private static function mediaAssets(array $media): array
    {
        if (! array_is_list($media)) {
            throw new InvalidArgumentException('The import media inventory must be a list.');
        }

        $assets = [];
        foreach ($media as $asset) {
            if ($asset instanceof SourceMediaAsset) {
                $asset = new ImportMediaAsset($asset->sourceType, $asset->sourceId, $asset->path,
                    $asset->originalName, $asset->size, $asset->sha256);
            } elseif (! $asset instanceof ImportMediaAsset) {
                throw new InvalidArgumentException('The import media descriptor is invalid.');
            }

            $assets[] = $asset;
        }

        return $assets;
    }

    public function read(): self
    {
        return $this;
    }

    public function close(): void {}
}
