<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Tests\Fixtures;

use InvalidArgumentException;
use Kitsune\Core\Imports\DraftSourceProjection;
use Kitsune\Core\Imports\ImportJson;
use Kitsune\Core\Imports\LocalSourceFile;
use Kitsune\Core\Imports\MigrationAdapter;
use Kitsune\Core\Imports\MigrationSnapshot;
use Kitsune\Core\Imports\SourceConfiguration;
use Kitsune\Core\Imports\SourceMediaAsset;
use Kitsune\Core\Imports\SourceReview;
use stdClass;

/** One catalogue card with an illustration. This exercises the internal reader proposal. */
final class CatalogueFixtureReader implements MigrationAdapter
{
    public function open(SourceConfiguration $source): MigrationSnapshot
    {
        if (! $source instanceof LocalSourceFile) {
            throw new InvalidArgumentException('Expected a local catalogue file.');
        }

        $bytes = file_get_contents($source->path, length: 65537);
        if ($bytes === false || strlen($bytes) > 65536) {
            throw new InvalidArgumentException('Expected a catalogue card of at most 64 KiB.');
        }

        $card = ImportJson::decode($bytes, depth: 4);
        if (! $card instanceof stdClass || count(get_object_vars($card)) !== 7
            || ! is_string($card->id ?? null) || ! is_string($card->title ?? null) || ! is_string($card->slug ?? null)
            || ! is_string($card->image_id ?? null) || ! is_int($card->size ?? null)
            || ! is_string($card->sha256 ?? null) || ! is_bool($card->complete ?? null)) {
            throw new InvalidArgumentException('Expected a single catalogue card.');
        }

        $draft = [
            'source_type' => 'item', 'source_id' => $card->id, 'entry_type' => 'item',
            'title' => $card->title, 'slug' => $card->slug,
            'links' => (object) ['illustration' => [(object) ['source_type' => 'image', 'source_id' => $card->image_id]]],
        ];
        $asset = new SourceMediaAsset('image', $card->image_id, 'photo.png', 'photo.png', $card->size, $card->sha256);
        $origin = 'https://fixture.example.test/';
        $review = new SourceReview(
            schema: [['source_type' => 'item', 'fields' => [['handle' => 'illustration', 'kind' => 'relation', 'cardinality' => 1]]]],
            formerAddresses: [['source_type' => 'item', 'source_id' => $card->id, 'url' => $origin.'?item='.rawurlencode($card->id)]],
        );

        return new DraftSourceProjection(
            'fixture-reader:v1', hash('sha256', $bytes), [$draft], [$asset],
            ['blockers' => $card->complete ? [] : [['position' => 0, 'code' => 'catalogue-incomplete']], 'notices' => []],
            mediaIncluded: true, sourceAddress: $origin, sourceReview: $review,
        );
    }
}
