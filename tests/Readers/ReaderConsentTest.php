<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Kitsune\Core\Models\ReaderConsentEvent;
use Kitsune\Core\Readers\ConsentPurpose;
use Kitsune\Core\Readers\GlobalPrivacyControl;
use Kitsune\Core\Readers\ReaderConsents;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Tests\Fixtures\EntitlementFixture;
use Kitsune\Core\Tests\Fixtures\FoldingAccount;
use Kitsune\Core\Tests\Fixtures\ReaderFixture;

beforeEach(function (): void {
    $this->world = ReaderFixture::world();
    ReaderFixture::mode($this->world['publisher'], 'sign-in');
    ReaderFixture::mode($this->world['rival'], 'sign-in');
    $site = $this->world['sites']['publisher'];
    $site->settings = [
        'reader_consent_profiling' => ['notice_version' => '2026-11', 'retention_days' => 30],
        'reader_consent_support_widget' => ['notice_version' => '2026-11', 'retention_days' => 7],
    ];
    $site->save();
    $this->reader = ReaderFixture::reader($this->world['publisher'], 'reader-consent@kitsune.test');
    ReaderFixture::signIn($this->reader);
});

it('records each purpose from an explicit form and withdraws it on the next request', function (): void {
    $path = '/publisher/account/privacy';
    $this->readerGet('/publisher/account')->assertOk()->assertSee($path);
    $this->readerGet($path)->assertOk()->assertSee('These choices apply only to Publisher.')
        ->assertHeader('Cache-Control', 'no-store, private')->assertSee('name="notice" value="2026-11"', false);

    $grant = ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => '2026-11', 'retention_days' => '30'];
    $this->readerPost($path, $grant)->assertStatus(303)->assertRedirect($path);
    $this->readerPost($path, $grant)->assertStatus(303);
    $this->readerGet($path)->assertOk()->assertSee('Withdraw permission')->assertSee('Allowed');
    $this->readerGet('/publisher-fr/account/privacy')->assertOk()->assertDontSee('Allowed');
    $this->readerGet('/rival/account/privacy')->assertRedirect('/rival/account/sign-in');
    $this->readerPost($path, ['purpose' => 'profiling', 'decision' => 'withdraw'])->assertStatus(303);
    $this->readerGet($path)->assertOk()->assertDontSee('Allowed');

    expect(DB::table('reader_consent_events')->orderBy('id')->pluck('granted')->map(fn ($value): bool => (bool) $value)->all())
        ->toBe([true, false]);
});

it('checks the current Site policy even with a previously resolved Site', function (string $purpose, ?array $replacement): void {
    $this->freezeTime();
    $site = $this->world['sites']['publisher'];
    $path = '/publisher/account/privacy';
    $choice = ConsentPurpose::from($purpose);
    $this->readerPost($path, [
        'purpose' => $purpose, 'decision' => 'grant', 'notice' => '2026-11',
        'retention_days' => (string) $site->settings[$choice->setting()]['retention_days'],
    ])->assertStatus(303);
    $request = Request::create($path);
    $consents = app(ReaderConsents::class);
    app(Context::class)->setSite($site);
    Auth::guard(ReaderFixture::GUARD)->setUser($this->reader);
    $gpc = Request::create($path, server: ['HTTP_SEC_GPC' => '1']);
    expect($consents->allows($request, $choice))->toBeTrue()
        ->and($consents->allows($gpc, $choice))->toBeFalse();

    $updated = $site->fresh();
    $settings = $updated->settings;
    unset($settings[$choice->setting()]);
    if ($replacement !== null) {
        $settings[$choice->setting()] = $replacement;
    }
    $updated->settings = $settings;
    $updated->save();
    $this->travel(2)->days();

    expect(app(Context::class)->site())->toBe($site)
        ->and($consents->allows($request, $choice))->toBeFalse()
        ->and(ReaderConsentEvent::query()->count())->toBe(1);
})->with([
    'disabled profiling' => ['profiling', null],
    'revised support notice' => ['support_widget', ['notice_version' => '2026-12', 'retention_days' => 7]],
    'shortened retention' => ['profiling', ['notice_version' => '2026-11', 'retention_days' => 1]],
]);

