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
use RuntimeException;
use stdClass;

/**
 * Read structured draft metadata into the shared migration preview.
 *
 * @internal
 */
final readonly class StructuredDraftInput
{
    private const COLUMNS = ['source_type', 'source_id', 'entry_type', 'title', 'slug'];

    public function __construct(private ImportJournal $journal) {}

    /**
     * @param  array<string, int>  $destinationTypes
     * @param  list<ImportMediaAsset>  $media
     */
    public function preview(
        string $format,
        string $sourceKey,
        string $bytes,
        array $destinationTypes,
        bool $complete,
        array $media = [],
        ?string $mediaRoot = null,
        bool $mediaIncluded = false,
    ): ImportPlan {
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            throw new InvalidArgumentException('The structured import must use UTF-8.');
        }

        $input = str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes;
        $rows = match ($format) {
            'csv' => $this->csv($input),
            'json' => $this->json($input),
            default => throw new InvalidArgumentException('The structured import format is unavailable.'),
        };

        $drafts = [];
        $objects = $format === 'csv' ? ['values_json' => 'values', 'links_json' => 'links'] : ['values' => 'values', 'links' => 'links'];
        foreach ($rows as $row) {
            if (array_diff(self::COLUMNS, array_keys($row)) !== []
                || array_diff(array_keys($row), [...self::COLUMNS, ...array_keys($objects)]) !== []
                || ! is_string($row['entry_type']) || ! isset($destinationTypes[$row['entry_type']])) {
                $drafts[] = [];

                continue;
            }

            $provided = [];
            foreach ($objects as $column => $name) {
                if (! array_key_exists($column, $row)) {
                    continue;
                }
                $object = $row[$column];
                if (is_string($object) && $format === 'csv') {
                    try {
                        $object = $object === '' ? new stdClass : json_decode($object, depth: 64, flags: JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        $object = null;
                    }
                }
                if (! $object instanceof stdClass) {
                    $drafts[] = [];

                    continue 2;
                }
                if (get_object_vars($object) !== []) {
                    $provided[$name] = $object;
                }
            }

            $drafts[] = [
                'source_type' => $row['source_type'],
                'source_id' => $row['source_id'],
                'entry_type_id' => $destinationTypes[$row['entry_type']],
                'title' => $row['title'],
                'slug' => $row['slug'],
                ...$provided,
            ];
        }

        return $this->journal->preview(
            $sourceKey, $format.':v1', hash('sha256', $bytes), $drafts, $complete, $media, $mediaRoot,
            mediaIncluded: $mediaIncluded,
        );
    }

    /** @return list<array<string, mixed>> */
    private function json(string $bytes): array
    {
        try {
            $records = json_decode($bytes, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The structured import contains invalid JSON.', previous: $failure);
        }

        if (! is_array($records) || ! array_is_list($records)) {
            throw new InvalidArgumentException('The structured JSON import must be a list of objects.');
        }

        return array_map(static fn (mixed $record): array => $record instanceof stdClass ? get_object_vars($record) : [], $records);
    }

    /** @return list<array<string, mixed>> */
    private function csv(string $bytes): array
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Could not open the CSV read buffer.');
        }

        try {
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! rewind($stream)) {
                throw new RuntimeException('Could not load the CSV read buffer.');
            }

            $header = fgetcsv($stream, escape: '');
            $afterHeader = ftell($stream);
            if ($header === false || $afterHeader === false || count($header) !== count(array_unique($header))
                || array_diff(self::COLUMNS, $header) !== [] || array_diff($header, [...self::COLUMNS, 'values_json', 'links_json']) !== []
                || ! self::wellFormedCsvRecord(substr($bytes, 0, $afterHeader))) {
                throw new InvalidArgumentException('The CSV header must contain each supported column once.');
            }

            $rows = [];
            $offset = $afterHeader;
            while (($values = fgetcsv($stream, escape: '')) !== false) {
                $end = ftell($stream);
                if ($end === false) {
                    throw new RuntimeException('Could not locate the next CSV row.');
                }

                $record = substr($bytes, $offset, $end - $offset);
                $rows[] = count($values) === count($header) && self::wellFormedCsvRecord($record)
                    ? array_combine($header, $values) : [];
                $offset = $end;
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    private static function wellFormedCsvRecord(string $record): bool
    {
        // fgetcsv accepts unclosed quotes and bytes after a closing quote.
        // Check the record boundaries independently of PHP's regex limits.
        $end = strlen($record);
        if (str_ends_with($record, "\n")) {
            $end -= str_ends_with($record, "\r\n") ? 2 : 1;
        }

        $offset = 0;
        while ($offset < $end) {
            if ($record[$offset] === '"') {
                $quote = strpos($record, '"', $offset + 1);
                while ($quote !== false && $quote + 1 < $end && $record[$quote + 1] === '"') {
                    $quote = strpos($record, '"', $quote + 2);
                }
                if ($quote === false || $quote >= $end) {
                    return false;
                }

                $offset = $quote + 1;
            } else {
                $offset += strcspn($record, ",\"\r\n", $offset, $end - $offset);
            }

            if ($offset === $end) {
                return true;
            }
            if ($record[$offset] !== ',') {
                return false;
            }
            $offset++;
        }

        return true;
    }
}
