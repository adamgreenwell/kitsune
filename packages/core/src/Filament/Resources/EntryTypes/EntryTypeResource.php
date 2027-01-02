<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament\Resources\EntryTypes;

use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kitsune\Core\Auth\Permissions;
use Kitsune\Core\Filament\Icons;
use Kitsune\Core\Filament\Resources\EntryTypes\Pages\CreateEntryType;
use Kitsune\Core\Filament\Resources\EntryTypes\Pages\EditEntryType;
use Kitsune\Core\Filament\Resources\EntryTypes\Pages\ListEntryTypes;
use Kitsune\Core\Media\MediaFormats;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Field;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Validation\Rule;
use RuntimeException;

/**
 * The entity type builder — Phase 4's flagship, and the reason the schema
 * engine exists rather than a fixed set of content types.
 *
 * Unlike EntryResource this is an ORDINARY resource with ordinary routes: the
 * type is the record here, not a path segment, so ADR-012's constraint does
 * not apply and nothing is parameterised.
 */
class EntryTypeResource extends Resource
{
    protected static ?string $model = EntryType::class;

    protected static ?string $slug = 'entry-types';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    /** Navigation is supplied explicitly by the panel (ADR-012). */
    protected static bool $shouldRegisterNavigation = false;

    /**
     * ⚠️ NOT tenant-scoped, and this is a correctness statement.
     *
     * Filament's tenant is the Site (ADR-021), and it scopes every resource
     * through a relationship on the tenant. Schema is **org-owned**, not
     * site-owned — an entry type is available to a site through
     * `entry_type_availability`, which is a different question from ownership
     * — so `EntryType` has no `site()` relationship and Filament's automatic
     * scope is the wrong scope, not a missing one.
     *
     * Without this the page 500s outright:
     * `LogicException: The model [EntryType] does not have a relationship
     * named [site]`. Found by opening a browser, with the PHP suite green —
     * the same shape of defect as the ADR-012 spike, and the reason ADR-024
     * makes the browser layer mandatory rather than optional.
     *
     * Isolation is supplied by `getEloquentQuery()` instead, explicitly.
     */
    protected static bool $isScopedToTenant = false;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identity')
                ->description(__('kitsune::admin.type_handle_description'))
                ->schema([
                    TextInput::make('handle')
                        ->required()
                        ->maxLength(64)
                        ->helperText(__('kitsune::admin.type_handle_help'))
                        // Reserved handles are enforced at save (ADR-012), but
                        // a form error beats an exception the author cannot act
                        // on — so the same list is surfaced here as validation.
                        ->rules([
                            'regex:/^[a-z][a-z0-9_]*$/',
                            fn (): callable => static function (string $attribute, mixed $value, callable $fail): void {
                                if (in_array(strtolower((string) $value), EntryType::RESERVED_HANDLES, true)) {
                                    $fail("[{$value}] collides with a route segment and cannot be a type handle.");
                                }
                            },
                            // ⚠️ scopedUnique, never Laravel's unique — AND
                            // constrained to this org by hand.
                            //
                            // `EntryType` is #[Unscoped], so `newQuery()`
                            // starts from EVERY org's types: the rule rejected
                            // a handle another customer happens to use, which
                            // both leaks that they use it and refuses a
                            // combination `UNIQUE (org_id, handle)` permits.
                            // The resource's own constrained listing query is
                            // not inherited by validation.
                            //
                            // The exact org, not `availableToCurrentOrg()`:
                            // that also matches global types, and a global
                            // handle SHOULD be shadowable by an org's own.
                            fn (?EntryType $record): mixed => Rule::scopedUnique(
                                EntryType::class,
                                'handle',
                                $record?->getKey(),
                                fn ($query) => $query->where('org_id', app(Context::class)->orgId()),
                            ),
                        ])
                        ->disabled(fn (?EntryType $record): bool => $record?->exists === true)
                        ->dehydrated(),
                    TextInput::make('name')->required()->maxLength(255)->label(__('kitsune::admin.singular_name')),
                    TextInput::make('plural_name')->required()->maxLength(255),
                    Select::make('icon')
                        ->label(__('kitsune::admin.icon'))
                        // ⚠️ A SELECT, not free text. This column is rendered
                        // into the navigation on every admin page, and Blade
                        // Icons throws on a name it cannot resolve — so a typo
                        // here used to return 500 from every page in the org's
                        // admin, including this one. Searchable because there
                        // are 648 of them.
                        ->options(Icons::options())
                        ->searchable()
                        ->native(false)
                        ->helperText(__('kitsune::admin.icon_help')),
                    Textarea::make('description')->rows(2)->columnSpanFull(),
                    /*
                     * ⚠️ OFFERED ON CREATE ONLY, AND THE FORM IS NOT THE LOCK. `EntryType::guardMediaFlag()` refuses
                     * the change on every evented save, and `columnsRequiringModelSave()` refuses it in bulk and
                     * through a quiet save — this is disabled so an owner is not offered a control the model would
                     * refuse (ADR-042 decision 1). Disabled fields are not dehydrated, so an edit never sends it.
                     */
                    Toggle::make('is_media')
                        ->label(__('kitsune::media.type.holds_media'))
                        ->helperText(fn (?EntryType $record): string => $record?->exists === true
                            ? __('kitsune::media.type.holds_media_locked')
                            : __('kitsune::media.type.holds_media_help'))
                        ->disabled(fn (?EntryType $record): bool => $record?->exists === true)
                        ->live()
                        ->columnSpanFull(),
                    /*
                     * ⚠️ THE FILES A MEDIA TYPE ACCEPTS — Adam, decision 33. Kept under `settings.accepts` by the pages,
                     * which leave the rest of `settings` as it was (`acceptsIntoSettings()`). Every format ticked is the
                     * setting left out, which accepts every format, one added later included; the model refuses a list
                     * that names none, or names something that is not a format.
                     */
                    CheckboxList::make('media_accepts')
                        ->label(__('kitsune::media.type.accepts'))
                        ->helperText(__('kitsune::media.type.accepts_help'))
                        ->options(array_map(static fn (array $format): string => $format['name'], MediaFormats::ALL))
                        ->default(array_keys(MediaFormats::ALL))
                        ->required()
                        ->bulkToggleable()
                        ->columns(4)
                        ->visible(fn (Get $get): bool => (bool) $get('is_media'))
                        ->columnSpanFull(),
                ])
                ->columns(2),

