<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Support\Facades\Route;
use Kitsune\Core\KitsuneServiceProvider;
use Kitsune\Core\Media\MediaCustodyFailure;
use Kitsune\Core\Media\MediaDisks;
use Kitsune\Core\Media\MediaLibrary;

/*
 * Private media on a disk nothing serves — ADR-042 decision 4a.
 *
 * ⚠️ ASSERTED FROM CONFIG AND THE ROUTE TABLE, NOT FROM A FAKE. `Storage::fake()` replaces a disk's definition,
 * so a test that faked this disk could not see what core defined for it. These read the definition the service
 * provider wrote, and the routes Laravel registered from it.
 */

it('sends private media to core\'s own disk unless a host points it elsewhere', function (): void {
    expect(MediaLibrary::diskFor('private'))->toBe(MediaDisks::PRIVATE)
        ->and(MediaLibrary::diskFor('public'))->toBe('public');

    /* The fallback, for a host whose `config/kitsune.php` restated `media` and left the key out. */
    config(['kitsune.media.disks' => []]);

    expect(MediaLibrary::diskFor('private'))->toBe(MediaDisks::PRIVATE);
});

it('defines the disk as local and never served', function (): void {
    $disk = config('filesystems.disks.'.MediaDisks::PRIVATE);

    expect($disk['driver'] ?? null)->toBe('local')
        ->and($disk['serve'] ?? null)->toBeFalse();
});

/**
 * ⚠️ WITH ITS CONTROL, ARRANGED BECAUSE THIS HOST HAS NONE. Laravel's shipped `local` is served, but Testbench's
 * copy of it is not, so on its own "no route for this disk" would hold just as well if the route table could
 * show no served disk at all. So `local` is marked served the way a real application ships it, and the
 * framework's own registration pass is run again over the disks as core left them: it must route `local` and
 * must not route this one.
 */
it('registers no route that serves it', function (): void {
    expect(Route::has('storage.local'))->toBeFalse();

    config(['filesystems.disks.local.serve' => true]);

    /* The app has booted, so `booted()` runs each registration immediately. */
    (new FilesystemServiceProvider(app()))->boot();
    Route::getRoutes()->refreshNameLookups();

    expect(Route::has('storage.local'))->toBeTrue()
        ->and(Route::has('storage.'.MediaDisks::PRIVATE))->toBeFalse();
});

/**
 * A disk nested under another local disk is served by it whenever that one is — `local` through its signed route,
 * `public` through the symlink — whatever this one's own flag says.
 */
it('keeps its root outside every other local disk\'s root', function (): void {
    $root = rtrim((string) config('filesystems.disks.'.MediaDisks::PRIVATE.'.root'), '/').'/';

    $others = array_filter(
        (array) config('filesystems.disks'),
        static fn (mixed $disk, string $name): bool => $name !== MediaDisks::PRIVATE
            && is_array($disk) && ($disk['driver'] ?? null) === 'local',
        ARRAY_FILTER_USE_BOTH,
    );

    expect(array_keys($others))->toContain('local', 'public');

    foreach ($others as $name => $disk) {
        $otherRoot = rtrim((string) ($disk['root'] ?? ''), '/').'/';

        expect(str_starts_with($root, $otherRoot))->toBeFalse("[{$name}] is rooted at {$otherRoot}, which holds {$root}");
    }
});

/** The name is core's: a host's definition under it is replaced, because the promise is about the definition. */
it('replaces a definition a host gave the same name', function (): void {
    $config = new Repository(['filesystems' => ['disks' => [
        MediaDisks::PRIVATE => ['driver' => 'local', 'root' => '/srv/anywhere', 'serve' => true],
    ]]]);

    MediaDisks::define($config);

    expect($config->get('filesystems.disks.'.MediaDisks::PRIVATE.'.serve'))->toBeFalse()
        ->and($config->get('filesystems.disks.'.MediaDisks::PRIVATE.'.root'))->not->toBe('/srv/anywhere');
});

/**
 * ⚠️ IN `register()`, NOT `boot()`, and the placement is the guarantee. `FilesystemServiceProvider::boot()` reads
 * every disk's `serve` flag to decide which get a route, and Laravel's own providers boot before a package's — so a
 * definition written in `boot()` would come after that read, and a host's served definition under this name would
 * already have its route. Registering the provider again, without booting it, has to put core's definition back.
 */
it('writes the definition when the provider registers, before anything boots', function (): void {
    config(['filesystems.disks.'.MediaDisks::PRIVATE => ['driver' => 'local', 'root' => '/srv/anywhere', 'serve' => true]]);

    (new KitsuneServiceProvider(app()))->register();

    expect(config('filesystems.disks.'.MediaDisks::PRIVATE.'.serve'))->toBeFalse();
});

/*
 * The upload intake — ADR-042 decision 4. Livewire stages every upload here before anything has accepted it.
 */
describe('the intake disk', function (): void {
    it('is local and never served', function (): void {
        $disk = config('filesystems.disks.'.MediaDisks::INTAKE);

        /* Local is the security property: on an `s3` disk Livewire presigns a PUT that no middleware or rule sees. */
        expect($disk['driver'] ?? null)->toBe('local')
            ->and($disk['serve'] ?? null)->toBeFalse();
    });

    /** With `local` marked served as the control, for the reason the private disk's test gives. */
    it('registers no route that serves it', function (): void {
        config(['filesystems.disks.local.serve' => true]);

        (new FilesystemServiceProvider(app()))->boot();
        Route::getRoutes()->refreshNameLookups();

        expect(Route::has('storage.local'))->toBeTrue()
            ->and(Route::has('storage.'.MediaDisks::INTAKE))->toBeFalse();
    });

    /**
     * ⚠️ APART IN BOTH DIRECTIONS, AND THE SECOND ONE IS NEW. Nested under a served disk it would be served; and
     * holding another disk, the sweep — which deletes everything on this disk by age — would delete that disk's
     * files. Rooted at `storage/app/kitsune`, it would hold the private disk.
     */
    it('keeps its root apart from every other local disk\'s, in both directions', function (): void {
        $root = rtrim((string) config('filesystems.disks.'.MediaDisks::INTAKE.'.root'), '/').'/';

        $others = array_filter(
            (array) config('filesystems.disks'),
            static fn (mixed $disk, string $name): bool => $name !== MediaDisks::INTAKE
                && is_array($disk) && ($disk['driver'] ?? null) === 'local',
            ARRAY_FILTER_USE_BOTH,
        );

        expect(array_keys($others))->toContain('local', 'public', MediaDisks::PRIVATE);

        foreach ($others as $name => $disk) {
            $otherRoot = rtrim((string) ($disk['root'] ?? ''), '/').'/';

            expect(str_starts_with($root, $otherRoot))->toBeFalse("[{$name}] is rooted at {$otherRoot}, which holds {$root}")
                ->and(str_starts_with($otherRoot, $root))->toBeFalse("the intake at {$root} holds [{$name}] at {$otherRoot}");
        }
    });

    it('replaces a definition a host gave the same name, when the provider registers', function (): void {
        $config = new Repository(['filesystems' => ['disks' => [
            MediaDisks::INTAKE => ['driver' => 's3', 'bucket' => 'anywhere', 'serve' => true],
        ]]]);

        MediaDisks::define($config);

        expect($config->get('filesystems.disks.'.MediaDisks::INTAKE.'.driver'))->toBe('local')
            ->and($config->get('filesystems.disks.'.MediaDisks::INTAKE.'.serve'))->toBeFalse();

        config(['filesystems.disks.'.MediaDisks::INTAKE => ['driver' => 's3', 'bucket' => 'anywhere']]);

        (new KitsuneServiceProvider(app()))->register();

        expect(config('filesystems.disks.'.MediaDisks::INTAKE.'.driver'))->toBe('local');
    });
});

