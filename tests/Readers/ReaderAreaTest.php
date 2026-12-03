<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Kitsune\Core\Http\Middleware\IsolateDownload;
use Kitsune\Core\Http\Middleware\ReaderArea;
use Kitsune\Core\Http\Middleware\RequireReader;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Http\Middleware\SetSiteLocale;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Readers\ReaderRoutes;
use Kitsune\Core\Tests\Fixtures\PanelTenancy;
use Kitsune\Core\Tests\Fixtures\ReaderFixture;
use Kitsune\Core\Tests\Fixtures\TestReader;
use Symfony\Component\HttpFoundation\Response;

/*
 * Where the reader pages are, and when they are not — ADR-037, as built. Every misconfiguration is a 404 that names
 * nothing; `kitsune:readers status` is where the operator learns why.
 */

beforeEach(function (): void {
    $this->world = ReaderFixture::world();
    ReaderFixture::mode($this->world['publisher'], 'sign-in');
    ReaderFixture::mode($this->world['rival'], 'sign-in');
});

/**
 * Every reader page of a site, each as a request that would otherwise answer: GETs and POSTs with the body's token.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function areaPages(string $prefix): array
{
    return [
        'the account page' => ['GET', $prefix.'/account'],
        'the sign-in page' => ['GET', $prefix.'/account/sign-in'],
        'signing in' => ['POST', $prefix.'/account/sign-in'],
        'signing out' => ['POST', $prefix.'/account/sign-out'],
        'the sign-up page' => ['GET', $prefix.'/account/register'],
        'asking for a sign-up link' => ['POST', $prefix.'/account/register'],
        'a sign-up link' => ['GET', $prefix.'/account/register/complete'],
        'finishing a sign-up' => ['POST', $prefix.'/account/register/complete'],
        'the recovery page' => ['GET', $prefix.'/account/recover'],
        'asking for a recovery link' => ['POST', $prefix.'/account/recover'],
        'a recovery link' => ['GET', $prefix.'/account/reset'],
        'choosing a new password' => ['POST', $prefix.'/account/reset'],
        'a download\'s page' => ['GET', $prefix.'/account/downloads/1'],
        'a download\'s file' => ['GET', $prefix.'/account/downloads/1/file'],
    ];
}

/** Each of a site's reader pages answers with this status. */
function areaAnswers(object $test, string $prefix, int $status): void
{
    foreach (areaPages($prefix) as $name => [$method, $path]) {
        $response = $method === 'GET'
            ? $test->readerGet($path)
            : $test->readerPost($path, ['email' => 'nobody@kitsune.test', 'password' => 'not-the-password-at-all', 'password_confirmation' => 'not-the-password-at-all']);

        expect($response->getStatusCode())->toBe($status, "{$name} ({$method} {$path})");
    }
}

/** The route a request would reach, without running it. */
function areaRouteFor(string $method, string $uri, bool $compiled = false): RoutingRoute
{
    $router = app('router');
    $routes = $router->getRoutes();

    if ($compiled) {
        $routes->refreshNameLookups();
        $compiledRoutes = $routes->compile();
        $routes = (new CompiledRouteCollection($compiledRoutes['compiled'], $compiledRoutes['attributes']))
            ->setRouter($router)
            ->setContainer(Container::getInstance());
    }

    return $routes->match(Request::create($uri, $method));
}

// ---- Routes ---------------------------------------------------------------------------------------------------------

