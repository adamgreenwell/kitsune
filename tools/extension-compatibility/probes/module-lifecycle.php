<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Modules\ModuleDiscovery;
use Kitsune\Core\Modules\ModuleManifest;
use Kitsune\Core\Modules\ModuleServiceProvider;
use Kitsune\Core\Tenancy\Context;
use Studio\LessonOutline\OutlineSection;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

const LIFECYCLE_PROBE_PACKAGE = 'studio/lesson-outline';
const LIFECYCLE_FIXTURE_HOST = 'kitsune/module-probe-fixture-host';
const LIFECYCLE_FIXTURE_DIGESTS = [
    'composer.json' => 'd7d19e12bcf4dba2a20dc9d39f063aa1518ac651799a475e2fea91eb03d5584e',
    'database/migrations/2026_12_01_220000_create_outline_markers.php' => '896a952bf7b0e5b04a940e2d5e022f898ab888905342a18b26a83668bdfa7d00',
    'src/OutlineSection.php' => 'eb37a32a21d55a41f2b7d6eb4c5e978bfbc2013b1473cd762cf421939047ef28',
    'src/OutlineServiceProvider.php' => 'fa6980f1c9be2b9a9d402596adf30f92251c4a61cf47a83f67579fa86a36f3c3',
];

$exitCode = 0;
try {
    if (($argv[1] ?? null) === '--host') {
        $root = $argv[3] ?? '';
        requireLifecycleProbeCondition(realpath($root) === $root && str_starts_with(basename($root), 'kitsune-module-probe-')
            && is_file($root.'/module-probe.sqlite'), 'Expected the disposable host database.');
        $autoload = requireLifecycleProbeAutoload($argv[2] ?? '');
        $fixture = $argv[4] ?? '';
        if ($fixture !== '') {
            requireLifecycleProbeCondition($fixture === $root.'/overlay/vendor/autoload.php', 'Expected the disposable fixture loader.');
            loadLifecycleProbeFixture($autoload, $fixture);
        }
        // Give ModuleKernel the same argv that an operator's fresh Artisan process receives.
        $argv = $_SERVER['argv'] = [$argv[0], ...array_slice($argv, 5)];
        exit(runLifecycleProbeHost($autoload, $root, $argv));
    }

    $autoload = requireLifecycleProbeAutoload($argv[1] ?? '');
    $root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/kitsune-module-probe-'.bin2hex(random_bytes(12));
    $files = new Filesystem;
    $files->makeDirectory($root, 0700);
    foreach (['app', 'bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        $files->ensureDirectoryExists($root.'/'.$directory);
    }
    $files->put($root.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR));
    $files->put($root.'/module-probe.sqlite', '');

    $fixture = '';
    $fingerprint = null;
    if (($argv[2] ?? null) === '--stock-runtime' && ! InstalledVersions::isInstalled(LIFECYCLE_PROBE_PACKAGE)) {
        $fingerprint = lifecycleVendorFingerprint(dirname($autoload));
        $fixture = installLifecycleProbeFixture($files, $root, $argv[3] ?? __FILE__);
        loadLifecycleProbeFixture($autoload, $fixture);
    }
    assertLifecycleProbePackage();
    exerciseLifecycleProbe($autoload, $root, $fixture);
    if ($fingerprint !== null) {
        requireLifecycleProbeCondition($fingerprint === lifecycleVendorFingerprint(dirname($autoload)),
            'The verified runtime vendor files changed during the module rehearsal.');
    }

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

    readLifecycleProbeFixture(new Filesystem, $installation);
}

