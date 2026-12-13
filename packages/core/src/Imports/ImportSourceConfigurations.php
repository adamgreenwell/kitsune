<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Kitsune\Core\Audit\Auditor;
use Kitsune\Core\Credentials\Secret;
use Kitsune\Core\Models\AuditLog;
use Kitsune\Core\Models\ImportSource;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use stdClass;

/**
 * The sole import configuration reader and writer. The private table has no materializable model or encrypted cast.
 *
 * @internal
 *
 * @phpstan-import-type Source from WordPressWxrExport
 */
final readonly class ImportSourceConfigurations
{
    public function __construct(
        private Context $context,
        private ImportSourceCipher $importSourceCipher,
        private Auditor $auditor,
    ) {}

    /**
     * @param  array<string, array<string, true>>  $metadataKeys
     * @return Source
     */
    public function preview(
        ImportSourceOperator $operator, string $sourceKey, WordPressDatabaseExport $reader, ?WordPressBodyRead $bodies,
        bool $taxonomies, array $metadataKeys, ?WordPressRowExclusions $exclusions,
    ): array {
        $site = $this->admit($operator, 'preview', $sourceKey);
        $source = $this->source($site, $sourceKey) ?? throw new ImportSourceRefused('This offline import source is not configured.');
        $row = $this->readable($source);
        $endpoint = OfflineWordPressSource::admitted($row->profile);
        if (! hash_equals($row->endpoint_hash, $endpoint->fingerprint)) {
            throw new ImportSourceRefused('The saved offline WordPress endpoint no longer matches its admitted profile.');
        }
        $endpoint->assertAvailable();
        $operator->assertScope($this->context);
        $configuration = $this->importSourceCipher->open($this->binding($source, $row), $row->ciphertext, $row->key_id);
        $operator->assertScope($this->context);

        return $endpoint->snapshot($configuration, $sourceKey, $reader, $bodies, $taxonomies, $metadataKeys, $exclusions);
    }

    public function set(ImportSourceOperator $operator, string $sourceKey, string $profile, Secret $configuration): void
    {
        $site = $this->admit($operator, 'set', $sourceKey);
        $endpoint = OfflineWordPressSource::admitted($profile);
        $attributes = [
            'profile' => $endpoint->profile,
            'endpoint_hash' => $endpoint->fingerprint,
            'identity_hash' => $endpoint->identity($configuration),
        ];

        DB::transaction(function () use ($site, $sourceKey, $attributes, $configuration, $operator): void {
            $source = $this->lockedSource($site, $sourceKey, create: true);
            $query = $this->query($source);
            $existing = (clone $query)->lockForUpdate()->first();
            if ($existing !== null && ((string) $existing->profile !== $attributes['profile']
                || (string) $existing->endpoint_hash !== $attributes['endpoint_hash']
                || (string) $existing->identity_hash !== $attributes['identity_hash'])) {
                throw new ImportSourceRefused('The selected source already has a different offline endpoint or reviewed identity.');
            }
            $operator->assertScope($this->context);
            $sealed = $this->importSourceCipher->seal($this->binding($source, (object) $attributes), $configuration);
            $write = $attributes + $sealed + ['changed_at' => now()];
            $saved = $existing === null ? $query->insert($this->key($source) + $write) : $query->update($write) === 1;
            if (! $saved) {
                throw new ImportSourceRefused('The import source configuration change could not be saved.');
            }
            $this->audit($operator, $source, 'import_source.configured');
        });
    }

    public function remove(ImportSourceOperator $operator, string $sourceKey): bool
    {
        $site = $this->admit($operator, 'remove', $sourceKey);

        return DB::transaction(function () use ($operator, $site, $sourceKey): bool {
            $source = $this->lockedSource($site, $sourceKey);
            $operator->assertScope($this->context);
            $changed = $this->query($source)->whereNotNull('ciphertext')
                ->update(['ciphertext' => null, 'key_id' => null, 'changed_at' => now()]);
            if ($changed === 1) {
                $this->audit($operator, $source, 'import_source.configuration_removed');
            }

            return $changed === 1;
        });
    }

    public function reencrypt(ImportSourceOperator $operator, string $sourceKey): bool
    {
        $site = $this->admit($operator, 'reencrypt', $sourceKey);

        return DB::transaction(function () use ($operator, $site, $sourceKey): bool {
            $source = $this->lockedSource($site, $sourceKey);
            $row = $this->readable($source, lock: true);
            if ($row->key_id === $this->importSourceCipher->keyIds()['current']) {
                return false;
            }
            $operator->assertScope($this->context);
            $binding = $this->binding($source, $row);
            $sealed = $this->importSourceCipher->seal($binding, $this->importSourceCipher->open($binding, $row->ciphertext, $row->key_id));
            if ($this->query($source)->update($sealed) !== 1) {
                throw new ImportSourceRefused('The import source configuration change could not be saved.');
            }
            $this->audit($operator, $source, 'import_source.configuration_reencrypted');

            return true;
        });
    }

    /** @return array{current: int, previous: int, unavailable: int} */
    public function status(ImportSourceOperator $operator): array
    {
        $operator->consume($this->context, 'status', null);
        $keys = $this->importSourceCipher->keyIds();
        $counts = ['current' => 0, 'previous' => 0, 'unavailable' => 0];
        foreach (DB::table('import_source_configurations')->useWritePdo()
            ->whereNotNull('ciphertext')->selectRaw('key_id, count(*) as total')->groupBy('key_id')->get() as $row) {
            $bucket = match (true) {
                $row->key_id !== null && $row->key_id === $keys['current'] => 'current',
                in_array($row->key_id, $keys['previous'], true) => 'previous',
                default => 'unavailable',
            };
            $counts[$bucket] += (int) $row->total;
        }

        return $counts;
    }

    private function admit(ImportSourceOperator $operator, string $action, string $sourceKey): Site
    {
        $operator->consume($this->context, $action, $sourceKey);
        $orgId = $this->context->orgId();
        $orgs = in_array($action, ['remove', 'reencrypt'], true) ? Org::withTrashed() : Org::query();
        $site = $orgs->useWritePdo()->whereKey($orgId)->exists()
            ? Site::query()->useWritePdo()->where('org_id', $orgId)->find($this->context->siteId())
            : null;

        return $site ?? throw new ImportSourceRefused('The selected import destination is unavailable.');
    }

    private function source(Site $site, string $sourceKey): ?ImportSource
    {
        return ImportSource::query()->useWritePdo()->where('site_id', $site->id)->where('org_id', $site->org_id)
            ->where('source_key', $sourceKey)->first();
    }

    private function lockedSource(Site $site, string $sourceKey, bool $create = false): ImportSource
    {
        $existing = $this->source($site, $sourceKey);
        if ($existing === null && $create) {
            $existing = ImportSource::query()->useWritePdo()->firstOrCreate([
                'site_id' => $site->id, 'org_id' => $site->org_id, 'source_key' => $sourceKey,
            ]);
        }
        $source = $existing === null ? null
            : ImportSource::query()->useWritePdo()->where('site_id', $site->id)->where('org_id', $site->org_id)
                ->lockForUpdate()->find($existing->getKey());

        return $source ?? throw new ImportSourceRefused('This offline import source is not configured.');
    }

    private function readable(ImportSource $source, bool $lock = false): stdClass
    {
        $query = $this->query($source);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null || ! is_string($row->ciphertext) || ! is_string($row->key_id)) {
            throw new ImportSourceRefused('This offline import source is not configured.');
        }

        return $row;
    }

    private function binding(ImportSource $source, stdClass $row): string
    {
        return json_encode([
            'kitsune-import-source-configuration/v1',
            $this->key($source),
            $source->source_key,
            $row->profile,
            $row->endpoint_hash,
            $row->identity_hash,
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array{site_id: int, org_id: int, import_source_id: int, adapter: string} */
    private function key(ImportSource $source): array
    {
        return [
            'site_id' => (int) $source->site_id,
            'org_id' => (int) $source->org_id,
            'import_source_id' => (int) $source->getKey(),
            'adapter' => OfflineWordPressSource::ADAPTER,
        ];
    }

    private function query(ImportSource $source): Builder
    {
        return DB::table('import_source_configurations')->useWritePdo()->where($this->key($source));
    }

    private function audit(ImportSourceOperator $operator, ImportSource $source, string $action): void
    {
        $operator->assertScope($this->context);
        $audit = $this->auditor->recordOrFail($action, $source);
        $operator->assertScope($this->context);
        if (! AuditLog::query()->useWritePdo()->whereKey($audit->getKey())->where([
            'org_id' => (int) $source->org_id,
            'site_id' => (int) $source->site_id,
            'action' => $action,
            'target_type' => $source->getMorphClass(),
            'target_id' => (string) $source->getKey(),
            'actor_id' => null,
            'actor_type' => null,
        ])->exists()) {
            throw new ImportSourceRefused('The import source configuration change could not be audited.');
        }
    }
}