it('marks every reader route a fallback, registered ahead of the skeleton\'s catch-all', function (): void {
    $fallbacks = array_values(array_filter(app('router')->getRoutes()->getRoutes(), static fn (RoutingRoute $route): bool => $route->isFallback));
    $uris = array_map(static fn (RoutingRoute $route): string => implode('|', $route->methods()).' '.$route->uri(), $fallbacks);
    $accounts = array_filter(app('router')->getRoutes()->getRoutes(), static fn (RoutingRoute $route): bool => str_contains($route->uri(), 'account'));
    // Optional host modules also contribute account leaves. Keep core's exact shape pinned, and check every
    // account leaf for fallback precedence so an optional route cannot swallow a panel or host route either.
    $readers = array_filter($accounts, static fn (RoutingRoute $route): bool => str_starts_with($route->getActionName(), 'Kitsune\\Core\\Http\\Controllers\\Readers\\'));

    expect($readers)->toHaveCount(36)
        ->and(array_filter($accounts, static fn (RoutingRoute $route): bool => ! $route->isFallback))->toBe([])
        ->and(end($uris))->toBe('GET|HEAD {fallbackPlaceholder}')
        ->and($uris)->toContain('GET|HEAD account', 'GET|HEAD account/sign-in', 'POST account/sign-in', 'POST account/sign-out')
        ->and($uris)->toContain('GET|HEAD {readerSite}/account', 'POST {readerSite}/account/sign-out')
        ->and($uris)->toContain('GET|HEAD account/privacy', 'POST account/privacy', 'GET|HEAD {readerSite}/account/privacy', 'POST {readerSite}/account/privacy')
        ->and($uris)->toContain('GET|HEAD account/register', 'POST account/register', 'GET|HEAD account/register/complete', 'POST account/register/complete')
        ->and($uris)->toContain('GET|HEAD {readerSite}/account/recover', 'POST {readerSite}/account/recover', 'GET|HEAD {readerSite}/account/reset', 'POST {readerSite}/account/reset')
        ->and($uris)->toContain('GET|HEAD account/downloads/{id}', 'GET|HEAD account/downloads/{id}/file', 'GET|HEAD {readerSite}/account/downloads/{id}', 'GET|HEAD {readerSite}/account/downloads/{id}/file')
        ->and($uris)->toContain('GET|HEAD account/downloads', 'GET|HEAD account/downloads/page/{page}', 'GET|HEAD {readerSite}/account/downloads', 'GET|HEAD {readerSite}/account/downloads/page/{page}');

    foreach ([
        '/account/downloads' => 'account/downloads',
        '/account/downloads/page/2' => 'account/downloads/page/{page}',
        '/publisher/account/downloads' => '{readerSite}/account/downloads',
        '/publisher/account/downloads/page/2' => '{readerSite}/account/downloads/page/{page}',
    ] as $path => $uri) {
        $route = areaRouteFor('GET', $path);
        expect($route->uri())->toBe($uri)
            ->and($route->isFallback)->toBeTrue()
            ->and($route->gatherMiddleware())->toContain(ResolveSiteFromRequest::class, SetSiteLocale::class, ReaderArea::class.':download', IsolateDownload::class, RequireReader::class)
            ->not->toContain(ReaderArea::class);
    }
});

/*
 * ⚠️ NO `where()` ON A DOWNLOAD'S ID (ADR-041). A route that refused `abc` would hand it to the skeleton's catch-all, whose
 * placeholder answers 200 (AGENTS.md §6); unconstrained, the id reaches `MediaStream::key()`, which refuses it.
 */
it('constrains a download\'s id nowhere in the route, so a malformed one still reaches the route that refuses it', function (): void {
    foreach (['/publisher/account/downloads/abc' => '{readerSite}/account/downloads/{id}', '/publisher/account/downloads/1abc/file' => '{readerSite}/account/downloads/{id}/file', '/account/downloads/-1' => 'account/downloads/{id}'] as $path => $uri) {
        $route = areaRouteFor('GET', $path);

        expect($route->uri())->toBe($uri)
            ->and(array_keys($route->wheres))->toBe($uri === 'account/downloads/{id}' ? [] : [ReaderRoutes::SITE_PARAMETER]);
    }
});

it('builds the site pattern from the model\'s own constants', function (): void {
    expect(ReaderRoutes::sitePattern())->toBe(Site::PREFIX_SEGMENT_PATTERN.'(?:/'.Site::PREFIX_SEGMENT_PATTERN.'){0,'.(Site::MAX_PREFIX_SEGMENTS - 1).'}')
        ->and(areaRouteFor('GET', '/publisher/account')->wheres)->toBe([ReaderRoutes::SITE_PARAMETER => ReaderRoutes::sitePattern()]);
});

