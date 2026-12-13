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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Http\Middleware\SetSiteLocale;
use Kitsune\Core\Media\MediaLibrary;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\FieldStorage;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Themes\PublicThemePage;
use Kitsune\Core\Themes\SiteMenus;
use Kitsune\Core\Themes\ThemeViewSelection;
use Symfony\Component\HttpFoundation\Response;

$root = sys_get_temp_dir().'/kitsune-blade-probe-'.bin2hex(random_bytes(12));

$exitCode = 0;
try {
    $authored = readRetainedThemeFiles();
    $autoload = realpath($argv[1] ?? '');
    requireThemeProbeCondition(count($argv) === 2 && $autoload !== false && is_file($autoload), 'Expected the trusted candidate vendor/autoload.php file.');
    require $autoload;

    $selection = new ReflectionMethod(ThemeViewSelection::class, 'forRender');
    $parameterNames = array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getName(),
        $selection->getParameters(),
    );
    requireThemeProbeCondition($parameterNames === ['orgId', 'siteId', 'entryType'],
        'ThemeViewSelection::forRender parameter names changed.');

    requireThemeProbeCondition(mkdir($root, 0700), 'Could not create the disposable Blade host.');
    $files = new Filesystem;
    foreach (['bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        $files->ensureDirectoryExists($root.'/'.$directory);
    }
    $theme = $root.'/resources/views/themes/independent';
    foreach ($authored as $relative => $bytes) {
        $path = $theme.'/'.$relative;
        $files->ensureDirectoryExists(dirname($path));
        requireThemeProbeCondition($files->put($path, $bytes) === strlen($bytes), "Could not install the retained theme file {$relative}.");
    }

    // The independent host uses the candidate runtime packages with its own routes and templates.
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        $key = "APP_{$cache}_CACHE";
        $path = $root.'/bootstrap/cache/'.strtolower($cache).'.php';
        $_ENV[$key] = $_SERVER[$key] = $path;
        putenv($key.'='.$path);
    }
    $vendor = dirname($autoload);
    $_ENV['COMPOSER_VENDOR_DIR'] = $_SERVER['COMPOSER_VENDOR_DIR'] = $vendor;
    putenv('COMPOSER_VENDOR_DIR='.$vendor);
    $app = Application::configure(basePath: $root)
        ->withRouting(using: static function (): void {
            $render = static function (Request $request, Context $context, PublicThemePage $theme): Response {
                $site = $context->site();
                abort_if($site === null, 404);

                return $theme->render($request, $site, 'site.home') ?? response('Theme unavailable');
            };
            $middleware = [ResolveSiteFromRequest::class, SetSiteLocale::class];
            // Theme menus recognize the named home route as an eligible local destination.
            Route::get('/', $render)->middleware($middleware)->name('home');
            Route::fallback($render)->middleware($middleware)->name('site.home');
        })
        ->withMiddleware()
        ->withExceptions()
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
            'filesystems.disks.public' => [
                'driver' => 'local',
                'root' => $root.'/storage/app/public',
                'url' => '/published-media',
                'visibility' => 'public',
            ],
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $root.'/storage/framework/views',
        ]);
    });

    $console = $app->make(ConsoleKernel::class);
    requireThemeProbeCondition($console->call('migrate', ['--force' => true]) === 0, 'Could not migrate the disposable SQLite database.');
    $image = $root.'/fixture.png';
    $pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWQAAAAASUVORK5CYII=', true);
    requireThemeProbeCondition($pixel !== false && $files->put($image, $pixel) === strlen($pixel), 'Could not write the fixture image.');
    $cases = seedThemeProbe($app->make(Context::class), $app->make(SiteMenus::class), $image);

    $app->instance(ThemeViewSelection::class, new class($cases) implements ThemeViewSelection
    {
        public function __construct(private readonly array $cases) {}

        public function forRender(int $orgId, int $siteId, ?string $entryType): array
        {
            foreach ($this->cases as $case) {
                if ($case['org_id'] === $orgId && $case['site_id'] === $siteId) {
                    return [
                        'fields' => $entryType === 'article' ? $case['fields'] : [],
                        'hostData' => ['badge' => $case['badge']],
                    ];
                }
            }

            throw new RuntimeException('The host received an unexpected Site.');
        }
    });

    $kernel = $app->make(HttpKernel::class);
    $rendered = [];
    foreach ([1, 2, 0, 2, 0, 1] as $number) {
        $case = $cases[$number];
        foreach (['' => 'home', '/article/story' => 'article', '/note/fallback' => 'note'] as $suffix => $view) {
            $url = $case['address'].$suffix;
            $body = requestThemeProbePage($kernel, $url);
            verifyThemeProbeView($case, $body, $view);
            foreach ($cases as $other) {
                requireThemeProbeCondition($other['site_id'] === $case['site_id'] || ! str_contains($body, $other['name']),
                    "A different Site's fixture content appeared at {$url}.");
            }
            requireThemeProbeCondition(! isset($rendered[$url]) || $rendered[$url] === $body, "Repeated rendering changed {$url}.");
            $rendered[$url] = $body;
        }
    }
    requireThemeProbeCondition(count($rendered) === 9, 'The host did not render all routes.');
    foreach ($cases as $case) {
        $url = $case['address'].'/article/draft-reference';
        requireThemeProbeCondition(requestThemeProbe($kernel, $url)->getStatusCode() === 404, "A draft had a public route at {$url}.");
    }

    // Clearing one Site leaves the compiled theme available to its sibling and the other Org.
    $sibling = $cases[1]['address'];
    $scope = ['--org' => 'news', '--site' => 'ar'];
    requireThemeProbeCondition($console->call('kitsune:theme', ['action' => 'clear'] + $scope) === 0,
        'Could not clear the selected theme for the sibling Site.');
    $fallback = requestThemeProbe($kernel, $sibling);
    requireThemeProbeCondition($fallback->getStatusCode() === 200 && $fallback->getContent() === 'Theme unavailable',
        'A Site with its theme cleared did not reach the host fallback.');
    foreach ([$cases[0]['address'], $cases[2]['address']] as $url) {
        requireThemeProbeCondition(requestThemeProbePage($kernel, $url) === $rendered[$url], "The Site's selection changed at {$url}.");
    }
    requireThemeProbeCondition($console->call('kitsune:theme', ['action' => 'select', 'theme' => 'independent'] + $scope) === 0,
        'Could not restore the selected theme for the sibling Site.');
    requireThemeProbeCondition(requestThemeProbePage($kernel, $sibling) === $rendered[$sibling],
        'The restored theme did not render the same sibling home.');

    echo "compatible\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($root);
    }
}

