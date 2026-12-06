<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Kitsune\Core\Console\ImportDraftsCommand;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Http\Middleware\SetSiteLocale;
use Kitsune\Core\Imports\ImportJournal;
use Kitsune\Core\Imports\ImportMediaAsset;
use Kitsune\Core\Imports\ImportPlan;
use Kitsune\Core\Imports\ImportRedirectPlan;
use Kitsune\Core\Imports\ImportSchema;
use Kitsune\Core\Imports\StructuredDraftInput;
use Kitsune\Core\Imports\WordPressDatabaseExport;
use Kitsune\Core\Imports\WordPressRowExclusions;
use Kitsune\Core\Imports\WordPressSourceInput;
use Kitsune\Core\Media\MediaDelivery;
use Kitsune\Core\Media\MediaDisks;
use Kitsune\Core\Models\AuditLog;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Field;
use Kitsune\Core\Models\FieldStorage;
use Kitsune\Core\Models\ImportActionReceipt;
use Kitsune\Core\Models\ImportExecution;
use Kitsune\Core\Models\ImportMapping;
use Kitsune\Core\Models\ImportSource;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Models\SiteEntryRedirect;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Themes\PublicThemePage;
use Kitsune\Core\Themes\ThemeRegistry;
use Pdo\Mysql;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $this->context = app(Context::class);
    $this->journal = app(ImportJournal::class);
    $home = Org::create(['name' => 'Home', 'slug' => 'home']);
    $other = Org::create(['name' => 'Other', 'slug' => 'other']);

    foreach (['home' => $home, 'sibling' => $home, 'foreign' => $other] as $name => $org) {
        $this->context->setOrg($org);
        $this->{$name} = Site::create([
            'handle' => $name,
            'slug' => $name,
            'name' => ucfirst($name),
            'locale' => 'en',
        ]);
    }

    $this->context->setSite($this->home);
    $this->type = EntryType::create(['handle' => 'catalogue', 'name' => 'Catalogue', 'plural_name' => 'Catalogues']);
});

afterEach(fn () => app(Context::class)->forget());

function journalFixtureDraft(EntryType $type, string $slug = 'first', string $sourceType = 'article', string $sourceId = '42'): array
{
    return ['source_type' => $sourceType, 'source_id' => $sourceId, 'entry_type_id' => $type->id, 'title' => ucfirst($slug), 'slug' => $slug];
}

it('requires an approved placement for references in imported values', function (): void {
    $draft = journalFixtureDraft($this->type) + ['expected_revision_id' => null];
    $reference = '<p><img DATA-KITSUNE-MEDIA="12" alt="Existing media"></p>';

    foreach ([$reference, [(object) ['value' => $reference]]] as $value) {
        expect(fn () => ImportPlan::draft((object) ($draft + ['values' => (object) ['body' => $value]])))
            ->toThrow(InvalidArgumentException::class, 'Inline media references need an approved placement.');
    }

    expect(ImportPlan::draft((object) ($draft + ['values' => (object) ['body' => 'The data-kitsune-media attribute.']])))
        ->toHaveKey('values');
});

it('includes adapter diagnostics in the approved bytes and refuses source blockers', function (): void {
    $draft = journalFixtureDraft($this->type);
    $snapshot = hash('sha256', 'source');
    $notices = [['position' => 0, 'code' => 'export-omissions-not-recoverable']];
    $blockers = [['position' => 1, 'code' => 'required-source-field-unavailable']];
    $previous = $this->journal->preview('catalogue', 'adapter', $snapshot, [$draft], true);
    $reported = $this->journal->preview('catalogue', 'adapter', $snapshot, [$draft], true,
        sourceDiagnostics: ['blockers' => [], 'notices' => $notices]);
    $blocked = $this->journal->preview('catalogue', 'adapter', $snapshot, [$draft], true,
        sourceDiagnostics: ['blockers' => $blockers, 'notices' => $notices]);

    expect(ImportPlan::restore($previous->report())->sourceNotices)->toBe([])
        ->and(ImportPlan::restore($reported->report())->sourceNotices)->toBe($notices)
        ->and($reported->complete)->toBeTrue()
        ->and($reported->digest())->not->toBe($previous->digest())
        ->and($blocked->complete)->toBeFalse()
        ->and($blocked->findings)->toBe($blockers)
        ->and(fn () => $this->journal->apply($reported->report(), $previous->digest()))->toThrow(DomainException::class)
        ->and(fn () => $this->journal->apply($blocked->report(), $blocked->digest()))->toThrow(DomainException::class)
        ->and(Entry::query()->count())->toBe(0)
        ->and(ImportSource::query()->count())->toBe(0);
    expect($this->journal->apply($reported->report(), $reported->digest()))->toHaveCount(1);
});

it('keeps a source identity across approved plans and reuses the exact execution on retry', function (): void {
    $draft = journalFixtureDraft($this->type);
    $first = $this->journal->preview('demo:catalogue', 'csv', hash('sha256', 'first'), [$draft], true);
    $ids = $this->journal->apply($first->report(), $first->digest());

    $fresh = new ImportJournal($this->context);
    $second = $fresh->preview('demo:catalogue', 'json', hash('sha256', 'second'), [$draft], true);
    expect($fresh->apply($second->report(), $second->digest()))->toBe($ids)
        ->and($fresh->apply($first->report(), $first->digest()))->toBe($ids)
        ->and(ImportSource::count())->toBe(1)
        ->and(ImportExecution::count())->toBe(2);
});

it('allows independent imports across Sites and conceals the original scope', function (string $otherSite): void {
    $report = $this->journal->preview('catalogue', 'json', hash('sha256', 'same'), [], true);
    $this->journal->apply($report->report(), $report->digest());
    $source = ImportSource::firstOrFail();
    $execution = ImportExecution::firstOrFail();
    $this->context->setSite($this->{$otherSite});

    expect(ImportSource::find($source->getKey()))->toBeNull()
        ->and(ImportExecution::find($execution->getKey()))->toBeNull()
        ->and(fn () => $this->journal->apply($report->report(), $report->digest()))->toThrow(DomainException::class);

    $ownReport = $this->journal->preview('catalogue', 'json', hash('sha256', 'same'), [], true);
    $this->journal->apply($ownReport->report(), $ownReport->digest());
    expect(ImportSource::firstOrFail()->is($source))->toBeFalse()
        ->and(ImportExecution::firstOrFail()->is($execution))->toBeFalse();

    expect(fn () => DB::transaction(fn () => DB::table('import_executions')->insert([
        'org_id' => $this->context->orgId(),
        'site_id' => $this->context->siteId(),
        'import_source_id' => $source->getKey(),
        'plan_digest' => $report->digest(),
    ])))->toThrow(QueryException::class)
        ->and(ImportExecution::count())->toBe(1);
})->with(['sibling', 'foreign']);

it('requires a destination context and portable canonical identifiers', function (): void {
    $digest = hash('sha256', 'fixture');
    $plan = $this->journal->preview('valid-key', 'csv', $digest, [], true);
    expect(fn () => $this->journal->preview('UPPERCASE', 'csv', $digest, [], true))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->journal->apply($plan->report(), 'short'))->toThrow(DomainException::class);

    $org = $this->context->org();
    $this->context->setSite(null)->setOrg($org);

    expect(fn () => $this->journal->preview('valid-key', 'csv', $digest, [], true))->toThrow(LogicException::class)
        ->and(fn () => $this->journal->apply($plan->report(), $plan->digest()))->toThrow(LogicException::class)
        ->and(ImportSource::count())->toBe(0)
        ->and(ImportExecution::count())->toBe(0);
});

it('rejects a source when its Site does not belong to the recorded Org', function (): void {
    expect(fn () => DB::transaction(fn () => DB::table('import_sources')->insert([
        'org_id' => $this->foreign->org_id,
        'site_id' => $this->home->getKey(),
        'source_key' => 'misplaced',
    ])))->toThrow(QueryException::class);

    expect(ImportSource::count())->toBe(0);
});

it('retries an approved write in place and updates the same draft under a changed approval', function (): void {
    $draft = journalFixtureDraft($this->type);
    $review = journalFixtureDraft($this->type, 'review', 'review');
    $first = $this->journal->preview('catalogue', 'csv', hash('sha256', 'first'), [$draft, $review], true);
    [$id, $otherId] = $this->journal->apply($first->report(), $first->digest());
    $entry = Entry::findOrFail($id);

    expect($id)->not->toBe($otherId)
        ->and($this->journal->apply($first->report(), $first->digest()))->toBe([$id, $otherId])
        ->and($entry->revisions()->count())->toBe(1)
        ->and(ImportMapping::count())->toBe(2);

    $changed = array_replace($draft, ['title' => 'Revised']);
    $next = $this->journal->preview('catalogue', 'json', hash('sha256', 'second'), [$changed], true);
    expect($this->journal->apply($next->report(), $next->digest()))->toBe([$id])
        ->and($entry->fresh()->title)->toBe('Revised')
        ->and($entry->revisions()->count())->toBe(2)
        ->and(ImportMapping::count())->toBe(2)
        ->and($this->journal->apply($first->report(), $first->digest()))->toBe([$id, $otherId])
        ->and($entry->fresh()->title)->toBe('Revised');
});

it('holds a moved-on destination and rolls back refused mapping writes', function (): void {
    $digest = hash('sha256', 'first');
    $draft = journalFixtureDraft($this->type);
    $first = $this->journal->preview('catalogue', 'csv', $digest, [$draft], true);
    $refuse = true;
    ImportMapping::creating(static function () use (&$refuse): ?bool {
        return $refuse ? false : null;
    });
    expect(fn () => $this->journal->apply($first->report(), $first->digest()))->toThrow(RuntimeException::class, 'mapping write was refused')
        ->and(Entry::count())->toBe(0)
        ->and(ImportMapping::count())->toBe(0);

    $refuse = false;
    [$id] = $this->journal->apply($first->report(), $first->digest());
    $entry = Entry::findOrFail($id);
    $entry->update(['title' => 'Staff edit']);
    $changed = $this->journal->preview('catalogue', 'csv', $digest, [$draft], true);
    expect($changed->findings)->toBe([['position' => 1, 'code' => 'mapped-draft-changed']])
        ->and($entry->fresh()->title)->toBe('Staff edit');

    $entry->delete();
    $deleted = $this->journal->preview('catalogue', 'csv', $digest, [$draft], true);
    expect($deleted->findings)->toBe([['position' => 1, 'code' => 'mapped-draft-unavailable']])
        ->and(ImportMapping::count())->toBe(1)
        ->and(Entry::withTrashed()->count())->toBe(1);
});

