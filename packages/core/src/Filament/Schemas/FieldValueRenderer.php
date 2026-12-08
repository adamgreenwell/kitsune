<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament\Schemas;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field as FormField;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Kitsune\Core\Auth\Permissions;
use Kitsune\Core\Fields\Cell;
use Kitsune\Core\Fields\Control;
use Kitsune\Core\Fields\FieldConfig;
use Kitsune\Core\Fields\FieldTypeRegistry;
use Kitsune\Core\Filament\Resources\Entries\EntryResource;
use Kitsune\Core\Filament\RichText\BlockDirectionPlugin;
use Kitsune\Core\Media\InlineMediaPresentation;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Relations\EntryRelationResolver;
use Kitsune\Core\Tenancy\Context;

/**
 * Builds the control that edits a field value, and the cell that lists it.
 *
 * The panel half of ADR-029. A field type names a `Control`; this decides which
 * Filament component that is, and it is the ONE place a value's writing direction
 * is applied.
 *
 * ⚠️ THAT SINGULARITY IS THE WHOLE DESIGN, not tidiness. Issue #39 put `dir="auto"`
 * on the title input, then on the title column, then on two more title columns
 * found only in review — three passes, and short of complete twice, because every
 * screen decided for itself. Here no screen decides: `formComponent()` and
 * `tableColumn()` are the only constructors, they always route through
 * `withDirection()`, and `withDirection()` reads the answer from the vocabulary
 * rather than from an argument. There is no code path that builds a field control
 * and skips it.
 *
 * ⚠️ `SettingsSchemaRenderer` is its sibling and not its duplicate. That one renders
 * a field's CONFIGURATION form from `settingsSchema()` — how an operator sets a
 * field up. This renders the field's VALUE — what an editor types into it. Same
 * seam, different subject.
 */
final class FieldValueRenderer
{
    /**
     * Where relation state lives in form data, outside the model's attributes.
     *
     * A constant because the renderer writes it and the pages read it, and a literal in two
     * files is one rename away from a form that silently stops saving relations.
     */
    public const RELATION_STATE_PREFIX = 'relations';

    /**
     * The form control for one field.
     *
     * ⚠️ Multi-value handling wraps the control AFTER direction is applied to it, and
     * that order matters. `Repeater` exposes no input hook, so attaching direction to
     * the repeater would put it on a wrapper and lose per-value resolution — the inner
     * control is what holds text, so the inner control is what carries `dir`.
     */
    public static function formComponent(FieldConfig $config): Component
    {
        $control = self::controlFor($config);
        $inner = self::withDirection(self::buildControl($control, $config), $control);

        /*
         * ⚠️ A RELATION PICKER IS NEVER REPEATER-WRAPPED, and getting this wrong was a 500.
         *
         * `Select::multiple()` already carries a relation's multiplicity, and the picker's
         * state deliberately lives outside the model's attributes. Wrapping it made the
         * REPEATER the outer component — and the repeater is not `dehydrated(false)`, so the
         * whole `relations` key reached the entry as an attribute and the save died on
         * `no such column: relations`.
         *
         * Found by the browser suite: three revision tests started failing because the save
         * they depend on had stopped working. No unit test on the renderer could have seen
         * it, because the defect is in what the SAVE does with the component tree.
         */
        if ($control === Control::EntryPicker || ! $config->isMultiValue()) {
            return self::withheldFromShared(self::describe($inner, $config), $config);
        }

        /*
         * ⚠️ `Repeater::simple()` takes the inner control built at the REPEATER'S OWN
         * state path, not at the field's. Handing it a control made with
         * `TextInput::make('values.summary')` nests the state at
         * `values.summary.*.values.summary` and the field silently stops saving —
         * measured, and the reason the inner control is rebuilt nameless here rather
         * than reusing the one above.
         */
        /*
         * ⚠️ `hiddenLabel()` on the inner control, or every row of the repeater is
         * labelled `Value` and the field's own label disappears — measured in the browser,
         * where `Keywords` was absent from the form and `Value` was present. `simple()`
         * promotes the inner control to the row, so the label that belongs to the FIELD
         * has to stay on the repeater.
         */
        $repeater = Repeater::make(self::statePath($config))
            ->simple(
                self::withDirection(self::buildControl($control, $config, named: false), $control)
                    ->hiddenLabel(),
            );

        if ($control === Control::DateTime) {
            $repeater = self::hydrateEachItemThroughItsPicker($repeater);
        }

        /*
         * ⚠️ THE TYPE'S EFFECTIVE BOUND, NOT THE DECLARED CARDINALITY, which review found this reading.
         * `TextType::maxItems()` narrows the item count when a pattern costs quadratic work per value —
         * an unlimited field with a 5,000-character ceiling publishes `maxItems: 1` — and a form capped
         * from `cardinality()` alone let an author add rows that validation and the published schema
         * both refuse. Three numbers for one bound, and the form was the one that disagreed.
         *
         * Null means unbounded, so only a bound is applied.
         */
        if (($max = self::maxItemsFor($config)) !== null) {
            $repeater = $repeater->maxItems($max);
        }

        return self::describe($repeater, $config);
    }

