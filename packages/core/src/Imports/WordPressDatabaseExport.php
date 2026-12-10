<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use InvalidArgumentException;
use PDO;
use Pdo\Mysql;
use PDOException;
use Throwable;

/**
 * @internal
 *
 * @phpstan-import-type Source from WordPressWxrExport
 * @phpstan-import-type SourceRow from WordPressWxrExport
 * @phpstan-import-type Term from WordPressWxrExport
 */
final class WordPressDatabaseExport
{
    /**
     * @param  array<string, array<string, true>>|null  $metadataKeys
     * @return Source
     */
    public function read(
        PDO $source, string $prefix, string $blog, ?WordPressBodyRead $bodies = null,
        bool $taxonomies = false, ?array $metadataKeys = null,
    ): array {
        if ($source->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $source->inTransaction()
            || preg_match('/^[a-zA-Z0-9_]{1,54}$/D', $prefix) !== 1 || $blog === ''
            || ($taxonomies && strlen($prefix.'term_relationships') > 64)) {
            throw new InvalidArgumentException('Use a separate MySQL source connection and a valid WordPress table prefix.');
        }

        try {
            if ($source->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false
                || $source->exec('START TRANSACTION READ ONLY') === false) {
                throw new InvalidArgumentException('Unable to start a read-only WordPress snapshot.');
            }

            $readFailed = false;
            try {
                $tables = ['options', 'posts', 'postmeta'];
                if ($taxonomies) {
                    array_push($tables, 'terms', 'term_taxonomy', 'term_relationships');
                }
                $tables = array_map(static fn (string $table): string => $prefix.$table, $tables);
                $this->lockSourceTables($source, $tables);
                $this->confirmSourceTables($source, $tables);
                $this->confirmBlog($source, $prefix, $blog);
                $rows = $this->rows($source, $prefix, $bodies);
                $terms = $taxonomies ? $this->terms($source, $prefix) : null;
                if ($taxonomies) {
                    $rows = $this->attachMemberships($source, $prefix, $rows);
                }
                [$digest, $rows] = $this->readMetadata($source, $prefix, $blog, $rows, $terms, $metadataKeys);
            } catch (Throwable $failure) {
                $readFailed = true;

                throw $failure;
            } finally {
                try {
                    if ($source->exec('ROLLBACK') === false) {
                        throw new InvalidArgumentException('Unable to close the read-only WordPress snapshot.');
                    }
                } catch (Throwable $failure) {
                    if (! $readFailed) {
                        throw $failure;
                    }
                }
            }
        } catch (PDOException) {
            throw new InvalidArgumentException('The selected offline WordPress database could not be read.');
        }

        return [
            'sha256' => $digest,
            'blog' => $blog,
            'table_prefix' => $prefix,
            'rows' => $rows,
            ...($terms === null ? [] : ['terms' => $terms]),
        ];
    }

    private function confirmBlog(PDO $source, string $prefix, string $blog): void
    {
        $address = $source->query("SELECT option_value FROM `{$prefix}options` WHERE option_name = 'home'");
        if ($address === false || $address->fetchAll(PDO::FETCH_COLUMN) !== [$blog]) {
            throw new InvalidArgumentException('The confirmed blog address does not match the selected WordPress prefix.');
        }

    }

    /**
     * Open every selected table in one statement without reading any rows.
     * The transaction holds their metadata locks through validation and the snapshot reads.
     *
     * @param  list<string>  $tables
     */
    private function lockSourceTables(PDO $source, array $tables): void
    {
        $names = implode(' CROSS JOIN ', array_map(static fn (string $table): string => "`{$table}`", $tables));
        try {
            $opened = $source->query("SELECT 1 FROM {$names} LIMIT 0");
        } catch (PDOException $failure) {
            if (in_array((int) ($failure->errorInfo[1] ?? 0), [1142, 1146], true)) {
                throw new InvalidArgumentException('One or more selected WordPress source tables are missing or unreadable.', previous: $failure);
            }

            throw $failure;
        }
        if ($opened === false || ! $opened->closeCursor()) {
            throw new InvalidArgumentException('Unable to open the selected WordPress source tables.');
        }
    }

