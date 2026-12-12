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
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use InvalidArgumentException;
use JsonException;
use Kitsune\Core\Fields\Types\RichTextType;

/**
 * @internal
 *
 * @phpstan-import-type Source from WordPressWxrExport
 * @phpstan-import-type SourceRow from WordPressWxrExport
 * @phpstan-import-type ReviewedBody from WordPressReviewedBodies
 *
 * @phpstan-type AcfFields array<string, array<string, array{key: string, kind: string, required: bool}>>
 */
final readonly class WordPressSourceInput
{
    /** libxml2's XML_ERR_INTERNAL_ERROR, used for a stopped HTML parse on some versions. */
    private const LIBXML_INTERNAL_ERROR = 1;

    /** Block elements retained by the destination rich-text field. */
    private const RICH_TEXT_BLOCK_TAGS = ['p', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote', 'pre', 'figure', 'figcaption'];

    /** Core blocks whose stored HTML fits the destination's reviewed rich text. */
    private const STATIC_RICH_TEXT_BLOCKS = ['paragraph', 'heading', 'list', 'list-item', 'quote', 'pullquote', 'code', 'preformatted', 'verse'];

    /** Only attribute-free inline wrappers can be unwrapped without losing source meaning. */
    private const SAFE_UNWRAPPED_TAGS = ['span'];

    private const FEATURED_IMAGE_KEY = '_thumbnail_id';

    public function __construct(private WordPressDraftInput $drafts, private ImportJournal $journal) {}

    /**
     * @param  AcfFields  $definitions
     * @param  array<string, int>  $destinationTypes
     * @return array<string, array<string, true>>
     */
    private static function metadataKeys(array $definitions, array $destinationTypes): array
    {
        $keys = [];
        foreach ($definitions as $type => $fields) {
            foreach (array_keys($fields) as $handle) {
                $keys[$type][$handle] = true;
                $keys[$type]['_'.$handle] = true;
            }
        }
        foreach (array_keys($destinationTypes) as $type) {
            $keys[$type][self::FEATURED_IMAGE_KEY] = true;
        }
        $keys['attachment'] = ['_wp_attached_file' => true];

        return $keys;
    }

    /**
     * @param  Source|Closure(array<string, array<string, true>>): Source  $source
     * @param  array<string, int>  $destinationTypes
     * @param  list<ImportMediaAsset>  $media
     * @param  array<string, string>  $bodyFields
     * @param  (Closure(): WordPressReviewedBodies)|null  $readReviewedBodies
     */
    public function preview(
        string $mode, array|Closure $source, string $sourceKey, string $acfSchema, array $destinationTypes,
        bool $complete, array $media, ?string $mediaRoot, array $bodyFields = [], ?string $inlineInventory = null, ?WordPressTaxonomyMap $taxonomy = null,
        ?WordPressRowExclusions $exclusions = null, bool $reviewSource = false, ?Closure $readReviewedBodies = null,
    ): ImportPlan {
        $projection = $this->journal->readSnapshot(fn (): DraftSourceProjection => $this->project(
            $mode, $source, $sourceKey, $acfSchema, $destinationTypes, $media, $bodyFields, $inlineInventory, $taxonomy, $exclusions, $reviewSource, $readReviewedBodies,
        ));

        return $this->journal->previewProjection($sourceKey, $projection, $destinationTypes, $complete, $mediaRoot);
    }

    /**
     * @param  Source|Closure(array<string, array<string, true>>): Source  $source
     * @param  array<string, int>  $destinationTypes
     * @param  list<ImportMediaAsset>  $media
     * @param  array<string, string>  $bodyFields
     * @param  (Closure(): WordPressReviewedBodies)|null  $readReviewedBodies
     */
    private function project(
        string $mode, array|Closure $source, string $sourceKey, string $acfSchema, array $destinationTypes, array $media,
        array $bodyFields, ?string $inlineInventory, ?WordPressTaxonomyMap $taxonomy, ?WordPressRowExclusions $exclusions, bool $reviewSource,
        ?Closure $readReviewedBodies,
    ): DraftSourceProjection {
        if ($exclusions !== null && $mode !== 'direct') {
            throw new InvalidArgumentException('WordPress row exclusions require an offline database snapshot.');
        }
        $fields = self::fields($acfSchema);
        $descriptors = array_column($media, null, 'sourceId');
        foreach ($bodyFields as $type => $field) {
            if (isset($fields[$type][$field])) {
                throw new InvalidArgumentException('A body field cannot also be mapped from ACF.');
            }
        }
        $inventory = $inlineInventory === null ? [] : WordPressInlineImages::read($inlineInventory);
        $reviewedBodies = $readReviewedBodies?->__invoke();
        $mappedTypes = array_fill_keys(array_keys($destinationTypes), true);
        $taxonomy?->confirmSelection($mappedTypes, offlineDatabase: $mode === 'direct');
        $source = $source instanceof Closure ? $source(self::metadataKeys($fields, $destinationTypes)) : $source;
        $exclusions?->confirmSource($sourceKey, $source['blog'], $source['table_prefix'] ?? null);
        $reviewedBodies?->confirmSource($sourceKey, $source['blog']);
        if ($taxonomy !== null && ! isset($source['terms'])) {
            throw new InvalidArgumentException('Reviewed taxonomy import requires term definitions from the raw WordPress source.');
        }
        [$termDrafts, $termIds, $taxonomyFindings, $notices] = $taxonomy?->terms(
            $source['terms'] ?? [], decodeStoredTitles: $mode === 'direct',
        ) ?? [[], [], [], []];
        $termLinks = [];
        $placements = [];
        $findings = [];
        if ($bodyFields !== []) {
            $notices[] = ['position' => 0, 'code' => 'wordpress-body-source-rendering-not-reproduced'];
        }
        $bodyBytes = 0;
        $metadataOnly = $bodyFields === [];
        $records = [];
        $attachments = [];
        $approved = [];
        $hasSourceAuthorship = false;
        $hasSourcePublicationDate = false;
        $unmatchedExclusions = $exclusions->rows ?? [];
        $unmatchedBodies = $reviewedBodies->rows ?? [];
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
            if (! isset($mappedTypes[$row['type']]) || ! in_array($row['status'], ['publish', 'draft'], true)) {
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

            $bodyField = $bodyFields[$row['type']] ?? null;
            if (isset($row['password_protected'])) {
                $findings[] = $bodyField === null
                    ? ['code' => 'password-protected-row-needs-review', 'source_id' => $id]
                    : ['code' => $row['body_finding'] ?? 'body-is-password-protected', 'source_id' => $id, 'field' => $bodyField];

                continue;
            }

            if (isset($row['excerpt_sha256'])) {
                $notices[] = [
                    'position' => count($records) + 1, 'code' => 'wordpress-excerpt-not-imported', 'source_id' => $id,
                ];
            }
            if (isset($row['comment_count'])) {
                $notices[] = [
                    'position' => count($records) + 1, 'code' => 'wordpress-comments-not-imported', 'source_id' => $id,
                ];
            }

            [$values, $links, $issues] = self::recordFields($fields[$row['type']] ?? [], $row['meta']);
            foreach ($issues as $field => $code) {
                $findings[] = ['code' => $code, 'source_id' => $id, 'field' => (string) $field];
            }
            if (array_diff($row['meta'][self::FEATURED_IMAGE_KEY] ?? [], ['', '0', '-1']) !== []) {
                $notices[] = [
                    'position' => count($records) + 1, 'code' => 'wordpress-featured-image-not-imported', 'source_id' => $id,
                ];
            }
            if ($bodyField === null) {
                $metadataOnly = true;
            } else {
                $reviewed = $inventory[$id] ?? null;
                $staticBody = $unmatchedBodies[$id] ?? null;
                unset($unmatchedBodies[$id]);
                $images = null;
                try {
                    if ($reviewed !== null) {
                        unset($inventory[$id]);
                        if (array_key_exists($reviewed['relation'], $fields[$row['type']] ?? [])) {
                            throw new DomainException('The inline relation is already mapped from ACF.');
                        }
                        $digest = $staticBody === null ? $row['content_sha256'] : hash('sha256', $staticBody['html']);
                        $images = WordPressInlineImages::verify($reviewed, $row['type'], $digest, $descriptors);
                    }
                    $bodyResult = self::body($row, $images['urls'] ?? [], $staticBody);
                } catch (DomainException) {
                    $bodyResult = [null, 'inline-image-inventory-mismatch'];
                }
                [$normalized, $bodyFinding] = $bodyResult;
                $offset = $bodyResult[2] ?? null;
                if ($bodyFinding !== null) {
                    $findings[] = [
                        'code' => $bodyFinding,
                        'source_id' => $id,
                        'field' => $bodyField,
                        ...($offset === null || $staticBody !== null ? [] : ['source_byte_offset' => $offset]),
                    ];
                } elseif (strlen($normalized) > WordPressBodyRead::MAX_TOTAL_BYTES - $bodyBytes) {
                    $findings[] = ['code' => 'body-output-exceeds-byte-limit', 'source_id' => $id, 'field' => $bodyField];
                } else {
                    $bodyBytes += strlen($normalized);
                    $values[$bodyField] = $normalized;
                    if ($images !== null && $reviewed !== null) {
                        $placements[$id] = [
                            'relation' => $reviewed['relation'], 'attachments' => $images['attachments'], 'positions' => $images['positions'],
                        ];
                        if ($images['manual_pairing']) {
                            $notices[] = [
                                'position' => count($records) + 1,
                                'code' => 'wordpress-inline-pairing-needs-review',
                                'source_id' => $id,
                                'field' => $bodyField,
                            ];
                        }
                    }
                    $inputBody = $staticBody['html'] ?? $row['body'];
                    $bodyNoticeFlags = [
                        'wordpress-body-reviewed-static-output' => $staticBody !== null,
                        'wordpress-body-markup-normalized' => $normalized !== $inputBody,
                        'wordpress-body-classic-layout-needs-review' => ! str_contains($inputBody, '<!-- wp:')
                            && preg_match('/\R[ \t]*\R/u', $inputBody) === 1,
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
            $hasSourceAuthorship = $hasSourceAuthorship || isset($row['has_author']);
            $hasSourcePublicationDate = $hasSourcePublicationDate
                || ($row['status'] === 'publish' && ! in_array(trim($row['utc'] ?? ''), ['', '0000-00-00 00:00:00'], true));
            $records[] = [
                'source' => ['type' => $row['type'], 'id' => $id],
                'parent_source_id' => $row['parent'],
                'source_status' => $row['status'],
                'source_utc_date' => $row['utc'],
                'content_sha256' => $row['content_sha256'],
                // The database reader preserves the stored title in the source fingerprint.
                'title' => $mode === 'direct' ? html_entity_decode($row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : $row['title'],
                'slug' => $row['slug'],
                'values' => (object) $values, 'media_references' => (object) $links,
            ];
        }
        if ($hasSourcePublicationDate) {
            $notices[] = ['position' => 0, 'code' => 'wordpress-publication-date-not-imported'];
        }
        if ($hasSourceAuthorship) {
            $notices[] = ['position' => 0, 'code' => 'wordpress-authorship-not-imported'];
        }
        foreach (array_keys($inventory) as $unused) {
            $findings[] = ['code' => 'unmatched-inline-image-inventory', 'source_id' => (string) $unused];
        }
        foreach (array_keys($unmatchedExclusions) as $unused) {
            $findings[] = ['code' => 'unmatched-row-exclusion', 'source_id' => (string) $unused];
        }
        foreach (array_keys($unmatchedBodies) as $unused) {
            $findings[] = ['code' => 'unmatched-reviewed-static-body', 'source_id' => (string) $unused];
        }
        if (count($approved) !== count($media)) {
            $findings[] = ['code' => 'attachment-descriptors-not-used'];
        }

        $sourceBlog = $source['blog'];
        $sourceDigest = $source['sha256'];
        $sourceReview = $reviewSource ? self::sourceReview($mode, $fields, $source['rows'], $mappedTypes) : null;
        $reviewedDigest = $reviewedBodies?->digest;
        // Release both sets of body buffers before encoding the normalized values.
        unset($source, $row, $reviewedBodies, $unmatchedBodies);

        $projection = json_encode([
            'format' => 1,
            'blocked' => $findings !== [],
            'records' => $records,
            'media' => $attachments,
            'findings' => $findings,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $snapshot = hash('sha256', "kitsune.wordpress.1\0".$mode."\0".$sourceDigest.hash('sha256', $acfSchema).hash('sha256', $projection)
            .($bodyFields === [] ? '' : hash('sha256', json_encode($bodyFields, JSON_THROW_ON_ERROR)))
            .($inlineInventory === null ? '' : hash('sha256', $inlineInventory))
            .($exclusions === null ? '' : "\0exclusions\0".$exclusions->digest)
            .($taxonomy === null ? '' : "\0taxonomy\0".$taxonomy->digest)
            .($reviewedDigest === null ? '' : "\0reviewed-bodies\0".$reviewedDigest));

        // The draft reader decodes the projection. Drop the intermediate rows first.
        unset($records, $attachments, $findings);

        return $this->drafts->project(
            $mode, $projection, $approved, $snapshot,
            $sourceBlog, $notices, $metadataOnly, $bodyFields, $placements, $termDrafts, $termLinks, $taxonomyFindings, $sourceReview,
        );
    }

    /**
     * @param  AcfFields  $fields
     * @param  list<SourceRow>  $rows
     * @param  array<string, true>  $mappedTypes
     */
    private static function sourceReview(string $mode, array $fields, array $rows, array $mappedTypes): SourceReview
    {
        $schema = [];
        foreach ($fields as $type => $definitions) {
            $proposals = [];
            foreach ($definitions as $handle => $field) {
                $proposals[] = [
                    'handle' => (string) $handle, 'kind' => $field['kind'], 'cardinality' => 1, 'required' => $field['required'],
                    ...($field['key'] === '' ? [] : ['source_location' => $field['key']]),
                ];
            }
            $schema[] = ['source_type' => (string) $type, 'fields' => $proposals];
        }

        $addresses = [];
        $limitation = null;
        if ($mode !== 'wxr') {
            $limitation = 'wordpress-database-address-inventory-unavailable';
        } elseif ($mappedTypes === []) {
            $limitation = 'wordpress-former-address-types-unselected';
        } else {
            foreach ($rows as $row) {
                if (isset($row['password_protected']) || $row['type'] === 'attachment'
                    || $row['status'] !== 'publish' || ! isset($mappedTypes[$row['type']])) {
                    continue;
                }
                $url = $row['permalink'] ?? null;
                if ($url === null || ! SourceReview::validAddress($url)) {
                    $limitation = 'wordpress-published-links-incomplete';

                    continue;
                }
                $addresses[] = ['source_type' => $row['type'], 'source_id' => $row['id'], 'url' => $url];
            }
        }

        return new SourceReview($schema, $addresses, 'wordpress-schema-acf-only', $limitation);
    }

    /**
     * @param  SourceRow  $row
     * @param  list<string>  $reviewedUrls
     * @param  ReviewedBody|null  $staticBody
     * @return array{string, null}|array{null, string, 2?: int}
     */
    private static function body(array $row, array $reviewedUrls, ?array $staticBody): array
    {
        if (isset($row['body_finding'])) {
            return [null, $row['body_finding']];
        }
        $raw = $row['body'] ?? null;
        if ($raw === null || strlen($raw) > WordPressBodyRead::MAX_BODY_BYTES || str_contains($raw, "\0")
            || preg_match('//u', $raw) !== 1 || hash('sha256', $raw) !== $row['content_sha256']) {
            return [null, 'body-source-bytes-unverified'];
        }

        if ($staticBody !== null) {
            if ($staticBody['source_type'] !== $row['type'] || ! hash_equals($staticBody['body_sha256'], $row['content_sha256'])) {
                return [null, 'reviewed-static-body-source-mismatch'];
            }
            $raw = $staticBody['html'];
        }

        $sourceFinding = self::bodySourceFinding($raw, $reviewedUrls);
        if (is_array($sourceFinding)) {
            return [null, ...$sourceFinding];
        }
        if ($sourceFinding !== null) {
            return [null, $sourceFinding];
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

    /**
     * @param  list<string>  $reviewedUrls
     * @return null|string|array{string, int}
     */
    private static function bodySourceFinding(string $raw, array $reviewedUrls): null|string|array
    {
        // Leave other media in source custody even when every image has a reviewed plan.
        $matched = preg_match(<<<'REGEX'
            ~
              <(?:image|picture|audio|video|source|iframe|object|embed|svg)\b
            | \[(?:gallery|audio|video|embed|caption|playlist)\b
            | <!--\s*wp:(?:gallery|embed|cover|file|media-text|audio|video|core-embed/[^\s]+)\b
            ~ix
            REGEX, $raw);
        if ($matched === false) {
            return 'body-markup-not-parseable';
        }
        if ($matched === 1) {
            return 'body-inline-media-needs-rehosting';
        }
        $rawImages = preg_match_all('~<img\b~i', $raw);
        if ($rawImages === false) {
            return 'body-markup-not-parseable';
        }
        if ($rawImages !== count($reviewedUrls)) {
            return $reviewedUrls === [] ? 'body-inline-media-needs-rehosting' : 'inline-image-inventory-mismatch';
        }
        if ($reviewedUrls === [] && preg_match('~<!--\s*wp:image\b~i', $raw) === 1) {
            return 'body-inline-media-needs-rehosting';
        }
        // WordPress's tag prefilter accepts more than alphanumeric names. Without
        // the source plugin registry, even [[escaped]] syntax needs review because
        // its rendered single brackets differ from the stored double brackets.
        $shortcode = preg_match('@\[([^<>&/\[\]\x00-\x20=]++)@', $raw);
        if ($shortcode === false) {
            return 'body-markup-not-parseable';
        }
        if ($shortcode === 1) {
            return 'body-wordpress-shortcode-needs-review';
        }
        // WP_Embed::autoembed renders a bare URL on a line or alone in a p.
        $autoembed = preg_match('~^[ \t]*https?://[^\s<>"]+[ \t\r]*$~im', $raw);
        if ($autoembed === false) {
            return 'body-markup-not-parseable';
        }
        if ($autoembed === 1) {
            return 'body-wordpress-autoembed-needs-review';
        }
        // WordPress splits this exact marker into separate public pages. The
        // rich-text sanitizer would delete the comment and join those pages.
        if (str_contains($raw, '<!--nextpage-->')) {
            return 'body-wordpress-pagination-needs-review';
        }
        $blockFinding = self::rawBlockFinding($raw, $reviewedUrls !== []);
        if ($blockFinding !== null) {
            return $blockFinding;
        }
        $hasMarkup = preg_match('/<[\/a-z!]/i', $raw);
        if ($hasMarkup === false) {
            return 'body-markup-not-parseable';
        }
        if ($hasMarkup === 0) {
            return null;
        }

        // Parse the bounded source body before sanitizing away attributes. HTML permits
        // unquoted values, and entity decoding can reveal a URL the raw pattern missed.
        $document = new DOMDocument;
        $marker = bin2hex(random_bytes(16));
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $document->loadHTML(
                '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div data-kitsune-source-root="'
                    .$marker.'">'
                    .$raw.'</div><span data-kitsune-parse-end="'.$marker.'"></span></body></html>',
                LIBXML_HTML_NODEFDTD | LIBXML_NONET,
            );
            $parseStopped = false;
            foreach (libxml_get_errors() as $error) {
                if ($error->level === LIBXML_ERR_FATAL || $error->code === self::LIBXML_INTERNAL_ERROR) {
                    $parseStopped = true;
                    break;
                }
            }
            $parseEnd = null;
            foreach ($document->getElementsByTagName('span') as $span) {
                if ($span->getAttribute('data-kitsune-parse-end') === $marker) {
                    $parseEnd = $span;
                    break;
                }
            }
            $sourceRoot = null;
            foreach ($document->getElementsByTagName('div') as $div) {
                if ($div->getAttribute('data-kitsune-source-root') === $marker) {
                    $sourceRoot = $div;
                    break;
                }
            }
            if (! $loaded || $parseStopped || $parseEnd === null || $sourceRoot === null) {
                return 'body-markup-not-parseable';
            }

            $documentRoot = $document->documentElement;
            $head = $document->getElementsByTagName('head')->item(0);
            $body = $document->getElementsByTagName('body')->item(0);
            $charset = $head?->getElementsByTagName('meta')->item(0);
            $sourceMarkupLost = false;
            $reviewedImageIndex = 0;

            foreach ($document->getElementsByTagName('*') as $element) {
                $synthetic = $element === $documentRoot || $element === $head || $element === $body
                    || $element === $charset || $element === $sourceRoot || $element === $parseEnd;
                $tag = strtolower($element->tagName);
                if ($tag === 'img') {
                    if (! isset($reviewedUrls[$reviewedImageIndex]) || ! $element->hasAttribute('src')
                        || ! hash_equals($reviewedUrls[$reviewedImageIndex], $element->getAttribute('src'))) {
                        return 'inline-image-inventory-mismatch';
                    }
                    // The editor drops these source attributes while making a media slot.
                    foreach (['width', 'height', 'title', 'lang', 'dir'] as $discarded) {
                        if ($element->hasAttribute($discarded)) {
                            return 'body-source-markup-needs-review';
                        }
                    }
                    $reviewedImageIndex++;
                }
                if ($tag === 'figure' && $reviewedUrls !== [] && $element->getElementsByTagName('img')->length > 0) {
                    if ($element->attributes->length > 0) {
                        return 'body-source-markup-needs-review';
                    }
                    $imagesInFigure = $captions = 0;
                    foreach ($element->childNodes as $child) {
                        if ($child instanceof DOMText && trim($child->data) === '') {
                            continue;
                        }
                        if (! $child instanceof DOMElement) {
                            return 'body-source-markup-needs-review';
                        }
                        if (strtolower($child->tagName) === 'img') {
                            $imagesInFigure++;
                        } elseif (strtolower($child->tagName) === 'figcaption' && $child->attributes->length === 0) {
                            $captions++;
                        } else {
                            return 'body-source-markup-needs-review';
                        }
                    }
                    if ($imagesInFigure !== 1 || $captions > 1 || $element->getElementsByTagName('img')->length !== 1) {
                        return 'body-source-markup-needs-review';
                    }
                }
                if ($tag === 'p') {
                    $onlyText = true;
                    foreach ($element->childNodes as $child) {
                        if ($child instanceof DOMElement) {
                            $onlyText = false;
                            break;
                        }
                    }
                    if ($onlyText) {
                        $paragraphUrl = preg_match('~^\s*https?://[^\s<>"]+\s*$~i', $element->textContent);
                        if ($paragraphUrl === false) {
                            return 'body-markup-not-parseable';
                        }
                        if ($paragraphUrl === 1) {
                            return 'body-wordpress-autoembed-needs-review';
                        }
                    }
                }
                if (strtolower($element->tagName) === 'style') {
                    $cssReference = preg_match('/\burl\s*\(|@import\b/i', $element->textContent);
                    if ($cssReference === false) {
                        return 'body-markup-not-parseable';
                    }
                    if ($cssReference === 1) {
                        return 'body-inline-media-needs-rehosting';
                    }
                    if (trim($element->textContent) !== '') {
                        return 'body-source-style-needs-review';
                    }
                }
                foreach ($element->attributes as $attribute) {
                    $name = strtolower($attribute->name);
                    $value = trim($attribute->value);
                    if ($value === '') {
                        if (! $synthetic && ! in_array($name, RichTextType::ALLOWED_ATTRIBUTES, true)) {
                            $sourceMarkupLost = true;
                        }

                        continue;
                    }
                    if ($tag === 'img' && $name === 'src') {
                        // The exact source URL was already matched to this ordered image.
                        continue;
                    }
                    $cssReference = preg_match('/\burl\s*\(/i', $value);
                    $dataUrl = preg_match('~https?://|/(?:wp-content/)?uploads/|^/|^\.\.?/~i', $value);
                    if ($cssReference === false || $dataUrl === false) {
                        return 'body-markup-not-parseable';
                    }
                    if ($cssReference === 1 || str_contains(strtolower($value), '/uploads/')
                        || in_array($name, ['background', 'poster', 'srcset'], true)
                        || (! in_array(strtolower($element->tagName), RichTextType::ALLOWED_TAGS, true)
                            && in_array($name, ['src', 'href', 'data', 'xlink:href'], true))
                        || (str_starts_with($name, 'data-') && ($dataUrl === 1
                            || preg_match('/(?:^|[-_:])(image|background|poster|src|srcset|media)$/i', $name) !== 0))) {
                        return 'body-inline-media-needs-rehosting';
                    }
                    if ($name === 'style') {
                        return 'body-source-style-needs-review';
                    }
                    if (($name === 'href' || $name === 'src') && ! self::urlSurvivesSanitizer($value)) {
                        $sourceMarkupLost = true;
                    }
                    if (! $synthetic && ! in_array($name, RichTextType::ALLOWED_ATTRIBUTES, true)) {
                        $sourceMarkupLost = true;
                    }
                }
                foreach ($element->childNodes as $child) {
                    if ($child instanceof DOMComment && self::emptyWordPressBlock($child)) {
                        return 'body-wordpress-block-needs-review';
                    }
                }
                // A sanitizer unwraps unsupported elements without preserving their
                // rendered structure. Only a plain inline span is safe to unwrap.
                $safeUnwrapped = in_array($tag, self::SAFE_UNWRAPPED_TAGS, true) && $element->attributes->length === 0;
                if (! $synthetic && ! in_array($tag, RichTextType::ALLOWED_TAGS, true) && ! $safeUnwrapped) {
                    $sourceMarkupLost = true;
                }
            }

            if ($reviewedImageIndex !== count($reviewedUrls)) {
                return 'inline-image-inventory-mismatch';
            }

            if (! str_contains($raw, '<!-- wp:') && strpbrk($raw, "\r\n") !== false) {
                foreach ($document->getElementsByTagName('*') as $element) {
                    $children = iterator_to_array($element->childNodes);
                    $nextKinds = [];
                    $next = 'none';
                    for ($index = count($children) - 1; $index >= 0; $index--) {
                        $nextKinds[$index] = $next;
                        $kind = self::contentKind($children[$index]);
                        if ($kind !== null) {
                            $next = $kind;
                        }
                    }
                    $previousKind = 'none';
                    foreach ($children as $index => $child) {
                        if ($child instanceof DOMText && self::classicBreakNeedsReview($child, $previousKind, $nextKinds[$index])) {
                            return 'body-classic-layout-needs-review';
                        }
                        $kind = self::contentKind($child);
                        if ($kind !== null) {
                            $previousKind = $kind;
                        }
                    }
                }
            }

            return $sourceMarkupLost ? 'body-source-markup-needs-review' : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return array{string, int}|null */
    private static function rawBlockFinding(string $raw, bool $reviewedImages): ?array
    {
        $offset = 0;
        $length = strlen($raw);
        while (($start = strpos($raw, '<!--', $offset)) !== false) {
            $offset = $start + 4; // Inspect nested starts as WordPress's flat block parser does.
            $cursor = $offset;
            while ($cursor < $length && str_contains(" \t\r\n\f\v", $raw[$cursor])) {
                $cursor++;
            }
            if (strtolower(substr($raw, $cursor, 3)) !== 'wp:') {
                continue;
            }
            $reviewBlock = ['body-wordpress-block-needs-review', $start];
            $end = strpos($raw, '-->', $cursor + 3);
            $nested = strpos($raw, '<!--', $cursor + 3);
            if ($nested !== false && ($end === false || $nested < $end)) {
                return $reviewBlock;
            }
            if ($end === false) {
                return ['body-markup-not-parseable', $start];
            }
            $comment = substr($raw, $start + 4, $end - $start - 4);
            $selfClosing = preg_match('/^\s*wp:(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*\s+.*\/\s*$/isD', $comment);
            if ($selfClosing === false) {
                return ['body-markup-not-parseable', $start];
            }
            if ($selfClosing === 1) {
                return $reviewBlock;
            }
            $opening = preg_match('/^\s*wp:((?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)(?:\s+(.*))?\s*$/isD', $comment, $match);
            if ($opening === false) {
                return ['body-markup-not-parseable', $start];
            }
            if ($opening !== 1) {
                continue;
            }
            $name = str_starts_with($match[1], 'core/') ? substr($match[1], 5) : $match[1];
            $attributeBytes = trim($match[2] ?? '');
            if ($name === 'image' && $reviewedImages && $attributeBytes === '') {
                continue;
            }
            if (! in_array($name, self::STATIC_RICH_TEXT_BLOCKS, true)) {
                return $reviewBlock;
            }
            if ($attributeBytes === '') {
                continue;
            }
            try {
                $attributes = json_decode($attributeBytes, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return $reviewBlock;
            }
            if (! is_array($attributes) || array_key_exists('metadata', $attributes)) {
                return $reviewBlock;
            }
            if ($name === 'heading' && array_key_exists('level', $attributes)
                && (! is_int($attributes['level']) || ! in_array($attributes['level'], [2, 3, 4], true))) {
                return $reviewBlock;
            }
        }

        return null;
    }

    private static function emptyWordPressBlock(DOMComment $comment): bool
    {
        // WordPress also accepts an empty opening/closing pair for a block whose
        // front-end output comes entirely from its renderer.
        $opening = preg_match('/^\s*wp:((?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)(?:\s+.*)?\s*$/isD', $comment->data, $match);
        if ($opening === false) {
            return true;
        }
        if ($opening !== 1) {
            return false;
        }
        $next = $comment->nextSibling;
        while ($next instanceof DOMText && trim($next->data) === '') {
            $next = $next->nextSibling;
        }

        return $next instanceof DOMComment
            && preg_match('/^\s*\/wp:'.preg_quote($match[1], '/').'\s*$/iD', $next->data) !== 0;
    }

    private static function classicBreakNeedsReview(DOMText $text, string $previous, string $next): bool
    {
        if (strpbrk($text->data, "\r\n") === false) {
            return false;
        }

        return trim($text->data) !== '' || $previous !== 'block' || $next !== 'block';
    }

    private static function contentKind(DOMNode $node): ?string
    {
        if ($node instanceof DOMText) {
            return trim($node->data) === '' ? null : 'text';
        }
        if ($node instanceof DOMElement) {
            $tag = strtolower($node->tagName);
            if ($tag === 'br') {
                return 'break';
            }

            return in_array($tag, self::RICH_TEXT_BLOCK_TAGS, true) ? 'block' : 'inline';
        }

        return null;
    }

    private static function urlSurvivesSanitizer(string $value): bool
    {
        // Match RichTextType's URL decision on the DOM-decoded value. A source
        // link that would become '#' needs review before approval.
        $decoded = html_entity_decode(html_entity_decode($value, ENT_QUOTES | ENT_HTML5), ENT_QUOTES | ENT_HTML5);
        $normalized = (string) preg_replace('#[\x00-\x20]+#', '', $decoded);
        if ($normalized === '') {
            return true;
        }

        $hasScheme = preg_match('#^([a-z][a-z0-9+.-]*):#i', $normalized, $scheme);
        if ($hasScheme === false) {
            return false;
        }
        if ($hasScheme === 0) {
            return true;
        }

        return in_array(strtolower($scheme[1]), RichTextType::ALLOWED_URL_SCHEMES, true);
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