it('lets a panel or host route win at any depth, cached or not — an entry type may be called "account"', function (bool $compiled): void {
    Route::get('admin/{tenant}/c/{type}', static fn (): string => 'panel')->name('test.panel.index');
    Route::get('admin/{tenant}', static fn (): string => 'panel')->name('test.panel.dashboard');

    expect(areaRouteFor('GET', '/admin/publisher/c/account', $compiled)->getName())->toBe('test.panel.index')
        ->and(areaRouteFor('GET', '/admin/publisher', $compiled)->getName())->toBe('test.panel.dashboard')
        ->and(areaRouteFor('GET', '/publisher/account', $compiled)->uri())->toBe('{readerSite}/account')
        ->and(areaRouteFor('POST', '/publisher/account/sign-in', $compiled)->uri())->toBe('{readerSite}/account/sign-in');
})->with(['uncached' => [false], 'compiled' => [true]]);

it('reaches a reader page under a prefix of four segments, and not five', function (): void {
    expect(areaRouteFor('GET', '/a/b/c/d/account/sign-in')->uri())->toBe('{readerSite}/account/sign-in')
        ->and(areaRouteFor('GET', '/a/b/c/d/e/account/sign-in')->uri())->toBe('{fallbackPlaceholder}');

    ReaderFixture::site($this->world['publisher'], 'deep', 'Deep', '/news/fr/x/y');
    $this->readerGet('/news/fr/x/y/account/sign-in')->assertOk()->assertSee('<title>Sign in — Deep</title>', false);
});

it('serves a site whose prefix has two segments', function (): void {
    ReaderFixture::site($this->world['publisher'], 'news-fr', 'News FR', '/news/fr', 'he');

    $this->readerGet('/news/fr/account/sign-in')->assertOk()->assertSee('<html lang="he" dir="rtl">', false);
});

// ---- Fail closed ----------------------------------------------------------------------------------------------------

it('serves every page of a site whose accounts are switched on', function (): void {
    $this->readerGet('/publisher/account')->assertStatus(303)->assertHeader('Location', '/publisher/account/sign-in');
    $this->readerGet('/publisher/account/sign-in')->assertOk();
    $this->readerPost('/publisher/account/sign-in', ['email' => 'nobody@kitsune.test', 'password' => 'not-the-password-at-all'])->assertStatus(422);
    $this->readerPost('/publisher/account/sign-out')->assertStatus(303)->assertHeader('Location', '/publisher/account/sign-in');
});

it('serves sign-up only where accounts are open, and recovery wherever a reader can sign in', function (): void {
    // `sign-in`: no one may create an account, and a reader who has one may still recover it.
    $this->readerGet('/publisher/account/register')->assertNotFound();
    $this->readerPost('/publisher/account/register', ['email' => 'nobody@kitsune.test'])->assertNotFound();
    $this->readerGet('/publisher/account/register/complete')->assertNotFound();
    $this->readerPost('/publisher/account/register/complete', ['password' => 'x'])->assertNotFound();
    $this->readerGet('/publisher/account/recover')->assertOk();
    $this->readerGet('/publisher/account/reset')->assertStatus(410);

    ReaderFixture::mode($this->world['publisher'], 'open');

    $this->readerGet('/publisher/account/register')->assertOk();
    $this->readerGet('/publisher/account/register/complete')->assertStatus(410);
    $this->readerGet('/publisher/account/recover')->assertOk();
});

it('answers a stranger\'s path that resolves no site with 404', function (): void {
    areaAnswers($this, '/nowhere', 404);
    areaAnswers($this, '', 404);
});

it('answers 404 everywhere while accounts are off — the default', function (): void {
    ReaderFixture::mode($this->world['publisher'], 'off');
    areaAnswers($this, '/publisher', 404);

    // And with no mode stored anywhere: the platform default.
    $this->world['publisher']->settings = null;
    $this->world['publisher']->save();
    ReaderFixture::forget();
    areaAnswers($this, '/publisher', 404);
});