exit($exitCode);

/** @phpstan-assert true $condition */
function requireThemeProbeCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function requestThemeProbe(HttpKernel $kernel, string $url): Response
{
    $request = Request::create($url);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
}

function requestThemeProbePage(HttpKernel $kernel, string $url): string
{
    $response = requestThemeProbe($kernel, $url);
    $body = $response->getContent();
    requireThemeProbeCondition($response->getStatusCode() === 200 && is_string($body),
        "Expected a published page at {$url}, got {$response->getStatusCode()}.");
    requireThemeProbeCondition($response->headers->hasCacheControlDirective('private')
        && $response->headers->hasCacheControlDirective('no-store')
        && ! $response->headers->hasCacheControlDirective('public')
        && ! $response->headers->has('ETag'), "Unexpected caching or validator at {$url}.");

    return $body;
}

/**
 * Snapshot the author bundle before booting the host. The retained check
 * pins this wrapper and these exact author bytes independently of rendering.
 *
 * @return array<string, string>
 */
function readRetainedThemeFiles(): array
{
    $directory = __DIR__.'/consumers/blade-contract-one';
    $digests = [
        'theme.json' => '4f49bde7ad3abbe2aca753b27f3c9abe4e7e2be764ed733d3c36d157362c1a1b',
        'home.blade.php' => 'ab8c5ae0420fbc5195cbd77d3fa1c202d9307984ac68a9612c7314256f480091',
        'entry.blade.php' => '6c3e81dc825ba8946561e602b0fc782733f1188973b5e05f717607a7e982aa64',
        'entries/article.blade.php' => '6aee8290e0377c22fb17fc2d90869fbddd1297db479ea565699ada8e9090bea4',
    ];
    $authored = [];
    foreach ($digests as $relative => $digest) {
        $path = $directory.'/'.$relative;
        $bytes = realpath($path) === $path && is_file($path) ? @file_get_contents($path, length: 65536) : false;
        requireThemeProbeCondition(is_string($bytes) && hash_equals($digest, hash('sha256', $bytes)),
            "Missing or changed retained theme file {$relative}.");
        $authored[$relative] = $bytes;
    }

    return $authored;
}

