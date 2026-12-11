<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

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
    /**
     * @param  list<array<string, mixed>>  $records
     * @param  list<ImportMediaAsset>  $media
     * @param  Diagnostics  $diagnostics
     */
    public function __construct(
        public string $adapter,
        public string $fingerprint,
        public array $records,
        public array $media,
        public array $diagnostics,
        public bool $mediaIncluded,
        public ?string $sourceAddress = null,
        public ?SourceReview $sourceReview = null,
    ) {}

    public function read(): self
    {
        return $this;
    }

    public function close(): void {}
}
