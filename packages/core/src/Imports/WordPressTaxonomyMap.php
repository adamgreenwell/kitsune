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
 * Project reviewed WordPress taxonomy coverage onto ordinary draft entries and relations.
 *
 * @internal
 *
 * @phpstan-import-type Term from WordPressWxrExport
 * @phpstan-import-type Membership from WordPressWxrExport
 * @phpstan-import-type Finding from ImportPlan
 * @phpstan-import-type LinkTargets from ImportPlan
 *
 * @phpstan-type TermDraft array{source_type: string, source_id: string, entry_type: string, title: string, slug: string, links: stdClass}
 */
final readonly class WordPressTaxonomyMap
{
    /**
     * @param  array<string, ?string>  $taxonomies
     * @param  array<string, array<string, string>>  $memberships
     * @param  array<string, true>  $allowEmptyTerms
     */
    private function __construct(
        public string $digest,
        private array $taxonomies,
        private array $memberships,
        private array $allowEmptyTerms,
    ) {}

    public static function read(string $bytes): self
    {
        try {
            $map = ImportJson::decode($bytes, depth: 16);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The WordPress taxonomy map needs valid JSON with unique keys.', previous: $failure);
        }
        if (! $map instanceof stdClass || ($map->format ?? null) !== 1
            || ! ($map->terms ?? null) instanceof stdClass || ! ($map->memberships ?? null) instanceof stdClass
            || array_diff(array_keys(get_object_vars($map)), ['format', 'terms', 'memberships', 'allow_empty_terms']) !== []) {
            throw new InvalidArgumentException('Provide a format 1 WordPress taxonomy map with term and membership declarations.');
        }

        $taxonomies = [];
        foreach (get_object_vars($map->terms) as $taxonomy => $parent) {
            if (! self::handle($taxonomy) || ($parent !== null && ! self::handle($parent))) {
                throw new InvalidArgumentException('Map each taxonomy to its parent relation handle or null.');
            }
            $taxonomies[$taxonomy] = $parent;
        }
        $memberships = [];
        foreach (get_object_vars($map->memberships) as $postType => $mapping) {
            if (! self::handle($postType) || in_array($postType, ['attachment', 'revision'], true)
                || ! $mapping instanceof stdClass || get_object_vars($mapping) === []) {
                throw new InvalidArgumentException('Map taxonomy membership for each reviewed WordPress post type.');
            }
            $fields = get_object_vars($mapping);
            foreach ($fields as $taxonomy => $field) {
                if (! array_key_exists($taxonomy, $taxonomies) || ! self::handle($field)) {
                    throw new InvalidArgumentException('Map each membership to a declared taxonomy and a relation handle.');
                }
                $memberships[$postType][$taxonomy] = $field;
            }
            if (count(array_unique($memberships[$postType])) !== count($fields)) {
                throw new InvalidArgumentException('Use a distinct destination relation for each taxonomy membership.');
            }
        }
        if ($taxonomies === [] || $memberships === []) {
            throw new InvalidArgumentException('Declare the taxonomies and at least one post type for membership import.');
        }

        $allowed = property_exists($map, 'allow_empty_terms') ? $map->allow_empty_terms : [];
        if (! is_array($allowed) || ! array_is_list($allowed)) {
            throw new InvalidArgumentException('List the reviewed empty taxonomies in allow_empty_terms.');
        }
        $allowEmptyTerms = [];
        foreach ($allowed as $taxonomy) {
            if (! self::handle($taxonomy) || ! array_key_exists($taxonomy, $taxonomies) || isset($allowEmptyTerms[$taxonomy])) {
                throw new InvalidArgumentException('List only declared taxonomies once in allow_empty_terms.');
            }
            $allowEmptyTerms[$taxonomy] = true;
        }

        return new self(hash('sha256', $bytes), $taxonomies, $memberships, $allowEmptyTerms);
    }

    /** @param array<string, true> $mappedTypes */
    public function confirmSelection(array $mappedTypes, bool $offlineDatabase): void
    {
        if (! $offlineDatabase && $this->allowEmptyTerms !== []) {
            throw new InvalidArgumentException('Allow empty taxonomies only for a reviewed offline WordPress database.');
        }

        foreach (array_keys($this->taxonomies) as $taxonomy) {
            if (! isset($mappedTypes['wp.term.'.$taxonomy])) {
                throw new InvalidArgumentException('Map each reviewed wp.term taxonomy to an available destination entry type.');
            }
        }
        foreach (array_keys($this->memberships) as $type) {
            if (! isset($mappedTypes[$type])) {
                throw new InvalidArgumentException('Map the destination entry type for each reviewed membership post type.');
            }
        }
    }

    /**
     * @param  list<Term>  $terms
     * @return array{list<TermDraft>, array<string, array<string, string>>, list<Finding>, list<Finding>}
     */
    public function terms(array $terms, bool $decodeStoredTitles = false): array
    {
        $ids = [];
        $seen = [];
        $selected = [];
        $findings = [];
        $observed = [];
        foreach ($terms as $term) {
            if (! array_key_exists($term['taxonomy'], $this->taxonomies)) {
                continue;
            }
            $observed[$term['taxonomy']] = true;
            if (isset($term['missing_definition'])) {
                $findings[] = [
                    'position' => 0, 'code' => 'wordpress-taxonomy-term-unavailable',
                    'source_id' => $term['id'], 'field' => $term['taxonomy'],
                ];

                continue;
            }
            $selected[] = $term;
        }
        foreach ($selected as $term) {
            ['taxonomy' => $taxonomy, 'id' => $id, 'slug' => $slug] = $term;
            if (preg_match('/^[1-9][0-9]{0,63}$/D', $id) !== 1 || $slug === ''
                || isset($ids[$taxonomy][$slug]) || isset($seen[$taxonomy][$id])) {
                throw new InvalidArgumentException('WordPress repeats or has an invalid term identity within a reviewed taxonomy.');
            }
            $ids[$taxonomy][$slug] = $id;
            $seen[$taxonomy][$id] = true;
        }

        $drafts = [];
        $notices = [];
        foreach (array_diff_key($this->taxonomies, $observed) as $taxonomy => $_) {
            if (isset($this->allowEmptyTerms[$taxonomy])) {
                $notices[] = ['position' => 0, 'code' => 'wordpress-taxonomy-empty-allowed', 'field' => $taxonomy];
            } else {
                $findings[] = ['position' => 0, 'code' => 'wordpress-taxonomy-definitions-unavailable', 'field' => $taxonomy];
            }
        }
        $parents = [];
        foreach ($selected as $term) {
            ['taxonomy' => $taxonomy, 'id' => $id, 'slug' => $slug, 'title' => $title, 'parent' => $parent] = $term;
            $sourceType = 'wp.term.'.$taxonomy;
            $parentField = $this->taxonomies[$taxonomy];
            $parentId = $term['parent_id'] ?? ($ids[$taxonomy][$parent] ?? null);
            $requiresParent = isset($term['parent_id']) || $parent !== '';
            $links = [];
            if ($requiresParent && ($parentField === null || $parentId === null || ! isset($seen[$taxonomy][$parentId]))) {
                $findings[] = ['position' => 0, 'code' => 'wordpress-taxonomy-parent-unmapped', 'source_id' => $id, 'field' => $taxonomy];
                $parentId = null;
            }
            if ($parentField !== null) {
                $links[$parentField] = $parentId === null ? [] : [(object) self::target($taxonomy, $parentId)];
            }
            if ($parentId !== null) {
                $parents[$taxonomy][$id] = $parentId;
            }
            $drafts[] = [
                'source_type' => $sourceType, 'source_id' => $id, 'entry_type' => $sourceType,
                'title' => $decodeStoredTitles ? html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $title,
                'slug' => $slug, 'links' => (object) $links,
            ];
        }
        foreach ($parents as $taxonomy => $graph) {
            if (self::hasCycle($graph)) {
                $findings[] = ['position' => 0, 'code' => 'wordpress-taxonomy-parent-cycle', 'field' => $taxonomy];
            }
        }

        return [$drafts, $ids, $findings, $notices];
    }

    /**
     * @param  list<Membership>  $memberships
     * @param  array<string, array<string, string>>  $ids
     * @return array{LinkTargets, list<string>, bool}
     */
    public function links(string $postType, array $memberships, array $ids): array
    {
        $fields = $this->memberships[$postType] ?? [];
        $links = array_fill_keys(array_values($fields), []);
        $missing = [];
        $omitted = false;
        foreach ($memberships as ['taxonomy' => $taxonomy, 'slug' => $slug]) {
            $field = $fields[$taxonomy] ?? null;
            if ($field === null) {
                $omitted = true;

                continue;
            }
            $id = $ids[$taxonomy][$slug] ?? null;
            if ($id === null) {
                $missing[$field] = $field;

                continue;
            }
            $links[$field][] = self::target($taxonomy, $id);
        }

        return [$links, array_values($missing), $omitted];
    }

    /** @return array{source_type: string, source_id: string} */
    private static function target(string $taxonomy, string $id): array
    {
        return ['source_type' => 'wp.term.'.$taxonomy, 'source_id' => $id];
    }

    /** @param array<array-key, string> $parents */
    private static function hasCycle(array $parents): bool
    {
        $checked = [];
        foreach (array_keys($parents) as $start) {
            $trail = [];
            for ($at = $start; isset($parents[$at]) && ! isset($checked[$at]); $at = $parents[$at]) {
                if (isset($trail[$at])) {
                    return true;
                }
                $trail[$at] = true;
            }
            $checked += $trail;
        }

        return false;
    }

    /** @phpstan-assert-if-true string $value */
    private static function handle(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $value) === 1;
    }
}
