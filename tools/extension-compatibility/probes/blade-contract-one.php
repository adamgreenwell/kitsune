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
use Kitsune\Core\Themes\ThemeViewSelection;
use Symfony\Component\HttpFoundation\Response;

$root = sys_get_temp_dir().'/kitsune-blade-probe-'.bin2hex(random_bytes(12));

$exitCode = 0;
try {
    $autoload = realpath($argv[1] ?? '');
    requireThemeProbeCondition($autoload !== false && is_file($autoload), 'Expected the trusted candidate vendor/autoload.php file.');
    require $autoload;

    $files = new Filesystem;
    $theme = $root.'/resources/views/themes/independent';
    foreach (['bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        $files->ensureDirectoryExists($root.'/'.$directory);
    }
    $files->ensureDirectoryExists($theme.'/entries');
    $files->put($theme.'/theme.json', '{"contract":1,"entry_types":["article"]}');
    $files->put($theme.'/home.blade.php', <<<'BLADE'
        <main lang="{{ $kitsune->locale }}" dir="{{ $kitsune->direction }}">
            <h1>{{ $kitsune->siteName }}</h1>
            <a href="{{ $kitsune->homePath }}">{{ $kitsune->hostData['badge'] }}</a>
            @foreach ($kitsune->menu(handle: 'main') as $item)
                @php(requireThemeProbeCondition(count($item) === 3 && isset($item['label'], $item['path'], $item['children']), 'The menu item shape changed.'))
                <a href="{{ $item['path'] }}">{{ $item['label'] }}</a>
                @foreach ($item['children'] as $child)
                    @php(requireThemeProbeCondition(count($child) === 3 && isset($child['label'], $child['path'], $child['children']), 'The menu child shape changed.'))
                    <a href="{{ $child['path'] }}" data-children="{{ count($child['children']) }}">{{ $child['label'] }}</a>
                @endforeach
            @endforeach
        </main>
        BLADE);
    $files->put($theme.'/entries/article.blade.php', <<<'BLADE'
        <main lang="{{ $kitsune->locale }}" dir="{{ $kitsune->direction }}">
            <h1 data-type="{{ $kitsune->entry['type'] }}">{{ $kitsune->entry['title'] ?? $kitsune->siteName }}</h1>
            <a href="{{ $kitsune->entry['path'] }}">{{ $kitsune->hostData['badge'] }}</a>
            @if ($blurb = $kitsune->field(handle: 'blurb'))
                <p data-field="{{ $blurb['type'] }}" data-multiple="{{ $blurb['multiple'] ? 'yes' : 'no' }}">{{ $blurb['value'] }}</p>
            @endif
            @if ($topics = $kitsune->field('topics'))
                <p data-field="{{ $topics['type'] }}" data-multiple="{{ $topics['multiple'] ? 'yes' : 'no' }}">{{ implode(' / ', $topics['value']) }}</p>
            @endif
            @if ($body = $kitsune->richText(handle: 'body'))
                <section>{{ $body }}</section>
            @endif
            @foreach ($kitsune->related(handle: 'links') as $link)
                <a href="{{ $link['path'] }}">{{ $link['title'] ?? 'Untitled link' }}</a>
            @endforeach
        </main>
        BLADE);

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
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $root.'/storage/framework/views',
        ]);
    });

    $console = $app->make(ConsoleKernel::class);
    requireThemeProbeCondition($console->call('migrate', ['--force' => true]) === 0, 'Could not migrate the disposable SQLite database.');
    $cases = seedThemeProbe($app->make(Context::class), $app->make(SiteMenus::class));

    $selection = new class($cases) implements ThemeViewSelection
    {
        /** @var list<string|null> */
        public array $entryTypes = [];

        public function __construct(private readonly array $cases) {}

        public function forRender(int $orgId, int $siteId, ?string $entryType): array
        {
            foreach ($this->cases as $case) {
                if ($case['org_id'] === $orgId && $case['site_id'] === $siteId) {
                    $this->entryTypes[] = $entryType;

                    return [
                        'fields' => $entryType === 'article' ? $case['fields'] : [],
                        'hostData' => ['badge' => $case['badge']],
                    ];
                }
            }

            throw new RuntimeException('The host received an unexpected Site.');
        }
    };
    $app->instance(ThemeViewSelection::class, $selection);

    $kernel = $app->make(HttpKernel::class);
    $rendered = [];
    foreach ([1, 2, 0, 2, 0, 1] as $number) {
        $case = $cases[$number];
        foreach ([false, true] as $entry) {
            $url = $case['address'].($entry ? '/article/story' : '');
            $request = Request::create($url);
            $selection->entryTypes = [];
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            requireThemeProbeCondition($response->getStatusCode() === 200, "Expected a published page at {$url}, got {$response->getStatusCode()}.");
            requireThemeProbeCondition($response->headers->get('Cache-Control') === 'no-store, private', "Unexpected caching at {$url}.");
            requireThemeProbeCondition(! $response->headers->has('ETag'), "Unexpected ETag at {$url}.");
            requireThemeProbeCondition(array_values(array_unique($selection->entryTypes, SORT_REGULAR)) === [$entry ? 'article' : null],
                "The host received an unexpected entry type for {$url}.");
            $body = $response->getContent();
            verifyThemeProbeView($case, $body, $entry);
            requireThemeProbeCondition(! isset($rendered[$url]) || $rendered[$url] === $body, "Repeated rendering changed {$url}.");
            $rendered[$url] = $body;
        }
    }
    requireThemeProbeCondition(count($rendered) === 6, 'The host did not render all routes.');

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

function requireThemeProbeCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Fixture setup alone uses persistence models. The independent theme consumes the Blade contract.
 *
 * @return list<array{org_id: int, site_id: int, name: string, title: ?string, locale: string, address: string, home: string, direction: string, fields: list<string>, badge: string}>
 */
function seedThemeProbe(Context $context, SiteMenus $menus): array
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
        foreach (['blurb' => 'text', 'body' => 'rich_text', 'links' => 'relation', 'topics' => 'multi_select'] as $handle => $kind) {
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
        $older = Entry::create(['entry_type_id' => $type->id, 'title' => null, 'slug' => 'earlier', 'status' => 'published']);
        $newer = Entry::create(['entry_type_id' => $type->id, 'title' => "{$name} related", 'slug' => 'later', 'status' => 'published']);
        $unpublished = Entry::create(['entry_type_id' => $type->id, 'title' => 'Unpublished reference', 'slug' => 'draft-reference', 'status' => 'draft']);
        $source->syncFieldRelations($storages['links'], [$newer->id, $unpublished->id, $older->id]);
        $menus->save($site, 'main', 'Main', [
            [
                'target' => 'home', 'label' => "Home {$name}",
                'children' => [['target' => 'entry:'.$source->id, 'label' => "{$name} story"]],
            ],
        ], null);
        unset($fixture['org']);
        $cases[] = $fixture + [
            'org_id' => $org->id,
            'site_id' => $site->id,
            'badge' => "Badge {$org->slug} {$locale}",
        ];
    }
    $context->forget();

    return $cases;
}

/** @param array{org_id: int, site_id: int, name: string, title: ?string, locale: string, address: string, home: string, direction: string, fields: list<string>, badge: string} $case */
function verifyThemeProbeView(array $case, string $body, bool $entry): void
{
    $name = $case['name'];
    $locale = $case['locale'];
    $path = rtrim($case['home'], '/');
    $location = $entry ? $path.'/article/story' : $case['home'];
    requireThemeProbeCondition(str_contains($body, sprintf('lang="%s" dir="%s"', $locale, $case['direction'])), "Wrong locale or direction for {$name}.");
    $heading = $entry ? '<h1 data-type="article">'.($case['title'] ?? $name).'</h1>' : "<h1>{$name}</h1>";
    requireThemeProbeCondition(str_contains($body, $heading), "Wrong projected title for {$name}.");
    requireThemeProbeCondition(str_contains($body, '<a href="'.$location.'">'.$case['badge'].'</a>'), "Wrong path or host badge for {$name}.");

    if (! $entry) {
        $parent = strpos($body, '<a href="'.$case['home'].'">Home '.$name.'</a>');
        $child = strpos($body, '<a href="'.$path.'/article/story" data-children="0">'.$name.' story</a>');
        requireThemeProbeCondition($parent !== false && $child !== false && $parent < $child, "Wrong menu for {$name}.");

        return;
    }

    $shows = static fn (string $handle): bool => in_array($handle, $case['fields'], true);
    requireThemeProbeCondition(str_contains($body, '<p data-field="text" data-multiple="no">'.$name.' &lt;text&gt;</p>') === $shows('blurb'),
        "Wrong inline field selection for {$name}.");
    requireThemeProbeCondition(str_contains($body, '<p data-field="multi_select" data-multiple="yes">guide / lab</p>') === $shows('topics'),
        "Wrong list field selection or representation for {$name}.");
    requireThemeProbeCondition(str_contains($body, "<strong>{$name} body</strong>") === $shows('body'), "Wrong rich text selection for {$name}.");
    $first = strpos($body, '<a href="'.$path.'/article/later">'.$name.' related</a>');
    $second = strpos($body, '<a href="'.$path.'/article/earlier">Untitled link</a>');
    requireThemeProbeCondition($shows('links') ? $first !== false && $second !== false && $first < $second : $first === false && $second === false,
        "Wrong related links for {$name}.");
    requireThemeProbeCondition(! str_contains($body, 'draft-reference') && ! str_contains($body, 'Unpublished reference'),
        "An unpublished relation appeared for {$name}.");
}