it('shows current notices and permits withdrawal when a read replica still offers the old policy', function (): void {
    if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $this->markTestSkipped('The isolated primary and replica fixture requires PDO SQLite.');
    }

    $name = 'consent-primary';
    config(['database.connections.'.$name => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ]]);
    $directory = sys_get_temp_dir().'/kitsune-consent-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);

    try {
        DB::usingConnection($name, function () use ($directory): void {
            expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
            $world = ReaderFixture::world();
            ReaderFixture::mode($world['publisher'], 'sign-in');
            $site = $world['sites']['publisher'];
            $policy = ['notice_version' => 'old', 'retention_days' => 30];
            $site->settings = ['reader_consent_profiling' => $policy, 'reader_consent_support_widget' => $policy];
            $site->save();
            ReaderFixture::signIn(ReaderFixture::reader($world['publisher'], 'choice@kitsune.test'));
            $path = '/publisher/account/privacy';
            $this->readerPost($path, ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => 'old', 'retention_days' => '30'])->assertStatus(303);

            $connection = DB::connection();
            $connection->statement('VACUUM INTO ?', [$directory.'/replica.sqlite']);
            $replica = new PDO('sqlite:'.$directory.'/replica.sqlite');
            $replica->exec('PRAGMA query_only = ON');
            $site->settings = ['reader_consent_support_widget' => ['notice_version' => 'current', 'retention_days' => 7]];
            $site->save();
            $connection->setReadPdo($replica);

            $this->readerGet($path)->assertOk()->assertDontSee('Allowed')->assertSee('Withdraw permission')
                ->assertSee('name="notice" value="current"', false)->assertDontSee('name="notice" value="old"', false);
            $this->readerPost($path, [
                'purpose' => 'support_widget', 'decision' => 'grant', 'notice' => 'old', 'retention_days' => '30',
            ])->assertStatus(409)->assertSee('name="notice" value="current"', false)
                ->assertSee('name="retention_days" value="7"', false)->assertDontSee('name="notice" value="old"', false);
            $this->readerPost($path, ['purpose' => 'profiling', 'decision' => 'withdraw'])->assertStatus(303);
            $this->readerGet($path)->assertOk()->assertDontSee('Withdraw permission');
            expect($connection->getReadPdo())->toBe($replica)
                ->and(DB::table('reader_consent_events')->count())->toBe(1)
                ->and(DB::table('reader_consent_events')->useWritePdo()->count())->toBe(2);
        });
    } finally {
        ReaderFixture::forget();
        DB::purge($name);
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('asks again when the retention period changes under the same notice', function (): void {
    $this->freezeTime();
    $path = '/publisher/account/privacy';
    $this->readerGet($path)->assertOk()->assertSee('Permission expires in 7 days');
    $grant = ['purpose' => 'support_widget', 'decision' => 'grant', 'notice' => '2026-11', 'retention_days' => '7'];

    expect(app(Kernel::class)->call('kitsune:readers', [
        'action' => 'consent', 'value' => 'support_widget', '--org' => 'publisher', '--site' => 'publisher',
        '--notice' => '2026-11', '--retention-days' => '90',
    ]))->toBe(0);

    $this->readerPost($path, $grant)->assertStatus(409)->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('<title>Error: Privacy choices — Publisher</title>', false)
        ->assertSee('role="alert" tabindex="-1" autofocus', false)
        ->assertSee('Your choice was not saved.')
        ->assertSee('href="#privacy-support_widget"', false)
        ->assertSee('id="privacy-support_widget" tabindex="-1"', false)
        ->assertSee('Permission expires in 90 days')->assertSee('name="retention_days" value="90"', false)
        ->assertDontSee('Your privacy choice was saved.');
    expect(DB::table('reader_consent_events')->exists())->toBeFalse();

    $this->readerPost($path, ['retention_days' => '90'] + $grant)->assertStatus(303)->assertRedirect($path);
    $this->readerGet($path)->assertOk()->assertSee('Your privacy choice was saved.')->assertSee('Allowed');
    $event = DB::table('reader_consent_events')->sole();
    expect($event->purpose)->toBe('support_widget')
        ->and(CarbonImmutable::parse($event->recorded_at)->addDays(90)->equalTo($event->expires_at))->toBeTrue();
});

it('requires the period in the form body for a grant', function (): void {
    $path = '/publisher/account/privacy';
    $grant = ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => '2026-11'];
    foreach ([[], ['retention_days' => ['30']], ['retention_days' => '30.0']] as $input) {
        $this->readerPost($path.'?retention_days=30', $grant + $input)->assertStatus(409)
            ->assertSee('Your choice was not saved.')->assertSee('name="retention_days" value="30"', false);
    }

    expect(DB::table('reader_consent_events')->exists())->toBeFalse();
});