            Section::make('Privacy')
                ->description(__('kitsune::admin.subject_description'))
                ->schema([
                    Select::make('subject_field_id')
                        ->label(__('kitsune::admin.subject_identifier'))
                        ->options(fn (?EntryType $record): array => $record === null ? [] : Field::query()
                            ->where('entry_type_id', $record->getKey())
                            ->with('fieldStorage')
                            ->get()
                            ->mapWithKeys(fn (Field $field): array => [$field->getKey() => $field->label])
                            ->all())
                        // ⚠️ Offered and unsaveable is worse than not offered.
                        //
                        // Every field was listed, and `guardSubjectShape()`
                        // refuses a multi-valued one, a multi-select, or a
                        // relation that permits several targets — so choosing
                        // one produced a save that threw. Disabled rather than
                        // filtered out, so an author looking for a field they
                        // expected can see it is there and read why below,
                        // instead of concluding the admin has lost it.
                        //
                        // The SAME predicate the model refuses on, deliberately:
                        // written twice, the selector and the guard drift, which
                        // is the failure invariant 14 exists for.
                        ->disableOptionWhen(fn (string $value, ?EntryType $record): bool => $record !== null
                            && self::subjectRefusalFor($record, $value) !== null)
                        ->searchable()
                        ->helperText(fn (?EntryType $record): string => match (true) {
                            $record === null => __('kitsune::admin.subject_unavailable'),
                            default => self::subjectHelperText($record),
                        })
                        ->disabled(fn (?EntryType $record): bool => $record === null),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // One `exists` subquery for the Subject column's state, rather than a query per row.
            ->modifyQueryUsing(fn (Builder $query): Builder => self::withPersonalDataFlag($query))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('handle')->badge()->searchable(),
                TextColumn::make('fields_count')->counts('fields')->label(__('kitsune::admin.fields')),
                IconColumn::make('is_system')
                    ->boolean()
                    ->label(__('kitsune::admin.system'))
                    ->tooltip('Global types belong to every org and cannot be edited here.'),
                // The compliance surface, in the list rather than buried:
                // a type holding personal data with no subject nominated is a
                // hole a subject-access request cannot see (ADR-020).
                //
                // ⚠️ THREE STATES, NOT TWO. A fresh install showed the warning on
                // every type, because the column flagged any type with no subject
                // nominated whether or not it held personal data. A type holding
                // none needs no subject, and warning about it teaches people to
                // ignore the warning that matters. See `subjectState()`.
                IconColumn::make('subject_field_id')
                    ->label(__('kitsune::admin.subject'))
                    ->getStateUsing(fn (EntryType $record): string => self::subjectState($record))
                    ->icon(fn (string $state): Heroicon => match ($state) {
                        'nominated' => Heroicon::OutlinedCheckCircle,
                        'missing' => Heroicon::OutlinedExclamationTriangle,
                        default => Heroicon::OutlinedMinus,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'nominated' => 'success',
                        'missing' => 'warning',
                        default => 'gray',
                    })
                    ->tooltip(fn (EntryType $record): string => match (self::subjectState($record)) {
                        'nominated' => 'A data subject identifier is nominated.',
                        'missing' => 'Holds personal data with no subject identifier nominated, so a subject-access request cannot find what it holds (ADR-020).',
                        default => 'Holds no personal data, so it needs no subject identifier.',
                    }),
            ])
            // ⚠️ Global types are VISIBLE and not writable.
            //
            // `getEloquentQuery()` deliberately includes `org_id IS NULL`, so
            // an org sees the system types it shares — and with unconditional
            // actions it could edit or bulk-delete schema every other org
            // depends on. Hiding the edit page's delete button was not enough:
            // an ordinary save and a table bulk delete both went through.
            ->recordActions([
                EditAction::make()->visible(fn (EntryType $record): bool => self::ownsRecord($record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->extraModalWindowAttributes(['x-kitsune-modal-dismissal.bulk' => ''], merge: true)
                        ->authorize(fn (): bool => self::canDeleteAny())
                        ->action(self::deleteSelected(...)),
                ]),
            ])
            ->defaultSort('ordering');
    }

    /**
     * Schema editing is owner-only in v1.0 — ADR-033, and review found it open.
     *
     * ⚠️ RBAC EXISTING MADE THIS A HOLE RATHER THAN A DEFAULT. Before #81 every member of an org could do
     * everything the tenancy scopes allowed, so an unguarded builder was consistent. With permissions in
     * place, the seeded copy-editor — `entry.article.view` and `entry.article.update` — could still reach
     * `/admin/{site}/entry-types` and create, rewrite or delete the org's schema. A permission system that
     * governs the content and not the shape of the content governs the smaller half.
     *
     * ⚠️ OWNER-ONLY, AND THE LIMITATION IS REAL. `architecture.md` publishes a vocabulary of five actions on
     * ENTRIES and nothing else, so there is no `schema.manage` to ask for — and inventing one widens the
     * extension surface, which Standing Principle #2 keeps shut until v1.2. So an org cannot delegate schema
     * editing without making somebody an owner. That is written here and in the roadmap rather than left to
     * be discovered.
     *
     * ⚠️ AND IT IS THE ROUTE RATHER THAN THE LINK, the same argument the next method makes: `canViewAny()`
     * is what `canAccess()` returns, so this gates the URL and not merely the sidebar item.
     */
    public static function canViewAny(): bool
    {
        return self::mayEditSchema();
    }

    public static function canCreate(): bool
    {
        return self::mayEditSchema();
    }

    /**
     * ⚠️ FILAMENT ASKS THIS FOR THE BULK ACTION, not `canDelete()` per row — and the action below carried
     * `->authorize(fn (): bool => true)`, which is an explicit "always allowed" that predates there being
     * anything to ask. `deleteSelected()` still refuses global types; this is the authority to reach it.
     */
    public static function canDeleteAny(): bool
    {
        return self::mayEditSchema();
    }

    /**
     * Does the signed-in user hold the owner bypass in the current org?
     *
     * ⚠️ PUBLIC BECAUSE THE FIELDS RELATION MANAGER IS ITS OWN ROUTE and has to ask the same question —
     * review found it authorizing on org ownership alone, so a non-owner refused the edit page could still
     * submit that component and rewrite the schema through it. One predicate, asked twice, rather than two
     * predicates that agree until somebody edits one.
     */
    public static function mayEditSchema(): bool
    {
        $user = Permissions::currentUser();

        return $user !== null && Permissions::isOwner($user);
    }

    /**
     * ⚠️ The ROUTE is the boundary, not the link.
     *
     * `EditAction::visible()` below only decides whether a button is drawn.
     * `/entry-types/{id}/edit` is a URL, and AGENTS.md invariant 6 says
     * anything reachable from one is untrusted — so an admin typing a global
     * type's id got the form, the save, and its field relation manager, and
     * could rewrite schema every other org depends on. Hiding the link removed
     * the link.
     *
     * `EditRecord` calls this from `authorizeAccess()` on mount AND from
     * `hydrate()`, so it gates every Livewire update on the page rather than
     * only the initial GET.
     *
     * Fails closed on a record that is not an EntryType: this resource has one
     * model, and a permissive default here is the wrong direction.
     */
    public static function canEdit(Model $record): bool
    {
        return self::mayEditSchema() && $record instanceof EntryType && self::ownsRecord($record);
    }

    /** Same boundary for deletion, which is the less recoverable half. */
    public static function canDelete(Model $record): bool
    {
        return self::mayEditSchema() && $record instanceof EntryType && self::ownsRecord($record);
    }

    /**
     * Why the named field cannot identify this type's data subject, or null.
     *
     * Resolved through the type's own fields, so a field id belonging to
     * another type cannot be probed for its shape through this form.
     */
    private static function subjectRefusalFor(EntryType $record, string $fieldId): ?string
    {
        $field = Field::query()
            ->where('entry_type_id', $record->getKey())
            ->whereKey($fieldId)
            ->with('fieldStorage')
            ->first();

        return $field === null ? 'That field does not belong to this entry type.' : $record->subjectShapeRefusal($field);
    }

    /** Say what is greyed out and why, rather than leaving it unexplained. */
    private static function subjectHelperText(EntryType $record): string
    {
        $unusable = Field::query()
            ->where('entry_type_id', $record->getKey())
            ->with('fieldStorage')
            ->get()
            ->filter(fn (Field $field): bool => $record->subjectShapeRefusal($field) !== null);

        $base = 'The field identifying the data subject. Leave empty if this type holds no personal data.';

        if ($unusable->isEmpty()) {
            return $base;
        }

        return $base.sprintf(
            ' %d field%s greyed out because a subject identifier has to name one person: %s.',
            $unusable->count(),
            $unusable->count() === 1 ? ' is' : 's are',
            $unusable->pluck('label')->implode(', '),
        );
    }

    /**
     * Whether this row belongs to the current org rather than to everyone.
     *
     * A global type (`org_id IS NULL`) is shared schema: every org sees it and
     * none may change it. Ownership is the test rather than a policy, because
     * Phase 3's RBAC is what will supply policies and this cannot wait for it.
     */
    /**
     * The formats a media type's form shows ticked: those its settings name, or every one where it names none — ADR-042
     * decision 33. One whose list cannot be read shows none ticked, so saving asks for a choice rather than keep it.
     *
     * @param  array<string, mixed>  $data  the form's data, filled from the record
     * @return array<string, mixed>
     */
    public static function acceptsFromSettings(array $data, EntryType $record): array
    {
        if ($record->is_media !== true) {
            return $data;
        }

        try {
            $data['media_accepts'] = MediaFormats::namedBy($record->settings, (string) $record->handle) ?? array_keys(MediaFormats::ALL);
        } catch (RuntimeException) {
            $data['media_accepts'] = [];
        }

        return $data;
    }

    /**
     * The form's formats, into `settings.accepts`, with the rest of `settings` as the record holds it — ADR-042 decision
     * 33. Every format ticked leaves the key out; a form that showed no list — a type that holds no media — changes
     * nothing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function acceptsIntoSettings(array $data, ?EntryType $record): array
    {
        if (! array_key_exists('media_accepts', $data)) {
            return $data;
        }

        $ticked = (array) $data['media_accepts'];
        unset($data['media_accepts']);

        $accepts = array_values(array_filter(array_keys(MediaFormats::ALL), static fn (string $format): bool => in_array($format, $ticked, true)));
        $settings = is_array($record?->settings) ? $record->settings : [];

        if (count($accepts) === count(MediaFormats::ALL)) {
            unset($settings[MediaFormats::SETTING]);
        } else {
            $settings[MediaFormats::SETTING] = $accepts;
        }

        $data['settings'] = $settings === [] ? null : $settings;

        return $data;
    }

    public static function ownsRecord(EntryType $record): bool
    {
        return $record->org_id !== null && (int) $record->org_id === app(Context::class)->orgId();
    }

    /**
     * Delete a selection of entry types, or none of them.
     *
     * ⚠️ Extracted from the action closure so it can be TESTED, because the
     * defect here was partial application and a closure inside a table
     * definition is not reachable from a test.
     *
     * `refuseGlobal()` checks the whole selection up front, but each delete then
     * runs its own cascade refusal — so a selection holding an entry-free type
     * followed by one that still has entries deleted the first and threw on the
     * second. The author saw a failure after part of their schema was already
     * gone, which is the worst way to report one.
     *
     * A transaction rather than a second preflight pass: checking every record
     * first would still race a row inserted between the check and the delete,
     * which is the lesson `ScopedBuilder::guardingCascade()` already learned. It
     * takes its own lock inside this transaction, and Laravel nests via
     * savepoints, so an inner refusal rolls back everything.
     *
     * @param  Collection<int, EntryType>  $records
     */
    public static function deleteSelected(Collection $records): void
    {
        self::refuseGlobal($records);

        DB::transaction(fn () => $records->each->delete());
    }

    /**
     * @param  Collection<int, EntryType>  $records
     */
    private static function refuseGlobal(Collection $records): void
    {
        $global = $records->reject(fn (EntryType $record): bool => self::ownsRecord($record));

        if ($global->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'Entry type%s [%s] %s shared by every organisation and cannot be deleted here.',
                $global->count() === 1 ? '' : 's',
                $global->pluck('handle')->implode(', '),
                $global->count() === 1 ? 'is' : 'are',
            ));
        }
    }

    /**
     * ⚠️ Org-scoped explicitly, because EntryType is `#[Unscoped]`.
     *
     * The attribute is a declaration that this model carries no automatic
     * scope, not permission to ignore isolation — global system types
     * (`org_id IS NULL`) belong to every org, so the query has to say which
     * rows it means rather than relying on a scope that is not there.
     *
     * @return Builder<EntryType|Model>
     */
    public static function getEloquentQuery(): Builder
    {
        return EntryType::constrainToCurrentOrg(parent::getEloquentQuery());
    }

    /**
     * Add whether each type holds personal data, as one `exists` subquery on the list rather than a query per row.
     *
     * @param  Builder<EntryType>  $query
     * @return Builder<EntryType>
     */
    public static function withPersonalDataFlag(Builder $query): Builder
    {
        return $query->withExists([
            'fields as holds_personal_data' => static function (Builder $fields): void {
                $fields->whereHas('fieldStorage', static function (Builder $storage): void {
                    EntryType::constrainToPersonalData($storage);
                });
            },
        ]);
    }

    /**
     * The Subject column's state: `nominated`; `missing`, meaning personal data with no subject to answer a request
     * about; or `not-needed`, meaning the type holds no personal data.
     *
     * ⚠️ `missing` IS ASKED WITH THE COMPLIANCE REPORT'S OWN PREDICATE — `EntryType::constrainToPersonalData()`,
     * through `withPersonalDataFlag()` — so the list and `EntryType::withoutSubjectIdentifier()` cannot disagree
     * about which types are holes. Public so a test can reach it, as the resource's other decisions are: rendering
     * the table needs a Livewire component this suite cannot make (ADR-024).
     */
    public static function subjectState(EntryType $record): string
    {
        return match (true) {
            $record->subject_field_id !== null => 'nominated',
            (bool) $record->getAttribute('holds_personal_data') => 'missing',
            default => 'not-needed',
        };
    }

    public static function getRelations(): array
    {
        return [RelationManagers\FieldsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEntryTypes::route('/'),
            'create' => CreateEntryType::route('/create'),
            'edit' => EditEntryType::route('/{record}/edit'),
        ];
    }
}
