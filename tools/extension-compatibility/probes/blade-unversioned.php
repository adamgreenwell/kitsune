<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Http\Middleware\SetSiteLocale;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\FieldStorage;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Themes\PublicThemePage;
use Kitsune\Core\Themes\SiteMenus;
use Symfony\Component\HttpFoundation\Response;

$root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/kitsune-unversioned-blade-'.bin2hex(random_bytes(12));
$exitCode = 0;

try {
    $authored = readRetainedUnversionedBladeFiles();
    $autoload = realpath($argv[1] ?? '');
    requireUnversionedBladeCondition(count($argv) === 2 && $autoload !== false && is_file($autoload), 'Expected the trusted candidate vendor/autoload.php file.');
    require $autoload;

    requireUnversionedBladeCondition(mkdir($root, 0700), 'Could not create the disposable Blade host.');
    $files = new Filesystem;
    foreach (['app', 'bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        $files->ensureDirectoryExists($root.'/'.$directory);
    }
    $files->put($root.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR));
    $themes = $root.'/resources/views/themes';
    installUnversionedBladeFixtures($files, $themes, $authored);
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        setUnversionedBladeEnvironment("APP_{$cache}_CACHE", $root.'/bootstrap/cache/'.strtolower($cache).'.php');
    }
    setUnversionedBladeEnvironment('COMPOSER_VENDOR_DIR', dirname($autoload));

    $app = Application::configure(basePath: $root)
        ->withRouting(using: static function (): void {
            $render = static function (Request $request, Context $context, PublicThemePage $theme): Response {
                $site = $context->site();
                abort_if($site === null, 404);

                return $theme->render($request, $site, 'site.home') ?? response('Theme unavailable', 500);
            };
            $middleware = [ResolveSiteFromRequest::class, SetSiteLocale::class];
            Route::get('/', $render)->middleware($middleware)->name('home');
            Route::fallback($render)->middleware($middleware)->name('site.home');
        })
        ->withMiddleware()
        ->withExceptions(static function (Exceptions $exceptions): void {
            $exceptions->report(static function (Throwable $error): void {
                fwrite(STDERR, $error::class.': '.$error->getMessage().PHP_EOL);
            });
        })
        ->create();
    $app->useStoragePath($root.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($root): void {
        $app['config']->set([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'app.locale' => 'en',
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $root.'/storage/framework/views',
        ]);
    });

    $console = $app->make(ConsoleKernel::class);
    requireUnversionedBladeCondition($console->call('migrate', ['--force' => true]) === 0, 'Could not migrate the disposable SQLite host.');
    requireUnversionedBladeCondition($console->call('view:cache') === 0, 'Could not compile the host views.');
    foreach (['journal/home', 'journal/entries/article', 'journal/entry', 'versioned/home'] as $view) {
        $compiled = $app['blade.compiler']->getCompiledPath($themes.'/'.$view.'.blade.php');
        requireUnversionedBladeCondition(is_file($compiled), 'View cache omitted '.$view.'.');
    }
    $context = $app->make(Context::class);
    $menus = $app->make(SiteMenus::class);
    $publisher = Org::create(['name' => 'Publisher', 'slug' => 'publisher']);
    $archive = Org::create(['name' => 'Archive', 'slug' => 'archive']);
    seedUnversionedBladeSite($publisher, 'Bulletin & News', 'https://publisher.blade.test', $context, $menus);
    seedUnversionedBladeSite($archive, 'Archive', 'https://archive.blade.test/library', $context, $menus);
    $context->setOrg($publisher);
    Site::create([
        'name' => 'إصدارات', 'slug' => 'editions', 'handle' => 'editions', 'locale' => 'ar',
        'base_url' => 'https://publisher.blade.test/ar', 'theme' => 'versioned',
    ]);
    $context->forget();

    // Reuse the application and let public dispatch resolve the current Site and locale for each request.
    $kernel = $app->make(HttpKernel::class);
    $request = static function (string $address) use ($kernel): Response {
        $request = Request::create($address);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    };
    $read = static function (string $address) use ($request): string {
        $response = $request($address);
        requireUnversionedBladeCondition($response->getStatusCode() === 200, "Expected a theme response at $address, got ".$response->getStatusCode().'.');
        requireUnversionedBladeCondition($response->headers->hasCacheControlDirective('private') && $response->headers->hasCacheControlDirective('no-store')
            && ! $response->headers->hasCacheControlDirective('public') && ! $response->headers->has('ETag'), "Unexpected theme response caching at $address.");

        return $response->getContent();
    };

    $publisherAddress = 'https://publisher.blade.test';
    $archiveAddress = 'https://archive.blade.test/library';
    $publisherEntry = verifyUnversionedBladeSite($read, $publisherAddress, 'Bulletin &amp; News', '');
    $versioned = $read($publisherAddress.'/ar');
    requireUnversionedBladeCondition(str_contains($versioned, '<main lang="ar" dir="rtl"><h1>إصدارات</h1></main>'),
        'The versioned Arabic sibling did not render between unversioned requests.');
    requireUnversionedBladeCondition($request($publisherAddress.'/ar/article/story')->getStatusCode() === 404,
        'The versioned sibling served the publisher article address.');
    requireUnversionedBladeCondition($read($publisherAddress.'/article/story') === $publisherEntry,
        'The unversioned rendering changed after requests to its versioned sibling.');
    verifyUnversionedBladeSite($read, $archiveAddress, 'Archive', '/library');
    requireUnversionedBladeCondition($read($publisherAddress.'/article/story') === $publisherEntry,
        'The original unversioned rendering changed after requests to the other Sites.');
    requireUnversionedBladeCondition($request($archiveAddress.'/article/unpublished')->getStatusCode() === 404,
        'The ordinary unpublished address did not return 404.');

    echo "compatible\n";
} catch (Throwable $error) {
    fwrite(STDERR, sprintf("%s: %s (%s:%d)\n", $error::class, $error->getMessage(), $error->getFile(), $error->getLine()));
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($root);
    }
}

