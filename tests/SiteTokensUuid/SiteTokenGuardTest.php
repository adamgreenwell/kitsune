<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Kitsune\Core\Auth\Permissions;
use Kitsune\Core\Auth\RegistersOrgAwareProvider;
use Kitsune\Core\Http\Api\SiteAccessToken;
use Kitsune\Core\Http\Api\SiteTokens;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Role;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Tests\Fixtures\UuidUser;

#[OrgScopedThroughPivot(table: 'org_user', foreignKey: 'user_id')]
class SiteTokenUuidRequestStaff extends UuidUser implements HasTenants
{
    public function getTenants(Panel $panel): array|Collection
    {
        return [];
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return DB::table('site_user')->where('site_id', $tenant->getKey())
            ->where('user_id', $this->getKey())->exists();
    }
}

beforeEach(function (): void {
    config([
        'kitsune.api.staff_provider' => 'api-uuid-staff',
        'auth.providers.api-uuid-staff' => ['driver' => 'eloquent', 'model' => SiteTokenUuidRequestStaff::class],
    ]);
    RegistersOrgAwareProvider::on(app(), 'api-uuid-staff');
    SiteTokens::register();

    $this->org = Org::create(['slug' => 'api-uuid', 'name' => 'API UUID']);
    $this->otherOrg = Org::create(['slug' => 'other-uuid', 'name' => 'Other UUID']);
    $makeSite = static function (Org $org, string $handle): Site {
        app(Context::class)->setOrg($org);

        return Site::create([
            'handle' => $handle, 'slug' => $handle, 'name' => $handle,
            'url_strategy' => 'domain', 'base_url' => "https://{$handle}.example.test",
        ]);
    };
    $this->site = $makeSite($this->org, 'api-uuid');
    $this->sibling = $makeSite($this->org, 'sibling-uuid');
    $this->foreign = $makeSite($this->otherOrg, 'foreign-uuid');
    app(Context::class)->setSite($this->site);

    $this->actor = SiteTokenUuidRequestStaff::create(['email' => 'uuid@example.test']);
    foreach ([$this->org, $this->otherOrg] as $org) {
        DB::table('org_user')->insert(['org_id' => $org->id, 'user_id' => $this->actor->id]);
    }
    foreach ([$this->site, $this->sibling, $this->foreign] as $site) {
        DB::table('site_user')->insert(['site_id' => $site->id, 'user_id' => $this->actor->id]);
    }
    $this->type = EntryType::create(['handle' => 'article', 'name' => 'Article', 'plural_name' => 'Articles']);
    $this->role = Role::create(['handle' => 'api-reader', 'name' => 'API reader']);
    DB::table('role_user')->insert(['role_id' => $this->role->id, 'user_id' => $this->actor->id]);
    $this->role->grant('entry.article.view');

    Route::get('/keyed-api', static function (Request $request) {
        abort_unless(SiteTokens::allows($request, 'article', 'view'), 403);

        return response()->json(['actor_id' => $request->user(SiteTokens::GUARD)?->getAuthIdentifier()]);
    })->middleware(['auth:'.SiteTokens::GUARD, ResolveSiteFromRequest::class]);
    Route::get('/keyed-api-without-site', static fn () => response()->json(['unexpected' => true]))
        ->middleware('auth:'.SiteTokens::GUARD);

    $this->read = function (string $credential, string $handle = 'api-uuid', string $path = '/keyed-api') {
        app()->forgetScopedInstances();
        Permissions::forget();
        Auth::forgetGuards();
        Auth::shouldUse('web');

        return $this->getJson("https://{$handle}.example.test{$path}", ['Authorization' => 'Bearer '.$credential]);
    };
});

it('authenticates a UUID staff key only for its Site and current permission', function (): void {
    expect($this->actor->getKey())->toBeString()->toHaveLength(36);
    $credential = SiteTokens::issue($this->actor, 'UUID client', ['entry.article.view'], now()->addHour());
    expect(SiteAccessToken::query()->sole()->actor_id)->toBe($this->actor->id);

    ($this->read)($credential)->assertOk()->assertExactJson(['actor_id' => $this->actor->id]);
    ($this->read)($credential, 'sibling-uuid')->assertUnauthorized();
    ($this->read)($credential, 'foreign-uuid')->assertUnauthorized();
    ($this->read)($credential, path: '/keyed-api-without-site')->assertUnauthorized();

    app(Context::class)->setSite($this->site);
    $this->role->revoke('entry.article.view');
    ($this->read)($credential)->assertForbidden();
});

it('permanently revokes a UUID staff token when either membership is removed', function (): void {
    $credential = SiteTokens::issue($this->actor, 'Site membership', ['entry.article.view'], now()->addHour());
    ($this->read)($credential)->assertOk();

    DB::table('site_user')->where('site_id', $this->site->id)->where('user_id', $this->actor->id)->delete();
    expect(DB::table('site_api_tokens')->count())->toBe(0);
    DB::table('site_user')->insert(['site_id' => $this->site->id, 'user_id' => $this->actor->id]);
    ($this->read)($credential)->assertUnauthorized();

    app(Context::class)->setSite($this->site);
    $credential = SiteTokens::issue($this->actor, 'Org membership', ['entry.article.view'], now()->addHour());
    ($this->read)($credential)->assertOk();

    DB::table('org_user')->where('org_id', $this->org->id)->where('user_id', $this->actor->id)->delete();
    expect(DB::table('site_api_tokens')->count())->toBe(0);
    DB::table('org_user')->insert(['org_id' => $this->org->id, 'user_id' => $this->actor->id]);
    ($this->read)($credential)->assertUnauthorized();
});
