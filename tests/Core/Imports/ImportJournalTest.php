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
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Once;
use Illuminate\Validation\ValidationException;
use Kitsune\Core\Console\ImportDraftsCommand;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Http\Middleware\SetSiteLocale;
use Kitsune\Core\Http\SiteAddressResolver;
use Kitsune\Core\Imports\DraftSourceProjection;
use Kitsune\Core\Imports\ImportJournal;
use Kitsune\Core\Imports\ImportMediaAsset;
use Kitsune\Core\Imports\ImportPlan;
use Kitsune\Core\Imports\ImportRedirectPlan;
use Kitsune\Core\Imports\ImportSchema;
use Kitsune\Core\Imports\InlineMediaPlacement;
use Kitsune\Core\Imports\MigrationAdapter;
use Kitsune\Core\Imports\MigrationAdapterRegistry;
use Kitsune\Core\Imports\MigrationSnapshot;
use Kitsune\Core\Imports\SourceMediaAsset;
use Kitsune\Core\Imports\SourceReview;
use Kitsune\Core\Imports\StructuredDraftInput;
use Kitsune\Core\Imports\WordPressDatabaseExport;
use Kitsune\Core\Imports\WordPressInlineImages;
use Kitsune\Core\Imports\WordPressRowExclusions;
use Kitsune\Core\Imports\WordPressSourceInput;
use Kitsune\Core\Imports\WordPressTaxonomyMap;
use Kitsune\Core\Imports\WordPressWxrExport;
use Kitsune\Core\Media\InlineMediaPresentation;
use Kitsune\Core\Media\MediaDelivery;
use Kitsune\Core\Media\MediaDisks;
use Kitsune\Core\Models\AuditLog;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\EntryTypeAvailability;
use Kitsune\Core\Models\Field;
use Kitsune\Core\Models\FieldStorage;
use Kitsune\Core\Models\ImportActionReceipt;
use Kitsune\Core\Models\ImportExecution;
use Kitsune\Core\Models\ImportMapping;
use Kitsune\Core\Models\ImportMediaReservation;
use Kitsune\Core\Models\ImportSource;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Models\SiteEntryRedirect;
use Kitsune\Core\Schema\SchemaManager;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Tests\Fixtures\CatalogueFixtureReader;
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

it('preserves empty field objects in a prepared report and its restored actions', function (): void {
    $draft = journalFixtureDraft($this->type) + ['values' => (object) [], 'links' => (object) []];
    $plan = $this->journal->preview('catalogue', 'json:v1', hash('sha256', 'fixture source'), [$draft], true);
    $restored = ImportPlan::restore($plan->report());

    expect($plan->complete)->toBeTrue()
        ->and($plan->report())->toContain('"values":{},"links":{}')
        ->and($restored->records)->toBe($plan->records)
        ->and($restored->digest())->toBe($plan->digest());
});

it('resolves a source entry type through the reviewed map and refuses supplied destination IDs', function (): void {
    $draft = journalFixtureDraft($this->type);
    $sourceRecord = ['entry_type' => 'source-catalogue'] + array_diff_key($draft, ['entry_type_id' => true]);
    $snapshot = hash('sha256', 'source record');
    $reviewedTypes = ['source-catalogue' => $this->type->id];
    $expected = $this->journal->preview('catalogue', 'json:v1', $snapshot, [$draft], true);
    $mapped = $this->journal->preview('catalogue', 'json:v1', $snapshot, [$sourceRecord], true, destinationTypes: $reviewedTypes);
    $unmapped = $this->journal->preview('catalogue', 'json:v1', $snapshot, [$sourceRecord], true, destinationTypes: []);
    $idSupplied = $this->journal->preview(
        'catalogue', 'json:v1', $snapshot, [$sourceRecord + ['entry_type_id' => $this->type->id]], true,
        destinationTypes: $reviewedTypes,
    );

    expect($mapped->complete)->toBeTrue()
        ->and($mapped->report())->toBe($expected->report())
        ->and($unmapped->findings)->toBe([['position' => 1, 'code' => 'invalid-record']])
        ->and($idSupplied->findings)->toBe($unmapped->findings)
        ->and($idSupplied->complete)->toBeFalse()
        ->and(Entry::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);
});

it('refuses an unmapped WordPress taxonomy before requesting the source snapshot', function (): void {
    $taxonomy = WordPressTaxonomyMap::read('{"format":1,"terms":{"category":null},"memberships":{"post":{"category":"topics"}}}');
    $source = static fn (): never => throw new LogicException('The source must stay closed.');
    $input = app(WordPressSourceInput::class);

    expect(fn () => $input->preview(
        'direct', $source, 'catalogue', '{"blocked":false,"groups":[]}', ['post' => $this->type->id],
        true, [], null, taxonomy: $taxonomy,
    ))->toThrow(InvalidArgumentException::class, 'Map each reviewed wp.term taxonomy to an available destination entry type.');
    expect(Entry::count())->toBe(0)->and(ImportSource::count())->toBe(0);
});

it('checks the destination before opening any source snapshot', function (): void {
    $this->context->setOrg($this->foreign->org);

    expect(fn () => $this->journal->readSnapshot(static fn (): never => throw new LogicException('The source must stay closed.')))
        ->toThrow(DomainException::class, 'Select an available destination Site before opening an import source.');
});

it('closes the source snapshot after reading whether the read succeeds or fails', function (bool $readSucceeds, bool $closeSucceeds): void {
    $projection = new DraftSourceProjection('fixture:v1', hash('sha256', 'fixture'), [], [], ['blockers' => [], 'notices' => []], false);
    $snapshot = Mockery::mock(MigrationSnapshot::class);
    $read = $snapshot->shouldReceive('read')->once()->ordered();
    $close = $snapshot->shouldReceive('close')->once()->ordered();
    if ($readSucceeds) {
        $read->andReturn($projection);
    } else {
        $read->andThrow(new RuntimeException('Source read failed.'));
    }
    if (! $closeSucceeds) {
        $close->andThrow(new LogicException('Source close failed.'));
    }
    $run = fn (): DraftSourceProjection => $this->journal->readSnapshot(static fn (): MigrationSnapshot => $snapshot);

    match (true) {
        ! $readSucceeds => expect($run)->toThrow(RuntimeException::class, 'Source read failed.'),
        ! $closeSucceeds => expect($run)->toThrow(LogicException::class, 'Source close failed.'),
        default => expect($run())->toBe($projection),
    };
    expect(Entry::count())->toBe(0)->and(ImportSource::count())->toBe(0);
})->with([[true, true], [true, false], [false, true], [false, false]]);

it('restores the destination when a snapshot changes the active scope', function (): void {
    $projection = new DraftSourceProjection('fixture:v1', hash('sha256', 'fixture'), [], [], ['blockers' => [], 'notices' => []], false);
    $snapshot = Mockery::mock(MigrationSnapshot::class);
    $snapshot->shouldReceive('read')->once()->ordered()->andReturnUsing(function () use ($projection): DraftSourceProjection {
        $this->context->setSite($this->foreign);

        return $projection;
    });
    $snapshot->shouldReceive('close')->once()->ordered();

    expect(fn () => $this->journal->readSnapshot(static fn (): MigrationSnapshot => $snapshot))
        ->toThrow(DomainException::class, 'The import source changed the active destination.');
    expect($this->context->siteId())->toBe($this->home->id)
        ->and($this->context->orgId())->toBe($this->home->org_id)
        ->and(Entry::count())->toBe(0);
});

it('keeps source media separate from destination IDs without changing the manifest descriptor', function (): void {
    $descriptor = ['image', '0042', 'photo.png', 'photo.png', 1, hash('sha256', 'x')];
    $asset = new SourceMediaAsset(...$descriptor);
    expect(property_exists($asset, 'entryTypeId'))->toBeFalse();
    $project = static fn ($media) => new DraftSourceProjection('fixture:v1', hash('sha256', 'fixture'), [], [$media],
        ['blockers' => [], 'notices' => []], true);

    expect(fn () => new DraftSourceProjection('fixture:v1', hash('sha256', 'fixture'), [], [1 => $asset],
        ['blockers' => [], 'notices' => []], true))->toThrow(InvalidArgumentException::class, 'inventory must be a list');

    $old = $project(new ImportMediaAsset(...$descriptor));
    $current = $project($asset);
    expect($current->media[0]->descriptor())->toBe($old->media[0]->descriptor())
        ->and($current->media[0]->entryTypeId)->toBeNull()
        ->and(fn () => $project((object) ['sourceType' => 'image']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $project(new SourceMediaAsset('image', '1', '../photo.png', 'photo.png', 1, hash('sha256', 'x'))))
        ->toThrow(InvalidArgumentException::class);
});

it('previews and replays a host-registered migration adapter with private media', function (): void {
    $root = sys_get_temp_dir().'/kitsune-migration-adapter-'.bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $disk = Storage::fake(MediaDisks::PRIVATE);

    try {
        $path = $root.'/source.fixture';
        $approvalPath = $root.'/approval.json';
        // White and black 1x1 PNGs with valid chunk checksums and equal byte counts.
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGP4/x8AAwAB//wl3FEAAAAASUVORK5CYII=', true);
        $replacement = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGNg+A8AAQIBAEK+vGgAAAAASUVORK5CYII=', true);
        expect($replacement)->not->toBe($image)->and(strlen($replacement))->toBe(strlen($image));
        $card = [
            'id' => '0042', 'title' => 'Fixture device', 'slug' => 'fixture-device', 'image_id' => '17',
            'size' => strlen($image), 'sha256' => hash('sha256', $image), 'complete' => true,
        ];
        $source = json_encode($card, JSON_THROW_ON_ERROR);
        file_put_contents($root.'/photo.png', $image);
        $assetType = EntryType::create(['handle' => 'catalogue_asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true]);
        $storage = FieldStorage::create(['handle' => 'illustration', 'type' => 'relation', 'settings' => ['targetTypes' => [$assetType->handle]],
            'pii_class' => 'none', 'cardinality' => 1]);
        Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Illustration']);

        $opens = 0;
        app(MigrationAdapterRegistry::class)->register('fixture-reader', static function () use (&$opens): MigrationAdapter {
            $opens++;

            return new CatalogueFixtureReader;
        });
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));
        $run = static function (string $action, array $args) use ($kernel, $approvalPath): array {
            $output = new BufferedOutput;
            $status = $kernel->call('kitsune:import-drafts', array_replace([
                'action' => $action, 'path' => $approvalPath, '--org' => 'home', '--site' => 'home',
            ], $args), $output);

            return [$status, $output->fetch()];
        };
        $input = ['path' => $path, '--source' => 'fixture-catalogue', '--format' => 'fixture-reader', '--complete' => true,
            '--type' => ['item=catalogue', 'image=catalogue_asset'], '--media-root' => $root];
        file_put_contents($path, json_encode($card + ['unknown' => 'private-value'], JSON_THROW_ON_ERROR));
        expect($run('preview', array_replace($input, ['--org' => 'other']))[0])->toBe(1)
            ->and($run('preview', array_replace($input, ['--format' => 'fixture-unknown']))[0])->toBe(1)
            ->and($opens)->toBe(0);
        [$invalid, $error] = $run('preview', $input);
        expect($invalid)->toBe(1)->and($error)->toContain('could not read its source')->not->toContain('private-value', $path, '"records"');

        file_put_contents($path, json_encode(array_replace($card, ['complete' => false]), JSON_THROW_ON_ERROR));
        [$held, $incomplete] = $run('preview', $input);
        $blocked = ImportPlan::restore($incomplete);
        file_put_contents($approvalPath, $incomplete);
        expect($held)->toBe(1)->and($blocked->complete)->toBeFalse()
            ->and($blocked->findings)->toBe([['position' => 0, 'code' => 'catalogue-incomplete']])
            ->and($run('apply', ['--approval' => $blocked->digest()])[0])->toBe(1)
            ->and(ImportSource::count())->toBe(0)->and(Entry::count())->toBe(0)->and($disk->allFiles())->toBe([]);

        file_put_contents($path, $source);
        file_put_contents($root.'/photo.png', $replacement);
        [$held, $changed] = $run('preview', $input);
        $mismatch = ImportPlan::restore($changed);
        expect($held)->toBe(1)->and($mismatch->complete)->toBeFalse()
            ->and($mismatch->findings)->toBe([['position' => 2, 'code' => 'unavailable-media-asset']])
            ->and(ImportSource::count())->toBe(0)->and(Entry::count())->toBe(0)->and($disk->allFiles())->toBe([]);

        // The replacement is admissible under its own digest.
        file_put_contents($path, json_encode(array_replace($card, ['sha256' => hash('sha256', $replacement)]), JSON_THROW_ON_ERROR));
        [$status, $other] = $run('preview', $input);
        $alternative = ImportPlan::restore($other);
        expect($status)->toBe(0)->and($alternative->complete)->toBeTrue()
            ->and($alternative->media[0]->sha256)->toBe(hash('sha256', $replacement))
            ->and(ImportSource::count())->toBe(0)->and(Entry::count())->toBe(0)->and($disk->allFiles())->toBe([]);

        file_put_contents($path, $source);
        file_put_contents($root.'/photo.png', $image);
        [$status, $bytes] = $run('preview', $input);
        unlink($path);
        $plan = ImportPlan::restore($bytes);
        expect($status)->toBe(0)->and($opens)->toBe(5)->and($plan->complete)->toBeTrue()
            ->and($plan->media[0]->sha256)->toBe(hash('sha256', $image))
            ->and($plan->sourceAddress)->toBeNull()
            ->and(json_decode($bytes, true, flags: JSON_THROW_ON_ERROR)['snapshot_sha256'])->toBe(hash('sha256', $source))
            ->and($plan->coverage)->toBe(['content', 'media', 'schema', 'former_addresses'])
            ->and($plan->sourceReview?->formerAddresses[0]['source_id'])->toBe('0042')->and($plan->records[0]['source_id'])->toBe('0042')
            ->and($plan->records[0]['title'])->toBe('Fixture device')->and($plan->media[0]->entryTypeId)->toBe($assetType->id)
            ->and($bytes)->toContain('"adapter":"fixture-reader:v1"')->not->toContain($path)
            ->and(Entry::count())->toBe(0)->and($disk->allFiles())->toBe([]);
        file_put_contents($approvalPath, $bytes);
        $approval = ['--approval' => $plan->digest()];
        expect($run('digest', []))->toBe([0, $plan->digest().PHP_EOL]);
        $stage = $approval + ['--media-root' => $root];
        file_put_contents($root.'/photo.png', $replacement);
        [$refused, $reason] = $run('stage-media', $stage);
        [$status, $progress] = $run('status', $approval);
        $pending = json_decode($progress, true, flags: JSON_THROW_ON_ERROR);
        $reservation = ImportMediaReservation::query()->sole();
        expect($reservation->staged)->toBeFalse()->and($reservation->path)->not->toBeNull()
            ->and($reservation->content_sha256)->toBe($card['sha256'])->and($disk->allFiles())->toBe([]);
        [$premature, $message] = $run('apply', $approval);
        expect($refused)->toBe(1)->and($reason)->toContain('differs from the approved bytes')
            ->and($status)->toBe(0)->and($pending['state'])->toBe('active')
            ->and($pending['media'][0]['outcome'])->toBe('pending')
            ->and($premature)->toBe(1)->and($message)->toContain('Stage the approved media')
            ->and(Entry::count())->toBe(0)->and(ImportMapping::count())->toBe(0)->and($disk->allFiles())->toBe([]);

        file_put_contents($root.'/photo.png', $image);
        $staged = $run('stage-media', $stage);
        file_put_contents($root.'/photo.png', $replacement);
        expect($staged[0])->toBe(0)->and($run('stage-media', $stage))->toBe($staged)
            ->and(ImportExecution::count())->toBe(1)->and(ImportMediaReservation::query()->sole()->id)->toBe($reservation->id)
            ->and($reservation->fresh()->staged)->toBeTrue()->and($disk->allFiles())->toBe([$reservation->path])
            ->and($disk->get($reservation->path))->toBe($image);
        $applied = $run('apply', $approval);
        expect($applied[0])->toBe(0)->and($run('apply', $approval))->toBe($applied)->and($opens)->toBe(5);
        [$status, $redirectOutput] = $run('plan-redirects', $approval);
        expect($status)->toBe(1)->and($redirectOutput)->toContain('confirmed source URL');
        $entry = Entry::where('slug', 'fixture-device')->sole();
        $media = Entry::where('entry_type_id', $assetType->id)->sole();
        $file = MediaDelivery::fileFor($media);
        expect($entry->relationState())->toBe([$storage->id => [$media->id]])
            ->and($file->visibility)->toBe('private')->and($disk->get($file->path))->toBe($image)
            ->and(ImportMapping::count())->toBe(2)->and(SiteEntryRedirect::count())->toBe(0)
            ->and(FieldStorage::where('handle', 'illustration')->count())->toBe(1);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
});

it('refuses invalid registered reader media inventories', function (bool $mapped, string $error): void {
    $root = sys_get_temp_dir().'/kitsune-adapter-coverage-'.bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $disk = Storage::fake(MediaDisks::PRIVATE);

    try {
        $path = $root.'/source.fixture';
        file_put_contents($path, 'Partial media inventory');
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWQAAAAASUVORK5CYII=', true);
        file_put_contents($root.'/photo.png', $image);
        $type = EntryType::create(['handle' => 'catalogue_asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true]);
        $asset = $mapped
            ? new ImportMediaAsset('image', '17', 'photo.png', 'photo.png', strlen($image), hash('sha256', $image), $type->id)
            : new SourceMediaAsset('image', '17', 'photo.png', 'photo.png', strlen($image), hash('sha256', $image));
        $projection = new DraftSourceProjection('fixture-reader:v1', hash_file('sha256', $path), [], [$asset], [
            'blockers' => [],
            'notices' => [['position' => 0, 'code' => 'fixture-media-incomplete']],
        ], mediaIncluded: $mapped);
        $snapshot = Mockery::mock(MigrationSnapshot::class);
        $snapshot->shouldReceive('read')->once()->ordered()->andReturn($projection);
        $snapshot->shouldReceive('close')->once()->ordered();
        $adapter = Mockery::mock(MigrationAdapter::class);
        $adapter->shouldReceive('open')->once()->andReturn($snapshot);
        app(MigrationAdapterRegistry::class)->register('fixture-reader', static fn (): MigrationAdapter => $adapter);
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));
        $output = new BufferedOutput;
        $status = $kernel->call('kitsune:import-drafts', [
            'action' => 'preview', 'path' => $path, '--org' => 'home', '--site' => 'home',
            '--source' => 'fixture-catalogue', '--format' => 'fixture-reader', '--type' => ['image=catalogue_asset'],
            '--media-root' => $root, '--complete' => true,
        ], $output);

        expect($status)->toBe(1)->and($output->fetch())->toContain($error)
            ->not->toContain('"coverage"')->and(ImportSource::count())->toBe(0)
            ->and(Entry::count())->toBe(0)->and($disk->allFiles())->toBe([]);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
})->with([
    'omitted coverage' => [false, 'Adapter media descriptors require reviewed media coverage.'],
    'reader supplied a destination ID' => [true, 'Map each adapter media type to an available destination media type.'],
]);

it('binds a registered adapter source URL only when it matches operator confirmation', function (string $confirmation, bool $matched): void {
    $path = tempnam(sys_get_temp_dir(), 'kitsune-adapter-address-');
    $sourceUrl = 'https://fixture.example.test/blog';

    try {
        $adapter = Mockery::mock(MigrationAdapter::class);
        $adapter->shouldReceive('open')->once()->andReturn(new DraftSourceProjection(
            'fixture-reader:v1', hash('sha256', 'source'), [], [], ['blockers' => [], 'notices' => []], false,
            sourceAddress: $sourceUrl, sourceReview: new SourceReview(formerAddresses: []),
        ));
        app(MigrationAdapterRegistry::class)->register('fixture-reader', static fn (): MigrationAdapter => $adapter);
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));
        $output = new BufferedOutput;
        $input = ['action' => 'preview', 'path' => $path, '--org' => 'home', '--site' => 'home',
            '--source' => 'fixture-catalogue', '--format' => 'fixture-reader', '--complete' => true];
        expect($kernel->call('kitsune:import-drafts', $input + ['--confirm-source-url' => 'https://fixture.example.test/?secret=ignored'], $output))
            ->toBe(1)->and($output->fetch())->not->toContain('secret=ignored');
        $status = $kernel->call('kitsune:import-drafts', $input + ['--confirm-source-url' => $confirmation], $output);
        $bytes = $output->fetch();
        expect($status)->toBe($matched ? 0 : 1)->and(Entry::count())->toBe(0);
        if (! $matched) {
            expect($bytes)->toContain('does not match the migration snapshot')->not->toContain($confirmation, $sourceUrl, '"records"');

            return;
        }

        $plan = ImportPlan::restore($bytes);
        expect($plan->sourceAddress)->toBe($sourceUrl);
        $this->journal->apply($bytes, $plan->digest());
        $redirects = app(ImportRedirectPlan::class)->preview($this->home, $bytes, $plan->digest(), null, 'site.home');
        expect(json_decode($redirects, true, flags: JSON_THROW_ON_ERROR)['source_blog'])->toBe($sourceUrl);
    } finally {
        unlink($path);
    }
})->with([
    'matching URL' => ['https://fixture.example.test/blog', true],
    'different URL' => ['https://fixture.example.test/other', false],
]);

it('binds absent, reviewed empty and incomplete review sections to distinct draft approvals', function (): void {
    $draft = journalFixtureDraft($this->type);
    $sha = hash('sha256', 'source');
    $absent = $this->journal->preview('catalogue', 'json:v1', $sha, [$draft], true);
    $empty = $this->journal->preview('catalogue', 'json:v1', $sha, [$draft], true, sourceReview: new SourceReview(schema: []));
    $incomplete = $this->journal->preview('catalogue', 'json:v1', $sha, [$draft], true, sourceReview: new SourceReview(
        schema: [], schemaLimitation: 'source-schema-incomplete',
    ));
    expect($absent->report())->toStartWith('{"version":2,')->and($absent->coverage)->toBe(['content'])
        ->and(ImportPlan::restore($absent->report())->digest())->toBe($absent->digest())
        ->and($empty->report())->toStartWith('{"version":3,')->and($empty->coverage)->toBe(['content', 'schema'])
        ->and(ImportPlan::restore($empty->report())->sourceReview?->schema)->toBe([])
        ->and($incomplete->coverage)->toBe(['content'])
        ->and(ImportPlan::restore($incomplete->report())->sourceReview?->schemaLimitation)->toBe('source-schema-incomplete')
        ->and(array_unique([$absent->digest(), $empty->digest(), $incomplete->digest()]))->toHaveCount(3)
        ->and($empty->records)->toBe($absent->records)->and($incomplete->records)->toBe($absent->records)
        ->and($incomplete->complete)->toBeTrue();
    expect(fn () => $this->journal->apply($empty->report(), $absent->digest()))->toThrow(DomainException::class)
        ->and(Entry::count())->toBe(0);
    $ids = $this->journal->apply($absent->report(), $absent->digest());
    expect($this->journal->apply($absent->report(), $absent->digest()))->toBe($ids);
});

it('rejects malformed source review records and inconsistent coverage', function (): void {
    $valid = new SourceReview(schema: [['source_type' => 'item', 'fields' => [[
        'handle' => 'colour', 'kind' => 'select', 'cardinality' => 1, 'options' => [['value' => 'azure', 'label' => 'Azure']],
    ]]]]);
    $plan = $this->journal->preview('catalogue', 'json:v1', hash('sha256', 'source'), [], true, sourceReview: $valid);
    foreach ([
        str_replace('"coverage":["content","schema"]', '"coverage":["content"]', $plan->report()),
        str_replace('"cardinality":1', '"cardinality":0', $plan->report()),
        str_replace('"version":3', '"version":2', $plan->report()),
        str_replace('"options":[{"value":"azure","label":"Azure"}]', '"options":{"0":{"value":"azure","label":"Azure"}}', $plan->report()),
    ] as $invalid) {
        expect(fn () => ImportPlan::restore($invalid))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => new SourceReview(formerAddresses: [[
        'source_type' => 'item', 'source_id' => '0042', 'url' => 'https://fixture-private-user@fixture.example.test/item',
    ]]))->toThrow(InvalidArgumentException::class);
});

it('compares source schema proposals with the selected Site without writing schema', function (): void {
    $choice = FieldStorage::create(['handle' => 'colour', 'type' => 'select', 'settings' => ['options' => ['0042' => 'Existing']],
        'pii_class' => 'none', 'cardinality' => 1]);
    $field = Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $choice->id, 'label' => 'Colour', 'is_required' => false]);
    $this->context->setSite($this->foreign);
    $foreign = EntryType::create(['org_id' => $this->foreign->org_id, 'handle' => 'foreign_catalogue', 'name' => 'Foreign', 'plural_name' => 'Foreign items']);
    $this->context->setSite($this->home);

    $review = new SourceReview(schema: [
        ['source_type' => 'item', 'fields' => [
            ['handle' => 'colour', 'kind' => 'multi_select', 'cardinality' => 2,
                'options' => [['value' => '0042', 'label' => 'Existing'], ['value' => '42', 'label' => 'Missing']], 'required' => true],
            ['handle' => 'extra', 'kind' => 'unavailable-field-kind', 'cardinality' => 1],
        ]],
        ['source_type' => 'foreign-item', 'fields' => []],
        ['source_type' => 'unmapped-item', 'fields' => []],
    ]);
    DB::enableQueryLog();
    try {
        $plan = $this->journal->preview('catalogue', 'fixture:v1', hash('sha256', 'source'), [], true,
            destinationTypes: ['item' => $this->type->id, 'foreign-item' => $foreign->id], sourceReview: $review);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }
    $expected = [
        ['source_type' => 'item', 'destination_type' => 'catalogue', 'findings' => [], 'fields' => [
            ['handle' => 'colour', 'findings' => ['destination-field-kind-differs', 'destination-field-cardinality-differs',
                'destination-field-requiredness-differs', 'destination-field-options-missing']],
            ['handle' => 'extra', 'findings' => ['unsupported-source-field-kind', 'destination-field-missing']],
        ]],
        ['source_type' => 'foreign-item', 'destination_type' => null, 'findings' => ['destination-type-unavailable'], 'fields' => []],
        ['source_type' => 'unmapped-item', 'destination_type' => null, 'findings' => ['destination-type-unmapped'], 'fields' => []],
    ];
    expect($plan->schemaComparison?->types)->toBe($expected)
        ->and(ImportPlan::restore($plan->report())->schemaComparison?->types)->toBe($expected)
        ->and($plan->report())->not->toContain('foreign_catalogue')
        ->and($queries)->not->toBeEmpty();
    foreach ($queries as $query) {
        expect(strtolower($query['query']))->toStartWith('select');
    }
    foreach ([
        str_replace('"source_type":"item","destination_type"', '"source_type":"other-item","destination_type"', $plan->report()),
        str_replace('"destination-field-options-missing"]', 'null]', $plan->report()),
        str_replace('destination-field-kind-differs', 'destination-field-media-target-unavailable', $plan->report()),
    ] as $invalid) {
        expect(fn () => ImportPlan::restore($invalid))->toThrow(InvalidArgumentException::class);
    }

    $field->update(['is_required' => true]);
    $revised = $this->journal->preview('catalogue', 'fixture:v1', hash('sha256', 'source'), [], true,
        destinationTypes: ['item' => $this->type->id, 'foreign-item' => $foreign->id], sourceReview: $review);
    expect($revised->schemaComparison?->types[0]['fields'][0]['findings'])->not->toContain('destination-field-requiredness-differs')
        ->and($revised->digest())->not->toBe($plan->digest());

    expect($plan->complete)->toBeTrue()->and($this->journal->apply($plan->report(), $plan->digest()))->toBe([])
        ->and(Entry::count())->toBe(0)->and(FieldStorage::count())->toBe(1)
        ->and(FieldStorage::where('handle', 'extra')->exists())->toBeFalse();
});