/**
 * Fixture setup alone uses persistence models. The independent theme consumes the Blade contract.
 *
 * @return list<array{org_id: int, site_id: int, name: string, title: ?string, locale: string, address: string, home: string, direction: string, fields: list<string>, badge: string, image: array{public_url: string, private_path: string}|null}>
 */
function seedThemeProbe(Context $context, SiteMenus $menus, string $image): array
{
    $news = Org::create(['slug' => 'news', 'name' => 'News']);
    $library = Org::create(['slug' => 'library', 'name' => 'Library']);
    $cases = [];

    foreach ([
        ['org' => $news, 'name' => 'English', 'title' => null, 'locale' => 'en', 'address' => 'https://news.worker.test', 'home' => '/', 'direction' => 'ltr', 'fields' => ['blurb', 'body', 'links', 'topics']],
        ['org' => $news, 'name' => 'العربية', 'title' => null, 'locale' => 'ar', 'address' => 'https://news.worker.test/ar', 'home' => '/ar', 'direction' => 'rtl', 'fields' => ['blurb']],
        ['org' => $library, 'name' => 'Library', 'title' => 'Library story', 'locale' => 'en', 'address' => 'https://library.worker.test', 'home' => '/', 'direction' => 'ltr', 'fields' => ['body']],
    ] as $fixture) {
        ['org' => $org, 'name' => $name, 'locale' => $locale, 'address' => $address] = $fixture;
        $context->setOrg($org);
        $site = Site::create([
            'handle' => $locale, 'slug' => $org->slug.'-'.$locale, 'name' => $name,
            'locale' => $locale, 'base_url' => $address, 'theme' => 'independent',
        ]);
        $context->setSite($site);
        $type = EntryType::firstOrCreate(['handle' => 'article'], ['name' => 'Article', 'plural_name' => 'Articles']);
        $storages = [];
        foreach (['blurb' => 'text', 'body' => 'rich_text', 'links' => 'relation', 'topics' => 'multi_select', 'inline_assets' => 'relation'] as $handle => $kind) {
            $storage = FieldStorage::firstOrCreate(['handle' => $handle], [
                'type' => $kind, 'cardinality' => $kind === 'relation' ? -1 : 1, 'pii_class' => 'none',
                'settings' => $kind === 'multi_select' ? ['options' => ['guide' => 'Guide', 'lab' => 'Lab']] : [],
            ]);
            $type->fields()->firstOrCreate(['field_storage_id' => $storage->id], ['label' => $handle]);
            $storages[$handle] = $storage;
        }
        $source = Entry::create([
            'entry_type_id' => $type->id, 'title' => $fixture['title'], 'slug' => 'story', 'status' => 'published',
            'values' => ['blurb' => "{$name} <text>", 'body' => "<p><strong>{$name} body</strong></p>", 'topics' => ['guide', 'lab']],
        ]);
        $expectedImage = null;
        if (in_array('body', $fixture['fields'], true)) {
            $assetType = EntryType::create([
                'org_id' => $org->id, 'handle' => 'asset', 'name' => 'Asset', 'plural_name' => 'Assets', 'is_media' => true,
            ]);
            $public = MediaLibrary::store($image, 'public.png', $assetType, 'public', siteOnly: true);
            $private = MediaLibrary::store($image, 'private.png', $assetType, 'private', siteOnly: true);
            $publicFile = $public->mediaFile;
            $privateFile = $private->mediaFile;
            requireThemeProbeCondition($publicFile !== null && $privateFile !== null, 'A fixture image has no stored file.');
            $expectedImage = ['public_url' => Storage::disk('public')->url($publicFile->path), 'private_path' => $privateFile->path];
            $source->syncFieldRelations($storages['inline_assets'], [$public->id, $private->id]);
            $source->update(['values' => array_replace($source->values, [
                'body' => $source->values['body']
                    .'<p><img data-kitsune-media="'.$public->id.'" alt="Public photograph"></p>'
                    .'<p><img data-kitsune-media="'.$private->id.'" alt="Private image placeholder"></p>',
            ])]);
        }
        $older = Entry::create(['entry_type_id' => $type->id, 'title' => null, 'slug' => 'earlier', 'status' => 'published']);
        $newer = Entry::create(['entry_type_id' => $type->id, 'title' => "{$name} related", 'slug' => 'later', 'status' => 'published']);
        $unpublished = Entry::create(['entry_type_id' => $type->id, 'title' => 'Unpublished reference', 'slug' => 'draft-reference', 'status' => 'draft']);
        $source->syncFieldRelations($storages['links'], [$newer->id, $unpublished->id, $older->id]);
        $note = EntryType::firstOrCreate(['handle' => 'note'], ['name' => 'Note', 'plural_name' => 'Notes']);
        // The fallback template has a populated field for the selection provider to exclude.
        $note->fields()->firstOrCreate(['field_storage_id' => $storages['blurb']->id], ['label' => 'blurb']);
        Entry::create([
            'entry_type_id' => $note->id, 'title' => "{$name} note", 'slug' => 'fallback', 'status' => 'published',
            'values' => ['blurb' => "{$name} note blurb"],
        ]);
        $menus->save($site, 'main', 'Main', [
            [
                'target' => 'home', 'label' => "Home {$name}",
                'children' => [
                    ['target' => 'entry:'.$newer->id, 'label' => "{$name} reference"],
                    ['target' => 'entry:'.$source->id, 'label' => "{$name} story"],
                ],
            ],
        ], null);
        unset($fixture['org']);
        $cases[] = $fixture + [
            'org_id' => $org->id,
            'site_id' => $site->id,
            'badge' => "Badge {$org->slug} {$locale} <label> & text",
            'image' => $expectedImage,
        ];
    }
    $context->forget();

    return $cases;
}