/*
 * A host's own disks against core's — Codex, #152. `define()` owns the two names, not where the host's disks are, so
 * the configuration as the host finished it is checked once every provider has booted.
 */
describe('a host disk that overlaps core\'s', function (): void {
    /** Core's two disks as `define()` writes them, beside whatever the host configured. */
    function withHostDisks(array $disks, array $links = []): Repository
    {
        $config = new Repository(['filesystems' => ['disks' => $disks, 'links' => $links]]);
        MediaDisks::define($config);

        return $config;
    }

    it('refuses a served disk, or a public link, that holds core\'s disks', function (array $disks, array $links): void {
        expect(fn () => MediaDisks::refuseOverlaps(withHostDisks($disks, $links)))
            ->toThrow(RuntimeException::class, 'Refusing to boot: core\'s [kitsune-private] disk');
    })->with([
        // Closures: the paths need the application, which does not exist while the file loads.
        'a served disk at storage/app' => [fn (): array => ['local' => ['driver' => 'local', 'root' => storage_path('app'), 'serve' => true]], fn (): array => []],
        'a public link to storage/app' => [fn (): array => [], fn (): array => [public_path('files') => storage_path('app')]],
    ]);

    /** Laravel 10 and earlier rooted `local` at `storage/app`; a disk nothing serves exposes nothing. */
    it('allows a disk nothing serves or links to hold them', function (): void {
        expect(fn () => MediaDisks::refuseOverlaps(withHostDisks(
            ['local' => ['driver' => 'local', 'root' => storage_path('app')], 'public' => ['driver' => 'local', 'root' => storage_path('app/public')]],
            [public_path('storage') => storage_path('app/public')],
        )))->not->toThrow(RuntimeException::class);
    });

    /** The sweep deletes everything on the intake disk by age, so nothing of the host's may be inside it. */
    it('refuses any disk inside core\'s, served or not', function (string $core, string $inside): void {
        expect(fn () => MediaDisks::refuseOverlaps(withHostDisks(['exports' => ['driver' => 'local', 'root' => storage_path($inside)]])))
            ->toThrow(RuntimeException::class, "core's [{$core}] disk");
    })->with([
        'inside the intake' => [MediaDisks::INTAKE, 'app/kitsune/intake/exports'],
        'inside the private disk' => [MediaDisks::PRIVATE, 'app/kitsune/private/exports'],
    ]);

    /**
     * ⚠️ THROUGH A SYMLINK, as deployments share storage: the host's disk named by the shared directory, core's through
     * the release's link to it, and core's own directory not there yet. Compared as strings they never meet.
     */
    it('sees through a symlinked storage directory', function (): void {
        $shared = sys_get_temp_dir().'/kitsune-shared-'.bin2hex(random_bytes(4));
        $release = sys_get_temp_dir().'/kitsune-release-'.bin2hex(random_bytes(4));
        mkdir($shared.'/app', 0777, true);
        symlink($shared, $release);

        try {
            $config = new Repository(['filesystems' => ['disks' => [
                'local' => ['driver' => 'local', 'root' => $shared.'/app', 'serve' => true],
                MediaDisks::INTAKE => ['driver' => 'local', 'root' => $release.'/app/kitsune/intake'],
            ]]]);

            expect(fn () => MediaDisks::refuseOverlaps($config))->toThrow(RuntimeException::class, 'kitsune-intake');
        } finally {
            unlink($release);
            rmdir($shared.'/app');
            rmdir($shared);
        }
    });

    /**
     * ⚠️ `..` WHERE THE FILESYSTEM PUTS IT — Codex, #152. `mkdir` creates a missing directory and then steps back out
     * of it, so a root of `<base>/missing/../public/intake` lands inside `<base>/public`. With its control: a root that
     * uses `..` to leave the served disk is apart from it, so `..` is resolved rather than refused on sight.
     */
    it('resolves `..` in a root as the filesystem will', function (): void {
        $base = realpath(sys_get_temp_dir()).'/kitsune-dots-'.bin2hex(random_bytes(4));
        mkdir($base.'/public', 0777, true);

        $disks = fn (string $intake): Repository => new Repository(['filesystems' => ['disks' => [
            'public' => ['driver' => 'local', 'root' => $base.'/public', 'serve' => true],
            MediaDisks::INTAKE => ['driver' => 'local', 'root' => $intake],
        ]]]);

        try {
            expect(fn () => MediaDisks::refuseOverlaps($disks($base.'/missing/../public/intake')))
                ->toThrow(RuntimeException::class, 'kitsune-intake')
                ->and(fn () => MediaDisks::refuseOverlaps($disks($base.'/public/../kitsune/intake')))
                ->not->toThrow(RuntimeException::class);
        } finally {
            rmdir($base.'/public');
            rmdir($base);
        }
    });

    /**
     * And `..` after a symlink is its target's parent, not the link's: a root reached through `<b>/link/..` lands in
     * the directory holding the link's target. Collapsed as text, it would land beside the link and miss the overlap.
     */
    it('steps back from a symlink\'s target, not from the link', function (): void {
        $a = realpath(sys_get_temp_dir()).'/kitsune-target-'.bin2hex(random_bytes(4));
        $b = realpath(sys_get_temp_dir()).'/kitsune-linker-'.bin2hex(random_bytes(4));
        mkdir($a.'/real', 0777, true);
        mkdir($a.'/exposed', 0777, true);
        mkdir($b, 0777, true);
        symlink($a.'/real', $b.'/link');

        try {
            $config = new Repository(['filesystems' => ['disks' => [
                'public' => ['driver' => 'local', 'root' => $a.'/exposed', 'serve' => true],
                MediaDisks::INTAKE => ['driver' => 'local', 'root' => $b.'/link/../exposed/intake'],
            ]]]);

            expect(fn () => MediaDisks::refuseOverlaps($config))->toThrow(RuntimeException::class, 'kitsune-intake');
        } finally {
            unlink($b.'/link');
            rmdir($b);
            rmdir($a.'/real');
            rmdir($a.'/exposed');
            rmdir($a);
        }
    });

    /** Wired where the configuration is final: after every provider has booted, which `config:cache` runs too. */
    it('is refused when the provider boots', function (): void {
        config(['filesystems.disks.exports' => ['driver' => 'local', 'root' => storage_path('app/kitsune/intake/exports')]]);

        // The application has booted, so `booted()` runs the check at once.
        expect(fn () => (new KitsuneServiceProvider(app()))->boot())->toThrow(RuntimeException::class, 'Refusing to boot');
    });
});

/*
 * Core's names redefined after core wrote them — Codex, #152. A host's own provider registers and boots after
 * core's, so the definition `define()` wrote is checked again once every provider has booted.
 */