it('reviews media references against the destination Site even when no image is present', function (): void {
    $asset = EntryType::create([
        'org_id' => $this->home->org_id, 'handle' => 'illustration', 'name' => 'Image', 'plural_name' => 'Images', 'is_media' => true,
    ]);
    EntryTypeAvailability::create([
        'entry_type_id' => $asset->id, 'scope_type' => 'site', 'scope_id' => $this->home->id, 'is_enabled' => false,
    ]);
    $this->context->setSite($this->foreign);
    EntryType::create([
        'org_id' => $this->foreign->org_id, 'handle' => 'foreign_asset', 'name' => 'File', 'plural_name' => 'Files', 'is_media' => true,
    ]);
    $this->context->setSite($this->home);
    $fields = [];
    foreach (['cover' => ['catalogue'], 'artwork' => ['catalogue', 'illustration'], 'logo' => ['foreign_asset'], 'photo' => []] as $handle => $targets) {
        $storage = FieldStorage::create([
            'handle' => $handle, 'type' => 'relation', 'settings' => ['targetTypes' => $targets], 'pii_class' => 'none', 'cardinality' => 1,
        ]);
        Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => $handle, 'is_required' => false]);
        $fields[] = ['name' => $handle, 'source_key' => 'field_'.$handle, 'required' => false, 'proposed_kind' => 'media-reference'];
    }
    $acf = json_encode(['blocked' => false, 'groups' => [['post_types' => ['post'], 'fields' => $fields]]], JSON_THROW_ON_ERROR);
    $preview = fn (): ImportPlan => app(WordPressSourceInput::class)->preview('wxr', [
        'sha256' => hash('sha256', 'no image'), 'blog' => 'https://fixture.example.test',
        'rows' => [[
            'id' => '17', 'type' => 'post', 'status' => 'publish', 'parent' => null,
            'utc' => '2025-01-01 12:00:00', 'content_sha256' => hash('sha256', ''),
            'title' => 'Article', 'slug' => 'article', 'meta' => [],
        ]],
    ], 'optional-image', $acf, ['post' => $this->type->id], true, [], null, reviewSource: true);

    $home = $preview();
    $unavailable = ['destination-field-media-target-unavailable'];
    expect($home->complete)->toBeTrue()
        ->and($home->findings)->toBe([])
        ->and(ImportPlan::restore($home->report())->schemaComparison?->types[0]['fields'])->toBe([
            ['handle' => 'cover', 'findings' => $unavailable],
            ['handle' => 'artwork', 'findings' => $unavailable],
            ['handle' => 'logo', 'findings' => $unavailable],
            ['handle' => 'photo', 'findings' => $unavailable],
        ]);

    // Saved previews from before this advisory keep their exact approval bytes.
    $previous = str_replace('["destination-field-media-target-unavailable"]', '[]', $home->report());
    expect(ImportPlan::restore($previous)->report())->toBe($previous)
        ->and(ImportPlan::restore($previous)->digest())->not->toBe($home->digest());

    $this->context->setSite($this->sibling);
    $sibling = $preview();
    expect(ImportPlan::restore($sibling->report())->schemaComparison?->types[0]['fields'])->toBe([
        ['handle' => 'cover', 'findings' => $unavailable],
        ['handle' => 'artwork', 'findings' => []],
        ['handle' => 'logo', 'findings' => $unavailable],
        ['handle' => 'photo', 'findings' => []],
    ])->and(Entry::count())->toBe(0)->and(ImportSource::count())->toBe(0);
});

it('refuses a built-in, duplicate or invalid migration adapter handle', function (): void {
    $registry = app(MigrationAdapterRegistry::class);
    $factory = static fn (): never => throw new LogicException('Registration must be lazy.');
    $registry->register('fixture-reader', $factory);

    foreach (['fixture-reader', 'json', 'wordpress-database', 'wordpress', '../invalid'] as $handle) {
        expect(fn () => $registry->register($handle, $factory))->toThrow(InvalidArgumentException::class);
    }
    expect($registry->factory('fixture-reader'))->toBe($factory);
});

it('holds a registered reader failure or inconsistent adapter identity before creating the report', function (bool $sourceFails): void {
    $path = tempnam(sys_get_temp_dir(), 'kitsune-adapter-refusal-');
    if ($path === false) {
        throw new RuntimeException('Could not create the adapter input fixture.');
    }

    try {
        $adapter = Mockery::mock(MigrationAdapter::class);
        $open = $adapter->shouldReceive('open')->once();
        if ($sourceFails) {
            $open->andThrow(new InvalidArgumentException('private-source-marker'));
        } else {
            $open->andReturn(new DraftSourceProjection('other-reader:v1', hash('sha256', ''), [], [], ['blockers' => [], 'notices' => []], false));
        }
        app(MigrationAdapterRegistry::class)->register('fixture-reader', static fn (): MigrationAdapter => $adapter);
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));
        $output = new BufferedOutput;
        $status = $kernel->call('kitsune:import-drafts', [
            'action' => 'preview', 'path' => $path, '--org' => 'home', '--site' => 'home',
            '--source' => 'fixture-catalogue', '--format' => 'fixture-reader', '--complete' => true,
        ], $output);

        expect($status)->toBe(1)->and($output->fetch())->toContain($sourceFails
            ? 'The selected migration adapter could not read its source.'
            : 'The migration snapshot needs the registered format and its version.')->not->toContain('private-source-marker', '"records"')
            ->and(ImportSource::count())->toBe(0)->and(Entry::count())->toBe(0);
    } finally {
        unlink($path);
    }
})->with([true, false]);

function previewJournalReader(array $diagnostics, bool $reordered = false, ?array $rows = null): array
{
    $path = tempnam(sys_get_temp_dir(), 'kitsune-adapter-row-finding-');
    if ($path === false) {
        throw new RuntimeException('Could not create the adapter input fixture.');
    }

    try {
        $row = ['source_type' => 'item', 'source_id' => '0042', 'entry_type' => 'item', 'title' => 'Fixture device', 'slug' => 'fixture-device'];
        $rows ??= $reordered ? [1 => $row, 0 => [...$row, 'source_id' => '0043', 'slug' => 'other-device']] : [$row];
        $projection = new DraftSourceProjection('fixture-reader:v1', hash('sha256', 'fixture'), $rows, [], $diagnostics, false);
        $snapshot = Mockery::mock(MigrationSnapshot::class);
        $snapshot->shouldReceive('read')->once()->ordered()->andReturn($projection);
        $snapshot->shouldReceive('close')->once()->ordered();
        $adapter = Mockery::mock(MigrationAdapter::class);
        $adapter->shouldReceive('open')->once()->andReturn($snapshot);
        app(MigrationAdapterRegistry::class)->register('fixture-reader', static fn (): MigrationAdapter => $adapter);
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));
        $output = new BufferedOutput;
        $status = $kernel->call('kitsune:import-drafts', [
            'action' => 'preview', 'path' => $path, '--org' => 'home', '--site' => 'home',
            '--source' => 'fixture-catalogue', '--format' => 'fixture-reader', '--type' => ['item=catalogue'], '--complete' => true,
        ], $output);

        return [$status, $output->fetch()];
    } finally {
        unlink($path);
    }
}

it('reports non-array reader rows without losing the surrounding drafts', function (): void {
    $row = ['source_type' => 'item', 'entry_type' => 'item', 'title' => 'Fixture device'];
    [$status, $output] = previewJournalReader([
        'blockers' => [],
        'notices' => [],
        'row_blockers' => [4 => [['code' => 'fixture-fatal-row']]],
    ], rows: [
        $row + ['source_id' => '0041', 'slug' => 'first'],
        (object) ($row + ['source_id' => 'private-row-marker', 'slug' => 'second']),
        null,
        'private-row-marker',
        $row + ['source_id' => '0045', 'slug' => 'fifth'],
    ]);

    expect($status)->toBe(1)->and($output)->not->toContain('private-row-marker');
    $plan = ImportPlan::restore($output);
    expect($plan->complete)->toBeFalse()
        ->and(array_column($plan->records, 'source_id'))->toBe(['0041', '0045'])
        ->and($plan->findings)->toBe([
            ['position' => 2, 'code' => 'invalid-record'],
            ['position' => 3, 'code' => 'invalid-record'],
            ['position' => 4, 'code' => 'fixture-fatal-row'],
        ]);
    expect(fn () => $this->journal->apply($output, $plan->digest()))
        ->toThrow(DomainException::class, 'The incomplete report requires operator review.')
        ->and(ImportSource::count())->toBe(0)->and(ImportExecution::count())->toBe(0)->and(Entry::count())->toBe(0);
});

it('holds invalid reader rows without losing neighbouring drafts', function (array $extra): void {
    $row = ['source_type' => 'item', 'entry_type' => 'item', 'title' => 'Fixture device'];
    [$status, $output] = previewJournalReader(['blockers' => [], 'notices' => []], rows: [
        $row + ['source_id' => '0041', 'slug' => 'first'],
        [...$row, 'source_id' => '0042', 'slug' => 'second', ...$extra],
        $row + ['source_id' => '0043', 'slug' => 'third'],
    ]);
    $plan = ImportPlan::restore($output);

    expect($status)->toBe(1)->and($plan->complete)->toBeFalse()
        ->and(array_column($plan->records, 'source_id'))->toBe(['0041', '0043'])
        ->and($plan->findings)->toBe([['position' => 2, 'code' => 'invalid-record']]);
    expect(fn () => $this->journal->apply($output, $plan->digest()))
        ->toThrow(DomainException::class, 'The incomplete report requires operator review.')
        ->and(ImportSource::count())->toBe(0)->and(ImportExecution::count())->toBe(0)->and(Entry::count())->toBe(0);
})->with([
    'source identity' => [['source_id' => "bad\xff"]],
    'nested field with a NUL byte' => [['values' => (object) ['description' => ["A\0B"]]]],
    'field key starting with a NUL byte' => [['values' => (object) ["\0a\0b" => 'value']]],
    'field key with a NUL byte' => [['values' => (object) ["bad\0key" => 'value']]],
    'title with a NUL byte' => [['title' => "First\0Last"]],
    'title' => [['title' => "bad\xff"]],
    'field value' => [['values' => (object) ['description' => "bad\xff"]]],
    'non-finite value' => [['values' => (object) ['price' => INF]]],
    'relation identity' => [['links' => (object) ['related' => [(object) ['source_type' => 'item', 'source_id' => "bad\xff"]]]]],
    'destination type' => [['entry_type_id' => 1]],
    'destination revision' => [['expected_revision_id' => 42]],
    'explicit new draft' => [['expected_revision_id' => null]],
]);

it('refuses invalid registered reader row positions before writing a report', function (int|string $position, bool $reordered = false): void {
    [$status, $output] = previewJournalReader([
        'blockers' => [],
        'notices' => [],
        'row_blockers' => [$position => [['code' => 'fixture-fatal-row']]],
    ], $reordered);

    $message = $reordered ? 'The projected import records must be an ordered list.' : 'An import row finding must identify a projected record.';
    expect($status)->toBe(1)->and($output)->toContain($message)
        ->not->toContain('"records"')->and(ImportSource::count())->toBe(0)->and(Entry::count())->toBe(0);
})->with([
    'zero' => [0],
    'past the final row' => [2],
    'non-integer position' => ['1.5'],
    'reordered records' => [1, true],
]);

it('refuses malformed adapter diagnostics before a report can be approved', function (array $diagnostics): void {
    [$status, $output] = previewJournalReader($diagnostics);

    expect($status)->toBe(1)->and($output)->toContain('The import source diagnostics are invalid.')
        ->not->toContain('"records"', 'fixture-fatal-row')
        ->and(ImportSource::count())->toBe(0)->and(ImportExecution::count())->toBe(0)->and(Entry::count())->toBe(0);
})->with([
    'misspelled row blockers' => [['blockers' => [], 'notices' => [], 'row_blocker' => [1 => [['code' => 'fixture-fatal-row']]]]],
    'omitted blockers' => [['notices' => []]],
    'omitted notices' => [['blockers' => []]],
    'null blockers' => [['blockers' => null, 'notices' => []]],
    'sparse notices' => [['blockers' => [], 'notices' => [2 => ['position' => 0, 'code' => 'fixture-limit']]]],
    'scalar blocker' => [['blockers' => ['fixture-fatal-row'], 'notices' => []]],
    'null notice' => [['blockers' => [], 'notices' => [null]]],
    'object notice' => [['blockers' => [], 'notices' => [(object) ['position' => 0, 'code' => 'fixture-limit']]]],
    'non-UTF-8 notice identity' => [['blockers' => [], 'notices' => [['position' => 1, 'code' => 'fixture-limit', 'source_id' => "bad\xff"]]]],
    'row finding with a second identity' => [['blockers' => [], 'notices' => [], 'row_blockers' => [1 => [['code' => 'fixture-fatal-row', 'source_id' => 'other']]]]],
    'null row map' => [['blockers' => [], 'notices' => [], 'row_blockers' => null]],
    'null row findings' => [['blockers' => [], 'notices' => [], 'row_blockers' => [1 => null]]],
    'single finding instead of list' => [['blockers' => [], 'notices' => [], 'row_blockers' => [1 => ['code' => 'fixture-fatal-row']]]],
    'row finding overriding its position' => [['blockers' => [], 'notices' => [], 'row_blockers' => [1 => [['position' => 0, 'code' => 'fixture-fatal-row']]]]],
]);

it('keeps a source notice with its original identity and byte offset through approval and replay', function (): void {
    $notice = ['position' => 1, 'code' => 'fixture-limit', 'source_id' => '0042', 'field' => 'title', 'source_byte_offset' => 0];
    [$status, $output] = previewJournalReader(['blockers' => [], 'notices' => [$notice]]);

    expect($status)->toBe(0)->and(ImportSource::count())->toBe(0)
        ->and(ImportExecution::count())->toBe(0)->and(Entry::count())->toBe(0);

    $plan = ImportPlan::restore($output);
    expect($plan->sourceNotices)->toBe([$notice])->and($plan->report())->toBe($output);

    $this->journal->apply($output, $plan->digest());
    $this->journal->apply($output, $plan->digest());
    expect(Entry::count())->toBe(1)->and(ImportExecution::count())->toBe(1);
});

