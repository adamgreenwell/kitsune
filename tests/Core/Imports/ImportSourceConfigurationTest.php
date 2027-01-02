<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Kitsune\Core\Console\ImportDraftsCommand;
use Kitsune\Core\Console\ImportSourceConfigurationCommand;
use Kitsune\Core\Imports\ImportPlan;
use Kitsune\Core\Imports\ImportSourceOperator;
use Kitsune\Core\Imports\ImportSourceRefused;
use Kitsune\Core\Imports\OfflineWordPressSource;
use Kitsune\Core\Models\AuditLog;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\ImportSource;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use Pdo\Mysql;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $kernel = app(Kernel::class);
    $kernel->registerCommand(app(ImportDraftsCommand::class));
    $kernel->registerCommand(app(ImportSourceConfigurationCommand::class));
    $context = app(Context::class);
    $org = Org::create(['name' => 'Home', 'slug' => 'home']);
    $foreign = Org::create(['name' => 'Foreign', 'slug' => 'foreign']);
    foreach (['home' => $org, 'sibling' => $org, 'foreign' => $foreign] as $handle => $owner) {
        $context->setOrg($owner);
        $this->{$handle} = Site::create(['name' => $handle, 'slug' => $handle, 'handle' => $handle, 'locale' => 'en']);
    }
    $context->setSite($this->home);
    EntryType::create(['name' => 'Article', 'handle' => 'article', 'plural_name' => 'Articles']);
    config(['kitsune.imports.offline_wordpress' => ['offline-copy' => [
        'database' => 'kitsune_source_fixture', 'host' => '127.0.0.1', 'port' => 1,
    ]]]);
    config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32)), 'app.previous_keys' => []]);
});

afterEach(function (): void {
    DB::disableQueryLog();
    app(Context::class)->forget();
});

/** @return array{0:int, 1:string} */
function importConfigurationCall(string $action, array $options = [], string $stdin = '', string $command = 'kitsune:import-source'): array
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $stdin);
    rewind($stream);
    $input = new ArrayInput(['command' => $command, 'action' => $action, ...$options]);
    $input->setStream($stream);
    $input->setInteractive(false);

    try {
        $status = app(Kernel::class)->handle($input, $output = new BufferedOutput);

        return [$status, $output->fetch()];
    } finally {
        fclose($stream);
    }
}

function importConfigurationScope(array $replace = []): array
{
    return array_replace(['--org' => 'home', '--site' => 'home', '--source' => 'reviewed-blog'], $replace);
}

function importConfigurationInput(array $replace = []): string
{
    return json_encode(array_replace([
        'username' => 'source_fixture_reader',
        'password' => 'disposable-source-fixture-only',
        'blog' => 'https://fixture.example.test/blog',
        'prefix' => 'wp_',
    ], $replace), JSON_THROW_ON_ERROR)."\n";
}

function importConfigurationSet(array $scope = [], array $input = []): array
{
    return importConfigurationCall('set', importConfigurationScope($scope) + ['--profile' => 'offline-copy', '--stdin' => true],
        importConfigurationInput($input));
}

function importConfigurationPreview(string $path, array $replace = []): array
{
    return importConfigurationCall('preview', array_replace(importConfigurationScope() + [
        'path' => $path, '--stored-wordpress-source' => true, '--format' => 'wordpress-database',
        '--type' => ['post=article'], '--complete' => true,
    ], $replace), command: 'kitsune:import-drafts');
}

it('seals one explicit configuration without putting its login into SQL bindings or audit data', function (): void {
    $context = app(Context::class)->setSite($this->sibling);
    $destinations = config('database.connections');
    DB::enableQueryLog();
    [$status, $output] = importConfigurationSet();
    $row = DB::table('import_source_configurations')->sole();
    $audit = AuditLog::query()->where('action', 'import_source.configured')->sole();
    $observed = json_encode([$output, DB::getQueryLog(), $row, $audit], JSON_THROW_ON_ERROR);

    expect($status)->toBe(0)
        ->and($context->siteId())->toBe($this->sibling->id)
        ->and($row->site_id)->toBe($this->home->id)
        ->and($row->org_id)->toBe($this->home->org_id)
        ->and($audit->site_id)->toBe($this->home->id)
        ->and($audit->actor_id)->toBeNull()
        ->and($observed)->not->toContain('source_fixture_reader', 'disposable-source-fixture-only')
        ->and(config('database.connections'))->toBe($destinations)
        ->and(importConfigurationCall('status'))->toBe([0, "Import source configurations: 1 current, 0 previous, 0 unavailable.\n"]);
});

