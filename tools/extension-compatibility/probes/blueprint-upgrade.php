<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint as Table;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Kitsune\Core\Blueprints\BlueprintDefinition;
use Kitsune\Core\Blueprints\BlueprintRegistrar;
use Kitsune\Core\Blueprints\Declarations\EntryTypeDeclaration;
use Kitsune\Core\Blueprints\Declarations\FieldDeclaration;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Field;
use Kitsune\Core\Models\Org;
use Symfony\Component\Process\Process;

$autoload = realpath($argv[1] ?? '');
if ($autoload === false || ! is_file($autoload)) {
    fwrite(STDERR, "Expected the candidate runtime autoloader.\n");
    exit(1);
}
require $autoload;
putenv('COMPOSER_VENDOR_DIR='.dirname($autoload));

final readonly class UpgradeProbeBlueprint implements BlueprintDefinition
{
    public function __construct(private string $release) {}

    public function handle(): string
    {
        return 'studio-release';
    }

    public function version(): string
    {
        return $this->release;
    }

    public function entryTypes(): array
    {
        $fields = [
            new FieldDeclaration('summary', 'text', 'Summary', 'none', settings: [
                'maxLength' => $this->release === '1.2.0' ? 20 : 30,
            ]),
        ];
        if ($this->release !== '1.0.0') {
            $fields[] = new FieldDeclaration('notes', 'text', 'Notes', 'none');
        }

        return [new EntryTypeDeclaration('studio_note', 'Note', 'Notes', $fields)];
    }

    public function roles(): array
    {
        return [];
    }
}

final class UpgradeProbeProvider extends ServiceProvider
{
    public function boot(BlueprintRegistrar $registrar, BlueprintDefinition $fixture): void
    {
        $registrar->register(definition: $fixture);
    }
}

try {
    if (($argv[2] ?? null) === '--fixture') {
        $fixture = realpath($argv[3] ?? '');
        $release = $argv[4] ?? '';
        if (count($argv) !== 5 || $fixture === false || dirname($fixture) !== realpath(sys_get_temp_dir())
            || ! preg_match('/\Akitsune-blueprint-upgrade-[0-9a-f]{24}\z/', basename($fixture))
            || ! in_array($release, ['1.0.0', '1.1.0', '1.2.0'], true)) {
            throw new InvalidArgumentException('Expected the temporary upgrade fixture and its declared version.');
        }
        echo json_encode(applyUpgradeProbe($fixture, $release), JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }
    if (count($argv) !== 2) {
        throw new InvalidArgumentException('Pass only the candidate runtime autoloader.');
    }

    $root = sys_get_temp_dir().'/kitsune-blueprint-upgrade-'.bin2hex(random_bytes(12));
    if (! mkdir($root, 0700)) {
        throw new RuntimeException('Could not create the private upgrade fixture.');
    }
    $files = new Filesystem;
    try {
        foreach (['bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
            $files->ensureDirectoryExists($root.'/'.$directory);
        }
        $database = $root.'/fixture.sqlite';
        if (! touch($database)) {
            throw new RuntimeException('Could not create the fixture database.');
        }

        runUpgradeProbe($autoload, $root, '1.0.0', 0, 'summary');
        $initial = hash_file('sha256', $database);
        runUpgradeProbe($autoload, $root, '1.1.0', 0, 'notes');
        $applied = hash_file('sha256', $database);
        if ($initial === false || $applied === false || $applied === $initial) {
            throw new RuntimeException('The additive version did not change the database.');
        }
        runUpgradeProbe($autoload, $root, '1.1.0', 0);
        if ($applied !== hash_file('sha256', $database)) {
            throw new RuntimeException('Reapplying the same blueprint version changed the database.');
        }
        runUpgradeProbe($autoload, $root, '1.2.0', 1, 'summary');
        if ($applied !== hash_file('sha256', $database)) {
            throw new RuntimeException('The refused version changed the database.');
        }
    } finally {
        $files->deleteDirectory($root);
    }
    echo "compatible\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}

function runUpgradeProbe(string $autoload, string $root, string $release, int $status, ?string $field = null): void
{
    $process = new Process([PHP_BINARY, __FILE__, $autoload, '--fixture', $root, $release], timeout: 90);
    $process->mustRun();
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    if (($result['exit'] ?? null) !== $status || ! is_string($result['output'] ?? null)
        || ($field !== null && ! str_contains($result['output'], $field))) {
        throw new RuntimeException('Unexpected blueprint apply result for '.$release.'.');
    }

    $expectedFields = ['summary' => ['type' => 'text', 'maxLength' => 30]];
    if ($release !== '1.0.0') {
        $expectedFields = ['notes' => ['type' => 'text', 'maxLength' => null]] + $expectedFields;
    }
    if (($result['fields'] ?? null) !== $expectedFields) {
        throw new RuntimeException('Unexpected persisted blueprint fields after '.$release.'.');
    }
}

/** @return array{exit: int, output: string, fields: array<string, array{type: string, maxLength: int|null}>} */
function applyUpgradeProbe(string $root, string $release): array
{
    $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
    putenv('APP_ENV=production');
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        $key = 'APP_'.$cache.'_CACHE';
        $_ENV[$key] = $_SERVER[$key] = $root.'/bootstrap/cache/'.strtolower($cache).'.php';
        putenv($key.'='.$_ENV[$key]);
    }
    $app = Application::configure(basePath: $root)->withProviders([UpgradeProbeProvider::class])
        ->withMiddleware()->withExceptions()->create();
    $app->useStoragePath($root.'/storage');
    $app->instance(BlueprintDefinition::class, new UpgradeProbeBlueprint($release));
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($root): void {
        $app['config']->set([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite', 'database' => $root.'/fixture.sqlite', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $root.'/storage/framework/views',
        ]);
    });
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    if (! $app->environment('production')) {
        throw new RuntimeException('Expected a disposable production host.');
    }

    if ($release === '1.0.0') {
        Schema::create('users', static function (Table $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
        });
        if ($kernel->call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException($kernel->output());
        }
    }

    $exit = $kernel->call('kitsune:blueprint', [
        'action' => 'apply', 'handle' => 'studio-release', '--org' => 'studio', '--site' => 'authoring',
    ]);

    $org = Org::query()->where('slug', 'studio')->sole();
    $type = EntryType::query()->where('org_id', $org->id)->where('handle', 'studio_note')->sole();
    $fields = $type->fields()->with('fieldStorage')->get()->mapWithKeys(static function (Field $field): array {
        $storage = $field->fieldStorage;

        return [$storage->handle => ['type' => $storage->type, 'maxLength' => $storage->settings['maxLength'] ?? null]];
    })->sortKeys()->all();

    return ['exit' => $exit, 'output' => $kernel->output(), 'fields' => $fields];
}