it('keeps declared adapter blockers and notices regardless of group order', function (): void {
    [$status, $output] = previewJournalReader([
        'notices' => [['position' => 0, 'code' => 'fixture-limit']],
        'row_blockers' => [1 => [['code' => 'fixture-fatal-row', 'field' => 'title']]],
        'blockers' => [],
    ]);
    $plan = ImportPlan::restore($output);

    expect($status)->toBe(1)->and($plan->complete)->toBeFalse()
        ->and($plan->findings)->toBe([['position' => 1, 'code' => 'fixture-fatal-row', 'field' => 'title']])
        ->and($plan->sourceNotices)->toBe([['position' => 0, 'code' => 'fixture-limit']])
        ->and(fn () => $this->journal->apply($output, $plan->digest()))->toThrow(DomainException::class)
        ->and(ImportSource::count())->toBe(0)->and(Entry::count())->toBe(0);
});

it('rejects duplicate members in a reviewed inline image inventory', function (): void {
    $inventory = '[{"source_type":"post","source_id":"17","source_id":"18","body_sha256":"'.str_repeat('a', 64)
        .'","relation":"illustration","images":[]}]';

    expect(fn () => WordPressInlineImages::read($inventory))->toThrow(JsonException::class, 'repeats a member');
});

it('keeps distinct reviewed image positions in source order', function (): void {
    $first = new ImportMediaAsset('attachment', '40', 'uploads/first.png', 'first.png', 1, hash('sha256', 'first'));
    $second = new ImportMediaAsset('attachment', '41', 'uploads/second.png', 'second.png', 1, hash('sha256', 'second'));
    $firstUrl = 'https://fixture.example.test/uploads/first.png';
    $secondUrl = 'https://fixture.example.test/uploads/second.png';
    $body = '<p><img src="'.$firstUrl.'" alt="First"></p><p><img src="'.$secondUrl.'" alt="Second"></p>';
    $reviewed = [
        'source_type' => 'post', 'body_sha256' => hash('sha256', $body), 'relation' => 'illustration',
        'images' => [
            ['url' => $firstUrl, 'attachment_id' => '40', 'descriptor_sha256' => $first->descriptorHash(), 'pairing_basis' => 'url-path'],
            ['url' => $secondUrl, 'attachment_id' => '41', 'descriptor_sha256' => $second->descriptorHash(), 'pairing_basis' => 'url-path'],
        ],
    ];

    $verified = WordPressInlineImages::verify($reviewed, 'post', hash('sha256', $body), ['40' => $first, '41' => $second]);
    expect($verified['positions'])->toBe([0, 1])
        ->and($verified['attachments'])->toBe(['40', '41'])
        ->and($verified['manual_pairing'])->toBeFalse();

    $swapped = $reviewed;
    $swapped['images'][0]['attachment_id'] = '41';
    $swapped['images'][0]['descriptor_sha256'] = $second->descriptorHash();
    expect(fn () => WordPressInlineImages::verify($swapped, 'post', hash('sha256', $body), ['40' => $first, '41' => $second]))
        ->toThrow(DomainException::class, 'URL path does not match its attachment');
    $swapped['images'][0]['pairing_basis'] = 'operator-reviewed';
    expect(WordPressInlineImages::verify($swapped, 'post', hash('sha256', $body), ['40' => $first, '41' => $second])['manual_pairing'])
        ->toBeTrue();

    $slots = InlineMediaPlacement::preview($body, $verified['urls']);
    $applied = InlineMediaPlacement::apply($slots, [101, 202]);
    expect($applied)->toContain('data-kitsune-media="101"', 'data-kitsune-media="202"')
        ->and(strpos($applied, 'data-kitsune-media="101"'))->toBeLessThan(strpos($applied, 'data-kitsune-media="202"'));
    expect(fn () => InlineMediaPlacement::preview($body, [$secondUrl, $firstUrl]))
        ->toThrow(DomainException::class, 'differs from its reviewed source location');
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

it('holds a NUL byte in a draft field before an indexed write', function (): void {
    $storage = FieldStorage::create([
        'handle' => 'summary', 'type' => 'text', 'settings' => ['maxLength' => 64], 'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Summary']);
    // Exercise the jsonb cast on PostgreSQL. DDL would commit the test transaction on MySQL.
    if (DB::connection()->getDriverName() === 'pgsql') {
        $indexed = FieldStorage::create([
            'handle' => 'sku', 'type' => 'text', 'settings' => ['maxLength' => 64],
            'pii_class' => 'none', 'cardinality' => 1, 'is_indexed' => true,
        ]);
        Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $indexed->id, 'label' => 'SKU']);
        app(SchemaManager::class)->index($indexed);
    }

    $row = ['source_type' => 'item', 'entry_type' => 'item', 'title' => 'Fixture device'];
    $rows = [
        $row + ['source_id' => '1', 'slug' => 'first', 'values' => ['summary' => 'A\u0000B']],
        $row + ['source_id' => '2', 'slug' => 'second', 'values' => ['summary' => "A\0B"]],
    ];
    $preview = fn (array $input): ImportPlan => app(StructuredDraftInput::class)->preview(
        'json', 'catalogue', json_encode($input, JSON_THROW_ON_ERROR), ['item' => $this->type->id], true,
    );
    $plan = $preview($rows);
    expect($plan->complete)->toBeFalse()
        ->and($plan->findings)->toBe([['position' => 2, 'code' => 'invalid-record']])
        ->and(array_column($plan->records, 'source_id'))->toBe(['1'])
        ->and(fn () => $this->journal->apply($plan->report(), $plan->digest()))->toThrow(DomainException::class, 'incomplete report')
        ->and(ImportSource::count())->toBe(0)->and(Entry::count())->toBe(0);

    $valid = $preview([$rows[0]]);
    $this->journal->apply($valid->report(), $valid->digest());
    expect(Entry::query()->sole()->values['summary'])->toBe('A\u0000B');
});