it('rejects missing or wrong scope and destination mappings before looking up the configuration', function (): void {
    expect(importConfigurationSet()[0])->toBe(0);
    $path = tempnam(sys_get_temp_dir(), 'kitsune-offline-acf-');
    file_put_contents($path, '{"blocked":false,"groups":[]}');
    config(['app.key' => 'base64:']);
    DB::enableQueryLog();

    try {
        foreach ([
            ['--site' => 'foreign'],
            ['--site' => 'sibling'],
            ['--org' => 'foreign', '--site' => 'foreign'],
            ['--source' => 'unknown-source'],
            ['--type' => ['post=unavailable']],
            ['--type' => []],
            ['--wordpress-connection' => 'unapproved-override'],
        ] as $override) {
            DB::flushQueryLog();
            [$status, $output] = importConfigurationPreview($path, $override);
            expect($status)->toBe(1)
                ->and($output)->not->toContain('application key', 'could not be opened')
                ->and(json_encode(DB::getQueryLog(), JSON_THROW_ON_ERROR))
                ->not->toContain('import_source_configurations', 'unapproved-override');
        }

        file_put_contents($path, '{"blocked":true,"groups":[]}');
        DB::flushQueryLog();
        [$status, $output] = importConfigurationPreview($path);
        expect($status)->toBe(1)->and($output)->toContain('Supply an unblocked reviewed ACF field report')
            ->and(json_encode(DB::getQueryLog(), JSON_THROW_ON_ERROR))->not->toContain('import_source_configurations');

        expect(app(Context::class)->siteId())->toBe($this->home->id)
            ->and(DB::table('import_source_configurations')->count())->toBe(1)
            ->and(DB::table('import_sources')->count())->toBe(1)
            ->and(Entry::count())->toBe(0);
    } finally {
        unlink($path);
    }
});

it('requires one exact operator authority and rejects a signed-in request before accessing the store', function (): void {
    $context = app(Context::class);
    $expired = ImportSourceOperator::run($context, 'preview', 'reviewed-blog', fn (ImportSourceOperator $authority) => $authority);
    expect(fn () => $expired->consume($context, 'preview', 'reviewed-blog'))->toThrow(ImportSourceRefused::class);
    ImportSourceOperator::run($context, 'preview', 'reviewed-blog', function (ImportSourceOperator $authority) use ($context): void {
        $authority->consume($context, 'preview', 'reviewed-blog');
        expect(fn () => $authority->consume($context, 'preview', 'reviewed-blog'))->toThrow(ImportSourceRefused::class);
    });
    $person = new GenericUser(['id' => 72]);
    auth()->guard()->setUser($person);
    DB::enableQueryLog();

    expect(importConfigurationSet()[0])->toBe(1)
        ->and(json_encode(DB::getQueryLog(), JSON_THROW_ON_ERROR))->not->toContain('import_source_configurations');
});

it('rejects an altered profile before decryption and never falls back to a named connection', function (): void {
    expect(importConfigurationSet()[0])->toBe(0);
    config(['app.key' => 'base64:', 'kitsune.imports.offline_wordpress.offline-copy.port' => 2]);
    $path = tempnam(sys_get_temp_dir(), 'kitsune-offline-acf-');
    file_put_contents($path, '{"blocked":false,"groups":[]}');

    try {
        [$status, $output] = importConfigurationPreview($path);
        expect($status)->toBe(1)->and($output)->toContain('no longer matches its admitted')
            ->not->toContain('application key', 'could not be opened')
            ->and(Entry::count())->toBe(0);
    } finally {
        unlink($path);
    }
});