describe('a core disk redefined after core', function (): void {
    /**
     * ⚠️ EACH DEFINITION BUILT IN THE TEST AND CHECKED BEFORE BOOT. A first version built them in nested dataset
     * closures that handed the test an empty array, so every case was refused for being blank and none for what it
     * named — the mutation run found it.
     *
     * ⚠️ CORE'S OWN DEFINITION WITH ONE KEY CHANGED, AND THE REFUSAL NAMES THAT KEY — Codex, #152, found `throw`
     * passing. The definition is compared whole, so a case missing a key core wrote would be refused for the missing
     * key rather than for the one it is about.
     */
    it('is refused when the provider boots, naming what changed', function (string $name, string $redefinition, string $changed): void {
        $written = config('filesystems.disks.'.$name);

        $definition = match ($redefinition) {
            // Livewire presigns straight to the bucket, past the endpoint's gate and rule.
            's3' => ['driver' => 's3', 'bucket' => 'anywhere'],
            // Another driver at core's own root: only the driver differs.
            'sftp at its own root' => [...$written, 'driver' => 'sftp'],
            'served' => [...$written, 'serve' => true],
            'moved' => [...$written, 'root' => storage_path('app/elsewhere')],
            // A sidecar the sweep removed, read by Livewire, becomes an exception where it expects an empty answer.
            'throwing' => [...$written, 'throw' => true],
            // Laravel's local adapter then skips symlinks rather than refusing them.
            'with a key core did not write' => [...$written, 'links' => 'skip'],
        };

        // As a host provider running after core's `register()` would leave it.
        config(['filesystems.disks.'.$name => $definition]);
        expect(config('filesystems.disks.'.$name))->toBe($definition);

        expect(fn () => (new KitsuneServiceProvider(app()))->boot())
            ->toThrow(function (RuntimeException $refused) use ($name, $changed): void {
                expect($refused->getMessage())->toContain("Refusing to boot: the [{$name}] disk is core's")
                    ->and($refused->getMessage())->toContain("changed its [{$changed}]")
                    ->and($refused->getMessage())->not->toContain('anywhere');
            });
    })->with([
        'the intake, on s3' => [MediaDisks::INTAKE, 's3', 'driver, root, serve, throw, report, bucket'],
        'the intake, on another driver at its own root' => [MediaDisks::INTAKE, 'sftp at its own root', 'driver'],
        'the intake, served' => [MediaDisks::INTAKE, 'served', 'serve'],
        'the intake, throwing' => [MediaDisks::INTAKE, 'throwing', 'throw'],
        'the intake, skipping links' => [MediaDisks::INTAKE, 'with a key core did not write', 'links'],
        'the private disk, served' => [MediaDisks::PRIVATE, 'served', 'serve'],
        'the private disk, moved' => [MediaDisks::PRIVATE, 'moved', 'root'],
        'the private disk, throwing' => [MediaDisks::PRIVATE, 'throwing', 'throw'],
    ]);

    /** The control: core's own definitions, as `register()` left them, boot — and a root written another way. */
    it('boots with the definitions core wrote', function (): void {
        expect(fn () => (new KitsuneServiceProvider(app()))->boot())->not->toThrow(RuntimeException::class);

        config(['filesystems.disks.'.MediaDisks::INTAKE.'.root' => storage_path('app/kitsune/../kitsune/intake/')]);

        expect(fn () => (new KitsuneServiceProvider(app()))->boot())->not->toThrow(RuntimeException::class);
    });
});

/*
 * Which disks the web serves, decided as the framework serves them — ADR-042 decision 5 (T12). Laravel's own shipped
 * disks and links, loaded as a host inherits them, with the cases custody has to tell apart added beside them.
 */