    /**
     * Run each stored value through the inner picker's hydrating cast, as the save already runs the other half.
     *
     * ⚠️ A MULTI-VALUE INSTANT MOVED BY THE SITE'S OFFSET ON EVERY UNTOUCHED SAVE. Filament's simple repeater wraps
     * each stored value as an item raw (`Repeater::hydrateItems()`) and never runs the inner control's state cast
     * on the way in, while on the way out `DateTimeStateCast::get()` does run — reading whatever the item holds as
     * wall-clock time in the picker's zone. Stored `13:00` UTC was read as 13:00 in New York and saved as 17:00,
     * then 21:00 on the next save; measured, and the item showed the raw ISO string, which a datetime input
     * cannot display. With no timezone on the picker the same skipped cast was lossless, which is why it went
     * unseen until `SiteTime::picker()` gave the inner control one.
     *
     * Only for an instant: the gap is Filament's and general, but a date, a number and the rest round-trip through
     * a skipped cast unchanged, and this is the control the timezone makes lossy.
     *
     * ⚠️ IT REPLACES THE REPEATER'S OWN HOOK, because `afterStateHydrated()` holds one callback — so it runs
     * `hydrateItems()` first, which is all the replaced hook did.
     */
    private static function hydrateEachItemThroughItsPicker(Repeater $repeater): Repeater
    {
        return $repeater->afterStateHydrated(static function (Repeater $component): void {
            $component->hydrateItems();

            $picker = $component->getSimpleField();
            $items = $component->getRawState();

            if ($picker === null || ! is_array($items)) {
                return;
            }

            $name = $picker->getName();

            foreach ($items as $key => $item) {
                if (! is_array($item) || ! array_key_exists($name, $item)) {
                    continue;
                }

                $itemPicker = $component->getChildSchema($key)?->getComponents()[0] ?? $picker;
                foreach ($itemPicker->getStateCasts() as $cast) {
                    $item[$name] = $cast->set($item[$name]);
                }

                $items[$key] = $item;
            }

            $component->rawState($items);
        });
    }

    /**
     * The table column for one field, or null when the kind is not listed.
     *
     * Null rather than a hidden column: a `Cell::None` value has no useful one-line
     * form, and a column that truncates a document to forty characters costs a query
     * and tells the reader nothing.
     */
    public static function tableColumn(FieldConfig $config): ?Column
    {
        $cell = self::controlFor($config)->cell();

        if (! $cell->isListed()) {
            return null;
        }

        $column = self::buildCell($cell, $config)->label($config->label());

        // ⚠️ A table cell has only `extraAttributes()` — there is no input — so the
        // hook is not looked up here. Filament puts these on the element holding the
        // text, which is an inner `div.fi-ta-text-item` rather than the `<td>`: the
        // browser tests locate by text for exactly that reason.
        return $cell->direction()->needsAutoAttribute()
            ? $column->extraAttributes(['dir' => 'auto'])
            : $column;
    }

    /**
     * The control kind this field's type names.
     *
     * Resolved through the registry rather than a method on the model, matching how
     * `FieldStorage` already reaches `strategy()`, `projection()` and
     * `promotedColumn()` — one way in, so a module's type resolves the same way.
     */
    private static function controlFor(FieldConfig $config): Control
    {
        return app(FieldTypeRegistry::class)->get((string) $config->storage->type)->control();
    }

