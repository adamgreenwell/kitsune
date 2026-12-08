<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use DomainException;
use RuntimeException;

/** Only explicit refusals inside an action carry a durable reason. @internal */
enum ImportActionReason: string
{
    case MappingMissing = 'mapping-missing';
    case MappedDraftUnavailable = 'mapped-draft-unavailable';
    case MappedDraftChanged = 'mapped-draft-changed';
    case ApprovedRevisionStale = 'approved-revision-stale';
    case RelationshipDraftChanged = 'relationship-draft-changed';
    case DraftWriteRefused = 'draft-write-refused';
    case MappingWriteRefused = 'mapping-write-refused';
    case RelationshipCheckpointRefused = 'relationship-checkpoint-refused';
    case ReceiptWriteRefused = 'receipt-write-refused';

    public function outcome(): string
    {
        return match ($this) {
            self::MappingMissing, self::MappedDraftUnavailable, self::MappedDraftChanged,
            self::ApprovedRevisionStale, self::RelationshipDraftChanged => 'held',
            self::DraftWriteRefused, self::MappingWriteRefused,
            self::RelationshipCheckpointRefused, self::ReceiptWriteRefused => 'failed',
        };
    }

    public function failure(): DomainException|RuntimeException
    {
        return match ($this) {
            self::MappingMissing => new RuntimeException('The expected import mapping no longer exists.'),
            self::MappedDraftUnavailable => new RuntimeException('The import mapping does not point to an available destination draft of the expected type.'),
            self::MappedDraftChanged => new RuntimeException('The destination draft changed after the previous import.'),
            self::ApprovedRevisionStale => new DomainException('The approved destination revision is stale. Check status, then abandon this approval before preparing a new preview.'),
            self::RelationshipDraftChanged => new DomainException('The destination draft changed before its relationship write.'),
            self::DraftWriteRefused => new RuntimeException('The destination draft write was refused.'),
            self::MappingWriteRefused => new RuntimeException('The import mapping write was refused.'),
            self::RelationshipCheckpointRefused => new RuntimeException('The import relationship checkpoint was refused.'),
            self::ReceiptWriteRefused => new RuntimeException('The import action receipt was refused.'),
        };
    }
}
