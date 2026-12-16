<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Kitsune\Core\Fields\FieldConfig;
use Kitsune\Core\Fields\FieldTypeRegistry;
use Kitsune\Core\Http\Api\EntryFieldContract;
use Kitsune\Core\Models\EntryType;
use stdClass;

/**
 * Compare source field proposals against the destination that the operator selected.
 *
 * @internal
 *
 * @phpstan-import-type FieldProposal from SourceReview
 *
 * @phpstan-type FieldComparison array{handle: string, findings: list<string>}
 * @phpstan-type TypeComparison array{source_type: string, destination_type: ?string, findings: list<string>, fields: list<FieldComparison>}
 */
final readonly class ImportSchemaReview
{
    private const TYPE_FINDINGS = ['destination-type-unmapped', 'destination-type-unavailable'];

    private const FIELD_FINDINGS = ['unsupported-source-field-kind', 'destination-field-missing',
        'destination-field-kind-differs', 'destination-field-media-target-unavailable', 'destination-field-cardinality-differs',
        'destination-field-requiredness-differs', 'destination-field-options-missing'];

    /** @param list<TypeComparison> $types */
    private function __construct(public array $types) {}

    /**
     * @param  array<string, int>  $destinationTypes
     * @param  Collection<int, EntryType>  $availableTypes
     */
    public static function compare(SourceReview $source, array $destinationTypes, Collection $availableTypes): ?self
    {
        if ($source->schema === null || $source->schema === []) {
            return null;
        }

        $mediaHandles = [];
        foreach ($availableTypes as $available) {
            if ($available->is_media) {
                $mediaHandles[$available->handle] = true;
            }
        }

        $types = [];
        $registry = app(FieldTypeRegistry::class);
        foreach ($source->schema as $proposal) {
            $sourceType = $proposal['source_type'];
            $typeId = $destinationTypes[$sourceType] ?? null;
            $type = $typeId !== null && $availableTypes->has($typeId)
                ? EntryType::query()->availableToCurrentOrg()->useWritePdo()->with('fields.fieldStorage')->find($typeId)
                : null;
            $findings = [];
            $fields = [];
            if ($type === null) {
                $findings[] = $typeId === null ? 'destination-type-unmapped' : 'destination-type-unavailable';
            } else {
                $destinationFields = EntryFieldContract::forType($type)->definitions();
                foreach ($proposal['fields'] as $field) {
                    $fields[] = ['handle' => $field['handle'],
                        'findings' => self::compareField($field, $destinationFields[$field['handle']] ?? null, $registry, $mediaHandles)];
                }
            }
            $types[] = ['source_type' => $sourceType, 'destination_type' => $type?->handle, 'findings' => $findings, 'fields' => $fields];
        }

        return new self($types);
    }

    /**
     * @param  FieldProposal  $proposal
     * @param  array<string, true>  $mediaHandles
     * @return list<string>
     */
    private static function compareField(array $proposal, ?FieldConfig $destination, FieldTypeRegistry $registry, array $mediaHandles): array
    {
        $kind = $proposal['kind'] === 'media-reference' ? 'relation' : $proposal['kind'];
        $knownKind = $registry->has($kind);
        $findings = $knownKind ? [] : ['unsupported-source-field-kind'];
        if ($destination === null) {
            return [...$findings, 'destination-field-missing'];
        }
        if ($knownKind && $kind !== $destination->storage->type) {
            $findings[] = 'destination-field-kind-differs';
        } elseif ($proposal['kind'] === 'media-reference' && $destination->storage->type === 'relation') {
            // Even an optional image with no row values needs a reachable media type.
            $allowed = (array) $destination->setting('targetTypes', []);
            $acceptsMedia = $allowed === []
                ? $mediaHandles !== []
                : array_any($allowed, static fn (mixed $handle): bool => is_string($handle) && isset($mediaHandles[$handle]));
            if (! $acceptsMedia) {
                $findings[] = 'destination-field-media-target-unavailable';
            }
        }
        if ($proposal['cardinality'] !== $destination->cardinality()) {
            $findings[] = 'destination-field-cardinality-differs';
        }
        if (array_key_exists('required', $proposal) && $proposal['required'] !== $destination->isRequired()) {
            $findings[] = 'destination-field-requiredness-differs';
        }
        if (isset($proposal['options'])) {
            $configured = $destination->setting('options', []);
            $options = is_array($configured) ? array_map(strval(...), array_keys($configured)) : [];
            if (array_diff(array_column($proposal['options'], 'value'), $options) !== []) {
                $findings[] = 'destination-field-options-missing';
            }
        }

        return $findings;
    }

    public static function restore(mixed $data, ?SourceReview $source): self
    {
        $schema = $source->schema ?? [];
        if (! is_array($data) || ! array_is_list($data) || $data === [] || count($schema) !== count($data)) {
            throw new InvalidArgumentException('The import report schema comparison does not match its source proposals.');
        }

        $types = [];
        foreach ($data as $index => $item) {
            $proposal = $schema[$index];
            if (! $item instanceof stdClass || array_keys(get_object_vars($item)) !== ['source_type', 'destination_type', 'findings', 'fields']
                || $item->source_type !== $proposal['source_type'] || ! is_array($item->fields) || ! array_is_list($item->fields)
                || ($item->destination_type === null && ($item->fields !== [] || ! in_array($item->findings, [[self::TYPE_FINDINGS[0]], [self::TYPE_FINDINGS[1]]], true)))
                || ($item->destination_type !== null && (ImportPlan::diagnosticField($item->destination_type) === null
                    || $item->findings !== [] || count($item->fields) !== count($proposal['fields'])))) {
                throw new InvalidArgumentException('The import report contains an invalid type comparison.');
            }
            $fields = [];
            foreach ($item->fields as $position => $field) {
                if (! $field instanceof stdClass || array_keys(get_object_vars($field)) !== ['handle', 'findings']
                    || $field->handle !== $proposal['fields'][$position]['handle'] || ! is_array($field->findings)
                    || array_filter($field->findings, is_string(...)) !== $field->findings
                    || array_values(array_intersect(self::FIELD_FINDINGS, $field->findings)) !== $field->findings
                    || (in_array('destination-field-media-target-unavailable', $field->findings, true)
                        && $proposal['fields'][$position]['kind'] !== 'media-reference')) {
                    throw new InvalidArgumentException('The import report contains an invalid field comparison.');
                }
                $fields[] = ['handle' => $field->handle, 'findings' => $field->findings];
            }
            $types[] = ['source_type' => $item->source_type, 'destination_type' => $item->destination_type, 'findings' => $item->findings, 'fields' => $fields];
        }

        return new self($types);
    }
}