/** @param list<array<string, mixed>> $records */
function draftImportReport(Site $site, EntryType $type, array $records, bool $complete = true, string $adapter = 'json'): string
{
    return json_encode([
        'version' => 1,
        'org_id' => $site->org_id,
        'site_id' => $site->id,
        'source_key' => 'catalogue',
        'adapter' => $adapter,
        'snapshot_sha256' => hash('sha256', 'fixture source snapshot'),
        'schema_sha256' => ImportSchema::digest(collect([$type])),
        'complete' => $complete,
        'records' => $records,
        'findings' => $complete ? [] : [['position' => 0, 'code' => 'source-incomplete']],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

it('requires the exact complete report and destination before opening an import execution', function (): void {
    $record = [
        'source_type' => 'article',
        'source_id' => '42',
        'entry_type_id' => $this->type->id,
        'title' => 'Draft',
        'slug' => 'draft',
        'expected_revision_id' => null,
    ];
    $report = draftImportReport($this->home, $this->type, [$record]);
    $digest = ImportPlan::restore($report)->digest();
    $changed = draftImportReport($this->home, $this->type, [array_replace($record, ['title' => 'Other'])]);
    $incomplete = draftImportReport($this->home, $this->type, [$record], false);
    $malformed = draftImportReport($this->home, $this->type, [$record, ['source_type' => 'article']]);
    $duplicate = draftImportReport($this->home, $this->type, [$record, $record]);

    expect(fn () => $this->journal->apply($changed, $digest))->toThrow(DomainException::class, 'differs from the approved')
        ->and(fn () => $this->journal->apply($incomplete, ImportPlan::restore($incomplete)->digest()))
        ->toThrow(DomainException::class, 'incomplete report')
        ->and(fn () => $this->journal->apply($malformed, 'invalid'))->toThrow(InvalidArgumentException::class, 'invalid draft action')
        ->and(fn () => $this->journal->apply($duplicate, 'invalid'))->toThrow(InvalidArgumentException::class, 'repeats a source record')
        ->and(fn () => ImportPlan::restore($report."\n"))->toThrow(InvalidArgumentException::class, 'canonical byte format');

    foreach ([$this->sibling, $this->foreign] as $site) {
        $this->context->setSite($site);
        expect(fn () => $this->journal->apply($report, $digest))->toThrow(DomainException::class, 'different Org or Site')
            ->and(Entry::count())->toBe(0)
            ->and(ImportExecution::count())->toBe(0);
    }

    $this->context->setSite($this->home);
    expect(Entry::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0)
        ->and(ImportExecution::count())->toBe(0)
        ->and(ImportMapping::count())->toBe(0);

    [$id] = $this->journal->apply($report, $digest);
    $entry = Entry::findOrFail($id);
    expect($entry->title)->toBe('Draft')
        ->and($this->journal->apply($report, $digest))->toBe([$id])
        ->and(ImportExecution::count())->toBe(1)
        ->and(ImportMapping::count())->toBe(1)
        ->and($entry->revisions()->count())->toBe(1);
});

it('holds a persisted draft changed without a new revision', function (): void {
    $digest = hash('sha256', 'fixture');
    $draft = journalFixtureDraft($this->type);
    $report = $this->journal->preview('catalogue', 'json', $digest, [$draft], true);
    [$id] = $this->journal->apply($report->report(), $report->digest());
    $entry = Entry::findOrFail($id);

    $revisions = $entry->revisions()->count();
    $entry->withoutRevisions(fn (Entry $draft) => $draft->update(['title' => 'Maintenance edit']));
    $next = $this->journal->preview('catalogue', 'json', $digest, [$draft], true);

    expect($entry->revisions()->count())->toBe($revisions)
        ->and($next->findings)->toBe([['position' => 1, 'code' => 'mapped-draft-changed']])
        ->and($entry->fresh()->title)->toBe('Maintenance edit');
});

it('requires a mapping and its execution to name the same source', function (): void {
    foreach (['catalogue', 'archive'] as $key) {
        $plan = $this->journal->preview($key, 'json', hash('sha256', $key), [], true);
        $this->journal->apply($plan->report(), $plan->digest());
    }
    $source = ImportSource::where('source_key', 'catalogue')->firstOrFail();
    $other = ImportSource::where('source_key', 'archive')->firstOrFail();
    $run = ImportExecution::where('import_source_id', $other->getKey())->firstOrFail();
    $fingerprint = str_repeat('a', 64);

    expect(fn () => DB::transaction(fn () => DB::table('migration_map')->insert([
        'org_id' => $this->home->org_id,
        'site_id' => $this->home->getKey(),
        'import_source_id' => $source->getKey(),
        'source_type' => 'article',
        'source_id_hash' => $fingerprint,
        'entry_id' => 1,
        'entry_revision_id' => 1,
        'entry_state_hash' => $fingerprint,
        'last_execution_id' => $run->id,
    ])))->toThrow(QueryException::class);

    expect(ImportMapping::count())->toBe(0);
});

it('previews all draft conflicts using only database reads', function (): void {
    Entry::create([
        'entry_type_id' => $this->type->id,
        'title' => 'Retained draft',
        'slug' => 'occupied',
        'status' => 'draft',
    ])->delete();
    $draft = [
        'source_type' => 'article',
        'source_id' => '42',
        'entry_type_id' => $this->type->id,
        'title' => 'Draft',
        'slug' => 'draft',
    ];
    $drafts = [
        $draft,
        array_replace($draft, ['source_id' => '43', 'slug' => 'occupied']),
        array_replace($draft, ['source_id' => '44']),
        array_replace($draft, ['slug' => 'new-slug']),
        array_replace($draft, ['source_id' => '45', 'slug' => 'wrong-type', 'entry_type_id' => 99999]),
        ['source_type' => 'bad'],
    ];

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $plan = $this->journal->preview('catalogue', 'csv', hash('sha256', 'snapshot'), $drafts, false);
        $queries = array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
    }

    expect($queries)->not->toBe([])
        ->and(array_all($queries, static fn (string $sql): bool => str_starts_with(strtolower(ltrim($sql)), 'select ')))->toBeTrue()
        ->and($plan->complete)->toBeFalse()
        ->and($plan->findings)->toBe([
            ['position' => 0, 'code' => 'source-incomplete'],
            ['position' => 2, 'code' => 'destination-slug-in-use'],
            ['position' => 3, 'code' => 'repeated-destination-slug'],
            ['position' => 4, 'code' => 'repeated-source-identity'],
            ['position' => 5, 'code' => 'unavailable-entry-type'],
            ['position' => 6, 'code' => 'invalid-record'],
        ])
        ->and($plan->records)->toBe([$draft + ['expected_revision_id' => null]])
        ->and(fn () => $this->journal->apply($plan->report(), $plan->digest()))->toThrow(DomainException::class, 'incomplete report')
        ->and(ImportSource::count())->toBe(0)
        ->and(ImportExecution::count())->toBe(0)
        ->and(ImportMapping::count())->toBe(0)
        ->and(Entry::withTrashed()->count())->toBe(1);
});

it('previews and applies a changed source to the original mapped draft', function (): void {
    $draft = [
        'source_type' => 'article',
        'source_id' => '42',
        'entry_type_id' => $this->type->id,
        'title' => 'Draft',
        'slug' => 'draft',
    ];
    $before = $this->journal->preview('catalogue', 'csv', hash('sha256', 'first'), [$draft], true);
    expect($before->complete)->toBeTrue()
        ->and(ImportSource::count())->toBe(0);

    [$id] = $this->journal->apply($before->report(), $before->digest());
    $entry = Entry::findOrFail($id);
    $revisionId = $entry->revisions()->latest('id')->firstOrFail()->getKey();
    $changed = array_replace($draft, ['title' => 'Revised']);
    $next = $this->journal->preview('catalogue', 'json', hash('sha256', 'second'), [$changed], true);

    expect($next->complete)->toBeTrue()
        ->and($next->records)->toBe([$changed + ['expected_revision_id' => $revisionId]])
        ->and($this->journal->apply($next->report(), $next->digest()))->toBe([$id])
        ->and($entry->fresh()->title)->toBe('Revised')
        ->and(ImportMapping::count())->toBe(1);

    $entry->refresh()->update(['title' => 'Staff edit']);
    $hold = $this->journal->preview('catalogue', 'json', hash('sha256', 'third'), [$changed], true);
    expect($hold->findings)->toBe([['position' => 1, 'code' => 'mapped-draft-changed']])
        ->and($hold->complete)->toBeFalse();
});

it('routes actual CSV and JSON bytes through the same scoped source mapping', function (): void {
    $input = app(StructuredDraftInput::class);
    $types = ['catalogue' => $this->type->id];
    $csv = "source_type,source_id,entry_type,title,slug\r\narticle,0042,catalogue,\"Notebook, 13\"\"\",notebook\r\n";
    $plan = $input->preview('csv', 'catalogue', $csv, $types, true);

    expect($plan->complete)->toBeTrue()
        ->and($plan->records[0]['source_id'])->toBe('0042')
        ->and($plan->records[0]['title'])->toBe('Notebook, 13"')
        ->and(json_decode($plan->report(), true)['snapshot_sha256'])->toBe(hash('sha256', $csv))
        ->and(ImportSource::count())->toBe(0);

    [$id] = $this->journal->apply($plan->report(), $plan->digest());
    $json = <<<'JSON'
[
    {"source_type":"article","source_id":"0042","entry_type":"catalogue","title":"Updated notebook","slug":"notebook"}
]
JSON;
    $next = $input->preview('json', 'catalogue', $json, $types, true);

    expect($next->complete)->toBeTrue()
        ->and(json_decode($next->report(), true)['snapshot_sha256'])->toBe(hash('sha256', $json))
        ->and($next->records[0]['expected_revision_id'])->not->toBeNull()
        ->and(fn () => $this->journal->apply($next->report(), $plan->digest()))->toThrow(DomainException::class, 'differs from the approved')
        ->and($this->journal->apply($next->report(), $next->digest()))->toBe([$id])
        ->and(Entry::findOrFail($id)->title)->toBe('Updated notebook')
        ->and(ImportMapping::count())->toBe(1)
        ->and(ImportExecution::count())->toBe(2);
});

it('holds malformed CSV rows and preserves JSON IDs only when their source supplies strings', function (): void {
    $input = app(StructuredDraftInput::class);
    $types = ['catalogue' => $this->type->id];
    $csv = "source_type,source_id,entry_type,title,slug\narticle,good,catalogue,First,first\narticle,bad,catalogue,\"Second\"oops,second\n";
    $plan = $input->preview('csv', 'catalogue', $csv, $types, true);
    $truncated = "source_type,source_id,entry_type,title,slug\narticle,bad,catalogue,\"Still open,broken";
    $truncatedPlan = $input->preview('csv', 'catalogue', $truncated, $types, true);
    $jsonPlan = $input->preview(
        'json',
        'catalogue',
        '[{"source_type":"article","source_id":42,"entry_type":"catalogue","title":"Numeric ID","slug":"numeric"}]',
        $types,
        true
    );

    $badDocument = $input->preview('json', 'catalogue', '{"incomplete":', $types, true);
    $badHeader = $input->preview('csv', 'catalogue', "source_type,source_id,entry_type,title,title\n", $types, true);
    $badEncoding = $input->preview('json', 'catalogue', "\xFF", $types, true);

    expect($plan->findings)->toBe([['position' => 2, 'code' => 'structured-invalid-csv-row']])
        ->and($plan->records[0]['source_id'])->toBe('good')
        ->and($truncatedPlan->findings)->toBe([['position' => 1, 'code' => 'structured-invalid-csv-row']])
        ->and($jsonPlan->findings)->toBe([['position' => 1, 'code' => 'structured-invalid-field-type', 'field' => 'source_id']])
        ->and($badDocument->findings)->toBe([['position' => 0, 'code' => 'structured-invalid-json-document']])
        ->and($badHeader->findings)->toBe([['position' => 0, 'code' => 'structured-invalid-csv-header']])
        ->and($badEncoding->findings)->toBe([['position' => 0, 'code' => 'structured-invalid-utf8']])
        ->and(ImportPlan::restore($badEncoding->report())->digest())->toBe($badEncoding->digest())
        ->and(fn () => $this->journal->apply($plan->report(), $plan->digest()))
        ->toThrow(DomainException::class, 'incomplete report')
        ->and(ImportSource::count())->toBe(0)
        ->and(Entry::count())->toBe(0);
});

it('refuses repeated JSON members in structured documents and CSV field objects', function (): void {
    $storage = FieldStorage::create([
        'handle' => 'summary', 'type' => 'text', 'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Summary']);

    $input = app(StructuredDraftInput::class);
    $types = ['catalogue' => $this->type->id];
    $json = <<<'JSON'
        [{"source_type":"article","source_id":"42","entry_type":"catalogue","title":"Reviewed","\u0074itle":"Unintended","slug":"first"}]
        JSON;
    $held = $input->preview('json', 'catalogue', $json, $types, true);
    expect($held->complete)->toBeFalse()
        ->and($held->records)->toBe([])
        ->and($held->findings)->toBe([['position' => 0, 'code' => 'structured-invalid-json-document']])
        ->and(fn () => $this->journal->apply($held->report(), $held->digest()))
        ->toThrow(DomainException::class, 'incomplete report');

    $csv = <<<'CSV'
        source_type,source_id,entry_type,title,slug,values_json
        article,first,catalogue,First,first,"{""summary"":""Reviewed"",""\u0073ummary"":""Unintended""}"
        article,second,catalogue,Second,second,"{""summary"":""Braces { } are text""}"
        CSV;
    $plan = $input->preview('csv', 'catalogue', $csv, $types, true);
    expect($plan->complete)->toBeFalse()
        ->and($plan->findings)->toBe([['position' => 1, 'code' => 'structured-invalid-object', 'field' => 'values_json']])
        ->and(array_column($plan->records, 'source_id'))->toBe(['second'])
        ->and($plan->records[0]['values'])->toBe(['summary' => 'Braces { } are text'])
        ->and(fn () => $this->journal->apply($plan->report(), $plan->digest()))
        ->toThrow(DomainException::class, 'incomplete report')
        ->and(Entry::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);
});

it('reports source and destination failures at their original structured row positions', function (): void {
    $rows = <<<'JSON'
        [
            {"source_type":"article","source_id":"accepted","entry_type":"catalogue","title":"Retained","slug":"first"},
            false,
            {"source_type":"article","source_id":"duplicate","entry_type":"catalogue","title":"Conflict","slug":"first"},
            {"source_type":"article","source_id":"bad","entry_type":"unmapped","title":[],"private_key":"private value","values":null,"links":[]}
        ]
        JSON;
    $input = app(StructuredDraftInput::class);
    $types = ['catalogue' => $this->type->id];
    $plan = $input->preview('json', 'catalogue', $rows, $types, true);

    expect($plan->complete)->toBeFalse()
        ->and(array_column($plan->records, 'source_id'))->toBe(['accepted'])
        ->and($plan->findings)->toBe([
            ['position' => 2, 'code' => 'structured-invalid-json-row'],
            ['position' => 3, 'code' => 'repeated-destination-slug'],
            ['position' => 4, 'code' => 'structured-invalid-field-type', 'field' => 'title'],
            ['position' => 4, 'code' => 'structured-missing-field', 'field' => 'slug'],
            ['position' => 4, 'code' => 'structured-unsupported-field'],
            ['position' => 4, 'code' => 'structured-unmapped-entry-type', 'field' => 'entry_type'],
            ['position' => 4, 'code' => 'structured-invalid-object', 'field' => 'values'],
            ['position' => 4, 'code' => 'structured-invalid-object', 'field' => 'links'],
        ])
        ->and($plan->report())->not->toContain('private_key', 'private value')
        ->and(ImportSource::count())->toBe(0);

    $csv = "\xEF\xBB\xBFsource_type,source_id,entry_type,title,slug,values_json,links_json\r\n"
        ."article,first,catalogue,First,first,,\r\n\r\narticle,second,catalogue,Second,second,not-json,[]\r\n";
    $csvPlan = $input->preview('csv', 'catalogue', $csv, $types, true);

    expect($csvPlan->findings)->toBe([
        ['position' => 2, 'code' => 'structured-invalid-csv-row'],
        ['position' => 3, 'code' => 'structured-invalid-object', 'field' => 'values_json'],
        ['position' => 3, 'code' => 'structured-invalid-object', 'field' => 'links_json'],
    ])->and(json_decode($csvPlan->report(), true)['snapshot_sha256'])->toBe(hash('sha256', $csv));
});

it('recovers a partly applied plan from its durable action receipts', function (): void {
    $base = [
        'source_type' => 'article',
        'source_id' => 'first',
        'entry_type_id' => $this->type->id,
        'title' => 'First',
        'slug' => 'first',
    ];
    $second = array_replace($base, ['source_id' => 'second', 'title' => 'Second', 'slug' => 'second']);
    $plan = $this->journal->preview('catalogue', 'json', hash('sha256', 'first snapshot'), [$base, $second], true);

    $interrupt = true;
    ImportActionReceipt::creating(static function (ImportActionReceipt $receipt) use (&$interrupt): ?bool {
        return $interrupt && $receipt->position === 2 ? false : null;
    });

    expect(fn () => $this->journal->apply($plan->report(), $plan->digest()))
        ->toThrow(RuntimeException::class, 'receipt was refused')
        ->and(Entry::count())->toBe(1)
        ->and(ImportMapping::count())->toBe(1)
        ->and(ImportActionReceipt::count())->toBe(1);

    $nextJournal = new ImportJournal($this->context);
    $progress = $nextJournal->progress($plan->report(), $plan->digest());
    $firstId = Entry::query()->firstOrFail()->getKey();
    expect(array_column($progress, 'outcome'))->toBe(['created', 'pending'])
        ->and(array_column($progress, 'entry_id'))->toBe([$firstId, null])
        ->and(array_column($progress, 'source_id'))->toBe(['first', 'second']);

    $interrupt = false;
    $entries = $nextJournal->apply($plan->report(), $plan->digest());
    $completed = $nextJournal->progress($plan->report(), $plan->digest());
    expect($entries[0])->toBe($firstId)
        ->and(array_column($completed, 'outcome'))->toBe(['created', 'created'])
        ->and(array_column($completed, 'entry_id'))->toBe($entries)
        ->and(ImportActionReceipt::count())->toBe(2);

    $changed = array_replace($base, ['title' => 'Updated first']);
    $later = $nextJournal->preview('catalogue', 'csv', hash('sha256', 'changed snapshot'), [$changed], true);
    expect($nextJournal->apply($later->report(), $later->digest()))->toBe([$firstId])
        ->and(array_column($nextJournal->progress($later->report(), $later->digest()), 'outcome'))->toBe(['updated'])
        ->and($nextJournal->progress($plan->report(), $plan->digest()))->toBe($completed)
        ->and($nextJournal->apply($plan->report(), $plan->digest()))->toBe($entries)
        ->and(Entry::findOrFail($firstId)->title)->toBe('Updated first')
        ->and(ImportActionReceipt::count())->toBe(3);

    $this->context->setSite($this->sibling);
    expect(fn () => $nextJournal->progress($plan->report(), $plan->digest()))
        ->toThrow(DomainException::class, 'different Org or Site')
        ->and(ImportActionReceipt::count())->toBe(0);
});

it('admits only one plan for a source until it completes or is abandoned', function (): void {
    $base = [
        'source_type' => 'article',
        'source_id' => 'first',
        'entry_type_id' => $this->type->id,
        'title' => 'First',
        'slug' => 'first',
    ];
    $second = array_replace($base, ['source_id' => 'second', 'title' => 'Second', 'slug' => 'second']);
    $third = array_replace($base, ['source_id' => 'third', 'title' => 'Third', 'slug' => 'third']);
    $old = $this->journal->preview('catalogue', 'json', hash('sha256', 'first snapshot'), [$base, $second], true);
    $next = $this->journal->preview('catalogue', 'json', hash('sha256', 'next snapshot'), [$third], true);

    ImportActionReceipt::creating(static fn (ImportActionReceipt $receipt): ?bool => $receipt->position === 2 ? false : null);
    expect(fn () => $this->journal->apply($old->report(), $old->digest()))
        ->toThrow(RuntimeException::class, 'receipt was refused');

    $retained = $this->journal->progress($old->report(), $old->digest());
    expect(array_column($retained, 'outcome'))->toBe(['created', 'pending'])
        ->and(fn () => $this->journal->apply($next->report(), $next->digest()))
        ->toThrow(DomainException::class, 'Another approved execution is active')
        ->and(Entry::pluck('slug')->all())->toBe(['first']);

    $unstarted = $this->journal->preview('catalogue', 'json', hash('sha256', 'unstarted snapshot'), [$third], true);
    expect(fn () => $this->journal->apply($unstarted->report(), $unstarted->digest()))
        ->toThrow(DomainException::class, 'Another approved execution is active');
    $this->journal->abandon($unstarted->report(), $unstarted->digest());
    expect($this->journal->executionReport($old->report(), $old->digest())['state'])->toBe('active');

    $this->journal->abandon($old->report(), $old->digest());
    $this->journal->abandon($old->report(), $old->digest());
    expect($this->journal->apply($next->report(), $next->digest()))->toHaveCount(1)
        ->and(fn () => $this->journal->apply($unstarted->report(), $unstarted->digest()))->toThrow(DomainException::class, 'already closed')
        ->and(fn () => $this->journal->apply($old->report(), $old->digest()))->toThrow(DomainException::class, 'already closed')
        ->and($this->journal->progress($old->report(), $old->digest()))->toBe($retained)
        ->and(Entry::query()->orderBy('slug')->pluck('slug')->all())->toBe(['first', 'third']);
});

it('uses the registered operator command for an exact preview, apply and status', function (): void {
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-import-input-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate fixture input.');
    }

    $run = static function (string $action, array $options = []) use ($kernel, $path): array {
        $output = new BufferedOutput;
        $exit = $kernel->call('kitsune:import-drafts', [
            'action' => $action,
            'path' => $path,
            '--org' => 'home',
            '--site' => 'home',
            ...$options,
        ], $output);

        return [$exit, $output->fetch()];
    };
    $this->context->setSite($this->sibling);

    try {
        $previewOptions = ['--source' => 'catalogue', '--format' => 'json', '--type' => ['stock=catalogue'], '--complete' => true];
        file_put_contents($path, '{"incomplete":');
        [$exit, $heldBytes] = $run('preview', $previewOptions);
        $held = ImportPlan::restore($heldBytes);
        expect($exit)->toBe(1)
            ->and($held->siteId)->toBe($this->home->id)
            ->and($held->findings)->toBe([['position' => 0, 'code' => 'structured-invalid-json-document']])
            ->and($this->context->siteId())->toBe($this->sibling->id);
        file_put_contents($path, $heldBytes);
        expect($run('digest')[0])->toBe(1)
            ->and($run('apply', ['--approval' => $held->digest()])[0])->toBe(1);

        file_put_contents($path, '[{"entry_type":"stock","source_type":"article","source_id":"code","title":"Draft","slug":"draft"}]');
        [$exit, $bytes] = $run('preview', $previewOptions);
        expect($exit)->toBe(0)
            ->and($this->context->siteId())->toBe($this->sibling->id)
            ->and(Entry::count())->toBe(0);

        file_put_contents($path, $bytes);
        [$exit, $digest] = $run('digest');
        $approval = ['--approval' => trim($digest)];
        expect($exit)->toBe(0)
            ->and($approval['--approval'])->toBe(ImportPlan::restore($bytes)->digest())
            ->and($run('status', $approval)[1])->toContain('"state":"not-started"')
            ->and($run('apply', ['--approval' => 'wrong'])[0])->toBe(1)
            ->and($run('apply', $approval)[0])->toBe(0)
            ->and($run('status', $approval)[1])->toContain('"state":"completed"', '"outcome":"created"')
            ->and($this->context->siteId())->toBe($this->sibling->id);
    } finally {
        unlink($path);
    }
});

it('reports recoverable apply contention without exposing driver details', function (string $sqlState, string $driverMessage, bool $contention): void {
    $plan = $this->journal->preview('locked-catalogue', 'json', hash('sha256', 'snapshot'), [
        journalFixtureDraft($this->type, 'first', sourceId: '1'),
        journalFixtureDraft($this->type, 'second', sourceId: '2'),
    ], true);
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-locked-approval-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate fixture input.');
    }

    $interrupt = true;
    ImportActionReceipt::creating(static function (ImportActionReceipt $receipt) use (&$interrupt, $sqlState, $driverMessage): void {
        if (! $interrupt || $receipt->position !== 2) {
            return;
        }

        $failure = new class($driverMessage, $sqlState) extends PDOException
        {
            public function __construct(string $message, string $sqlState)
            {
                parent::__construct($message);
                $this->code = $sqlState;
            }
        };
        throw new QueryException(DB::connection()->getName(), 'insert into fixture_private_receipts values (?)', ['database is locked'], $failure);
    });

    try {
        file_put_contents($path, $plan->report());
        $run = static function (string $action) use ($kernel, $path, $plan): array {
            $output = new BufferedOutput;
            $exit = $kernel->call('kitsune:import-drafts', [
                'action' => $action, 'path' => $path, '--org' => 'home', '--site' => 'home', '--approval' => $plan->digest(),
            ], $output);

            return [$exit, $output->fetch()];
        };
        [$exit, $message] = $run('apply');
        $message = preg_replace('/\s+/', ' ', $message);
        expect($exit)->toBe(1)
            ->and($message)->not->toContain('fixture_private_receipts', 'driver fixture detail')
            ->and($message)->toContain($contention ? 'retry apply with the same approval' : 'The import command stopped.');

        [$exit, $status] = $run('status');
        $interrupted = json_decode($status, true, flags: JSON_THROW_ON_ERROR);
        expect($exit)->toBe(0)
            ->and($interrupted['state'])->toBe('active')
            ->and(array_column($interrupted['records'], 'outcome'))->toBe(['created', 'pending'])
            ->and(Entry::count())->toBe(1);

        $interrupt = false;
        [$exit, $status] = $run('apply');
        $completed = json_decode($status, true, flags: JSON_THROW_ON_ERROR);
        expect($exit)->toBe(0)
            ->and($completed['state'])->toBe('completed')
            ->and($completed['records'][0])->toBe($interrupted['records'][0])
            ->and(array_column($completed['records'], 'outcome'))->toBe(['created', 'created'])
            ->and(Entry::count())->toBe(2);
    } finally {
        unlink($path);
    }
})->with([
    'SQLite write lock' => ['HY000', 'database is locked (driver fixture detail)', true],
    'PostgreSQL lock unavailable' => ['55P03', 'driver fixture detail', true],
    'unrelated database fault with a lock phrase in a binding' => ['23000', 'driver fixture detail', false],
]);

