<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Process\Process;

const LIFECYCLE_PROBE_PACKAGE = 'studio/lesson-outline';

$exitCode = 0;
try {
    if (($argv[1] ?? null) === '--host') {
        $root = $argv[3] ?? '';
        requireLifecycleProbeCondition(str_starts_with(basename($root), 'kitsune-module-probe-')
            && is_file($root.'/module-probe.sqlite'), 'Expected the disposable host database.');
        $autoload = requireLifecycleProbeAutoload($argv[2] ?? '');
        // Give ModuleKernel the same argv that an operator's fresh Artisan process receives.
        $argv = $_SERVER['argv'] = [$argv[0], ...array_slice($argv, 4)];
        exit(runLifecycleProbeHost($autoload, $root, $argv));
    }

    $autoload = requireLifecycleProbeAutoload($argv[1] ?? '');
    if (($argv[2] ?? null) === '--verify-package') {
        assertLifecycleProbePackage();
        exit(0);
    }

    $root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/kitsune-module-probe-'.bin2hex(random_bytes(12));
    $files = new Filesystem;
    $files->makeDirectory($root, 0700);
    if (InstalledVersions::isInstalled(LIFECYCLE_PROBE_PACKAGE)) {
        assertLifecycleProbePackage();
    } else {
        $autoload = prepareLifecycleProbePackage($autoload, $root, $files);
    }
    foreach (['app', 'bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        $files->ensureDirectoryExists($root.'/'.$directory);
    }
    $files->put($root.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR));
    $files->put($root.'/module-probe.sqlite', '');
    exerciseLifecycleProbe($autoload, $root);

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

function requireLifecycleProbeAutoload(string $path): string
{
    $autoload = realpath($path);
    requireLifecycleProbeCondition($autoload !== false && is_file($autoload), 'Expected the trusted candidate vendor/autoload.php file.');
    require $autoload;

    return $autoload;
}

function assertLifecycleProbePackage(): void
{
    $package = LIFECYCLE_PROBE_PACKAGE;
    requireLifecycleProbeCondition(InstalledVersions::isInstalled($package) && InstalledVersions::getPrettyVersion($package) === '1.0.0',
        'Install the retained studio/lesson-outline 1.0.0 fixture through Composer in the candidate.');
    $installation = InstalledVersions::getInstallPath($package);
    requireLifecycleProbeCondition($installation !== null, 'The installed fixture has no package path.');
    assertLifecycleProbeFixture($installation);
}

function prepareLifecycleProbePackage(string $autoload, string $root, Filesystem $files): string
{
    $vendor = dirname($autoload);
    $candidate = dirname($vendor);
    $application = $root.'/composer-candidate';
    $fixture = $root.'/lesson-outline';
    requireLifecycleProbeCondition(is_file($candidate.'/composer.json') && is_file($candidate.'/composer.lock'),
        'Expected a Composer-locked candidate for fixture installation.');
    requireLifecycleProbeCondition($files->copyDirectory(__DIR__.'/../fixtures/lesson-outline', $fixture),
        'Could not stage the retained lifecycle fixture.');
    assertLifecycleProbeFixture($fixture);

    $manifest = json_decode($files->get($candidate.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $originalLock = $files->get($candidate.'/composer.lock');
    $packages = json_decode($originalLock, true, flags: JSON_THROW_ON_ERROR)['packages'];
    requireLifecycleProbeCondition($files->copyDirectory($vendor, $application.'/vendor'),
        'Could not stage the candidate vendor directory.');

    // Only the fixture may resolve from a repository. Composer retains the other
    // packages from the lock and can use their already installed vendor copies.
    $manifest['repositories'] = [
        ['type' => 'path', 'url' => '../lesson-outline', 'options' => ['symlink' => false]],
        ['packagist.org' => false],
    ];
    $manifest['require'][LIFECYCLE_PROBE_PACKAGE] = '1.0.0';
    $manifest['config']['vendor-dir'] = 'vendor';
    $manifest['config']['bin-dir'] = 'vendor/bin';
    $files->put($application.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $files->put($application.'/composer.lock', $originalLock);

    $install = new Process([
        'composer', '--no-plugins', 'update', LIFECYCLE_PROBE_PACKAGE,
        '--minimal-changes', '--no-dev', '--no-scripts', '--no-audit', '--no-interaction', '--prefer-dist',
    ], $application, [
        'COMPOSER' => false,
        'COMPOSER_AUTH' => false,
        'COMPOSER_VENDOR_DIR' => false,
        'COMPOSER_CACHE_DIR' => $root.'/composer-cache',
        'COMPOSER_HOME' => $root.'/composer-home',
        'COMPOSER_DISABLE_NETWORK' => '1',
        'COMPOSER_ALLOW_SUPERUSER' => '1',
        'COMPOSER_IGNORE_PLATFORM_REQ' => false,
        'COMPOSER_IGNORE_PLATFORM_REQS' => false,
    ], timeout: 20);
    $install->mustRun();

    $staged = json_decode($files->get($application.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR)['packages'];
    assertLifecycleProbePackagesUnchanged('lock', $packages, $staged);
    $installed = json_decode($files->get($vendor.'/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR)['packages'];
    $stagedInstalled = json_decode($files->get($application.'/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR)['packages'];
    assertLifecycleProbePackagesUnchanged('installed records', $installed, $stagedInstalled);
    requireLifecycleProbeCondition(lifecycleProbeVendorDigests($vendor) === lifecycleProbeVendorDigests($application.'/vendor'),
        'Installing the retained fixture changed candidate vendor files.');

    // A fresh PHP process reads the staged Composer metadata and verifies the installed bytes.
    $prepared = $application.'/vendor/autoload.php';
    (new Process([PHP_BINARY, __FILE__, $prepared, '--verify-package'], timeout: 5))->mustRun();

    return $prepared;
}

/**
 * @param  list<array<string, mixed>>  $original
 * @param  list<array<string, mixed>>  $staged
 */
function assertLifecycleProbePackagesUnchanged(string $source, array $original, array $staged): void
{
    $existing = array_values(array_filter($staged, static fn (array $package): bool => $package['name'] !== LIFECYCLE_PROBE_PACKAGE));
    // Composer versions before 2.11 discard this registry display timestamp.
    $withoutPublishedTime = static function (array $package): array {
        unset($package['published-time']);

        return $package;
    };
    requireLifecycleProbeCondition(array_map($withoutPublishedTime, $existing) === array_map($withoutPublishedTime, $original)
        && count($staged) === count($original) + 1,
        'Installing the retained fixture changed candidate dependency '.$source.'.');
}

/** @return array<string, string> */
function lifecycleProbeVendorDigests(string $vendor): array
{
    $digests = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($vendor, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen($vendor) + 1);
        if ($path === 'autoload.php' || str_starts_with($path, 'composer/') || str_starts_with($path, LIFECYCLE_PROBE_PACKAGE.'/')) {
            continue;
        }
        $digest = $file->isFile() && ! $file->isLink() ? hash_file('sha256', $file->getPathname()) : false;
        requireLifecycleProbeCondition($digest !== false, 'Expected a regular candidate vendor file at '.$path.'.');
        $digests[$path] = $digest;
    }
    ksort($digests);

    return $digests;
}

function assertLifecycleProbeFixture(string $installation): void
{
    // Bind the retained probe to the bytes of the independently installed consumer.
    $digests = [
        'composer.json' => '567b89cdef636e76bf4fbf1068e25f9d730bc16b854ce6ca1d03a32ed1b6523e',
        'src/OutlineServiceProvider.php' => 'fa6980f1c9be2b9a9d402596adf30f92251c4a61cf47a83f67579fa86a36f3c3',
        'database/migrations/2026_12_01_220000_create_outline_markers.php' => '3642ec73c395dd3c5e83135c2ebee4de0d4e20f0e8da17ad9deab7748ec25492',
    ];
    $files = (new Filesystem)->allFiles($installation, hidden: true);
    requireLifecycleProbeCondition(count($files) === count($digests), 'The installed fixture has a different file set.');
    foreach ($files as $file) {
        $name = $file->getRelativePathname();
        requireLifecycleProbeCondition(isset($digests[$name]) && hash_file('sha256', $file->getPathname()) === $digests[$name],
            'The installed fixture differs from the retained source at '.$name.'.');
    }
}

function exerciseLifecycleProbe(string $autoload, string $root): void
{
    $run = static function (array $arguments, bool $success = true) use ($autoload, $root): string {
        $process = new Process([PHP_BINARY, __FILE__, '--host', $autoload, $root, ...$arguments], timeout: 15);
        $process->run();
        $output = trim($process->getOutput());
        $errors = trim($process->getErrorOutput());
        requireLifecycleProbeCondition($process->isSuccessful() === $success && $errors === '',
            'Unexpected result for '.implode(' ', $arguments).'. '.$output.' '.$errors);

        return $output;
    };

    $expectState = static function (string $phase, bool $schema, bool $active, array $markers, string $action = 'probe:state') use ($run): void {
        $output = $run([$action]);
        $actual = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        requireLifecycleProbeCondition($actual === ['schema' => $schema, 'registered' => $active, 'booted' => $active, 'markers' => $markers],
            'Unexpected module state after '.$phase.'. '.$output);
    };

    $operate = static fn (string $action, bool $success = true): string => $run(['kitsune:module', $action, LIFECYCLE_PROBE_PACKAGE], $success);
    $run(['migrate', '--force']);
    $expectState('core migration', false, false, []);

    $operate('install');
    $expectState('install', true, false, ['ready']);
    $operate('enable');
    $expectState('enable', true, true, ['ready']);
    $operate('uninstall', false);
    $expectState('enabled uninstall refusal', true, true, ['ready']);
    $operate('disable');
    $expectState('disable', true, false, ['ready']);

    $operate('enable');
    $expectState('re-enable and add data', true, true, ['ready', 'retained'], action: 'probe:retain');
    $operate('disable');
    $expectState('disable with data', true, false, ['ready', 'retained']);
    requireLifecycleProbeCondition(str_contains($operate('uninstall', false), 'Remove the retained synthetic outline before uninstalling.'),
        'Uninstall did not report the module hook refusal.');
    $expectState('module hook uninstall refusal', true, false, ['ready', 'retained']);

    $expectState('clear retained data', true, false, ['ready'], action: 'probe:clear');
    $operate('uninstall');
    $expectState('uninstall', false, false, []);
}

function runLifecycleProbeHost(string $autoload, string $root, array $arguments): int
{
    setLifecycleProbeEnvironment('COMPOSER_VENDOR_DIR', dirname($autoload));
    setLifecycleProbeEnvironment('KITSUNE_RELEASE_REQUIRE_MODULES', '0');
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        setLifecycleProbeEnvironment('APP_'.$cache.'_CACHE', $root.'/bootstrap/cache/'.strtolower($cache).'.php');
    }

    $app = Application::configure(basePath: $root)->withMiddleware()->withExceptions()->create();
    $app->useStoragePath($root.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($root): void {
        $app['config']->set([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite', 'database' => $root.'/module-probe.sqlite', 'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $root.'/storage/framework/views',
        ]);
    });

    $action = $arguments[1];
    if (! in_array($action, ['probe:state', 'probe:retain', 'probe:clear'], true)) {
        return $app->handleCommand(new ArgvInput($arguments));
    }

    $app->make(Kernel::class)->bootstrap();
    if ($action === 'probe:retain') {
        DB::table('outline_markers')->insert(['name' => 'retained']);
    }
    if ($action === 'probe:clear') {
        DB::table('outline_markers')->where('name', 'retained')->delete();
    }
    $schema = Schema::hasTable('outline_markers');
    echo json_encode([
        'schema' => $schema,
        'registered' => $app->bound('outline.registered'),
        'booted' => $app->bound('outline.booted') && $app->make('outline.booted') === true,
        'markers' => $schema ? DB::table('outline_markers')->orderBy('name')->pluck('name')->all() : [],
    ], JSON_THROW_ON_ERROR).PHP_EOL;

    return 0;
}

function setLifecycleProbeEnvironment(string $key, string $value): void
{
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}

function requireLifecycleProbeCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
