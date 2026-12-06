<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use DomainException;
use InvalidArgumentException;
use JsonException;
use Kitsune\Core\Fields\Types\RichTextType;

/**
 * @internal
 *
 * @phpstan-import-type Source from WordPressWxrExport
 * @phpstan-import-type SourceRow from WordPressWxrExport
 */
final readonly class WordPressSourceInput
{
    public function __construct(private WordPressDraftInput $drafts) {}

    /** @return array<string, array<string, true>> */
    public static function metadataKeys(string $acfSchema): array
    {
        $keys = [];
        foreach (self::fields($acfSchema) as $type => $fields) {
            foreach (array_keys($fields) as $handle) {
                $keys[$type][$handle] = true;
                $keys[$type]['_'.$handle] = true;
            }
        }
        $keys['attachment'] = ['_wp_attached_file' => true];

        return $keys;
    }

    /**
     * @param  Source  $source
     * @param  array<string, int>  $destinationTypes
     * @param  list<ImportMediaAsset>  $media
     * @param  array<string, string>  $bodyFields
     */
    public function preview(
        string $mode, array $source, string $sourceKey, string $acfSchema, array $destinationTypes,
        bool $complete, array $media, ?string $mediaRoot, array $bodyFields = [], ?string $inlineInventory = null, ?WordPressTaxonomyMap $taxonomy = null,
        ?WordPressRowExclusions $exclusions = null,
    ): ImportPlan {
        if ($exclusions !== null && $mode !== 'direct') {
            throw new InvalidArgumentException('WordPress row exclusions require an offline database snapshot.');
        }
        $exclusions?->confirmSource($sourceKey, $source['blog'], $source['table_prefix'] ?? null);
        $fields = self::fields($acfSchema);
        $descriptors = array_column($media, null, 'sourceId');
        foreach ($bodyFields as $type => $field) {
            if (isset($fields[$type][$field])) {
                throw new InvalidArgumentException('A body field cannot also be mapped from ACF.');
            }
        }
        $inventory = $inlineInventory === null ? [] : WordPressInlineImages::read($inlineInventory);
        if ($taxonomy !== null && ! isset($source['terms'])) {
            throw new InvalidArgumentException('Reviewed taxonomy import requires term definitions from the raw WordPress source.');
        }
        [$termDrafts, $termIds, $taxonomyFindings] = $taxonomy?->terms($source['terms'] ?? [], $destinationTypes, completeTermInventory: $mode === 'direct') ?? [[], [], []];
        $termLinks = [];
        $placements = [];
        $findings = [];
        $notices = $bodyFields === [] ? [] : [[
            'position' => 0, 'code' => 'wordpress-body-source-rendering-not-reproduced',
        ]];
        $bodyBytes = 0;
        $metadataOnly = $bodyFields === [];
        $records = [];
        $attachments = [];
        $approved = [];
        $unmatchedExclusions = $exclusions->rows ?? [];
        foreach ($source['rows'] as $row) {
            $id = $row['id'];
            if ($row['type'] === 'attachment') {
                $asset = $descriptors[$id] ?? null;
                if ($asset === null || $asset->sourceType !== 'attachment' || ($row['meta']['_wp_attached_file'] ?? []) !== [$asset->path]) {
                    $findings[] = ['code' => 'attachment-path-not-approved', 'source_id' => $id];

                    continue;
                }
                $attachments[] = ['source_id' => $id, 'source_size' => $asset->size, 'source_sha256' => $asset->sha256];
                $approved[] = $asset;

                continue;
            }
            if (! isset($destinationTypes[$row['type']]) || ! in_array($row['status'], ['publish', 'draft'], true)) {
                $identity = ['type' => $row['type'], 'status' => $row['status'], 'content_sha256' => $row['content_sha256']];
                if (($unmatchedExclusions[$id] ?? null) === $identity) {
                    unset($unmatchedExclusions[$id]);
                    $operational = ($row['type'] === 'revision' && $row['status'] === 'inherit') || $row['status'] === 'auto-draft';
                    $notices[] = [
                        'position' => 0,
                        'code' => $operational ? 'wordpress-reviewed-operational-row-omitted' : 'wordpress-reviewed-source-row-omitted',
                        'source_id' => $id,
                    ];
                } else {
                    $findings[] = ['code' => 'post-kind-or-status-needs-review', 'source_id' => $id];
                }

                continue;
            }

            [$values, $links, $issues] = self::recordFields($fields[$row['type']] ?? [], $row['meta']);
            foreach ($issues as $field => $code) {
                $findings[] = ['code' => $code, 'source_id' => $id, 'field' => (string) $field];
            }
            $bodyField = $bodyFields[$row['type']] ?? null;
            if ($bodyField === null) {
                $metadataOnly = true;
            } else {
                $reviewed = $inventory[$id] ?? null;
                $images = null;
                try {
                    if ($reviewed !== null) {
                        unset($inventory[$id]);
                        if (array_key_exists($reviewed['relation'], $fields[$row['type']] ?? [])) {
                            throw new DomainException('The inline relation is already mapped from ACF.');
                        }
                        $images = WordPressInlineImages::verify($reviewed, $row['type'], $row['content_sha256'], $descriptors);
                    }
                    [$normalized, $bodyFinding] = self::body($row, $images['urls'] ?? []);
                } catch (DomainException) {
                    [$normalized, $bodyFinding] = [null, 'inline-image-inventory-mismatch'];
                }
                if ($bodyFinding !== null) {
                    $findings[] = ['code' => $bodyFinding, 'source_id' => $id, 'field' => $bodyField];
                } elseif (strlen($normalized) > WordPressBodyRead::MAX_TOTAL_BYTES - $bodyBytes) {
                    $findings[] = ['code' => 'body-output-exceeds-byte-limit', 'source_id' => $id, 'field' => $bodyField];
                } else {
                    $bodyBytes += strlen($normalized);
                    $values[$bodyField] = $normalized;
                    if ($images !== null && $reviewed !== null) {
                        $placements[$id] = [
                            'relation' => $reviewed['relation'], 'attachments' => $images['attachments'], 'positions' => $images['positions'],
                        ];
                    }
                    $bodyNoticeFlags = [
                        'wordpress-body-markup-normalized' => $normalized !== $row['body'],
                        'wordpress-body-classic-layout-needs-review' => ! str_contains($row['body'], '<!-- wp:')
                            && preg_match('/\R[ \t]*\R/u', $row['body']) === 1,
                    ];
                    foreach (array_keys(array_filter($bodyNoticeFlags)) as $notice) {
                        $notices[] = [
                            'position' => count($records) + 1,
                            'code' => $notice,
                            'source_id' => $id,
                            'field' => $bodyField,
                        ];
                    }
                }
            }
            $omitted = isset($row['has_taxonomy_links']);
            if ($taxonomy !== null) {
                [$membershipLinks, $missing, $omitted] = $taxonomy->links($row['type'], $row['memberships'] ?? [], $termIds);
                if (isset($row['unresolved_taxonomy_membership'])) {
                    if ($membershipLinks === []) {
                        $omitted = true;
                    } else {
                        $findings[] = ['code' => 'taxonomy-relationship-target-unavailable', 'source_id' => $id];
                    }
                }
                foreach ($missing as $field) {
                    $findings[] = ['code' => 'taxonomy-membership-unmapped', 'source_id' => $id, 'field' => $field];
                }
                $occupied = $fields[$row['type']] ?? [];
                if (array_intersect_key($membershipLinks, $occupied) !== []
                    || ($bodyField !== null && array_key_exists($bodyField, $membershipLinks))
                    || (isset($placements[$id]) && array_key_exists($placements[$id]['relation'], $membershipLinks))) {
                    $findings[] = ['code' => 'taxonomy-relation-already-mapped', 'source_id' => $id];
                } else {
                    $termLinks[$id] = $membershipLinks;
                }
            }
            if ($omitted) {
                $notices[] = [
                    'position' => count($records) + 1, 'code' => 'wordpress-taxonomy-links-not-imported', 'source_id' => $id,
                ];
            }
            $records[] = [
                'source' => ['type' => $row['type'], 'id' => $id],
                'parent_source_id' => $row['parent'],
                'source_status' => $row['status'],
                'source_utc_date' => $row['utc'],
                'content_sha256' => $row['content_sha256'],
                'title' => $row['title'], 'slug' => $row['slug'],
                'values' => (object) $values, 'media_references' => (object) $links,
            ];
        }
        foreach (array_keys($inventory) as $unused) {
            $findings[] = ['code' => 'unmatched-inline-image-inventory', 'source_id' => (string) $unused];
        }
        foreach (array_keys($unmatchedExclusions) as $unused) {
            $findings[] = ['code' => 'unmatched-row-exclusion', 'source_id' => (string) $unused];
        }
        if (count($approved) !== count($media)) {
            $findings[] = ['code' => 'attachment-descriptors-not-used'];
        }

        $projection = json_encode([
            'format' => 1,
            'blocked' => $findings !== [],
            'records' => $records,
            'media' => $attachments,
            'findings' => $findings,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $snapshot = hash('sha256', "kitsune.wordpress.1\0".$mode."\0".$source['sha256'].hash('sha256', $acfSchema).hash('sha256', $projection)
            .($bodyFields === [] ? '' : hash('sha256', json_encode($bodyFields, JSON_THROW_ON_ERROR)))
            .($inlineInventory === null ? '' : hash('sha256', $inlineInventory))
            .($exclusions === null ? '' : "\0exclusions\0".$exclusions->digest)
            .($taxonomy === null ? '' : "\0taxonomy\0".$taxonomy->digest));

        return $this->drafts->preview(
            $mode, $sourceKey, $projection, $destinationTypes, $complete, $approved, $mediaRoot, $snapshot,
            $source['blog'], $notices, $metadataOnly, $bodyFields, $placements, $termDrafts, $termLinks, $taxonomyFindings,
        );
    }

    /**
     * @param  SourceRow  $row
     * @param  list<string>  $reviewedUrls
     * @return array{string, null}|array{null, string}
     */
    private static function body(array $row, array $reviewedUrls): array
    {
        if (isset($row['body_finding'])) {
            return [null, $row['body_finding']];
        }
        $raw = $row['body'] ?? null;
        if ($raw === null || preg_match('//u', $raw) !== 1 || hash('sha256', $raw) !== $row['content_sha256']) {
            return [null, 'body-source-bytes-unverified'];
        }

        if (self::containsEmbeddedMedia($raw, $reviewedUrls !== [])) {
            return [null, 'body-inline-media-needs-rehosting'];
        }

        $richText = new RichTextType;
        $normalized = $richText->sanitize(self::plainTextParagraphs($raw));
        if ($reviewedUrls !== []) {
            $normalized = $richText->sanitize(InlineMediaPlacement::preview($normalized, $reviewedUrls));
        } elseif (preg_match('~<img(?:\s|>)~', $normalized) === 1) {
            return [null, 'body-inline-media-needs-rehosting'];
        }
        if (trim($raw) !== '' && trim($normalized) === '') {
            return [null, 'body-has-no-convertible-content'];
        }
        if ($richText->sanitize($normalized) !== $normalized) {
            return [null, 'body-normalization-is-unstable'];
        }

        return [$normalized, null];
    }

    private static function containsEmbeddedMedia(string $raw, bool $reviewedImages): bool
    {
        // Leave recognized references in source custody until a rehost plan covers them.
        if (preg_match($reviewedImages
            ? '~<img\b(?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*?\s(?:srcset|style)\s*=~i'
            : '~<img\b|<!--\s*wp:image\b~i', $raw) !== 0) {
            return true;
        }
        $remaining = $reviewedImages ? preg_replace('~<img\b(?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*>~i', '', $raw) : $raw;
        if ($remaining === null) {
            return true;
        }

        return preg_match(<<<'REGEX'
            ~
              <(?:picture|audio|video|source|iframe|object|embed|svg)\b
            | \[(?:gallery|audio|video|embed|caption|playlist)\b
            | <!--\s*wp:(?:gallery|embed|cover|file|media-text|audio|video|core-embed/[^\s]+)\b
            | <[^>]+\bstyle\s*=\s*["'][^>]*?\burl\s*\(
            | <[^>]+\b(?:href|src)\s*=\s*["']?[^"'>\s]*?/?wp-content/uploads/
            ~ix
            REGEX, $remaining) !== 0;
    }

    private static function plainTextParagraphs(string $body): string
    {
        if (trim($body) === '' || preg_match('/<[\/a-z!]/i', $body) === 1 || strpbrk($body, "\r\n") === false) {
            return $body;
        }

        $text = str_replace(["\r\n", "\r"], "\n", trim($body));
        $paragraphs = preg_split('/\n(?:[ \t]*\n)+/', $text) ?: [$text];

        return implode('', array_map(static fn (string $paragraph): string => '<p>'
            .str_replace("\n", '<br>', htmlspecialchars($paragraph, ENT_QUOTES | ENT_HTML5, 'UTF-8', double_encode: false))
            .'</p>', $paragraphs));
    }

    /**
     * @return array<string, array<string, array{key: string, kind: string, required: bool}>>
     */
    private static function fields(string $bytes): array
    {
        try {
            $schema = ImportJson::decode($bytes, associative: true, depth: 64);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The reviewed ACF report must be valid JSON with unique object keys.', previous: $failure);
        }
        if (! is_array($schema) || ($schema['blocked'] ?? null) !== false || ! is_array($schema['groups'] ?? null)) {
            throw new InvalidArgumentException('Supply an unblocked reviewed ACF field report.');
        }

        $definitions = [];
        foreach ($schema['groups'] as $group) {
            if (! is_array($group) || ! is_array($group['post_types'] ?? null) || ! is_array($group['fields'] ?? null)) {
                throw new InvalidArgumentException('The reviewed ACF field group is invalid.');
            }
            foreach ($group['post_types'] as $type) {
                if (! is_string($type) || $type === '') {
                    throw new InvalidArgumentException('The reviewed ACF field group needs a post type.');
                }
                foreach ($group['fields'] as $field) {
                    if (! is_array($field) || ! is_string($field['name'] ?? null) || $field['name'] === ''
                        || ! is_string($field['source_key'] ?? null) || ! is_bool($field['required'] ?? null)
                        || ! is_string($field['proposed_kind'] ?? null) || isset($definitions[$type][$field['name']])) {
                        throw new InvalidArgumentException('The reviewed ACF report contains an invalid or repeated field.');
                    }
                    $definitions[$type][$field['name']] = ['key' => $field['source_key'], 'kind' => $field['proposed_kind'], 'required' => $field['required']];
                }
            }
        }

        return $definitions;
    }

    /**
     * @param  array<string, array{key: string, kind: string, required: bool}>  $fields
     * @param  array<string, list<?string>>  $meta
     * @return array{array<string, scalar|null>, array<string, string|null>, array<string, string>}
     */
    private static function recordFields(array $fields, array $meta): array
    {
        $values = $links = $issues = [];
        foreach ($fields as $handle => $field) {
            $valuesForField = $meta[$handle] ?? [];
            $refs = $meta['_'.$handle] ?? [];
            if ($valuesForField === [] && $refs === [] && ! $field['required']) {
                continue;
            }
            if ($refs !== [$field['key']] || count($valuesForField) !== 1 || ! is_string($valuesForField[0])) {
                $issues[$handle] = 'ambiguous-acf-value';

                continue;
            }

            $raw = $valuesForField[0];
            if ($raw === '' && ! $field['required'] && $field['kind'] === 'media-reference') {
                $links[$handle] = null;

                continue;
            }
            if ($raw === '' && ! $field['required'] && $field['kind'] === 'number') {
                $values[$handle] = null;

                continue;
            }
            if ($field['kind'] === 'media-reference' && preg_match('/^[1-9][0-9]{0,63}$/D', $raw) === 1) {
                $links[$handle] = $raw;

                continue;
            }
            $value = match ($field['kind']) {
                'text' => $raw,
                'boolean' => match ($raw) {
                    '0' => false,
                    '1' => true,
                    default => null,
                },
                'number' => preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $raw) === 1 ? $raw : null,
                default => null,
            };
            if ($value === null || ($field['required'] && $value === '')) {
                $issues[$handle] = 'unsupported-acf-value';
            } else {
                $values[$handle] = $value;
            }
        }

        return [$values, $links, $issues];
    }
}