    /**
     * Applies the value's writing direction to the component that will hold it.
     *
     * ⚠️ THE CHOKEPOINT, and the only place a `dir` attribute is set on a field
     * control. Every path through `formComponent()` passes here, the direction comes
     * from the `Control` rather than from an argument, and `Control::direction()` is an
     * exhaustive `match` that PHPStan fails when a case is added. So a caller cannot
     * pass the wrong answer, and a new control kind cannot arrive without one.
     *
     * ⚠️ THE ATTACHMENT POINT IS ASKED OF THE COMPONENT, NOT DECLARED PER CONTROL.
     * Filament has no interface for `extraInputAttributes()` — only a trait, which
     * cannot be a type hint — and it is absent from `Toggle`, `KeyValue` and `Repeater`
     * (measured on v5.7.8), so calling it blindly is a fatal error on three of the
     * components built here. A hand-maintained control-to-mechanism table would encode
     * Filament's API surface in Kitsune and drift the moment a component gained or lost
     * the trait; an `instanceof` chain cannot disagree with the object in front of it.
     *
     * ⚠️ The chain is INLINE rather than behind a predicate, because a bool-returning
     * helper does not narrow the type and the only ways to make it compile would be a
     * PHPStan suppression or an inline `@var` — both forbidden here, and both of which
     * would trade a real check for a silenced one. `ValueDirectionRenderingTest` asserts
     * the outcome instead: for every control, the attribute lands where the vocabulary
     * says it should.
     *
     * ⚠️ `extraAttributes()` is the weaker attachment, and it is weaker in a specific way:
     * `dir` inherits down the DOM, so a wrapper resolves ONCE from the first strong
     * directional character inside it. A `KeyValue` editor holding an Arabic row and a
     * Latin row renders the second in the first's direction. Used where there is no input
     * hook, so the alternative is no direction at all — recorded as a residual in
     * `docs/accessibility-inventory.md` rather than left to be discovered.
     *
     * ⚠️ A SELECT TAKES BOTH, because Filament renders two different controls under one
     * component. A plain select is a native `<select>` and honours the input attribute; a
     * `searchable()` or `multiple()` one is a combobox BUILT IN JAVASCRIPT
     * (`forms/dist/components/select.js`) whose button never sees a PHP attribute bag.
     * Measured on v5.7.8: the relation picker carried no `dir` ANYWHERE in its field while
     * every other value on the same form carried one, so an Arabic entry title laid out
     * left-to-right. The wrapper is server-rendered and `dir` inherits, so the combobox
     * resolves from it.
     *
     * Both are applied rather than branching on `isSearchable()` / `isMultiple()`: those are
     * runtime state that a later builder call can still change after this one runs, and a
     * branch that guesses wrong fails SILENTLY by omitting direction — the failure mode this
     * whole seam exists to make impossible.
     */
    private static function withDirection(FormField $component, Control $control): FormField
    {
        if (! $control->needsAutoDirection()) {
            return $component;
        }

        if ($component instanceof Select) {
            return $component
                ->extraInputAttributes(['dir' => 'auto'])
                ->extraAttributes(['dir' => 'auto'])
                ->extraAlpineAttributes(['x-kitsune-select-direction' => '']);
        }

        if ($component instanceof TextInput
            || $component instanceof Textarea
            || $component instanceof RichEditor
            || $component instanceof DatePicker
            || $component instanceof DateTimePicker) {
            return $component->extraInputAttributes(['dir' => 'auto']);
        }

        return $component->extraAttributes(['dir' => 'auto']);
    }

    /** The Filament component for a control kind, before description or direction. */
    private static function buildControl(Control $control, FieldConfig $config, bool $named = true): FormField
    {
        $path = $named ? self::statePath($config) : null;

        return match ($control) {
            Control::Line => TextInput::make($path ?? 'value')
                ->maxLength((int) $config->setting('maxLength', 255)),
            Control::Paragraph => Textarea::make($path ?? 'value')->rows(4),
            /*
             * ⚠️ THE PLUGIN IS ATTACHED HERE RATHER THAN ON A MODEL, which is ADR-029's seam exactly:
             * core describes a control and the panel builds it. Filament's other route is
             * `registerRichContent()` on a model, and it would not fit a dynamic state path like
             * `values.summary` anyway. See `BlockDirectionPlugin` — without it the editor drops the
             * `dir` every stored block carries (issue #67).
             */
            Control::RichText => RichEditor::make($path ?? 'value')
                ->plugins([new BlockDirectionPlugin])
                ->extraAttributes(static function () use ($config): array {
                    $record = $config->record;
                    $value = $record?->values[$config->handle()] ?? null;
                    $site = app(Context::class)->site();
                    if ($record === null || $site === null || ! is_string($value)) {
                        return [];
                    }
                    $urls = InlineMediaPresentation::staffUrls($record, $site, $value);

                    return $urls === [] ? [] : [
                        'data-kitsune-inline-preview' => base64_encode(json_encode($urls, JSON_THROW_ON_ERROR)),
                    ];
                }, merge: true)
                /*
                 * ⚠️ NO FILE ATTACHMENTS — ADR-042 decision 4. Filament's are on by default and store to the
                 * `public` disk with no entry, no `MediaIntake` and no pruning: a second path to disk that "one path
                 * to secure" does not know about. An image belongs in a relation field to a media entry; an inline
                 * `<img>` stays allowed by the sanitiser and gains no upload path.
                 */
                ->fileAttachments(false)
                /*
                 * ⚠️ AND ITS ACTION REPLACED, because turning attachments off does not unregister it. Filament's
                 * `attachFiles` stays a default action whose modal holds a `FileUpload` — an upload field the schema
                 * restriction admits once the action is mounted, and whose handler mints a `temporaryUrl()`. Mounted
                 * by a hand-built request, an action's schema is cached without asking whether it is hidden, so this
                 * one is hidden AND has no schema: there is nothing in it to upload to.
                 */
                ->registerActions([Action::make('attachFiles')->hidden()]),
            Control::Number => TextInput::make($path ?? 'value')->numeric(),
            Control::Toggle => Toggle::make($path ?? 'value'),
            // ⚠️ No timezone for a date — see `SiteTime`. An instant is entered in the site's.
            Control::Date => DatePicker::make($path ?? 'value'),
            Control::DateTime => SiteTime::picker($path ?? 'value'),
            Control::Choice => Select::make($path ?? 'value')->options(self::options($config)),
            Control::Choices => Select::make($path ?? 'value')
                ->multiple()
                ->options(self::options($config)),
            Control::EntryPicker => self::entryPicker($path ?? 'value', $config),
            Control::KeyValue => KeyValue::make($path ?? 'value'),
        };
    }

