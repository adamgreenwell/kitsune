<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * Convert a reviewed reader projection into the same draft plan used by CSV and JSON.
 *
 * @internal
 *
 * @phpstan-import-type Finding from ImportPlan
 * @phpstan-import-type LinkTargets from ImportPlan
 * @phpstan-import-type TermDraft from WordPressTaxonomyMap
 */
final readonly class WordPressDraftInput
{
    private const ADAPTERS = ['direct' => 'wordpress:direct:v1', 'wxr' => 'wordpress:wxr:v1'];

    private const WXR_LIMITS = [
        'export-filters-and-omissions-are-not-recoverable-from-wxr',
        'site-options-and-attachment-bytes-are-not-included',
        'author-identities-comments-taxonomy-and-url-rules-need-separate-review',
    ];

    public function __construct(private ImportJournal $journal) {}

    public static function matchesPlainPermalink(string $adapter, string $sourceType, string $sourceId, string $query): bool
    {
        if (! in_array($adapter, self::ADAPTERS, true) || preg_match('/^[1-9][0-9]{0,63}$/D', $sourceId) !== 1) {
            return false;
        }

        return match (true) {
            $query === 'p='.$sourceId => true,
            $sourceType === 'page' => $query === 'page_id='.$sourceId,
            $sourceType === 'post', $sourceType === 'attachment' => false,
            default => preg_match('/^[a-z0-9_-]{1,20}$/D', $sourceType) === 1
                && $query === 'post_type='.$sourceType.'&p='.$sourceId,
        };
    }

    /**
     * @param  array<string, int>  $destinationTypes
     * @param  list<ImportMediaAsset>  $media
     */
    public function preview(
        string $mode, string $sourceKey, string $projection, array $destinationTypes, bool $complete,
        array $media, ?string $mediaRoot,
    ): ImportPlan {
        $source = $this->journal->readSnapshot(fn (): DraftSourceProjection => $this->project($mode, $projection, $media));

        return $this->journal->previewProjection($sourceKey, $source, $destinationTypes, $complete, $mediaRoot);
    }

    /**
     * @param  list<ImportMediaAsset>  $media
     * @param  list<Finding>  $bodyNotices
     * @param  array<string, string>  $bodyFields
     * @param  array<array-key, array{relation: string, attachments: list<string>, positions: list<int>}>  $placements
     * @param  list<TermDraft>  $termDrafts
     * @param  array<array-key, LinkTargets>  $termLinks
     * @param  list<Finding>  $taxonomyFindings
     */
    public function project(
        string $mode, string $projection, array $media, ?string $snapshot = null, ?string $confirmedBlog = null,
        array $bodyNotices = [], bool $metadataOnly = true, array $bodyFields = [], array $placements = [],
        array $termDrafts = [], array $termLinks = [], array $taxonomyFindings = [], ?SourceReview $sourceReview = null,
    ): DraftSourceProjection {
        if (! isset(self::ADAPTERS[$mode])) {
            throw new InvalidArgumentException('Use a direct or WXR WordPress projection.');
        }

        try {
            $report = ImportJson::decode($projection, depth: 64);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The WordPress projection must be valid JSON with unique object keys.', previous: $failure);
        }

        if (! $report instanceof stdClass || ($report->format ?? null) !== 1 || ! is_bool($report->blocked ?? null)
            || ! self::knownKeys($report, ['format', 'source', 'blocked', 'records', 'media', 'findings', 'limits'])
            || (property_exists($report, 'source') && ! is_string($report->source))) {
            throw new InvalidArgumentException('The WordPress projection envelope is invalid.');
        }

        $media = self::approvedMedia($report->media ?? null, $media);
        $attachments = array_fill_keys(array_column($media, 'sourceId'), true);
        $drafts = [];
        $positions = [];
        $unavailableLinks = [];
        $hierarchyNotices = [];
        foreach (self::items($report->records ?? null) as $row) {
            if (! $row instanceof stdClass || ! ($row->source ?? null) instanceof stdClass
                || ! self::knownKeys($row, ['source', 'parent_source_id', 'slug', 'title', 'source_status',
                    'source_utc_date', 'content_sha256', 'values', 'media_references'])
                || ! self::knownKeys($row->source, ['type', 'id'])
                || ! is_string($row->source->type ?? null) || ! self::validId($row->source->id ?? null)) {
                throw new InvalidArgumentException('The WordPress projection contains an invalid source record.');
            }
            $id = $row->source->id;
            if (isset($positions[$id])) {
                throw new InvalidArgumentException('The WordPress projection repeats a source post ID.');
            }
            $positions[$id] = count($drafts) + 1;
            if (! in_array($row->parent_source_id ?? null, [null, '0', 0], true)) {
                $hierarchyNotices[] = [
                    'position' => $positions[$id], 'code' => 'wordpress-parent-link-not-imported', 'source_id' => $id,
                ];
            }

            $values = self::properties($row->values ?? null);
            $links = [];
            foreach (self::properties($row->media_references ?? null) as $field => $attachment) {
                if ($attachment === null) {
                    $links[$field] = [];

                    continue;
                }
                if (! self::validId($attachment)) {
                    throw new InvalidArgumentException('The WordPress projection contains an invalid attachment link.');
                }
                if (! isset($attachments[$attachment])) {
                    $unavailableLinks[$id] = true;
                }
                $links[$field] = [(object) ['source_type' => 'attachment', 'source_id' => $attachment]];
            }
            $bodyField = $bodyFields[$row->source->type] ?? null;
            $placement = $placements[$id] ?? null;
            if ($placement !== null && $bodyField !== null) {
                foreach ($placement['attachments'] as $attachment) {
                    if (! isset($attachments[$attachment])) {
                        $unavailableLinks[$id] = true;
                    }
                }
                $links[$placement['relation']] = array_map(
                    static fn (string $attachment): stdClass => (object) ['source_type' => 'attachment', 'source_id' => $attachment],
                    $placement['attachments'],
                );
            }
            foreach ($termLinks[$id] ?? [] as $field => $targets) {
                $links[$field] = array_map(static fn (array $target): stdClass => (object) $target, $targets);
            }
            $drafts[] = [
                'source_type' => $row->source->type,
                'source_id' => $id,
                'entry_type' => $row->source->type,
                'title' => $row->title ?? null,
                'slug' => $row->slug ?? null,
                'values' => (object) $values,
                'links' => (object) $links,
                ...($bodyField === null || ! isset($values[$bodyField]) ? [] : ['reviewed_rich_text' => [$bodyField]]),
                ...($placement === null || $bodyField === null ? [] : ['inline_media' => [(object) [
                    'field' => $bodyField, 'relation' => $placement['relation'], 'positions' => $placement['positions'],
                ]]]),
            ];
        }

        array_push($drafts, ...$termDrafts);
        $blockers = [...self::sourceFindings($report->findings ?? null, $positions), ...$taxonomyFindings];
        foreach (array_keys($unavailableLinks) as $id) {
            $blockers[] = ['position' => $positions[$id], 'code' => 'wordpress-unapproved-attachment-link', 'source_id' => (string) $id];
        }
        if ($drafts === [] && $media === [] && $blockers === []) {
            $blockers[] = ['position' => 0, 'code' => 'empty-wordpress-projection'];
        }
        if ($report->blocked && $blockers === []) {
            $blockers[] = ['position' => 0, 'code' => 'wordpress-source-blocked'];
        }
        $notices = $metadataOnly ? ['wordpress-body-conversion-not-performed' => ['position' => 0, 'code' => 'wordpress-body-conversion-not-performed']] : [];
        $limits = self::items($report->limits ?? []);
        array_push($limits, ...($mode === 'wxr' ? self::WXR_LIMITS : []));
        foreach ($limits as $code) {
            if (! is_string($code)) {
                throw new InvalidArgumentException('The WordPress projection contains an invalid limit.');
            }
            $diagnostic = 'wordpress-limit-'.$code;
            $notices[$diagnostic] = ['position' => 0, 'code' => $diagnostic];
        }

        return new DraftSourceProjection(
            self::ADAPTERS[$mode], $snapshot ?? hash('sha256', $projection), $drafts, $media,
            ['blockers' => $blockers, 'notices' => [...array_values($notices), ...$bodyNotices, ...$hierarchyNotices]],
            mediaIncluded: true, sourceAddress: $confirmedBlog, sourceReview: $sourceReview,
        );
    }

    /**
     * @param  array<array-key, int>  $positions
     * @return list<Finding>
     */
    private static function sourceFindings(mixed $value, array $positions): array
    {
        $findings = [];
        foreach (self::items($value) as $finding) {
            if (! $finding instanceof stdClass || ! is_string($finding->code ?? null)
                || ! self::knownKeys($finding, ['code', 'source_id', 'field', 'source_byte_offset'])
                || (isset($finding->source_id) && ! self::validId($finding->source_id))) {
                throw new InvalidArgumentException('The WordPress projection contains an invalid finding.');
            }
            $id = $finding->source_id ?? null;
            $field = ImportPlan::diagnosticField($finding->field ?? null);
            $offset = $finding->source_byte_offset ?? null;
            if (property_exists($finding, 'source_byte_offset') && (! is_int($offset)
                || $offset < 0 || $offset >= WordPressBodyRead::MAX_BODY_BYTES || $field === null || ! isset($positions[$id]))) {
                throw new InvalidArgumentException('The WordPress projection contains an invalid body offset.');
            }
            $findings[] = [
                'position' => $id === null ? 0 : ($positions[$id] ?? 0),
                'code' => 'wordpress-finding-'.$finding->code,
                ...($id === null ? [] : ['source_id' => $id]),
                ...($field === null ? [] : ['field' => $field]),
                ...($offset === null ? [] : ['source_byte_offset' => $offset]),
            ];
        }

        return $findings;
    }

    /**
     * @param  list<ImportMediaAsset>  $media
     * @return list<ImportMediaAsset>
     */
    private static function approvedMedia(mixed $value, array $media): array
    {
        $approved = [];
        foreach (self::items($value) as $item) {
            if (! $item instanceof stdClass || ! self::validId($item->source_id ?? null)
                || ! self::knownKeys($item, ['source_id', 'parent_source_id', 'source_size', 'source_sha256'])
                || ! is_int($item->source_size ?? null) || ! is_string($item->source_sha256 ?? null)
                || isset($approved[$item->source_id])) {
                throw new InvalidArgumentException('The WordPress projection contains invalid or repeated media.');
            }
            $approved[$item->source_id] = $item;
        }

        $matched = [];
        foreach ($media as $asset) {
            $record = $approved[$asset->sourceId] ?? null;
            if ($asset->sourceType !== 'attachment' || $asset->entryTypeId === null
                || $record === null || isset($matched[$asset->sourceId])
                || $asset->size !== $record->source_size || $asset->sha256 !== $record->source_sha256) {
                throw new InvalidArgumentException('An attachment descriptor differs from the reviewed WordPress projection.');
            }
            $matched[$asset->sourceId] = $asset;
        }
        if (count($matched) !== count($approved)) {
            throw new InvalidArgumentException('Provide every attachment descriptor named in the WordPress projection.');
        }

        return array_values($matched);
    }

    /** @param list<string> $keys */
    private static function knownKeys(stdClass $object, array $keys): bool
    {
        return array_diff(array_keys(get_object_vars($object)), $keys) === [];
    }

    /** @phpstan-assert-if-true string $value */
    private static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,63}$/D', $value) === 1;
    }

    /** @return list<mixed> */
    private static function items(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('The WordPress projection requires lists for its records, media and diagnostics.');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private static function properties(mixed $value): array
    {
        if ($value === []) {
            return [];
        }
        if (! $value instanceof stdClass) {
            throw new InvalidArgumentException('WordPress values and attachment links must use field handles.');
        }

        return get_object_vars($value);
    }
}
