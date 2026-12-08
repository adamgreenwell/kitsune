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
    assertLifecycleProbePackage();
    $root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/kitsune-module-probe-'.bin2hex(random_bytes(12));
    $files = new Filesystem;
    $files->makeDirectory($root, 0700);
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
        requireLifecycleProbeCondition($process->getExitCode() === ($success ? 0 : 1) && $errors === '',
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
    $enabledRefusal = $operate('uninstall', false);
    requireLifecycleProbeCondition(str_contains($enabledRefusal, 'is enabled.')
        && str_contains($enabledRefusal, 'kitsune:module disable '.LIFECYCLE_PROBE_PACKAGE),
        'Uninstall did not report that the enabled module needs to be disabled.');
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
    setLifecycleProbeEnvironment('APP_ENV', 'production');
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
    requireLifecycleProbeCondition($app->environment('production'), 'Expected a disposable production host.');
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