it('refuses forged or stale choices and missing CSRF tokens', function (): void {
    $payload = ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => '2026-11', 'retention_days' => '30'];
    $this->readerPost('/publisher-fr/account/privacy', $payload)->assertStatus(409)
        ->assertSee('Your choice was not saved.')->assertDontSee('value="grant"', false);
    $this->readerPost('/publisher/account/privacy', ['notice' => 'old'] + $payload, headers: ['Accept' => 'application/json'])
        ->assertStatus(409)->assertHeader('Content-Type', 'application/json')->assertDontSee('<form', false);
    $this->readerPost('/publisher/account/privacy', ['notice' => 'old'] + $payload)->assertStatus(409)
        ->assertSee('name="notice" value="2026-11"', false)->assertDontSee('value="old"', false);
    $this->readerPost('/publisher/account/privacy', ['purpose' => 'undefined'] + $payload)->assertStatus(422);
    $this->readerPost('/publisher/account/privacy', $payload, token: false)->assertStatus(419);

    expect(DB::table('reader_consent_events')->exists())->toBeFalse();
});

it('honors GPC alongside an invalid duplicate and keeps the saved state off the shared web', function (): void {
    $path = '/publisher/account/privacy';
    $payload = ['purpose' => 'support_widget', 'decision' => 'grant', 'notice' => '2026-11', 'retention_days' => '7'];
    $this->readerPost($path, $payload)->assertStatus(303);
    $this->readerGet($path, ['Sec-GPC' => '0, 1'])->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Global Privacy Control is on')->assertDontSee('Allowed')->assertSee('Withdraw permission');
    $this->readerPost($path, $payload, headers: ['Sec-GPC' => '1'])->assertStatus(409)
        ->assertSee('Global Privacy Control is on')->assertSee('Withdraw permission')
        ->assertDontSee('value="grant"', false)->assertDontSee('Allowed');
    $this->readerGet($path)->assertOk()->assertSee('Allowed');

    expect(DB::table('reader_consent_events')->count())->toBe(1);
});

it('prevents pruning a newer short-lived grant from reactivating an earlier grant', function (): void {
    $path = '/publisher/account/privacy';
    $this->freezeTime();
    $this->readerPost($path, ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => '2026-11', 'retention_days' => '30'])->assertStatus(303);
    $site = $this->world['sites']['publisher'];
    $site->settings = ['reader_consent_profiling' => ['notice_version' => '2026-12', 'retention_days' => 1]];
    $site->save();
    $this->readerPost($path, ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => '2026-12', 'retention_days' => '1'])->assertStatus(303);
    $this->travel(2)->days();
    app(Context::class)->forget()->setOrg($this->world['publisher']);
    expect(app(ReaderConsents::class)->sweep($this->world['publisher']->id))->toBe(0);
    expect(ReaderConsentEvent::query()->count())->toBe(2);
    ReaderFixture::forget();
    $site->settings = ['reader_consent_profiling' => ['notice_version' => '2026-11', 'retention_days' => 30]];
    $site->save();
    $this->readerGet($path)->assertOk()->assertDontSee('Allowed');
});