it('reads a mode nothing could have stored as off', function (string $stored): void {
    // Below Eloquent, as only a hand-written query could: `SettingsGuard` refuses it on every save.
    DB::table('orgs')->where('id', $this->world['publisher']->getKey())->update(['settings' => json_encode(['reader_accounts' => json_decode($stored)])]);
    ReaderFixture::forget();

    areaAnswers($this, '/publisher', 404);
})->with([
    'a word it is not' => ['"yes"'],
    'upper case' => ['"OPEN"'],
    'true' => ['true'],
    'a list' => ['["open"]'],
]);

it('decides per site: a site switched off under an org that is on answers 404, and its sibling does not', function (): void {
    ReaderFixture::mode($this->world['sites']['publisher-fr'], 'off');

    $this->readerGet('/publisher-fr/account/sign-in')->assertNotFound();
    $this->readerGet('/publisher/account/sign-in')->assertOk();

    ReaderFixture::mode($this->world['publisher'], 'off');
    ReaderFixture::mode($this->world['sites']['publisher-fr'], 'open');

    $this->readerGet('/publisher-fr/account/sign-in')->assertOk();
    $this->readerGet('/publisher/account/sign-in')->assertNotFound();
});

it('answers 404 while no reader guard is declared', function (): void {
    config(['kitsune.readers.guard' => null]);

    areaAnswers($this, '/publisher', 404);
});

it('answers 404 while the guard\'s model does not implement ReaderAccount', function (): void {
    config(['auth.providers.readers.model' => TestReader::class]);

    areaAnswers($this, '/publisher', 404);
});

it('answers 404 while the guard is not a session guard', function (): void {
    config(['auth.guards.readers.driver' => 'token']);

    areaAnswers($this, '/publisher', 404);
});

it('answers 404 while the guard is a panel\'s', function (): void {
    PanelTenancy::enter($this->world['sites']['publisher'])->authGuard('readers');

    areaAnswers($this, '/publisher', 404);
});

it('answers 404 for a path whose first segment is a panel\'s, even when a site claims that prefix', function (): void {
    // The skeleton's panel is at `/admin`; this fixture's has no path until it is given one.
    PanelTenancy::enter($this->world['sites']['publisher'])->path('admin');
    ReaderFixture::site($this->world['publisher'], 'admin-site', 'Admin Site', '/admin');

    areaAnswers($this, '/admin', 404);
    areaAnswers($this, '/ADMIN', 404);
});

it('answers 404 inside a panel whose path has two segments', function (): void {
    PanelTenancy::enter($this->world['sites']['publisher'])->path('cp/admin');
    ReaderFixture::site($this->world['publisher'], 'cp-site', 'CP Site', '/cp/admin');

    areaAnswers($this, '/cp/admin', 404);
    $this->readerGet('/publisher/account/sign-in')->assertOk();
});

it('answers 404 inside a panel on its own domains only', function (): void {
    PanelTenancy::enter($this->world['sites']['publisher'])->path('admin')->domain('admin.example.test');
    ReaderFixture::site($this->world['publisher'], 'admin-site', 'Admin Site', '/admin');

    $this->readerGet('/admin/account/sign-in')->assertOk()->assertSee('<title>Sign in — Admin Site</title>', false);
    $this->readerGet('https://admin.example.test/admin/account/sign-in')->assertNotFound();
});

it('answers 404 everywhere a panel at the root owns, and nowhere else', function (): void {
    $panel = PanelTenancy::enter($this->world['sites']['publisher']);

    // At the root, with no domain: the whole host is the panel's.
    areaAnswers($this, '/publisher', 404);

    // At the root of another host only.
    $panel->domain('admin.example.test');
    $this->readerGet('/publisher/account/sign-in')->assertOk();
    $this->readerGet('https://admin.example.test/publisher/account/sign-in')->assertNotFound();
});