/** @return array<string, string> */
function readLifecycleProbeFixture(Filesystem $files, string $directory): array
{
    $contents = [];
    foreach ($files->allFiles($directory, hidden: true) as $file) {
        $name = $file->getRelativePathname();
        requireLifecycleProbeCondition(isset(LIFECYCLE_FIXTURE_DIGESTS[$name]) && ! $file->isLink(),
            'The module fixture has a different file set.');
        $bytes = $file->getContents();
        requireLifecycleProbeCondition(hash_equals(LIFECYCLE_FIXTURE_DIGESTS[$name], hash('sha256', $bytes)),
            'The module fixture differs from the retained source at '.$name.'.');
        $contents[$name] = $bytes;
    }
    requireLifecycleProbeCondition(count($contents) === count(LIFECYCLE_FIXTURE_DIGESTS), 'The module fixture has a different file set.');

    return $contents;
}

function installLifecycleProbeFixture(Filesystem $files, string $root, string $candidateProbe): string
{
    $source = dirname(__DIR__).'/fixtures/lesson-outline';
    $candidateSource = dirname($candidateProbe, 2).'/fixtures/lesson-outline';
    requireLifecycleProbeCondition(realpath($source) === $source && is_dir($source)
        && realpath($candidateSource) === $candidateSource && is_dir($candidateSource), 'The retained module fixture is missing.');
    if ($candidateSource !== $source) {
        readLifecycleProbeFixture($files, $candidateSource);
    }
    $fixtureSource = $root.'/fixture';
    foreach (readLifecycleProbeFixture($files, $source) as $name => $bytes) {
        $destination = $fixtureSource.'/'.$name;
        $files->ensureDirectoryExists(dirname($destination), 0700);
        requireLifecycleProbeCondition($files->put($destination, $bytes) === strlen($bytes), 'Could not copy the retained module fixture.');
    }

    $overlay = $root.'/overlay';
    $files->makeDirectory($overlay, 0700);
    $core = InstalledVersions::getPrettyVersion('kitsune/core');
    requireLifecycleProbeCondition(is_string($core) && $core !== '', 'The verified runtime must supply Kitsune Core.');
    $manifest = json_encode([
        'name' => LIFECYCLE_FIXTURE_HOST,
        'require' => [LIFECYCLE_PROBE_PACKAGE => '1.0.0'],
        'provide' => ['kitsune/core' => $core],
        'repositories' => [
            ['type' => 'path', 'url' => $fixtureSource, 'options' => ['symlink' => false]],
            ['packagist.org' => false],
        ],
    ], JSON_THROW_ON_ERROR);
    requireLifecycleProbeCondition($files->put($overlay.'/composer.json', $manifest) === strlen($manifest),
        'Could not write the disposable fixture manifest.');

    $env = [];
    foreach (array_keys(getenv()) as $key) {
        if ($key === 'COMPOSER' || str_starts_with($key, 'COMPOSER_')) {
            $env[$key] = false;
        }
    }
    $composer = (new ExecutableFinder)->find('composer');
    requireLifecycleProbeCondition(is_string($composer), 'The qualification host needs the Composer PHAR on its path.');
    $process = new Process([
        PHP_BINARY, $composer, '--no-plugins', 'update', '--no-dev', '--no-scripts', '--no-interaction', '--no-progress',
    ], $overlay, array_replace($env, [
        'COMPOSER_DISABLE_NETWORK' => '1',
        'COMPOSER_HOME' => $overlay.'/home',
        'COMPOSER_CACHE_DIR' => $overlay.'/cache',
        'COMPOSER_VENDOR_DIR' => $overlay.'/vendor',
    ]), timeout: 15);
    $process->mustRun();
    $lock = json_decode($files->get($overlay.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
    requireLifecycleProbeCondition(array_column($lock['packages'] ?? [], 'name') === [LIFECYCLE_PROBE_PACKAGE]
        && ($lock['packages'][0]['version'] ?? null) === '1.0.0'
        && ($lock['packages'][0]['dist']['type'] ?? null) === 'path'
        && ($lock['packages'][0]['dist']['url'] ?? null) === $fixtureSource
        && ($lock['packages-dev'] ?? null) === [], 'The disposable overlay must install only the retained fixture.');

    return $overlay.'/vendor/autoload.php';
}

function loadLifecycleProbeFixture(string $autoload, string $fixture): void
{
    $runtimeVendor = dirname($autoload);
    $fixtureVendor = dirname($fixture);
    requireLifecycleProbeCondition(! InstalledVersions::isInstalled(LIFECYCLE_PROBE_PACKAGE)
        && realpath($fixture) === $fixture && is_file($fixture)
        && ! file_exists($fixtureVendor.'/composer/autoload_files.php')
        && realpath((new ReflectionClass(ClassLoader::class))->getFileName()) === $runtimeVendor.'/composer/ClassLoader.php'
        && realpath((new ReflectionClass(InstalledVersions::class))->getFileName()) === $runtimeVendor.'/composer/InstalledVersions.php',
        'Expected the original runtime catalog and a fixture-only loader.');
    $metadata = static function (string $package): array {
        $path = InstalledVersions::getInstallPath($package);

        return [InstalledVersions::getPrettyVersion($package), InstalledVersions::getReference($package),
            $path === null ? null : realpath($path)];
    };
    $before = [];
    foreach (InstalledVersions::getInstalledPackages() as $package) {
        $before[$package] = $metadata($package);
    }

    $loader = require $fixture;
    requireLifecycleProbeCondition($loader instanceof ClassLoader, 'Expected a Composer fixture loader.');
    $prefixes = $loader->getPrefixesPsr4();
    $classMap = $loader->getClassMap();
    requireLifecycleProbeCondition(array_keys($prefixes) === ['Studio\\LessonOutline\\']
        && array_map('realpath', $prefixes['Studio\\LessonOutline\\']) === [$fixtureVendor.'/studio/lesson-outline/src']
        && $loader->getPrefixes() === [] && $loader->getFallbackDirs() === [] && $loader->getFallbackDirsPsr4() === []
        && array_keys($classMap) === [InstalledVersions::class]
        && realpath($classMap[InstalledVersions::class]) === $fixtureVendor.'/composer/InstalledVersions.php',
        'Expected the fixture loader to expose only the retained module namespace.');
    $loader->unregister();
    $loader->register(false);
    requireLifecycleProbeCondition(array_keys(ClassLoader::getRegisteredLoaders()) === [$runtimeVendor, $fixtureVendor],
        'The original runtime loader must run before the fixture.');
    foreach ($before as $package => $tuple) {
        requireLifecycleProbeCondition($metadata($package) === $tuple, 'The fixture changed runtime package metadata.');
    }
    $extras = array_values(array_diff(InstalledVersions::getInstalledPackages(), array_keys($before)));
    sort($extras);
    $fixturePath = InstalledVersions::getInstallPath(LIFECYCLE_PROBE_PACKAGE);
    requireLifecycleProbeCondition($extras === [LIFECYCLE_FIXTURE_HOST, LIFECYCLE_PROBE_PACKAGE]
        && is_string($fixturePath) && realpath($fixturePath) === $fixtureVendor.'/studio/lesson-outline',
        'The fixture loader changed the effective runtime package graph.');
    assertLifecycleProbePackage();

    $module = ModuleDiscovery::read(LIFECYCLE_PROBE_PACKAGE);
    requireLifecycleProbeCondition($module instanceof ModuleManifest
        && realpath((new ReflectionClass($module->provider))->getFileName()) === $fixtureVendor.'/studio/lesson-outline/src/OutlineServiceProvider.php'
        && str_starts_with((new ReflectionClass(ModuleServiceProvider::class))->getFileName(), $runtimeVendor.'/kitsune/core/'),
        'The module and its Core provider base must load from their respective packages.');
}

function lifecycleVendorFingerprint(string $vendor): string
{
    $digests = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($vendor, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        requireLifecycleProbeCondition($file->isFile() && ! $file->isLink(), 'Expected regular files in the verified runtime vendor tree.');
        $digest = hash_file('sha256', $file->getPathname());
        requireLifecycleProbeCondition($digest !== false, 'Could not fingerprint a verified runtime vendor file.');
        $digests[$file->getPathname()] = $digest;
    }
    ksort($digests);

    return hash('sha256', json_encode($digests, JSON_THROW_ON_ERROR));
}

function exerciseLifecycleProbe(string $autoload, string $root, string $fixture): void
{
    $run = static function (array $arguments, bool $success = true) use ($autoload, $root, $fixture): string {
        $process = new Process([PHP_BINARY, __FILE__, '--host', $autoload, $root, $fixture, ...$arguments], timeout: 15);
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
    $scope = json_decode($run(['probe:scope']), true, flags: JSON_THROW_ON_ERROR);
    requireLifecycleProbeCondition($scope === [
        'no_site' => [],
        'outlines' => ['outlines'],
        'recordings' => ['recordings'],
        'lessons' => ['lessons'],
    ], 'The installed module exposed sections outside the selected Site.');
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
    if (! in_array($action, ['probe:state', 'probe:retain', 'probe:clear', 'probe:scope'], true)) {
        return $app->handleCommand(new ArgvInput($arguments));
    }

    $app->make(Kernel::class)->bootstrap();
    if ($action === 'probe:scope') {
        requireLifecycleProbeCondition($app->bound('outline.booted') && $app->make('outline.booted') === true,
            'The outline provider must be admitted before the Site scope check.');
        echo json_encode(observeLifecycleProbeScope($app->make(Context::class)), JSON_THROW_ON_ERROR).PHP_EOL;

        return 0;
    }
    if ($action === 'probe:retain') {
        DB::table('outline_markers')->insert(['name' => 'retained']);
    }
    if ($action === 'probe:clear') {
        DB::table('outline_markers')->where('name', 'retained')->delete();
    }
    $schema = Schema::hasTable('outline_markers');
    requireLifecycleProbeCondition($schema === Schema::hasTable('outline_sections'), 'The module schema is incomplete.');
    echo json_encode([
        'schema' => $schema,
        'registered' => $app->bound('outline.registered'),
        'booted' => $app->bound('outline.booted') && $app->make('outline.booted') === true,
        'markers' => $schema ? DB::table('outline_markers')->orderBy('name')->pluck('name')->all() : [],
    ], JSON_THROW_ON_ERROR).PHP_EOL;

    return 0;
}

/** @return array<string, list<string>> */
function observeLifecycleProbeScope(Context $context): array
{
    $installation = InstalledVersions::getInstallPath(LIFECYCLE_PROBE_PACKAGE);
    requireLifecycleProbeCondition($installation !== null
        && realpath((new ReflectionClass(OutlineSection::class))->getFileName()) === realpath($installation.'/src/OutlineSection.php'),
        'The scoped outline model must load from the installed module.');

    $studio = Org::create(['slug' => 'studio', 'name' => 'Studio']);
    $library = Org::create(['slug' => 'library', 'name' => 'Library']);
    $sites = [];
    foreach (['outlines' => $studio, 'recordings' => $studio, 'lessons' => $library] as $handle => $org) {
        $context->setOrg($org);
        $site = Site::create(['name' => ucfirst($handle), 'slug' => $handle, 'handle' => $handle]);
        $context->setSite($site);
        $section = OutlineSection::query()->create(['name' => $handle]);
        requireLifecycleProbeCondition($section->site_id === $site->id && $section->org_id === $org->id,
            'The outline section did not receive the selected Site and Org keys.');
        $sites[$handle] = $site;
    }

    $context->forget();
    $visible = ['no_site' => OutlineSection::query()->pluck('name')->all()];
    foreach ($sites as $handle => $site) {
        $context->setSite($site);
        $visible[$handle] = OutlineSection::query()->pluck('name')->all();
    }

    return $visible;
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