it('reviews and replays a draft import against the primary while the replica is behind', function (): void {
    if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $this->markTestSkipped('The isolated primary and replica fixture requires PDO SQLite.');
    }

    $name = 'import-primary';
    config(['database.connections.'.$name => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ]]);
    $files = sys_get_temp_dir().'/kitsune-import-replica-'.bin2hex(random_bytes(8));
    mkdir($files, 0700);

    try {
        DB::usingConnection($name, function () use ($files): void {
            $kernel = app(Kernel::class);
            $kernel->registerCommand(app(ImportDraftsCommand::class));
            expect($kernel->call('migrate', ['--force' => true]))->toBe(0);
            $org = Org::create(['name' => 'Writer', 'slug' => 'writer']);
            $this->context->setOrg($org);
            $site = Site::create(['name' => 'Writer', 'handle' => 'writer', 'slug' => 'writer']);
            $this->context->setSite($site);
            EntryType::create(['handle' => 'article', 'name' => 'Article', 'plural_name' => 'Articles']);

            $connection = DB::connection();
            $connection->statement('VACUUM INTO ?', [$files.'/replica.sqlite']);
            $replica = new PDO('sqlite:'.$files.'/replica.sqlite');
            $replica->exec('PRAGMA query_only = ON');
            $connection->setReadPdo($replica);

            $run = static function (string $action, string $file, array $options = []) use ($kernel, $files): array {
                $output = new BufferedOutput;
                $exit = $kernel->call('kitsune:import-drafts', [
                    'action' => $action, 'path' => $files.'/'.$file, '--org' => 'writer', '--site' => 'writer', ...$options,
                ], $output);

                return [$exit, $output->fetch()];
            };
            $source = [
                'entry_type' => 'article', 'source_type' => 'article', 'source_id' => '0042',
                'title' => 'First draft', 'slug' => 'first-draft',
            ];
            $preview = [
                '--format' => 'json', '--source' => 'fixture', '--type' => ['article=article'], '--complete' => true,
            ];

            file_put_contents($files.'/input.json', json_encode([$source], JSON_THROW_ON_ERROR));
            [$exit, $report] = $run('preview', 'input.json', $preview);
            expect($exit)->toBe(0, $report)->and($connection->getReadPdo())->toBe($replica);
            file_put_contents($files.'/approval.json', $report);
            $approval = ['--approval' => ImportPlan::restore($report)->digest()];
            [$exit, $result] = $run('apply', 'approval.json', $approval);
            expect($exit)->toBe(0, $result)
                ->and($run('apply', 'approval.json', $approval))->toBe([$exit, $result])
                ->and($run('status', 'approval.json', $approval))->toBe([$exit, $result])
                ->and($run('apply', 'approval.json', ['--approval' => 'wrong'])[0])->toBe(1)
                ->and($connection->getReadPdo())->toBe($replica)
                ->and(ImportSource::count())->toBe(0)
                ->and(ImportSource::query()->useWritePdo()->count())->toBe(1);

            $source['title'] = 'Updated draft';
            file_put_contents($files.'/input.json', json_encode([$source], JSON_THROW_ON_ERROR));
            [$exit, $updated] = $run('preview', 'input.json', $preview);
            expect($exit)->toBe(0, $updated)
                ->and(ImportPlan::restore($updated)->records[0]['expected_revision_id'])->not->toBeNull();
            file_put_contents($files.'/updated.json', $updated);
            [$exit, $result] = $run('apply', 'updated.json', ['--approval' => ImportPlan::restore($updated)->digest()]);
            expect($exit)->toBe(0, $result)
                ->and(Entry::query()->useWritePdo()->sole()->title)->toBe('Updated draft')
                ->and(ImportMapping::query()->useWritePdo()->count())->toBe(1)
                ->and($connection->getReadPdo())->toBe($replica);
        });
    } finally {
        $this->context->forget();
        DB::purge($name);
        (new Filesystem)->deleteDirectory($files);
    }
});

it('explains a stale approval without changing the imported draft', function (): void {
    $draft = journalFixtureDraft($this->type);
    $first = $this->journal->preview('catalogue', 'json', hash('sha256', 'first snapshot'), [$draft], true);
    $stale = $this->journal->preview(
        'catalogue', 'json', hash('sha256', 'second snapshot'), [array_replace($draft, ['title' => 'Update'])], true,
    );
    [$entryId] = $this->journal->apply($first->report(), $first->digest());
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-stale-approval-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate fixture input.');
    }

    try {
        file_put_contents($path, $stale->report());
        $output = new BufferedOutput;
        $exit = $kernel->call('kitsune:import-drafts', [
            'action' => 'apply',
            'path' => $path,
            '--org' => 'home',
            '--site' => 'home',
            '--approval' => $stale->digest(),
        ], $output);

        $entry = Entry::findOrFail($entryId);
        expect($exit)->toBe(1)
            ->and($output->fetch())->toContain('The approved destination revision is stale.')
            ->and($entry->title)->toBe($draft['title'])
            ->and($entry->revisions()->count())->toBe(1)
            ->and(ImportActionReceipt::count())->toBe(1)
            ->and($this->journal->progress($stale->report(), $stale->digest())[0]['outcome'])->toBe('pending');
    } finally {
        unlink($path);
    }
});

it('approves a local WordPress projection through the command and refuses its source findings', function (): void {
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-wordpress-projection-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate fixture projection.');
    }

    $run = static function (string $action, array $options = []) use ($kernel, $path): array {
        $output = new BufferedOutput;
        $exit = $kernel->call('kitsune:import-drafts', [
            'action' => $action, 'path' => $path, '--org' => 'home', '--site' => 'home', ...$options,
        ], $output);

        return [$exit, $output->fetch()];
    };
    $projection = [
        'format' => 1, 'blocked' => false, 'records' => [[
            'source' => ['type' => 'post', 'id' => '17'], 'parent_source_id' => '1',
            'title' => 'Fixture article', 'slug' => 'fixture-article', 'values' => (object) [], 'media_references' => [],
        ]], 'media' => [], 'findings' => [],
    ];
    $options = ['--source' => 'fixture-wordpress', '--format' => 'wordpress-wxr', '--type' => ['post=catalogue'], '--complete' => true];
    try {
        $projectionBytes = json_encode($projection, JSON_THROW_ON_ERROR);
        file_put_contents($path, str_replace('"title":', '"ti\u0074le":"Unreviewed title","title":', $projectionBytes));
        [$exit, $output] = $run('preview', $options);
        expect($exit)->toBe(1)
            ->and($output)->toContain('The WordPress projection must be valid JSON with unique object keys.')
            ->and(Entry::count())->toBe(0);

        $blockedInput = array_replace($projection, [
            'blocked' => true,
            'findings' => [
                ['source_id' => '17', 'code' => 'ambiguous-acf-value', 'field' => 'summary'],
                ['source_id' => '17', 'code' => 'ambiguous-acf-value', 'field' => str_repeat('x', 97)],
                ['source_id' => '17', 'code' => 'unsupported-acf-value', 'field' => null],
            ],
        ]);
        file_put_contents($path, json_encode($blockedInput, JSON_THROW_ON_ERROR));
        [$exit, $bytes] = $run('preview', $options);
        $blocked = ImportPlan::restore($bytes);
        expect($exit)->toBe(1)
            ->and($blocked->findings)->toBe([
                ['position' => 1, 'code' => 'wordpress-finding-ambiguous-acf-value', 'source_id' => '17', 'field' => 'summary'],
                ['position' => 1, 'code' => 'wordpress-finding-ambiguous-acf-value', 'source_id' => '17'],
                ['position' => 1, 'code' => 'wordpress-finding-unsupported-acf-value', 'source_id' => '17'],
            ])
            ->and($blocked->sourceNotices)->toHaveCount(5);
        file_put_contents($path, $bytes);
        expect($run('digest')[0])->toBe(1)->and(Entry::count())->toBe(0);

        file_put_contents($path, json_encode($projection + ['truncated' => true], JSON_THROW_ON_ERROR));
        expect($run('preview', $options)[0])->toBe(1)->and(Entry::count())->toBe(0);

        file_put_contents($path, json_encode($projection, JSON_THROW_ON_ERROR));
        [$exit, $bytes] = $run('preview', $options);
        $wxr = ImportPlan::restore($bytes);
        expect($exit)->toBe(0)->and($wxr->sourceNotices)->toHaveCount(5)
            ->toContain(['position' => 1, 'code' => 'wordpress-parent-link-not-imported', 'source_id' => '17']);
        file_put_contents($path, $bytes);
        expect($run('apply', ['--approval' => $wxr->digest()])[0])->toBe(0);
        $destinationId = Entry::query()->sole()->id;

        file_put_contents($path, json_encode($projection, JSON_THROW_ON_ERROR));
        [$exit, $bytes] = $run('preview', array_replace($options, ['--format' => 'wordpress-direct']));
        $direct = ImportPlan::restore($bytes);
        expect($exit)->toBe(0)->and($direct->sourceNotices)->toHaveCount(2)
            ->toContain(['position' => 1, 'code' => 'wordpress-parent-link-not-imported', 'source_id' => '17'])
            ->and($direct->digest())->not->toBe($wxr->digest());
        file_put_contents($path, $bytes);
        expect($run('apply', ['--approval' => $direct->digest()])[0])->toBe(0)
            ->and(Entry::query()->sole()->id)->toBe($destinationId)
            ->and(Entry::query()->sole()->status)->toBe('draft');
    } finally {
        unlink($path);
    }
});

it('requires a separate offline source connection for WordPress database preview', function (): void {
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $output = new BufferedOutput;
    $status = $kernel->call('kitsune:import-drafts', [
        'action' => 'preview', 'path' => 'unused-source-report.json', '--org' => 'home', '--site' => 'home',
        '--source' => 'confirmed-blog', '--format' => 'wordpress-database',
        '--wordpress-blog' => 'https://fixture.example.test/blog',
        '--wordpress-prefix' => 'wp_', '--wordpress-connection' => DB::getDefaultConnection(),
    ], $output);

    expect($status)->toBe(1)
        ->and($output->fetch())->toContain('Choose a separate connection')
        ->and(ImportSource::query()->count())->toBe(0);
});