describe('the disks the web serves', function (): void {
    /** Laravel's shipped filesystems configuration, with core's disks written into it and these added. */
    function servedConfiguration(array $extra = []): Repository
    {
        // The repository's own framework, which the suite runs on. ⚠️ Not `base_path('vendor/…')`: that is Testbench's
        // skeleton, which holds a `vendor` only where something linked one — a checkout on CI has none.
        $laravel = require dirname(__DIR__, 3).'/vendor/laravel/framework/config/filesystems.php';

        $laravel['disks']['local']['serve'] = true;
        $laravel['disks'] = [...$laravel['disks'], ...$extra];
        $laravel['links'] = [public_path('storage') => storage_path('app/public')];

        $config = new Repository(['filesystems' => $laravel, 'kitsune' => ['media' => ['disks' => ['public' => 'public', 'private' => MediaDisks::PRIVATE]]]]);
        MediaDisks::define($config);

        return $config;
    }

    it('lists what the framework serves, and nothing it does not', function (): void {
        $config = servedConfiguration([
            's3-cdn' => ['driver' => 's3', 'bucket' => 'b', 'url' => 'https://cdn.example.test'],
            'media-cdn' => ['driver' => 'scoped', 'disk' => 's3-cdn', 'prefix' => 'x'],
            'public-scoped' => ['driver' => 'scoped', 'disk' => 'public', 'prefix' => 'p'],
            'under-public' => ['driver' => 'local', 'root' => storage_path('app/public/sub')],
            'pub-serve' => ['driver' => 'local', 'root' => storage_path('app/elsewhere'), 'serve' => true, 'visibility' => 'public'],
            'signed-scoped' => ['driver' => 'scoped', 'disk' => 'local', 'prefix' => 's'],
            'in-docroot' => ['driver' => 'local', 'root' => public_path('assets')],
        ]);

        // Testbench ships `local` unserved; Laravel ships it served, and that is the case to decide.
        expect($config->get('filesystems.disks.local.serve'))->toBeTrue()
            ->and($config->get('filesystems.disks.s3.url'))->toBeNull();

        // The whole list, not `not->toContain(a, b, …)`, which passes as soon as any one of them is missing.
        expect(MediaDisks::servedDisks($config))
            ->toEqualCanonicalizing(['public', 's3-cdn', 'media-cdn', 'public-scoped', 'under-public', 'pub-serve', 'in-docroot']);
    });

    /*
     * ...and a read-through disk wherever a half of it is served: it answers `url()` from the half that holds the file,
     * so a half written inline with a url of its own — with a root or none — or rooted in the document root, under the
     * read-through layer's prefix, serves the disk's files, and a disk rooted inside such a half is served by it (review
     * of slice 5c). Its url written on the disk is found as ever.
     */
    it('lists a read-through disk a half of which the web serves', function (): void {
        $config = servedConfiguration([
            'rt-quiet' => ['driver' => 'read-through', 'primary' => ['driver' => 'local', 'root' => storage_path('app/quiet')], 'fallback' => 'local'],
            'rt-url-half' => ['driver' => 'read-through', 'primary' => ['driver' => 'local', 'root' => storage_path('app/half'), 'url' => 'https://half.example.test'], 'fallback' => 'local'],
            'rt-docroot-half' => ['driver' => 'read-through', 'primary' => ['driver' => 'local', 'root' => public_path('half')], 'fallback' => 'local'],
            'inside-url-half' => ['driver' => 'local', 'root' => storage_path('app/half/inner')],
            // A half with no root but a url of its own: only its url says it is served.
            'rt-store-half' => ['driver' => 'read-through', 'primary' => ['driver' => 's3', 'bucket' => 'cdn', 'url' => 'https://cdn-half.example.test'], 'fallback' => 'local'],
            // A half rooted above the document root, and the read-through prefix that puts its media/ inside it.
            'app-root' => ['driver' => 'local', 'root' => dirname(public_path())],
            'rt-prefixed' => ['driver' => 'read-through', 'primary' => 'app-root', 'fallback' => 'local', 'prefix' => basename(public_path())],
        ]);

        expect(MediaDisks::servedDisks($config))->toContain('rt-url-half', 'rt-docroot-half', 'inside-url-half', 'rt-store-half', 'rt-prefixed')
            ->and(MediaDisks::servedBy($config, 'rt-store-half'))->toBeTrue()
            ->and(MediaDisks::servedBy($config, 'rt-prefixed'))->toBeTrue()
            ->and(MediaDisks::servedBy($config, 'app-root'))->toBeFalse()
            ->and(MediaDisks::servedBy($config, 'rt-quiet'))->toBeFalse()
            ->and(MediaDisks::servedBy($config, 'rt-url-half'))->toBeTrue()
            ->and(MediaDisks::servedBy($config, 'rt-docroot-half'))->toBeTrue()
            ->and(MediaDisks::servedBy($config, 'inside-url-half'))->toBeTrue();
    });

    // ...and one Laravel could not build — a half not configured, or halves naming each other — serves nothing, and stops
    // nothing that asks what is served: a disk nothing uses is never built (review of slice 5c).
    it('serves nothing through a read-through disk Laravel could not build', function (): void {
        $config = servedConfiguration([
            'rt-gone' => ['driver' => 'read-through', 'primary' => 'local', 'fallback' => 'gone'],
            'loop-a' => ['driver' => 'read-through', 'primary' => 'loop-b', 'fallback' => 'local'],
            'loop-b' => ['driver' => 'read-through', 'primary' => 'loop-a', 'fallback' => 'local'],
        ]);

        $limit = ini_get('memory_limit');
        // A missing cycle guard fails here, not by growing into a laptop's unlimited memory: this file runs before the
        // prune test that caps the same cycle (review of slice 5c).
        ini_set('memory_limit', (string) (memory_get_usage(true) + 128 * 1024 * 1024));

        try {
            expect(MediaDisks::servedBy($config, 'rt-gone'))->toBeFalse()
                ->and(MediaDisks::servedBy($config, 'loop-a'))->toBeFalse()
                ->and(MediaDisks::servedBy($config, 'loop-b'))->toBeFalse()
                // Not `not->toContain(a, b, …)`, which passes as soon as any one of them is missing (see above).
                ->and(array_intersect(['rt-gone', 'loop-a', 'loop-b'], MediaDisks::servedDisks($config)))->toBe([]);
        } finally {
            ini_set('memory_limit', $limit);
        }
    });

    /*
     * A disk of a host's own driver that nothing names or serves is never built to be asked whether it is served, whether
     * it forms a cycle, or whether it nests inside a disk that lists: built so, every trash and read-only check created its
     * root, and one whose halves led back to it recursed until memory ran out (review of slice 5c, twice).
     */
    it('builds no disk of a host\'s own driver that nothing uses', function (string $setup): void {
        $built = 0;
        $root = sys_get_temp_dir().'/kitsune-host-unused-'.bin2hex(random_bytes(4));
        Storage::extend('counting', static function ($app, array $config) use (&$built) {
            $built++;

            return $app['filesystem']->createLocalDriver($config);
        });
        // Its build recurses — over itself, or through a read-through disk configured over it.
        // Built under the manager's own name: named after its half, Laravel refuses it before building anything.
        Storage::extend('mirror-self', static fn ($app) => $app['filesystem']->createReadThroughDriver(['driver' => 'read-through', 'primary' => 'host-self', 'fallback' => 'local']));
        Storage::extend('mirror-y', static fn ($app) => $app['filesystem']->createReadThroughDriver(['driver' => 'read-through', 'primary' => 'loop-y', 'fallback' => 'local'], 'host-x'));
        config(match ($setup) {
            'counting' => ['filesystems.disks.host-archive' => ['driver' => 'counting', 'root' => $root]],
            'self' => ['filesystems.disks.host-self' => ['driver' => 'mirror-self']],
            default => [
                'filesystems.disks.host-x' => ['driver' => 'mirror-y'],
                'filesystems.disks.loop-y' => ['driver' => 'read-through', 'primary' => 'host-x', 'fallback' => 'local'],
            ],
        });
        $limit = ini_get('memory_limit');
        // A missing guard fails the test, not by growing into a laptop's unlimited memory.
        ini_set('memory_limit', (string) (memory_get_usage(true) + 128 * 1024 * 1024));

        try {
            $served = MediaDisks::servedDisks(config());
            $disk = ['counting' => 'host-archive', 'self' => 'host-self', 'cycle' => 'host-x'][$setup];

            expect($served)->not->toContain($disk)
                ->and(MediaDisks::within(config(), $disk, 'public', build: false))->toBeFalse()
                ->and(MediaDisks::cycles(config(), $setup === 'cycle' ? 'loop-y' : $disk))->toBeFalse()
                ->and($built)->toBe(0)
                ->and(is_dir($root))->toBeFalse();
        } finally {
            ini_set('memory_limit', $limit);
            exec('rm -rf '.escapeshellarg($root));
        }
    })->with(['one that would create its root' => 'counting', 'one built over itself' => 'self', 'one a configured read-through disk reads through' => 'cycle']);

    it('refuses a scoped cycle, naming the disk', function (): void {
        $config = servedConfiguration([
            'loop-a' => ['driver' => 'scoped', 'disk' => 'loop-b', 'prefix' => 'a'],
            'loop-b' => ['driver' => 'scoped', 'disk' => 'loop-a', 'prefix' => 'b'],
        ]);

        expect(fn () => MediaDisks::servedDisks($config))->toThrow(RuntimeException::class, 'cycle');
    });
});

/*
 * Disks that cannot keep the promise — ADR-042 decision 5 (T13). Asked of the configuration the application runs with,
 * because a local disk is compared by the directory its instance writes to.
 */
