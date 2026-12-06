<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use DomainException;
use Illuminate\Support\Collection;
use Kitsune\Core\Http\Api\EntryFieldContract;
use Kitsune\Core\Media\MediaFormats;
use Kitsune\Core\Models\EntryType;

/** @internal */
final readonly class ImportSchema
{
    /** @param array<int, array<string, mixed>> $types */
    private function __construct(private array $types) {}

    /** @param Collection<int, EntryType> $types */
    public static function digest(Collection $types): string
    {
        return self::capture($types)->fingerprint();
    }

    /** @param Collection<int, EntryType> $types */
    public static function capture(Collection $types): self
    {
        $schema = [];

        foreach ($types->sortBy('id') as $type) {
            $schema[$type->id] = self::describe(self::refresh($type));
        }

        return new self($schema);
    }

    public function fingerprint(): string
    {
        return hash('sha256', "kitsune.import-schema.v1\0".self::encode($this->types));
    }

    public function currentType(EntryType $type): EntryType
    {
        $type = self::refresh($type);
        $expected = $this->types[$type->id] ?? null;
        if ($expected === null || self::encode($expected) !== self::encode(self::describe($type))) {
            throw new DomainException('The destination schema changed. Review a new import preview.');
        }

        return $type;
    }

    private static function refresh(EntryType $type): EntryType
    {
        return $type->fresh(['fields.fieldStorage'])
            ?? throw new DomainException('A destination entry type is no longer available.');
    }

    /** @return array<string, mixed> */
    private static function describe(EntryType $type): array
    {
        $contract = EntryFieldContract::forType($type);
        $fields = [];
        foreach ($contract->definitions() as $handle => $field) {
            $storage = $field->storage;
            $fields[$handle] = [
                'storage_id' => $storage->getKey(),
                'type' => $storage->type,
                'cardinality' => $field->cardinality(),
                'strategy' => $storage->strategy()->value,
                'column' => $storage->promotedColumn(),
                'required' => $field->isRequired(),
                'settings' => $storage->getAttribute('settings'),
            ];
        }

        return [
            'handle' => $type->handle,
            'media' => $type->is_media,
            ...($type->is_media ? ['media_formats' => MediaFormats::namedBy($type->settings, $type->handle)] : []),
            'subject_field_id' => $type->subject_field_id,
            'fields' => $fields,
            'validation_shape' => $contract->schema(write: true),
        ];
    }

    /** @param array<array-key, mixed> $schema */
    private static function encode(array $schema): string
    {
        return json_encode(self::canonical($schema), JSON_THROW_ON_ERROR);
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