it('refuses a NUL byte in a later approved field before writing earlier records', function (): void {
    $first = journalFixtureDraft($this->type) + ['expected_revision_id' => null];
    $second = journalFixtureDraft($this->type, 'second', sourceId: '43') + [
        'expected_revision_id' => null, 'values' => (object) ['summary' => ['valid', "A\0B"]],
    ];
    $report = draftImportReport($this->home, $this->type, [$first, $second]);
    $digest = ImportPlan::restore($report)->digest();
    $withMedia = json_decode($report, false, flags: JSON_THROW_ON_ERROR);
    $withMedia->media = [(new ImportMediaAsset('image', '1', 'file.png', 'file.png', 1, hash('sha256', 'x')))->descriptor()];
    $mediaReport = json_encode($withMedia, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $mediaDigest = ImportPlan::restore($mediaReport)->digest();

    expect($this->journal->executionReport($report, $digest)['state'])->toBe('not-started')
        ->and(fn () => $this->journal->apply($report, $digest))->toThrow(DomainException::class, 'NUL byte')
        ->and(fn () => $this->journal->stageMedia($mediaReport, $mediaDigest, '/unused'))->toThrow(DomainException::class, 'NUL byte')
        ->and(ImportMediaReservation::count())->toBe(0)
        ->and(Entry::count())->toBe(0)->and(ImportExecution::count())->toBe(0)->and(ImportSource::count())->toBe(0);
});

it('keeps old reports with a NUL byte in a title readable but refuses writes before starting', function (): void {
    $first = journalFixtureDraft($this->type) + ['expected_revision_id' => null];
    $second = ['title' => "First\0Last"] + journalFixtureDraft($this->type, 'second', sourceId: '43') + ['expected_revision_id' => null];
    $report = draftImportReport($this->home, $this->type, [$first, $second]);
    $digest = ImportPlan::restore($report)->digest();

    expect($this->journal->executionReport($report, $digest)['state'])->toBe('not-started')
        ->and(fn () => $this->journal->apply($report, $digest))->toThrow(DomainException::class, 'NUL byte')
        ->and(Entry::count())->toBe(0)->and(ImportExecution::count())->toBe(0)->and(ImportSource::count())->toBe(0);
});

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
    $legacy = ImportPlan::restore($report);
    $digest = $legacy->digest();
    $legacyWithEmptyMedia = substr($report, 0, -1).',"media":[]}';
    $changed = draftImportReport($this->home, $this->type, [array_replace($record, ['title' => 'Other'])]);
    $incomplete = draftImportReport($this->home, $this->type, [$record], false);
    $malformed = draftImportReport($this->home, $this->type, [$record, ['source_type' => 'article']]);
    $duplicate = draftImportReport($this->home, $this->type, [$record, $record]);

    expect($legacy->coverage)->toBeNull()
        ->and($digest)->toBe(hash('sha256', "kitsune.draft-import.v1\0".$report))
        ->and(ImportPlan::restore($legacyWithEmptyMedia)->digest())
        ->toBe(hash('sha256', "kitsune.draft-import.v1\0".$legacyWithEmptyMedia))
        ->and(fn () => $this->journal->apply($changed, $digest))->toThrow(DomainException::class, 'differs from the approved')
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
    $heldJson = $input->preview('json', 'catalogue', $json, $types, true);
    expect($heldJson->complete)->toBeFalse()
        ->and($heldJson->findings)->toBe([['position' => 0, 'code' => 'structured-invalid-json-document']]);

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

it('keeps valid structured approval bytes identical to the shared journal', function (): void {
    $draft = journalFixtureDraft($this->type, 'first');
    foreach ([
        'json' => '[{"source_type":"article","source_id":"42","entry_type":"catalogue","title":"First","slug":"first"}]',
        'csv' => "source_type,source_id,entry_type,title,slug\narticle,42,catalogue,First,first\n",
    ] as $format => $bytes) {
        $sourceKey = 'catalogue-'.$format;
        $parsed = app(StructuredDraftInput::class)->preview($format, $sourceKey, $bytes, ['catalogue' => $this->type->id], true);
        $direct = $this->journal->preview($sourceKey, $format.':v1', hash('sha256', $bytes), [$draft], true);
        expect($parsed->report())->toBe($direct->report())
            ->and($parsed->digest())->toBe($direct->digest());
    }
});

it('summarizes held and legacy reports only for the selected Site', function (): void {
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-import-summary-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate an import report.');
    }
    $invoke = static function (string $action = 'summarize', string $org = 'home', string $site = 'home') use ($kernel, $path): array {
        $output = new BufferedOutput;
        $status = $kernel->call('kitsune:import-drafts', [
            'action' => $action, 'path' => $path, '--org' => $org, '--site' => $site,
        ], $output);

        return [$status, $output->fetch()];
    };

    try {
        $draft = journalFixtureDraft($this->type, 'first');
        $held = $this->journal->preview('summary', 'fixture:v1', hash('sha256', 'held'), [
            $draft, journalFixtureDraft($this->type, 'first', 'article', '43'),
        ], true, sourceDiagnostics: ['blockers' => [], 'notices' => [['position' => 0, 'code' => 'fixture-review-notice']]],
            sourceReview: new SourceReview(
                schema: [['source_type' => 'article', 'fields' => [['handle' => 'caption', 'kind' => 'text', 'cardinality' => 1]]]],
                formerAddresses: [], schemaLimitation: 'fixture-schema-incomplete',
            ));
        file_put_contents($path, $held->report());

        [$status, $json] = $invoke();
        [$siblingStatus, $siblingError] = $invoke(site: 'sibling');
        [$foreignStatus, $foreignError] = $invoke(org: 'other', site: 'foreign');
        expect($status)->toBe(0)
            ->and(json_decode($json, true, flags: JSON_THROW_ON_ERROR))->toBe([
                'complete' => false, 'coverage' => ['content', 'former_addresses'], 'record_count' => 1,
                'media_count' => 0, 'blocking_finding_count' => 1, 'source_notice_count' => 1,
                'source_review' => [
                    'schema' => ['state' => 'incomplete', 'finding' => 'fixture-schema-incomplete', 'observation_count' => 1],
                    'former_addresses' => ['state' => 'reviewed', 'observation_count' => 0],
                ],
            ])
            ->and($siblingStatus)->toBe(1)
            ->and($siblingError)->toContain('The import report does not belong to the selected Org and Site.')
            ->and($foreignStatus)->toBe(1)
            ->and($foreignError)->toContain('The import report does not belong to the selected Org and Site.')
            ->and($invoke('digest')[0])->toBe(1)
            ->and(file_get_contents($path))->toBe($held->report());

        $ordinary = $this->journal->preview('summary', 'fixture:v1', hash('sha256', 'clean'), [$draft], true);
        file_put_contents($path, $ordinary->report());
        [$status, $json] = $invoke();
        expect($status)->toBe(0)
            ->and(json_decode($json, true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
                'complete' => true, 'coverage' => ['content'], 'record_count' => 1, 'source_review' => [],
            ]);

        $legacy = json_decode($ordinary->report(), flags: JSON_THROW_ON_ERROR);
        $legacy->version = 1;
        unset($legacy->coverage);
        $legacyBytes = json_encode($legacy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents($path, $legacyBytes);

        [$status, $json] = $invoke();
        expect($status)->toBe(0)
            ->and(json_decode($json, true, flags: JSON_THROW_ON_ERROR))->toBe([
                'complete' => true, 'coverage' => null, 'record_count' => 1,
                'media_count' => 0, 'blocking_finding_count' => 0, 'source_notice_count' => 0, 'source_review' => [],
            ])
            ->and(trim($invoke('digest')[1]))->toBe(ImportPlan::restore($legacyBytes)->digest())
            ->and(file_get_contents($path))->toBe($legacyBytes)
            ->and(Entry::count())->toBe(0)
            ->and(ImportSource::count())->toBe(0);
    } finally {
        unlink($path);
    }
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
    $firstRevisionId = (int) ImportActionReceipt::query()->sole()->entry_revision_id;
    expect(array_column($progress, 'outcome'))->toBe(['created', 'pending'])
        ->and(array_column($progress, 'entry_id'))->toBe([$firstId, null])
        ->and(array_column($progress, 'revision_id'))->toBe([$firstRevisionId, null])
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

it('refuses a WordPress blog confirmation before opening a registered reader', function (): void {
    $adapter = Mockery::mock(MigrationAdapter::class);
    $adapter->shouldNotReceive('open');
    app(MigrationAdapterRegistry::class)->register('fixture-reader', static fn (): MigrationAdapter => $adapter);
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $output = new BufferedOutput;
    $exit = $kernel->call('kitsune:import-drafts', [
        'action' => 'preview', 'path' => __FILE__, '--org' => 'home', '--site' => 'home',
        '--source' => 'catalogue', '--format' => 'fixture-reader', '--type' => ['stock=catalogue'],
        '--wordpress-blog' => 'https://unconfirmed.example.test',
    ], $output);

    expect($exit)->toBe(1)->and($output->fetch())->toContain('--wordpress-blog')->not->toContain('unconfirmed.example.test');
});

it('rejects WordPress source options the selected action cannot check', function (string $action, string $format, string $option): void {
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-source-options-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate fixture input.');
    }

    try {
        file_put_contents($path, '[{"entry_type":"stock","source_type":"article","source_id":"code","title":"Draft","slug":"draft"}]');
        $output = new BufferedOutput;
        $exit = $kernel->call('kitsune:import-drafts', [
            'action' => $action, 'path' => $path, '--org' => 'home', '--site' => 'home',
            '--source' => 'catalogue', '--format' => $format, '--type' => ['stock=catalogue'], '--complete' => true,
            $option => 'unreviewed-source',
        ], $output);

        expect($exit)->toBe(1)
            ->and($output->fetch())->toContain($option)->not->toContain('unreviewed-source', '"records"')
            ->and(ImportSource::count())->toBe(0)->and(ImportExecution::count())->toBe(0)->and(Entry::count())->toBe(0);
    } finally {
        unlink($path);
    }
})->with([
    ['preview', 'json', '--wordpress-blog'],
    ['preview', 'json', '--wordpress-connection'],
    ['preview', 'json', '--wordpress-prefix'],
    ['preview', 'json', '--acf-schema'],
    ['preview', 'csv', '--wordpress-blog'],
    ['preview', 'wordpress-wxr', '--wordpress-blog'],
    ['preview', 'wordpress-direct', '--wordpress-connection'],
    ['preview', 'wxr', '--wordpress-prefix'],
    ['preview', 'wordpress-database', '--acf-schema'],
    ['wordpress-addresses', 'wxr', '--acf-schema'],
]);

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
    $mediaPath = null;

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
        $preview = ['--source' => 'catalogue', '--format' => 'json', '--type' => ['stock=catalogue'], '--complete' => true];
        [$exit, $bytes] = $run('preview', $preview);
        $contentOnly = ImportPlan::restore($bytes);
        expect($exit)->toBe(0)
            ->and($contentOnly->coverage)->toBe(['content'])
            ->and($this->context->siteId())->toBe($this->sibling->id)
            ->and(Entry::count())->toBe(0);

        $mediaPath = tempnam(sys_get_temp_dir(), 'kitsune-import-media-');
        if ($mediaPath === false) {
            throw new RuntimeException('Could not allocate fixture media inventory.');
        }
        file_put_contents($mediaPath, '[]');
        [$exit, $reviewedBytes] = $run('preview', $preview + ['--media-manifest' => $mediaPath]);
        $reviewed = ImportPlan::restore($reviewedBytes);
        $duplicateEmptyInventory = substr($reviewedBytes, 0, -1).',"media":[]}';
        expect($exit)->toBe(0)
            ->and($reviewed->coverage)->toBe(['content', 'media'])
            ->and($reviewed->media)->toBe([])
            ->and($reviewed->digest())->not->toBe($contentOnly->digest())
            ->and(fn () => ImportPlan::restore(str_replace('"content","media"', '"content","redirects"', $reviewedBytes)))
            ->toThrow(InvalidArgumentException::class, 'report envelope is invalid')
            ->and(fn () => ImportPlan::restore($duplicateEmptyInventory))
            ->toThrow(InvalidArgumentException::class, 'report envelope is invalid')
            ->and($run('preview', $preview + ['--media-manifest' => ''])[0])->toBe(1);

        file_put_contents($path, $bytes);
        [$exit, $digest] = $run('digest');
        $approval = ['--approval' => trim($digest)];
        expect($exit)->toBe(0)
            ->and($approval['--approval'])->toBe(ImportPlan::restore($bytes)->digest())
            ->and($run('status', $approval)[1])->toContain('"state":"not-started"')
            ->and($run('apply', ['--approval' => 'wrong'])[0])->toBe(1)
            ->and($run('apply', $approval + ['--format' => 'wxr', '--wordpress-blog' => 'https://unconfirmed.example.test'])[0])->toBe(1)
            ->and($run('status', $approval)[1])->toContain('"state":"not-started"')
            ->and($run('apply', $approval)[0])->toBe(0)
            ->and($run('status', $approval)[1])->toContain('"state":"completed"', '"outcome":"created"')
            ->and($this->context->siteId())->toBe($this->sibling->id);
    } finally {
        unlink($path);
        if (is_string($mediaPath)) {
            unlink($mediaPath);
        }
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

it('keeps the legacy primary-read guard through reconnects and nested calls', function (): void {
    if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $this->markTestSkipped('The isolated primary and replica fixture requires PDO SQLite.');
    }

    $name = 'import-legacy-read';
    $directory = sys_get_temp_dir().'/kitsune-import-reconnect-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);

    try {
        foreach (['primary', 'replica'] as $value) {
            $pdo = new PDO('sqlite:'.$directory.'/'.$value.'.sqlite');
            $pdo->exec('CREATE TABLE route_probe (value TEXT NOT NULL)');
            $pdo->prepare('INSERT INTO route_probe (value) VALUES (?)')->execute([$value]);
        }

        config(['database.connections.'.$name => [
            'driver' => 'sqlite', 'database' => $directory.'/primary.sqlite', 'prefix' => '',
            'read' => ['database' => $directory.'/replica.sqlite'],
            'write' => ['database' => $directory.'/primary.sqlite'],
        ]]);
        $connection = DB::connection($name);
        $guard = new ReflectionMethod(ImportDraftsCommand::class, 'usingWritePdoFallback');
        $read = static fn (): string => $connection->selectOne('SELECT value FROM route_probe')->value;

        expect($read())->toBe('replica');
        $result = $guard->invoke(null, $connection, function () use ($connection, $guard, $name, $read): int {
            expect($read())->toBe('primary');
            DB::reconnect($name);
            expect($read())->toBe('primary');

            $nested = $guard->invoke(null, $connection, function () use ($read): int {
                expect($read())->toBe('primary');

                return 7;
            });
            expect($nested)->toBe(7)->and($read())->toBe('primary');

            return 8;
        });
        expect($result)->toBe(8)->and($read())->toBe('replica');

        expect(fn () => $guard->invoke(null, $connection, static function (): never {
            throw new RuntimeException('Stopped inside the legacy guard.');
        }))->toThrow(RuntimeException::class, 'Stopped inside the legacy guard.');
        expect($read())->toBe('replica');
    } finally {
        DB::purge($name);
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('refuses conflicting source options on an approved import before starting any writes', function (array $options): void {
    $plan = $this->journal->preview('catalogue', 'json', hash('sha256', 'snapshot'), [journalFixtureDraft($this->type)], true);
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-report-options-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate fixture input.');
    }

    try {
        file_put_contents($path, $plan->report());
        $apply = [
            'action' => 'apply', 'path' => $path, '--org' => 'home', '--site' => 'home', '--approval' => $plan->digest(),
        ];
        $output = new BufferedOutput;
        expect($kernel->call('kitsune:import-drafts', $apply + $options, $output))->toBe(1)
            ->and($output->fetch())->toContain((string) array_key_first($options))->not->toContain('private-marker')
            ->and(ImportSource::count())->toBe(0)
            ->and(ImportExecution::count())->toBe(0)
            ->and(Entry::count())->toBe(0)
            ->and($kernel->call('kitsune:import-drafts', $apply + ['--source' => 'catalogue']))->toBe(0)
            ->and(Entry::count())->toBe(1);
    } finally {
        unlink($path);
    }
})->with([
    'source' => [['--source' => 'private-marker']],
    'reader' => [['--format' => 'csv']],
    'mapping' => [['--type' => ['stock=private-marker']]],
    'completeness' => [['--complete' => true]],
    'inventory' => [['--media-manifest' => 'private-marker.json']],
    'media directory' => [['--media-root' => '/private-marker']],
]);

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
        expect($exit)->toBe(0)
            ->and($wxr->coverage)->toBe(['content', 'media'])
            ->and($wxr->sourceNotices)->toHaveCount(5)
            ->toContain(['position' => 1, 'code' => 'wordpress-parent-link-not-imported', 'source_id' => '17']);
        file_put_contents($path, $bytes);
        $approval = ['--approval' => $wxr->digest()];
        [$exit, $applied] = $run('apply', $approval);
        $destinationId = Entry::query()->sole()->id;
        expect($exit)->toBe(0)
            ->and(json_decode($applied, true, flags: JSON_THROW_ON_ERROR))->toBe([
                'state' => 'completed',
                'records' => [[
                    'position' => 1, 'source_type' => 'post', 'source_id' => '17', 'outcome' => 'created',
                    'entry_id' => $destinationId, 'revision_id' => ImportActionReceipt::query()->sole()->entry_revision_id,
                ]],
            ])
            ->and($run('status', $approval))->toBe([0, $applied]);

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
    $omissions = [
        ['position' => 0, 'code' => 'wordpress-reviewed-operational-row-omitted', 'source_id' => '2'],
        ['position' => 0, 'code' => 'wordpress-reviewed-source-row-omitted', 'source_id' => '3'],
    ];
    expect($approved->complete)->toBeTrue()
        ->and(array_column($approved->records, 'source_id'))->toBe(['1'])
        ->and($approved->sourceNotices)->toContain(...$omissions)
        ->toContain(['position' => 0, 'code' => 'wordpress-body-conversion-not-performed'])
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

    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-reviewed-omissions-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate fixture input.');
    }

    $report = $approved->report();
    $digest = $approved->digest();
    $run = static function (string $action, string $org = 'home', string $site = 'home') use ($kernel, $path, $digest): array {
        $output = new BufferedOutput;
        $exit = $kernel->call('kitsune:import-drafts', [
            'action' => $action, 'path' => $path, '--org' => $org, '--site' => $site,
            ...($action === 'digest' ? [] : ['--approval' => $digest]),
        ], $output);

        return [$exit, $output->fetch()];
    };

    try {
        file_put_contents($path, $report);
        [$exit, $pending] = $run('status');
        expect($exit)->toBe(0)
            ->and(json_decode($pending, true, flags: JSON_THROW_ON_ERROR))->toBe([
                'state' => 'not-started',
                'records' => [[
                    'position' => 1, 'source_type' => 'post', 'source_id' => '1', 'outcome' => 'pending',
                    'entry_id' => null, 'revision_id' => null,
                ]],
                'source_omissions' => $omissions,
            ])
            ->and(ImportExecution::count())->toBe(0)
            ->and($run('digest'))->toBe([0, $digest.PHP_EOL]);

        [$exit, $applied] = $run('apply');
        $entry = Entry::query()->sole();
        expect($exit)->toBe(0)
            ->and($entry->title)->toBe('Published')
            ->and(json_decode($applied, true, flags: JSON_THROW_ON_ERROR))->toBe([
                'state' => 'completed',
                'records' => [[
                    'position' => 1, 'source_type' => 'post', 'source_id' => '1', 'outcome' => 'created',
                    'entry_id' => $entry->id, 'revision_id' => ImportActionReceipt::query()->sole()->entry_revision_id,
                ]],
                'source_omissions' => $omissions,
            ])
            ->and($run('status'))->toBe([0, $applied])
            ->and($run('apply'))->toBe([0, $applied]);

        foreach ([['home', 'sibling'], ['other', 'foreign']] as [$org, $site]) {
            foreach (['apply', 'status'] as $action) {
                [$exit, $refused] = $run($action, $org, $site);
                expect($exit)->toBe(1)
                    ->and($refused)->toContain('The import report belongs to a different Org or Site.')
                    ->not->toContain('source_omissions');
            }
        }

        expect(Entry::query()->sole()->id)->toBe($entry->id)
            ->and(ImportExecution::count())->toBe(1)
            ->and(ImportMapping::count())->toBe(1)
            ->and(ImportActionReceipt::count())->toBe(1)
            ->and(file_get_contents($path))->toBe($report)
            ->and($run('digest'))->toBe([0, $digest.PHP_EOL]);
    } finally {
        unlink($path);
    }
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
        <rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/">
          <channel>
            <wp:wxr_version>1.2</wp:wxr_version>
            <wp:base_blog_url>https://fixture.example.test/blog</wp:base_blog_url>
            <item><title><![CDATA[Café &amp; field notes &amp;amp; labels &#8217;]]></title><wp:post_id>17</wp:post_id><wp:post_type>post</wp:post_type>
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
            ...(in_array($action, ['preview', 'wordpress-addresses'], true) ? [
                '--source' => 'confirmed-blog', '--wordpress-blog' => $blog, '--type' => ['post=catalogue'],
            ] : []),
            ...($action === 'preview' ? ['--format' => 'wxr', '--acf-schema' => $schema, '--complete' => true] : []),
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
        $publicationNotice = ['position' => 0, 'code' => 'wordpress-publication-date-not-imported'];
        expect($exit)->toBe(0)->and($plan->sourceNotices)->toHaveCount(5)
            ->toContain($publicationNotice)
            ->and($plan->records[0]['source_id'])->toBe('17')
            ->and($plan->records[0]['title'])->toBe('Café & field notes &amp; labels ’')
            ->and($plan->sourceAddress)->toBe($blog)
            ->and($bytes)->not->toContain('Original body', '2025-01-01 12:00:00')
            ->and(Entry::count())->toBe(0);

        foreach (['', ' ', '0000-00-00 00:00:00'] as $undated) {
            file_put_contents($xml, str_replace('2025-01-01 12:00:00', $undated, $fixture));
            [$exit, $undatedBytes] = $run($blog);
            $undatedPlan = ImportPlan::restore($undatedBytes);
            expect($exit)->toBe(0)->and($undatedPlan->records)->toBe($plan->records)
                ->and($undatedPlan->sourceNotices)->not->toContain($publicationNotice);
        }

        file_put_contents($xml, str_replace(
            '<![CDATA[Café &amp; field notes &amp;amp; labels &#8217;]]>',
            'Café &amp;amp; field notes <![CDATA[&amp; labels]]>',
            $fixture,
        ));
        [$exit, $mixedBytes] = $run($blog);
        expect($exit)->toBe(0)
            ->and(ImportPlan::restore($mixedBytes)->records[0]['title'])->toBe('Café &amp; field notes & labels');
        file_put_contents($xml, $fixture);

        $former = 'https://fixture.example.test/blog/2025/01/article/';
        file_put_contents($schema, '{"blocked":false,"groups":[{"post_types":["post"],"fields":[{"name":"subtitle","source_key":"field_subtitle","required":false,"proposed_kind":"text"}]}]}');
        [$exit, $reviewBytes] = $run($blog, 'preview', ['--source-review' => true]);
        $review = ImportPlan::restore($reviewBytes);
        expect($exit)->toBe(0)->and($review->records)->toBe($plan->records)
            ->and($review->coverage)->toBe(['content', 'media', 'former_addresses'])
            ->and($review->sourceReview?->schemaLimitation)->toBe('wordpress-schema-acf-only')
            ->and($review->sourceReview?->schema)->toBe([['source_type' => 'post', 'fields' => [[
                'handle' => 'subtitle', 'kind' => 'text', 'cardinality' => 1, 'required' => false, 'source_location' => 'field_subtitle',
            ]]]])
            ->and($review->sourceReview?->formerAddresses)->toBe([['source_type' => 'post', 'source_id' => '17', 'url' => $former]])
            ->and(FieldStorage::where('handle', 'subtitle')->exists())->toBeFalse()
            ->and(Entry::count())->toBe(0)->and(SiteEntryRedirect::count())->toBe(0);

        foreach (['', '<link>https://fixture-login:fixture-password@fixture.example.test/blog/article/</link>'] as $invalid) {
            file_put_contents($xml, str_replace('<link>'.$former.'</link>', $invalid, $fixture));
            [$exit, $incompleteBytes] = $run($blog, 'preview', ['--source-review' => true]);
            $incomplete = ImportPlan::restore($incompleteBytes);
            expect($exit)->toBe(0)->and($incomplete->records)->toBe($plan->records)
                ->and($incomplete->sourceReview?->formerAddresses)->toBe([])
                ->and($incomplete->sourceReview?->addressLimitation)->toBe('wordpress-published-links-incomplete')
                ->and($incomplete->coverage)->toBe(['content', 'media'])
                ->and($incompleteBytes)->not->toContain('fixture-login', 'fixture-password')
                ->and($run($blog, 'wordpress-addresses')[0])->toBe(1);
        }
        file_put_contents($xml, $fixture);
        file_put_contents($schema, '{"blocked":false,"groups":[]}');
        expect($run($blog))->toBe([0, $plan->report()])
            ->and($run($blog, 'preview', ['--source-review' => true, '--format' => 'json'])[0])->toBe(1);

        $creator = '<author:creator xmlns:author="http://purl.org/dc/elements/1.1/"><![CDATA[fixture-post-author]]></author:creator>';
        file_put_contents($xml, str_replace('</item>', $creator.'</item>', $fixture));
        [$exit, $authorBytes] = $run($blog);
        $withAuthor = ImportPlan::restore($authorBytes);
        expect($exit)->toBe(0)
            ->and($withAuthor->records)->toBe($plan->records)
            ->and($withAuthor->sourceNotices)->toBe([...$plan->sourceNotices, ['position' => 0, 'code' => 'wordpress-authorship-not-imported']])
            ->and($withAuthor->digest())->not->toBe($plan->digest())
            ->and($authorBytes)->not->toContain('fixture-post-author')
            ->and(Entry::count())->toBe(0);
        foreach (['<![CDATA[ ]]>', ''] as $blank) {
            file_put_contents($xml, str_replace('</item>', str_replace('<![CDATA[fixture-post-author]]>', $blank, $creator).'</item>', $fixture));
            [$exit, $blankAuthor] = $run($blog);
            expect($exit)->toBe(0)->and(ImportPlan::restore($blankAuthor)->sourceNotices)->toBe($plan->sourceNotices);
        }
        $unmappedAuthor = str_replace(
            ['<wp:post_type>post</wp:post_type>', '</item>'],
            ['<wp:post_type>page</wp:post_type>', $creator.'</item>'],
            $fixture,
        );
        file_put_contents($xml, $unmappedAuthor);
        [$exit, $unmappedBytes] = $run($blog);
        $unmapped = ImportPlan::restore($unmappedBytes);
        expect($exit)->toBe(1)->and($unmapped->records)->toBe([])
            ->and(array_column($unmapped->sourceNotices, 'code'))->not->toContain(
                'wordpress-authorship-not-imported', 'wordpress-publication-date-not-imported',
            )
            ->and($unmappedBytes)->not->toContain('fixture-post-author');
        file_put_contents($xml, $fixture);

        $comments = <<<'XML'
            <wp:comment><wp:comment_author>Fixture Reader</wp:comment_author>
              <wp:comment_author_email>reader@example.test</wp:comment_author_email>
              <wp:comment_content><![CDATA[First fixture comment]]></wp:comment_content>
              <wp:comment_approved>1</wp:comment_approved></wp:comment>
            <wp:comment><wp:comment_content><![CDATA[Pending fixture comment]]></wp:comment_content>
              <wp:comment_approved>0</wp:comment_approved></wp:comment>
            XML;
        file_put_contents($xml, str_replace('</item>', $comments.'</item>', $fixture));
        [$exit, $commentBytes] = $run($blog);
        $withComments = ImportPlan::restore($commentBytes);
        expect($exit)->toBe(0)
            ->and($withComments->records)->toBe($plan->records)
            ->and($withComments->sourceNotices)->toHaveCount(count($plan->sourceNotices) + 1)
            ->and($withComments->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-comments-not-imported', 'source_id' => '17'])
            ->and($withComments->digest())->not->toBe($plan->digest())
            ->and($commentBytes)->not->toContain('Fixture Reader', 'reader@example.test', 'First fixture comment', 'Pending fixture comment')
            ->and(Entry::count())->toBe(0);

        $excerpt = '<wxr:encoded xmlns:wxr="http://wordpress.org/export/1.2/excerpt/"><![CDATA[Native excerpt marker]]></wxr:encoded>';
        file_put_contents($xml, str_replace('</item>', $excerpt.'</item>', $fixture));
        [$exit, $excerptBytes] = $run($blog);
        $withExcerpt = ImportPlan::restore($excerptBytes);
        expect($exit)->toBe(0)
            ->and($withExcerpt->records)->toBe($plan->records)
            ->and($withExcerpt->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-excerpt-not-imported', 'source_id' => '17'])
            ->and($excerptBytes)->not->toContain('Native excerpt marker');

        file_put_contents($xml, str_replace('</item>', str_replace('Native excerpt marker', '', $excerpt).'</item>', $fixture));
        [$exit, $blankExcerpt] = $run($blog);
        expect($exit)->toBe(0)->and(ImportPlan::restore($blankExcerpt)->sourceNotices)->toBe($plan->sourceNotices)
            ->and(Entry::count())->toBe(0);
        file_put_contents($xml, $fixture);

        file_put_contents($xml, str_replace('<wp:post_parent>0', '<wp:post_parent>1', $fixture));
        [$exit, $bytes] = $run($blog);
        $child = ImportPlan::restore($bytes);
        expect($exit)->toBe(0)
            ->and($child->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-parent-link-not-imported', 'source_id' => '17'])
            ->and($child->digest())->not->toBe($plan->digest())
            ->and(Entry::count())->toBe(0);

        $featured = '<wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>9182736455</wp:meta_value></wp:postmeta>';
        file_put_contents($xml, str_replace('</item>', $featured.'</item>', $fixture));
        [$exit, $featuredBytes] = $run($blog);
        $featuredPlan = ImportPlan::restore($featuredBytes);
        expect($exit)->toBe(0)
            ->and($featuredPlan->records)->toBe($plan->records)
            ->and($featuredPlan->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-featured-image-not-imported', 'source_id' => '17'])
            ->and($featuredBytes)->not->toContain('9182736455')
            ->and(Entry::count())->toBe(0);

        file_put_contents($xml, str_replace('</item>', str_replace('9182736455', '0', $featured).'</item>', $fixture));
        [$exit, $withoutImage] = $run($blog);
        expect($exit)->toBe(0)->and(ImportPlan::restore($withoutImage)->sourceNotices)->toBe($plan->sourceNotices);

        $taggedItem = <<<'XML'
            <item><title>Taxonomy article</title><wp:post_id>18</wp:post_id><wp:post_type>post</wp:post_type>
              <wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_name>taxonomy-article</wp:post_name>
              <link>https://fixture.example.test/blog/2025/01/taxonomy-article/</link>
              <wp:post_date_gmt>2025-01-01 12:00:00</wp:post_date_gmt><content:encoded>Second body</content:encoded>
              <category domain="category" nicename="operations">Operations desk</category>
              <category domain="post_tag" nicename="route-review">Route review</category>
            </item>
            XML;
        $withTaxonomy = str_replace('</channel>', $taggedItem.'</channel>', $fixture);
        file_put_contents($xml, $withTaxonomy);
        $taggedRow = (new WordPressWxrExport)->read($xml, $blog, null, ['post'])['rows'][1];
        expect($taggedRow['permalink'])->toBe('https://fixture.example.test/blog/2025/01/taxonomy-article/')
            ->and($taggedRow['has_taxonomy_links'])->toBeTrue();
        [$exit, $bytes] = $run($blog);
        $taxonomy = ImportPlan::restore($bytes);
        expect($exit)->toBe(0)
            ->and($taxonomy->sourceNotices)->toHaveCount(6)
            ->toContain($publicationNotice)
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

        file_put_contents($xml, str_replace('<wp:post_type>post</wp:post_type>', '<wp:post_type>2024</wp:post_type>', $fixture));
        [$exit, $numericInventory] = $run($blog, 'wordpress-addresses', ['--type' => ['2024=catalogue']]);
        expect($exit)->toBe(0)
            ->and(json_decode($numericInventory, true, flags: JSON_THROW_ON_ERROR)['addresses'])
            ->toBe([['source_type' => '2024', 'source_id' => '17', 'url' => $oldUrl]]);

        foreach (['', $link.$link, '<link>https://user:password@fixture.example.test/blog/article/</link>'] as $invalid) {
            file_put_contents($xml, str_replace($link, $invalid, $fixture));
            expect($run($blog, 'wordpress-addresses')[0])->toBe(1);
        }

        file_put_contents($xml, $plan->report());
        file_put_contents($schema, $inventory);
        $approved = ['--approval' => $plan->digest()];
        expect($run($blog, 'apply', $approved)[0])->toBe(0);
        expect(Entry::query()->sole()->title)->toBe('Café & field notes &amp; labels ’');
        expect($run($blog, 'apply', $approved)[0])->toBe(0)
            ->and(Entry::query()->sole()->title)->toBe('Café & field notes &amp; labels ’');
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

it('holds reviewed rich text during adapter preview when apply would refuse the field', function (string $type, string $value): void {
    $storage = FieldStorage::create([
        'handle' => 'summary', 'type' => $type, 'settings' => [], 'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Summary']);
    $first = ['entry_type' => 'item', 'source_type' => 'item', 'source_id' => '1', 'title' => 'First', 'slug' => 'first'];
    $second = [
        'entry_type' => 'item', 'source_type' => 'item', 'source_id' => '2', 'title' => 'Second', 'slug' => 'second',
        'values' => (object) ['summary' => $value], 'reviewed_rich_text' => ['summary'],
    ];
    $projection = new DraftSourceProjection('fixture-reader:v1', hash('sha256', $value), [$first, $second], [],
        ['blockers' => [], 'notices' => []], false);
    $plan = $this->journal->previewProjection('catalogue', $projection, ['item' => $this->type->id], true, null);

    expect($plan->findings)->toBe([['position' => 2, 'code' => 'reviewed-rich-text-mismatch', 'field' => 'summary']])
        ->and($plan->complete)->toBeFalse()
        ->and($plan->records)->toHaveCount(1)
        ->and($plan->report())->not->toContain($value)
        ->and(fn () => $this->journal->apply($plan->report(), $plan->digest()))->toThrow(DomainException::class, 'incomplete report')
        ->and(Entry::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);
})->with([
    'plain text destination' => ['text', 'Reviewed paragraph'],
    'markup would change' => ['rich_text', '<p class="intro">Reviewed paragraph</p>'],
]);

it('still checks reviewed rich text on apply for a report saved before preview validated the field', function (): void {
    $storage = FieldStorage::create([
        'handle' => 'summary', 'type' => 'text', 'settings' => [], 'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Summary']);
    $row = journalFixtureDraft($this->type) + ['values' => (object) ['summary' => 'Reviewed paragraph']];
    $plain = $this->journal->preview('catalogue', 'fixture-reader:v1', hash('sha256', 'fixture'), [$row], true);
    $report = json_decode($plain->report(), flags: JSON_THROW_ON_ERROR);
    $report->records[0]->reviewed_rich_text = ['summary'];
    $saved = ImportPlan::restore(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    expect(fn () => $this->journal->apply($saved->report(), $saved->digest()))
        ->toThrow(DomainException::class, 'Reviewed rich text no longer matches')
        ->and(Entry::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);

    $this->journal->apply($plain->report(), $plain->digest());
    expect(Entry::sole()->values['summary'])->toBe('Reviewed paragraph');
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

it('keeps an unlabelled validation failure as a blocking import finding', function (): void {
    $failure = ValidationException::withMessages([]);
    Validator::shouldReceive('make')->once()->andThrow($failure);

    $input = app(StructuredDraftInput::class);
    $row = [[
        'entry_type' => 'catalogue', 'source_type' => 'article', 'source_id' => '42',
        'title' => 'First', 'slug' => 'first',
    ]];
    $plan = $input->preview('json', 'catalogue', json_encode($row, JSON_THROW_ON_ERROR), ['catalogue' => $this->type->id], true);

    expect($plan->complete)->toBeFalse()
        ->and($plan->findings)->toBe([['position' => 1, 'code' => 'invalid-field-values']])
        ->and($plan->records)->toBe([])
        ->and(Entry::count())->toBe(0);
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
            'post_name' => 'article', 'post_title' => 'Café &amp; field notes &amp;amp; labels',
            'post_date_gmt' => '2025-01-01 12:00:00', 'post_content' => 'Original',
        ]);
        $source->table($prefix.'postmeta')->insert([
            ['meta_id' => 13, 'post_id' => 20, 'meta_key' => '_plugin_cache', 'meta_value' => 'First value'],
            ['meta_id' => 14, 'post_id' => 20, 'meta_key' => '_plugin_cache', 'meta_value' => 'Second value'],
            ['meta_id' => 15, 'post_id' => 20, 'meta_key' => 'subtitle', 'meta_value' => 'Résumé'],
            ['meta_id' => 16, 'post_id' => 20, 'meta_key' => '_subtitle', 'meta_value' => 'field_subtitle'],
            ['meta_id' => 17, 'post_id' => 99, 'meta_key' => 'subtitle', 'meta_value' => 'Missing post'],
            ['meta_id' => 18, 'post_id' => 20, 'meta_key' => '_thumbnail_id', 'meta_value' => '9182736455'],
        ]);
        $source->table($prefix.'terms')->insert([
            ['term_id' => 20, 'name' => 'Club', 'slug' => 'club'],
            ['term_id' => 21, 'name' => 'News &amp; Views &amp;amp; notes', 'slug' => 'news'],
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
        $mapPath = $temporary.'/taxonomy.json';
        $map = ['format' => 1, 'terms' => ['category' => 'parent_category'], 'memberships' => ['post' => ['category' => 'categories']]];
        file_put_contents($mapPath, json_encode($map, JSON_THROW_ON_ERROR));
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
        $records = ImportPlan::restore($bytes)->records;
        expect($status)->toBe(0)->and($records)->toHaveCount(1)
            ->and($records[0]['title'])->toBe('Café & field notes &amp; labels');
        [$status, $bytes] = $preview(['--wordpress-blog' => $blog.'/wrong']);
        expect($status)->toBe(1)->and($bytes)->toContain('does not match');
        $source->statement("ALTER TABLE `{$prefix}term_relationships` ENGINE=MyISAM");
        [$status, $bytes] = $preview();
        expect($status)->toBe(1)->and($bytes)->toMatch('/consistent InnoDB\s+snapshot/');
        $source->statement("ALTER TABLE `{$prefix}term_relationships` ENGINE=InnoDB");
        [$status, $bytes] = $preview();
        $plan = ImportPlan::restore($bytes);
        $publicationNotice = ['position' => 0, 'code' => 'wordpress-publication-date-not-imported'];
        expect($status)->toBe(0)->and($plan->complete)->toBeTrue()
            ->and($plan->sourceNotices)->toContain($publicationNotice)
            ->and($bytes)->not->toContain('2025-01-01 12:00:00')
            ->and(array_column($plan->records, 'title'))->toContain('News & Views &amp; notes')
            ->and(array_column($plan->sourceNotices, 'code'))->not->toContain('wordpress-taxonomy-links-not-imported')
            ->and($plan->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-featured-image-not-imported', 'source_id' => '20'])
            ->and($bytes)->not->toContain('9182736455')
            ->and($preview()[1])->toBe($bytes)
            ->and($source->getPdo()->inTransaction())->toBeFalse()
            ->and(Entry::count())->toBe(0);
        [$status, $reviewBytes] = $preview(['--source-review' => true]);
        $review = ImportPlan::restore($reviewBytes);
        expect($status)->toBe(0)->and($review->records)->toBe($plan->records)
            ->and($review->sourceReview?->schemaLimitation)->toBe('wordpress-schema-acf-only')
            ->and($review->sourceReview?->formerAddresses)->toBe([])
            ->and($review->sourceReview?->addressLimitation)->toBe('wordpress-database-address-inventory-unavailable')
            ->and($review->coverage)->toBe(['content', 'media'])
            ->and($source->getPdo()->inTransaction())->toBeFalse();

        $source->table($prefix.'posts')->where('ID', 20)->update(['post_status' => 'draft']);
        [$status, $draftBytes] = $preview();
        $draftPlan = ImportPlan::restore($draftBytes);
        expect($status)->toBe(0)->and($draftPlan->records)->toBe($plan->records)
            ->and($draftPlan->sourceNotices)->not->toContain($publicationNotice);
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_status' => 'publish', 'post_date_gmt' => null]);
        [$status, $undatedBytes] = $preview();
        $undatedPlan = ImportPlan::restore($undatedBytes);
        expect($status)->toBe(0)->and($undatedPlan->records)->toBe($plan->records)
            ->and($undatedPlan->sourceNotices)->not->toContain($publicationNotice);
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_date_gmt' => '2025-01-01 12:00:00']);
        expect($preview())->toBe([0, $bytes]);

        $source->statement("ALTER TABLE `{$prefix}posts` ADD COLUMN post_excerpt TEXT NULL");
        expect($preview())->toBe([0, $bytes]);
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_excerpt' => 'Native excerpt marker']);
        [$status, $excerptBytes] = $preview();
        $excerptPlan = ImportPlan::restore($excerptBytes);
        expect($status)->toBe(0)
            ->and($excerptPlan->records)->toBe($plan->records)
            ->and($excerptPlan->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-excerpt-not-imported', 'source_id' => '20'])
            ->and($excerptBytes)->not->toContain('Native excerpt marker');
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_excerpt' => 'Changed source excerpt']);
        [$status, $changedExcerpt] = $preview();
        expect($status)->toBe(0)
            ->and(ImportPlan::restore($changedExcerpt)->digest())->not->toBe($excerptPlan->digest())
            ->and($changedExcerpt)->not->toContain('Changed source excerpt');
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_excerpt' => '']);
        expect($preview())->toBe([0, $bytes])->and(Entry::count())->toBe(0);

        $source->statement("ALTER TABLE `{$prefix}posts` ADD COLUMN POST_AUTHOR BIGINT UNSIGNED NOT NULL DEFAULT 0");
        expect($preview())->toBe([0, $bytes]);
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_author' => '7654321980123456789']);
        [$status, $authorBytes] = $preview();
        $withAuthor = ImportPlan::restore($authorBytes);
        expect($status)->toBe(0)
            ->and($withAuthor->records)->toBe($plan->records)
            ->and($withAuthor->sourceNotices)->toBe([...$plan->sourceNotices, ['position' => 0, 'code' => 'wordpress-authorship-not-imported']])
            ->and($withAuthor->digest())->not->toBe($plan->digest())
            ->and($authorBytes)->not->toContain('7654321980123456789');
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_author' => 2]);
        expect($preview())->toBe([0, $authorBytes]);
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_author' => 0]);
        expect($preview())->toBe([0, $bytes])->and(Entry::count())->toBe(0);

        $source->statement("ALTER TABLE `{$prefix}posts` ADD COLUMN COMMENT_COUNT BIGINT UNSIGNED NOT NULL DEFAULT 0");
        expect($preview())->toBe([0, $bytes]);
        $source->table($prefix.'posts')->where('ID', 20)->update(['comment_count' => 2]);
        [$status, $commentBytes] = $preview();
        $withComments = ImportPlan::restore($commentBytes);
        expect($status)->toBe(0)
            ->and($withComments->records)->toBe($plan->records)
            ->and($withComments->sourceNotices)->toHaveCount(count($plan->sourceNotices) + 1)
            ->and($withComments->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-comments-not-imported', 'source_id' => '20'])
            ->and(json_decode($commentBytes, true, flags: JSON_THROW_ON_ERROR)['snapshot_sha256'])
            ->not->toBe(json_decode($bytes, true, flags: JSON_THROW_ON_ERROR)['snapshot_sha256']);
        $source->table($prefix.'posts')->where('ID', 20)->update(['comment_count' => 3]);
        [$status, $changedComments] = $preview();
        expect($status)->toBe(0)
            ->and(json_decode($changedComments, true, flags: JSON_THROW_ON_ERROR)['snapshot_sha256'])
            ->not->toBe(json_decode($commentBytes, true, flags: JSON_THROW_ON_ERROR)['snapshot_sha256']);
        $source->table($prefix.'posts')->where('ID', 20)->update(['comment_count' => 0]);
        expect($preview())->toBe([0, $bytes])->and(Entry::count())->toBe(0);

        $source->statement("ALTER TABLE `{$prefix}posts` ADD COLUMN POST_PASSWORD VARCHAR(255) NOT NULL DEFAULT ''");
        expect($preview())->toBe([0, $bytes]);
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_password' => 'fixture-db-password']);
        [$status, $protectedBytes] = $preview();
        $protected = ImportPlan::restore($protectedBytes);
        expect($status)->toBe(1)
            ->and($protected->complete)->toBeFalse()
            ->and($protected->findings)->toContain([
                'position' => 0, 'code' => 'wordpress-finding-password-protected-row-needs-review', 'source_id' => '20',
            ])
            ->and(array_column($protected->records, 'source_type'))->not->toContain('post')
            ->and($protectedBytes)->not->toContain('fixture-db-password', 'Café')
            ->and(fn () => $this->journal->apply($protected->report(), $protected->digest()))->toThrow(DomainException::class)
            ->and($source->table($prefix.'posts')->where('ID', 20)->value('post_password'))->toBe('fixture-db-password')
            ->and(Entry::count())->toBe(0);
        $source->table($prefix.'posts')->where('ID', 20)->update(['post_password' => '']);
        expect($preview())->toBe([0, $bytes]);

        $writer = $source->getPdo();
        $writer->exec('SET SESSION lock_wait_timeout = 1');
        $checkpoint = new class($source->getConfig(), $writer, $prefix) extends PDO
        {
            public ?int $lockError = null;

            public bool $failMetadataFetch = false;

            public bool $failMetadataClose = false;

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

                $statement = parent::query($query, $fetchMode, ...$fetchModeArgs);
                if (! $this->failMetadataFetch || $statement === false || ! str_contains($query, "FROM `{$this->prefix}postmeta` AS m")) {
                    return $statement;
                }

                return new class($statement, $this->failMetadataClose) extends PDOStatement
                {
                    public function __construct(private PDOStatement $statement, private bool $failClose) {}

                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        return false;
                    }

                    public function errorCode(): ?string
                    {
                        return 'HY000';
                    }

                    public function closeCursor(): bool
                    {
                        $closed = $this->statement->closeCursor();
                        if ($this->failClose) {
                            throw new RuntimeException('Metadata cursor cleanup failed.');
                        }

                        return $closed;
                    }
                };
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
        $checkpoint->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $checkpoint->failMetadataFetch = true;
        foreach ([false, true] as $failClose) {
            $checkpoint->failMetadataClose = $failClose;
            expect(fn () => $reader->read($checkpoint, $prefix, $blog, taxonomies: true))
                ->toThrow(InvalidArgumentException::class, 'Unable to finish reading WordPress metadata.')
                ->and($checkpoint->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY))->toBeTrue()
                ->and($checkpoint->inTransaction())->toBeFalse();
        }
        $checkpoint->failMetadataFetch = false;
        expect($reader->read($checkpoint, $prefix, $blog, taxonomies: true)['sha256'])->toBe($locked['sha256']);

        $writer->exec("ALTER TABLE `{$prefix}terms` ENGINE=MyISAM");
        $writer->exec("ALTER TABLE `{$prefix}terms` ENGINE=InnoDB");

        [$article, $root, $child] = $ids = $this->journal->apply($bytes, $plan->digest());
        expect(Entry::findOrFail($article)->relationState())->toBe([$storage->id => [$child, $root]])
            ->and(Entry::findOrFail($child)->relationState())->toBe([$parent->id => [$root]]);

        // An absent taxonomy must not silently clear a previously imported relation.
        file_put_contents($mapPath, str_replace('"category":', '"categroy":', json_encode($map, JSON_THROW_ON_ERROR)));
        [$status, $bytes] = $preview(['--type' => ['post=catalogue', 'wp.term.categroy=category']]);
        $typo = ImportPlan::restore($bytes);
        expect($status)->toBe(1)->and($typo->complete)->toBeFalse()
            ->and($typo->findings)->toBe([
                ['position' => 0, 'code' => 'wordpress-taxonomy-definitions-unavailable', 'field' => 'categroy'],
            ])
            ->and(fn () => $this->journal->apply($bytes, $typo->digest()))->toThrow(DomainException::class, 'incomplete report')
            ->and(Entry::findOrFail($article)->relationState())->toBe([$storage->id => [$child, $root]]);
        file_put_contents($mapPath, json_encode($map, JSON_THROW_ON_ERROR));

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
        $unreviewedEmpty = ImportPlan::restore($bytes);
        expect($status)->toBe(1)->and($unreviewedEmpty->complete)->toBeFalse()
            ->and($unreviewedEmpty->findings)->toBe([
                ['position' => 0, 'code' => 'wordpress-taxonomy-definitions-unavailable', 'field' => 'category'],
            ])
            ->and(Entry::findOrFail($article)->relationState())->toBe([$storage->id => [$root]]);

        file_put_contents($mapPath, json_encode($map + ['allow_empty_terms' => ['category']], JSON_THROW_ON_ERROR));
        [$status, $bytes] = $preview();
        $empty = ImportPlan::restore($bytes);
        expect($status)->toBe(0)->and($empty->complete)->toBeTrue()
            ->and($empty->sourceNotices)->toContain([
                'position' => 0, 'code' => 'wordpress-taxonomy-empty-allowed', 'field' => 'category',
            ])
            ->and($empty->digest())->not->toBe($unreviewedEmpty->digest())
            ->and(fn () => $this->journal->apply($bytes, $unreviewedEmpty->digest()))->toThrow(DomainException::class, 'differs from the approved report')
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

it('maps reviewed WXR memberships and term parents through the draft command', function (): void {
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
              <wp:category_parent>club</wp:category_parent><wp:cat_name><![CDATA[News &amp; Views &amp;amp; notes]]></wp:cat_name>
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
              <wp:post_date_gmt>2025-01-01 12:00:00</wp:post_date_gmt><content:encoded>Original body</content:encoded>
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
        $runPreview = static function (string $source) use ($kernel, $xml, $acf, $map): array {
            file_put_contents($xml, $source);
            $output = new BufferedOutput;
            $exit = $kernel->call('kitsune:import-drafts', [
                'action' => 'preview', 'path' => $xml, '--org' => 'home', '--site' => 'home',
                '--source' => 'taxonomy-fixture', '--format' => 'wxr',
                '--wordpress-blog' => 'https://fixture.example.test/blog', '--acf-schema' => $acf,
                '--wordpress-taxonomy' => $map, '--type' => ['post=catalogue', 'wp.term.category=category', 'wp.term.post_tag=tag'],
                '--complete' => true,
            ], $output);

            return [$exit, $output->fetch()];
        };
        $preview = static function (string $source) use ($runPreview): array {
            [$exit, $bytes] = $runPreview($source);

            return [$exit, ImportPlan::restore($bytes)];
        };

        file_put_contents($map, str_replace('"category":"parent_category"', '"catego\u0072y":null,"category":"parent_category"', $mapBytes));
        [$exit, $error] = $runPreview($fixture);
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
        file_put_contents($map, substr($mapBytes, 0, -1).',"allow_empty_terms":["post_tag"]}');
        [$exit, $error] = $runPreview($tagless);
        expect($exit)->toBe(1)->and($error)->toContain('Allow empty taxonomies only for a reviewed offline');
        file_put_contents($map, $mapBytes);

        [$exit, $plan] = $preview($fixture);
        expect($exit)->toBe(0)->and($plan->complete)->toBeTrue()
            ->and(array_column($plan->records, 'source_type'))->toBe(['post', 'wp.term.category', 'wp.term.category', 'wp.term.post_tag'])
            ->and(array_column($plan->records, 'title'))->toBe(['Article', 'Club', 'News & Views &amp; notes', 'Club Tag'])
            ->and($plan->sourceNotices)->toContain(['position' => 1, 'code' => 'wordpress-taxonomy-links-not-imported', 'source_id' => '20'])
            ->and(Entry::count())->toBe(0);

        $aliases = <<<'XML'
            <wp:term>
              <wp:term_id>20</wp:term_id><wp:term_taxonomy>category</wp:term_taxonomy>
              <wp:term_slug>club</wp:term_slug><wp:term_parent/><wp:term_name>Club</wp:term_name>
            </wp:term>
            <wp:term>
              <wp:term_id>21</wp:term_id><wp:term_taxonomy>category</wp:term_taxonomy>
              <wp:term_slug>news</wp:term_slug><wp:term_parent>club</wp:term_parent><wp:term_name>News &amp; Views &amp;amp; notes</wp:term_name>
            </wp:term>
            <wp:term>
              <wp:term_id>20</wp:term_id><wp:term_taxonomy>post_tag</wp:term_taxonomy>
              <wp:term_slug>club</wp:term_slug><wp:term_parent/><wp:term_name>Club Tag</wp:term_name>
            </wp:term>
            XML;
        $firstCategory = '<wp:category>'."\n".'      <wp:term_id>20';
        foreach ([
            str_replace('<item>', $aliases.'<item>', $fixture),
            str_replace($firstCategory, $aliases.$firstCategory, $fixture),
        ] as $paired) {
            [$exit, $report] = $runPreview($paired);
            expect($exit)->toBe(0);
            $pairedPlan = ImportPlan::restore($report);
            expect($pairedPlan->records)->toBe($plan->records)
                ->and($pairedPlan->digest())->not->toBe($plan->digest());
        }
        foreach ([
            str_replace('<wp:term_name>Club</wp:term_name>', '<wp:term_name>Conflicting</wp:term_name>', $aliases),
            str_replace('<wp:term_parent>club</wp:term_parent>', '<wp:term_parent/>', $aliases),
            str_replace('<wp:term_name>Club Tag</wp:term_name>', '<wp:term_name>Conflicting tag</wp:term_name>', $aliases),
            $aliases.$aliases,
        ] as $invalid) {
            [$exit, $error] = $runPreview(str_replace('<item>', $invalid.'<item>', $fixture));
            expect($exit)->toBe(1)->and($error)->toContain('invalid term identity');
            [$exit, $error] = $runPreview(str_replace($firstCategory, $invalid.$firstCategory, $fixture));
            expect($exit)->toBe(1)->and($error)->toContain('invalid term identity');
        }
        expect(Entry::count())->toBe(0);

        $this->context->setSite($this->sibling);
        expect(fn () => $this->journal->apply($plan->report(), $plan->digest()))->toThrow(DomainException::class);
        $this->context->setSite($this->home);
        [$article, $root, $child, $tag] = $ids = $this->journal->apply($plan->report(), $plan->digest());
        expect(Entry::findOrFail($article)->relationState())->toBe([$categories => [$child, $root], $tags => [$tag]])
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

it('reuses ordered draft links and private media when a reviewed CSV becomes JSON', function (): void {
    $assetType = EntryType::create(['handle' => 'catalogue_asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true]);
    $fields = [];
    foreach (['related' => [$this->type->handle, 2], 'illustration' => [$assetType->handle, 1]] as $handle => [$target, $cardinality]) {
        $storage = FieldStorage::create([
            'handle' => $handle, 'type' => 'relation', 'settings' => ['targetTypes' => [$target]],
            'pii_class' => 'none', 'cardinality' => $cardinality,
        ]);
        Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => ucfirst($handle)]);
        $fields[$handle] = $storage->id;
    }

    $rows = [
        ['article', '0042', 'Notebook', 'notebook', [
            'related' => [
                ['source_type' => 'review', 'source_id' => '42'],
                ['source_type' => 'article', 'source_id' => '42'],
            ],
            'illustration' => [['source_type' => 'attachment', 'source_id' => '01']],
        ]],
        ['article', '42', 'Monitor', 'monitor', (object) []],
        ['review', '42', 'Monitor review', 'monitor-review', (object) []],
    ];
    $csv = fopen('php://memory', 'w+');
    fputcsv($csv, ['source_type', 'source_id', 'entry_type', 'title', 'slug', 'links_json'], escape: '');
    $json = [];
    foreach ($rows as [$kind, $id, $title, $slug, $links]) {
        fputcsv($csv, [$kind, $id, 'device', $title, $slug, json_encode($links, JSON_THROW_ON_ERROR)], escape: '');
        $json[] = ['source_type' => $kind, 'source_id' => $id, 'entry_type' => 'device', 'title' => $title, 'slug' => $slug, 'links' => $links];
    }

    rewind($csv);
    $csvBytes = stream_get_contents($csv);
    fclose($csv);

    $root = sys_get_temp_dir().'/kitsune-import-format-'.bin2hex(random_bytes(8));
    $disk = Storage::fake(MediaDisks::PRIVATE);
    mkdir($root, 0700);
    try {
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWQAAAAASUVORK5CYII=', true);
        file_put_contents($root.'/photo.png', $image);
        $checksum = hash('sha256', $image);
        $media = [ImportMediaAsset::fromDescriptor((object) [
            'source_type' => 'attachment', 'source_id' => '01', 'path' => 'photo.png',
            'original_name' => 'photo.png', 'size' => strlen($image), 'sha256' => $checksum, 'entry_type_id' => $assetType->id,
        ])];
        $input = app(StructuredDraftInput::class);
        $types = ['device' => $this->type->id];
        $csvPlan = $input->preview('csv', 'catalogue', $csvBytes, $types, true, $media, $root);
        expect($csvPlan->complete)->toBeTrue()
            ->and(Entry::count())->toBe(0)
            ->and($disk->allFiles())->toBe([]);

        $this->journal->stageMedia($csvPlan->report(), $csvPlan->digest(), $root);
        [$notebook, $article, $review] = $ids = $this->journal->apply($csvPlan->report(), $csvPlan->digest());
        $this->journal->purgeStagedMedia($csvPlan->report(), $csvPlan->digest());
        $asset = Entry::where('entry_type_id', $assetType->id)->sole();
        $entry = Entry::findOrFail($notebook);
        $links = [$fields['related'] => [$review, $article], $fields['illustration'] => [$asset->id]];
        expect($entry->relationState())->toBe($links);
        $revision = $entry->revisions()->latest('id')->firstOrFail()->id;

        $jsonPlan = $input->preview('json', 'catalogue', json_encode($json, JSON_THROW_ON_ERROR), $types, true, $media, $root);
        expect($jsonPlan->complete)->toBeTrue()->and($jsonPlan->digest())->not->toBe($csvPlan->digest());
        $this->journal->stageMedia($jsonPlan->report(), $jsonPlan->digest(), $root);
        expect($this->journal->apply($jsonPlan->report(), $jsonPlan->digest()))->toBe($ids)
            ->and($this->journal->executionReport($jsonPlan->report(), $jsonPlan->digest())['media'][0]['outcome'])->toBe('reused')
            ->and($this->journal->apply($jsonPlan->report(), $jsonPlan->digest()))->toBe($ids);
        $this->journal->purgeStagedMedia($jsonPlan->report(), $jsonPlan->digest());

        $file = MediaDelivery::fileFor($asset->fresh());
        expect($file)->not->toBeNull();
        expect($entry->fresh()->relationState())->toBe($links)
            ->and($entry->revisions()->latest('id')->firstOrFail()->id)->toBe($revision)
            ->and(ImportMapping::count())->toBe(4)
            ->and(Entry::count())->toBe(4)
            ->and($file->visibility)->toBe('private')
            ->and($disk->allFiles())->toBe([$file->path])
            ->and($disk->get($file->path))->toBe($image);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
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

it('keeps committed receipts and holds pending actions when Site availability changes', function (
    int $afterPosition, bool $disableTarget, array $slugs, array $outcomes, string $refusal,
): void {
    $targetType = EntryType::create([
        'org_id' => $this->home->org_id, 'handle' => 'report', 'name' => 'Report', 'plural_name' => 'Reports',
    ]);
    $relation = FieldStorage::create([
        'handle' => 'related_drafts', 'type' => 'relation', 'cardinality' => 1, 'pii_class' => 'none',
    ]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $relation->id, 'label' => 'Related drafts']);
    $first = journalFixtureDraft($this->type, 'first', sourceId: '1') + [
        'links' => (object) ['related_drafts' => [(object) ['source_type' => 'article', 'source_id' => '2']]],
    ];
    $second = journalFixtureDraft($disableTarget ? $targetType : $this->type, 'second', sourceId: '2');
    $plan = $this->journal->preview('catalogue', 'json:v1', hash('sha256', 'snapshot'), [$first, $second], true);
    expect($plan->complete)->toBeTrue();

    $disabledType = $disableTarget ? $targetType : $this->type;
    $siteId = $this->home->id;
    ImportActionReceipt::created(static function (ImportActionReceipt $receipt) use ($afterPosition, $disabledType, $siteId): void {
        if ($receipt->position === $afterPosition) {
            EntryTypeAvailability::create([
                'entry_type_id' => $disabledType->id, 'scope_type' => 'site', 'scope_id' => $siteId, 'is_enabled' => false,
            ]);
        }
    });

    expect(fn () => $this->journal->apply($plan->report(), $plan->digest()))
        ->toThrow(DomainException::class, $refusal)
        ->and(EntryTypeAvailability::isEnabledFor($disabledType, $this->sibling))->toBeTrue()
        ->and(Entry::orderBy('id')->pluck('slug')->all())->toBe($slugs)
        ->and(Entry::where('slug', 'first')->firstOrFail()->relationState())->toBe([])
        ->and(ImportMapping::count())->toBe($afterPosition)
        ->and(ImportActionReceipt::count())->toBe($afterPosition);

    $status = $this->journal->executionReport($plan->report(), $plan->digest());
    expect($status['state'])->toBe('active')
        ->and(array_column($status['records'], 'outcome'))->toBe($outcomes);

    $committed = ImportActionReceipt::orderBy('position')->pluck('id')->all();
    EntryTypeAvailability::query()->where('entry_type_id', $disabledType->id)
        ->where('scope_type', 'site')->where('scope_id', $siteId)->firstOrFail()->update(['is_enabled' => true]);

    [$firstId, $secondId] = $this->journal->apply($plan->report(), $plan->digest());
    $status = $this->journal->executionReport($plan->report(), $plan->digest());
    expect($status['state'])->toBe('completed')
        ->and(array_column($status['records'], 'outcome'))->toBe(['created', 'created', 'linked'])
        ->and(Entry::findOrFail($firstId)->relationState())->toBe([$relation->id => [$secondId]])
        ->and(ImportActionReceipt::orderBy('position')->limit($afterPosition)->pluck('id')->all())->toBe($committed)
        ->and($this->journal->apply($plan->report(), $plan->digest()))->toBe([$firstId, $secondId]);
})->with([
    'before the next draft' => [1, false, ['first'], ['created', 'pending', 'pending'], 'A destination entry type is no longer available.'],
    'before linking from a disabled type' => [2, false, ['first', 'second'], ['created', 'created', 'pending'], 'A destination entry type is no longer available.'],
    'before linking to a disabled type' => [2, true, ['first', 'second'], ['created', 'created', 'pending'], 'An approved relation target entry type is no longer available.'],
]);

it('requires complete review and a confirmed URL to plan observed former addresses', function (): void {
    $planner = app(ImportRedirectPlan::class);
    $blog = 'https://example.test/news';
    $preview = function (string $key, ?SourceReview $review, ?string $sourceAddress) use ($planner): string {
        $plan = $this->journal->preview($key, 'fixture:v1', hash('sha256', 'source'), [], true,
            sourceAddress: $sourceAddress, sourceReview: $review);
        $this->journal->apply($plan->report(), $plan->digest());

        return $planner->preview($this->home, $plan->report(), $plan->digest(), null, 'site.home');
    };

    expect(fn () => $preview('legacy', null, $blog))->toThrow(InvalidArgumentException::class, 'complete former-address observations')
        ->and(fn () => $preview('partial', new SourceReview(formerAddresses: [], addressLimitation: 'incomplete-links'), $blog))
        ->toThrow(InvalidArgumentException::class, 'complete former-address observations')
        ->and(fn () => $preview('unconfirmed', new SourceReview(formerAddresses: []), null))
        ->toThrow(InvalidArgumentException::class, 'confirmed source URL');
    $empty = json_decode($preview('empty-reviewed', new SourceReview(formerAddresses: []), $blog), true, flags: JSON_THROW_ON_ERROR);
    expect($empty['rows'])->toBe([])->and(SiteEntryRedirect::count())->toBe(0);
});

it('offers a hosting proposal for a reviewed flat former permalink without activating it', function (string $adapter, ?string $plainQuery): void {
    $theme = sys_get_temp_dir().'/kitsune-import-flat-address-'.bin2hex(random_bytes(8));
    mkdir($theme.'/journal', 0700, true);
    file_put_contents($theme.'/journal/theme.json', '{"entry_types":["catalogue"]}');
    file_put_contents($theme.'/journal/home.blade.php', 'Home');
    file_put_contents($theme.'/journal/entry.blade.php', 'Entry {{ $entry->title }}');
    app()->instance(ThemeRegistry::class, new ThemeRegistry($theme));

    try {
        $origin = 'https://example.test';
        $this->home->update(['base_url' => $origin.'/destination', 'theme' => 'journal']);
        $this->context->setSite($this->home);
        Route::get('/claimed', fn () => 'Host')->name('claimed-host-page');
        Route::get('/admin', fn () => 'Staff')->name('host-admin');
        Route::fallback(function (Request $request, Context $context, PublicThemePage $theme) {
            return $context->site() === null ? abort(404) : ($theme->render($request, $context->site(), 'site.home') ?? abort(404));
        })->middleware([ResolveSiteFromRequest::class, SetSiteLocale::class])->name('site.home');

        $addresses = array_map(static fn (string $url): array => ['source_type' => 'post', 'source_id' => '17', 'url' => $url], [
            "$origin/old-story/",
            "$origin/claimed/",
            "$origin/unrecognized?preview=true",
            "$origin/duplicate",
            "$origin/duplicate/",
            'https://different.example.test/old-story/',
            "$origin//repeated-prefix",
            "$origin/repeated-suffix//",
            "$origin/destination/",
            "$origin/admin/",
            "$origin/?p=17",
            "$origin/?id=17",
        ]);
        $addresses[4]['source_id'] = '18';
        $plan = $this->journal->preview('reviewed-fixture', $adapter, hash('sha256', 'source'),
            [journalFixtureDraft($this->type, 'new-story', 'post', '17'), journalFixtureDraft($this->type, 'other-story', 'post', '18')], true,
            sourceAddress: $origin, sourceReview: new SourceReview(formerAddresses: $addresses));
        $ids = $this->journal->apply($plan->report(), $plan->digest());
        $planner = app(ImportRedirectPlan::class);
        $preview = fn (?string $inventory = null): string => $planner->preview(
            $this->home, $plan->report(), $plan->digest(), $inventory, 'site.home',
        );
        $draft = json_decode($preview(), true, flags: JSON_THROW_ON_ERROR)['rows'][0];
        expect($draft['host_route'])->toBeNull()->and($draft['findings'])->toContain('destination-unpublished');

        foreach ($ids as $id) {
            Entry::query()->findOrFail($id)->update(['status' => 'published']);
        }
        $report = $preview();
        $rows = json_decode($report, true, flags: JSON_THROW_ON_ERROR)['rows'];
        expect($rows[0]['disposition'])->toBe('held')
            ->and($rows[0]['host_route'])->toBe([
                'origin' => $origin, 'request_uri' => '/old-story/', 'location' => "$origin/destination/catalogue/new-story",
            ])
            ->and($rows[1]['findings'])->toContain('former-address-not-owned')
            ->and($rows[3]['findings'])->toContain('duplicate-old-request')
            ->and($rows[4]['findings'])->toContain('duplicate-old-request')
            ->and($rows[8]['findings'])->toContain('former-address-not-owned')
            ->and($rows[9]['findings'])->toContain('former-address-not-owned')
            ->and(array_column(array_slice($rows, 1, 9), 'host_route'))->toBe(array_fill(0, 9, null))
            ->and($rows[10]['disposition'])->toBe('held')
            ->and($rows[10]['host_route']['request_uri'] ?? null)->toBe($plainQuery)
            ->and($rows[11]['host_route'])->toBeNull()
            ->and($planner->apply($this->home, $plan->report(), $plan->digest(), null, 'site.home', $report, ImportRedirectPlan::digest($report)))->toBe([])
            ->and(SiteEntryRedirect::query()->count())->toBe(0);

        if ($plainQuery === null) {
            $previous = json_decode($report, flags: JSON_THROW_ON_ERROR);
            $previous->rows[10]->host_route = [
                'origin' => $origin, 'request_uri' => '/?p=17', 'location' => "$origin/destination/catalogue/new-story",
            ];
            $stale = json_encode($previous, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $digest = ImportRedirectPlan::reviewedDigest($this->home, $stale);
            expect(fn () => $planner->apply($this->home, $plan->report(), $plan->digest(), null, 'site.home', $stale, $digest))
                ->toThrow(DomainException::class, 'Review a new redirect report')
                ->and(SiteEntryRedirect::query()->count())->toBe(0);
        }

        $legacy = json_decode(
            $preview(json_encode(['source_key' => 'reviewed-fixture', 'source_blog' => $origin, 'addresses' => $addresses], JSON_THROW_ON_ERROR)),
            true, flags: JSON_THROW_ON_ERROR,
        )['rows'];
        expect($legacy[0]['identity_basis'])->toBe('inventory-asserted')
            ->and($legacy[0]['host_route'])->toBeNull()
            ->and($legacy[10]['host_route']['request_uri'] ?? null)->toBe($plainQuery)
            ->and($legacy[11]['host_route'])->toBeNull();
    } finally {
        (new Filesystem)->deleteDirectory($theme);
    }
})->with([
    'WordPress export' => ['wordpress:wxr:v1', '/?p=17'],
    'WordPress database' => ['wordpress:direct:v1', '/?p=17'],
    'registered reader' => ['fixture-reader:v1', null],
    'similarly named reader' => ['wordpress-catalogue:v1', null],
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
        $input['addresses'][] = ['source_type' => 'post', 'source_id' => '100', 'url' => 'https://example.test/news/legacy-flat/'];
        $plan = $this->journal->preview('wordpress-fixture', 'wordpress:direct:v1', hash('sha256', 'source'), [
            journalFixtureDraft($this->type, 'story', 'post', '100'),
            journalFixtureDraft($this->type, 'about', 'page', '101'),
            journalFixtureDraft($this->type, 'first-lesson', 'lesson_item', '102'),
        ], true, sourceAddress: 'https://example.test/news', sourceReview: new SourceReview(formerAddresses: $input['addresses']));
        $planner = app(ImportRedirectPlan::class);
        $preview = fn (array $values) => $planner->preview($this->home, $plan->report(), $plan->digest(), json_encode($values, JSON_THROW_ON_ERROR), 'site.home');
        expect(fn () => $preview($input))->toThrow(DomainException::class, 'Finish the approved draft import')
            ->and(fn () => $planner->preview($this->home, $plan->report(), $plan->digest(), null, 'site.home'))
            ->toThrow(DomainException::class, 'Finish the approved draft import');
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
        $output = new BufferedOutput;
        expect($kernel->call('kitsune:import-drafts', [
            'action' => 'plan-redirects', 'path' => $theme.'/import.json', '--org' => 'home', '--site' => 'home',
            '--approval' => $plan->digest(),
        ], $output))->toBe(0);
        $observedReport = $output->fetch();
        $observed = json_decode($observedReport, true, flags: JSON_THROW_ON_ERROR);
        $expectedObserved = json_decode($report, true, flags: JSON_THROW_ON_ERROR);
        $expectedObserved['inventory_sha256'] = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        foreach ($expectedObserved['rows'] as &$row) {
            $row['identity_basis'] = 'source-observed';
        }
        unset($row);
        expect($observed)->toBe($expectedObserved)
            ->and($observed['rows'][array_key_last($observed['rows'])]['host_route'])->toBeNull()
            ->and(fn () => $planner->preview($this->sibling, $plan->report(), $plan->digest(), null, 'site.home'))
            ->toThrow(DomainException::class, 'The import approval belongs to a different Org or Site.');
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

        $apply = static function (string $reviewed, string $digest, bool $observed = false) use ($kernel, $theme, $plan): array {
            file_put_contents($theme.'/redirects.json', $reviewed);
            $output = new BufferedOutput;
            $exit = $kernel->call('kitsune:import-drafts', [
                'action' => 'apply-redirects', 'path' => $theme.'/import.json', '--org' => 'home', '--site' => 'home',
                '--approval' => $plan->digest(), ...($observed ? [] : ['--redirect-inventory' => $theme.'/inventory.json']),
                '--redirect-report' => $theme.'/redirects.json', '--redirect-approval' => $digest,
            ], $output);

            return [$exit, $output->fetch()];
        };
        expect($apply($report, 'wrong')[0])->toBe(1)
            ->and($apply($observedReport, ImportRedirectPlan::digest($observedReport))[0])->toBe(1)
            ->and(SiteEntryRedirect::count())->toBe(0);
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
        $approve = static function (string $reviewed, string $site = 'home') use ($kernel, $theme): array {
            file_put_contents($theme.'/redirects.json', $reviewed);
            $output = new BufferedOutput;
            $exit = $kernel->call('kitsune:import-drafts', [
                'action' => 'redirect-digest', 'path' => $theme.'/redirects.json', '--org' => 'home', '--site' => $site,
            ], $output);

            return [$exit, trim($output->fetch())];
        };
        $decoded = json_decode($report, flags: JSON_THROW_ON_ERROR);
        unset($decoded->rows[0]->host_route);
        $partialRow = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        unset($decoded->rows);
        $truncated = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $duplicate = str_replace('"version":1', '"version":1,"version":1', $report);
        expect($approve($truncated)[0])->toBe(1)
            ->and($approve($partialRow)[0])->toBe(1)
            ->and($approve($duplicate)[0])->toBe(1)
            ->and($approve($report."\n")[0])->toBe(1)
            ->and($approve('{')[1])->toContain('The redirect report is not valid JSON.')
            ->and($approve($report, 'sibling')[0])->toBe(1);

        [$exit, $digest] = $approve($report);
        expect($exit)->toBe(0);
        expect($digest)->toBe(ImportRedirectPlan::digest($report));

        $currentObserved = $planner->preview($this->home, $plan->report(), $plan->digest(), null, 'site.home');
        $currentObservedDigest = ImportRedirectPlan::digest($currentObserved);
        [$exit, $applied] = $apply($currentObserved, $currentObservedDigest, observed: true);
        expect($exit)->toBe(0, $applied)->and($apply($currentObserved, $currentObservedDigest, observed: true))->toBe([$exit, $applied])
            ->and($apply($report, $digest))->toBe([$exit, $applied])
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

it('holds a former-host proposal when this application already serves its route', function (): void {
    $theme = sys_get_temp_dir().'/kitsune-import-external-route-'.bin2hex(random_bytes(8));
    mkdir($theme.'/journal', 0700, true);
    file_put_contents($theme.'/journal/theme.json', '{"entry_types":["catalogue"]}');
    file_put_contents($theme.'/journal/home.blade.php', 'Home');
    file_put_contents($theme.'/journal/entry.blade.php', 'Entry {{ $entry->title }}');
    app()->instance(ThemeRegistry::class, new ThemeRegistry($theme));

    try {
        $this->home->update(['base_url' => 'https://destination.example.test/edition', 'theme' => 'journal']);
        $this->context->setSite($this->home);
        Route::fallback(function (Request $request, Context $context, PublicThemePage $theme) {
            return $context->site() === null ? abort(404) : ($theme->render($request, $context->site(), 'site.home') ?? abort(404));
        })->middleware([ResolveSiteFromRequest::class, SetSiteLocale::class])->name('site.home');

        $plan = $this->journal->preview('external-host-fixture', 'wordpress:direct:v1', hash('sha256', 'source'), [
            journalFixtureDraft($this->type, 'story', 'post', '100'),
            journalFixtureDraft($this->type, 'about', 'page', '101'),
        ], true, sourceAddress: 'https://legacy.example.test/news');
        [$id, $pageId] = $this->journal->apply($plan->report(), $plan->digest());
        Entry::query()->findOrFail($id)->update(['status' => 'published']);
        Entry::query()->findOrFail($pageId)->update(['status' => 'published']);
        $inventory = json_encode([
            'source_key' => 'external-host-fixture',
            'source_blog' => 'https://legacy.example.test/news',
            'addresses' => [
                ['source_type' => 'post', 'source_id' => '100', 'url' => 'https://legacy.example.test/news/2025/01/story'],
                ['source_type' => 'page', 'source_id' => '101', 'url' => 'https://legacy.example.test/news/?page_id=101'],
            ],
        ], JSON_THROW_ON_ERROR);
        $planner = app(ImportRedirectPlan::class);
        $report = fn (): string => $planner->preview(
            $this->home, $plan->report(), $plan->digest(), $inventory, 'site.home',
        );
        $preview = fn (): array => json_decode($report(), true, flags: JSON_THROW_ON_ERROR)['rows'][0];
        $pagePreview = fn (): array => json_decode($report(), true, flags: JSON_THROW_ON_ERROR)['rows'][1];

        $beforeRoute = $report();
        expect($preview()['host_route']['request_uri'])->toBe('/news/2025/01/story')
            ->and($pagePreview()['host_route']['request_uri'])->toBe('/news/?page_id=101');
        $this->context->setSite($this->foreign);
        $this->foreign->update(['base_url' => 'https://legacy.example.test/news']);
        $this->context->setSite($this->home);
        $foreignClaim = $preview();
        expect($foreignClaim['host_route'])->toBeNull()
            ->and($foreignClaim['findings'])->toContain('former-address-not-owned')
            ->and($pagePreview()['host_route'])->toBeNull()
            ->and($pagePreview()['findings'])->toContain('former-address-not-owned');
        $this->context->setSite($this->foreign);
        $this->foreign->update(['base_url' => null]);
        $this->context->setSite($this->home);
        expect($preview()['host_route']['request_uri'])->toBe('/news/2025/01/story');

        Route::domain('unrelated.example.test')->get('/news/2025/01/story', fn () => 'Other resource')->name('unrelated-host-route');
        expect($preview()['host_route']['request_uri'])->toBe('/news/2025/01/story');

        // A named Site at another prefix proves this application serves the old host.
        // Its hostless sibling claim can then answer the old URL across Org boundaries.
        $this->context->setSite($this->sibling);
        $this->sibling->update(['base_url' => 'https://legacy.example.test/blog']);
        $this->context->setSite($this->foreign);
        $this->foreign->update(['base_url' => '/news']);
        $this->context->setSite($this->home);
        expect(app(SiteAddressResolver::class)->resolve(Request::create('https://legacy.example.test/news/2025/01/story'))?->id)
            ->toBe($this->foreign->id);
        $hostlessClaim = $preview();
        expect($hostlessClaim['host_route'])->toBeNull()
            ->and($hostlessClaim['findings'])->toContain('former-address-not-owned')
            ->and(fn () => $planner->apply(
                $this->home, $plan->report(), $plan->digest(), $inventory, 'site.home',
                $beforeRoute, ImportRedirectPlan::digest($beforeRoute),
            ))->toThrow(DomainException::class, 'former addresses or destinations changed');
        $this->context->setSite($this->sibling);
        $this->sibling->update(['base_url' => null]);
        $this->context->setSite($this->foreign);
        $this->foreign->update(['base_url' => null]);
        $this->context->setSite($this->home);
        expect($preview()['host_route']['request_uri'])->toBe('/news/2025/01/story');

        Route::domain('legacy.example.test')->get('/news/2025/01/story', fn () => 'Host resource');
        $this->get('https://legacy.example.test/news/2025/01/story')->assertOk()->assertSee('Host resource');
        $this->context->setSite($this->home);

        $held = $preview();
        expect($held['host_route'])->toBeNull()
            ->and($held['findings'])->toContain('former-address-not-owned')
            ->and(fn () => $planner->apply(
                $this->home, $plan->report(), $plan->digest(), $inventory, 'site.home',
                $beforeRoute, ImportRedirectPlan::digest($beforeRoute),
            ))->toThrow(DomainException::class, 'former addresses or destinations changed')
            ->and(SiteEntryRedirect::query()->count())->toBe(0);

        $rootPlan = $this->journal->preview('root-host-fixture', 'wordpress:direct:v1', hash('sha256', 'root-source'), [
            journalFixtureDraft($this->type, 'root-story', 'post', '101'),
        ], true, sourceAddress: 'https://legacy-root.example.test/');
        [$rootId] = $this->journal->apply($rootPlan->report(), $rootPlan->digest());
        Entry::query()->findOrFail($rootId)->update(['status' => 'published']);
        $rootInventory = json_encode([
            'source_key' => 'root-host-fixture',
            'source_blog' => 'https://legacy-root.example.test/',
            'addresses' => [['source_type' => 'post', 'source_id' => '101', 'url' => 'https://legacy-root.example.test/?p=101']],
        ], JSON_THROW_ON_ERROR);
        Route::get('/', fn () => 'Host homepage')->name('home');
        $rootReport = $planner->preview(
            $this->home, $rootPlan->report(), $rootPlan->digest(), $rootInventory, 'site.home',
        );
        $rootRow = json_decode($rootReport, true, flags: JSON_THROW_ON_ERROR)['rows'][0];
        expect($rootRow['host_route']['request_uri'])->toBe('/?p=101')
            ->and($rootRow['findings'])->not->toContain('former-address-not-owned');
    } finally {
        (new Filesystem)->deleteDirectory($theme);
    }
});

it('holds a former-host proposal when a bound entry route reaches another Org Site', function (): void {
    $theme = sys_get_temp_dir().'/kitsune-import-bound-route-'.bin2hex(random_bytes(8));
    mkdir($theme.'/journal', 0700, true);
    file_put_contents($theme.'/journal/theme.json', '{"entry_types":["catalogue"]}');
    file_put_contents($theme.'/journal/home.blade.php', 'Home');
    file_put_contents($theme.'/journal/entry.blade.php', 'Entry {{ $entry->title }}');
    app()->instance(ThemeRegistry::class, new ThemeRegistry($theme));

    try {
        $this->home->update(['base_url' => 'https://destination.example.test/edition', 'theme' => 'journal']);
        $this->context->setSite($this->home);
        Route::domain('legacy.example.test')->get('/news/2025/01/story', function (Context $context) {
            return (string) $context->site()?->id;
        })->middleware(ResolveSiteFromRequest::class)->name('site.home');
        Route::fallback(fn () => 'Site fallback')->name('site.home');

        $plan = $this->journal->preview('bound-route-fixture', 'wordpress:direct:v1', hash('sha256', 'source'), [
            journalFixtureDraft($this->type, 'story', 'post', '100'),
        ], true, sourceAddress: 'https://legacy.example.test/news');
        [$id] = $this->journal->apply($plan->report(), $plan->digest());
        Entry::query()->findOrFail($id)->update(['status' => 'published']);
        $inventory = json_encode([
            'source_key' => 'bound-route-fixture',
            'source_blog' => 'https://legacy.example.test/news',
            'addresses' => [['source_type' => 'post', 'source_id' => '100', 'url' => 'https://legacy.example.test/news/2025/01/story']],
        ], JSON_THROW_ON_ERROR);
        $planner = app(ImportRedirectPlan::class);
        $report = fn (): string => $planner->preview(
            $this->home, $plan->report(), $plan->digest(), $inventory, 'site.home',
        );
        $beforeClaim = $report();
        expect(json_decode($beforeClaim, true, flags: JSON_THROW_ON_ERROR)['rows'][0]['host_route']['request_uri'])
            ->toBe('/news/2025/01/story');

        $this->context->setSite($this->foreign);
        $this->foreign->update(['base_url' => '/news']);
        $this->get('https://legacy.example.test/news/2025/01/story')->assertOk()->assertSee((string) $this->foreign->id);
        $this->context->setSite($this->home);
        $held = json_decode($report(), true, flags: JSON_THROW_ON_ERROR)['rows'][0];
        expect($held['host_route'])->toBeNull()
            ->and($held['findings'])->toContain('former-address-not-owned')
            ->and(fn () => $planner->apply(
                $this->home, $plan->report(), $plan->digest(), $inventory, 'site.home',
                $beforeClaim, ImportRedirectPlan::digest($beforeClaim),
            ))->toThrow(DomainException::class, 'former addresses or destinations changed')
            ->and(SiteEntryRedirect::query()->count())->toBe(0);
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
            <item><title>Article</title><link>https://fixture.example.test/blog/article</link>
              <wp:post_id>17</wp:post_id><wp:post_type>post</wp:post_type>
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

        foreach ([
            "<p>First\nSecond</p>", "<strong>First</strong>\nSecond",
            "<p>a\n<br>b</p>", "<p>a<br class=\"x\">\nb</p>", "<p>a<br> \nb</p>",
            "<p><strong>Heading\n</strong>Body</p>", "Text <a href=x>\nLink</a>",
        ] as $classicBody) {
            [$classicLineStatus, $classicLineBytes] = $preview($classicBody);
            $classicLinePlan = ImportPlan::restore($classicLineBytes);
            expect($classicLineStatus)->toBe(1)
                ->and($classicLinePlan->complete)->toBeFalse()
                ->and($classicLinePlan->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-classic-layout-needs-review',
                    'source_id' => '17', 'field' => 'source_body',
                ])
                ->and(Entry::count())->toBe(0);
        }
        [$alreadyMarkedStatus] = $preview("<p>First</p>\n<p>Second</p>");
        expect($alreadyMarkedStatus)->toBe(0);

        foreach ([
            '<div>Alpha</div><div>Beta</div>',
            '<table><tr><td>Cell1</td><td>Cell2</td></tr></table>',
            '<dl><dt>Term</dt><dd>Definition</dd></dl>',
            '<h1>First</h1><p>Body</p>',
            '<h5>Fifth</h5><p>Body</p>',
            '<h6>Sixth</h6><p>Body</p>',
            '<hr><p>After</p>',
            '<p><span class="highlight">Emphasis</span></p>',
            '<ol start="5"><li>Five</li></ol>',
            '<ol reversed><li>Last first</li></ol>',
            '<ol><li value="5">Five</li></ol>',
            '<p class="has-text-align-center">Centered</p>',
            '<p id="anchor">Link target</p>',
            '<p><a href="sms:+15551234567">Text us</a></p>',
            '<p><a href="webcal://fixture.example.test/calendar.ics">Calendar</a></p>',
            '<p><a href="java&#x73;cript:alert(1)">Unsafe link</a></p>',
        ] as $unsupportedMarkup) {
            [$layoutStatus, $layoutBytes] = $preview($unsupportedMarkup);
            $layoutPlan = ImportPlan::restore($layoutBytes);
            expect($layoutStatus)->toBe(1)
                ->and($layoutPlan->complete)->toBeFalse()
                ->and($layoutPlan->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-source-markup-needs-review',
                    'source_id' => '17', 'field' => 'source_body',
                ])
                ->and($layoutBytes)->not->toContain($unsupportedMarkup)
                ->and(file_get_contents($export))->toContain($unsupportedMarkup)
                ->and(fn () => app(ImportJournal::class)->apply($layoutPlan->report(), $layoutPlan->digest()))
                ->toThrow(DomainException::class)
                ->and(Entry::count())->toBe(0);
        }
        [$inlineStatus, $inlineBytes] = $preview('<p><span>A</span><span>B</span></p>');
        expect($inlineStatus)->toBe(0)
            ->and(ImportPlan::restore($inlineBytes)->records[0]['values']['source_body'])->toBe('<p>AB</p>');
        [$headingStatus, $headingBytes] = $preview('<!-- wp:heading {"level":2} --><h2>Second</h2><!-- /wp:heading -->');
        expect($headingStatus)->toBe(0)
            ->and(ImportPlan::restore($headingBytes)->records[0]['values']['source_body'])->toBe('<h2>Second</h2>');
        [$unsupportedHeadingStatus, $unsupportedHeadingBytes] = $preview(
            '<!-- wp:heading {"level":6} --><h2>Styled as six</h2><!-- /wp:heading -->',
        );
        $unsupportedHeadingPlan = ImportPlan::restore($unsupportedHeadingBytes);
        expect($unsupportedHeadingStatus)->toBe(1)
            ->and($unsupportedHeadingPlan->complete)->toBeFalse()
            ->and($unsupportedHeadingPlan->findings)->toContain([
                'position' => 1, 'code' => 'wordpress-finding-body-wordpress-block-needs-review',
                'source_id' => '17', 'field' => 'source_body', 'source_byte_offset' => 0,
            ])
            ->and($unsupportedHeadingBytes)->not->toContain('Styled as six')
            ->and(file_get_contents($export))->toContain('Styled as six')
            ->and(fn () => app(ImportJournal::class)->apply($unsupportedHeadingPlan->report(), $unsupportedHeadingPlan->digest()))
            ->toThrow(DomainException::class)
            ->and(Entry::count())->toBe(0);

        $paginated = '<p>One</p><!--nextpage--><p>Two</p>';
        [$paginationStatus, $paginationBytes] = $preview($paginated);
        $paginationPlan = ImportPlan::restore($paginationBytes);
        expect($paginationStatus)->toBe(1)
            ->and($paginationPlan->complete)->toBeFalse()
            ->and($paginationPlan->findings)->toContain([
                'position' => 1, 'code' => 'wordpress-finding-body-wordpress-pagination-needs-review',
                'source_id' => '17', 'field' => 'source_body',
            ])
            ->and($paginationBytes)->not->toContain($paginated)
            ->and(file_get_contents($export))->toContain($paginated)
            ->and(fn () => app(ImportJournal::class)->apply($paginationPlan->report(), $paginationPlan->digest()))
            ->toThrow(DomainException::class)
            ->and(Entry::count())->toBe(0);

        foreach ([
            'Intro<!-- wp:latest-posts /-->Outro',
            'Intro<!-- wp:latest-posts --><!-- /wp:latest-posts -->Outro',
            'Intro<!-- wp:latest-posts --><p>Stored fallback</p><!-- /wp:latest-posts -->Outro',
            'Intro<!-- wp:block {"ref":42} /-->Outro',
            '<p title="<!-- wp:latest-posts /-->">Intro</p>',
            '<p>Intro</p><!-- off <!-- wp:latest-posts /-->',
            '<!-- wp:paragraph {"metadata":{"\u0062indings":{"content":{"source":"core/post-meta","args":{"key":"hero"}}}}} --><p>Stored fallback</p><!-- /wp:paragraph -->',
        ] as $unrenderedBlock) {
            [$blockStatus, $blockBytes] = $preview($unrenderedBlock);
            $blockPlan = ImportPlan::restore($blockBytes);
            expect($blockStatus)->toBe(1)
                ->and($blockPlan->complete)->toBeFalse()
                ->and($blockPlan->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-wordpress-block-needs-review',
                    'source_id' => '17', 'field' => 'source_body',
                    'source_byte_offset' => strpos($unrenderedBlock, '<!-- wp:'),
                ])
                ->and($blockBytes)->not->toContain($unrenderedBlock)
                ->and(file_get_contents($export))->toContain($unrenderedBlock)
                ->and(fn () => app(ImportJournal::class)->apply($blockPlan->report(), $blockPlan->digest()))
                ->toThrow(DomainException::class)
                ->and(Entry::count())->toBe(0);
        }

        // Both multibyte text and an earlier allowed block precede the held comment.
        [$offsetStatus, $offsetBytes] = $preview('<!-- wp:paragraph --><p>Café</p><!-- /wp:paragraph --><!-- wp:latest-posts /-->');
        expect($offsetStatus)->toBe(1)
            ->and(ImportPlan::restore($offsetBytes)->findings)->toContain([
                'position' => 1, 'code' => 'wordpress-finding-body-wordpress-block-needs-review',
                'source_id' => '17', 'field' => 'source_body', 'source_byte_offset' => 55,
            ]);
        $legacyBytes = str_replace(',"source_byte_offset":55', '', $offsetBytes);
        expect(ImportPlan::restore($legacyBytes)->complete)->toBeFalse();
        foreach (['-1', 'null', '"55"'] as $invalidOffset) {
            $invalidBytes = str_replace('"source_byte_offset":55', '"source_byte_offset":'.$invalidOffset, $offsetBytes);
            expect(fn () => ImportPlan::restore($invalidBytes))->toThrow(InvalidArgumentException::class);
        }

        foreach ([
            '[contact-form-7 id="123"]', '[3dviewer]', '[my.plugin/]',
            '[[contact-form-7 id="123"]', '[[contact-form-7 id="123"]]',
            '[[foo]] text [/foo]', '[foo a="[[x"]]',
        ] as $token) {
            [$shortcodeStatus, $shortcodeBytes] = $preview('Intro '.$token.' Outro');
            $shortcodePlan = ImportPlan::restore($shortcodeBytes);
            expect($shortcodeStatus)->toBe(1)
                ->and($shortcodePlan->complete)->toBeFalse()
                ->and($shortcodePlan->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-wordpress-shortcode-needs-review',
                    'source_id' => '17', 'field' => 'source_body',
                ])
                ->and($shortcodeBytes)->not->toContain($token)
                ->and(file_get_contents($export))->toContain($token)
                ->and(Entry::count())->toBe(0);
        }
        [$literalStatus] = $preview('<p>Docs show &lt;img&gt; as text.</p>');
        expect($literalStatus)->toBe(0)
            ->and($preview("2 < 3\n4")[0])->toBe(0);

        foreach ([
            '<p>Copy</p><img src="https://fixture.example.test/uploads/photo.jpg">',
            '<!-- wp:embed --><p>https://fixture.example.test/uploads/photo.jpg</p><!-- /wp:embed -->',
            '<div style="background-image:url(https://fixture.example.test/uploads/photo.jpg)">Cover</div>',
            '<div style=background-image:url(https://fixture.example.test/uploads/photo.jpg)>Cover</div>',
            '<div style="background-image:&#117;rl(https://fixture.example.test/uploads/photo.jpg)">Cover</div>',
            '<table background=https://fixture.example.test/uploads/photo.jpg><tr><td>Cover</td></tr></table>',
            '<style>.cover{background:url(https://fixture.example.test/uploads/photo.jpg)}</style><p>Cover</p>',
            '<div data-image="https://fixture.example.test/uploads/photo.jpg">Cover</div>',
            '<div data-background="/uploads/photo.jpg">Cover</div>',
            '<p>Intro</p><image src="https://cdn.fixture.example.test/photo.jpg">',
            '<p>Intro</p><input type=image src=https://cdn.fixture.example.test/photo.jpg>',
            '<p>Intro</p><link rel=stylesheet href=https://cdn.fixture.example.test/theme.css>',
            '<p><a href="https://fixture.example.test/wp-content/uploads/photo.jpg">A download</a></p>',
        ] as $mediaBody) {
            [$mediaStatus, $mediaBytes] = $preview($mediaBody);
            expect($mediaStatus)->toBe(1)
                ->and(ImportPlan::restore($mediaBytes)->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-inline-media-needs-rehosting',
                    'source_id' => '17', 'field' => 'source_body',
                ])->and($mediaBytes)->not->toContain('photo.jpg');
        }

        foreach ([
            "Intro\n\nhttps://www.youtube.com/watch?v=x\n\nMore",
            '<!-- wp:paragraph --><p>https://www.youtube.com/watch?v=x</p><!-- /wp:paragraph -->',
        ] as $embedBody) {
            [$embedStatus, $embedBytes] = $preview($embedBody);
            $embedPlan = ImportPlan::restore($embedBytes);
            expect($embedStatus)->toBe(1)
                ->and($embedPlan->complete)->toBeFalse()
                ->and($embedPlan->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-wordpress-autoembed-needs-review',
                    'source_id' => '17', 'field' => 'source_body',
                ])
                ->and($embedBytes)->not->toContain('youtube.com')
                ->and(file_get_contents($export))->toContain('youtube.com')
                ->and(fn () => app(ImportJournal::class)->apply($embedPlan->report(), $embedPlan->digest()))
                ->toThrow(DomainException::class)
                ->and(Entry::count())->toBe(0);
        }

        foreach ([
            '<p style="background-image:image-set(\'https://cdn.fixture.example.test/photo.jpg\' 1x)">Cover</p>',
            '<p style="background:u\72l(https://cdn.fixture.example.test/photo.jpg)">Cover</p>',
            '<style>@\69mport "https://cdn.fixture.example.test/theme.css";</style><p>Cover</p>',
            '<p style="color:red">Styled</p>',
        ] as $styleBody) {
            [$styleStatus, $styleBytes] = $preview($styleBody);
            $stylePlan = ImportPlan::restore($styleBytes);
            expect($styleStatus)->toBe(1)
                ->and($stylePlan->complete)->toBeFalse()
                ->and($stylePlan->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-source-style-needs-review',
                    'source_id' => '17', 'field' => 'source_body',
                ])
                ->and(fn () => app(ImportJournal::class)->apply($stylePlan->report(), $stylePlan->digest()))
                ->toThrow(DomainException::class)
                ->and(Entry::count())->toBe(0);
        }

        foreach ([
            '<p>lead</p>'.str_repeat('<span>', 255).'deep'.str_repeat('</span>', 255).'<p>tail</p>',
            '<p>Leading</p>'.str_repeat('<div>', 300)
                .'<span style=background:url(https://fixture.example.test/uploads/photo.jpg)>Cover</span>'
                .str_repeat('</div>', 300),
        ] as $stoppedMarkup) {
            [$markupStatus, $markupBytes] = $preview($stoppedMarkup);
            $markupPlan = ImportPlan::restore($markupBytes);
            expect($markupStatus)->toBe(1)
                ->and($markupPlan->complete)->toBeFalse()
                ->and($markupPlan->findings)->toContain([
                    'position' => 1, 'code' => 'wordpress-finding-body-markup-not-parseable',
                    'source_id' => '17', 'field' => 'source_body',
                ])
                ->and($markupBytes)->not->toContain('tail', 'photo.jpg')
                ->and(file_get_contents($export))->toContain($stoppedMarkup)
                ->and(fn () => app(ImportJournal::class)->apply($markupPlan->report(), $markupPlan->digest()))
                ->toThrow(DomainException::class)
                ->and(Entry::count())->toBe(0);
        }

        [$protectedStatus, $protectedBytes] = $preview($fullBody, 'fixture-password');
        expect($protectedStatus)->toBe(1)
            ->and(array_column(ImportPlan::restore($protectedBytes)->findings, 'code'))->toContain('wordpress-finding-body-is-password-protected')
            ->and($protectedBytes)->not->toContain('fixture-password', 'with emphasis')
            ->and($preview($fullBody, override: ['--wordpress-body' => ['post=unavailable']])[0])->toBe(1);

        [$protectedStatus, $protectedBytes] = $preview($fullBody, '<![CDATA[fixture-password]]>', [
            '--wordpress-body' => [], '--source-review' => true,
        ]);
        $protected = ImportPlan::restore($protectedBytes);
        expect($protectedStatus)->toBe(1)
            ->and($protected->complete)->toBeFalse()
            ->and($protected->findings)->toContain([
                'position' => 0, 'code' => 'wordpress-finding-password-protected-row-needs-review', 'source_id' => '17',
            ])
            ->and($protected->records)->toBe([])
            ->and($protected->sourceReview?->formerAddresses)->toBe([])
            ->and((new WordPressWxrExport)->addressInventory(
                $export, 'https://fixture.example.test/blog', 'wordpress-body-fixture', ['post'],
            )['addresses'])->toBe([])
            ->and($protectedBytes)->not->toContain('fixture-password', 'with emphasis', 'blog/article')
            ->and(fn () => $this->journal->apply($protected->report(), $protected->digest()))->toThrow(DomainException::class)
            ->and(ImportSource::count())->toBe(0)
            ->and(Entry::count())->toBe(0);

        expect($preview($fullBody)[0])->toBe(0)
            ->and((new WordPressWxrExport)->addressInventory(
                $export, 'https://fixture.example.test/blog', 'wordpress-body-fixture', ['post'],
            )['addresses'])->toBe([
                ['source_type' => 'post', 'source_id' => '17', 'url' => 'https://fixture.example.test/blog/article'],
            ]);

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
        $reference = ['url' => $url, 'attachment_id' => '40', 'descriptor_sha256' => $descriptor->descriptorHash(), 'pairing_basis' => 'url-path'];
        $inventory = $temporary.'/inline.json';
        $reviewed = [
            'source_type' => 'post', 'source_id' => '17', 'body_sha256' => hash('sha256', $inlineBody),
            'relation' => 'illustration', 'images' => [$reference, $reference],
        ];
        $inlineOptions = ['--media-manifest' => $manifest, '--media-root' => $temporary, '--wordpress-inline-media' => $inventory];
        $heldBodies = [
            [str_replace('alt="First"', 'alt="First" srcset="'.$url.' 2x"', $inlineBody), 'body-inline-media-needs-rehosting'],
            [str_replace('alt="First"', 'alt="First" title="Layout diagram"', $inlineBody), 'body-source-markup-needs-review'],
            [str_replace('alt="First"', 'alt="First" class="wp-block-image"', $inlineBody), 'body-source-markup-needs-review'],
            [str_replace('<figure><img', '<figure><blockquote>Quote</blockquote><img', $inlineBody), 'body-source-markup-needs-review'],
            [$inlineBody.'<a href="/wp-content/uploads/extra.jpg">Other file</a>', 'body-inline-media-needs-rehosting'],
            [$inlineBody.'[gallery ids="40"]', 'body-inline-media-needs-rehosting'],
            [str_replace('<!-- wp:image -->', '<!-- wp:image {"id":40} -->', $inlineBody), 'body-wordpress-block-needs-review'],
        ];
        foreach ($heldBodies as [$unsafeBody, $finding]) {
            file_put_contents($inventory, json_encode([array_replace($reviewed, [
                'body_sha256' => hash('sha256', $unsafeBody),
            ])], JSON_THROW_ON_ERROR));
            [$unsafeStatus, $unsafeReport] = $preview($unsafeBody, override: $inlineOptions, attachment: $attachment);
            expect($unsafeStatus)->toBe(1)
                ->and(array_column(ImportPlan::restore($unsafeReport)->findings, 'code'))
                ->toContain('wordpress-finding-'.$finding);
        }
        $unrelatedFigure = $inlineBody.'<figure><blockquote>Quote</blockquote><figcaption>Author</figcaption></figure>';
        file_put_contents($inventory, json_encode([array_replace($reviewed, [
            'body_sha256' => hash('sha256', $unrelatedFigure),
        ])], JSON_THROW_ON_ERROR));
        [$figureStatus, $figureReport] = $preview($unrelatedFigure, override: $inlineOptions, attachment: $attachment);
        expect($figureStatus)->toBe(0)
            ->and(ImportPlan::restore($figureReport)->records[0]['values']['source_body'])
            ->toContain('<figure><blockquote>Quote</blockquote><figcaption>Author</figcaption></figure>');
        file_put_contents($inventory, json_encode([array_replace($reviewed, ['images' => [$reference]])], JSON_THROW_ON_ERROR));
        [$heldStatus, $heldBytes] = $preview($inlineBody, override: $inlineOptions, attachment: $attachment);
        expect($heldStatus)->toBe(1)
            ->and(array_column(ImportPlan::restore($heldBytes)->findings, 'code'))
            ->toContain('wordpress-finding-inline-image-inventory-mismatch');
        $manual = array_replace($reviewed, ['images' => [
            array_replace($reference, ['pairing_basis' => 'operator-reviewed']), $reference,
        ]]);
        file_put_contents($inventory, json_encode([$manual], JSON_THROW_ON_ERROR));
        [$manualStatus, $manualReport] = $preview($inlineBody, override: $inlineOptions, attachment: $attachment);
        expect($manualStatus)->toBe(0)
            ->and(ImportPlan::restore($manualReport)->sourceNotices)->toContain([
                'position' => 1, 'code' => 'wordpress-inline-pairing-needs-review',
                'source_id' => '17', 'field' => 'source_body',
            ]);
        [$combinedStatus, $combinedReport] = $preview(
            $inlineBody,
            override: $inlineOptions,
            postMeta: '<category domain="category" nicename="review-fixture">Review fixture term</category>',
            attachment: $attachment,
        );
        $combined = ImportPlan::restore($combinedReport);
        expect($combinedStatus)->toBe(0)
            ->and($combined->sourceNotices)->toContain(
                ['position' => 1, 'code' => 'wordpress-inline-pairing-needs-review', 'source_id' => '17', 'field' => 'source_body'],
                ['position' => 1, 'code' => 'wordpress-taxonomy-links-not-imported', 'source_id' => '17'],
            )
            ->and($combined->digest())->not->toBe(ImportPlan::restore($manualReport)->digest());
        file_put_contents($inventory, json_encode([$reviewed], JSON_THROW_ON_ERROR));
        [$stockInlineStatus, $stockInlineReport] = $preview($inlineBody, override: $inlineOptions, attachment: $attachment);
        expect($stockInlineStatus)->toBe(0);

        $sourceLayout = str_replace('<!-- wp:image -->', '<!-- wp:image {"id":40,"sizeSlug":"large"} -->', $inlineBody);
        $staticHtml = str_replace(['<!-- wp:image -->', '<!-- /wp:image -->'], '', $inlineBody);
        $bodyReview = $temporary.'/static-bodies.json';
        $reviewedSource = [
            'format' => 1, 'source_key' => 'wordpress-body-fixture', 'source_blog' => 'https://fixture.example.test/blog',
            'rows' => [['source_type' => 'post', 'source_id' => '17', 'body_sha256' => hash('sha256', $sourceLayout), 'html' => $staticHtml]],
        ];
        file_put_contents($bodyReview, json_encode($reviewedSource, JSON_THROW_ON_ERROR));
        $staticOptions = $inlineOptions + ['--wordpress-reviewed-bodies' => $bodyReview];
        [$wrongInlineStatus, $wrongInlineReport] = $preview($sourceLayout, override: $staticOptions, attachment: $attachment);
        expect($wrongInlineStatus)->toBe(1)
            ->and(array_column(ImportPlan::restore($wrongInlineReport)->findings, 'code'))
            ->toContain('wordpress-finding-inline-image-inventory-mismatch');

        file_put_contents($inventory, json_encode([array_replace($reviewed, [
            'body_sha256' => hash('sha256', $staticHtml),
        ])], JSON_THROW_ON_ERROR));
        [$staleStatus, $staleReport] = $preview($sourceLayout.'<p>New source text.</p>', override: $staticOptions, attachment: $attachment);
        expect($staleStatus)->toBe(1)
            ->and(array_column(ImportPlan::restore($staleReport)->findings, 'code'))
            ->toContain('wordpress-finding-reviewed-static-body-source-mismatch')
            ->and(Entry::count())->toBe(2);
        [$protectedStatus, $protectedReport] = $preview($sourceLayout, 'fixture-password', $staticOptions, attachment: $attachment);
        expect($protectedStatus)->toBe(1)
            ->and(array_column(ImportPlan::restore($protectedReport)->findings, 'code'))->toContain('wordpress-finding-body-is-password-protected')
            ->and($protectedReport)->not->toContain('fixture-password', '<p>Before.</p>');

        $wrongBlog = array_replace($reviewedSource, ['source_blog' => 'https://other.example.test/blog']);
        file_put_contents($bodyReview, json_encode($wrongBlog, JSON_THROW_ON_ERROR));
        [$wrongBlogStatus, $wrongBlogOutput] = $preview($sourceLayout, override: $staticOptions, attachment: $attachment);
        expect($wrongBlogStatus)->toBe(1)
            ->and($wrongBlogOutput)->toContain('The reviewed WordPress bodies must identify the selected source');
        file_put_contents($bodyReview, json_encode($reviewedSource, JSON_THROW_ON_ERROR));
        [$inlineStatus, $inlineReport] = $preview($sourceLayout, override: $staticOptions, attachment: $attachment);
        $unchangedExport = file_get_contents($export);
        expect($preview($sourceLayout, override: $staticOptions, attachment: $attachment))->toBe([$inlineStatus, $inlineReport])
            ->and(file_get_contents($export))->toBe($unchangedExport)->toContain($sourceLayout)
            ->and(Entry::count())->toBe(2);
        $inlinePlan = ImportPlan::restore($inlineReport);
        expect($inlinePlan->findings)->toBe([])
            ->and($inlineStatus)->toBe(0)
            ->and($inlinePlan->digest())->not->toBe(ImportPlan::restore($stockInlineReport)->digest())
            ->and($inlinePlan->sourceNotices)->toContain([
                'position' => 1, 'code' => 'wordpress-body-reviewed-static-output', 'source_id' => '17', 'field' => 'source_body',
            ])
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

        Gate::shouldReceive('allows')->once()->andReturn(false);
        expect(InlineMediaPresentation::staffUrls($updated, $this->home, $updated->values['source_body']))->toBe([])
            ->and(InlineMediaPresentation::staffUrls($updated, $this->sibling, $updated->values['source_body']))->toBe([])
            ->and(InlineMediaPresentation::staffUrls($updated, $this->foreign, $updated->values['source_body']))->toBe([]);

    } finally {
        (new Filesystem)->deleteDirectory($temporary);
    }
});

it('holds source bodies whose invalid bytes could hide inline media from the parser', function (): void {
    $storage = FieldStorage::create([
        'handle' => 'source_body', 'type' => 'rich_text', 'settings' => [],
        'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create([
        'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id,
        'label' => 'Body', 'is_required' => false,
    ]);

    foreach (["\0", "\xFF"] as $invalidByte) {
        $body = '<p>Leading</p>'.$invalidByte
            .'<span style=background:url(https://fixture.example.test/uploads/photo.jpg)>Cover</span>';
        $source = [
            'sha256' => hash('sha256', $body), 'blog' => 'https://fixture.example.test/blog',
            'rows' => [[
                'id' => '17', 'type' => 'post', 'status' => 'publish', 'parent' => '0',
                'slug' => 'article', 'title' => 'Article', 'utc' => '2025-01-01 12:00:00',
                'content_sha256' => hash('sha256', $body), 'body' => $body, 'meta' => [],
            ]],
        ];
        $plan = app(WordPressSourceInput::class)->preview(
            'direct', $source, 'invalid-body-fixture', '{"blocked":false,"groups":[]}',
            ['post' => $this->type->id], true, [], null, ['post' => 'source_body'],
        );

        expect($plan->complete)->toBeFalse()
            ->and($plan->findings)->toContain([
                'position' => 1, 'code' => 'wordpress-finding-body-source-bytes-unverified',
                'source_id' => '17', 'field' => 'source_body',
            ])
            ->and($plan->report())->not->toContain('photo.jpg')
            ->and(Entry::count())->toBe(0);
    }
});

it('scans comment-separated classic whitespace within the selected body budget', function (): void {
    $storage = FieldStorage::create([
        'handle' => 'source_body', 'type' => 'rich_text', 'settings' => [],
        'pii_class' => 'none', 'cardinality' => 1,
    ]);
    Field::create([
        'entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id,
        'label' => 'Body', 'is_required' => false,
    ]);
    $body = '<p>a</p>'.str_repeat("\n<!---->", 65000).'<p>b</p>';
    $source = [
        'sha256' => hash('sha256', $body), 'blog' => 'https://fixture.example.test/blog',
        'rows' => [[
            'id' => '17', 'type' => 'post', 'status' => 'publish', 'parent' => '0',
            'slug' => 'article', 'title' => 'Article', 'utc' => '2025-01-01 12:00:00',
            'content_sha256' => hash('sha256', $body), 'body' => $body, 'meta' => [],
        ]],
    ];
    $plan = app(WordPressSourceInput::class)->preview(
        'direct', $source, 'comment-separated-fixture', '{"blocked":false,"groups":[]}',
        ['post' => $this->type->id], true, [], null, ['post' => 'source_body'],
    );

    expect(strlen($body))->toBeLessThan(524288)
        ->and($plan->complete)->toBeTrue()
        ->and($plan->findings)->toBe([])
        ->and($plan->records[0]['values']['source_body'])->toContain('<p>a</p>', '<p>b</p>')
        ->and(Entry::count())->toBe(0);

    $nested = str_repeat('<!--wp:a', 65535).'-->';
    $source['sha256'] = hash('sha256', $nested);
    $source['rows'][0]['content_sha256'] = hash('sha256', $nested);
    $source['rows'][0]['body'] = $nested;
    $held = app(WordPressSourceInput::class)->preview(
        'direct', $source, 'nested-marker-fixture', '{"blocked":false,"groups":[]}',
        ['post' => $this->type->id], true, [], null, ['post' => 'source_body'],
    );
    expect($held->complete)->toBeFalse()
        ->and($held->findings)->toContain([
            'position' => 1, 'code' => 'wordpress-finding-body-wordpress-block-needs-review',
            'source_id' => '17', 'field' => 'source_body', 'source_byte_offset' => 0,
        ]);
});

it('holds numbers that change before field validation in JSON and CSV', function (string $format, string $number): void {
    $storage = FieldStorage::create(['handle' => 'price', 'type' => 'number', 'pii_class' => 'none', 'cardinality' => 1]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Price']);
    $source = $format === 'json'
        ? '[{"source_type":"article","source_id":"42","entry_type":"catalogue","title":"First","slug":"first","values":{"price":'.$number.'}}]'
        : <<<CSV
            source_type,source_id,entry_type,title,slug,values_json
            article,first,catalogue,First,first,"{""price"":$number}"
            article,second,catalogue,Second,second,"{""price"":1.20}"
            CSV;

    $plan = app(StructuredDraftInput::class)->preview($format, 'catalogue', $source, ['catalogue' => $this->type->id], true);
    expect($plan->complete)->toBeFalse()
        ->and($plan->findings)->toBe($format === 'json'
            ? [['position' => 0, 'code' => 'structured-inexact-number']]
            : [['position' => 1, 'code' => 'structured-inexact-number', 'field' => 'values_json']])
        ->and(array_column($plan->records, 'source_id'))->toBe($format === 'json' ? [] : ['second'])
        ->and(fn () => $this->journal->apply($plan->report(), $plan->digest()))
        ->toThrow(DomainException::class, 'incomplete report')
        ->and(Entry::count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);
})->with(['json', 'csv'])->with(['1.23000000000000001', '1e-400']);

it('applies equivalent decimal spellings from a structured review without duplicating drafts', function (): void {
    $storage = FieldStorage::create(['handle' => 'price', 'type' => 'number', 'pii_class' => 'none', 'cardinality' => 1]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Price']);
    $source = <<<'JSON'
        [
            {"source_type":"article","source_id":"1","entry_type":"catalogue","title":"First","slug":"first","values":{"price":1.20}},
            {"source_type":"article","source_id":"2","entry_type":"catalogue","title":"Second","slug":"second","values":{"price":12e-1}}
        ]
        JSON;

    $plan = app(StructuredDraftInput::class)->preview('json', 'catalogue', $source, ['catalogue' => $this->type->id], true);
    expect($plan->complete)->toBeTrue();
    $ids = $this->journal->apply($plan->report(), $plan->digest());
    expect($this->journal->apply($plan->report(), $plan->digest()))->toBe($ids)
        ->and(Entry::query()->get()->map(fn (Entry $entry) => $entry->values['price'])->all())->toBe([1.2, 1.2]);
});

it('holds registered reader numbers that change during validation or report encoding', function (string $setting, string $digits, float $price, bool $wrapped = false): void {
    $storage = FieldStorage::create(['handle' => 'price', 'type' => 'number', 'pii_class' => 'none', 'cardinality' => 2]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Price']);
    $row = ['source_type' => 'item', 'entry_type' => 'item', 'title' => 'Device'];
    $before = ini_set($setting, $digits);
    expect($before)->not->toBeFalse();
    try {
        [$status, $output] = previewJournalReader(['blockers' => [], 'notices' => []], rows: [
            $row + ['source_id' => '41', 'slug' => 'first', 'values' => (object) ['price' => [1.25]]],
            $row + ['source_id' => '42', 'slug' => 'second', 'values' => (object) ['price' => $wrapped ? new ArrayObject([1.25, $price]) : [1.25, $price]]],
        ]);
        $plan = ImportPlan::restore($output);
        expect($plan->complete)->toBeFalse()
            ->and($status)->toBe(1)
            ->and($plan->findings)->toBe([['position' => 2, 'code' => 'invalid-record']])
            ->and(array_column($plan->records, 'source_id'))->toBe(['41'])
            ->and(Entry::count())->toBe(0)->and(ImportSource::count())->toBe(0);
    } finally {
        ini_set($setting, (string) $before);
    }
})->with([
    'validation' => ['precision', '14', 1.230000000000001],
    'encoding' => ['serialize_precision', '3', 1.234],
    'object wrapping a number' => ['serialize_precision', '3', 1.234, true],
]);

it('checks approved numbers before writing drafts or staging media after a precision change', function (bool $media): void {
    $storage = FieldStorage::create(['handle' => 'price', 'type' => 'number', 'pii_class' => 'none', 'cardinality' => 1]);
    Field::create(['entry_type_id' => $this->type->id, 'field_storage_id' => $storage->id, 'label' => 'Price']);
    $drafts = [
        journalFixtureDraft($this->type),
        journalFixtureDraft($this->type, 'second', sourceId: '43') + ['values' => (object) ['price' => 1.23]],
    ];
    $disk = Storage::fake(MediaDisks::PRIVATE);
    $assets = [];
    $root = sys_get_temp_dir().'/kitsune-import-number-'.bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $before = ini_set('precision', '14');
    expect($before)->not->toBeFalse();
    try {
        if ($media) {
            $assetType = EntryType::create(['handle' => 'catalogue_asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true]);
            $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWQAAAAASUVORK5CYII=', true);
            file_put_contents($root.'/photo.png', $image);
            $assets[] = new ImportMediaAsset('attachment', '01', 'photo.png', 'photo.png', strlen($image), hash('sha256', $image), $assetType->id);
        }
        $plan = $this->journal->preview('catalogue', 'json:v1', hash('sha256', 'fixture'), $drafts, true, $assets, $root);
        expect($plan->complete)->toBeTrue();
        $report = $plan->report();
        $digest = $plan->digest();
        ini_set('precision', '2');

        expect($this->journal->executionReport($report, $digest)['state'])->toBe('not-started')
            ->and(fn () => $media
                ? $this->journal->stageMedia($report, $digest, $root)
                : $this->journal->apply($report, $digest))->toThrow(DomainException::class, 'number')
            ->and($disk->allFiles())->toBe([])
            ->and(Entry::count())->toBe(0)->and(ImportExecution::count())->toBe(0)->and(ImportSource::count())->toBe(0);

        if (! $media) {
            ini_set('precision', '14');
            $ids = $this->journal->apply($report, $digest);
            expect(Entry::findOrFail($ids[1])->values['price'])->toBe(1.23);

            ini_set('precision', '2');
            expect($this->journal->apply($report, $digest))->toBe($ids)
                ->and(Entry::count())->toBe(2);
        }
    } finally {
        ini_set('precision', (string) $before);
        if (is_file($root.'/photo.png')) {
            unlink($root.'/photo.png');
        }
        rmdir($root);
    }
})->with([false, true]);

it('holds cyclic reader values before normalizing draft fields', function (): void {
    $values = new stdClass;
    $values->nested = [$values];
    $draft = journalFixtureDraft($this->type) + ['values' => $values];
    $plan = $this->journal->preview('catalogue', 'json:v1', hash('sha256', 'fixture'), [$draft], true);
    expect($plan->complete)->toBeFalse()
        ->and($plan->findings)->toBe([['position' => 1, 'code' => 'invalid-record']])
        ->and($plan->records)->toBe([]);
});

it('requires exact destination spelling before applying an approved report', function (string $option, string $alias): void {
    $plan = $this->journal->preview('catalogue', 'json', hash('sha256', 'snapshot'), [journalFixtureDraft($this->type)], true);
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $path = tempnam(sys_get_temp_dir(), 'kitsune-destination-');
    if ($path === false) {
        throw new RuntimeException('Could not allocate fixture input.');
    }

    try {
        file_put_contents($path, $plan->report());
        $apply = [
            'action' => 'apply', 'path' => $path, '--org' => 'home', '--site' => 'home', '--approval' => $plan->digest(),
        ];
        $this->context->setSite($this->foreign);
        expect($kernel->call('kitsune:import-drafts', [$option => $alias] + $apply))->toBe(1)
            ->and($this->context->site())->toBe($this->foreign)
            ->and(DB::table('import_executions')->count())->toBe(0)
            ->and(DB::table('entries')->count())->toBe(0)
            ->and($kernel->call('kitsune:import-drafts', $apply))->toBe(0)
            ->and($this->context->site())->toBe($this->foreign)
            ->and(DB::table('entries')->sole()->site_id)->toBe($this->home->id);
    } finally {
        unlink($path);
    }
})->with([['--org', 'HOME'], ['--site', 'HOME'], ['--org', 'homé'], ['--site', 'homé']]);