it('exports scoped events and erases all of the subjects Sites without touching a matching foreign key', function (): void {
    $site = $this->world['sites']['publisher-fr'];
    $site->settings = ['reader_consent_profiling' => ['notice_version' => 'v1', 'retention_days' => 30]];
    $site->save();
    $readerKey = (string) $this->reader->getKey();
    $this->readerPost('/publisher-fr/account/privacy', ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => 'v1', 'retention_days' => '30'])->assertStatus(303);
    $this->readerPost('/publisher/account/privacy', ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => '2026-11', 'retention_days' => '30'])->assertStatus(303);
    $this->readerPost('/publisher/account/privacy', ['purpose' => 'profiling', 'decision' => 'withdraw'])->assertStatus(303);
    $row = (array) DB::table('reader_consent_events')->first();
    unset($row['id']);
    DB::table('reader_consent_events')->insert([
        'org_id' => $this->world['rival']->id,
        'site_id' => $this->world['sites']['rival']->id,
    ] + $row);

    app('session.store')->flush();
    ReaderFixture::forget();
    $console = app(Kernel::class);
    $arguments = ['--org' => 'publisher', '--reader' => $readerKey];
    $exit = $console->call('kitsune:readers', ['action' => 'export'] + $arguments);
    $output = $console->output();
    expect($exit)->toBe(0, $output);
    $export = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($export['consents'], 'site'))->toBe([$site->id, $this->world['sites']['publisher']->id, $this->world['sites']['publisher']->id])
        ->and(array_column($export['consents'], 'granted'))->toBe([true, true, false]);
    expect($console->call('kitsune:readers', ['action' => 'erase', '--force' => true] + $arguments))->toBe(0, $console->output())
        ->and(DB::table('reader_consent_events')->pluck('org_id')->all())->toBe([$this->world['rival']->id]);
});

it('rolls erasure back if a host observer recreates consent custody', function (): void {
    $this->readerPost('/publisher/account/privacy', ['purpose' => 'profiling', 'decision' => 'grant', 'notice' => '2026-11', 'retention_days' => '30'])->assertStatus(303);
    $row = (array) DB::table('reader_consent_events')->first();
    $recreated = false;
    $this->reader::deleted(static function () use ($row, &$recreated): void {
        $recreated = DB::table('reader_consent_events')->insert($row);
    });

    app('session.store')->flush();
    ReaderFixture::forget();
    $console = app(Kernel::class);
    expect($console->call('kitsune:readers', ['action' => 'erase', '--org' => 'publisher', '--reader' => (string) $this->reader->getKey(), '--force' => true]))
        ->toBe(1)
        ->and($recreated)->toBeTrue()
        ->and(DB::table('readers')->where('id', $this->reader->getKey())->exists())->toBeTrue()
        ->and(DB::table('reader_consent_events')->count())->toBe(1);
});

it('honors a valid field from separate GPC header values', function (array $values, bool $expected): void {
    $request = Request::create('/');
    $request->headers->set('Sec-GPC', $values);

    expect(GlobalPrivacyControl::requested($request))->toBe($expected);
})->with([
    [['0', '1'], true],
    [['true', '0'], false],
    [['01'], false],
    [['1, 0'], true],
]);