exit($exitCode);

/**
 * Read the author bundle before loading the candidate runtime.
 *
 * @return array<string, string>
 */
function readRetainedUnversionedBladeFiles(): array
{
    $directory = __DIR__.'/consumers/blade-unversioned';
    $digests = [
        'theme.json' => '336435404bd06f22aab52b4ee030cc8e84582ec2b23d13100dcd1290b4d4cd8c',
        'home.blade.php' => 'eb747832aa761fd3b8230176612719aacb8bca628a6493070fef03729960037a',
        'entry.blade.php' => '0e8c180331ad3316f6a10e1b9b25bf9b6d79cc19746bd320cfe1b7eea594fe07',
        'entries/article.blade.php' => 'f15534407128215b7cd981429637f145d4672d9b105854d449fb1e2944e71820',
    ];
    $authored = [];
    foreach ($digests as $relative => $digest) {
        $path = $directory.'/'.$relative;
        $bytes = realpath($path) === $path && is_file($path) ? @file_get_contents($path, length: 65536) : false;
        requireUnversionedBladeCondition(is_string($bytes) && hash_equals($digest, hash('sha256', $bytes)),
            "Missing or changed retained theme file {$relative}.");
        $authored[$relative] = $bytes;
    }

    return $authored;
}

/** @param array<string, string> $authored */
function installUnversionedBladeFixtures(Filesystem $files, string $themes, array $authored): void
{
    foreach ($authored as $relative => $bytes) {
        $path = $themes.'/journal/'.$relative;
        $files->ensureDirectoryExists(dirname($path));
        requireUnversionedBladeCondition($files->put($path, $bytes) === strlen($bytes), "Could not install the retained theme file {$relative}.");
    }

    // The competing versioned theme is a host fixture.
    $files->ensureDirectoryExists($themes.'/versioned');
    $files->put($themes.'/versioned/theme.json', '{"contract":1,"entry_types":[]}');
    $files->put($themes.'/versioned/home.blade.php',
        '<main lang="{{ $kitsune->locale }}" dir="{{ $kitsune->direction }}"><h1>{{ $kitsune->siteName }}</h1></main>');
}

