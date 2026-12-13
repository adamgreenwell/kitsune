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

/** @internal */
final readonly class WordPressRowExclusions
{
    /** @param  array<array-key, array{type: string, status: string, content_sha256: string}>  $rows */
    private function __construct(
        public string $digest,
        public array $rows,
        private string $sourceKey,
        private string $blog,
        private string $prefix,
    ) {}

    public static function read(string $bytes, string $sourceKey, string $blog, string $prefix): self
    {
        $exclusions = self::forSource($bytes, $sourceKey);
        $exclusions->confirmSource($sourceKey, $blog, $prefix);

        return $exclusions;
    }

    /** Parse the reviewed inventory before resolving the selected source connection. */
    public static function forSource(string $bytes, string $sourceKey): self
    {
        try {
            $inventory = ImportJson::decode($bytes, depth: 8);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The WordPress row exclusions need valid JSON with unique keys.', previous: $failure);
        }
        if (! $inventory instanceof stdClass || ($inventory->format ?? null) !== 1
            || ! is_array($inventory->rows ?? null) || $inventory->rows === []
            || ! is_string($inventory->source_key ?? null) || ! is_string($inventory->source_blog ?? null)
            || ! is_string($inventory->table_prefix ?? null)
            || array_diff(array_keys(get_object_vars($inventory)), ['format', 'source_key', 'source_blog', 'table_prefix', 'rows']) !== []) {
            throw new InvalidArgumentException('Provide a format 1 WordPress row exclusion inventory.');
        }
        if ($inventory->source_key !== $sourceKey) {
            throw new InvalidArgumentException('The WordPress row exclusions must identify the selected source, blog and table prefix.');
        }

        $rows = [];
        foreach ($inventory->rows as $row) {
            if (! $row instanceof stdClass
                || array_diff(array_keys(get_object_vars($row)), ['source_id', 'post_type', 'post_status', 'content_sha256']) !== []
                || ! is_string($row->source_id ?? null) || preg_match('/\A[1-9][0-9]{0,19}\z/', $row->source_id) !== 1
                || ! is_string($row->post_type ?? null) || ! is_string($row->post_status ?? null)
                || ! is_string($row->content_sha256 ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $row->content_sha256) !== 1
                || isset($rows[$row->source_id])) {
                throw new InvalidArgumentException('Each WordPress row exclusion needs a distinct source ID, exact post type, status and SHA-256.');
            }
            $rows[$row->source_id] = [
                'type' => $row->post_type, 'status' => $row->post_status, 'content_sha256' => $row->content_sha256,
            ];
        }

        return new self(hash('sha256', $bytes), $rows, $inventory->source_key, $inventory->source_blog, $inventory->table_prefix);
    }

    public function confirmSource(string $sourceKey, string $blog, ?string $prefix): void
    {
        if ($this->sourceKey !== $sourceKey || $this->blog !== $blog || $this->prefix !== $prefix) {
            throw new InvalidArgumentException('The WordPress row exclusions must identify the selected source, blog and table prefix.');
        }
    }
}