it('refuses ambiguous localhost profiles and malformed Laravel application keys without saving', function (): void {
    config(['kitsune.imports.offline_wordpress.offline-copy.host' => 'localhost']);
    [$status, $output] = importConfigurationSet();
    expect($status)->toBe(1)->and($output)->toContain('Choose a host-admitted offline WordPress profile');

    config(['kitsune.imports.offline_wordpress.offline-copy.host' => '127.0.0.1', 'app.key' => 'short-key-canary']);
    [$status, $output] = importConfigurationSet();
    expect($status)->toBe(1)->and($output)->toContain('could not supply an import source key')
        ->not->toContain('short-key-canary')
        ->and(DB::table('import_source_configurations')->count())->toBe(0)
        ->and(ImportSource::count())->toBe(0);
});

it('binds independently configured siblings and Orgs and reseals under the current key without changing source identity', function (): void {
    expect(importConfigurationSet()[0])->toBe(0)
        ->and(importConfigurationSet(['--site' => 'sibling'])[0])->toBe(0)
        ->and(importConfigurationSet(['--org' => 'foreign', '--site' => 'foreign'])[0])->toBe(0);
    $configs = DB::table('import_source_configurations');
    $home = (clone $configs)->where('site_id', $this->home->id);
    $sibling = (clone $configs)->where('site_id', $this->sibling->id);
    $foreign = (clone $configs)->where('site_id', $this->foreign->id);
    $original = $home->sole();
    expect($configs->count())->toBe(3)->and($sibling->value('ciphertext'))->not->toBe($original->ciphertext);
    $prior = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32)), 'app.previous_keys' => [$prior, 'unusable-prior-key']]);
    expect(importConfigurationCall('status')[1])->toContain('0 current, 3 previous, 0 unavailable');

    $foreignBefore = $foreign->sole();
    $siblingBefore = $sibling->sole();
    foreach ([[$sibling, $siblingBefore, ['--site' => 'sibling']], [$foreign, $foreignBefore, ['--org' => 'foreign', '--site' => 'foreign']]] as [$row, $before, $scope]) {
        $row->update(['ciphertext' => $original->ciphertext]);
        $modified = $row->sole();
        [$code, $printed] = importConfigurationCall('reencrypt', importConfigurationScope($scope));
        expect($code)->toBe(1)->and($printed)->toContain('configuration is unreadable')
            ->and($row->sole())->toEqual($modified);
        $row->update(['ciphertext' => $before->ciphertext]);
    }

    expect(importConfigurationCall('reencrypt', importConfigurationScope())[0])->toBe(0);
    $rotated = $home->sole();
    expect($rotated->ciphertext)->not->toBe($original->ciphertext)
        ->and($rotated->key_id)->not->toBe($original->key_id)
        ->and($rotated->changed_at)->toBe($original->changed_at)
        ->and($rotated->import_source_id)->toBe($original->import_source_id)
        ->and($rotated->identity_hash)->toBe($original->identity_hash)
        ->and(importConfigurationCall('reencrypt', importConfigurationScope())[0])->toBe(0)
        ->and($home->sole())->toEqual($rotated);

    config(['app.previous_keys' => []]);
    expect(importConfigurationCall('status')[0])->toBe(1)
        ->and(importConfigurationCall('status')[1])->toContain('1 current, 0 previous, 2 unavailable')
        ->and(importConfigurationCall('reencrypt', importConfigurationScope(['--site' => 'sibling']))[0])->toBe(1)
        ->and(importConfigurationSet(['--site' => 'sibling'])[0])->toBe(0);
});

it('removes a confirmation-bound configuration while preserving its journal identity', function (): void {
    expect(importConfigurationSet()[0])->toBe(0);
    $sourceId = ImportSource::query()->sole()->id;
    $scope = importConfigurationScope();
    expect(importConfigurationCall('remove', $scope)[0])->toBe(1)
        ->and(importConfigurationCall('remove', $scope + ['--force' => true])[0])->toBe(0)
        ->and(DB::table('import_source_configurations')->value('ciphertext'))->toBeNull()
        ->and(ImportSource::query()->sole()->id)->toBe($sourceId)
        ->and(importConfigurationSet(input: ['prefix' => 'other_'])[0])->toBe(1)
        ->and(importConfigurationSet()[0])->toBe(0)
        ->and(ImportSource::query()->sole()->id)->toBe($sourceId);
});