function seedUnversionedBladeSite(Org $org, string $name, string $address, Context $context, SiteMenus $menus): void
{
    $context->setOrg($org);
    $site = Site::create([
        'name' => $name, 'slug' => $org->slug.'-journal', 'handle' => 'journal', 'locale' => 'en',
        'base_url' => $address, 'theme' => 'journal',
    ]);
    $context->setSite($site);
    $article = EntryType::create(['org_id' => $org->id, 'handle' => 'article', 'name' => 'Article', 'plural_name' => 'Articles']);
    $bulletin = EntryType::create(['org_id' => $org->id, 'handle' => 'bulletin', 'name' => 'Bulletin', 'plural_name' => 'Bulletins']);
    $links = FieldStorage::create(['org_id' => $org->id, 'handle' => 'links', 'type' => 'relation', 'cardinality' => -1, 'pii_class' => 'none']);
    $article->fields()->create(['field_storage_id' => $links->id, 'label' => 'Links']);

    $type = $article->id;
    $first = Entry::create(['entry_type_id' => $type, 'status' => 'published', 'slug' => 'earlier', 'title' => 'Earlier']);
    $second = Entry::create(['entry_type_id' => $type, 'status' => 'published', 'slug' => 'later', 'title' => 'Later']);
    $draft = Entry::create(['entry_type_id' => $type, 'status' => 'draft', 'slug' => 'unpublished', 'title' => 'Unpublished']);
    $story = Entry::create([
        'entry_type_id' => $type, 'status' => 'published', 'slug' => 'story', 'title' => "$name <story>",
    ]);
    $story->syncFieldRelations($links, [$second->id, $draft->id, $first->id]);
    Entry::create(['entry_type_id' => $bulletin->id, 'status' => 'published', 'slug' => 'weekly', 'title' => "$name bulletin"]);
    $menus->save($site, 'main', 'Main', [[
        'target' => 'home',
        'label' => 'Journal home',
        'children' => [['target' => 'entry:'.$story->id, 'label' => 'Editor & staff']],
    ]], null);
}

function verifyUnversionedBladeSite(Closure $read, string $address, string $htmlName, string $prefix): string
{
    $home = $read($address);
    requireUnversionedBladeCondition(str_contains($home, '<main lang="en" dir="ltr"><h1>'.$htmlName.'</h1>'),
        "Wrong unversioned Site, locale, or direction at $address.");
    $parent = strpos($home, '<a href="'.($prefix === '' ? '/' : $prefix).'">Journal home</a>');
    $child = strpos($home, '<a data-child href="'.$prefix.'/article/story">Editor &amp; staff</a>');
    requireUnversionedBladeCondition($parent !== false && $child !== false && $parent < $child,
        "The unversioned menu lost its local parent or child at $address.");

    $article = $read($address.'/article/story');
    requireUnversionedBladeCondition(str_contains($article, "<h1>$htmlName &lt;story&gt;</h1>")
        && str_contains($article, '<a href="'.$prefix.'/article/story">This article</a>'),
        "The dedicated article template lost its title or entry path at $address.");
    $later = strpos($article, '<a href="'.$prefix.'/article/later">Later</a>');
    $earlier = strpos($article, '<a href="'.$prefix.'/article/earlier">Earlier</a>');
    requireUnversionedBladeCondition($later !== false && $earlier !== false && $later < $earlier
        && ! str_contains($article, $prefix.'/article/unpublished') && ! str_contains($article, 'Unpublished'), "Wrong related entry visibility or order at $address.");

    $fallback = $read($address.'/bulletin/weekly');
    requireUnversionedBladeCondition(str_contains($fallback, '<main data-template="fallback">'.$htmlName.' bulletin</main>'),
        "The unversioned fallback template did not render at $address.");

    return $article;
}

function setUnversionedBladeEnvironment(string $key, string $value): void
{
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}

/** @phpstan-assert true $condition */
function requireUnversionedBladeCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