it('omits only exact reviewed WordPress rows and binds the inventory to approval', function (): void {
    $blog = 'https://fixture.example.test';
    $key = 'fixture-wordpress';
    $common = [
        'parent' => '0', 'utc' => '2025-01-01 12:00:00', 'meta' => [],
        'content_sha256' => hash('sha256', 'Fixture content'),
    ];
    $rows = [
        $common + ['id' => '1', 'type' => 'post', 'status' => 'publish', 'title' => 'Published', 'slug' => 'published'],
        $common + ['id' => '2', 'type' => 'revision', 'status' => 'inherit', 'title' => 'Revision', 'slug' => 'revision'],
        $common + ['id' => '3', 'type' => 'post', 'status' => 'pending', 'title' => 'Pending', 'slug' => 'pending'],
    ];
    $inventoryRow = static fn (array $row): array => [
        'source_id' => $row['id'], 'post_type' => $row['type'], 'post_status' => $row['status'], 'content_sha256' => $row['content_sha256'],
    ];
    $inventory = static fn (array $entries): string => json_encode([
        'format' => 1, 'source_key' => $key, 'source_blog' => $blog, 'table_prefix' => 'wp_', 'rows' => array_map($inventoryRow, $entries),
    ], JSON_THROW_ON_ERROR);
    $input = app(WordPressSourceInput::class);
    $destination = ['post' => $this->type->id];
    $preview = static function (array $sourceRows, ?WordPressRowExclusions $exclusions = null, string $prefix = 'wp_') use ($input, $key, $blog, $destination): ImportPlan {
        $snapshot = hash('sha256', json_encode($sourceRows, JSON_THROW_ON_ERROR));

        return $input->preview(
            'direct', ['sha256' => $snapshot, 'blog' => $blog, 'table_prefix' => $prefix, 'rows' => $sourceRows], $key,
            '{"blocked":false,"groups":[]}', $destination, true, [], null, exclusions: $exclusions,
        );
    };

    $default = $preview($rows);
    expect($default->complete)->toBeFalse()
        ->and(array_column($default->findings, 'source_id'))->toBe(['2', '3']);

    $bytes = $inventory([$rows[1], $rows[2]]);
    $exclusions = WordPressRowExclusions::read($bytes, $key, $blog, 'wp_');
    $approved = $preview($rows, $exclusions);
    expect($approved->complete)->toBeTrue()
        ->and(array_column($approved->records, 'source_id'))->toBe(['1'])
        ->and($approved->sourceNotices)->toContain(
            ['position' => 0, 'code' => 'wordpress-reviewed-operational-row-omitted', 'source_id' => '2'],
            ['position' => 0, 'code' => 'wordpress-reviewed-source-row-omitted', 'source_id' => '3'],
        )
        ->and($preview($rows, WordPressRowExclusions::read($bytes."\n", $key, $blog, 'wp_'))->digest())->not->toBe($approved->digest());

    $changed = array_replace($rows, [1 => array_replace($rows[1], ['content_sha256' => hash('sha256', 'Changed content')])]);
    $changedStatus = array_replace($rows, [2 => array_replace($rows[2], ['status' => 'private'])]);
    $attachment = $common + ['id' => '4', 'type' => 'attachment', 'status' => 'inherit', 'title' => 'Photo', 'slug' => 'photo'];
    $allExclusions = WordPressRowExclusions::read($inventory([...$rows, $attachment]), $key, $blog, 'wp_');
    foreach ([
        [$preview($changed, $exclusions), ['2']],
        [$preview($changedStatus, $exclusions), ['3']],
        [$preview([$rows[0], $rows[2]], $exclusions), ['2']],
        [$preview([...$rows, $attachment], $allExclusions), ['1', '4']],
    ] as [$held, $expectedUnused]) {
        $unused = array_filter($held->findings, static fn (array $finding): bool => $finding['code'] === 'wordpress-finding-unmatched-row-exclusion');
        expect($held->complete)->toBeFalse()
            ->and(array_column($unused, 'source_id'))->toBe($expectedUnused);
    }

    expect(fn () => WordPressRowExclusions::read($bytes, $key, $blog, 'wrong_'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WordPressRowExclusions::read($bytes, 'other-source', $blog, 'wp_'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WordPressRowExclusions::read($bytes, $key, $blog.'/other', 'wp_'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $preview($rows, $exclusions, 'wrong_'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WordPressRowExclusions::read($inventory([$rows[1], $rows[1]]), $key, $blog, 'wp_'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WordPressRowExclusions::read(str_replace('"format":1', '"format":1,"format":1', $bytes), $key, $blog, 'wp_'))
        ->toThrow(InvalidArgumentException::class)
        ->and(Entry::count())->toBe(0);

    $this->journal->apply($approved->report(), $approved->digest());
    expect(Entry::query()->sole()->title)->toBe('Published');
});

it('only accepts WordPress row exclusions for an offline database preview', function (): void {
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    foreach ([['preview', 'wxr'], ['preview', 'wordpress-direct'], ['apply', 'wordpress-database']] as [$action, $format]) {
        $output = new BufferedOutput;
        $exit = $kernel->call('kitsune:import-drafts', [
            'action' => $action, 'path' => 'unused.json', '--org' => 'home', '--site' => 'home',
            '--format' => $format, '--wordpress-exclusions' => 'unused-exclusions.json',
        ], $output);
        expect($exit)->toBe(1)->and($output->fetch())->toMatch('/only available when previewing an offline\s+WordPress database/');
    }
    expect(Entry::count())->toBe(0);
});

it('streams a local WXR export through the operator command for the confirmed blog', function (): void {
    if (! class_exists(XMLReader::class)) {
        $this->markTestSkipped('This import format requires PHP XMLReader.');
    }

    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    [$xml, $schema] = [tempnam(sys_get_temp_dir(), 'kitsune-wxr-'), tempnam(sys_get_temp_dir(), 'kitsune-acf-')];
    if ($xml === false || $schema === false) {
        throw new RuntimeException('Could not allocate WXR fixture input.');
    }
    $fixture = <<<'XML'
        <rss version="2.0" xmlns:wp="https://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/">
          <channel>
            <wp:wxr_version>1.2</wp:wxr_version>
            <wp:base_blog_url>https://fixture.example.test/blog</wp:base_blog_url>
            <item><title>Article</title><wp:post_id>17</wp:post_id><wp:post_type>post</wp:post_type>
              <wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_name>article</wp:post_name>
              <link>https://fixture.example.test/blog/2025/01/article/</link>
              <wp:post_date_gmt>2025-01-01 12:00:00</wp:post_date_gmt><content:encoded>Original body</content:encoded>
            </item>
          </channel>
        </rss>
        XML;
    $run = static function (string $blog, string $action = 'preview', array $overrides = []) use ($kernel, $xml, $schema): array {
        $output = new BufferedOutput;
        $exit = $kernel->call('kitsune:import-drafts', array_replace([
            'action' => $action, 'path' => $xml, '--org' => 'home', '--site' => 'home',
            '--source' => 'confirmed-blog', '--format' => 'wxr', '--wordpress-blog' => $blog,
            '--acf-schema' => $schema, '--type' => ['post=catalogue'], '--complete' => true,
        ], $overrides), $output);

        return [$exit, $output->fetch()];
    };
    try {
        file_put_contents($xml, $fixture);
        $blog = 'https://fixture.example.test/blog';
        file_put_contents($schema, '{"blocked":true,"blo\u0063ked":false,"groups":[]}');
        [$exit, $output] = $run($blog);
        expect($exit)->toBe(1)
            ->and($output)->toContain('The reviewed ACF report must be valid JSON with unique object keys.')
            ->and(Entry::count())->toBe(0);

        file_put_contents($schema, '{"blocked":false,"groups":[]}');
        expect($run('https://fixture.example.test/other')[0])->toBe(1);
        [$exit, $bytes] = $run($blog);
        $plan = ImportPlan::restore($bytes);
        expect($exit)->toBe(0)->and($plan->sourceNotices)->toHaveCount(4)
            ->and($plan->records[0]['source_id'])->toBe('17')
            ->and($plan->sourceAddress)->toBe($blog)
            ->and($bytes)->not->toContain('Original body')
            ->and(Entry::count())->toBe(0);

        file_put_contents($xml, str_replace('<wp:post_parent>0', '<wp:post_parent>1', $fixture));
        [$exit, $bytes] = $run($blog);
        $child = ImportPlan::restore($bytes);
        expect($exit)->toBe(0)
            ->and($child->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-parent-link-not-imported', 'source_id' => '17'])
            ->and($child->digest())->not->toBe($plan->digest())
            ->and(Entry::count())->toBe(0);

        $taggedItem = <<<'XML'
            <item><title>Taxonomy article</title><wp:post_id>18</wp:post_id><wp:post_type>post</wp:post_type>
              <wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_name>taxonomy-article</wp:post_name>
              <wp:post_date_gmt>2025-01-01 12:00:00</wp:post_date_gmt><content:encoded>Second body</content:encoded>
              <category domain="category" nicename="operations">Operations desk</category>
              <category domain="post_tag" nicename="route-review">Route review</category>
            </item>
            XML;
        $withTaxonomy = str_replace('</channel>', $taggedItem.'</channel>', $fixture);
        file_put_contents($xml, $withTaxonomy);
        [$exit, $bytes] = $run($blog);
        $taxonomy = ImportPlan::restore($bytes);
        expect($exit)->toBe(0)
            ->and($taxonomy->sourceNotices)->toHaveCount(5)
            ->toContain(['position' => 2, 'code' => 'wordpress-taxonomy-links-not-imported', 'source_id' => '18'])
            ->and($taxonomy->records[0])->toBe($plan->records[0])
            ->and($bytes)->not->toContain('Route review', 'route-review', 'Operations desk', 'post_tag');

        file_put_contents($xml, str_replace('route-review', 'writing', $withTaxonomy));
        [$exit, $bytes] = $run($blog);
        $changed = ImportPlan::restore($bytes);
        file_put_contents($xml, $bytes);
        $output = new BufferedOutput;
        $applied = $kernel->call('kitsune:import-drafts', [
            'action' => 'apply', 'path' => $xml, '--org' => 'home', '--site' => 'home',
            '--approval' => $taxonomy->digest(),
        ], $output);
        expect($exit)->toBe(0)
            ->and($changed->records)->toBe($taxonomy->records)
            ->and($changed->sourceNotices)->toBe($taxonomy->sourceNotices)
            ->and($changed->digest())->not->toBe($taxonomy->digest())
            ->and($bytes)->not->toContain('writing')
            ->and($applied)->toBe(1)
            ->and($output->fetch())->toContain('The import report differs from the approved report.')
            ->and(Entry::count())->toBe(0);

        file_put_contents($xml, str_replace('Original body', 'Changed body', $fixture));
        [$exit, $bytes] = $run($blog);
        expect($exit)->toBe(0)->and(ImportPlan::restore($bytes)->digest())->not->toBe($plan->digest());
        file_put_contents($xml, '<!DOCTYPE rss>'.$fixture);
        expect($run($blog)[0])->toBe(1)->and(Entry::count())->toBe(0);

        $oldUrl = 'https://fixture.example.test/blog/2025/01/article/';
        $link = '<link>'.$oldUrl.'</link>';
        $itemStart = strpos($fixture, '<item>');
        $itemEnd = strpos($fixture, '</item>') + strlen('</item>');
        $item = substr($fixture, $itemStart, $itemEnd - $itemStart);
        $draft = str_replace([$link, '>17<', '>publish<'], ['', '>18<', '>draft<'], $item);
        $unmapped = str_replace([$link, '>17<', '>post<'], ['', '>19<', '>page<'], $item);
        $attachment = str_replace([$link, '>17<', '>post<'], ['', '>20<', '>attachment<'], $item);
        file_put_contents($xml, str_replace('</channel>', $draft.$unmapped.$attachment.'</channel>', $fixture));
        expect($run('https://fixture.example.test/other', 'wordpress-addresses')[0])->toBe(1);
        expect($run($blog, 'wordpress-addresses', ['--type' => []])[0])->toBe(1);
        [$exit, $inventory] = $run($blog, 'wordpress-addresses', ['--type' => ['post=catalogue', 'attachment=catalogue']]);
        expect($exit)->toBe(0)
            ->and(json_decode($inventory, true, flags: JSON_THROW_ON_ERROR))->toBe([
                'source_key' => 'confirmed-blog', 'source_blog' => $blog,
                'addresses' => [['source_type' => 'post', 'source_id' => '17', 'url' => $oldUrl]],
            ])
            ->and(Entry::count())->toBe(0)
            ->and(ImportSource::count())->toBe(0)
            ->and(SiteEntryRedirect::count())->toBe(0);

        foreach (['', $link.$link, '<link>https://user:password@fixture.example.test/blog/article/</link>'] as $invalid) {
            file_put_contents($xml, str_replace($link, $invalid, $fixture));
            expect($run($blog, 'wordpress-addresses')[0])->toBe(1);
        }

        file_put_contents($xml, $plan->report());
        file_put_contents($schema, $inventory);
        $approved = ['--approval' => $plan->digest()];
        expect($run($blog, 'apply', $approved)[0])->toBe(0);
        [$exit, $redirectPlan] = $run($blog, 'plan-redirects', $approved + ['--redirect-inventory' => $schema]);
        expect($exit)->toBe(0);
        $redirect = json_decode($redirectPlan, true, flags: JSON_THROW_ON_ERROR)['rows'][0];
        expect($redirect['old_url'])->toBe($oldUrl)
            ->and($redirect['destination']['entry_id'])->toBe(Entry::query()->sole()->id)
            ->and($redirect['findings'])->toContain('destination-unpublished')
            ->and(SiteEntryRedirect::count())->toBe(0);
    } finally {
        unlink($xml);
        unlink($schema);
    }
});

it('preserves explicitly empty optional ACF numbers and image references', function (): void {
    $destinationFields = [];
    foreach ([['rating', 'number'], ['image', 'relation']] as [$handle, $type]) {
        $storage = FieldStorage::create([
            'handle' => $handle, 'type' => $type, 'settings' => [], 'pii_class' => 'none', 'cardinality' => 1,
        ]);
        $destinationFields[$handle] = Field::create([
            'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id,
            'label' => $handle, 'is_required' => false,
        ]);
    }

    $acf = static fn (bool $required): string => json_encode(['blocked' => false, 'groups' => [[
        'post_types' => ['post'],
        'fields' => [
            ['name' => 'rating', 'source_key' => 'field_rating', 'required' => $required, 'proposed_kind' => 'number'],
            ['name' => 'image', 'source_key' => 'field_image', 'required' => $required, 'proposed_kind' => 'media-reference'],
            ['name' => '123', 'source_key' => 'field_numbered', 'required' => false, 'proposed_kind' => 'text'],
        ],
    ]]], JSON_THROW_ON_ERROR);
    $meta = ['rating' => [''], '_rating' => ['field_rating'], 'image' => [''], '_image' => ['field_image']];
    $preview = function (array $meta, bool $required = false) use ($acf): ImportPlan {
        return app(WordPressSourceInput::class)->preview('wxr', [
            'sha256' => hash('sha256', serialize($meta)), 'blog' => 'https://fixture.example.test',
            'rows' => [[
                'id' => '17', 'type' => 'post', 'status' => 'publish', 'parent' => null,
                'utc' => '2025-01-01 12:00:00', 'content_sha256' => hash('sha256', ''),
                'title' => 'Article', 'slug' => 'article', 'meta' => $meta,
            ]],
        ], 'empty-acf', $acf($required), ['post' => $this->type->id], true, [], null);
    };

    $plan = $preview($meta);
    expect($plan->complete)->toBeTrue()
        ->and($plan->records[0]['values'])->toBe(['rating' => null])
        ->and($plan->records[0]['links'])->toBe(['image' => []]);
    expect($this->journal->apply($plan->report(), $plan->digest()))->toHaveCount(1)
        ->and(Entry::query()->sole()->values)->toBe(['rating' => null]);

    $required = $preview($meta, required: true);
    $badReference = $preview([...$meta, '_image' => ['unreviewed'], '123' => ['Example'], '_123' => ['unreviewed']]);
    expect($required->complete)->toBeFalse()
        ->and(array_column($required->findings, 'code'))->toBe(['wordpress-finding-unsupported-acf-value', 'wordpress-finding-unsupported-acf-value'])
        ->and($badReference->complete)->toBeFalse()
        ->and($badReference->findings)->toBe([
            ['position' => 1, 'code' => 'wordpress-finding-ambiguous-acf-value', 'source_id' => '17', 'field' => 'image'],
            ['position' => 1, 'code' => 'wordpress-finding-ambiguous-acf-value', 'source_id' => '17', 'field' => '123'],
        ]);

    $destinationFields['rating']->update(['is_required' => true]);
    Once::flush();
    expect(array_column($preview($meta)->findings, 'code'))->toBe(['invalid-field-values']);

    $destinationFields['rating']->update(['is_required' => false]);
    $destinationFields['image']->update(['is_required' => true]);
    Once::flush();
    expect(array_column($preview($meta)->findings, 'code'))->toBe(['required-relation-missing']);
});

it('validates custom fields through the same contract as the Site API in both formats', function (): void {
    foreach ([
        ['summary', 'text', [], true],
        ['sort_order', 'number', ['format' => 'integer'], false],
        ['permalink', 'slug', [], false],
    ] as [$handle, $type, $settings, $required]) {
        $storage = FieldStorage::create([
            'handle' => $handle, 'type' => $type, 'settings' => $settings,
            'pii_class' => 'none', 'cardinality' => 1,
        ]);
        Field::create([
            'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id,
            'label' => $handle, 'is_required' => $required,
        ]);
    }

    $input = app(StructuredDraftInput::class);
    $types = ['catalogue' => $this->type->id];
    $row = [
        'entry_type' => 'catalogue', 'source_type' => 'article', 'source_id' => '42',
        'title' => 'First', 'slug' => 'first',
    ];
    $json = static fn (array $record): string => json_encode([$record], JSON_THROW_ON_ERROR);
    $incorrect = $input->preview('json', 'catalogue', $json($row + [
        'values' => ['summary' => 'Hello', 'permalink' => 'another-slug'],
    ]), $types, true);
    $missing = $input->preview('json', 'catalogue', $json($row), $types, true);
    $invalid = $input->preview('json', 'catalogue', $json($row + ['values' => null]), $types, true);
    $multiple = $input->preview('json', 'catalogue', $json($row + [
        'values' => ['sort_order' => 'example', 'undeclared' => 'value outside the report'],
    ]), $types, true);
    expect($incorrect->findings)->toBe([['position' => 1, 'code' => 'invalid-field-values', 'field' => 'permalink']])
        ->and($missing->findings)->toBe([['position' => 1, 'code' => 'invalid-field-values', 'field' => 'summary']])
        ->and($invalid->findings)->toBe([['position' => 1, 'code' => 'structured-invalid-object', 'field' => 'values']])
        ->and($multiple->findings)->toBe([
            ['position' => 1, 'code' => 'invalid-field-values'],
            ['position' => 1, 'code' => 'invalid-field-values', 'field' => 'summary'],
            ['position' => 1, 'code' => 'invalid-field-values', 'field' => 'sort_order'],
        ])
        ->and($multiple->report())->not->toContain('undeclared', 'value outside the report')
        ->and(Entry::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);

    $values = ['summary' => 'First summary', 'sort_order' => 7, 'permalink' => 'first'];
    $preview = $input->preview('json', 'catalogue', $json($row + ['values' => $values]), $types, true);
    expect($preview->complete)->toBeTrue()
        ->and($preview->records[0]['values'])->toBe($values);

    [$id] = $this->journal->apply($preview->report(), $preview->digest());
    $entry = Entry::findOrFail($id);
    expect($entry->values)->toBe(['summary' => 'First summary', 'sort_order' => 7])
        ->and($entry->slug)->toBe('first')
        ->and($entry->status)->toBe('draft');

    $csv = "entry_type,source_type,source_id,title,slug,values_json\ncatalogue,article,42,Updated,first,\"{\"\"summary\"\":\"\"Updated summary\"\"}\"\n";
    $changed = $input->preview('csv', 'catalogue', $csv, $types, true);
    expect($changed->complete)->toBeTrue()
        ->and($this->journal->apply($changed->report(), $changed->digest()))->toBe([$id])
        ->and($entry->fresh()->values)->toBe(['summary' => 'Updated summary', 'sort_order' => 7]);
});

it('previews offline WordPress taxonomy from a read-only source snapshot', function (): void {
    $category = EntryType::create(['handle' => 'category', 'name' => 'Category', 'plural_name' => 'Categories']);
    $storage = FieldStorage::create([
        'handle' => 'categories', 'type' => 'relation', 'settings' => ['targetTypes' => ['category']],
        'pii_class' => 'none', 'cardinality' => 2,
    ]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Categories']);
    $parent = FieldStorage::create([
        'handle' => 'parent_category', 'type' => 'relation', 'settings' => ['targetTypes' => ['category']],
        'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create(['entry_type_id' => $category->id, 'field_storage_id' => $parent->id, 'label' => 'Parent']);

    $name = 'wordpress_taxonomy_fixture';
    config()->set('database.connections.'.$name, config('database.connections.'.DB::getDefaultConnection()));
    $source = DB::connection($name);
    $prefix = 'wp_'.bin2hex(random_bytes(5)).'_';
    $created = [];
    $temporary = sys_get_temp_dir().'/kitsune-offline-taxonomy-'.bin2hex(random_bytes(8));
    mkdir($temporary, 0700);
    try {
        $definitions = [
            'options' => 'option_name VARCHAR(191) PRIMARY KEY, option_value TEXT NOT NULL',
            'posts' => 'ID BIGINT UNSIGNED PRIMARY KEY, post_type VARCHAR(20), post_status VARCHAR(20), post_parent BIGINT UNSIGNED, post_name VARCHAR(200), post_title TEXT, post_date_gmt DATETIME, post_content TEXT',
            'postmeta' => 'meta_id BIGINT UNSIGNED PRIMARY KEY, post_id BIGINT UNSIGNED, meta_key VARCHAR(255), meta_value TEXT',
            'terms' => 'term_id BIGINT UNSIGNED PRIMARY KEY, name VARCHAR(200), slug VARCHAR(200)',
            'term_taxonomy' => 'term_taxonomy_id BIGINT UNSIGNED PRIMARY KEY, term_id BIGINT UNSIGNED, taxonomy VARCHAR(32), parent BIGINT UNSIGNED, UNIQUE KEY term_id_taxonomy (term_id, taxonomy)',
            'term_relationships' => 'object_id BIGINT UNSIGNED, term_taxonomy_id BIGINT UNSIGNED, term_order INT, PRIMARY KEY (object_id, term_taxonomy_id)',
        ];
        foreach ($definitions as $table => $columns) {
            $source->statement("CREATE TABLE `{$prefix}{$table}` ({$columns}) ENGINE=InnoDB");
            $created[] = $table;
        }
        $blog = 'https://fixture.example.test/blog';
        $source->table($prefix.'options')->insert(['option_name' => 'home', 'option_value' => $blog]);
        $source->table($prefix.'posts')->insert([
            'ID' => 20, 'post_type' => 'post', 'post_status' => 'publish', 'post_parent' => 0,
            'post_name' => 'article', 'post_title' => 'Article', 'post_date_gmt' => '2025-01-01 12:00:00', 'post_content' => 'Original',
        ]);
        $source->table($prefix.'postmeta')->insert([
            ['meta_id' => 13, 'post_id' => 20, 'meta_key' => '_plugin_cache', 'meta_value' => 'First value'],
            ['meta_id' => 14, 'post_id' => 20, 'meta_key' => '_plugin_cache', 'meta_value' => 'Second value'],
            ['meta_id' => 15, 'post_id' => 20, 'meta_key' => 'subtitle', 'meta_value' => 'Résumé'],
            ['meta_id' => 16, 'post_id' => 20, 'meta_key' => '_subtitle', 'meta_value' => 'field_subtitle'],
            ['meta_id' => 17, 'post_id' => 99, 'meta_key' => 'subtitle', 'meta_value' => 'Missing post'],
        ]);
        $source->table($prefix.'terms')->insert([
            ['term_id' => 20, 'name' => 'Club', 'slug' => 'club'],
            ['term_id' => 21, 'name' => 'News', 'slug' => 'news'],
            ['term_id' => 22, 'name' => 'Blogroll', 'slug' => 'blogroll'],
        ]);
        $source->table($prefix.'term_taxonomy')->insert([
            ['term_taxonomy_id' => 500, 'term_id' => 20, 'taxonomy' => 'category', 'parent' => 0],
            ['term_taxonomy_id' => 501, 'term_id' => 21, 'taxonomy' => 'category', 'parent' => 20],
            ['term_taxonomy_id' => 502, 'term_id' => 22, 'taxonomy' => 'link_category', 'parent' => 0],
        ]);
        $source->table($prefix.'term_relationships')->insert([
            ['object_id' => 20, 'term_taxonomy_id' => 500, 'term_order' => 5],
            ['object_id' => 20, 'term_taxonomy_id' => 501, 'term_order' => 1],
            ['object_id' => 20, 'term_taxonomy_id' => 502, 'term_order' => 3],
        ]);
        file_put_contents($temporary.'/acf.json', '{"blocked":false,"groups":[]}');
        file_put_contents($temporary.'/taxonomy.json', '{"format":1,"terms":{"category":"parent_category"},"memberships":{"post":{"category":"categories"}}}');
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));
        $preview = static function (array $overrides = []) use ($kernel, $name, $prefix, $blog, $temporary): array {
            $output = new BufferedOutput;
            $status = $kernel->call('kitsune:import-drafts', array_replace([
                'action' => 'preview', 'path' => $temporary.'/acf.json', '--org' => 'home', '--site' => 'home',
                '--source' => 'offline-wordpress-taxonomy', '--format' => 'wordpress-database',
                '--wordpress-blog' => $blog, '--wordpress-connection' => $name, '--wordpress-prefix' => $prefix,
                '--wordpress-taxonomy' => $temporary.'/taxonomy.json',
                '--type' => ['post=catalogue', 'wp.term.category=category'], '--complete' => true,
            ], $overrides), $output);

            return [$status, $output->fetch()];
        };

        [$status, $bytes] = $preview(['--wordpress-taxonomy' => null]);
        expect($status)->toBe(0)->and(ImportPlan::restore($bytes)->records)->toHaveCount(1);
        [$status, $bytes] = $preview(['--wordpress-blog' => $blog.'/wrong']);
        expect($status)->toBe(1)->and($bytes)->toContain('does not match');
        $source->statement("ALTER TABLE `{$prefix}term_relationships` ENGINE=MyISAM");
        [$status, $bytes] = $preview();
        expect($status)->toBe(1)->and($bytes)->toMatch('/consistent InnoDB\s+snapshot/');
        $source->statement("ALTER TABLE `{$prefix}term_relationships` ENGINE=InnoDB");
        [$status, $bytes] = $preview();
        $plan = ImportPlan::restore($bytes);
        expect($status)->toBe(0)->and($plan->complete)->toBeTrue()
            ->and(array_column($plan->sourceNotices, 'code'))->not->toContain('wordpress-taxonomy-links-not-imported')
            ->and($preview()[1])->toBe($bytes)
            ->and($source->getPdo()->inTransaction())->toBeFalse()
            ->and(Entry::count())->toBe(0);
        $writer = $source->getPdo();
        $writer->exec('SET SESSION lock_wait_timeout = 1');
        $checkpoint = new class($source->getConfig(), $writer, $prefix) extends PDO
        {
            public ?int $lockError = null;

            private bool $attempted = false;

            public function __construct(array $config, private PDO $writer, private string $prefix)
            {
                parent::__construct(
                    'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'].';charset=utf8mb4',
                    $config['username'],
                    $config['password'],
                );
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                if (! $this->attempted && str_contains($query, "FROM `{$this->prefix}term_taxonomy` AS tt")) {
                    $this->attempted = true;
                    try {
                        $this->writer->exec("ALTER TABLE `{$this->prefix}terms` ENGINE=MyISAM");
                    } catch (PDOException $failure) {
                        $this->lockError = (int) ($failure->errorInfo[1] ?? 0);
                    }
                }

                return parent::query($query, $fetchMode, ...$fetchModeArgs);
            }
        };
        $reader = app(WordPressDatabaseExport::class);
        $locked = $reader->read($checkpoint, $prefix, $blog, taxonomies: true);
        $projected = $reader->read($checkpoint, $prefix, $blog, taxonomies: true, metadataKeys: [
            'post' => ['subtitle' => true, '_subtitle' => true],
        ]);
        expect($checkpoint->lockError)->toBe(1205)
            ->and($checkpoint->inTransaction())->toBeFalse()
            ->and($checkpoint->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY))->toBeTrue()
            ->and($locked['rows'][0]['memberships'])->toHaveCount(2)
            ->and($locked['rows'][0]['meta']['_plugin_cache'])->toBe(['First value', 'Second value'])
            ->and($projected['rows'][0]['meta'])->toBe(['subtitle' => ['Résumé'], '_subtitle' => ['field_subtitle']])
            ->and($projected['sha256'])->toBe($locked['sha256'])
            ->and($locked['sha256'])->toBe(hash('sha256', json_encode(
                [$prefix, $blog, $locked['rows'], $locked['terms']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            )));
        $writer->exec("ALTER TABLE `{$prefix}terms` ENGINE=MyISAM");
        $writer->exec("ALTER TABLE `{$prefix}terms` ENGINE=InnoDB");

        [$article, $root, $child] = $ids = $this->journal->apply($bytes, $plan->digest());
        expect(Entry::findOrFail($article)->relationState())->toBe([$storage->id => [$child, $root]])
            ->and(Entry::findOrFail($child)->relationState())->toBe([$parent->id => [$root]]);

        $source->table($prefix.'term_relationships')->where('term_taxonomy_id', 501)->delete();
        [$status, $bytes] = $preview();
        $changed = ImportPlan::restore($bytes);
        expect($status)->toBe(0)->and($changed->digest())->not->toBe($plan->digest())
            ->and($this->journal->apply($bytes, $changed->digest()))->toBe($ids)
            ->and(Entry::findOrFail($article)->relationState())->toBe([$storage->id => [$root]])
            ->and(ImportMapping::count())->toBe(3);

        $source->table($prefix.'term_relationships')->insert(['object_id' => 20, 'term_taxonomy_id' => 999, 'term_order' => 0]);
        [$status, $bytes] = $preview();
        expect($status)->toBe(1)->and(ImportPlan::restore($bytes)->findings)->toBe([
            ['position' => 1, 'code' => 'wordpress-finding-taxonomy-relationship-target-unavailable', 'source_id' => '20'],
        ]);
        $source->table($prefix.'term_relationships')->where('term_taxonomy_id', 999)->delete();

        $source->table($prefix.'term_taxonomy')->where('term_id', 21)->update(['parent' => 99]);
        [$status, $bytes] = $preview();
        expect($status)->toBe(1)->and(ImportPlan::restore($bytes)->findings)->toBe([
            ['position' => 0, 'code' => 'wordpress-taxonomy-parent-unmapped', 'source_id' => '21', 'field' => 'category'],
        ]);
        $source->table($prefix.'term_taxonomy')->where('term_id', 21)->update(['parent' => 20]);

        $source->table($prefix.'term_taxonomy')->insert([
            'term_taxonomy_id' => 503, 'term_id' => 23, 'taxonomy' => 'category', 'parent' => 0,
        ]);
        [$status, $bytes] = $preview();
        $blocked = ImportPlan::restore($bytes);
        expect($status)->toBe(1)->and($blocked->complete)->toBeFalse()
            ->and($blocked->findings)->toBe([
                ['position' => 0, 'code' => 'wordpress-taxonomy-term-unavailable', 'source_id' => '23', 'field' => 'category'],
            ])
            ->and($source->getPdo()->inTransaction())->toBeFalse();

        $source->table($prefix.'term_relationships')->where('term_taxonomy_id', 500)->delete();
        $source->table($prefix.'term_taxonomy')->where('taxonomy', 'category')->delete();
        [$status, $bytes] = $preview();
        $empty = ImportPlan::restore($bytes);
        expect($status)->toBe(0)->and($empty->complete)->toBeTrue()
            ->and($this->journal->apply($bytes, $empty->digest()))->toBe([$article])
            ->and(Entry::findOrFail($article)->relationState())->toBe([])
            ->and(ImportMapping::count())->toBe(3);

        $source->statement("DROP TABLE `{$prefix}term_relationships`");
        array_pop($created);
        [$status, $bytes] = $preview();
        expect($status)->toBe(1)->and($bytes)->toMatch('/missing or\s+unreadable/');
        [$status, $bytes] = $preview(['--wordpress-taxonomy' => null]);
        expect($status)->toBe(0)->and(ImportPlan::restore($bytes)->records)->toHaveCount(1);

        $source->table($prefix.'posts')->insert([
            'ID' => 42, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 20,
            'post_name' => 'article-revision', 'post_title' => 'Article revision',
            'post_date_gmt' => '2025-01-01 13:00:00', 'post_content' => 'Reviewed revision',
        ]);
        [$status, $bytes] = $preview(['--wordpress-taxonomy' => null]);
        expect($status)->toBe(1)->and(array_column(ImportPlan::restore($bytes)->findings, 'source_id'))->toBe(['42']);

        file_put_contents($temporary.'/exclusions.json', json_encode([
            'format' => 1, 'source_key' => 'offline-wordpress-taxonomy', 'source_blog' => $blog, 'table_prefix' => $prefix,
            'rows' => [[
                'source_id' => '42', 'post_type' => 'revision', 'post_status' => 'inherit',
                'content_sha256' => hash('sha256', 'Reviewed revision'),
            ]],
        ], JSON_THROW_ON_ERROR));
        [$status, $bytes] = $preview(['--wordpress-taxonomy' => null, '--wordpress-exclusions' => $temporary.'/exclusions.json']);
        $approvedExclusion = ImportPlan::restore($bytes);
        expect($status)->toBe(0)->and($approvedExclusion->complete)->toBeTrue()
            ->and(array_column($approvedExclusion->records, 'source_id'))->toBe(['20'])
            ->and($approvedExclusion->sourceNotices)->toContain(
                ['position' => 0, 'code' => 'wordpress-reviewed-operational-row-omitted', 'source_id' => '42'],
            )
            ->and($source->table($prefix.'posts')->count())->toBe(2);
    } finally {
        foreach (array_reverse($created) as $table) {
            $source->statement("DROP TABLE `{$prefix}{$table}`");
        }
        DB::purge($name);
        config()->set('database.connections.'.$name, null);
        (new Filesystem)->deleteDirectory($temporary);
    }
})->skip(fn (): bool => ! in_array(env('DB_CONNECTION', 'testing'), ['mysql', 'mariadb'], true), 'Requires an isolated MySQL or MariaDB test service.');

it('imports reviewed WXR bodies and taxonomy and inventories the same former address', function (): void {
    if (! class_exists(XMLReader::class)) {
        $this->markTestSkipped('This import format requires PHP XMLReader.');
    }

    $category = EntryType::create(['handle' => 'category', 'name' => 'Category', 'plural_name' => 'Categories']);
    EntryType::create(['handle' => 'tag', 'name' => 'Tag', 'plural_name' => 'Tags']);
    $relation = static function (EntryType $owner, string $handle, string $target, int $cardinality): int {
        $storage = FieldStorage::create([
            'handle' => $handle, 'type' => 'relation', 'settings' => ['targetTypes' => [$target]],
            'pii_class' => 'none', 'cardinality' => $cardinality,
        ]);
        Field::create(['entry_type_id' => $owner->id, 'field_storage_id' => $storage->id, 'label' => $handle]);

        return $storage->id;
    };
    $parent = $relation($category, 'parent_category', 'category', 1);
    $categories = $relation($this->type, 'categories', 'category', 2);
    $tags = $relation($this->type, 'tags', 'tag', 2);
    $body = FieldStorage::create([
        'handle' => 'source_body', 'type' => 'rich_text', 'settings' => [],
        'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $body->id, 'label' => 'Body']);

    $fixture = <<<'XML'
        <rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/">
          <channel>
            <wp:wxr_version>1.2</wp:wxr_version>
            <wp:base_blog_url>https://fixture.example.test/blog</wp:base_blog_url>
            <wp:category>
              <wp:term_id>20</wp:term_id><wp:category_nicename>club</wp:category_nicename>
              <wp:category_parent></wp:category_parent><wp:cat_name>Club</wp:cat_name>
            </wp:category>
            <wp:category>
              <wp:term_id>21</wp:term_id><wp:category_nicename>news</wp:category_nicename>
              <wp:category_parent>club</wp:category_parent><wp:cat_name>News</wp:cat_name>
            </wp:category>
            <wp:tag>
              <wp:term_id>20</wp:term_id><wp:tag_slug>club</wp:tag_slug><wp:tag_name>Club Tag</wp:tag_name>
            </wp:tag>
            <wp:term>
              <wp:term_id>22</wp:term_id><wp:term_taxonomy>nav_menu</wp:term_taxonomy>
              <wp:term_slug>main-menu</wp:term_slug><wp:term_name>Main Menu</wp:term_name>
            </wp:term>
            <item><title>Article</title><wp:post_id>20</wp:post_id><wp:post_type>post</wp:post_type>
              <wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_name>article</wp:post_name>
              <link>https://fixture.example.test/blog/?p=20</link><wp:post_password></wp:post_password>
              <wp:post_date_gmt>2025-01-01 12:00:00</wp:post_date_gmt>
              <content:encoded><![CDATA[<!-- wp:paragraph --><p>Reviewed body.</p><!-- /wp:paragraph -->]]></content:encoded>
              <category domain="category" nicename="news">News</category>
              <category domain="category" nicename="club">Club</category>
              <category domain="post_tag" nicename="club">Club Tag</category>
              <category domain="post_format" nicename="aside">Aside</category>
            </item>
          </channel>
        </rss>
        XML;

    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $temporary = sys_get_temp_dir().'/kitsune-wxr-taxonomy-'.bin2hex(random_bytes(8));
    mkdir($temporary, 0700);
    $xml = $temporary.'/source.xml';
    $acf = $temporary.'/acf.json';
    $map = $temporary.'/taxonomy.json';
    $mapBytes = '{"format":1,"terms":{"category":"parent_category","post_tag":null},"memberships":{"post":{"category":"categories","post_tag":"tags"}}}';
    try {
        file_put_contents($acf, '{"blocked":false,"groups":[]}');
        file_put_contents($map, $mapBytes);
        $rawPreview = static function (string $source) use ($kernel, $xml, $acf, $map): array {
            file_put_contents($xml, $source);
            $output = new BufferedOutput;
            $exit = $kernel->call('kitsune:import-drafts', [
                'action' => 'preview', 'path' => $xml, '--org' => 'home', '--site' => 'home',
                '--source' => 'taxonomy-fixture', '--format' => 'wxr',
                '--wordpress-blog' => 'https://fixture.example.test/blog', '--acf-schema' => $acf,
                '--wordpress-taxonomy' => $map, '--type' => ['post=catalogue', 'wp.term.category=category', 'wp.term.post_tag=tag'],
                '--wordpress-body' => ['post=source_body'],
                '--complete' => true,
            ], $output);

            return [$exit, $output->fetch()];
        };
        $preview = static function (string $source) use ($rawPreview): array {
            [$exit, $bytes] = $rawPreview($source);

            return [$exit, ImportPlan::restore($bytes)];
        };

        file_put_contents($map, str_replace('"category":"parent_category"', '"catego\u0072y":null,"category":"parent_category"', $mapBytes));
        [$exit, $error] = $rawPreview($fixture);
        expect($exit)->toBe(1)
            ->and($error)->toContain('The WordPress taxonomy map needs valid JSON with unique keys.')
            ->and(Entry::count())->toBe(0);
        file_put_contents($map, $mapBytes);

        [$exit, $missing] = $preview(str_replace('nicename="news"', 'nicename="missing"', $fixture));
        expect($exit)->toBe(1)->and($missing->complete)->toBeFalse()
            ->and(array_column($missing->findings, 'code'))->toContain('wordpress-finding-taxonomy-membership-unmapped');
        [$exit, $brokenParent] = $preview(str_replace('<wp:category_parent>club', '<wp:category_parent>missing', $fixture));
        expect($exit)->toBe(1)->and(array_column($brokenParent->findings, 'code'))->toContain('wordpress-taxonomy-parent-unmapped');
        [$exit, $cycle] = $preview(str_replace('<wp:category_parent></wp:category_parent>', '<wp:category_parent>news</wp:category_parent>', $fixture));
        expect($exit)->toBe(1)->and(array_column($cycle->findings, 'code'))->toContain('wordpress-taxonomy-parent-cycle');

        $tagless = preg_replace('~<wp:tag>.*?</wp:tag>|<category domain="post_tag".*?</category>~s', '', $fixture);
        [$exit, $noDefinitions] = $preview($tagless);
        expect($exit)->toBe(1)->and(array_column($noDefinitions->findings, 'code'))->toContain('wordpress-taxonomy-definitions-unavailable');

        [$exit, $plan] = $preview($fixture);
        expect($exit)->toBe(0)->and($plan->complete)->toBeTrue()
            ->and(array_column($plan->records, 'source_type'))->toBe(['post', 'wp.term.category', 'wp.term.category', 'wp.term.post_tag'])
            ->and($plan->records[0]['values'])->toBe(['source_body' => '<p>Reviewed body.</p>'])
            ->and($plan->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-taxonomy-links-not-imported', 'source_id' => '20'])
            ->and(Entry::count())->toBe(0);

        $addresses = new BufferedOutput;
        $inventoryExit = $kernel->call('kitsune:import-drafts', [
            'action' => 'wordpress-addresses', 'path' => $xml, '--org' => 'home', '--site' => 'home',
            '--source' => 'taxonomy-fixture', '--wordpress-blog' => 'https://fixture.example.test/blog',
            '--type' => ['post=catalogue'],
        ], $addresses);
        expect($inventoryExit)->toBe(0)
            ->and(json_decode($addresses->fetch(), true, flags: JSON_THROW_ON_ERROR))->toBe([
                'source_key' => 'taxonomy-fixture', 'source_blog' => 'https://fixture.example.test/blog',
                'addresses' => [['source_type' => 'post', 'source_id' => '20', 'url' => 'https://fixture.example.test/blog/?p=20']],
            ])->and(Entry::count())->toBe(0);

        $this->context->setSite($this->sibling);
        expect(fn () => $this->journal->apply($plan->report(), $plan->digest()))->toThrow(DomainException::class);
        $this->context->setSite($this->home);
        [$article, $root, $child, $tag] = $ids = $this->journal->apply($plan->report(), $plan->digest());
        $draft = Entry::findOrFail($article);
        expect($draft->relationState())->toBe([$categories => [$child, $root], $tags => [$tag]])
            ->and($draft->values['source_body'])->toBe('<p dir="auto">Reviewed body.</p>')
            ->and(Entry::findOrFail($child)->relationState())->toBe([$parent => [$root]])
            ->and(Entry::query()->pluck('status')->unique()->values()->all())->toBe(['draft'])
            ->and($this->journal->apply($plan->report(), $plan->digest()))->toBe($ids);

        [$exit, $changed] = $preview(str_replace('<category domain="post_tag" nicename="club">Club Tag</category>', '', $fixture));
        expect($exit)->toBe(0)->and($changed->digest())->not->toBe($plan->digest())
            ->and(fn () => $this->journal->apply($changed->report(), $plan->digest()))->toThrow(DomainException::class)
            ->and($this->journal->apply($changed->report(), $changed->digest()))->toBe($ids)
            ->and(Entry::findOrFail($article)->relationState())->toBe([$categories => [$child, $root]])
            ->and(Entry::findOrFail($child)->relationState())->toBe([$parent => [$root]])
            ->and(ImportMapping::count())->toBe(4);

        file_put_contents($map, $mapBytes."\n");
        [$exit, $reformatted] = $preview($fixture);
        $snapshot = static fn (ImportPlan $plan): string => json_decode($plan->report(), true, flags: JSON_THROW_ON_ERROR)['snapshot_sha256'];
        expect($exit)->toBe(0)->and($snapshot($reformatted))->not->toBe($snapshot($plan));
    } finally {
        (new Filesystem)->deleteDirectory($temporary);
    }
});

it('previews quoted CSV records independently of the PHP regex limits', function (): void {
    $storage = FieldStorage::create([
        'handle' => 'summary', 'type' => 'textarea', 'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create([
        'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Summary',
    ]);
    $header = "source_type,source_id,entry_type,title,slug,values_json\r\n";
    $summary = str_repeat('Printed "book". ', 1500);
    $values = json_encode(['summary' => $summary], JSON_THROW_ON_ERROR);
    $row = 'article,0042,catalogue,"Annual, ""quoted""'."\r\n".'reference",reference,"'
        .str_replace('"', '""', $values)."\"\r\n";
    $preview = fn (string $record) => app(StructuredDraftInput::class)->preview(
        'csv', 'catalogue', $header.$record, ['catalogue' => $this->type->id], true,
    );
    $reference = $preview($row);
    $jit = (string) ini_get('pcre.jit');
    $backtrack = (string) ini_get('pcre.backtrack_limit');

    try {
        expect(ini_set('pcre.jit', '0'))->not->toBeFalse()
            ->and(ini_set('pcre.backtrack_limit', '3000'))->not->toBeFalse();
        $constrained = $preview($row);
        $afterQuote = $preview(str_replace('reference",reference,', 'reference"x,reference,', $row));
        $unclosed = $preview(substr($row, 0, -3));
    } finally {
        ini_set('pcre.backtrack_limit', $backtrack);
        ini_set('pcre.jit', $jit);
    }

    expect($reference->complete)->toBeTrue()
        ->and($constrained->report())->toBe($reference->report())
        ->and($constrained->records[0]['source_id'])->toBe('0042')
        ->and($constrained->records[0]['title'])->toBe("Annual, \"quoted\"\r\nreference")
        ->and($constrained->records[0]['values']['summary'])->toBe($summary)
        ->and($afterQuote->complete)->toBeFalse()
        ->and(array_column($afterQuote->findings, 'position'))->toBe([1])
        ->and($unclosed->complete)->toBeFalse()
        ->and($unclosed->findings)->toBe($afterQuote->findings)
        ->and(Entry::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);
});

it('resolves ordered forward links by typed source ID and resumes atomically after a link receipt fails', function (): void {
    $storage = FieldStorage::create([
        'handle' => 'related_drafts', 'type' => 'relation', 'settings' => ['targetTypes' => ['catalogue']],
        'pii_class' => 'none', 'cardinality' => 2,
    ]);
    Field::create([
        'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Related drafts',
    ]);

    $base = ['entry_type' => 'catalogue', 'source_type' => 'article', 'source_id' => 'parent', 'title' => 'Parent', 'slug' => 'parent'];
    $row = $base + ['links' => ['related_drafts' => [
        ['source_type' => 'review', 'source_id' => '42'],
        ['source_type' => 'article', 'source_id' => '42'],
    ]]];
    $article = array_replace($base, ['source_id' => '42', 'title' => 'Article', 'slug' => 'article']);
    $review = array_replace($base, ['source_type' => 'review', 'source_id' => '42', 'title' => 'Review', 'slug' => 'review']);
    $plan = fn (array $rows) => app(StructuredDraftInput::class)->preview(
        'json', 'catalogue', json_encode($rows, JSON_THROW_ON_ERROR), ['catalogue' => $this->type->id], true,
    );

    $incomplete = $plan([$row, $article]);
    expect($incomplete->findings)->toBe([['position' => 1, 'code' => 'unavailable-relation-target']])
        ->and(fn () => $this->journal->apply($incomplete->report(), $incomplete->digest()))->toThrow(DomainException::class)
        ->and(Entry::count())->toBe(0);

    $complete = $plan([$row, $article, $review]);
    expect($complete->complete)->toBeTrue();

    $refuse = true;
    ImportActionReceipt::creating(static function (ImportActionReceipt $receipt) use (&$refuse): ?bool {
        return $refuse && $receipt->outcome === 'linked' ? false : null;
    });
    expect(fn () => $this->journal->apply($complete->report(), $complete->digest()))->toThrow(RuntimeException::class, 'receipt was refused')
        ->and(Entry::count())->toBe(3)
        ->and(ImportMapping::count())->toBe(3)
        ->and(ImportActionReceipt::count())->toBe(3)
        ->and(Entry::where('slug', 'parent')->firstOrFail()->relationState())->toBe([]);

    $refuse = false;
    [$parent, $articleId, $reviewId] = $this->journal->apply($complete->report(), $complete->digest());
    $entry = Entry::findOrFail($parent);
    $report = $this->journal->executionReport($complete->report(), $complete->digest());
    expect($entry->relationState())->toBe([$storage->id => [$reviewId, $articleId]])
        ->and($report['state'])->toBe('completed')
        ->and(array_column($report['records'], 'outcome'))->toBe(['created', 'created', 'created', 'linked'])
        ->and($this->journal->apply($complete->report(), $complete->digest()))->toBe([$parent, $articleId, $reviewId])
        ->and($this->journal->executionReport($complete->report(), $complete->digest()))->toBe($report);

    $clear = $plan([$base + ['links' => ['related_drafts' => []]]]);
    expect($clear->complete)->toBeTrue()
        ->and($this->journal->apply($clear->report(), $clear->digest()))->toBe([$parent])
        ->and($entry->fresh()->relationState())->toBe([]);
});

it('requires a fresh approval when a destination field changes without changing the source bytes', function (): void {
    $storage = FieldStorage::create([
        'handle' => 'summary', 'type' => 'text', 'pii_class' => 'none', 'cardinality' => 1,
    ]);
    $field = Field::create([
        'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Summary',
    ]);
    $input = app(StructuredDraftInput::class);
    $bytes = '[{"entry_type":"catalogue","source_type":"article","source_id":"42","title":"Draft","slug":"draft","values":{"summary":"Present either way"}}]';
    $mapping = ['catalogue' => $this->type->id];
    $original = $input->preview('json', 'catalogue', $bytes, $mapping, true);
    expect($original->complete)->toBeTrue();

    $field->update(['is_required' => true]);
    expect(fn () => $this->journal->apply($original->report(), $original->digest()))
        ->toThrow(DomainException::class, 'destination schema changed')
        ->and(Entry::count())->toBe(0)
        ->and(ImportExecution::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);

    $revised = $input->preview('json', 'catalogue', $bytes, $mapping, true);
    expect($revised->complete)->toBeTrue()
        ->and($revised->records)->toBe($original->records)
        ->and($revised->schemaDigest)->not->toBe($original->schemaDigest)
        ->and($revised->digest())->not->toBe($original->digest());
    $committed = $this->journal->apply($revised->report(), $revised->digest());
    $field->update(['is_required' => false]);
    expect($committed)->toHaveCount(1)
        ->and($this->journal->apply($revised->report(), $revised->digest()))->toBe($committed)
        ->and(ImportActionReceipt::count())->toBe(1);
});

it('keeps committed receipts and holds pending actions after a schema edit', function (array $slugs, array $outcomes): void {
    $storage = FieldStorage::create([
        'handle' => 'summary', 'type' => 'text', 'pii_class' => 'none', 'cardinality' => 1,
    ]);
    $field = Field::create([
        'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Summary',
    ]);
    $relation = FieldStorage::create([
        'handle' => 'related_drafts', 'type' => 'relation', 'cardinality' => 1, 'pii_class' => 'none',
    ]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $relation->id, 'label' => 'Related drafts']);
    $base = [
        'entry_type' => 'catalogue', 'source_type' => 'article', 'source_id' => '1',
        'title' => 'First', 'slug' => 'first', 'values' => ['summary' => 'Present either way'],
    ];
    $first = $base + ['links' => ['related_drafts' => [['source_type' => 'article', 'source_id' => '2']]]];
    $second = array_replace($base, ['source_id' => '2', 'title' => 'Second', 'slug' => 'second']);
    $bytes = json_encode([$first, $second], JSON_THROW_ON_ERROR);
    $plan = app(StructuredDraftInput::class)->preview('json', 'catalogue', $bytes, ['catalogue' => $this->type->id], true);
    expect($plan->complete)->toBeTrue();

    ImportActionReceipt::created(static function (ImportActionReceipt $receipt) use ($field, $slugs): void {
        if ($receipt->position === count($slugs)) {
            $field->update(['is_required' => true]);
        }
    });

    expect(fn () => $this->journal->apply($plan->report(), $plan->digest()))
        ->toThrow(DomainException::class, 'destination schema changed')
        ->and(Entry::orderBy('id')->pluck('slug')->all())->toBe($slugs)
        ->and(Entry::where('slug', 'first')->firstOrFail()->relationState())->toBe([])
        ->and(ImportMapping::count())->toBe(count($slugs))
        ->and(ImportActionReceipt::count())->toBe(count($slugs));

    $status = $this->journal->executionReport($plan->report(), $plan->digest());
    expect($status['state'])->toBe('active')
        ->and(array_column($status['records'], 'outcome'))->toBe($outcomes);
})->with([
    'before the next draft' => [['first'], ['created', 'pending', 'pending']],
    'before linking drafts' => [['first', 'second'], ['created', 'created', 'pending']],
]);

it('plans former addresses from committed import identities and holds unroutable paths', function (): void {
    $theme = sys_get_temp_dir().'/kitsune-import-redirect-theme-'.bin2hex(random_bytes(8));
    mkdir($theme.'/journal', 0700, true);
    file_put_contents($theme.'/journal/theme.json', '{"entry_types":["catalogue"]}');
    file_put_contents($theme.'/journal/home.blade.php', 'Home');
    file_put_contents($theme.'/journal/entry.blade.php', 'Entry {{ $entry->title }}');
    app()->instance(ThemeRegistry::class, new ThemeRegistry($theme));

    try {
        $this->home->update(['base_url' => 'https://example.test/news', 'theme' => 'journal']);
        $this->context->setSite($this->home);
        Route::get('/news/post/owned', fn () => 'Host')->name('host-owned');
        Route::get('/news/2025/06/claimed', fn () => 'Host')->name('host-dated');
        Route::fallback(function (Request $request, Context $context, PublicThemePage $theme) {
            return $context->site() === null ? abort(404) : ($theme->render($request, $context->site(), 'site.home') ?? abort(404));
        })->middleware([ResolveSiteFromRequest::class, SetSiteLocale::class])->name('site.home');
        $plan = $this->journal->preview('wordpress-fixture', 'wordpress:direct:v1', hash('sha256', 'source'), [
            journalFixtureDraft($this->type, 'story', 'post', '100'),
            journalFixtureDraft($this->type, 'about', 'page', '101'),
            journalFixtureDraft($this->type, 'first-lesson', 'lesson_item', '102'),
        ], true, sourceAddress: 'https://example.test/news');
        $input = [
            'source_key' => 'wordpress-fixture',
            'source_blog' => 'https://example.test/news',
            'addresses' => array_map(static fn (string $url): array => ['source_type' => 'post', 'source_id' => '100', 'url' => $url], [
                'https://example.test/news/post/old',
                'https://example.test/news/catalogue/story',
                'https://example.test/news/2025/01/story',
                'https://external.example.test/news/?p=100',
                'https://example.test/news-archive/post/story',
                'https://example.test/news/post/owned',
                'https://EXAMPLE.test:443/news/post/duplicate/',
                'https://example.test/news/post/duplicate',
                'https://example.test/news/?p=100',
                'https://example.test/news/?p=102',
                'https://example.test/news/2025/05/repeated/',
                'https://example.test/news/2025/05/repeated',
                'https://example.test/news/2025/06/claimed',
            ]),
        ];
        $plainAddresses = [
            ['page', '101', 'page_id=101', 'about'],
            ['page', '101', 'page_id=102', null],
            ['page', '101', 'page_id=101&preview=true', null],
            ['post', '100', 'page_id=100', null],
            ['lesson_item', '102', 'post_type=lesson_item&p=102', 'first-lesson'],
            ['lesson_item', '102', 'post_type=other&p=102', null],
            ['lesson_item', '102', 'post_type=lesson_item&p=103', null],
            ['lesson_item', '102', 'post_type=lesson_item&p=102&preview=true', null],
        ];
        $plainOffset = count($input['addresses']);
        foreach ($plainAddresses as [$sourceType, $sourceId, $query]) {
            $input['addresses'][] = ['source_type' => $sourceType, 'source_id' => $sourceId, 'url' => 'https://example.test/news/?'.$query];
        }
        $planner = app(ImportRedirectPlan::class);
        $preview = fn (array $values) => $planner->preview($this->home, $plan->report(), $plan->digest(), json_encode($values, JSON_THROW_ON_ERROR), 'site.home');
        expect(fn () => $preview($input))->toThrow(DomainException::class, 'Finish the approved draft import');
        $ids = $this->journal->apply($plan->report(), $plan->digest());
        $id = $ids[0];
        $unpublished = json_decode($preview($input), true, flags: JSON_THROW_ON_ERROR);
        expect($unpublished['rows'][0]['findings'])->toBe(['destination-unpublished']);
        foreach (array_slice($unpublished['rows'], $plainOffset) as $row) {
            expect($row['findings'])->toContain('destination-unpublished')
                ->and($row['host_route'])->toBeNull();
        }

        foreach ($ids as $entryId) {
            Entry::query()->findOrFail($entryId)->update(['status' => 'published']);
        }
        $report = $preview($input);
        expect($preview($input))->toBe($report);
        file_put_contents($theme.'/import.json', $plan->report());
        file_put_contents($theme.'/inventory.json', json_encode($input, JSON_THROW_ON_ERROR));
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));
        $output = new BufferedOutput;
        expect($kernel->call('kitsune:import-drafts', [
            'action' => 'plan-redirects', 'path' => $theme.'/import.json', '--org' => 'home', '--site' => 'home',
            '--approval' => $plan->digest(), '--redirect-inventory' => $theme.'/inventory.json',
        ], $output))->toBe(0)->and($output->fetch())->toBe($report);
        $read = json_decode($report, true, flags: JSON_THROW_ON_ERROR);
        expect(array_column(array_slice($read['rows'], 0, $plainOffset), 'disposition'))->toBe(['candidate', 'no-op', 'held', 'held', 'held', 'held', 'held', 'held', 'held', 'held', 'held', 'held', 'held'])
            ->and($read['rows'][0]['destination']['entry_id'])->toBe($id)
            ->and($read['rows'][2]['findings'])->toContain('unsupported-former-address')
            ->and($read['rows'][3]['findings'])->toContain('outside-source-origin', 'unsupported-former-address')
            ->and($read['rows'][4]['findings'])->toContain('outside-source-blog-path')
            ->and($read['rows'][5]['findings'])->toContain('former-address-not-owned')
            ->and($read['rows'][6]['findings'])->toContain('duplicate-former-address')
            ->and($read['rows'][7]['findings'])->toContain('duplicate-former-address')
            ->and($read['rows'][2]['host_route'])->toBe([
                'origin' => 'https://example.test', 'request_uri' => '/news/2025/01/story',
                'location' => 'https://example.test/news/catalogue/story',
            ])
            ->and($read['rows'][3]['host_route'])->toBeNull()
            ->and($read['rows'][8]['host_route']['request_uri'])->toBe('/news/?p=100')
            ->and($read['rows'][9]['host_route'])->toBeNull()
            ->and($read['rows'][10]['host_route'])->toBeNull()
            ->and($read['rows'][10]['findings'])->toContain('duplicate-old-request')
            ->and($read['rows'][12]['host_route'])->toBeNull()
            ->and($read['rows'][12]['findings'])->toContain('former-address-not-owned')
            ->and(SiteEntryRedirect::query()->count())->toBe(0)
            ->and(fn () => $preview(array_replace($input, ['source_key' => 'other'])))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $preview(array_replace($input, ['source_blog' => 'https://other.example.test/news'])))->toThrow(InvalidArgumentException::class);

        foreach ($plainAddresses as $position => [, , $query, $destination]) {
            $row = $read['rows'][$plainOffset + $position];
            expect($row['disposition'])->toBe('held')
                ->and($row['findings'])->toContain('unsupported-former-address')
                ->and($row['host_route'])->toBe($destination === null ? null : [
                    'origin' => 'https://example.test',
                    'request_uri' => '/news/?'.$query,
                    'location' => 'https://example.test/news/catalogue/'.$destination,
                ]);
        }

        $apply = static function (string $reviewed, string $digest) use ($kernel, $theme, $plan): array {
            file_put_contents($theme.'/redirects.json', $reviewed);
            $output = new BufferedOutput;
            $exit = $kernel->call('kitsune:import-drafts', [
                'action' => 'apply-redirects', 'path' => $theme.'/import.json', '--org' => 'home', '--site' => 'home',
                '--approval' => $plan->digest(), '--redirect-inventory' => $theme.'/inventory.json',
                '--redirect-report' => $theme.'/redirects.json', '--redirect-approval' => $digest,
            ], $output);

            return [$exit, $output->fetch()];
        };
        expect($apply($report, 'wrong')[0])->toBe(1);
        $inventoryBytes = json_encode($input, JSON_THROW_ON_ERROR);
        $ambiguousInventory = str_replace('"url":', '"u\u0072l":"https://example.test/news/post/unreviewed","url":', $inventoryBytes);
        expect(fn () => $planner->preview($this->home, $plan->report(), $plan->digest(), $ambiguousInventory, 'site.home'))
            ->toThrow(InvalidArgumentException::class, 'The redirect inventory must be valid JSON with unique object keys.');
        file_put_contents($theme.'/inventory.json', $ambiguousInventory);
        [$exit, $refusal] = $apply($report, ImportRedirectPlan::digest($report));
        expect($exit)->toBe(1)
            ->and($refusal)->toContain('The redirect inventory must be valid JSON with unique object keys.')
            ->and(SiteEntryRedirect::query()->count())->toBe(0);

        $changingRoutes = $input;
        $changingRoutes['addresses'][] = ['source_type' => 'post', 'source_id' => '100', 'url' => 'https://example.test/news/post/claimed'];
        $beforeClaim = $preview($changingRoutes);
        file_put_contents($theme.'/inventory.json', json_encode($changingRoutes, JSON_THROW_ON_ERROR));
        Route::get('/news/post/claimed', fn () => 'Host claimed the route');
        expect($apply($beforeClaim, ImportRedirectPlan::digest($beforeClaim))[0])->toBe(1)
            ->and(SiteEntryRedirect::query()->count())->toBe(0);
        file_put_contents($theme.'/inventory.json', json_encode($input, JSON_THROW_ON_ERROR));

        Entry::query()->findOrFail($id)->update(['title' => 'Independently revised']);
        expect($apply($report, ImportRedirectPlan::digest($report))[0])->toBe(1)
            ->and(SiteEntryRedirect::query()->count())->toBe(0);

        $report = $preview($input);
        file_put_contents($theme.'/redirects.json', $report);
        $output = new BufferedOutput;
        expect($kernel->call('kitsune:import-drafts', [
            'action' => 'redirect-digest', 'path' => $theme.'/redirects.json', '--org' => 'home', '--site' => 'home',
        ], $output))->toBe(0);
        $digest = trim($output->fetch());
        expect($digest)->toBe(ImportRedirectPlan::digest($report));

        [$exit, $applied] = $apply($report, $digest);
        expect($exit)->toBe(0, $applied)->and($apply($report, $digest))->toBe([$exit, $applied])
            ->and(SiteEntryRedirect::query()->sole()->target_entry_id)->toBe($id)
            ->and(AuditLog::query()->where('action', 'site.redirect_saved')->count())->toBe(1);
        $this->get('https://example.test/news/post/old')->assertStatus(302)
            ->assertRedirect('/news/catalogue/story')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('https://example.test/news/catalogue/story')->assertOk();

        $this->context->setSite($this->home);
        $this->home->update(['base_url' => 'https://example.test/edition']);
        $oldAddress = array_replace($input, ['addresses' => [$input['addresses'][1]]]);
        $availableReport = $preview($oldAddress);
        $available = json_decode($availableReport, true, flags: JSON_THROW_ON_ERROR)['rows'][0];
        expect($available['host_route']['location'])->toBe('https://example.test/edition/catalogue/story');

        $handoffs = array_replace($input, ['addresses' => [
            array_replace($input['addresses'][1], ['url' => 'https://example.test/news/post/host-reserved']),
            $input['addresses'][2],
            $input['addresses'][8],
        ]]);
        $beforeHostRoute = $preview($handoffs);
        $beforeHostRows = json_decode($beforeHostRoute, true, flags: JSON_THROW_ON_ERROR)['rows'];
        Route::get('/news/post/host-reserved', fn () => 'Host resource')->name('host-reserved');
        $this->get('https://example.test/news/post/host-reserved')->assertOk()->assertSee('Host resource');
        $this->context->setSite($this->home);
        $afterHostRows = json_decode($preview($handoffs), true, flags: JSON_THROW_ON_ERROR)['rows'];
        file_put_contents($theme.'/inventory.json', json_encode($handoffs, JSON_THROW_ON_ERROR));
        expect($afterHostRows[0]['host_route'])->toBeNull()
            ->and($afterHostRows[0]['findings'])->toContain('former-address-not-owned')
            ->and($beforeHostRows[0]['host_route']['request_uri'])->toBe('/news/post/host-reserved')
            ->and($afterHostRows[1]['host_route']['request_uri'])->toBe('/news/2025/01/story')
            ->and($afterHostRows[2]['host_route']['request_uri'])->toBe('/news/?p=100')
            ->and(array_slice($afterHostRows, 1))->toBe(array_slice($beforeHostRows, 1))
            ->and($apply($beforeHostRoute, ImportRedirectPlan::digest($beforeHostRoute))[0])->toBe(1);

        $httpPlan = $this->journal->preview('http-wordpress-fixture', 'wordpress:direct:v1', hash('sha256', 'http-source'), [
            journalFixtureDraft($this->type, 'http-story', 'post', '300'),
        ], true, sourceAddress: 'http://example.test/news');
        [$httpId] = $this->journal->apply($httpPlan->report(), $httpPlan->digest());
        Entry::query()->findOrFail($httpId)->update(['status' => 'published']);
        $httpInventory = [
            'source_key' => 'http-wordpress-fixture',
            'source_blog' => 'http://example.test/news',
            'addresses' => [
                ['source_type' => 'post', 'source_id' => '300', 'url' => 'http://example.test/news/post/host-reserved'],
                ['source_type' => 'post', 'source_id' => '300', 'url' => 'http://example.test/news/post/available'],
            ],
        ];
        $this->get('http://example.test/news/post/host-reserved')->assertOk()->assertSee('Host resource');
        $this->context->setSite($this->home);
        $httpReport = $planner->preview(
            $this->home, $httpPlan->report(), $httpPlan->digest(), json_encode($httpInventory, JSON_THROW_ON_ERROR), 'site.home',
        );
        $httpRows = json_decode($httpReport, true, flags: JSON_THROW_ON_ERROR)['rows'];
        expect($httpRows[0]['findings'])->toContain('old-origin-needs-host-routing', 'former-address-not-owned')
            ->and($httpRows[0]['host_route'])->toBeNull()
            ->and($httpRows[1]['host_route'])->toBe([
                'origin' => 'http://example.test', 'request_uri' => '/news/post/available',
                'location' => 'https://example.test/edition/catalogue/http-story',
            ]);

        $this->sibling->update(['base_url' => 'https://example.test/news', 'theme' => 'journal']);
        $this->context->setSite($this->sibling);
        Entry::create([
            'entry_type_id' => $this->type->id, 'slug' => 'story',
            'title' => 'Sibling edition', 'status' => 'published',
        ]);
        $this->get('https://example.test/news/catalogue/story')->assertOk()->assertSee('Sibling edition');
        $this->context->setSite($this->home);

        $claimed = json_decode($preview($oldAddress), true, flags: JSON_THROW_ON_ERROR)['rows'][0];
        file_put_contents($theme.'/inventory.json', json_encode($oldAddress, JSON_THROW_ON_ERROR));
        expect($claimed['disposition'])->toBe('held')
            ->and($claimed['findings'])->toContain('former-address-not-owned')
            ->and($claimed['host_route'])->toBeNull()
            ->and($apply($availableReport, ImportRedirectPlan::digest($availableReport))[0])->toBe(1)
            ->and(SiteEntryRedirect::query()->sole()->target_entry_id)->toBe($id);
    } finally {
        (new Filesystem)->deleteDirectory($theme);
    }
});

it('plans the selected WordPress rich text field and writes only reviewed draft content', function (): void {
    if (! class_exists(XMLReader::class)) {
        $this->markTestSkipped('This import format requires PHP XMLReader.');
    }

    $storage = FieldStorage::create([
        'handle' => 'source_body', 'type' => 'rich_text', 'settings' => [],
        'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create([
        'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id,
        'label' => 'Body', 'is_required' => false,
    ]);
    $mediaType = EntryType::create([
        'handle' => 'source_asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true,
    ]);
    $relation = FieldStorage::create([
        'handle' => 'illustration', 'type' => 'relation',
        'settings' => ['targetTypes' => ['source_asset']], 'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create([
        'entry_type_id' => $this->type->id, 'field_storage_id' => $relation->id, 'label' => 'Illustration',
    ]);
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $temporary = sys_get_temp_dir().'/kitsune-wordpress-body-'.bin2hex(random_bytes(8));
    mkdir($temporary, 0700);
    $export = $temporary.'/export.xml';
    $acf = $temporary.'/acf.json';
    $report = $temporary.'/plan.json';
    file_put_contents($acf, '{"blocked":false,"groups":[]}');
    $fixture = <<<'XML'
        <rss version="2.0" xmlns:wp="https://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/">
          <channel>
            <wp:wxr_version>1.2</wp:wxr_version>
            <wp:base_blog_url>https://fixture.example.test/blog</wp:base_blog_url>
            <item><title>Article</title><wp:post_id>17</wp:post_id><wp:post_type>post</wp:post_type>
              <wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_name>article</wp:post_name>
              <wp:post_password>PASSWORD</wp:post_password><wp:post_date_gmt>2025-01-01 12:00:00</wp:post_date_gmt>
              <content:encoded><![CDATA[BODY]]></content:encoded>
              POSTMETA
            </item>
            ATTACHMENT
          </channel>
        </rss>
        XML;
    $preview = static function (string $body, string $password = '', array $override = [], string $postMeta = '', string $attachment = '') use ($kernel, $fixture, $export, $acf): array {
        file_put_contents($export, strtr($fixture, [
            'BODY' => $body, 'PASSWORD' => $password, 'POSTMETA' => $postMeta, 'ATTACHMENT' => $attachment,
        ]));
        $output = new BufferedOutput;
        $exit = $kernel->call('kitsune:import-drafts', [
            'action' => 'preview', 'path' => $export, '--org' => 'home', '--site' => 'home',
            '--source' => 'wordpress-body-fixture', '--format' => 'wxr', '--wordpress-blog' => 'https://fixture.example.test/blog',
            '--acf-schema' => $acf, '--type' => ['post=catalogue'], '--wordpress-body' => ['post=source_body'],
            '--complete' => true, ...$override,
        ], $output);

        return [$exit, $output->fetch()];
    };

    try {
        $fullBody = '<!-- wp:paragraph --><p>Copy <strong>with emphasis</strong>.</p><!-- /wp:paragraph -->';
        $normalized = '<p>Copy <strong>with emphasis</strong>.</p>';
        [$status, $bytes] = $preview($fullBody);
        $plan = ImportPlan::restore($bytes);
        expect($status)->toBe(0)->and(Entry::count())->toBe(0)
            ->and($plan->records[0]['values'])->toBe(['source_body' => $normalized])
            ->and(array_column($plan->sourceNotices, 'code'))->toContain('wordpress-body-markup-normalized')
            ->not->toContain('wordpress-body-conversion-not-performed')
            ->and($bytes)->not->toContain('wp:paragraph');

        [$classicStatus, $classicReport] = $preview("First & second.\n\nNext paragraph.\nNew line.");
        expect($classicStatus)->toBe(0)
            ->and(ImportPlan::restore($classicReport)->records[0]['values']['source_body'])
            ->toBe('<p>First &amp; second.</p><p>Next paragraph.<br>New line.</p>');
        $classicMarkup = "<p>Opening.</p>\n\n<!-- Editorial marker --><p>Closing.</p>";
        [$classicMarkupStatus, $classicMarkupBytes] = $preview(
            $classicMarkup,
            postMeta: '<category domain="category" nicename="review-fixture">Review fixture term</category>',
        );
        expect($classicMarkupStatus)->toBe(0)->and(Entry::count())->toBe(0)
            ->and(ImportPlan::restore($classicMarkupBytes)->sourceNotices)->toContain(
                ['position' => 1, 'code' => 'wordpress-body-markup-normalized', 'source_id' => '17', 'field' => 'source_body'],
                ['position' => 1, 'code' => 'wordpress-body-classic-layout-needs-review', 'source_id' => '17', 'field' => 'source_body'],
                ['position' => 1, 'code' => 'wordpress-taxonomy-links-not-imported', 'source_id' => '17'],
            )->and($classicMarkupBytes)->not->toContain('Review fixture term', 'review-fixture');

        [$literalStatus] = $preview('<p>Docs show &lt;img&gt; as text.</p>');
        expect($literalStatus)->toBe(0);

        foreach ([
            '<p>Copy</p><img src="https://fixture.example.test/uploads/photo.jpg">',
            '<!-- wp:embed --><p>https://fixture.example.test/uploads/photo.jpg</p><!-- /wp:embed -->',
            '<div style="background-image:url(https://fixture.example.test/uploads/photo.jpg)">Cover</div>',
            '<p><a href="https://fixture.example.test/wp-content/uploads/photo.jpg">A download</a></p>',
        ] as $mediaBody) {
            [$mediaStatus, $mediaBytes] = $preview($mediaBody);
            expect($mediaStatus)->toBe(1)
                ->and(ImportPlan::restore($mediaBytes)->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-inline-media-needs-rehosting',
                    'source_id' => '17', 'field' => 'source_body',
                ])->and($mediaBytes)->not->toContain('photo.jpg');
        }

        [$protectedStatus, $protectedBytes] = $preview($fullBody, 'fixture-password');
        expect($protectedStatus)->toBe(1)
            ->and(array_column(ImportPlan::restore($protectedBytes)->findings, 'code'))->toContain('wordpress-finding-body-is-password-protected')
            ->and($protectedBytes)->not->toContain('fixture-password', 'with emphasis')
            ->and($preview($fullBody, override: ['--wordpress-body' => ['post=unavailable']])[0])->toBe(1);

        $command = [
            'action' => 'apply', 'path' => $report, '--org' => 'home', '--site' => 'home', '--approval' => $plan->digest(),
        ];
        $drifted = ImportPlan::restore(str_replace($normalized, $fullBody, $bytes));
        file_put_contents($report, $drifted->report());
        expect($kernel->call('kitsune:import-drafts', array_replace($command, ['--approval' => $drifted->digest()])))->toBe(1)
            ->and(Entry::count())->toBe(0)
            ->and(ImportSource::count())->toBe(0);

        file_put_contents($report, $bytes);
        expect($kernel->call('kitsune:import-drafts', $command))->toBe(0);
        $entry = Entry::query()->sole();
        expect($entry->status)->toBe('draft')->and($entry->published_at)->toBeNull()
            ->and($entry->values['source_body'])->toContain('<strong>with emphasis</strong>')
            ->and($kernel->call('kitsune:import-drafts', $command))->toBe(0)
            ->and(Entry::query()->sole()->id)->toBe($entry->id);

        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWQAAAAASUVORK5CYII=', true);
        file_put_contents($temporary.'/photo.png', $image);
        $checksum = hash('sha256', $image);
        $manifest = $temporary.'/media.json';
        file_put_contents($manifest, json_encode([[
            'source_type' => 'attachment', 'source_id' => '40', 'path' => 'photo.png', 'original_name' => 'photo.png',
            'size' => strlen($image), 'sha256' => $checksum, 'entry_type_id' => $mediaType->id,
        ]], JSON_THROW_ON_ERROR));
        file_put_contents($acf, json_encode(['blocked' => false, 'groups' => [[
            'post_types' => ['post'],
            'fields' => [['name' => 'illustration', 'source_key' => 'field_cover', 'required' => false, 'proposed_kind' => 'media-reference']],
        ]]], JSON_THROW_ON_ERROR));

        $postMeta = <<<'XML'
            <wp:postmeta><wp:meta_key>illustration</wp:meta_key><wp:meta_value>40</wp:meta_value></wp:postmeta>
            <wp:postmeta><wp:meta_key>_illustration</wp:meta_key><wp:meta_value>field_cover</wp:meta_value></wp:postmeta>
            XML;
        $attachment = <<<'XML'
            <item><title>Photo</title><wp:post_id>40</wp:post_id><wp:post_type>attachment</wp:post_type>
              <wp:status>inherit</wp:status><wp:post_parent>17</wp:post_parent><wp:post_name>photo</wp:post_name>
              <wp:post_date_gmt>2025-01-01 12:00:00</wp:post_date_gmt><content:encoded></content:encoded>
              <wp:postmeta><wp:meta_key>_wp_attached_file</wp:meta_key><wp:meta_value>photo.png</wp:meta_value></wp:postmeta>
            </item>
            XML;
        $disk = Storage::fake(MediaDisks::PRIVATE);
        [$withMediaStatus, $withMediaBytes] = $preview('<p>Updated copy and a separately approved image.</p>', override: [
            '--media-manifest' => $manifest, '--media-root' => $temporary,
        ], postMeta: $postMeta, attachment: $attachment);
        $withMedia = ImportPlan::restore($withMediaBytes);
        expect($withMedia->findings)->toBe([])
            ->and($withMediaStatus)->toBe(0)->and($withMedia->records[0]['links']['illustration'])->toBe([
                ['source_type' => 'attachment', 'source_id' => '40'],
            ])->and($disk->allFiles())->toBe([]);
        file_put_contents($report, $withMediaBytes);
        $applyMedia = array_replace($command, ['--approval' => $withMedia->digest()]);
        expect($kernel->call('kitsune:import-drafts', array_replace($applyMedia, [
            'action' => 'stage-media', '--media-root' => $temporary,
        ])))->toBe(0)->and($kernel->call('kitsune:import-drafts', $applyMedia))->toBe(0);
        $related = Entry::where('entry_type_id', $mediaType->id)->sole();
        $file = MediaDelivery::fileFor($related);
        expect($file?->visibility)->toBe('private')
            ->and($file?->checksum)->toBe($checksum)
            ->and($related->site_id)->toBe($this->home->id)
            ->and($entry->fresh()->relationState())->toBe([$relation->id => [$related->id]])
            ->and($entry->fresh()->values['source_body'])->toContain('Updated copy');

        file_put_contents($acf, '{"blocked":false,"groups":[]}');
        $url = 'https://fixture.example.test/uploads/photo.png';
        $inlineBody = '<p>Before.</p><!-- wp:image --><figure><img src="'.$url.'" alt="First"><figcaption>Caption</figcaption></figure>'
            .'<!-- /wp:image --><p>Between.</p><img src="'.$url.'" alt="Second">';
        $descriptor = ImportMediaAsset::fromDescriptor(json_decode(file_get_contents($manifest), flags: JSON_THROW_ON_ERROR)[0]);
        $reference = ['url' => $url, 'attachment_id' => '40', 'descriptor_sha256' => $descriptor->descriptorHash()];
        $inventory = $temporary.'/inline.json';
        $reviewed = [
            'source_type' => 'post', 'source_id' => '17', 'body_sha256' => hash('sha256', $inlineBody),
            'relation' => 'illustration', 'images' => [$reference, $reference],
        ];
        $inlineOptions = ['--media-manifest' => $manifest, '--media-root' => $temporary, '--wordpress-inline-media' => $inventory];
        $reviewedInventory = json_encode([$reviewed], JSON_THROW_ON_ERROR);
        file_put_contents($inventory, str_replace('"attachment_id":', '"attachment_\u0069d":"41","attachment_id":', $reviewedInventory));
        [$heldStatus, $heldBytes] = $preview($inlineBody, override: $inlineOptions, attachment: $attachment);
        expect($heldStatus)->toBe(1)
            ->and($heldBytes)->toContain('The WordPress inline image inventory needs valid JSON with unique keys.');

        file_put_contents($inventory, json_encode([array_replace($reviewed, ['images' => [$reference]])], JSON_THROW_ON_ERROR));
        [$heldStatus, $heldBytes] = $preview($inlineBody, override: $inlineOptions, attachment: $attachment);
        expect($heldStatus)->toBe(1)
            ->and(array_column(ImportPlan::restore($heldBytes)->findings, 'code'))
            ->toContain('wordpress-finding-inline-image-inventory-mismatch');
        file_put_contents($inventory, $reviewedInventory);
        [$inlineStatus, $inlineReport] = $preview($inlineBody, override: $inlineOptions, attachment: $attachment);
        $inlinePlan = ImportPlan::restore($inlineReport);
        expect($inlinePlan->findings)->toBe([])
            ->and($inlineStatus)->toBe(0)
            ->and($inlinePlan->records[0]['inline_media'])->toBe([
                ['field' => 'source_body', 'relation' => 'illustration', 'positions' => [0, 0]],
            ])->and($inlinePlan->records[0]['values']['source_body'])
            ->toContain('data-kitsune-media="1"', 'data-kitsune-media="2"', '<p>Caption</p>')
            ->not->toContain($url);
        file_put_contents($report, $inlineReport);
        $applyInline = array_replace($command, ['--approval' => $inlinePlan->digest()]);
        expect($kernel->call('kitsune:import-drafts', array_replace($applyInline, [
            'action' => 'stage-media', '--media-root' => $temporary,
        ])))->toBe(0)->and($kernel->call('kitsune:import-drafts', $applyInline))->toBe(0);
        $updated = $entry->fresh();
        expect($updated->relationState())->toBe([$relation->id => [$related->id]])
            ->and($updated->status)->toBe('draft')
            ->and(substr_count($updated->values['source_body'], 'data-kitsune-media="'.$related->id.'"'))->toBe(2)
            ->and($updated->values['source_body'])->toContain('>Caption</p>')
            ->and($updated->values['source_body'])->not->toContain($url)
            ->and($kernel->call('kitsune:import-drafts', $applyInline))->toBe(0)
            ->and(Entry::where('entry_type_id', $mediaType->id)->count())->toBe(1);

    } finally {
        (new Filesystem)->deleteDirectory($temporary);
    }
});