describe('unsafe and coinciding media disks', function (): void {
    afterEach(fn () => Storage::forgetDisk(['public', MediaDisks::PRIVATE, 'twin', 'cdn', 'linked', 'open', 'scoped-public']));

    it('refuses a configuration where withdrawing would keep a file public', function (array $disks, string $private, string $words): void {
        config(['filesystems.disks' => [...config('filesystems.disks'), ...$disks], 'kitsune.media.disks.private' => $private]);
        config(['filesystems.links' => [public_path('storage') => storage_path('app/public'), public_path('linked') => storage_path('app/linked')]]);

        expect(fn () => MediaDisks::refuseUnsafeMediaDisks(config()))->toThrow(RuntimeException::class, $words);
    })->with([
        // Closures where a path is built: the application does not exist while the file loads.
        'the same disk' => [[], 'public', 'share their media/ directory'],
        'two names for one root' => [fn (): array => ['twin' => ['driver' => 'local', 'root' => storage_path('app/public')]], 'twin', 'share their media/ directory'],
        'private inside public\'s media/' => [fn (): array => ['twin' => ['driver' => 'local', 'root' => storage_path('app/public/media/x')]], 'twin', 'share their media/ directory'],
        'a private disk with a url' => [fn (): array => ['cdn' => ['driver' => 'local', 'root' => storage_path('app/cdn'), 'url' => 'https://cdn.example.test']], 'cdn', 'kitsune.media.disks.private'],
        'a private S3 disk with public visibility' => [['s3-open' => ['driver' => 's3', 'bucket' => 'separate', 'visibility' => 'public']], 's3-open', 'S3 ACL'],
        'a private S3 disk with a public-read option' => [['s3-open' => ['driver' => 's3', 'bucket' => 'separate', 'options' => ['ACL' => 'public-read']]], 's3-open', 'S3 ACL'],
        'a scoped private S3 disk with a base grant' => [[
            's3-open' => ['driver' => 's3', 'bucket' => 'separate', 'options' => ['GrantRead' => 'fixture']],
            'scoped-open' => ['driver' => 'scoped', 'disk' => 's3-open', 'prefix' => 'media', 'visibility' => 'private'],
        ], 'scoped-open', 'S3 ACL'],
        'a private disk a link exposes' => [fn (): array => ['linked' => ['driver' => 'local', 'root' => storage_path('app/linked')]], 'linked', 'kitsune.media.disks.private'],
        'a private disk served publicly' => [fn (): array => ['open' => ['driver' => 'local', 'root' => storage_path('app/open'), 'serve' => true, 'visibility' => 'public']], 'open', 'kitsune.media.disks.private'],
        // Under the document root, with nothing in the configuration saying the web serves it — review.
        'a private disk in the document root' => [fn (): array => ['open' => ['driver' => 'local', 'root' => public_path('private-media')]], 'open', 'the document root'],
    ]);

    /** The control: a disk rooted above both media directories is not either of them. */
    it('allows a disk rooted above both media directories', function (): void {
        config(['filesystems.disks.local' => ['driver' => 'local', 'root' => storage_path('app')]]);

        expect(fn () => MediaDisks::refuseUnsafeMediaDisks(config()))->not->toThrow(RuntimeException::class);
    });

    it('honours a bucket-owner ACL override on a private S3 disk', function (): void {
        config(['kitsune.media.disks.private' => 's3-private-option', 'filesystems.disks.s3-private-option' => [
            'driver' => 's3', 'bucket' => 'separate', 'visibility' => 'public',
            'options' => ['ACL' => 'bucket-owner-full-control'],
        ]]);

        expect(fn () => MediaDisks::refuseUnsafeMediaDisks(config()))->not->toThrow(RuntimeException::class);
    });

    it('compares object stores by bucket, endpoint and media prefix', function (array $a, array $b, bool $coincide): void {
        config(['filesystems.disks.store-a' => $a, 'filesystems.disks.store-b' => $b]);

        $refused = fn () => MediaDisks::refuseCoincidingMediaDisks(config(), 'store-a', 'store-b');

        $coincide
            ? expect($refused)->toThrow(RuntimeException::class, 'share their media/ directory')
            : expect($refused)->not->toThrow(RuntimeException::class);
    })->with([
        'one bucket, one prefix' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], true],
        'a prefix inside the other\'s media/' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a/media/x'], true],
        'sibling prefixes' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a/b'], false],
        'another bucket' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'c', 'endpoint' => 'e', 'prefix' => 'a'], false],
        // The store's own `root` is a key prefix too, innermost — review found it ignored, both ways.
        'one place, spelt as a root and as a prefix' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'root' => 'site'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'site'], true],
        'one root, one prefix under it' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'root' => 'site'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'root' => 'site', 'prefix' => 'media/x'], true],
        'sibling roots in one bucket' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'root' => 'public'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'root' => 'private'], false],
    ]);

    /*
     * T60. One bucket through two endpoints cannot be told apart from one store — a region's endpoint and a custom
     * domain name the same objects — so it is neither "one place" nor "two": every caller refuses it (slice 5b).
     */
    it('says one place, two, or that it cannot tell', function (array $a, array $b, ?bool $answer): void {
        config(['filesystems.disks.store-a' => $a, 'filesystems.disks.store-b' => $b]);

        expect(MediaDisks::onePlace(config(), 'store-a', 'store-b'))->toBe($answer)
            ->and(MediaDisks::onePlace(config(), 'store-b', 'store-a'))->toBe($answer);
    })->with([
        'one endpoint, one prefix' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], true],
        'two endpoints, one prefix' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'f', 'prefix' => 'a'], null],
        'two endpoints, nesting prefixes' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'f', 'prefix' => 'a/media/x'], null],
        'one endpoint unset' => [['driver' => 's3', 'bucket' => 'b', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'f', 'prefix' => 'a'], null],
        'two endpoints, sibling prefixes' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'f', 'prefix' => 'a/b'], false],
        'two endpoints, two buckets' => [['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'], ['driver' => 's3', 'bucket' => 'c', 'endpoint' => 'f', 'prefix' => 'a'], false],
        'a local disk and a store' => [['driver' => 'local', 'root' => '/nowhere/kitsune-t60'], ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e'], false],
    ]);

    /*
     * T173. A read-through disk is the places its halves reach, each under the prefix the read-through layer sends it:
     * compared as one object store with no bucket, any two were one place, so prune never scanned the second, and one
     * whose half was the public disk was another place, so prune removed the public file through it (review of 5c).
     */
    it('compares a read-through disk by the places its halves reach', function (array $a, array $b, ?bool $answer): void {
        config([
            'filesystems.disks.half-1' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site'],
            'filesystems.disks.half-2' => ['driver' => 's3', 'bucket' => 'two', 'endpoint' => 'e'],
            'filesystems.disks.half-3' => ['driver' => 's3', 'bucket' => 'three', 'endpoint' => 'e'],
            'filesystems.disks.store-a' => $a,
            'filesystems.disks.store-b' => $b,
        ]);

        expect(MediaDisks::onePlace(config(), 'store-a', 'store-b'))->toBe($answer)
            ->and(MediaDisks::onePlace(config(), 'store-b', 'store-a'))->toBe($answer);
    })->with([
        'two over distinct stores' => [
            ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'],
            ['driver' => 'read-through', 'primary' => 'half-3', 'fallback' => ['driver' => 's3', 'bucket' => 'four', 'endpoint' => 'e']],
            false,
        ],
        'two names over the same halves' => [
            ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'],
            ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'],
            true,
        ],
        'one and a disk inside its half\'s media/' => [['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'], ['driver' => 'scoped', 'disk' => 'half-1', 'prefix' => 'media/x'], null],
        'one and a disk beside its half' => [['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'], ['driver' => 'scoped', 'disk' => 'half-1', 'prefix' => 'x'], false],
        'one and a disk its half is' => [['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'], ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site'], null],
        // Its only pair that is not two places cannot be told — one bucket through another endpoint — so neither can the
        // disks (review of slice 5c).
        'one whose half reaches a disk through another endpoint' => [['driver' => 'read-through', 'primary' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'f', 'prefix' => 'site'], 'fallback' => 'half-2'], ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site'], null],
        'two sharing one half' => [
            ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'],
            ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-3'],
            null,
        ],
        // Laravel sends a path under the read-through disk's prefix, then its half adds its own: site/p/media/.
        'its prefix beneath its half\'s' => [
            ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2', 'prefix' => 'p'],
            ['driver' => 'read-through', 'primary' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site/p'], 'fallback' => ['driver' => 's3', 'bucket' => 'two', 'endpoint' => 'e', 'prefix' => 'p']],
            true,
        ],
        // A scoped disk over one sends its prefix to each half beneath the read-through layer's own: site/q/p/media/.
        'scoped over one, and a disk its half reaches under the scoped prefix' => [
            ['driver' => 'scoped', 'disk' => ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'], 'prefix' => 'p'],
            ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site/p'],
            null,
        ],
        'scoped over one, and its half without the scoped prefix' => [
            ['driver' => 'scoped', 'disk' => ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'], 'prefix' => 'p'],
            ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site'],
            false,
        ],
        'scoped over one with a prefix of its own' => [
            ['driver' => 'scoped', 'disk' => ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2', 'prefix' => 'q'], 'prefix' => 'p'],
            ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site/q/p'],
            null,
        ],
        'the prefixes the other way round' => [
            ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2', 'prefix' => 'p'],
            ['driver' => 'read-through', 'primary' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'p/site'], 'fallback' => ['driver' => 's3', 'bucket' => 'two', 'endpoint' => 'e', 'prefix' => 'p']],
            null,
        ],
        // A store named by its server's host, as a bucket names an object store's: two hosts may be one server.
        'two hosts, one root' => [['driver' => 'sftp', 'host' => 'a.example.test', 'root' => '/srv'], ['driver' => 'sftp', 'host' => 'b.example.test', 'root' => '/srv'], null],
        'one host, one root' => [['driver' => 'sftp', 'host' => 'a.example.test', 'root' => '/srv'], ['driver' => 'sftp', 'host' => 'a.example.test', 'root' => '/srv'], true],
    ]);

    // ...its prefix beneath a local half's root, as beneath an object store's key prefix, and one layer's beneath the next.
    it('compares a read-through disk over local halves under its prefix', function (): void {
        $root = sys_get_temp_dir().'/kitsune-t173-'.bin2hex(random_bytes(4));
        mkdir($root.'/base/site', 0777, true);
        mkdir($root.'/fb', 0777, true);

        try {
            config([
                'filesystems.disks.base' => ['driver' => 'local', 'root' => $root.'/base'],
                'filesystems.disks.fb' => ['driver' => 'local', 'root' => $root.'/fb'],
                'filesystems.disks.site' => ['driver' => 'local', 'root' => $root.'/base/site'],
                'filesystems.disks.rt-named' => ['driver' => 'read-through', 'primary' => 'base', 'fallback' => 'fb', 'prefix' => 'site'],
                'filesystems.disks.rt-inline' => ['driver' => 'read-through', 'primary' => ['driver' => 'local', 'root' => $root.'/base'], 'fallback' => ['driver' => 'local', 'root' => $root.'/fb'], 'prefix' => 'site'],
                'filesystems.disks.rt-bare' => ['driver' => 'read-through', 'primary' => 'base', 'fallback' => 'fb'],
            ]);

            foreach (['rt-named', 'rt-inline'] as $rt) {
                expect(MediaDisks::onePlace(config(), $rt, 'site'))->toBeNull()
                    ->and(MediaDisks::onePlace(config(), 'site', $rt))->toBeNull();
            }

            // The control: without the prefix, base's media/ and site's lie apart.
            expect(MediaDisks::onePlace(config(), 'rt-bare', 'site'))->toBeFalse();
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    });

    it('lays each read-through layer\'s prefix beneath the next one\'s', function (string $prefix, ?bool $answer): void {
        config([
            'filesystems.disks.half-1' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site'],
            'filesystems.disks.half-2' => ['driver' => 's3', 'bucket' => 'two', 'endpoint' => 'e'],
            'filesystems.disks.half-3' => ['driver' => 's3', 'bucket' => 'three', 'endpoint' => 'e'],
            'filesystems.disks.inner-rt' => ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2', 'prefix' => 'inner'],
            'filesystems.disks.outer-rt' => ['driver' => 'read-through', 'primary' => 'inner-rt', 'fallback' => 'half-3', 'prefix' => 'outer'],
            'filesystems.disks.store' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => $prefix],
        ]);

        expect(MediaDisks::onePlace(config(), 'outer-rt', 'store'))->toBe($answer);
    })->with(['where Laravel puts it' => ['site/inner/outer', null], 'the layers the other way round' => ['site/outer/inner', false]]);

    // ...and each scoped layer's beneath the next one's, as `createScopedDriver()` joins them: the inner prefix first.
    it('lays each scoped layer\'s prefix beneath the next one\'s', function (string $prefix, bool $answer): void {
        config([
            'filesystems.disks.half-1' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'site'],
            'filesystems.disks.inner-scoped' => ['driver' => 'scoped', 'disk' => 'half-1', 'prefix' => 'inner'],
            'filesystems.disks.outer-scoped' => ['driver' => 'scoped', 'disk' => 'inner-scoped', 'prefix' => 'outer'],
            'filesystems.disks.store' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => $prefix],
        ]);

        expect(MediaDisks::onePlace(config(), 'outer-scoped', 'store'))->toBe($answer)
            ->and(MediaDisks::resolved(config(), 'outer-scoped')['prefix'])->toBe('site/inner/outer');
    })->with(['where Laravel puts it' => ['site/inner/outer', true], 'the layers the other way round' => ['site/outer/inner', false]]);

    it('sees a read-through disk whose half lies inside another\'s media/ as nested in it', function (): void {
        config([
            'filesystems.disks.store-a' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'a'],
            'filesystems.disks.store-b' => ['driver' => 'read-through', 'primary' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'a/media/x'], 'fallback' => ['driver' => 's3', 'bucket' => 'two', 'endpoint' => 'e']],
        ]);

        expect(MediaDisks::within(config(), 'store-b', 'store-a'))->toBeTrue()
            ->and(MediaDisks::within(config(), 'store-a', 'store-b'))->toBeFalse()
            ->and(MediaDisks::nested(config(), 'store-a', 'store-b'))->toBeTrue();
    });

    // ...wherever any of its places lies, the fallback's included, inner or outer: asked of its first place alone, prune
    // listed an inline fallback's files as the public disk's orphans, and removed them (review of slice 5c).
    it('sees a read-through disk as nested wherever any of its places lies, not only its primary', function (string $inner, string $outer): void {
        config([
            'filesystems.disks.store-a' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'a'],
            'filesystems.disks.store-x' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'a/media/x'],
            'filesystems.disks.store-two' => ['driver' => 's3', 'bucket' => 'two', 'endpoint' => 'e'],
            'filesystems.disks.rt-inline-fallback' => ['driver' => 'read-through', 'primary' => 'store-two', 'fallback' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e', 'prefix' => 'a/media/x']],
            'filesystems.disks.rt-named-fallback' => ['driver' => 'read-through', 'primary' => 'store-two', 'fallback' => 'store-x'],
            'filesystems.disks.rt-outer' => ['driver' => 'read-through', 'primary' => 'store-two', 'fallback' => 'store-a'],
        ]);

        expect(MediaDisks::within(config(), $inner, $outer))->toBeTrue()
            ->and(MediaDisks::within(config(), $outer, $inner))->toBeFalse()
            ->and(MediaDisks::nested(config(), $outer, $inner))->toBeTrue();
    })->with([
        'the inner disk\'s fallback, inline' => ['rt-inline-fallback', 'store-a'],
        'the inner disk\'s fallback, named' => ['rt-named-fallback', 'store-a'],
        'the outer disk\'s fallback' => ['store-x', 'rt-outer'],
    ]);

    // ...and one served beside a private disk is refused only where its places reach the private disk's.
    it('refuses a served read-through disk only where its places reach the private disk\'s', function (string $cdnPrimary, string $cdnFallback, ?string $refusal): void {
        config([
            'filesystems.disks.half-1' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'e'],
            'filesystems.disks.half-2' => ['driver' => 's3', 'bucket' => 'two', 'endpoint' => 'e'],
            'filesystems.disks.half-3' => ['driver' => 's3', 'bucket' => 'three', 'endpoint' => 'e'],
            'filesystems.disks.half-1-elsewhere' => ['driver' => 's3', 'bucket' => 'one', 'endpoint' => 'f'],
            'filesystems.disks.store-cdn' => ['driver' => 'read-through', 'primary' => $cdnPrimary, 'fallback' => $cdnFallback, 'url' => 'https://cdn.example.test'],
            'kitsune.media.disks.private' => 'half-1',
        ]);

        $check = fn () => MediaDisks::refuseUnsafeMediaDisks(config());

        $refusal === null
            ? expect($check)->not->toThrow(RuntimeException::class)
            : expect($check)->toThrow(RuntimeException::class, "and [store-cdn], which the web serves, reaches the same objects — {$refusal}");
    })->with([
        'over two other stores' => ['half-2', 'half-3', null],
        'through one of its halves' => ['half-2', 'half-1', 'a read-through disk whose halves reach them'],
        'over it alone' => ['half-1', 'half-1', 'the same places, through a read-through disk'],
        // Every pair two places but one that cannot be told: through another endpoint (review of slice 5c).
        'through a half at another endpoint' => ['half-1-elsewhere', 'half-2', 'a read-through disk whose halves reach them'],
    ]);

    /*
     * T179. Custody does not hold a read-through disk as a configured media disk: a read copies the file into its
     * primary, a delete removes it from both halves, only one of which was read, and its listing is its primary's — so
     * the configuration is refused, as an unsafe one is (review of slice 5c; ADR-042 decision 5, open for Adam).
     */
    it('refuses a read-through disk as the public or the private disk', function (string $which, string $disk): void {
        $root = sys_get_temp_dir().'/kitsune-t179-'.bin2hex(random_bytes(4));
        mkdir($root.'/p', 0777, true);
        mkdir($root.'/f', 0777, true);

        try {
            config([
                'filesystems.disks.half-1' => ['driver' => 'local', 'root' => $root.'/p'],
                'filesystems.disks.half-2' => ['driver' => 'local', 'root' => $root.'/f'],
                'filesystems.disks.store-rt' => ['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'],
                'filesystems.disks.store-scoped' => ['driver' => 'scoped', 'disk' => 'store-rt', 'prefix' => 'site'],
                // Built as one by a driver of the host's own: only the instance can say so.
                'filesystems.disks.store-mirror' => ['driver' => 'mirror'],
                "kitsune.media.disks.{$which}" => $disk,
            ]);
            Storage::extend('mirror', static fn ($app) => $app['filesystem']->createReadThroughDriver(['driver' => 'read-through', 'primary' => 'half-1', 'fallback' => 'half-2'], 'store-mirror'));

            expect(fn () => MediaDisks::refuseUnsafeMediaDisks(config()))->toThrow(
                RuntimeException::class,
                sprintf('Refusing: kitsune.media.disks.%s names [%s], a read-through disk', $which, $disk),
            );
        } finally {
            Storage::forgetDisk(['store-rt', 'store-scoped', 'store-mirror', 'half-1', 'half-2']);
            exec('rm -rf '.escapeshellarg($root));
        }
    })->with([
        'the public disk' => ['public', 'store-rt'],
        'the private disk, scoped over one' => ['private', 'store-scoped'],
        'the public disk, built by a driver of the host\'s own' => ['public', 'store-mirror'],
        'the private disk, built by a driver of the host\'s own' => ['private', 'store-mirror'],
    ]);

    /*
     * ...and one whose driver cannot be built is not refused here: it fails where custody first uses it. Asked to build it,
     * Laravel throws an InvalidArgumentException — a LogicException, which no caller's catch of a RuntimeException takes —
     * and read-only reconcile, a trash and an erasure would each die on it (review of slice 5c).
     */
    it('refuses no configured media disk whose driver cannot be built', function (string $which): void {
        config([
            'filesystems.disks.store-missing' => ['driver' => 'not-installed'],
            "kitsune.media.disks.{$which}" => 'store-missing',
        ]);

        // Called, not `not->toThrow(Throwable::class)`: Pest reads an interface as a message to match, and passes (see
        // RoleIsolationTest).
        MediaDisks::refuseUnsafeMediaDisks(config());
    })->with(['the public disk' => 'public', 'the private disk' => 'private'])->throwsNoExceptions();

    // In either order: the move-off names the target first, the read-through disk second (review of slice 5c).
    it('refuses a read-through disk whose half is the other disk as one that cannot be told apart from it', function (string $a, string $b): void {
        config([
            'filesystems.disks.store-private' => ['driver' => 's3', 'bucket' => 'p', 'endpoint' => 'e'],
            'filesystems.disks.rt-other' => ['driver' => 's3', 'bucket' => 'o', 'endpoint' => 'e'],
            'filesystems.disks.store-rt' => ['driver' => 'read-through', 'primary' => 'rt-other', 'fallback' => 'store-private'],
        ]);

        expect(fn () => MediaDisks::refuseCoincidingMediaDisks(config(), $a, $b))->toThrow(
            RuntimeException::class,
            "Refusing: the [{$a}] and [{$b}] disks cannot be told apart — a read-through disk reaches the other's files through a half",
        );
    })->with([
        'the read-through disk first' => ['store-rt', 'store-private'],
        'the read-through disk second, as the move-off asks' => ['store-private', 'store-rt'],
    ]);

    /*
     * ...and one a driver of the host's own builds, served, whose half is the private disk: its halves are its instance's,
     * so it is compared by them — read by its configuration alone it was two places with every disk, and a trash left the
     * file on the web through it. Over stores of its own, it is not refused (review of slice 5c).
     */
    it('refuses a served read-through disk a driver of the host\'s own builds over the private disk', function (string $primary, bool $refused): void {
        $root = sys_get_temp_dir().'/kitsune-built-rt-'.bin2hex(random_bytes(4));

        foreach (['vault', 'kp', 'kf'] as $name) {
            mkdir($root.'/'.$name, 0777, true);
            config(["filesystems.disks.{$name}" => ['driver' => 'local', 'root' => $root.'/'.$name]]);
        }

        try {
            config(['kitsune.media.disks.private' => 'vault', 'filesystems.disks.store-mirror' => ['driver' => 'mirror', 'url' => 'https://cdn.example.test']]);
            Storage::extend('mirror', static fn ($app) => $app['filesystem']->createReadThroughDriver(['driver' => 'read-through', 'primary' => $primary, 'fallback' => 'kf'], 'store-mirror'));

            $check = fn () => MediaDisks::refuseUnsafeMediaDisks(config());

            $refused
                ? expect($check)->toThrow(RuntimeException::class, 'and [store-mirror], which the web serves, reaches the same objects — a read-through disk whose halves reach them')
                : expect($check)->not->toThrow(RuntimeException::class);
        } finally {
            Storage::forgetDisk(['store-mirror', 'vault', 'kp', 'kf']);
            exec('rm -rf '.escapeshellarg($root));
        }
    })->with(['its primary the private disk' => ['vault', true], 'over stores of its own' => ['kp', false]]);

    it('refuses one bucket through two endpoints, naming them', function (): void {
        config([
            'filesystems.disks.store-a' => ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'a'],
            'filesystems.disks.store-b' => ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'f', 'prefix' => 'a'],
        ]);

        expect(fn () => MediaDisks::refuseCoincidingMediaDisks(config(), 'store-a', 'store-b'))->toThrow(
            RuntimeException::class,
            'Refusing: the [store-a] and [store-b] disks name one bucket through two endpoints with nesting key prefixes',
        );
    });

    /** A private object store with no url of its own, and a served one reaching its objects. */
    it('refuses a private disk a served object store reaches', function (array $cdn, ?string $refusal): void {
        config([
            'filesystems.disks.store-private' => ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'prefix' => 'private'],
            'filesystems.disks.store-cdn' => ['driver' => 's3', 'bucket' => 'b', 'url' => 'https://cdn.example.test', ...$cdn],
            'kitsune.media.disks.private' => 'store-private',
        ]);

        $check = fn () => MediaDisks::refuseUnsafeMediaDisks(config());

        $refusal === null
            ? expect($check)->not->toThrow(RuntimeException::class)
            : expect($check)->toThrow(RuntimeException::class, "kitsune.media.disks.private names [store-private], and [store-cdn], which the web serves, reaches the same objects — {$refusal}");
    })->with([
        'as one place' => [['endpoint' => 'e', 'prefix' => 'private'], 'one bucket and key prefix'],
        'through another endpoint' => [['endpoint' => 'f', 'prefix' => 'private'], 'one bucket through two endpoints'],
        'the control: elsewhere in the bucket' => [['endpoint' => 'e', 'prefix' => 'public'], null],
    ]);

    /** Asking a pair of local disks would build them: `servedBy()` already answers for those. */
    it('builds no served local disk whose root does not exist', function (): void {
        $root = sys_get_temp_dir().'/kitsune-t60-rootless-'.bin2hex(random_bytes(4));
        config(['filesystems.disks.rootless' => ['driver' => 'local', 'root' => $root, 'url' => 'https://rootless.example.test']]);

        MediaDisks::refuseUnsafeMediaDisks(config());

        expect(is_dir($root))->toBeFalse();
    });

    it('sees a scoped disk over a bare bucket as the disk whose root is its prefix', function (): void {
        config([
            'filesystems.disks.bucket' => ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e'],
            'filesystems.disks.scoped-site' => ['driver' => 'scoped', 'disk' => 'bucket', 'prefix' => 'site'],
            'filesystems.disks.rooted-site' => ['driver' => 's3', 'bucket' => 'b', 'endpoint' => 'e', 'root' => 'site'],
        ]);

        expect(fn () => MediaDisks::refuseCoincidingMediaDisks(config(), 'scoped-site', 'rooted-site'))
            ->toThrow(RuntimeException::class, 'share their media/ directory');
    });

    it('sees a scoped disk inside another\'s media/', function (): void {
        config(['filesystems.disks.scoped-public' => ['driver' => 'scoped', 'disk' => 'public', 'prefix' => 'media/x']]);

        expect(fn () => MediaDisks::refuseCoincidingMediaDisks(config(), 'public', 'scoped-public'))
            ->toThrow(RuntimeException::class, 'share their media/ directory');
    });
});

