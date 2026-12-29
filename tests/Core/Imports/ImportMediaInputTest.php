<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Kitsune\Core\Console\ImportDraftsCommand;
use Kitsune\Core\Imports\ImportJournal;
use Kitsune\Core\Imports\ImportMediaAsset;
use Kitsune\Core\Imports\ImportMediaInput;
use Kitsune\Core\Imports\ImportMediaReservations;
use Kitsune\Core\Imports\ImportPlan;
use Kitsune\Core\Imports\StructuredDraftInput;
use Kitsune\Core\Media\MediaBytes;
use Kitsune\Core\Media\MediaCustody;
use Kitsune\Core\Media\MediaCustodyFailure;
use Kitsune\Core\Media\MediaDisks;
use Kitsune\Core\Media\MediaLibrary;
use Kitsune\Core\Media\SanitisesSvg;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Field;
use Kitsune\Core\Models\FieldStorage;
use Kitsune\Core\Models\ImportExecution;
use Kitsune\Core\Models\ImportMapping;
use Kitsune\Core\Models\ImportMediaReservation;
use Kitsune\Core\Models\ImportSource;
use Kitsune\Core\Models\MediaFile;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $this->mediaFixture = sys_get_temp_dir().'/kitsune-import-media-'.bin2hex(random_bytes(8));
    mkdir($this->mediaFixture.'/inside', 0700, true);
    $this->mediaBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWQAAAAASUVORK5CYII=', true);
    $this->mediaPath = $this->mediaFixture.'/inside/photo.png';
    file_put_contents($this->mediaPath, $this->mediaBytes);
    $this->descriptor = new ImportMediaAsset(
        'image', '0042', 'photo.png', 'photo.png', strlen($this->mediaBytes), hash('sha256', $this->mediaBytes),
    );
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->mediaFixture);
});

it('reports repeated source identities across draft input and the media manifest', function (): void {
    $context = app(Context::class);
    try {
        $org = Org::create(['name' => 'Imports', 'slug' => 'imports']);
        $context->setOrg($org);
        $site = Site::create(['handle' => 'fixtures', 'slug' => 'fixtures', 'name' => 'Fixtures']);
        $context->setSite($site);
        EntryType::create(['handle' => 'catalogue', 'name' => 'Catalogue', 'plural_name' => 'Catalogues']);
        $disk = Storage::fake(MediaDisks::PRIVATE);

        $input = $this->mediaFixture.'/drafts.json';
        $manifest = $this->mediaFixture.'/media.json';
        $report = $this->mediaFixture.'/review.json';
        $root = $this->mediaFixture.'/inside';
        $descriptor = $this->descriptor->descriptor();
        file_put_contents($input, '[{"source_type":"article","source_id":"0042","entry_type":"catalogue","title":"Draft","slug":"draft"}]');
        file_put_contents($manifest, json_encode([
            array_replace($descriptor, ['source_type' => 'article']),
            $descriptor,
            array_replace($descriptor, ['original_name' => 'second.png']),
        ], JSON_THROW_ON_ERROR));

        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));
        $run = static function (string $action, string $path, array $options = []) use ($kernel): array {
            $output = new BufferedOutput;
            $exit = $kernel->call('kitsune:import-drafts', [
                'action' => $action, 'path' => $path, '--org' => 'imports', '--site' => 'fixtures', ...$options,
            ], $output);

            return [$exit, $output->fetch()];
        };

        [$exit, $bytes] = $run('preview', $input, [
            '--source' => 'catalogue', '--format' => 'json', '--type' => ['catalogue=catalogue'], '--complete' => true,
            '--media-manifest' => $manifest, '--media-root' => $root,
        ]);
        expect($exit)->toBe(1)->and($bytes)->toStartWith('{');
        $plan = ImportPlan::restore($bytes);
        expect($plan->complete)->toBeFalse()
            ->and($plan->findings)->toBe([
                ['position' => 2, 'code' => 'repeated-source-identity', 'source_id' => '0042'],
                ['position' => 4, 'code' => 'repeated-source-identity', 'source_id' => '0042'],
            ])
            ->and(array_column($plan->records, 'source_type'))->toBe(['article'])
            ->and(array_map(static fn (ImportMediaAsset $asset): array => $asset->descriptor(), $plan->media))->toBe([$descriptor]);

        file_put_contents($report, $bytes);
        $approval = ['--approval' => $plan->digest()];
        expect($run('digest', $report)[0])->toBe(1)
            ->and($run('stage-media', $report, $approval + ['--media-root' => $root])[0])->toBe(1)
            ->and($run('apply', $report, $approval)[0])->toBe(1)
            ->and(Entry::count())->toBe(0)
            ->and(ImportSource::count())->toBe(0)
            ->and(ImportExecution::count())->toBe(0)
            ->and(ImportMediaReservation::count())->toBe(0)
            ->and($disk->allFiles())->toBe([]);
    } finally {
        $context->forget();
    }
});

