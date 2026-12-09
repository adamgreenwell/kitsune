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
 * Read-only source observations carried with the draft approval.
 *
 * @internal
 *
 * @phpstan-type Option array{value: string, label: string}
 * @phpstan-type FieldProposal array{handle: string, kind: string, cardinality: int, options?: list<Option>, required?: bool, source_location?: string}
 * @phpstan-type TypeProposal array{source_type: string, fields: list<FieldProposal>}
 * @phpstan-type FormerAddress array{source_type: string, source_id: string, url: string}
 */
final readonly class SourceReview
{
    /**
     * @param  array<array-key, TypeProposal>|null  $schema
     * @param  array<array-key, FormerAddress>|null  $formerAddresses
     */
    public function __construct(
        public ?array $schema = null,
        public ?array $formerAddresses = null,
        public ?string $schemaLimitation = null,
        public ?string $addressLimitation = null,
    ) {
        if (($schema === null && $formerAddresses === null)
            || ($schemaLimitation !== null && ($schema === null || ! ImportPlan::validKey($schemaLimitation)))
            || ($addressLimitation !== null && ($formerAddresses === null || ! ImportPlan::validKey($addressLimitation)))) {
            throw new InvalidArgumentException('The import source review has an invalid coverage declaration.');
        }
        self::validateSchema($schema ?? []);
        self::validateAddresses($formerAddresses ?? []);
    }

    /** @return list<'schema'|'former_addresses'> */
    public function coverage(): array
    {
        return [
            ...($this->schema !== null && $this->schemaLimitation === null ? ['schema'] : []),
            ...($this->formerAddresses !== null && $this->addressLimitation === null ? ['former_addresses'] : []),
        ];
    }

    /** @return array<string, array{state: string, records: array<array-key, TypeProposal|FormerAddress>, finding?: string}> */
    public function envelope(): array
    {
        $sections = [];
        foreach (['schema' => [$this->schema, $this->schemaLimitation], 'former_addresses' => [$this->formerAddresses, $this->addressLimitation]] as $section => [$records, $limitation]) {
            if ($records !== null) {
                $sections[$section] = $limitation === null ? ['state' => 'reviewed', 'records' => $records]
                    : ['state' => 'incomplete', 'records' => $records, 'finding' => $limitation];
            }
        }

        return $sections;
    }

    public static function restore(mixed $input): self
    {
        if (! $input instanceof stdClass) {
            throw new InvalidArgumentException('The import source review must be an object.');
        }

        try {
            $data = json_decode(json_encode($input, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The import source review could not be decoded.', previous: $failure);
        }

        $review = new self(
            self::records($data, 'schema'), self::records($data, 'former_addresses'),
            self::limitation($data, 'schema'), self::limitation($data, 'former_addresses'),
        );
        if ($review->envelope() !== $data
            || json_encode($review->envelope(), JSON_THROW_ON_ERROR) !== json_encode($input, JSON_THROW_ON_ERROR)) {
            throw new InvalidArgumentException('The import source review is outside its canonical format.');
        }

        return $review;
    }

    /** @param array<array-key, mixed> $schema */
    private static function validateSchema(array $schema): void
    {
        $types = [];
        if (! array_is_list($schema)) {
            throw new InvalidArgumentException('The import schema proposals must be a list.');
        }
        foreach ($schema as $type) {
            if (! is_array($type) || array_keys($type) !== ['source_type', 'fields']
                || ImportPlan::diagnosticField($type['source_type']) === null || isset($types[$type['source_type']])
                || ! is_array($type['fields']) || ! array_is_list($type['fields'])) {
                throw new InvalidArgumentException('The import source review contains an invalid or repeated type proposal.');
            }
            $types[$type['source_type']] = true;
            $handles = [];
            foreach ($type['fields'] as $field) {
                self::validateField($field);
                if (isset($handles[$field['handle']])) {
                    throw new InvalidArgumentException('The import source review repeats a field proposal.');
                }
                $handles[$field['handle']] = true;
            }
        }
    }

    /** @phpstan-assert FieldProposal $field */
    private static function validateField(mixed $field): void
    {
        $required = ['handle', 'kind', 'cardinality'];
        $keys = is_array($field) ? [
            ...$required, ...(array_key_exists('options', $field) ? ['options'] : []),
            ...(array_key_exists('required', $field) ? ['required'] : []),
            ...(array_key_exists('source_location', $field) ? ['source_location'] : []),
        ] : $required;
        if (! is_array($field) || array_keys($field) !== $keys || ImportPlan::diagnosticField($field['handle']) === null
            || ImportPlan::diagnosticField($field['kind']) === null || ! is_int($field['cardinality'])
            || ($field['cardinality'] !== -1 && $field['cardinality'] < 1)
            || (array_key_exists('required', $field) && ! is_bool($field['required']))
            || (array_key_exists('source_location', $field) && ! self::text($field['source_location']))) {
            throw new InvalidArgumentException('The import source review contains an invalid field proposal.');
        }

        $options = array_key_exists('options', $field) ? $field['options'] : [];
        if (! is_array($options) || ! array_is_list($options)) {
            throw new InvalidArgumentException('The import field proposal options must be a list.');
        }
        $values = [];
        foreach ($options as $option) {
            if (! is_array($option) || array_keys($option) !== ['value', 'label'] || ! self::text($option['value'])
                || ! self::text($option['label']) || isset($values[$option['value']])) {
                throw new InvalidArgumentException('The import source review contains an invalid or repeated field option.');
            }
            $values[$option['value']] = true;
        }
    }

    /** @param array<array-key, mixed> $addresses */
    private static function validateAddresses(array $addresses): void
    {
        $seen = [];
        if (! array_is_list($addresses)) {
            throw new InvalidArgumentException('The import former addresses must be a list.');
        }
        foreach ($addresses as $row) {
            if (! is_array($row) || array_keys($row) !== ['source_type', 'source_id', 'url']
                || ImportPlan::diagnosticField($row['source_type']) === null || ! is_string($row['source_id'])
                || $row['source_id'] === '' || strlen($row['source_id']) > 4096 || ! self::validAddress($row['url'])) {
                throw new InvalidArgumentException('The import source review contains an invalid former address.');
            }
            $identity = DraftRelations::identity($row['source_type'], $row['source_id']);
            if (isset($seen[$identity][$row['url']])) {
                throw new InvalidArgumentException('The import source review repeats an observed former address.');
            }
            $seen[$identity][$row['url']] = true;
        }
    }

    public static function validAddress(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) > 4096 || filter_var($value, FILTER_VALIDATE_URL) === false
            || preg_match('/[\x00-\x20\\\\]/', $value) === 1) {
            return false;
        }
        $parts = parse_url($value);

        return $parts !== false && isset($parts['host']) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment']);
    }

    /** @phpstan-assert-if-true string $value */
    private static function text(mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 1024 && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[\x00-\x1f\x7f]/', $value) === 0;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<mixed>|null
     */
    private static function records(array $data, string $key): ?array
    {
        if (! array_key_exists($key, $data)) {
            return null;
        }
        $section = $data[$key];
        if (! is_array($section) || ! is_array($section['records'] ?? null) || ! array_is_list($section['records'])) {
            throw new InvalidArgumentException('The import source review section must contain a record list.');
        }

        return $section['records'];
    }

    /** @param array<string, mixed> $data */
    private static function limitation(array $data, string $key): ?string
    {
        return is_string($data[$key]['finding'] ?? null) ? $data[$key]['finding'] : null;
    }
}