it('answers a page once per site: a deeper path under a site\'s prefix is not that site\'s', function (): void {
    areaAnswers($this, '/publisher/x', 404);
    areaAnswers($this, '/publisher/publisher', 404);
});

it('matches the prefix whatever its case', function (): void {
    $this->readerGet('/PUBLISHER/account/sign-in')->assertOk()->assertSee('<title>Sign in — Publisher</title>', false);
});

it('serves a site with a host on that host only', function (): void {
    $this->readerGet('https://rival.test/shop/account/sign-in')->assertOk()->assertSee('<title>Sign in — Rival Shop</title>', false);
    $this->readerGet('https://elsewhere.test/shop/account/sign-in')->assertNotFound();
});

it('answers with headers for a page that holds a password form', function (): void {
    ReaderFixture::mode($this->world['publisher'], 'open');

    foreach ([
        $this->readerGet('/publisher/account/sign-in'),
        $this->readerGet('/publisher/account'),
        $this->readerGet('/publisher/account/register'),
        $this->readerPost('/publisher/account/register', ['email' => 'nobody@kitsune.test']),
        $this->readerGet('/publisher/account/register/complete?token='.str_repeat('a', 43)),
        $this->readerGet('/publisher/account/register/complete'),
        $this->readerGet('/publisher/account/recover'),
        $this->readerPost('/publisher/account/recover', ['email' => 'nobody@kitsune.test']),
        $this->readerGet('/publisher/account/reset?token='.str_repeat('a', 43)),
        $this->readerPost('/publisher/account/reset', ['password' => 'x']),
        $this->readerPost('/publisher/account/sign-in', ['email' => 'nobody@kitsune.test', 'password' => 'not-the-password-at-all']),
        $this->readerPost('/publisher/account/sign-in', [], token: false),
    ] as $response) {
        foreach (ReaderArea::HEADERS as $name => $value) {
            $response->assertHeader($name, $value);
        }
    }

    expect(ReaderArea::HEADERS)->toBe([
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
    ]);
});

/*
 * ⚠️ A FILE'S HEADERS ONLY WHERE BOTH SAY IT IS ONE (ADR-041): the route asked for `download`, and the answer carries
 * `Content-Disposition`. The landing page and a refusal on that route keep the page set, and a page anywhere else that
 * happened to carry the header keeps it too. Not keyed on the response's class: a future `BinaryFileResponse` must not
 * quietly get the page set.
 */
it('sends a file\'s headers only from the download route, and only with the file', function (): void {
    $file = static fn (): Response => response('bytes', 200, ['Content-Disposition' => 'attachment; filename=a.pdf']);
    $page = static fn (): Response => response('<p>page</p>');
    $area = [ResolveSiteFromRequest::class, SetSiteLocale::class];

    Route::get('{readerSite}/account/probe-file', $file)->middleware([...$area, ReaderArea::class.':download']);
    Route::get('{readerSite}/account/probe-page', $page)->middleware([...$area, ReaderArea::class.':download']);
    Route::get('{readerSite}/account/probe-elsewhere', $file)->middleware([...$area, ReaderArea::class]);

    $served = $this->readerGet('/publisher/account/probe-file')->assertOk();

    foreach (ReaderArea::FILE_HEADERS as $name => $value) {
        $served->assertHeader($name, $value);
    }

    foreach (['/publisher/account/probe-page', '/publisher/account/probe-elsewhere'] as $path) {
        $response = $this->readerGet($path)->assertOk();

        foreach (ReaderArea::HEADERS as $name => $value) {
            $response->assertHeader($name, $value);
        }

        $response->assertHeaderMissing('Cross-Origin-Resource-Policy');
    }

    // Served wherever a reader can sign in, and nowhere else: `download` is `sign-in`'s mode.
    ReaderFixture::mode($this->world['publisher'], 'off');
    $this->readerGet('/publisher/account/probe-file')->assertNotFound();

    expect(ReaderArea::FILE_HEADERS)->toBe([
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex',
        'Content-Security-Policy' => "default-src 'none'; sandbox; frame-ancestors 'none'",
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ]);
});