it('rolls back a sealed replacement when its audit fails and gives no raw error', function (): void {
    expect(importConfigurationSet()[0])->toBe(0);
    $before = DB::table('import_source_configurations')->sole();
    $events = AuditLog::getEventDispatcher();
    $event = 'eloquent.creating: '.AuditLog::class;
    $registered = $events->getRawListeners()[$event] ?? [];
    AuditLog::creating(static function (): void {
        throw new DomainException('synthetic-private-observer-detail');
    });

    try {
        [$code, $output] = importConfigurationSet(input: ['password' => 'replacement-fixture-only']);
        expect($code)->toBe(1)->and($output)->toContain('operation could not complete')
            ->not->toContain('synthetic-private-observer-detail', 'replacement-fixture-only')
            ->and(DB::table('import_source_configurations')->sole())->toEqual($before);
    } finally {
        $events->forget($event);
        foreach ($registered as $listener) {
            $events->listen($event, $listener);
        }
    }
});

it('enforces configuration ownership in the database independently of command admission', function (): void {
    expect(importConfigurationSet()[0])->toBe(0);
    $row = (array) DB::table('import_source_configurations')->sole();
    $row['site_id'] = $this->sibling->id;
    expect(fn () => DB::transaction(fn () => DB::table('import_source_configurations')->insert($row)))
        ->toThrow(QueryException::class);
});

it('keeps private connection failures out of command output', function (): void {
    if (! class_exists(Mysql::class)) {
        $this->markTestSkipped('Requires the optional PDO MySQL driver.');
    }
    $confined = stream_socket_server('tcp://127.0.0.1:0');
    expect($confined)->toBeResource();
    $address = stream_socket_get_name($confined, false);
    fclose($confined);
    $port = (int) substr(strrchr($address, ':'), 1);
    config(['kitsune.imports.offline_wordpress.offline-copy.port' => $port]);
    expect(importConfigurationSet()[0])->toBe(0);
    $path = tempnam(sys_get_temp_dir(), 'kitsune-offline-acf-');
    $exclusions = tempnam(sys_get_temp_dir(), 'kitsune-offline-exclusions-');
    file_put_contents($path, '{"blocked":false,"groups":[]}');

    try {
        $inventory = [
            'format' => 1, 'source_key' => 'reviewed-blog', 'source_blog' => 'https://fixture.example.test/blog',
            'table_prefix' => 'wp_', 'rows' => [[
                'source_id' => '42', 'post_type' => 'revision', 'post_status' => 'inherit', 'content_sha256' => hash('sha256', 'Reviewed revision'),
            ]],
        ];
        foreach ([
            ['source_key' => 'other-source'], ['source_blog' => 'https://fixture.example.test/elsewhere'],
            ['table_prefix' => 'other_'],
        ] as $mismatch) {
            file_put_contents($exclusions, json_encode(array_replace($inventory, $mismatch), JSON_THROW_ON_ERROR));
            [$status, $output] = importConfigurationPreview($path, ['--wordpress-exclusions' => $exclusions]);
            expect($status)->toBe(1)->and($output)->toContain('The WordPress row exclusions must identify the selected source', 'and table prefix.');
        }
        file_put_contents($exclusions, json_encode($inventory, JSON_THROW_ON_ERROR));
        [$status, $output] = importConfigurationPreview($path, ['--wordpress-exclusions' => $exclusions]);
        expect($status)->toBe(1)->and($output)->toContain('The admitted offline WordPress database could not be opened.')
            ->not->toContain('127.0.0.1', 'SQLSTATE', 'kitsune_source_fixture', 'source_fixture_reader', 'disposable-source-fixture-only');
    } finally {
        unlink($path);
        unlink($exclusions);
    }
});

