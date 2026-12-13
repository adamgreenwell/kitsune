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
 * @internal
 *
 * @phpstan-type ReviewedBody array{source_type: string, body_sha256: string, html: string}
 */
final readonly class WordPressReviewedBodies
{
    public const MAX_FILE_BYTES = 2 * WordPressBodyRead::MAX_TOTAL_BYTES;

    /** @param array<array-key, ReviewedBody> $rows */
    private function __construct(public string $digest, public array $rows, private string $sourceKey, private string $blog) {}

    public static function read(#[\SensitiveParameter] string $bytes, string $sourceKey): self
    {
        try {
            $value = ImportJson::decode($bytes, depth: 8);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The reviewed WordPress bodies need valid JSON with unique keys.', previous: $failure);
        }
        if (! $value instanceof stdClass || ($value->format ?? null) !== 1
            || ($value->source_key ?? null) !== $sourceKey || ! is_string($value->source_blog ?? null)
            || ! is_array($value->rows ?? null) || $value->rows === []
            || array_diff(array_keys(get_object_vars($value)), ['format', 'source_key', 'source_blog', 'rows']) !== []) {
            throw new InvalidArgumentException('Provide a format 1 body review for the selected WordPress source.');
        }

        $rows = [];
        $remaining = WordPressBodyRead::MAX_TOTAL_BYTES;
        foreach ($value->rows as $row) {
            if (! $row instanceof stdClass
                || array_diff(array_keys(get_object_vars($row)), ['source_id', 'source_type', 'body_sha256', 'html']) !== []
                || ! is_string($row->source_id ?? null)
                || preg_match('/^[1-9][0-9]{0,63}$/D', $row->source_id) !== 1 || isset($rows[$row->source_id])
                || ! is_string($row->source_type ?? null) || ! ImportPlan::validKey($row->source_type)
                || ! is_string($row->body_sha256 ?? null) || preg_match('/^[0-9a-f]{64}$/D', $row->body_sha256) !== 1
                || ! is_string($row->html ?? null) || str_contains($row->html, "\0")
                || strlen($row->html) > WordPressBodyRead::MAX_BODY_BYTES || strlen($row->html) > $remaining) {
                throw new InvalidArgumentException('Each reviewed WordPress body needs a distinct source identity, original digest and bounded HTML.');
            }
            $remaining -= strlen($row->html);
            $rows[$row->source_id] = ['source_type' => $row->source_type, 'body_sha256' => $row->body_sha256, 'html' => $row->html];
        }

        return new self(hash('sha256', $bytes), $rows, $sourceKey, $value->source_blog);
    }

    public function confirmSource(string $sourceKey, string $blog): void
    {
        if ($this->sourceKey !== $sourceKey || $this->blog !== $blog) {
            throw new InvalidArgumentException('The reviewed WordPress bodies must identify the selected source and blog.');
        }
    }
}