/*
 * Whether a local disk can hold anything, from its root — ADR-042 decision 25.
 *
 * ⚠️ A LOOP OF LINKS ON THE WAY TO THE ROOT, which refuses a stat for a reason other than absence — ELOOP — as surely as
 * a directory above it the user may not search, and which root, running this suite here, cannot see past, where it
 * ignores a directory's mode; that case runs too wherever the suite is not root. Every refusal has its controls: a root
 * not there, a file where it should be, and a root that is there.
 */
describe('whether a local disk can hold anything', function (): void {
    beforeEach(function (): void {
        $this->base = sys_get_temp_dir().'/kitsune-may-hold-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/there', 0777, true);
        symlink($this->base.'/loop', $this->base.'/loop');
        file_put_contents($this->base.'/file', 'a file');
    });

    afterEach(function (): void {
        exec('chmod -R u+rwx '.escapeshellarg($this->base).' 2>/dev/null; rm -rf '.escapeshellarg($this->base));
    });

    it('refuses to say for a root that cannot be looked at, naming the disk and not the server path', function (string $under): void {
        config(['filesystems.disks.unrooted' => ['driver' => 'local', 'root' => $this->base.$under]]);

        expect(fn () => MediaDisks::mayHold(config(), 'unrooted'))->toThrow(function (MediaCustodyFailure $failure): void {
            expect($failure->reason)->toBe('root')
                ->and($failure->getMessage())->toStartWith('Refusing to go on with [/] on the [unrooted] disk: whether the disk holds anything cannot be told, because its root cannot be looked at')
                ->and($failure->getMessage())->toContain('ADR-042 decision 25')
                ->and($failure->getMessage())->not->toContain($this->base);
        });
    })->with(['a loop as its root' => ['/loop'], 'a loop above it' => ['/loop/cdn']]);

    it('refuses to say for a root below a directory it may not search', function (): void {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            test()->markTestSkipped('root ignores a directory\'s mode');
        }

        mkdir($this->base.'/sealed/cdn', 0777, true);
        chmod($this->base.'/sealed', 0666);
        config(['filesystems.disks.unrooted' => ['driver' => 'local', 'root' => $this->base.'/sealed/cdn']]);

        expect(fn () => MediaDisks::mayHold(config(), 'unrooted'))->toThrow(MediaCustodyFailure::class, 'its root cannot be looked at');
    });

    it('says a disk holds nothing where its root is not there, or is no directory, and may hold where it is', function (string $under, bool $holds): void {
        config(['filesystems.disks.rooted' => ['driver' => 'local', 'root' => $this->base.$under]]);

        expect(MediaDisks::mayHold(config(), 'rooted'))->toBe($holds);
    })->with([
        'not there' => ['/missing', false],
        'below a directory not there' => ['/missing/cdn', false],
        'a file where it should be' => ['/file', false],
        'below a file' => ['/file/cdn', false],
        'there' => ['/there', true],
        'there, written with a trailing slash' => ['/there/', true],
    ]);

    it('refuses a dangling link inside a local disk root or a configured prefix', function (string $disk): void {
        symlink($this->base.'/missing', $this->base.'/there/link');
        config([
            'filesystems.disks.base' => ['driver' => 'local', 'root' => $this->base.'/there'],
            'filesystems.disks.local-dangling' => ['driver' => 'local', 'root' => $this->base.'/there/link/subdirectory'],
            'filesystems.disks.scope-dangling' => ['driver' => 'scoped', 'disk' => 'base', 'prefix' => 'link/subdirectory'],
            'filesystems.disks.read-through-dangling' => [
                'driver' => 'read-through',
                'primary' => 'base',
                'fallback' => ['driver' => 'local', 'root' => $this->base.'/there'],
                'prefix' => 'link/subdirectory',
            ],
        ]);

        expect(fn () => MediaDisks::refuseDanglingRoots(config(), $disk))
            ->toThrow(RuntimeException::class, 'a local root passes through a link without a target directory')
            ->and(file_exists($this->base.'/missing'))->toBeFalse();
    })->with(['local-dangling', 'scope-dangling', 'read-through-dangling']);
});