it('qualifies stored preview and source-free replay with an explicitly supplied offline fixture', function (): void {
    $port = getenv('KITSUNE_TEST_OFFLINE_WORDPRESS_PORT');
    if ($port === false) {
        $this->markTestSkipped('Requires an owned local MySQL or MariaDB WordPress source fixture.');
    }
    config(['kitsune.imports.offline_wordpress.offline-copy.port' => (int) $port]);
    $destination = DB::connection();
    if (in_array($destination->getDriverName(), ['mysql', 'mariadb'], true) && (int) $destination->getConfig('port') === (int) $port) {
        config(['kitsune.imports.offline_wordpress.separate-schema-name' => [
            'host' => '127.0.0.1', 'port' => (int) $port, 'database' => $destination->getDatabaseName(),
        ]]);
        expect(fn () => OfflineWordPressSource::admitted('separate-schema-name'))->toThrow(ImportSourceRefused::class);
        config(['kitsune.imports.offline_wordpress.separate-schema-name.port' => 65535]);
        expect(OfflineWordPressSource::admitted('separate-schema-name')->profile)->toBe('separate-schema-name');
    }
    $configs = DB::table('import_source_configurations');
    $path = tempnam(sys_get_temp_dir(), 'kitsune-offline-acf-');
    file_put_contents($path, '{"blocked":false,"groups":[]}');
    try {
        config(['database.connections.offline-legacy-fixture' => [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => (int) $port, 'database' => 'kitsune_source_fixture',
            'username' => 'source_fixture_reader', 'password' => 'disposable-source-fixture-only', 'charset' => 'utf8mb4',
        ]]);
        try {
            [$legacyStatus, $legacyBytes] = importConfigurationPreview($path, [
                '--stored-wordpress-source' => false, '--wordpress-connection' => 'offline-legacy-fixture',
                '--wordpress-prefix' => 'wp_', '--wordpress-blog' => 'https://fixture.example.test/blog',
            ]);
            expect($legacyStatus)->toBe(0)->and(ImportSource::count())->toBe(0);
        } finally {
            DB::purge('offline-legacy-fixture');
        }

        expect(importConfigurationSet()[0])->toBe(0);
        $before = $configs->sole();
        $unmodified = config('database.connections');
        $auditBefore = AuditLog::count();
        [$status, $bytes] = importConfigurationPreview($path);
        expect($status)->toBe(0)
            ->and($bytes)->toBe($legacyBytes)
            ->not->toContain('source_fixture_reader', 'disposable-source-fixture-only', 'kitsune_source_fixture')
            ->and(Entry::count())->toBe(0)
            ->and(ImportSource::count())->toBe(1)
            ->and(AuditLog::count())->toBe($auditBefore)
            ->and($configs->sole())->toEqual($before)
            ->and(config('database.connections'))->toBe($unmodified);
        $report = ImportPlan::restore($bytes);
        expect($report->records[0]['source_id'])->toBe('17');

        expect(importConfigurationCall('remove', importConfigurationScope() + ['--force' => true])[0])->toBe(0);
        config(['app.key' => 'base64:', 'kitsune.imports.offline_wordpress' => []]);
        file_put_contents($path, $bytes);
        $apply = importConfigurationScope() + ['path' => $path, '--approval' => $report->digest()];
        expect(importConfigurationCall('apply', $apply + ['--stored-wordpress-source' => true], command: 'kitsune:import-drafts')[0])
            ->toBe(1)->and(Entry::count())->toBe(0);
        expect(importConfigurationCall('apply', $apply, command: 'kitsune:import-drafts')[0])->toBe(0);
        $draft = Entry::query()->sole();
        expect(importConfigurationCall('status', $apply, command: 'kitsune:import-drafts')[0])->toBe(0)
            ->and(importConfigurationCall('apply', $apply, command: 'kitsune:import-drafts')[0])->toBe(0)
            ->and(Entry::query()->sole()->id)->toBe($draft->id)
            ->and($draft->status)->toBe('draft');
    } finally {
        unlink($path);
    }
});

it('requires exact destination spelling for stored source maintenance', function (string $option, string $alias): void {
    app(Context::class)->setSite($this->foreign);
    $scope = [$option => $alias];
    expect(importConfigurationSet($scope)[0])->toBe(1)
        ->and(DB::table('import_source_configurations')->count())->toBe(0)
        ->and(importConfigurationSet()[0])->toBe(0);
    $before = DB::table('import_source_configurations')->sole();
    expect(importConfigurationCall('reencrypt', importConfigurationScope($scope))[0])->toBe(1)
        ->and(importConfigurationCall('remove', importConfigurationScope($scope) + ['--force' => true])[0])->toBe(1)
        ->and(DB::table('import_source_configurations')->sole())->toEqual($before)
        ->and(app(Context::class)->site())->toBe($this->foreign);
})->with([['--org', 'HOME'], ['--site', 'HOME'], ['--org', 'homé'], ['--site', 'homé']]);
