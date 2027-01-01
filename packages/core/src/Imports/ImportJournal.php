<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use Closure;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use Kitsune\Core\Database\TransactionRecovery;
use Kitsune\Core\Http\Api\EntryFieldContract;
use Kitsune\Core\Media\MediaFormats;
use Kitsune\Core\Media\MediaIntake;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\EntryTypeAvailability;
use Kitsune\Core\Models\ImportActionDiagnostic;
use Kitsune\Core\Models\ImportActionReceipt;
use Kitsune\Core\Models\ImportExecution;
use Kitsune\Core\Models\ImportMapping;
use Kitsune\Core\Models\ImportMediaReservation;
use Kitsune\Core\Models\ImportSource;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Relations\EntryRelationWriter;
use Kitsune\Core\Tenancy\Context;
use LogicException;
use PDO;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The durable source and plan identities used by the migration writer.
 * The caller verifies operator approval before recording it in the journal.
 *
 * @internal
 *
 * @phpstan-import-type DraftAction from ImportPlan
 * @phpstan-import-type Finding from ImportPlan
 * @phpstan-import-type LinkTargets from ImportPlan
 * @phpstan-import-type Placement from InlineMediaPlacement
 * @phpstan-import-type Diagnostics from DraftSourceProjection
 *
 * @phpstan-type ActionProgress array{position: int, source_type: string, source_id: string, outcome: string, entry_id: ?int, revision_id: ?int, reason?: string}
 * @phpstan-type ActionStatus object{position: int|numeric-string, outcome: ?string, entry_id: int|numeric-string|null, entry_revision_id: int|numeric-string|null, reason_code: ?string}
 */