    /** @param list<string> $tables */
    private function confirmSourceTables(PDO $source, array $tables): void
    {
        $parameters = implode(', ', array_fill(0, count($tables), '?'));
        $types = $source->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$parameters})");
        if ($types === false || ! $types->execute($tables)) {
            throw new InvalidArgumentException('Unable to inspect the selected WordPress source tables.');
        }
        $engines = $types->fetchAll(PDO::FETCH_COLUMN);
        if (count($engines) !== count($tables)) {
            throw new InvalidArgumentException('One or more selected WordPress source tables are missing or unreadable.');
        }
        if ($engines !== array_fill(0, count($tables), 'InnoDB')) {
            throw new InvalidArgumentException('The selected WordPress source tables must support a consistent InnoDB snapshot.');
        }
    }

    /** @return array<array-key, SourceRow> */
    private function rows(PDO $source, string $prefix, ?WordPressBodyRead $bodies): array
    {
        $columns = $this->optionalPostColumns($source, $prefix.'posts');
        $excerpt = in_array('post_excerpt', $columns, true)
            ? ', CASE WHEN OCTET_LENGTH(post_excerpt) > 0 THEN SHA2(CONVERT(post_excerpt USING utf8mb4), 256) END AS excerpt_sha256'
            : '';
        $comments = in_array('comment_count', $columns, true)
            ? ', CASE WHEN comment_count > 0 THEN CAST(comment_count AS CHAR) END AS comment_count'
            : '';
        $author = in_array('post_author', $columns, true)
            ? ', CASE WHEN post_author > 0 THEN 1 END AS has_author'
            : '';
        $protection = in_array('post_password', $columns, true)
            ? ', CASE WHEN OCTET_LENGTH(post_password) > 0 THEN 1 END AS password_protected'
            : '';
        $posts = $source->query("SELECT CAST(ID AS CHAR) AS id, post_type AS type, post_status AS status,
            CAST(post_parent AS CHAR) AS parent, post_name AS slug, post_title AS title, post_date_gmt AS utc,
            SHA2(CONVERT(post_content USING utf8mb4), 256) AS content_sha256{$excerpt}{$comments}{$author}{$protection}
            FROM `{$prefix}posts` ORDER BY CAST(ID AS CHAR)");
        if ($posts === false) {
            throw new InvalidArgumentException('Unable to read WordPress posts.');
        }

        $rows = [];
        while (($row = $posts->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (! isset($row['excerpt_sha256'])) {
                unset($row['excerpt_sha256']);
            }
            if (! isset($row['comment_count'])) {
                unset($row['comment_count']);
            }
            if (isset($row['has_author'])) {
                $row['has_author'] = true;
            } else {
                unset($row['has_author']);
            }
            if (isset($row['password_protected'])) {
                $row['password_protected'] = true;
            } else {
                unset($row['password_protected']);
            }
            $row['meta'] = [];
            $rows[$row['id']] = $row;
        }

        return $bodies === null ? $rows : $this->readBodies($source, $prefix, $rows, $bodies);
    }

    /** @return list<string> */
    private function optionalPostColumns(PDO $source, string $postsTable): array
    {
        $columns = $source->prepare("SELECT LOWER(COLUMN_NAME) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ('post_excerpt', 'comment_count', 'post_author', 'post_password')");
        if ($columns === false || ! $columns->execute([$postsTable])) {
            throw new InvalidArgumentException('Unable to inspect the selected WordPress post columns.');
        }

        return $columns->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Hash the same complete source JSON in post order while retaining only the reviewed metadata.
     * Preserve the meta ID order within each post, including repeated values.
     *
     * @param  array<array-key, SourceRow>  $rows
     * @param  list<Term>|null  $terms
     * @param  array<string, array<string, true>>|null  $metadataKeys
     * @return array{string, list<SourceRow>}
     */
    private function readMetadata(PDO $source, string $prefix, string $blog, array $rows, ?array $terms, ?array $metadataKeys): array
    {
        $buffering = (bool) $source->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY);
        $metadata = false;
        $readFailed = false;
        try {
            if (! $source->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false)) {
                throw new InvalidArgumentException('Unable to stream the WordPress metadata snapshot.');
            }
            // The source digest has always ordered posts by the selected text ID.
            $metadata = $source->query("SELECT CAST(m.post_id AS CHAR) AS post_id, m.meta_key, m.meta_value
                FROM `{$prefix}postmeta` AS m JOIN `{$prefix}posts` AS p ON p.ID = m.post_id
                ORDER BY CAST(m.post_id AS CHAR), m.meta_id");
            if ($metadata === false) {
                throw new InvalidArgumentException('Unable to read WordPress metadata.');
            }

            $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
            $hash = hash_init('sha256');
            hash_update($hash, '['.json_encode($prefix, $flags).','.json_encode($blog, $flags).',[');
            $separator = '';
            $next = $metadata->fetch(PDO::FETCH_ASSOC);
            foreach ($rows as $id => $row) {
                while ($next !== false && (string) $next['post_id'] === (string) $id) {
                    if (is_string($next['meta_key'])) {
                        $row['meta'][$next['meta_key']][] = $next['meta_value'];
                    }
                    $next = $metadata->fetch(PDO::FETCH_ASSOC);
                }
                hash_update($hash, $separator.json_encode($row, $flags));
                $separator = ',';
                $rows[$id]['meta'] = $metadataKeys === null
                    ? $row['meta']
                    : array_intersect_key($row['meta'], $metadataKeys[$row['type']] ?? []);
            }
            if ($next !== false) {
                throw new InvalidArgumentException('The WordPress metadata did not match the ordered post snapshot.');
            }
            if (! in_array($metadata->errorCode(), [null, '00000'], true)) {
                throw new InvalidArgumentException('Unable to finish reading WordPress metadata.');
            }
            hash_update($hash, ']'.($terms === null ? '' : ','.json_encode($terms, $flags)).']');

            return [hash_final($hash), array_values($rows)];
        } catch (Throwable $failure) {
            $readFailed = true;

            throw $failure;
        } finally {
            try {
                try {
                    if ($metadata !== false && ! $metadata->closeCursor()) {
                        throw new InvalidArgumentException('Unable to close the WordPress metadata cursor.');
                    }
                } finally {
                    if (! $source->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, $buffering)) {
                        throw new InvalidArgumentException('Unable to restore WordPress source buffering.');
                    }
                }
            } catch (Throwable $failure) {
                if (! $readFailed) {
                    throw $failure;
                }
            }
        }
    }

    /** @return list<Term> */
    private function terms(PDO $source, string $prefix): array
    {
        $query = $source->query("SELECT tt.taxonomy, CAST(tt.term_id AS CHAR) AS id,
            t.slug, t.name AS title, CAST(tt.parent AS CHAR) AS parent_id
            FROM `{$prefix}term_taxonomy` AS tt
            LEFT JOIN `{$prefix}terms` AS t ON t.term_id = tt.term_id
            ORDER BY CAST(tt.taxonomy AS BINARY), tt.term_id, tt.term_taxonomy_id");
        if ($query === false) {
            throw new InvalidArgumentException('Unable to read offline WordPress term definitions.');
        }

        $terms = [];
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            $terms[] = [
                'taxonomy' => $row['taxonomy'], 'id' => $row['id'],
                'slug' => $row['slug'] ?? '', 'title' => $row['title'] ?? '', 'parent' => '',
                ...($row['slug'] === null ? ['missing_definition' => true] : []),
                ...($row['parent_id'] === '0' ? [] : ['parent_id' => $row['parent_id']]),
            ];
        }

        return $terms;
    }

    /**
     * @param  array<array-key, SourceRow>  $rows
     * @return array<array-key, SourceRow>
     */
    private function attachMemberships(PDO $source, string $prefix, array $rows): array
    {
        $query = $source->query("SELECT CAST(r.object_id AS CHAR) AS post_id, tt.taxonomy, t.slug
            FROM `{$prefix}posts` AS wp
            JOIN `{$prefix}term_relationships` AS r ON wp.ID = r.object_id
            LEFT JOIN `{$prefix}term_taxonomy` AS tt ON tt.term_taxonomy_id = r.term_taxonomy_id
            LEFT JOIN `{$prefix}terms` AS t ON t.term_id = tt.term_id
            WHERE tt.taxonomy IS NULL OR tt.taxonomy <> 'link_category'
            ORDER BY wp.ID, r.term_order, r.term_taxonomy_id");
        if ($query === false) {
            throw new InvalidArgumentException('Unable to read offline WordPress taxonomy memberships.');
        }

        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            $id = $row['post_id'];
            $rows[$id]['has_taxonomy_links'] = true;
            if ($row['taxonomy'] === null) {
                $rows[$id]['unresolved_taxonomy_membership'] = true;

                continue;
            }
            $rows[$id]['memberships'][] = ['taxonomy' => $row['taxonomy'], 'slug' => $row['slug'] ?? ''];
        }

        return $rows;
    }

    /**
     * The post metadata and bounded batches are read in the same repeatable-read transaction.
     *
     * @param  array<array-key, SourceRow>  $rows
     * @return array<array-key, SourceRow>
     */
    private function readBodies(PDO $source, string $prefix, array $rows, WordPressBodyRead $bodies): array
    {
        $ids = [];
        foreach ($rows as $id => $row) {
            if ($bodies->selects($row['type'], $row['status'])) {
                $ids[] = $id;
            }
        }

        $limit = WordPressBodyRead::MAX_BODY_BYTES;
        foreach (array_chunk($ids, 16) as $batch) {
            $parameters = implode(', ', array_fill(0, count($batch), '?'));
            $posts = $source->prepare("SELECT CAST(ID AS CHAR) AS id, OCTET_LENGTH(post_password) > 0 AS protected,
                CASE WHEN OCTET_LENGTH(post_password) = 0 AND OCTET_LENGTH(CONVERT(post_content USING utf8mb4)) <= {$limit}
                THEN CONVERT(post_content USING utf8mb4) END AS body
                FROM `{$prefix}posts` WHERE ID IN ({$parameters}) ORDER BY ID");
            if ($posts === false || ! $posts->execute($batch)) {
                throw new InvalidArgumentException('Unable to read the selected WordPress bodies.');
            }
            while (($row = $posts->fetch(PDO::FETCH_ASSOC)) !== false) {
                $id = $row['id'];
                $rows[$id] += $bodies->collect($row['body'], (bool) $row['protected']);
            }
        }

        return $rows;
    }
}