    /**
     * A searchable picker over the entries this relation may target.
     *
     * ⚠️ SEARCH RESULTS, NOT A PRELOADED LIST. An org's entry table is not a dropdown —
     * preloading it makes opening a form O(total entries) in time and memory, which is the
     * same defect the public site lookup had and the same 1 vCPU / 1 GB floor (ADR-027) it
     * would spend. Filament asks for matches as the author types.
     *
     * ⚠️ IT NEVER REACHES THE MODEL, and that is the load-bearing part. Every other control
     * writes to `values.{handle}`; a relation must not, because the value-conversion
     * pipeline would then store an array of entry IDs in the JSON column — which is
     * precisely what ADR-015 forbids and the reason `entry_relations` exists: JSON cannot
     * answer "what points at me?" without a full scan, and cascade-on-delete becomes
     * application code that is eventually wrong.
     *
     * So the state lives under `relations.{handle}` and is `dehydrated(false)`. The pages
     * hydrate it from `Entry::linkedIdsForField()` and write it with
     * `syncFieldRelations()` after the entry itself is saved — a relation needs the source
     * entry to exist, so it cannot be part of the same attribute write.
     *
     * ⚠️ The target constraint MIRRORS the validation rule rather than restating it.
     * `RelationType::elementValidationRules()` already narrows to `type_handle IN
     * (targetTypes)` through `scopedExists`, with an empty list meaning "any type". A picker
     * that offered a different set would let an author choose something the save then
     * refuses.
     */
    private static function entryPicker(string $path, FieldConfig $config): Select
    {
        $targets = self::relationTargets($config);

        /*
         * ⚠️ ONE PREDICATE, EVERY CALLBACK. Review found the target constraint applied to the
         * search only, so the label resolvers happily named an entry of a forbidden type — and
         * Filament uses `getOptionLabelsUsing()` to VALIDATE a multiple select's submitted
         * options. A forged id, or a selection whose entry type changed while the form was
         * open, therefore passed form validation and was refused later by
         * `EntryRelation::guardTargetType()`: an exception after the entry had saved, rather
         * than a validation message the author could act on.
         *
         * Defined once and applied everywhere, because three copies of a constraint is two
         * places for it to be forgotten — which is what happened. `relationLabels()` is the
         * label half of the same predicate: it applies both constraints and then makes ONE
         * exception, for a link the record already holds. See its docblock.
         */
        /*
         * ⚠️ AND THE USER'S OWN `view` GRANTS NARROW IT FURTHER, which review found missing. A policy is
         * asked about a record somebody already holds; Eloquent never consults one while BUILDING a query,
         * so this picker returned titles of types the same user is refused at the URL — an article editor
         * could enumerate product names through the search box. `EntryPolicy` cannot close that, because the
         * leak is in the query rather than in the record.
         *
         * `null` means unrestricted — an owner, or the explicit `entry.*.view` wildcard — and an empty list
         * means nothing, which `whereIn` renders as no rows. Collapsing those two is the mistake that would
         * either open it to everybody or close it to owners.
         */
        $user = Permissions::currentUser();

        $search = static function (string $search) use ($targets, $user, $config): array {
            /*
             * ⚠️ `whereLike(..., caseSensitive: false)` RATHER THAN `like`, because `LIKE` is
             * case-SENSITIVE on PostgreSQL and case-insensitive on SQLite and a default MySQL
             * collation. A plain `like` meant an author on Postgres could not find
             * "Course maintenance" by typing `course`, while the same interaction worked on
             * the other two engines — the driver-divergence class AGENTS.md invariant 5 is
             * about, found by review. Laravel emits `ILIKE` on Postgres and folds case
             * elsewhere, so one expression means one thing on all three.
             */
            // The Org key lets Site and shared rows use the same ordered index (ADR-042).
            $query = Permissions::constrainToViewable(self::relationScope($targets), $user)
                ->where('entries.org_id', app(Context::class)->orgId())
                ->whereLike('title', '%'.$search.'%', caseSensitive: false);

            $optionLimit = 50;
            $options = [];
            $subject = $config->field !== null && $config->field->entryType?->subject_field_id === $config->field->id;
            foreach ($query->orderBy('title')->orderBy('id')->limit($optionLimit)->get(['id', 'title', 'translation_group', 'site_id']) as $entry) {
                $hasTwoChoices = ! $subject && $entry->translation_group !== null && $entry->site_id !== null;
                // Keep Follow and Pin together when the next row would exceed the option limit.
                if (count($options) + ($hasTwoChoices ? 2 : 1) > $optionLimit) {
                    break;
                }

                $title = (string) $entry->title;
                if ($hasTwoChoices) {
                    $options['follow:'.$entry->id] = $title.' · '.__('Follow translations');
                    $options['pin:'.$entry->id] = $title.' · '.__('Pin this entry');
                } else {
                    $options[$entry->id] = $title;
                }
            }

            return $options;
        };

        $picker = Select::make($path)
            ->searchable()
            ->getSearchResultsUsing($search)
            /*
             * ⚠️ Needed as well as the search, or a SAVED value renders as its bare id: the options list
             * is empty until the author types, so Filament has nothing to resolve the current selection
             * against.
             *
             * ⚠️ AND IT RESOLVES THROUGH `relationLabels()`, WHICH KNOWS THE RECORD — see that method. A
             * resolver that only applied the viewer's grants withheld the label of a link the entry
             * ALREADY holds, and Filament reads a missing label as an invalid option: the editor could
             * not save a title change. `$record` is one of Filament's own evaluation parameters, so the
             * callback can ask what this entry already points at.
             */
            ->getOptionLabelUsing(static fn (mixed $value, ?Model $record): ?string => self::relationPickerLabels(
                [$value],
                $config,
                $record,
            )[(string) $value] ?? null)
            ->dehydrated(false);

        if (! $config->isMultiValue()) {
            // Cardinality 1 is one target.
            return $picker;
        }

        /*
         * ⚠️ `getOptionLabelsUsing` — PLURAL — as well as the singular one, and the singular
         * alone is a 500. Filament validates a `multiple()` select's selected options and
         * refuses outright without it: "failed to validate the field's selected options
         * because it did not have an [options()] or [getOptionLabelsUsing()] configuration".
         * The singular hook is what renders a saved value; the plural one is what lets a
         * multi-select save at all.
         */
        $picker = $picker
            ->multiple()
            ->getOptionLabelsUsing(static fn (array $values, ?Model $record): array => self::relationPickerLabels(
                $values,
                $config,
                $record,
            ));

        /*
         * ⚠️ A FINITE CARDINALITY IS A BOUND THE FORM MUST STATE, and omitting it turned a
         * validation message into a stack trace. `multiple()` on its own is unbounded, so a
         * relation declared with cardinality 2 let an author pick a third target; the save
         * then reached `EntryRelation::guardCardinality()`, which throws. The author saw a
         * 500 rather than "you may select at most 2", and the bound was enforced only after
         * they had done the work.
         *
         * The repeater path above already does this, which is the tell — one control kind
         * honoured the bound and the other did not. Found by review, and it went unnoticed
         * because the seeded relation field is unlimited (-1), so nothing exercised a finite
         * one.
         *
         * -1 means unbounded, so only a positive bound is applied.
         */
        if (($max = self::maxItemsFor($config)) !== null) {
            $picker = $picker->maxItems($max);
        }

        return $picker;
    }

