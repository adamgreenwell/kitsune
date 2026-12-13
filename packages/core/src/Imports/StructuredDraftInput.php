<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

/**
 * Map structured source records into the shared draft preview.
 *
 * @internal
 */
final readonly class StructuredDraftInput
{
    public function __construct(private StructuredDraftSource $reader, private ImportJournal $journal) {}

    /**
     * @param  array<string, int>  $destinationTypes
     * @param  list<ImportMediaAsset>  $media
     */
    public function preview(
        string $format,
        string $sourceKey,
        string $bytes,
        array $destinationTypes,
        bool $complete,
        array $media = [],
        ?string $mediaRoot = null,
        bool $mediaIncluded = false,
    ): ImportPlan {
        $projection = $this->journal->readSnapshot(
            fn (): DraftSourceProjection => $this->project($format, $bytes, $destinationTypes, $media, $mediaIncluded),
        );
        unset($bytes);

        return $this->journal->previewProjection($sourceKey, $projection, $destinationTypes, $complete, $mediaRoot);
    }

    /**
     * @param  array<string, int>  $destinationTypes
     * @param  list<ImportMediaAsset>  $media
     */
    private function project(string $format, string $bytes, array $destinationTypes, array $media, bool $mediaIncluded): DraftSourceProjection
    {
        $rows = $this->reader->read($format, $bytes);
        $drafts = [];
        $rowBlockers = [];
        foreach ($rows as $position => $row) {
            $draft = $row['record'];
            $type = $draft['entry_type'] ?? null;
            $findings = $row['findings'];
            if (is_string($type) && ! isset($destinationTypes[$type])) {
                $findings[] = ['code' => 'structured-unmapped-entry-type', 'field' => 'entry_type'];
            }
            array_push($findings, ...$row['objectFindings']);
            if ($findings !== []) {
                $rowBlockers[$position] = $findings;
                $drafts[] = [];

                continue;
            }

            $drafts[] = $draft;
        }

        $snapshot = $rows->getReturn();

        return new DraftSourceProjection(
            $format.':v1', $snapshot['fingerprint'], $drafts, $media,
            ['blockers' => $snapshot['findings'], 'notices' => [], 'row_blockers' => $rowBlockers], $mediaIncluded,
        );
    }
}