/**
 * @param  array{org_id: int, site_id: int, name: string, title: ?string, locale: string, address: string, home: string, direction: string, fields: list<string>, badge: string, image: array{public_url: string, private_path: string}|null}  $case
 * @param  'home'|'article'|'note'  $view
 */
function verifyThemeProbeView(array $case, string $body, string $view): void
{
    $name = $case['name'];
    $locale = $case['locale'];
    $path = rtrim($case['home'], '/');
    $location = match ($view) {
        'home' => $case['home'],
        'article' => $path.'/article/story',
        'note' => $path.'/note/fallback',
    };
    requireThemeProbeCondition(str_contains($body, sprintf('lang="%s" dir="%s"', $locale, $case['direction'])), "Wrong locale or direction for {$name}.");
    $heading = match ($view) {
        'home' => "<h1>{$name}</h1>",
        'article' => '<h1 data-type="article">'.($case['title'] ?? $name).'</h1>',
        'note' => '<h1 data-fallback="note">'.$name.' note</h1>',
    };
    $badge = htmlspecialchars($case['badge'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    requireThemeProbeCondition(str_contains($body, $heading), "Wrong projected title for {$name}.");
    requireThemeProbeCondition(str_contains($body, '<a href="'.$location.'">'.$badge.'</a>')
        && ! str_contains($body, $case['badge']), "Wrong path, host badge or escaping for {$name}.");

    if ($view === 'home') {
        requireThemeProbeCondition(str_contains($body, 'data-home="yes"'), "A home view had an entry for {$name}.");
        $parent = strpos($body, '<a href="'.$case['home'].'">Home '.$name.'</a>');
        $firstChild = strpos($body, '<a href="'.$path.'/article/later" data-children="0">'.$name.' reference</a>');
        $secondChild = strpos($body, '<a href="'.$path.'/article/story" data-children="0">'.$name.' story</a>');
        requireThemeProbeCondition($parent !== false && $firstChild !== false && $secondChild !== false
            && $parent < $firstChild && $firstChild < $secondChild, "Wrong menu order or link for {$name}.");

        return;
    }

    if ($view === 'note') {
        requireThemeProbeCondition(str_contains($body, 'data-field-selection="empty"'), "An article field appeared on a note for {$name}.");

        return;
    }

    $shows = static fn (string $handle): bool => in_array($handle, $case['fields'], true);
    requireThemeProbeCondition(str_contains($body, '<p data-field="text" data-multiple="no">'.$name.' &lt;text&gt;</p>') === $shows('blurb')
        && ! str_contains($body, $name.' <text>'),
        "Wrong inline field selection for {$name}.");
    requireThemeProbeCondition(str_contains($body, '<p data-field="multi_select" data-multiple="yes">guide / lab</p>') === $shows('topics'),
        "Wrong list field selection or representation for {$name}.");
    requireThemeProbeCondition(str_contains($body, "<strong>{$name} body</strong>") === $shows('body'), "Wrong rich text selection for {$name}.");
    $plainBody = [];
    requireThemeProbeCondition((preg_match('~<pre data-plain-rich-text>(.*?)</pre>~s', $body, $plainBody) === 1) === $shows('body'),
        "Wrong plain rich text selection for {$name}.");
    $image = $case['image'];
    requireThemeProbeCondition(! str_contains($body, 'data-kitsune-media'), "Stored image references appeared for {$name}.");
    if ($image !== null) {
        $imageUrl = $image['public_url'];
        $formatted = [];
        requireThemeProbeCondition(preg_match('~<section>(.*?)</section>~s', $body, $formatted) === 1
            && substr_count($body, '<img ') === 1 && str_contains($formatted[1], 'src="'.$imageUrl.'"')
            && str_contains(strip_tags($formatted[1]), 'Private image placeholder')
            && ! str_contains($body, $image['private_path']), "Wrong public image or private fallback for {$name}.");
        $plain = $plainBody[1] ?? '';
        requireThemeProbeCondition(str_contains($plain, 'Public photograph') && str_contains($plain, 'Private image placeholder')
            && ! str_contains($plain, '&lt;img') && ! str_contains($plain, $imageUrl), "Wrong plain rich text image fallback for {$name}.");
    } else {
        requireThemeProbeCondition(! str_contains($body, '<img ') && ! str_contains($body, '/published-media/')
            && ! str_contains($body, 'Private image placeholder'), "Image content appeared outside the selected field for {$name}.");
    }
    $first = strpos($body, '<a href="'.$path.'/article/later">'.$name.' related</a>');
    $second = strpos($body, '<a href="'.$path.'/article/earlier">Untitled link</a>');
    requireThemeProbeCondition($shows('links') ? $first !== false && $second !== false && $first < $second : $first === false && $second === false,
        "Wrong related links for {$name}.");
    requireThemeProbeCondition(! str_contains($body, 'draft-reference') && ! str_contains($body, 'Unpublished reference'),
        "An unpublished relation appeared for {$name}.");
}