it('hands the writer a private verified copy even if the source changes after verification', function (): void {
    $root = $this->mediaFixture.'/inside';
    expect(ImportMediaInput::inspect($root, $this->descriptor))->toBe(['extension' => 'png', 'mime' => 'image/png']);

    $copy = null;
    $verified = ImportMediaInput::withVerifiedCopy($root, $this->descriptor, function (string $path) use (&$copy): string {
        $copy = $path;
        expect($path)->not->toBe($this->mediaPath)
            ->and(fileperms($path) & 0777)->toBe(0600);
        file_put_contents($this->mediaPath, str_repeat('x', strlen($this->mediaBytes)));

        return file_get_contents($path);
    });

    expect($verified)->toBe($this->mediaBytes)
        ->and(is_file($copy))->toBeFalse()
        ->and(fn () => ImportMediaInput::withVerifiedCopy($root, $this->descriptor, fn () => throw new LogicException('Unexpected write.')))
        ->toThrow(DomainException::class, 'differs from the approved bytes');
});

it('refuses an escaped source and checks the file type even when the digest is correct', function (): void {
    $root = $this->mediaFixture.'/inside';
    $outside = $this->mediaFixture.'/outside.png';
    file_put_contents($outside, $this->mediaBytes);
    symlink($outside, $root.'/outside.png');

    $make = fn (string $path, string $name): ImportMediaAsset => new ImportMediaAsset(
        'image', '0042', $path, $name, strlen($this->mediaBytes), hash('sha256', $this->mediaBytes)
    );

    expect(fn () => $make('../outside.png', 'photo.png'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ImportMediaInput::inspect($root, $make('outside.png', 'photo.png')))
        ->toThrow(DomainException::class, 'inside the import media directory')
        ->and(fn () => ImportMediaInput::inspect($root, $make('photo.png', 'photo.jpg')))
        ->toThrow(DomainException::class, 'not accepted by the media library');
});

it('refuses ambiguous media manifest JSON in preview and accepts the corrected inventory', function (): void {
    $context = app(Context::class);
    try {
        $org = Org::create(['name' => 'Imports', 'slug' => 'imports']);
        $context->setOrg($org);
        $site = Site::create(['handle' => 'fixtures', 'slug' => 'fixtures', 'name' => 'Fixtures']);
        $context->setSite($site);
        $type = EntryType::create([
            'handle' => 'imported_asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true,
        ]);
        $disk = Storage::fake(MediaDisks::PRIVATE);
        $manifest = $this->mediaFixture.'/manifest.json';
        $input = $this->mediaFixture.'/records.json';
        file_put_contents($input, '[]');
        $descriptor = array_replace($this->descriptor->descriptor(), ['entry_type_id' => $type->id]);
        $bytes = json_encode([$descriptor], JSON_THROW_ON_ERROR);
        $kernel = app(Kernel::class);
        $kernel->registerCommand(app(ImportDraftsCommand::class));

        $preview = function (string $manifestBytes) use ($kernel, $manifest, $input): array {
            file_put_contents($manifest, $manifestBytes);
            $output = new BufferedOutput;
            $exit = $kernel->call('kitsune:import-drafts', [
                'action' => 'preview', 'path' => $input, '--org' => 'imports', '--site' => 'fixtures',
                '--source' => 'fixtures', '--format' => 'json', '--complete' => true,
                '--media-manifest' => $manifest, '--media-root' => $this->mediaFixture.'/inside',
            ], $output);

            return [$exit, $output->fetch()];
        };

        foreach (['[{', str_replace('"source_id":', '"source_\u0069d":"unreviewed","source_id":', $bytes)] as $invalid) {
            [$exit, $output] = $preview($invalid);
            expect($exit)->toBe(1)
                ->and($output)->toContain('The import media manifest must be valid JSON with unique object keys.');
        }

        [$exit, $output] = $preview($bytes);
        expect($exit)->toBe(0)
            ->and(ImportPlan::restore($output)->media[0]->descriptor())->toBe($descriptor)
            ->and(Entry::count())->toBe(0)
            ->and(ImportMapping::count())->toBe(0)
            ->and(ImportMediaReservation::count())->toBe(0)
            ->and($disk->allFiles())->toBe([]);
    } finally {
        $context->forget();
    }
});

it('hands verified bytes to normal Site-only private media storage', function (): void {
    $context = app(Context::class);
    try {
        $org = Org::create(['name' => 'Imports', 'slug' => 'imports']);
        $context->setOrg($org);
        $site = Site::create(['handle' => 'fixtures', 'slug' => 'fixtures', 'name' => 'Fixtures']);
        $context->setSite($site);
        $type = EntryType::create([
            'handle' => 'imported_asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true,
        ]);

        Storage::fake(MediaDisks::PRIVATE);
        $entry = ImportMediaInput::withVerifiedCopy(
            $this->mediaFixture.'/inside',
            $this->descriptor,
            fn (string $file) => MediaLibrary::store($file, $this->descriptor->originalName, $type, 'private', siteOnly: true),
        );
        $media = $entry->mediaFile()->firstOrFail();

        expect($entry->org_id)->toBe($org->id)
            ->and($entry->site_id)->toBe($site->id)
            ->and($media->visibility)->toBe('private')
            ->and($media->checksum)->toBe($this->descriptor->sha256)
            ->and($media->size_bytes)->toBe($this->descriptor->size)
            ->and(Storage::disk($media->disk)->get($media->path))->toBe($this->mediaBytes);
    } finally {
        $context->forget();
    }
});

it('can abandon and purge staged media from an old approval with a NUL byte in a title', function (): void {
    $context = app(Context::class);
    try {
        $context->setOrg(Org::create(['name' => 'Imports', 'slug' => 'imports']));
        $context->setSite(Site::create(['handle' => 'fixtures', 'slug' => 'fixtures', 'name' => 'Fixtures']));
        $type = EntryType::create(['handle' => 'article', 'name' => 'Article', 'plural_name' => 'Articles']);
        $journal = app(ImportJournal::class);
        $disk = Storage::fake(MediaDisks::PRIVATE);
        $root = $this->mediaFixture.'/inside';
        $draft = ['source_type' => 'post', 'source_id' => '1', 'entry_type_id' => $type->id, 'title' => 'Original', 'slug' => 'original'];
        $plan = $journal->preview('catalogue', 'json', hash('sha256', 'fixture'), [$draft], true, [$this->descriptor], $root);
        $report = str_replace('"Original"', '"First\u0000Last"', $plan->report());
        $old = ImportPlan::restore($report);
        $digest = $old->digest();

        expect(fn () => $journal->stageMedia($report, $digest, $root))->toThrow(DomainException::class, 'NUL byte')
            ->and(ImportExecution::count())->toBe(0)->and(ImportSource::count())->toBe(0)->and($disk->allFiles())->toBe([]);

        // Recreate the state left by an earlier version after staging and before apply.
        $source = ImportSource::create(['source_key' => $old->sourceKey]);
        $execution = ImportExecution::create(['import_source_id' => $source->id, 'plan_digest' => $digest]);
        $execution->state = 'active';
        $execution->save();
        $source->active_execution_id = $execution->id;
        $source->save();
        $ids = app(ImportMediaReservations::class)->stage($execution->id, $old, $root);

        expect($disk->allFiles())->toHaveCount(1)
            ->and(fn () => $journal->apply($report, $digest))->toThrow(DomainException::class, 'NUL byte')
            ->and($journal->executionReport($report, $digest)['state'])->toBe('active');
        $journal->abandon($report, $digest);
        expect($journal->purgeStagedMedia($report, $digest))->toBe($ids)
            ->and($disk->allFiles())->toBe([])->and($source->fresh()->active_execution_id)->toBeNull();
    } finally {
        $context->forget();
    }
});

it('stages only the media listed in the exact approval and recovers the reservation after interruption', function (): void {
    $context = app(Context::class);
    try {
        $org = Org::create(['name' => 'Reservations', 'slug' => 'reservations']);
        $context->setOrg($org);
        $site = Site::create(['handle' => 'primary', 'slug' => 'primary', 'name' => 'Primary']);
        $sibling = Site::create(['handle' => 'sibling', 'slug' => 'sibling', 'name' => 'Sibling']);
        $context->setSite($site);
        $journal = app(ImportJournal::class);
        $asset = $this->descriptor;
        $root = $this->mediaFixture.'/inside';
        $disk = Storage::fake(MediaDisks::PRIVATE);
        $plan = $journal->preview('catalogue', 'json', hash('sha256', 'fixture'), [], true, [$asset], $root);
        $incomplete = $journal->preview('catalogue', 'json', hash('sha256', 'fixture'), [], true, [$asset]);
        expect($plan->complete)->toBeTrue()
            ->and($incomplete->findings)->toBe([['position' => 1, 'code' => 'unavailable-media-asset']])
            ->and($plan->media[0]->descriptor())->toBe($asset->descriptor())
            ->and(fn () => $journal->stageMedia($plan->report(), 'wrong', $root))->toThrow(DomainException::class, 'differs from the approved')
            ->and($disk->allFiles())->toBe([])
            ->and(ImportMediaReservation::count())->toBe(0);

        $refuse = true;
        ImportMediaReservation::updating(static function () use (&$refuse): ?bool {
            return $refuse ? false : null;
        });
        expect(fn () => $journal->stageMedia($plan->report(), $plan->digest(), $root))
            ->toThrow(RuntimeException::class, 'receipt was refused');
        $reservation = ImportMediaReservation::query()->firstOrFail();
        expect($reservation->staged)->toBeFalse()
            ->and($disk->allFiles())->toBe([$reservation->path])
            ->and($disk->get($reservation->path))->toBe($this->mediaBytes);

        $refuse = false;
        $disk->put($reservation->path, str_repeat('x', $asset->size));
        $resume = new ImportJournal($context);
        expect(fn () => $resume->stageMedia($plan->report(), $plan->digest(), $root))
            ->toThrow(DomainException::class, 'does not match')
            ->and($disk->get($reservation->path))->toBe(str_repeat('x', $asset->size))
            ->and($reservation->fresh()->staged)->toBeFalse();

        $disk->put($reservation->path, $this->mediaBytes);
        expect($resume->stageMedia($plan->report(), $plan->digest(), $root))->toBe([$reservation->id])
            ->and($reservation->fresh()->staged)->toBeTrue()
            ->and($resume->stageMedia($plan->report(), $plan->digest(), $root))->toBe([$reservation->id])
            ->and($disk->allFiles())->toBe([$reservation->path])
            ->and(fn () => $resume->apply($plan->report(), $plan->digest()))->toThrow(DomainException::class, 'final import custody');

        $journal->abandon($plan->report(), $plan->digest());
        $replacement = $journal->preview('catalogue', 'json', hash('sha256', 'later fixture'), [], true, [$asset], $root);
        expect($replacement->findings)->toBe([['position' => 1, 'code' => 'mapped-media-conflict']])
            ->and($disk->allFiles())->toBe([$reservation->path]);

        $disk->put($reservation->managed_path, 'unconfirmed bytes');
        expect(fn () => $journal->purgeStagedMedia($plan->report(), $plan->digest()))
            ->toThrow(DomainException::class, 'uncommitted managed file')
            ->and($disk->get($reservation->path))->toBe($this->mediaBytes)
            ->and($disk->get($reservation->managed_path))->toBe('unconfirmed bytes');
        $disk->delete($reservation->managed_path);

        expect($journal->purgeStagedMedia($plan->report(), $plan->digest()))->toBe([$reservation->id])
            ->and($journal->purgeStagedMedia($plan->report(), $plan->digest()))->toBe([$reservation->id])
            ->and($disk->allFiles())->toBe([])
            ->and($reservation->fresh()->staging_purged)->toBeTrue();
        $replacement = $journal->preview('catalogue', 'json', hash('sha256', 'later fixture'), [], true, [$asset], $root);
        expect($replacement->complete)->toBeTrue()
            ->and($journal->stageMedia($replacement->report(), $replacement->digest(), $root)[0])->not->toBe($reservation->id);

        $context->setSite($sibling);
        expect(fn () => $resume->stageMedia($plan->report(), $plan->digest(), $root))->toThrow(DomainException::class, 'different Org or Site');
    } finally {
        $context->forget();
    }
});

it('finalizes a staged media mapping and links it after a rollback without creating another managed object', function (): void {
    $context = app(Context::class);
    try {
        $org = Org::create(['name' => 'Adoption', 'slug' => 'adoption']);
        $context->setOrg($org);
        $site = Site::create(['handle' => 'primary', 'slug' => 'primary', 'name' => 'Primary']);
        $context->setSite($site);
        $type = EntryType::create(['handle' => 'article', 'name' => 'Article', 'plural_name' => 'Articles']);
        $mediaType = EntryType::create(['handle' => 'asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true]);
        $field = FieldStorage::create([
            'handle' => 'lead_image', 'type' => 'relation', 'settings' => ['targetTypes' => ['asset']], 'cardinality' => 1, 'pii_class' => 'none',
        ]);
        Field::create(['entry_type_id' => $type->id, 'field_storage_id' => $field->id, 'label' => 'Lead image']);

        $asset = new ImportMediaAsset('image', '0042', 'photo.png', 'photo.png', $this->descriptor->size, $this->descriptor->sha256, $mediaType->id);
        $journal = app(ImportJournal::class);
        $root = $this->mediaFixture.'/inside';
        $disk = Storage::fake(MediaDisks::PRIVATE);
        $input = app(StructuredDraftInput::class);
        $links = ['lead_image' => [['source_type' => 'image', 'source_id' => '0042']]];
        $csv = "source_type,source_id,entry_type,title,slug,links_json\narticle,draft,article,Draft,draft,\""
            .str_replace('"', '""', json_encode($links, JSON_THROW_ON_ERROR))."\"\n";
        $plan = $input->preview('csv', 'catalogue', $csv, ['article' => $type->id], true, [$asset], $root);
        $mediaStatus = fn (): array => $journal->executionReport($plan->report(), $plan->digest())['media'];
        expect($plan->complete)->toBeTrue()
            ->and($mediaStatus()[0])->toBe(['source_type' => 'image', 'source_id' => '0042', 'outcome' => 'pending', 'entry_id' => null])
            ->and(fn () => $journal->apply($plan->report(), $plan->digest()))->toThrow(DomainException::class, 'Stage the approved media');

        $mediaType->update(['settings' => ['accepts' => ['jpeg']]]);
        expect(fn () => $journal->apply($plan->report(), $plan->digest()))
            ->toThrow(DomainException::class, 'destination schema changed')
            ->and($journal->preview('catalogue', 'json', hash('sha256', 'fixture'), [], true, [$asset], $root)->findings)
            ->toBe([['position' => 1, 'code' => 'unsupported-media-format']]);
        $mediaType->update(['settings' => []]);

        [$reservationId] = $journal->stageMedia($plan->report(), $plan->digest(), $root);
        $reservation = ImportMediaReservation::findOrFail($reservationId);
        $changedDuringPreparation = false;
        ImportMediaReservation::updated(static function (ImportMediaReservation $updated) use ($mediaType, &$changedDuringPreparation): void {
            if (! $changedDuringPreparation && $updated->wasChanged('managed_sha256')) {
                $changedDuringPreparation = true;
                $mediaType->update(['settings' => ['accepts' => ['jpeg']]]);
            }
        });
        expect(fn () => $journal->apply($plan->report(), $plan->digest()))
            ->toThrow(DomainException::class, 'destination schema changed')
            ->and($changedDuringPreparation)->toBeTrue()
            ->and($reservation->fresh()->entry_id)->toBeNull()
            ->and($mediaStatus()[0]['outcome'])->toBe('staged')
            ->and($disk->exists($reservation->managed_path))->toBeFalse();
        $mediaType->update(['settings' => []]);

        $refuse = true;
        ImportMapping::creating(static function () use (&$refuse): ?bool {
            return $refuse ? false : null;
        });

        expect(fn () => $journal->apply($plan->report(), $plan->digest()))->toThrow(RuntimeException::class, 'media mapping was refused')
            ->and(Entry::count())->toBe(0)
            ->and(MediaFile::count())->toBe(0)
            ->and($reservation->fresh()->entry_id)->toBeNull()
            ->and($mediaStatus()[0]['outcome'])->toBe('staged')
            ->and(fn () => $journal->purgeStagedMedia($plan->report(), $plan->digest()))
            ->toThrow(DomainException::class, 'completed or abandoned approved report')
            ->and($reservation->fresh()->managed_sha256)->toBe($asset->sha256)
            ->and($disk->get($reservation->managed_path))->toBe($this->mediaBytes);

        $refuse = false;
        $disk->put($reservation->managed_path, 'unexpected managed object');
        expect(fn () => $journal->apply($plan->report(), $plan->digest()))
            ->toThrow(DomainException::class, 'differs from the prepared media checksum')
            ->and($disk->get($reservation->managed_path))->toBe('unexpected managed object');
        $disk->put($reservation->managed_path, $this->mediaBytes);
        $disk->delete($reservation->path);

        [$draft] = $journal->apply($plan->report(), $plan->digest());
        $id = $reservation->fresh()->entry_id;
        $file = MediaFile::query()->where('entry_id', $id)->firstOrFail();
        expect($file->path)->toBe($reservation->managed_path)
            ->and($file->visibility)->toBe('private')
            ->and($mediaStatus()[0])->toBe(['source_type' => 'image', 'source_id' => '0042', 'outcome' => 'finalized', 'entry_id' => $id])
            ->and($file->checksum)->toBe($asset->sha256)
            ->and(Entry::findOrFail($draft)->relationState())->toBe([$field->id => [$id]])
            ->and(ImportMapping::count())->toBe(2)
            ->and($journal->apply($plan->report(), $plan->digest()))->toBe([$draft])
            ->and(MediaFile::count())->toBe(1)
            ->and($disk->allFiles('media'))->toBe([$file->path]);

        $disk->put($reservation->path, 'different staged object');
        expect(fn () => $journal->purgeStagedMedia($plan->report(), $plan->digest()))
            ->toThrow(DomainException::class, 'differs from the approved asset')
            ->and($disk->get($reservation->path))->toBe('different staged object');

        $disk->put($reservation->path, $this->mediaBytes);
        $disk->put($file->path, 'different managed object');
        expect(fn () => $journal->purgeStagedMedia($plan->report(), $plan->digest()))
            ->toThrow(DomainException::class, 'no longer matches')
            ->and($disk->get($reservation->path))->toBe($this->mediaBytes);

        $disk->put($file->path, $this->mediaBytes);
        expect(fn () => $journal->purgeStagedMedia($plan->report(), str_repeat('0', 64)))
            ->toThrow(DomainException::class, 'differs from the approved report')
            ->and($journal->purgeStagedMedia($plan->report(), $plan->digest()))->toBe([$reservationId])
            ->and($disk->exists($reservation->path))->toBeFalse()
            ->and($disk->get($file->path))->toBe($this->mediaBytes)
            ->and($journal->purgeStagedMedia($plan->report(), $plan->digest()))->toBe([$reservationId])
            ->and($mediaStatus()[0]['outcome'])->toBe('finalized');

        $json = json_encode([[
            'source_type' => 'article', 'source_id' => 'draft', 'entry_type' => 'article', 'title' => 'Revised draft', 'slug' => 'draft',
            'links' => $links,
        ]], JSON_THROW_ON_ERROR);
        $rerun = $input->preview('json', 'catalogue', $json, ['article' => $type->id], true, [$asset], $root);
        expect($rerun->complete)->toBeTrue();
        [$reusedId] = $journal->stageMedia($rerun->report(), $rerun->digest(), $root);
        expect($reusedId)->not->toBe($reservationId)
            ->and($journal->apply($rerun->report(), $rerun->digest()))->toBe([$draft])
            ->and(Entry::findOrFail($draft)->title)->toBe('Revised draft')
            ->and(Entry::findOrFail($draft)->relationState())->toBe([$field->id => [$id]])
            ->and($journal->executionReport($rerun->report(), $rerun->digest())['media'][0])
            ->toBe(['source_type' => 'image', 'source_id' => '0042', 'outcome' => 'reused', 'entry_id' => $id])
            ->and($journal->purgeStagedMedia($rerun->report(), $rerun->digest()))->toBe([])
            ->and($journal->purgeStagedMedia($plan->report(), $plan->digest()))->toBe([$reservationId])
            ->and($mediaStatus()[0]['outcome'])->toBe('finalized')
            ->and(MediaFile::count())->toBe(1)
            ->and(ImportMapping::count())->toBe(2)
            ->and($disk->allFiles('imports/staging'))->toBe([]);

        $changedAsset = new ImportMediaAsset('image', '0042', 'photo.png', 'changed.png', $asset->size, $asset->sha256, $mediaType->id);
        expect($journal->preview('catalogue', 'json', hash('sha256', 'changed asset'), [], true, [$changedAsset], $root)->findings)
            ->toBe([['position' => 1, 'code' => 'mapped-media-conflict']]);

        Entry::findOrFail($id)->update(['title' => 'Independently edited asset']);
        expect($journal->preview('catalogue', 'json', hash('sha256', 'edited destination'), [], true, [$asset], $root)->findings)
            ->toBe([['position' => 1, 'code' => 'mapped-media-conflict']]);
    } finally {
        $context->forget();
    }
});

it('adopts the checkpointed SVG bytes after the preparation service changes', function (): void {
    $context = app(Context::class);
    try {
        $org = Org::create(['name' => 'Preparation', 'slug' => 'preparation']);
        $context->setOrg($org);
        $context->setSite(Site::create(['handle' => 'primary', 'slug' => 'primary', 'name' => 'Primary']));
        $type = EntryType::create(['handle' => 'artwork', 'name' => 'Artwork', 'plural_name' => 'Artworks', 'is_media' => true]);
        $disk = Storage::fake(MediaDisks::PRIVATE);
        Storage::fake('public');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><title>Original</title><rect width="1" height="1"/></svg>';
        $sanitiser = new class implements SanitisesSvg
        {
            public int $calls = 0;

            public string $title = 'Prepared';

            public function sanitise(string $svg): string
            {
                $this->calls++;

                return '<svg xmlns="http://www.w3.org/2000/svg"><title>'.$this->title.'</title><rect width="1" height="1"/></svg>';
            }
        };
        app()->instance(SanitisesSvg::class, $sanitiser);
        $root = $this->mediaFixture.'/inside';
        file_put_contents($root.'/image.svg', $svg);
        $asset = new ImportMediaAsset('artwork', 'svg-1', 'image.svg', 'image.svg', strlen($svg), hash('sha256', $svg), $type->id);
        $journal = app(ImportJournal::class);
        $plan = $journal->preview('catalogue', 'json', hash('sha256', 'svg fixture'), [], true, [$asset], $root);
        expect($plan->complete)->toBeTrue();
        [$reservationId] = $journal->stageMedia($plan->report(), $plan->digest(), $root);
        $refuse = true;
        ImportMapping::creating(static function () use (&$refuse): ?bool {
            return $refuse ? false : null;
        });
        expect(fn () => $journal->apply($plan->report(), $plan->digest()))->toThrow(RuntimeException::class, 'media mapping was refused');
        $reservation = ImportMediaReservation::findOrFail($reservationId);
        $prepared = $disk->get($reservation->managed_path);
        expect($prepared)->toContain('<title>Prepared</title>')
            ->and($reservation->managed_sha256)->toBe(hash('sha256', $prepared))
            ->and($reservation->managed_sha256)->not->toBe($asset->sha256);

        $orphan = dirname($reservation->managed_path).'/unclaimed.svg';
        $partial = $reservation->managed_path.MediaBytes::PARTIAL;
        $disk->put($orphan, $svg);
        $disk->put($partial, $prepared);
        expect(Artisan::call('kitsune:media-prune'))->toBe(0)
            ->and(Artisan::output())->toContain($orphan)->not->toContain($reservation->managed_path)
            ->and(MediaCustody::removeOrphan(DB::connection(), $reservation->disk, $reservation->managed_path))->toBe(MediaCustody::CLAIMED)
            ->and(Artisan::call('kitsune:media-prune', ['--force' => true]))->toBe(0)
            ->and($disk->exists($orphan))->toBeFalse()
            ->and($disk->get($partial))->toBe($prepared)
            ->and($disk->get($reservation->managed_path))->toBe($prepared);

        $sanitiser->title = 'Different output';
        $refuse = false;
        $journal->apply($plan->report(), $plan->digest());
        expect($sanitiser->calls)->toBe(1)
            ->and($disk->get($reservation->managed_path))->toBe($prepared)
            ->and(MediaFile::query()->sole()->checksum)->toBe($reservation->managed_sha256);
    } finally {
        $context->forget();
        app()->forgetInstance(SanitisesSvg::class);
    }
});

it('cleans an abandoned prepared object only when it matches the recorded checksum', function (): void {
    $context = app(Context::class);
    try {
        $org = Org::create(['name' => 'Abandonment', 'slug' => 'abandonment']);
        $context->setOrg($org);
        $context->setSite(Site::create(['handle' => 'primary', 'slug' => 'primary', 'name' => 'Primary']));
        $type = EntryType::create(['handle' => 'asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true]);
        $disk = Storage::fake(MediaDisks::PRIVATE);
        $asset = new ImportMediaAsset('image', '0042', 'photo.png', 'photo.png', $this->descriptor->size, $this->descriptor->sha256, $type->id);
        $journal = app(ImportJournal::class);
        $root = $this->mediaFixture.'/inside';
        $plan = $journal->preview('catalogue', 'json', hash('sha256', 'fixture'), [], true, [$asset], $root);
        [$reservationId] = $journal->stageMedia($plan->report(), $plan->digest(), $root);
        $reservation = ImportMediaReservation::findOrFail($reservationId);
        $earlierHash = hash('sha256', 'earlier preparation output');
        $reservation->managed_sha256 = $earlierHash;
        $reservation->save();
        expect(fn () => $journal->apply($plan->report(), $plan->digest()))
            ->toThrow(DomainException::class, 'preparation output changed')
            ->and($reservation->fresh()->managed_sha256)->toBe($earlierHash)
            ->and($disk->exists($reservation->managed_path))->toBeFalse();

        $reservation->managed_sha256 = $asset->sha256;
        $reservation->save();
        ImportMapping::creating(static fn (): bool => false);
        expect(fn () => $journal->apply($plan->report(), $plan->digest()))->toThrow(RuntimeException::class, 'media mapping was refused');
        $reservation = ImportMediaReservation::findOrFail($reservationId);
        $journal->abandon($plan->report(), $plan->digest());
        $mediaStatus = fn (): array => $journal->executionReport($plan->report(), $plan->digest())['media'][0];
        $disk->put($reservation->managed_path, 'earlier contents replaced');
        expect(fn () => $journal->purgeStagedMedia($plan->report(), $plan->digest()))
            ->toThrow(MediaCustodyFailure::class)
            ->and($disk->get($reservation->managed_path))->toBe('earlier contents replaced')
            ->and($disk->get($reservation->path))->toBe($this->mediaBytes)
            ->and($reservation->fresh()->staging_purged)->toBeFalse()
            ->and($mediaStatus()['outcome'])->toBe('staged');

        $disk->put($reservation->managed_path, $this->mediaBytes);
        expect($journal->purgeStagedMedia($plan->report(), $plan->digest()))->toBe([$reservationId])
            ->and($journal->purgeStagedMedia($plan->report(), $plan->digest()))->toBe([$reservationId])
            ->and($reservation->fresh()->staging_purged)->toBeTrue()
            ->and($mediaStatus())->toBe(['source_type' => 'image', 'source_id' => '0042', 'outcome' => 'purged', 'entry_id' => null])
            ->and($disk->allFiles())->toBe([])
            ->and(Entry::count())->toBe(0);
    } finally {
        $context->forget();
    }
});