it('lets operators set and disable one Sites policy and explicitly sweep expired events', function (): void {
    $console = app(Kernel::class);
    $arguments = ['action' => 'consent', 'value' => 'profiling', '--org' => 'publisher', '--site' => 'publisher-fr'];
    expect($console->call('kitsune:readers', $arguments + ['--notice' => 'first']))->toBe(1)
        ->and($console->call('kitsune:readers', $arguments + ['--notice' => 'first', '--retention-days' => '1']))->toBe(0);
    $this->freezeTime();
    $this->readerGet('/publisher-fr/account/privacy')->assertOk()->assertSee('Permission expires in one day.');
    $this->readerPost('/publisher-fr/account/privacy', [
        'purpose' => 'profiling', 'decision' => 'grant', 'notice' => 'first', 'retention_days' => '1',
    ])->assertStatus(303);
    $this->readerGet('/publisher/account/privacy')->assertOk()->assertDontSee('Allowed');
    expect($console->call('kitsune:readers', $arguments + ['--disable' => true]))->toBe(0);
    $this->readerGet('/publisher-fr/account/privacy')->assertOk()->assertDontSee('Allowed')->assertSee('Withdraw permission');

    $this->travel(2)->days();
    $sweep = ['action' => 'consent-sweep', '--org' => 'publisher'];
    expect($console->call('kitsune:readers', $sweep))->toBe(1)
        ->and(DB::table('reader_consent_events')->count())->toBe(1)
        ->and($console->call('kitsune:readers', $sweep + ['--force' => true]))->toBe(0)
        ->and(DB::table('reader_consent_events')->count())->toBe(0);
});

it('uses the stored spelling of a case-folded host reader key for export and erasure', function (): void {
    app('session.store')->flush();
    ReaderFixture::forget();
    EntitlementFixture::declareReaders(FoldingAccount::class);
    app(Context::class)->setOrg($this->world['publisher']);
    FoldingAccount::query()->forceCreate(['id' => 'abc', 'email' => 'folding@kitsune.test']);
    DB::table('reader_consent_events')->insert([
        'org_id' => $this->world['publisher']->id,
        'site_id' => $this->world['sites']['publisher']->id,
        'reader_key' => 'abc',
        'purpose' => 'profiling',
        'notice_version' => 'first',
        'granted' => true,
        'recorded_at' => '2026-11-26 00:00:00',
        'expires_at' => '2026-12-01 00:00:00',
        'retain_until' => '2026-12-01 00:00:00',
    ]);

    $console = app(Kernel::class);
    $arguments = ['--org' => 'publisher', '--reader' => 'ABC'];
    expect($console->call('kitsune:readers', ['action' => 'export'] + $arguments))->toBe(0);
    $export = json_decode($console->output(), true, flags: JSON_THROW_ON_ERROR);
    expect($export['account']['reader'])->toBe('abc')->and($export['consents'])->toHaveCount(1)
        ->and($console->call('kitsune:readers', ['action' => 'erase', '--force' => true] + $arguments))->toBe(0)
        ->and(DB::table('reader_consent_events')->count())->toBe(0);
});

it('refuses an already loaded reader from another Org even without the privacy route middleware', function (): void {
    $site = $this->world['sites']['rival'];
    $site->settings = ['reader_consent_profiling' => ['notice_version' => 'first', 'retention_days' => 30]];
    $site->save();
    DB::table('reader_consent_events')->insert([
        'org_id' => $site->org_id,
        'site_id' => $site->id,
        'reader_key' => (string) $this->reader->getKey(),
        'purpose' => 'profiling',
        'notice_version' => 'first',
        'granted' => true,
        'recorded_at' => '2026-11-25 00:00:00',
        'expires_at' => '2030-01-01 00:00:00',
        'retain_until' => '2030-01-01 00:00:00',
    ]);
    app(Context::class)->forget()->setSite($site);
    Auth::guard(ReaderFixture::GUARD)->setUser($this->reader);

    expect(app(ReaderConsents::class)->allows(Request::create('/rival'), ConsentPurpose::Profiling))
        ->toBeFalse();
});