final readonly class ImportJournal
{
    public function __construct(private Context $context) {}

    /** @param Closure(): MigrationSnapshot $open */
    public function readSnapshot(Closure $open): DraftSourceProjection
    {
        $site = $this->context->site();
        $siteId = $site?->getKey();
        $orgId = $this->context->orgId();
        if ($siteId === null || $orgId === null
            || ! Site::query()->useWritePdo()->where('org_id', $orgId)->whereKey($siteId)->exists()) {
            throw new DomainException('Select an available destination Site before opening an import source.');
        }

        try {
            $snapshot = $open();
            $readFailed = false;
            try {
                $projection = $snapshot->read();
            } catch (Throwable $failure) {
                $readFailed = true;

                throw $failure;
            } finally {
                try {
                    $snapshot->close();
                } catch (Throwable $failure) {
                    if (! $readFailed) {
                        throw $failure;
                    }
                }
            }

            if ($this->context->siteId() !== $siteId || $this->context->orgId() !== $orgId) {
                throw new DomainException('The import source changed the active destination.');
            }

            return $projection;
        } finally {
            if ($this->context->siteId() !== $siteId || $this->context->orgId() !== $orgId) {
                $this->context->setSite($site);
            }
        }
    }

    /** @param array<string, int> $destinationTypes */
    public function previewProjection(
        string $sourceKey, DraftSourceProjection $source, array $destinationTypes, bool $complete, ?string $mediaRoot,
    ): ImportPlan {
        return $this->preview(
            $sourceKey, $source->adapter, $source->fingerprint, $source->records, $complete, $source->media, $mediaRoot,
            $source->diagnostics, $source->sourceAddress, $source->mediaIncluded, $destinationTypes, $source->sourceReview,
        );
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $drafts
     * @param  list<ImportMediaAsset>  $media
     * @param  Diagnostics|null  $sourceDiagnostics
     * @param  array<string, int>|null  $destinationTypes  When set, draft rows carry source entry type handles.
     */
    public function preview(
        string $sourceKey, string $adapter, string $snapshot, array $drafts, bool $sourceComplete,
        array $media = [], ?string $mediaRoot = null, ?array $sourceDiagnostics = null, ?string $sourceAddress = null,
        bool $mediaIncluded = false, ?array $destinationTypes = null, ?SourceReview $sourceReview = null,
    ): ImportPlan {
        if (! array_is_list($drafts)) {
            throw new InvalidArgumentException('The projected import records must be an ordered list.');
        }
        if ($sourceDiagnostics !== null && ! self::validDiagnosticGroups($sourceDiagnostics)) {
            throw new InvalidArgumentException('The import source diagnostics are invalid.');
        }

        $siteId = $this->siteId();
        $orgId = $this->context->orgId() ?? throw new LogicException('The import journal requires a destination Org.');
        $source = ImportSource::query()->where('site_id', $siteId)->where('source_key', $sourceKey)->first();
        $availableTypes = EntryType::visibleFor($this->context->site(), $orgId)->keyBy('id');
        $findings = $sourceComplete ? [] : [['position' => 0, 'code' => 'source-incomplete']];
        array_push($findings, ...($sourceDiagnostics['blockers'] ?? []));
        $records = [];
        $positions = [];
        $identities = [];
        $slugs = [];
        $blockersByPosition = $sourceDiagnostics['row_blockers'] ?? [];
        foreach (array_keys($blockersByPosition) as $position) {
            if (! is_int($position) || $position < 1 || ! array_key_exists($position - 1, $drafts)) {
                throw new InvalidArgumentException('An import row finding must identify a projected record.');
            }
        }

        foreach ($drafts as $index => $draft) {
            $position = $index + 1;

            $rowBlockers = $blockersByPosition[$position] ?? [];
            if ($rowBlockers !== []) {
                foreach ($rowBlockers as $blocker) {
                    $findings[] = ['position' => $position, ...$blocker];
                }

                continue;
            }

            try {
                $action = self::draftAction($draft, $destinationTypes);
            } catch (InvalidArgumentException|JsonException) {
                $findings[] = ['position' => $position, 'code' => 'invalid-record'];

                continue;
            }

            $identity = DraftRelations::identity($action['source_type'], $action['source_id']);
            $slug = $action['entry_type_id'].':'.$action['slug'];
            $type = $availableTypes->get($action['entry_type_id']);
            $conflicts = match (true) {
                isset($identities[$identity]) => [['code' => 'repeated-source-identity']],
                isset($slugs[$slug]) => [['code' => 'repeated-destination-slug']],
                $type === null => [['code' => 'unavailable-entry-type']],
                default => $this->previewTarget($source, $siteId, $type, $action),
            };

            $identities[$identity] = true;
            $slugs[$slug] = true;
            if ($conflicts !== []) {
                foreach ($conflicts as $conflict) {
                    $findings[] = ['position' => $position, ...$conflict];
                }

                continue;
            }

            $records[] = $action;
            $positions[] = $position;
        }

        $uniqueMedia = [];
        $mediaFindings = [];
        foreach ($media as $index => $asset) {
            $position = count($drafts) + $index + 1;
            $identity = DraftRelations::identity($asset->sourceType, $asset->sourceId);
            if (isset($identities[$identity])) {
                $mediaFindings[] = ['position' => $position, 'code' => 'repeated-source-identity', 'source_id' => $asset->sourceId];

                continue;
            }
            $identities[$identity] = true;
            $uniqueMedia[] = $asset;

            if ($asset->entryTypeId !== null) {
                $type = $availableTypes->get($asset->entryTypeId)?->fresh();
                if ($type?->is_media !== true) {
                    $mediaFindings[] = ['position' => $position, 'code' => 'unavailable-media-type'];
                } else {
                    $formats = MediaFormats::namedBy($type->settings, $type->handle);
                    if ($formats !== null && ! in_array(MediaFormats::of(MediaIntake::extensionOf($asset->originalName)), $formats, true)) {
                        $mediaFindings[] = ['position' => $position, 'code' => 'unsupported-media-format'];
                    }
                }
            }
            $conflict = app(ImportMediaReservations::class)->previewConflict($source, $siteId, $asset);
            if ($conflict !== null) {
                $mediaFindings[] = ['position' => $position, 'code' => $conflict];
            }
            try {
                ImportMediaInput::inspect($mediaRoot ?? '', $asset);
            } catch (DomainException) {
                $mediaFindings[] = ['position' => $position, 'code' => 'unavailable-media-asset'];
            }
        }

        $media = $uniqueMedia;
        foreach ($this->relationFindings($records, $source, $siteId, $availableTypes, $media) as $finding) {
            $findings[] = ['position' => $positions[$finding['position'] - 1], 'code' => $finding['code']];
        }
        array_push($findings, ...$mediaFindings);

        $schemaDigest = ImportSchema::digest($availableTypes->only([...array_column($records, 'entry_type_id'), ...array_filter(array_column($media, 'entryTypeId'))]));
        $schemaComparison = $sourceReview === null ? null : ImportSchemaReview::compare($sourceReview, $destinationTypes ?? [], $availableTypes);

        return ImportPlan::prepare(
            $orgId, $siteId, $sourceKey, $adapter, $snapshot, $schemaDigest, $records, $findings, $media,
            $sourceDiagnostics['notices'] ?? [], $sourceAddress, $mediaIncluded, $sourceReview, $schemaComparison,
        );
    }

    /**
     * @param  array<string, int>|null  $destinationTypes
     * @return DraftAction
     */
    private static function draftAction(mixed $draft, ?array $destinationTypes): array
    {
        if (! is_array($draft)) {
            throw new InvalidArgumentException('Each projected import record must be an array.');
        }

        if ($destinationTypes !== null) {
            $sourceType = $draft['entry_type'] ?? null;
            if (! is_string($sourceType) || array_key_exists('entry_type_id', $draft)
                || array_key_exists('expected_revision_id', $draft)) {
                throw new InvalidArgumentException('An import source record needs a type handle and no destination identifiers.');
            }
            unset($draft['entry_type']);
            $draft['entry_type_id'] = $destinationTypes[$sourceType] ?? null;
        }

        // Inspect the reader's own data before JSON normalization can round a
        // float or replace an object with the result of a custom serializer.
        if (($problem = self::fieldValueProblem($draft['values'] ?? [])) !== null) {
            throw new InvalidArgumentException($problem);
        }

        $action = ImportPlan::draft((object) ($draft + ['expected_revision_id' => null]));
        // Check the normalized arrays before one bad string can prevent encoding the entire report.
        if (! mb_check_encoding($action, 'UTF-8')) {
            throw new InvalidArgumentException('Import records require valid UTF-8.');
        }

        if (str_contains($action['title'], "\0")) {
            throw new InvalidArgumentException('Draft titles cannot contain a NUL byte.');
        }

        return $action;
    }

    private static function fieldValueProblem(mixed $value, int $depth = 0): ?string
    {
        // PostgreSQL casts the entire values document to jsonb for a generated
        // column. A NUL anywhere can break a write, even in an unindexed field.
        if (is_string($value) && str_contains($value, "\0")) {
            return 'A draft field contains a NUL byte. Correct the source and review a new import preview.';
        }

        if (is_float($value)) {
            // Decimal validation casts to string. Report encoding uses a separate
            // precision setting. Neither conversion may change the supplied value.
            if (! is_finite($value) || (float) (string) $value !== $value
                || (float) json_encode($value, JSON_THROW_ON_ERROR) !== $value) {
                return 'A draft number changes on this host. Check PHP precision and review a new import preview.';
            }
        }

        if (is_scalar($value) || $value === null) {
            return null;
        }

        // Bound cyclic reader data before descending. The report decoder has
        // a nesting limit of 512 and expects plain arrays and JSON objects.
        if (is_object($value) && $value::class === stdClass::class) {
            $value = get_object_vars($value);
        }
        if (! is_array($value) || $depth >= 512) {
            return 'Draft fields require plain JSON values within the report nesting limit.';
        }

        foreach ($value as $key => $child) {
            if (is_string($key) && str_contains($key, "\0")) {
                return 'A draft field key contains a NUL byte. Correct the source and review a new import preview.';
            }
            if (($problem = self::fieldValueProblem($child, $depth + 1)) !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * ImportPlan checks each finding after projection. A misspelled group would never reach it.
     *
     * @param  array<array-key, mixed>  $diagnostics
     */
    private static function validDiagnosticGroups(array $diagnostics): bool
    {
        if (array_diff(array_keys($diagnostics), ['blockers', 'notices', 'row_blockers']) !== []
            || ! is_array($diagnostics['blockers'] ?? null) || ! array_is_list($diagnostics['blockers'])
            || ! is_array($diagnostics['notices'] ?? null) || ! array_is_list($diagnostics['notices'])
            || (array_key_exists('row_blockers', $diagnostics) && ! is_array($diagnostics['row_blockers']))) {
            return false;
        }

        // ImportPlan expects arrays. Reject malformed reader output before a type
        // or encoding error can send the operator looking for a nonexistent report.
        foreach (['blockers', 'notices'] as $group) {
            foreach ($diagnostics[$group] as $finding) {
                if (! is_array($finding) || (array_key_exists('source_id', $finding)
                    && (! is_string($finding['source_id']) || ! mb_check_encoding($finding['source_id'], 'UTF-8')))) {
                    return false;
                }
            }
        }

        foreach ($diagnostics['row_blockers'] ?? [] as $blockers) {
            if (! is_array($blockers) || ! array_is_list($blockers)) {
                return false;
            }
            foreach ($blockers as $blocker) {
                if (! is_array($blocker) || ! in_array(array_keys($blocker), [['code'], ['code', 'field']], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  DraftAction  $action
     * @return list<array{code: string, field?: string}>
     */
    private function previewTarget(?ImportSource $source, int $siteId, EntryType $type, array &$action): array
    {
        $mapping = $source === null ? null : $this->mappingQuery($siteId, (int) $source->getKey(), $action['source_type'], $action['source_id'])->first();
        $entry = $mapping === null ? null : Entry::query()->where('site_id', $siteId)->find($mapping->entry_id);
        $expectedRevision = null;

        if ($mapping !== null) {
            if (! $this->usableDraft($entry, $action['entry_type_id'])) {
                return [['code' => 'mapped-draft-unavailable']];
            }

            $expectedRevision = $this->revisionId($entry, lock: false);
            if ($expectedRevision !== $mapping->entry_revision_id || self::entryState($entry) !== $mapping->entry_state_hash) {
                return [['code' => 'mapped-draft-changed']];
            }
        }

        $collision = Entry::withTrashed()->where('site_id', $siteId)->where('entry_type_id', $action['entry_type_id'])
            ->where('slug', $action['slug']);
        if ($entry !== null) {
            $collision->whereKeyNot($entry->getKey());
        }

        if ($collision->exists()) {
            return [['code' => 'destination-slug-in-use']];
        }

        try {
            DraftFieldValues::attributes($type, $entry, ['title' => $action['title'], 'slug' => $action['slug']], $action['values'] ?? []);
        } catch (ValidationException $failure) {
            $definitions = EntryFieldContract::forType($type)->definitions();
            $invalid = [];
            foreach (array_keys($failure->errors()) as $attribute) {
                $path = explode('.', $attribute, 3);
                $handle = $path[1] ?? '';
                $field = $path[0] === 'values' && isset($definitions[$handle]) ? $handle : '';
                $invalid[$field] = [
                    'code' => 'invalid-field-values',
                    ...($field === '' ? [] : ['field' => $field]),
                ];
            }

            return $invalid === [] ? [['code' => 'invalid-field-values']] : array_values($invalid);
        }

        $mismatch = DraftFieldValues::reviewedRichTextMismatch($type, $action['reviewed_rich_text'] ?? [], $action['values'] ?? []);
        if ($mismatch !== null) {
            return [['code' => 'reviewed-rich-text-mismatch', 'field' => $mismatch]];
        }

        $action['expected_revision_id'] = $expectedRevision;

        return [];
    }

    /**
     * @param  list<DraftAction>  $records
     * @param  Collection<int, EntryType>  $types
     * @param  list<ImportMediaAsset>  $media
     * @return list<array{position:int, code:string}>
     */
    private function relationFindings(array $records, ?ImportSource $source, int $siteId, Collection $types, array $media): array
    {
        $planned = [];
        foreach ($records as $action) {
            $planned[DraftRelations::identity($action['source_type'], $action['source_id'])] = $types->get($action['entry_type_id'])->handle;
        }

        foreach ($media as $asset) {
            if ($asset->entryTypeId !== null && $types->get($asset->entryTypeId)?->is_media === true) {
                $planned[DraftRelations::identity($asset->sourceType, $asset->sourceId)] = $types->get($asset->entryTypeId)->handle;
            }
        }

        $targetType = function (string $kind, string $id) use ($planned, $source, $siteId, $types): ?string {
            $key = DraftRelations::identity($kind, $id);
            if (isset($planned[$key])) {
                return $planned[$key];
            }

            $target = $source === null ? null : $this->mappedEntry($siteId, (int) $source->getKey(), $kind, $id);

            return $target !== null && $types->has($target->entry_type_id) ? $target->type_handle : null;
        };

        $findings = [];
        foreach ($records as $index => $action) {
            try {
                DraftRelations::validate($types->get($action['entry_type_id']), $action['links'] ?? [], $action['expected_revision_id'] === null, $targetType);
            } catch (DomainException $conflict) {
                $findings[] = ['position' => $index + 1, 'code' => $conflict->getMessage()];
            }
        }

        return $findings;
    }

    private function mappedEntry(int $siteId, int $sourceId, string $type, string $id): ?Entry
    {
        $mapping = $this->mappingQuery($siteId, $sourceId, $type, $id)->useWritePdo()->first();

        return $mapping === null ? null : Entry::query()->where('site_id', $siteId)->useWritePdo()->find($mapping->entry_id);
    }

    // Older approvals remain readable for status and cleanup. Check all rows before
    // the first write, including numbers approved under another host's PHP settings.
    private static function checkApprovedValues(ImportPlan $plan): void
    {
        foreach ($plan->records as $action) {
            if (str_contains($action['title'], "\0")) {
                throw new DomainException('A draft title contains a NUL byte. Correct the source and review a new import preview.');
            }
            if (($problem = self::fieldValueProblem($action['values'] ?? [])) !== null) {
                throw new DomainException($problem);
            }
        }
    }

    /** @return list<int> Reservation IDs in report order. */
    public function stageMedia(string $report, string $approvedDigest, string $root): array
    {
        $plan = $this->checkedPlan($report, $approvedDigest);
        if (! $plan->complete || $plan->media === []) {
            throw new DomainException('Staging requires a complete report with approved media.');
        }

        self::checkApprovedValues($plan);
        $source = $this->source($plan->sourceKey);
        $execution = $this->recordApproval((int) $source->getKey(), $approvedDigest);
        $this->transitionExecution($plan->siteId, $execution->id, 'active');

        return app(ImportMediaReservations::class)->stage($execution->id, $plan, $root);
    }

    /** @return list<int> Purged reservation IDs in report order. */
    public function purgeStagedMedia(string $report, string $approvedDigest): array
    {
        $plan = $this->checkedPlan($report, $approvedDigest);
        $execution = $this->executionForPlan($plan, $approvedDigest);
        if ($execution === null || ! in_array($execution->state, ['completed', 'abandoned'], true) || $plan->media === []) {
            throw new DomainException('Purging requires a completed or abandoned approved report with media.');
        }

        return app(ImportMediaReservations::class)->purgeStaged($execution->id, $plan);
    }

    /** @return list<int> Destination entry IDs in plan order. */
    public function apply(string $report, string $approvedDigest): array
    {
        $plan = $this->checkedPlan($report, $approvedDigest);
        if (! $plan->complete) {
            throw new DomainException('The incomplete report requires operator review.');
        }

        $recorded = $this->executionForPlan($plan, $approvedDigest);
        if ($recorded !== null && $recorded->state === 'completed') {
            $entryIds = $this->receiptQuery($plan->siteId, $recorded->id)
                ->where('position', '<=', count($plan->records))->orderBy('position')->pluck('entry_id');
            if ($entryIds->count() !== count($plan->records)) {
                throw new RuntimeException('The completed import is missing action receipts.');
            }

            return $entryIds->all();
        }

        self::checkApprovedValues($plan);
        $availableTypes = EntryType::visibleFor($this->context->site(), $plan->orgId)->keyBy('id');
        if (array_any($plan->records, static fn (array $action): bool => ! $availableTypes->has($action['entry_type_id']))) {
            throw new DomainException('A destination entry type is no longer available.');
        }

        foreach ($plan->media as $asset) {
            if ($asset->entryTypeId === null || $availableTypes->get($asset->entryTypeId)?->is_media !== true) {
                throw new DomainException('The report needs an available media type for final import custody.');
            }
        }

        $schema = ImportSchema::capture($availableTypes->only([
            ...array_column($plan->records, 'entry_type_id'), ...array_column($plan->media, 'entryTypeId'),
        ]));
        if (! hash_equals($plan->schemaDigest, $schema->fingerprint())) {
            throw new DomainException('The destination schema changed. Review a new import preview.');
        }

        foreach ($plan->records as $action) {
            if (DraftFieldValues::reviewedRichTextMismatch(
                $availableTypes->get($action['entry_type_id']),
                $action['reviewed_rich_text'] ?? [],
                $action['values'] ?? [],
            ) !== null) {
                throw new DomainException('Reviewed rich text no longer matches the destination field. Review a new import preview.');
            }
        }

        $source = ImportSource::query()->where('site_id', $plan->siteId)->where('source_key', $plan->sourceKey)->first();
        if ($this->relationFindings($plan->records, $source, $plan->siteId, $availableTypes, $plan->media) !== []) {
            throw new DomainException('The approved draft relationships are no longer available.');
        }

        $source ??= $this->source($plan->sourceKey);
        $execution = $this->recordApproval((int) $source->getKey(), $approvedDigest);
        $this->transitionExecution($plan->siteId, $execution->id, 'active');

        app(ImportMediaReservations::class)->finalize($execution->id, $plan, $schema);

        $entries = [];
        foreach ($plan->records as $index => $action) {
            $receipt = $this->receiptQuery($plan->siteId, $execution->id)->where('position', $index + 1)->first();
            if ($receipt !== null) {
                $entries[] = $receipt->entry_id;

                continue;
            }

            $entry = $this->writeDraft(
                $execution->id,
                $action['source_type'],
                $action['source_id'],
                $availableTypes->get($action['entry_type_id']),
                [
                    'title' => $action['title'], 'slug' => $action['slug'],
                    'values' => $action['values'] ?? [], 'links' => $action['links'] ?? [],
                    'inline_media' => $action['inline_media'] ?? [],
                ],
                $action['expected_revision_id'],
                $index + 1,
                $schema,
            );
            $entries[] = (int) $entry->getKey();
        }

        foreach ($plan->records as $index => $action) {
            if (($action['links'] ?? []) !== []) {
                $this->writeLinks($plan->siteId, $execution->id, count($plan->records) + $index + 1, $action, $availableTypes, $schema);
            }
        }
        $this->transitionExecution($plan->siteId, $execution->id, 'completed');

        return $entries;
    }

    /**
     * @param  array{values?: array<string, mixed>, links?: LinkTargets, inline_media?: list<Placement>}  $action
     * @return array<string, mixed>
     */
    private function resolveInlineMedia(int $siteId, int $sourceId, array $action): array
    {
        $values = $action['values'] ?? [];
        foreach ($action['inline_media'] ?? [] as $placement) {
            $field = $placement['field'];
            $links = $action['links'][$placement['relation']];
            $ids = [];
            foreach ($placement['positions'] as $index) {
                $target = $links[$index];
                $entry = $this->mappedEntry($siteId, $sourceId, $target['source_type'], $target['source_id']);
                if ($entry === null || ! $entry->mediaFile()->exists()) {
                    throw new DomainException('The approved inline media is unavailable on this Site.');
                }
                $ids[] = (int) $entry->getKey();
            }
            $html = $values[$field] ?? null;
            if (! is_string($html)) {
                throw new DomainException('The approved inline media body is unavailable.');
            }
            $values[$field] = InlineMediaPlacement::apply($html, $ids);
        }

        return $values;
    }

    /**
     * @param  DraftAction  $action
     * @param  Collection<int, EntryType>  $types
     */
    private function writeLinks(int $siteId, int $executionId, int $position, array $action, Collection $types, ImportSchema $schema): void
    {
        $this->runAction($siteId, $executionId, $position, function () use ($siteId, $executionId, $position, $action, $types, $schema): void {
            $execution = ImportExecution::query()->where('site_id', $siteId)->lockForUpdate()->findOrFail($executionId);
            $source = ImportSource::query()->where('site_id', $siteId)->lockForUpdate()->findOrFail($execution->import_source_id);
            if ($this->receiptQuery($siteId, $executionId)->where('position', $position)->lockForUpdate()->exists()) {
                return;
            }
            if ($source->active_execution_id !== $execution->id) {
                throw new DomainException('The approved execution is no longer active.');
            }

            $mapping = $this->mappingQuery($siteId, $execution->import_source_id, $action['source_type'], $action['source_id'])
                ->lockForUpdate()->firstOrFail();
            $entry = Entry::query()->where('site_id', $siteId)->lockForUpdate()->find($mapping->entry_id);
            if (! $this->usableDraft($entry, $action['entry_type_id']) || $mapping->last_execution_id !== $executionId
                || $this->revisionId($entry) !== $mapping->entry_revision_id || self::entryState($entry) !== $mapping->entry_state_hash) {
                throw new ImportActionRefusal(ImportActionReason::RelationshipDraftChanged);
            }

            $links = $action['links'] ?? [];
            $resolved = [];
            $type = $schema->currentType($types->get($action['entry_type_id']));
            $site = $this->siteForAvailableType($siteId, $type);
            $availability = [$type->id => true];
            $fields = DraftRelations::validate($type, $links, false,
                function (string $kind, string $id) use ($siteId, $execution, $types, $site, &$resolved, &$availability): ?string {
                    $target = $this->mappedEntry($siteId, $execution->import_source_id, $kind, $id);
                    $targetType = $target === null ? null : $types->get($target->entry_type_id);
                    if ($target === null || $targetType === null) {
                        return null;
                    }
                    $availability[$targetType->id] ??= EntryTypeAvailability::isEnabledFor($targetType, $site);
                    if (! $availability[$targetType->id]) {
                        throw new DomainException('An approved relation target entry type is no longer available.');
                    }
                    $resolved[DraftRelations::identity($kind, $id)] = $target->id;

                    return $target->type_handle;
                });
            $sameSite = static fn (Entry $candidate): bool => $candidate->site_id === $siteId;
            foreach ($links as $handle => $refs) {
                $choices = array_map(static fn (array $ref): array => [
                    'entry' => $resolved[DraftRelations::identity($ref['source_type'], $ref['source_id'])],
                    'pin' => true,
                ], $refs);
                app(EntryRelationWriter::class)->replace($entry, $fields[$handle], $choices, $sameSite, $sameSite);
            }

            $entry->refresh();
            $revision = $this->revisionId($entry) ?? throw new RuntimeException('The related draft has no revision.');
            $mapping->forceFill(['entry_revision_id' => $revision, 'entry_state_hash' => self::entryState($entry)]);
            if (! $mapping->save()) {
                throw new ImportActionRefusal(ImportActionReason::RelationshipCheckpointRefused);
            }
            $this->saveReceipt($execution, $position, 'linked', $entry, $revision);
        });
    }

    public function abandon(string $report, string $approvedDigest): void
    {
        $plan = $this->checkedPlan($report, $approvedDigest);
        $execution = $this->executionForPlan($plan, $approvedDigest)
            ?? throw new DomainException('The approved execution does not exist.');

        $this->transitionExecution($plan->siteId, $execution->id, 'abandoned');
    }

    private function transitionExecution(int $siteId, int $executionId, string $next): void
    {
        TransactionRecovery::run(DB::connection(), function () use ($siteId, $executionId, $next): void {
            $execution = ImportExecution::query()->where('site_id', $siteId)->lockForUpdate()->findOrFail($executionId);
            $source = ImportSource::query()->where('site_id', $siteId)->lockForUpdate()->findOrFail($execution->import_source_id);

            if ($execution->state === $next || ($next === 'active' && $execution->state === 'completed')) {
                return;
            }

            if ($next === 'abandoned' && $execution->state === 'open') {
                $execution->state = 'abandoned';
                if (! $execution->save()) {
                    throw new RuntimeException('The import execution state change was refused.');
                }

                return;
            }

            if (in_array($execution->state, ['completed', 'abandoned'], true)) {
                throw new DomainException('The approved execution is already closed.');
            }

            if ($source->active_execution_id !== null && $source->active_execution_id !== $execution->id) {
                throw new DomainException('Another approved execution is active for this source.');
            }

            if ($next !== 'active' && $source->active_execution_id !== $execution->id) {
                throw new DomainException('Only the active approved execution can be closed.');
            }

            $source->active_execution_id = $next === 'active' ? $execution->id : null;
            $execution->state = $next;

            if (! $source->save() || ! $execution->save()) {
                throw new RuntimeException('The import execution state change was refused.');
            }
        });
    }

    /**
     * Read committed outcomes and known refusals for this exact approval.
     * Pending includes actions whose outcome could not be confirmed.
     *
     * @return list<ActionProgress>
     */
    public function progress(string $report, string $approvedDigest): array
    {
        return $this->executionReport($report, $approvedDigest)['records'];
    }

    /**
     * @return array{
     *     state: string,
     *     records: list<ActionProgress>,
     *     source_omissions?: list<array{position: int, code: string, source_id: string}>,
     *     media?: list<array{source_type: string, source_id: string, outcome: string, entry_id: ?int}>
     * }
     */
    public function executionReport(string $report, string $approvedDigest): array
    {
        $plan = $this->checkedPlan($report, $approvedDigest);
        $execution = $this->executionForPlan($plan, $approvedDigest);
        $statuses = $execution === null ? collect() : $this->actionStatuses($plan->siteId, $execution->id)->groupBy('position');
        $progress = [];

        foreach ($plan->records as $index => $action) {
            $position = $index + 1;
            $progress[] = $this->actionProgress($position, $action, $statuses->get($position));
        }

        foreach ($plan->records as $index => $action) {
            if (($action['links'] ?? []) !== []) {
                $position = count($plan->records) + $index + 1;
                $progress[] = $this->actionProgress($position, $action, $statuses->get($position));
            }
        }

        $report = ['state' => $execution->state ?? 'not-started', 'records' => $progress];
        foreach ($plan->sourceNotices as $notice) {
            if (isset($notice['source_id']) && in_array($notice['code'], [
                'wordpress-reviewed-source-row-omitted',
                'wordpress-reviewed-operational-row-omitted',
            ], true)) {
                $report['source_omissions'][] = [
                    'position' => $notice['position'],
                    'code' => $notice['code'],
                    'source_id' => $notice['source_id'],
                ];
            }
        }

        if ($plan->media === []) {
            return $report;
        }

        $reservations = $execution === null ? collect() : ImportMediaReservation::query()->useWritePdo()
            ->where('site_id', $plan->siteId)->where('import_execution_id', $execution->id)->get()
            ->keyBy(static fn (ImportMediaReservation $reservation): string => DraftRelations::identity($reservation->source_type, $reservation->source_id_hash));
        $report['media'] = [];
        foreach ($plan->media as $asset) {
            $reservation = $reservations->get(DraftRelations::identity($asset->sourceType, hash('sha256', $asset->sourceId)));
            $outcome = 'pending';
            if ($reservation?->staging_purged === true && $reservation->entry_id === null) {
                $outcome = 'purged';
            } elseif ($reservation?->staged === true) {
                $outcome = match (true) {
                    $reservation->path === null => 'reused',
                    $reservation->entry_id !== null => 'finalized',
                    default => 'staged',
                };
            }

            $report['media'][] = [
                'source_type' => $asset->sourceType, 'source_id' => $asset->sourceId,
                'outcome' => $outcome, 'entry_id' => $reservation?->entry_id,
            ];
        }

        return $report;
    }

    private function executionForPlan(ImportPlan $plan, string $approvedDigest): ?ImportExecution
    {
        $source = ImportSource::query()->useWritePdo()->where('site_id', $plan->siteId)->where('source_key', $plan->sourceKey)->first();

        return $source === null ? null : ImportExecution::query()->useWritePdo()->where('site_id', $plan->siteId)
            ->where('import_source_id', $source->getKey())->where('plan_digest', $approvedDigest)->first();
    }

    private function checkedPlan(string $report, string $approvedDigest): ImportPlan
    {
        $plan = ImportPlan::restore($report);
        $this->requireApprovedScope($plan, $approvedDigest);

        return $plan;
    }

    /** @return array<string, int> */
    public function completedDraftIds(ImportPlan $plan, string $approvedDigest): array
    {
        $this->requireApprovedScope($plan, $approvedDigest);
        $execution = $this->executionForPlan($plan, $approvedDigest);
        if ($execution?->state !== 'completed') {
            throw new DomainException('Finish the approved draft import before planning redirects.');
        }

        $entryIds = $this->receiptQuery($plan->siteId, $execution->id)->toBase()
            ->whereBetween('position', [1, count($plan->records)])->pluck('entry_id', 'position');
        $drafts = [];
        foreach ($plan->records as $index => $action) {
            $entryId = $entryIds->get($index + 1);
            if ($entryId !== null) {
                $drafts[DraftRelations::identity($action['source_type'], $action['source_id'])] = (int) $entryId;
            }
        }

        return $drafts;
    }

    private function requireApprovedScope(ImportPlan $plan, string $approvedDigest): void
    {
        $siteId = $this->siteId();
        if (! hash_equals($plan->digest(), $approvedDigest)) {
            throw new DomainException('The import report differs from the approved report.');
        }

        if ($plan->siteId !== $siteId || $plan->orgId !== $this->context->orgId() || $plan->orgId !== $this->context->site()?->org_id) {
            throw new DomainException('The import report belongs to a different Org or Site.');
        }

    }

    /** @return Builder<ImportActionReceipt> */
    private function receiptQuery(int $siteId, int $executionId): Builder
    {
        return ImportActionReceipt::query()->useWritePdo()->where('site_id', $siteId)->where('import_execution_id', $executionId);
    }

    /** @return Collection<int, ActionStatus> */
    private function actionStatuses(int $siteId, int $executionId): Collection
    {
        $receipts = $this->receiptQuery($siteId, $executionId)->toBase()
            ->select('position', 'outcome', 'entry_id', 'entry_revision_id')->selectRaw('NULL AS reason_code');
        $diagnostics = ImportActionDiagnostic::query()->where('site_id', $siteId)->where('import_execution_id', $executionId)->toBase()
            ->select('position')->selectRaw('NULL AS outcome, NULL AS entry_id, NULL AS entry_revision_id')->addSelect('reason_code');

        // Read both in one statement so a just-committed receipt cannot be missed behind a stale refusal.
        /** @var Collection<int, ActionStatus> $rows */
        $rows = $receipts->unionAll($diagnostics)->get();

        return $rows;
    }

    /**
     * @param  DraftAction  $action
     * @param  Collection<int, ActionStatus>|null  $rows
     * @return ActionProgress
     */
    private function actionProgress(int $position, array $action, ?Collection $rows): array
    {
        $receipt = $rows?->firstWhere('reason_code', '===', null);
        $reason = $receipt === null ? ImportActionReason::tryFrom($rows?->first()->reason_code ?? '') : null;

        return [
            'position' => $position,
            'source_type' => $action['source_type'],
            'source_id' => $action['source_id'],
            'outcome' => $receipt->outcome ?? $reason?->outcome() ?? 'pending',
            // Some MariaDB versions return UNION columns as strings even when the receipt stores integers.
            'entry_id' => isset($receipt->entry_id) ? (int) $receipt->entry_id : null,
            'revision_id' => isset($receipt->entry_revision_id) ? (int) $receipt->entry_revision_id : null,
            ...($reason === null ? [] : ['reason' => $reason->value]),
        ];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    private function runAction(int $siteId, int $executionId, int $position, Closure $action): mixed
    {
        $connection = DB::connection();
        $pdo = $connection->transactionLevel() === 0 ? $connection->getRawPdo() : null;
        try {
            return TransactionRecovery::run($connection, $action);
        } catch (ImportActionRefusal $refused) {
            // This exception leaves the action callback before commit. Observe the same, now rolled-back connection.
            // An outer host transaction, driver failure or lost connection leaves the action unresolved.
            $this->recordRefusal($connection, $pdo instanceof PDO ? $pdo : null, $siteId, $executionId, $position, $refused->reason);

            throw $refused->reason->failure();
        }
    }

    private function recordRefusal(Connection $connection, ?PDO $pdo, int $siteId, int $executionId, int $position, ImportActionReason $reason): void
    {
        try {
            if ($pdo === null || $connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
                return;
            }

            TransactionRecovery::run($connection, function () use ($siteId, $executionId, $position, $reason): void {
                $execution = ImportExecution::query()->where('site_id', $siteId)->lockForUpdate()->find($executionId);
                if ($execution?->state !== 'active') {
                    return;
                }
                $source = ImportSource::query()->where('site_id', $siteId)->lockForUpdate()->find($execution->import_source_id);
                if ($source?->active_execution_id !== $execution->id
                    || $this->receiptQuery($siteId, $executionId)->where('position', $position)->lockForUpdate()->exists()) {
                    return;
                }

                $diagnostic = ImportActionDiagnostic::query()->where('site_id', $siteId)->where('import_execution_id', $executionId)
                    ->where('position', $position)->lockForUpdate()->first() ?? new ImportActionDiagnostic;
                $diagnostic->forceFill([
                    'import_source_id' => $source->id,
                    'import_execution_id' => $executionId,
                    'position' => $position,
                    'reason_code' => $reason->value,
                ])->save();
            });
        } catch (Throwable) {
            // A journal write can itself be interrupted. Preserve the original refusal for the caller.
        }
    }

    private function source(string $key): ImportSource
    {
        $siteId = $this->siteId();

        if (! self::validKey($key)) {
            throw new InvalidArgumentException('Invalid import source identifier.');
        }

        return ImportSource::query()->where('site_id', $siteId)->firstOrCreate(['source_key' => $key]);
    }

    private function recordApproval(int $sourceId, string $planDigest): ImportExecution
    {
        $siteId = $this->siteId();

        if (preg_match('/\A[0-9a-f]{64}\z/', $planDigest) !== 1) {
            throw new InvalidArgumentException('Invalid import plan digest.');
        }

        $source = ImportSource::query()->where('site_id', $siteId)->findOrFail($sourceId);

        return ImportExecution::query()->where('site_id', $siteId)->firstOrCreate([
            'import_source_id' => $source->getKey(),
            'plan_digest' => $planDigest,
        ]);
    }

    /**
     * Apply one approved draft action. The plan supplies the expected target revision for updates.
     *
     * @param  array{title: string, slug: string, values?: array<string, mixed>, links?: LinkTargets, inline_media?: list<Placement>}  $content
     */
    private function writeDraft(
        int $executionId,
        string $sourceType,
        string $sourceId,
        EntryType $type,
        array $content,
        ?int $expectedRevisionId,
        int $position,
        ImportSchema $schema,
    ): Entry {
        $siteId = $this->siteId();
        $entryTypeId = $type->id;

        if (! self::validKey($sourceType) || $sourceId === '' || strlen($sourceId) > 4096) {
            throw new InvalidArgumentException('Invalid import record identity.');
        }

        $attributes = [
            'title' => $content['title'],
            'slug' => $content['slug'],
            ...array_intersect_key($content, ['values' => true, 'links' => true, 'inline_media' => true]),
        ];

        return $this->runAction($siteId, $executionId, $position, function () use (
            $siteId, $executionId, $sourceType, $sourceId, $type, $entryTypeId, $attributes, $expectedRevisionId, $position, $schema
        ): Entry {
            $execution = ImportExecution::query()->where('site_id', $siteId)->lockForUpdate()->findOrFail($executionId);

            // Serialize actions for this source on row-locking engines. SQLite
            // can refuse a stale snapshot at the write and the caller can retry.
            $source = ImportSource::query()->where('site_id', $siteId)->lockForUpdate()->findOrFail($execution->import_source_id);
            $receipt = $this->receiptQuery($siteId, $execution->id)->where('position', $position)->lockForUpdate()->first();
            if ($receipt !== null) {
                return Entry::withTrashed()->where('site_id', $siteId)->findOrFail($receipt->entry_id);
            }
            if ($source->active_execution_id !== $execution->id) {
                throw new DomainException('The approved execution is no longer active.');
            }

            $identity = [
                'import_source_id' => $execution->import_source_id,
                'source_type' => $sourceType,
                'source_id_hash' => hash('sha256', $sourceId),
            ];

            $mapping = $this->mappingQuery($siteId, $execution->import_source_id, $sourceType, $sourceId)->lockForUpdate()->first();
            $creating = $mapping === null;
            if ($mapping === null) {
                if ($expectedRevisionId !== null) {
                    throw new ImportActionRefusal(ImportActionReason::MappingMissing);
                }

                $mapping = (new ImportMapping)->forceFill($identity);
                $entry = new Entry(['entry_type_id' => $entryTypeId, 'status' => 'draft']);
            } else {
                $entry = Entry::query()->where('site_id', $siteId)->lockForUpdate()->find($mapping->entry_id);
                if (! $this->usableDraft($entry, $entryTypeId)) {
                    throw new ImportActionRefusal(ImportActionReason::MappedDraftUnavailable);
                }

                $revisionId = $this->revisionId($entry);
                if ($revisionId !== $mapping->entry_revision_id || self::entryState($entry) !== $mapping->entry_state_hash) {
                    throw new ImportActionRefusal(ImportActionReason::MappedDraftChanged);
                }

                if ($mapping->last_execution_id === $execution->id) {
                    throw new RuntimeException('The applied draft is missing its action receipt.');
                }

                if ($revisionId !== $expectedRevisionId) {
                    throw new ImportActionRefusal(ImportActionReason::ApprovedRevisionStale);
                }
            }

            $type = $schema->currentType($type);
            $this->siteForAvailableType($siteId, $type);
            $entry->fill(DraftFieldValues::attributes(
                $type, $creating ? null : $entry, ['title' => $attributes['title'], 'slug' => $attributes['slug']],
                $this->resolveInlineMedia($siteId, $execution->import_source_id, $attributes),
            ));

            if (! $entry->save()) {
                throw new ImportActionRefusal(ImportActionReason::DraftWriteRefused);
            }

            $entry->refresh();
            $revisionId = $this->revisionId($entry) ?? throw new RuntimeException('The destination draft has no revision.');
            $mapping->forceFill([
                'entry_id' => $entry->getKey(),
                'entry_revision_id' => $revisionId,
                'entry_state_hash' => self::entryState($entry),
                'last_execution_id' => $execution->id,
            ]);

            if (! $mapping->save()) {
                throw new ImportActionRefusal(ImportActionReason::MappingWriteRefused);
            }

            $this->saveReceipt($execution, $position, $creating ? 'created' : 'updated', $entry, $revisionId);

            return $entry;
        });
    }

    private function saveReceipt(ImportExecution $execution, int $position, string $outcome, Entry $entry, int $revisionId): void
    {
        $receipt = (new ImportActionReceipt)->forceFill([
            'import_source_id' => $execution->import_source_id,
            'import_execution_id' => $execution->id,
            'position' => $position,
            'outcome' => $outcome,
            'entry_id' => $entry->getKey(),
            'entry_revision_id' => $revisionId,
        ]);

        if (! $receipt->save()) {
            throw new ImportActionRefusal(ImportActionReason::ReceiptWriteRefused);
        }
    }

    /** @return Builder<ImportMapping> */
    private function mappingQuery(int $siteId, int $sourceId, string $type, string $recordId): Builder
    {
        return ImportMapping::query()->where('site_id', $siteId)->where([
            'import_source_id' => $sourceId,
            'source_type' => $type,
            'source_id_hash' => hash('sha256', $recordId),
        ]);
    }

    /** @phpstan-assert-if-true Entry $entry */
    private function usableDraft(?Entry $entry, int $typeId): bool
    {
        return $entry !== null && $entry->entry_type_id === $typeId && $entry->status === 'draft';
    }

    private function revisionId(Entry $entry, bool $lock = true): ?int
    {
        $revisions = $entry->revisions()->latest('id');
        if ($lock) {
            $revisions->lockForUpdate();
        }
        $revision = $revisions->first();

        return $revision === null ? null : (int) $revision->getKey();
    }

    public static function entryState(Entry $entry): string
    {
        $attributes = $entry->getRawOriginal();
        ksort($attributes, SORT_STRING);

        return self::hashState([$attributes, $entry->relationState()]);
    }

    /** @param array<array-key, mixed> $state */
    private static function hashState(array $state): string
    {
        return hash('sha256', serialize($state));
    }

    private static function validKey(string $key): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9._:-]{0,95}$/D', $key) === 1;
    }

    private function siteForAvailableType(int $siteId, EntryType $type): Site
    {
        $orgId = $this->context->orgId();
        $site = $orgId === null || $siteId !== $this->context->siteId() ? null
            : Site::query()->useWritePdo()->where('org_id', $orgId)->find($siteId);
        if ($site === null || ($type->org_id !== null && $type->org_id !== $site->org_id)
            || ! EntryTypeAvailability::isEnabledFor($type, $site)) {
            throw new DomainException('A destination entry type is no longer available.');
        }

        return $site;
    }

    private function siteId(): int
    {
        return $this->context->siteId() ?? throw new LogicException('The import journal requires a destination Site.');
    }
}