    /**
     * @param  list<mixed>  $values
     * @return array<int|string, string>
     */
    private static function relationPickerLabels(array $values, FieldConfig $config, ?Model $record): array
    {
        $pins = [];
        $entries = [];
        $following = [];
        $groups = [];
        $storedPins = [];
        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }

            if (preg_match('/^pin:([1-9][0-9]*)$/D', (string) $value, $match)) {
                $pins[$value] = (int) $match[1];
            } elseif (preg_match('/^follow:([1-9][0-9]*)$/D', (string) $value, $match)) {
                $following[$value] = (int) $match[1];
            } elseif (preg_match('/^group-link:([1-9][0-9]*)$/D', (string) $value, $match)) {
                $groups[$value] = (int) $match[1];
            } elseif (preg_match('/^pin-link:([1-9][0-9]*)$/D', (string) $value, $match)) {
                $storedPins[$value] = (int) $match[1];
            } elseif (ctype_digit((string) $value)) {
                $entries[] = $value;
            }
        }

        $labels = self::relationLabels($entries, $config);
        $titles = self::relationLabels(array_values($pins + $following), $config);
        foreach ($pins as $value => $id) {
            if (isset($titles[$id])) {
                $labels[$value] = $titles[$id].' · '.__('Pin this entry');
            }
        }

        foreach ($following as $value => $id) {
            if (isset($titles[$id])) {
                $labels[$value] = $titles[$id].' · '.__('Follow translations');
            }
        }

        if (($groups === [] && $storedPins === []) || ! $record instanceof Entry || ! $record->exists
            || (! Gate::allows('view', $record) && ! Gate::allows('update', $record))) {
            return $labels;
        }

        $stored = $record->relationPickerLinks($config->storage)->keyBy('id');
        $pinTargets = array_filter(array_map(fn (int $id): ?int => $stored->get($id)?->target_entry_id, $storedPins));
        $pinLabels = self::relationLabels(array_values($pinTargets), $config, $record, annotatePins: true);
        foreach ($pinTargets as $value => $id) {
            if (isset($pinLabels[$id])) {
                $labels[$value] = $pinLabels[$id];
            }
        }

        if ($groups === []) {
            return $labels;
        }

        $resolved = collect(app(EntryRelationResolver::class)->resolve(
            $record, $config->storage, false, static fn (Entry $entry): bool => Gate::allows('view', $entry),
        ))->keyBy('link');
        foreach ($groups as $value => $id) {
            if ($stored->get($id)?->target_group_id !== null) {
                $entry = $resolved->get($id)['entry'] ?? null;
                $labels[$value] = $entry === null ? __('Translation unavailable on this Site') : $entry->title.' · '.__('Follow translations');
            }
        }

        return $labels;
    }

    /**
     * The entry types a relation field may point at, empty meaning any.
     *
     * One reading of the setting, shared by the search and the label resolvers, because a relation's
     * target list is the field's contract and three copies of it is two places to forget one.
     *
     * @return list<string>
     */
    private static function relationTargets(FieldConfig $config): array
    {
        return array_values(array_filter(
            (array) ($config->setting('targetTypes', []) ?: []),
            static fn (mixed $handle): bool => is_string($handle) && $handle !== '',
        ));
    }

    /**
     * What to call each of these entries in the picker — and what to call the ones it may not name.
     *
     * ⚠️ A MISSING LABEL IS AN INVALID OPTION, WHICH MADE THE FORM UNSAVABLE, and that is the defect review
     * found. `SyncsFieldRelations::mutateFormDataBeforeFill()` hydrates every id the entry is related
     * through, including ones pointing at a type this particular editor may not view — an owner links an
     * article to a product, and the article's editor holds `entry.article.*` alone. Filament VALIDATES a
     * select's submitted options against these callbacks (`Select::getInValidationRuleValues()`), so the
     * withheld id failed the `in` rule and the editor could not save an unrelated title change: a
     * permission narrowing one field silently froze the whole record.
     *
     * ⚠️ SO THE LABEL IS WITHHELD AND THE VALUE IS KEPT. What the grant protects is the TITLE — the
     * enumeration channel `Permissions::constrainToViewable()` exists to close — and the id is already in
     * the form state by the time this runs. Naming it `Entry #12` discloses nothing the page did not
     * already hand over, and it lets the author see that something is linked, that it is not theirs to
     * read, and remove it if they mean to.
     *
     * ⚠️ ONLY FOR A LINK THE RECORD ALREADY HOLDS, THROUGH THIS FIELD. That is what separates this from the
     * hole the previous round closed: a FORGED id, or one whose type changed while the form was open, is
     * still refused, because it is not among `linkedIdsForField()`. The set is asked of the entry rather
     * than of the request.
     *
     * ⚠️ AND THE TARGET-TYPE CONSTRAINT STILL APPLIES TO IT. The permission is the only thing relaxed: a
     * stored relation whose target type is no longer one the FIELD allows stays unlabelled, so the author
     * meets a validation message. Accepting it here would keep it in silence — a save keeps an unchanged
     * link's row (`Entry::replaceRelations()`), so `EntryRelation::guardTargetType()` never sees it again.
     *
     * @param  list<mixed>  $ids
     * @return array<int, string>
     */
    public static function relationLabels(array $ids, FieldConfig $config, ?Model $record = null, bool $annotatePins = false): array
    {
        $wanted = [];

        foreach ($ids as $id) {
            if ((is_int($id) || (is_string($id) && $id !== '')) && (int) $id > 0) {
                $wanted[] = (int) $id;
            }
        }

        $wanted = array_values(array_unique($wanted));

        if ($wanted === []) {
            return [];
        }

        $targets = self::relationTargets($config);
        $labels = [];

        foreach (
            Permissions::constrainToViewable(self::relationScope($targets), Permissions::currentUser())
                ->whereKey($wanted)
                ->get(['id', 'title', 'translation_group']) as $entry
        ) {
            $labels[$entry->id] = (string) $entry->title;
            if ($annotatePins && $entry->translation_group !== null) {
                $labels[$entry->id] .= ' · '.__('Pinned entry');
            }
        }

        $withheld = array_values(array_diff($wanted, array_keys($labels)));

        if ($withheld === [] || ! $record instanceof Entry || ! $record->exists) {
            return $labels;
        }

        $already = array_values(array_intersect($withheld, $record->linkedIdsForField($config->storage)));

        if ($already === []) {
            return $labels;
        }

        foreach (self::relationScope($targets)->whereKey($already)->pluck('id') as $id) {
            $labels[(int) $id] = sprintf('Entry #%d — you may not view this entry type', (int) $id);
        }

        /*
         * ⚠️ AND A LINK TO AN ENTRY THIS SITE CANNOT SEE — ADR-042 decision 2. A shared entry is edited from every site
         * of its org, and may link to an entry only one of them sees; `linkedIdsForField()` keeps that link in the form,
         * so it needs a label, or Filament reads it as an invalid option and the editor cannot save. Only ids the scope
         * does not return at all — one it returns with a type the field no longer accepts stays unlabelled, as before —
         * and of those, only the ones whose type the field still accepts, by the same rule.
         */
        $unseen = array_values(array_diff($already, array_keys($labels), Entry::query()->whereKey($already)->pluck('id')->map(
            static fn (mixed $id): int => (int) $id,
        )->all()));

        foreach (self::stillAccepted($unseen, $targets) as $id) {
            $labels[$id] = sprintf('Entry #%d — not visible from this site', $id);
        }

        return $labels;
    }

    /**
     * Which of these linked entries, hidden from this site, are still of a type the field accepts.
     *
     * ⚠️ WITHOUT THIS A STALE TYPE WAS KEPT IN SILENCE — Codex, #151. Every hidden link was labelled, so one whose target
     * had been retyped outside the field's `targetTypes` passed Filament's validation, and the save kept its row without
     * `EntryRelation::guardTargetType()` asking again. Left unlabelled it fails validation, as a visible one does.
     *
     * ⚠️ READ PAST EVERY SCOPE, BECAUSE A SCOPE IS WHAT HIDES THEM — `SiteScope`, the panel's own, or the trash — and
     * fenced instead by the org and by these ids, which are the record's own stored links. Only the type is read: no
     * title leaves the query, so the label discloses nothing the form did not already hold. A trashed target counts,
     * because its link is kept too, and a restore of the target finds it.
     *
     * @param  list<int>  $unseen
     * @param  list<string>  $targets
     * @return list<int>
     */
    private static function stillAccepted(array $unseen, array $targets): array
    {
        $orgId = app(Context::class)->orgId();

        if ($unseen === [] || $orgId === null) {
            return [];
        }

        return Entry::withoutGlobalScopes()
            ->whereKey($unseen)
            ->where('org_id', $orgId)
            ->when($targets !== [], static fn (Builder $query): Builder => $query->whereIn('type_handle', $targets))
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Entries of the types a relation field targets, before the viewer's own grants.
     *
     * Site-scoped like every `Entry` query, so a withheld label is never resolved across a tenancy
     * boundary: what this method leaves out is the PERMISSION filter, which is the one thing
     * `relationLabels()` relaxes for a link the record already holds.
     *
     * @param  list<string>  $targets
     * @return Builder<Entry>
     */
    private static function relationScope(array $targets): Builder
    {
        $query = Entry::query();

        if ($targets === []) {
            return $query;
        }

        $query->whereIn('type_handle', $targets);

        /*
         * ⚠️ BACK TO THIS SITE'S ROWS WHEN NO TARGET IS A MEDIA TYPE — review measured why. The panel's scope admits the
         * org's shared rows of media types only (ADR-042 decision 2), so for a field pointing at articles the widened
         * rule can add no row; it only takes away the single `site_id = ?` that let MySQL and MariaDB read this site's
         * rows alone, and their search went from about 45 ms to about 150 ms at 290k rows for nothing. A field that may
         * point at a media type keeps the widened rule, because that is where shared files are offered.
         */
        return self::anyTargetIsMedia($targets) ? $query : EntryResource::onlyThisSitesRows($query);
    }

    /**
     * Whether any of these handles names a media type this org can use — global or its own.
     *
     * @param  list<string>  $targets
     */
    private static function anyTargetIsMedia(array $targets): bool
    {
        $orgId = app(Context::class)->orgId();

        return EntryType::query()
            ->whereIn('handle', $targets)
            ->where('is_media', true)
            ->where(static function (Builder $query) use ($orgId): void {
                $query->whereNull('org_id');

                if ($orgId !== null) {
                    $query->orWhere('org_id', $orgId);
                }
            })
            ->exists();
    }

    /**
     * The effective item bound for a multi-value field: what the type publishes and enforces.
     *
     * ⚠️ ASKED OF THE TYPE RATHER THAN OF THE CONFIG, because the declared cardinality is not the whole
     * answer any more: `TextType` narrows it when the pattern costs quadratic work per value, so the
     * schema, the validator and this form have to read one number. Resolved through the registry, like
     * `controlFor()` beside it.
     */
    private static function maxItemsFor(FieldConfig $config): ?int
    {
        return app(FieldTypeRegistry::class)->get((string) $config->storage->type)->maxItems($config);
    }

    /** The table column for a cell kind, before label or direction. */
    private static function buildCell(Cell $cell, FieldConfig $config): Column
    {
        $path = self::statePath($config);

        return match ($cell) {
            Cell::Text => TextColumn::make($path),
            Cell::Numeric => TextColumn::make($path)->numeric(),
            Cell::Boolean => IconColumn::make($path)->boolean(),
            Cell::Timestamp => SiteTime::column($path),
            // `date()`, not `dateTime()`: a date has no time to show and no timezone to convert through.
            Cell::Date => TextColumn::make($path)->date(),
            Cell::Badge => TextColumn::make($path)->badge(),
            // `isListed()` is checked by the caller, so reaching this would be a bug
            // rather than a configuration. Stated to keep the match exhaustive.
            Cell::None => TextColumn::make($path),
        };
    }

    /**
     * Where this field's value lives in form state.
     *
     * ⚠️ Promoted fields are a real column and everything else is a key inside the
     * `values` JSON. Getting this wrong does not error — it writes to a path nothing
     * reads, so the field appears to save and the value is gone on reload.
     */
    private static function statePath(FieldConfig $config): string
    {
        // ⚠️ A relation lives in `entry_relations`, not in `values` and not in a column, so
        // its state path is deliberately outside both. Writing it to `values.{handle}` would
        // have the conversion pipeline store an ID array in JSON — what ADR-015 forbids.
        if (self::controlFor($config) === Control::EntryPicker) {
            return self::RELATION_STATE_PREFIX.'.'.$config->handle();
        }

        return $config->storage->promotedColumn() ?? 'values.'.$config->handle();
    }

    /**
     * Withhold a control that writes `entries.slug` from an org-shared entry — ADR-042 decision 2.
     *
     * An org-defined slug-typed field is promoted to that column, so its control is the built-in slug input under
     * another label, and `EntryResource` withholds that one for the same reason: a shared entry is not publicly
     * addressable, and `AuditedBuilder` refuses it a slug. Asked of the stored row, never of the instance.
     */
    private static function withheldFromShared(Component $component, FieldConfig $config): Component
    {
        if (self::statePath($config) !== 'slug') {
            return $component;
        }

        return $component->hidden(static fn (?Model $record): bool => $record instanceof Entry && $record->isStoredAsShared());
    }

    /** Label, requiredness and help text, which are the field's rather than the type's. */
    private static function describe(FormField $component, FieldConfig $config): FormField
    {
        $component = $component->label($config->label())->required($config->isRequired());

        if ($component instanceof Select && in_array(self::controlFor($config), [Control::Choice, Control::Choices], true)) {
            return $component
                ->in(array_map(strval(...), array_keys(self::options($config))))
                // Native selects cannot display an unknown stored option, and their required
                // constraint stops submission before our explicit reselection error can appear.
                // The existing JS select displays the unresolved value without offering it as a choice.
                ->native(static fn (?Model $record): bool => self::unresolvedStoredChoices($record, $config) === [])
                ->required(static fn (?Model $record): bool => $config->isRequired() || self::unresolvedStoredChoices($record, $config) !== [])
                ->validationMessages([
                    'in' => __('kitsune::fields.choice.reselect'),
                    '*.in' => __('kitsune::fields.choice.reselect'),
                    'required' => __('kitsune::fields.choice.reselect'),
                ])
                ->helperText(static function (?Model $record) use ($config): ?string {
                    $unresolved = self::unresolvedStoredChoices($record, $config);

                    return $unresolved === [] ? $config->helpText() : trim(($config->helpText() ?? '').' '.__('kitsune::fields.choice.unresolved', [
                        'values' => json_encode($unresolved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    ]));
                });
        }

        return ($help = $config->helpText()) !== null ? $component->helperText($help) : $component;
    }

    /**
     * Never infer an old label's key: labels may themselves be other configured keys.
     * Read the original persisted record, so clearing the form cannot erase the warning
     * or bypass explicit reselection. No query, mutation or automatic data migration.
     *
     * @return list<string>
     */
    private static function unresolvedStoredChoices(?Model $record, FieldConfig $config): array
    {
        $values = $record instanceof Entry ? $record->getOriginal('values') : null;
        $stored = is_array($values) ? ($values[$config->handle()] ?? null) : null;

        if ($stored === null || $stored === '' || $stored === []) {
            return [];
        }

        $options = self::options($config);
        $unresolved = [];

        foreach (is_array($stored) ? $stored : [$stored] as $value) {
            if (! is_string($value) && ! is_int($value)) {
                $unresolved[] = json_encode($value, JSON_THROW_ON_ERROR);
            } elseif (! array_key_exists((string) $value, $options)) {
                $unresolved[] = (string) $value;
            }
        }

        return $unresolved;
    }

    /**
     * Option keys and labels for a choice control.
     *
     * @return array<array-key, string>
     */
    private static function options(FieldConfig $config): array
    {
        $options = $config->setting('options', []);

        if (! is_array($options)) {
            return [];
        }

        $resolved = [];

        foreach ($options as $key => $label) {
            // A key-to-label map, including list-shaped PHP arrays: [0 => 'First', 1 => 'Second']
            // is indistinguishable from ['First', 'Second']. Storage, validation and the API
            // schema already use the keys; the admin control must submit those same values.
            $resolved[(string) $key] = (string) $label;
        }

        return $resolved;
    }
}
