<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament\Resources\Entries\Pages;

use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Kitsune\Core\Filament\Concerns\InteractsWithEntryType;
use Kitsune\Core\Filament\Concerns\RemembersSiteTime;
use Kitsune\Core\Filament\Concerns\SyncsFieldRelations;
use Kitsune\Core\Filament\Resources\Entries\EntryResource;
use Kitsune\Core\Models\EntryType;

class CreateEntry extends CreateRecord
{
    use InteractsWithEntryType;
    use RemembersSiteTime;
    use RestrictsFileUploadsToSchemaComponents;

    // Relation fields are rows in entry_relations, not attributes, so they are
    // carried separately and written after the entry exists (ADR-015).
    use SyncsFieldRelations;

    protected static string $resource = EntryResource::class;

    /**
     * Stamp the entry type the URL already identified.
     *
     * The form supplies title, slug and status. entry_type_id is NOT NULL and
     * appears in no form field, so without this every create fails on a
     * database constraint — and type_handle, which Entry derives from the
     * type, would never be set either.
     *
     * The value is taken from the container instance bound by
     * IdentifyEntryType, which has already proved the type exists, belongs to
     * this org, and is enabled for this site. Re-reading {type} from the URL
     * here would be trusting user input a second time, after it has already
     * been validated once.
     *
     * ⚠️ `mutateEntryDataBeforeCreate`, NOT `mutateFormDataBeforeCreate`, and the rename is
     * load-bearing. Filament's hook is owned by `SyncsFieldRelations`, which strips relation
     * state that is not an entry attribute (ADR-015). Declaring Filament's name here
     * overrode the trait's copy SILENTLY — PHP prefers a class method over a trait method
     * with no diagnostic — so every create of a type with a relation field died on
     * `no such column: relations` while edit worked. Found by review; guarded by
     * `RelationHookOwnershipTest`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateEntryDataBeforeCreate(array $data): array
    {
        $type = app()->bound(EntryType::class) ? app(EntryType::class) : null;

        if ($type instanceof EntryType) {
            $data['entry_type_id'] = $type->getKey();
            $data['type_handle'] = $type->handle;
        }

        return $data;
    }

    /**
     * ⚠️ A MEDIA TYPE HAS NO CREATE PAGE — ADR-042 decision 3. A media entry without bytes is the broken state the design
     * avoids, and its files arrive through the list's Upload action. 404 rather than 403, and before the permission is
     * asked, because the page does not exist for the type whoever asks. Filament asks this on mount, on every Livewire
     * request and on create, so a request built by hand meets it too.
     */
    protected function authorizeAccess(): void
    {
        abort_if(EntryResource::listsMedia(), 404);

        parent::authorizeAccess();
    }

    /** @return array<int, mixed> */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
