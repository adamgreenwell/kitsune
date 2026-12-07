<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Process\Process;

const EXEMPLAR_MANIFEST = 'tools/extension-compatibility/exemplar/consumer-manifest.json';
const EXEMPLAR_CONSUMER = 'tools/extension-compatibility/exemplar/consumers/site-address-batch.php';
const EXEMPLAR_FIXTURE = 'tools/extension-compatibility/exemplar/fixtures/site-address-batch.php';

if (($argv[1] ?? null) === '--execute') {
    try {
        exemplarExecute($argv);
        echo "compatible\n";
        exit(0);
    } catch (Throwable $error) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        fwrite(STDERR, 'Candidate consumer refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}

$exitCode = 0;
$root = dirname(__DIR__);
$temporary = sys_get_temp_dir().'/kitsune-extension-exemplar-'.bin2hex(random_bytes(12));

try {
    if ($argc !== 5) {
        throw new InvalidArgumentException('Usage: php bin/rehearse-site-address-exemplar.php BASELINE_TREE CANDIDATE_TREE CANDIDATE_AUTOLOAD CANDIDATE_CORE_SRC');
    }
    [, $baselineTree, $candidateTree, $autoloadPath, $coreSourcePath] = $argv;
    $autoload = realpath($autoloadPath);
    $coreSource = realpath($coreSourcePath);
    if ($autoload === false || ! is_file($autoload) || $coreSource === false || ! is_dir($coreSource)
        || basename($coreSource) !== 'src') {
        throw new InvalidArgumentException('Expected a trusted candidate autoloader and Core package src directory.');
    }
    if (! is_file($root.'/vendor/autoload.php')) {
        throw new RuntimeException('Install the trusted checker dependencies in this checkout first.');
    }
    require $root.'/vendor/autoload.php';
    foreach ([Filesystem::class, ParserFactory::class, NodeFinder::class,
        NodeTraverser::class, NameResolver::class, Process::class] as $checkerClass) {
        if (! class_exists($checkerClass)) {
            throw new RuntimeException('A trusted checker dependency is missing: '.$checkerClass.'.');
        }
    }

    $baselineTree = exemplarTree($root, $baselineTree);
    $candidateTree = exemplarTree($root, $candidateTree);
    $baselineManifest = exemplarManifest(exemplarTreeFile($root, $baselineTree, EXEMPLAR_MANIFEST));
    $candidateManifest = exemplarManifest(exemplarTreeFile($root, $candidateTree, EXEMPLAR_MANIFEST));
    $baselineConsumer = exemplarTreeFile($root, $baselineTree, EXEMPLAR_CONSUMER);
    $candidateConsumer = exemplarTreeFile($root, $candidateTree, EXEMPLAR_CONSUMER);
    if ($baselineManifest !== $candidateManifest || $baselineConsumer !== $candidateConsumer
        || hash('sha256', $baselineConsumer) !== $baselineManifest['consumer_sha256']) {
        throw new RuntimeException('The candidate changed the retained authored consumer or its manifest.');
    }

    $core = exemplarVerifyCorePackage($root, $candidateTree, dirname($coreSource));
    $fixture = exemplarTreeFile($root, $candidateTree, EXEMPLAR_FIXTURE);
    $fixtureBlob = exemplarBlobId($fixture);

    exemplarAuditConsumer($baselineConsumer, $baselineManifest);

    $files = new Filesystem;
    $files->makeDirectory($temporary, 0700);
    foreach (['host/bootstrap/cache', 'host/storage/framework/views', 'host/storage/logs'] as $directory) {
        $files->ensureDirectoryExists($temporary.'/'.$directory);
    }
    $consumerPath = $temporary.'/consumer.php';
    $fixturePath = $temporary.'/fixture.php';
    $manifestPath = $temporary.'/consumer-manifest.json';
    $blobsPath = $temporary.'/core-blobs.json';
    $files->put($consumerPath, $baselineConsumer);
    $files->put($fixturePath, $fixture);
    $files->put($manifestPath, json_encode($baselineManifest, JSON_THROW_ON_ERROR));
    $files->put($blobsPath, json_encode($core['blobs'], JSON_THROW_ON_ERROR));

    $check = new Process([PHP_BINARY, __FILE__, '--execute', $autoload, $coreSource,
        $temporary.'/host', $consumerPath, $fixturePath, $manifestPath, $blobsPath], timeout: 30);
    $check->run();
    if (! $check->isSuccessful() || $check->getOutput() !== "compatible\n" || $check->getErrorOutput() !== '') {
        throw new RuntimeException('The retained consumer failed against the candidate runtime. '.trim($check->getErrorOutput()));
    }

    echo json_encode([
        'result' => 'compatible',
        'baseline_tree' => $baselineTree,
        'candidate_tree' => $candidateTree,
        'consumer_sha256' => $baselineManifest['consumer_sha256'],
        'fixture_blob' => $fixtureBlob,
        'runtime_core_tree' => $core['tree'],
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    fwrite(STDERR, 'Site address exemplar refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($temporary);
    }
}

exit($exitCode);

/** @param list<string> $arguments */
function exemplarExecute(array $arguments): void
{
    if (count($arguments) !== 9) {
        throw new InvalidArgumentException('The candidate execution inputs are incomplete.');
    }
    [, , $autoload, $coreSource, $hostRoot, $consumerPath, $fixturePath, $manifestPath, $blobsPath] = $arguments;
    $loader = require $autoload;
    if (! $loader instanceof ClassLoader || class_exists(Site::class, false)) {
        throw new RuntimeException('The candidate autoloader did not start with an unloaded Core Site.');
    }
    $manifest = exemplarManifest((string) file_get_contents($manifestPath));
    $blobs = json_decode((string) file_get_contents($blobsPath), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($blobs)) {
        throw new RuntimeException('The selected Core blob list is malformed.');
    }
    exemplarSelectCoreLoader($loader, $autoload, $coreSource);
    foreach ([Site::class, ResolveSiteFromRequest::class] as $entrypoint) {
        if (! class_exists($entrypoint)) {
            throw new RuntimeException('The selected candidate runtime lacks '.$entrypoint.'.');
        }
        exemplarAssertCoreLoaded($entrypoint, $coreSource, $blobs);
    }
    exemplarAssertBatchMethod($coreSource);
    exemplarAssertFrameworkMethods($manifest);

    ob_start();
    $kernel = exemplarBootHost($hostRoot, $autoload);
    exemplarAssertCoreLoaded(ResolveSiteFromRequest::class, $coreSource, $blobs);
    $factory = require $fixturePath;
    if (! $factory instanceof Closure) {
        throw new RuntimeException('The candidate fixture did not return a setup function.');
    }
    $world = $factory();
    if (! is_array($world) || array_keys($world) !== ['prepared', 'outside', 'otherConnection']) {
        throw new RuntimeException('The candidate fixture did not return only the declared Site inputs.');
    }
    $world['kernel'] = $kernel;
    exemplarAssertBatchMethod($coreSource);
    exemplarAssertLoadedCore($coreSource, $blobs);
    $consumer = require $consumerPath;
    if (! $consumer instanceof Closure) {
        throw new RuntimeException('The retained authored consumer did not return a check function.');
    }
    $consumer($world);
    exemplarAssertBatchMethod($coreSource);
    exemplarAssertLoadedCore($coreSource, $blobs);
    if (ob_get_clean() !== '') {
        throw new RuntimeException('The fixture or consumer emitted output outside the checker report.');
    }
}

function exemplarRunGit(string $root, array $arguments): string
{
    $process = new Process(['git', '-C', $root, ...$arguments], timeout: 30);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('Could not read the exact candidate Git tree. '.trim($process->getErrorOutput()));
    }

    return $process->getOutput();
}

function exemplarTree(string $root, string $tree): string
{
    if (preg_match('/\A[0-9a-f]{40}\z/', $tree) !== 1
        || trim(exemplarRunGit($root, ['rev-parse', '--verify', $tree.'^{tree}'])) !== $tree) {
        throw new InvalidArgumentException('Expected an exact 40-character Git source tree.');
    }

    return $tree;
}

function exemplarTreeFile(string $root, string $tree, string $path): string
{
    return exemplarRunGit($root, ['show', $tree.':'.$path]);
}

/** @return array{probe:string, consumer_sha256:string, allowed_core_types:list<string>, allowed_core_methods:list<string>, allowed_framework_methods:list<string>} */
function exemplarManifest(string $bytes): array
{
    $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($manifest) || ($manifest['probe'] ?? null) !== 'site-address-batch'
        || ! is_string($manifest['consumer_sha256'] ?? null)
        || preg_match('/\A[0-9a-f]{64}\z/', $manifest['consumer_sha256']) !== 1
        || ! is_array($manifest['allowed_core_types'] ?? null)
        || ! is_array($manifest['allowed_core_methods'] ?? null)
        || ! is_array($manifest['allowed_framework_methods'] ?? null)) {
        throw new InvalidArgumentException('The retained consumer manifest is malformed.');
    }

    return $manifest;
}

function exemplarAuditConsumer(string $bytes, array $manifest): void
{
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse($bytes) ?? []);
    $finder = new NodeFinder;
    foreach ($finder->findInstanceOf($ast, Node\Name::class) as $name) {
        $resolved = $name->getAttribute('resolvedName');
        $type = $resolved instanceof Node\Name ? $resolved->toString() : $name->toString();
        if (str_starts_with($type, 'Kitsune\\Core\\') && ! in_array($type, $manifest['allowed_core_types'], true)) {
            throw new RuntimeException('The authored consumer imports an unselected Core type: '.$type.'.');
        }
    }
    foreach ($finder->findInstanceOf($ast, Node\Expr\StaticCall::class) as $call) {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
            throw new RuntimeException('The authored consumer has an unreviewed dynamic static call.');
        }
        $resolved = $call->class->getAttribute('resolvedName');
        $type = $resolved instanceof Node\Name ? $resolved->toString() : $call->class->toString();
        if (! str_starts_with($type, 'Kitsune\\Core\\')) {
            continue;
        }
        $method = $type.'::'.$call->name->toString();
        if (in_array($method, $manifest['allowed_core_methods'], true)) {
            continue;
        }
        if (! in_array($method, $manifest['allowed_framework_methods'], true)) {
            throw new RuntimeException('The authored consumer calls an unselected Core method: '.$method.'.');
        }
    }
}

function exemplarAssertFrameworkMethods(array $manifest): void
{
    foreach ($manifest['allowed_framework_methods'] as $member) {
        [$type, $method] = explode('::', $member, 2);
        $origin = (new ReflectionMethod($type, $method))->getDeclaringClass()->getName();
        if (! str_starts_with($origin, 'Illuminate\\')) {
            throw new RuntimeException('The supposed framework method is implemented by Core: '.$member.'.');
        }
    }
}

function exemplarBlobId(string $bytes): string
{
    return sha1('blob '.strlen($bytes)."\0".$bytes);
}

function exemplarSelectCoreLoader(ClassLoader $loader, string $autoload, string $coreSource): void
{
    $installedSource = realpath(dirname($autoload).'/kitsune/core/src');
    if ($installedSource === false) {
        throw new RuntimeException('The candidate autoloader does not install kitsune/core.');
    }
    $mapped = [];
    foreach ($loader->getClassMap() as $type => $file) {
        if (! str_starts_with($type, 'Kitsune\\Core\\') || str_starts_with($type, 'Kitsune\\Core\\Tests\\')) {
            continue;
        }
        $actual = realpath($file);
        if ($actual === false || ! str_starts_with($actual, $installedSource.'/')) {
            throw new RuntimeException('The candidate Core classmap points outside its installed package: '.$type.'.');
        }
        $selected = $coreSource.substr($actual, strlen($installedSource));
        if (! is_file($selected)) {
            throw new RuntimeException('The selected candidate Core package lacks a mapped class: '.$type.'.');
        }
        $mapped[$type] = $selected;
    }
    $loader->setPsr4('Kitsune\\Core\\', [$coreSource]);
    $loader->addClassMap($mapped);
}

function exemplarAssertBatchMethod(string $coreSource): void
{
    try {
        $method = new ReflectionMethod(Site::class, 'saveAllInHostOrder');
    } catch (ReflectionException) {
        throw new RuntimeException('The selected Core Site lacks the retained saveAllInHostOrder method.');
    }
    $parameters = $method->getParameters();
    if (! $method->isPublic() || ! $method->isStatic() || $method->getDeclaringClass()->getName() !== Site::class
        || realpath((string) $method->getFileName()) !== $coreSource.'/Models/Site.php'
        || ! isset($parameters[0]) || $parameters[0]->getName() !== 'sites') {
        throw new RuntimeException('The retained Site batch method or its named sites parameter changed.');
    }
}

function exemplarAssertCoreLoaded(string $type, string $coreSource, array $blobs): void
{
    $file = realpath((string) (new ReflectionClass($type))->getFileName());
    if ($file === false || ! str_starts_with($file, $coreSource.'/')) {
        throw new RuntimeException('A Core class loaded outside the selected candidate source: '.$type.'.');
    }
    $relative = 'src/'.substr($file, strlen($coreSource) + 1);
    if (! isset($blobs[$relative]) || exemplarBlobId((string) file_get_contents($file)) !== $blobs[$relative]) {
        throw new RuntimeException('A loaded Core class differs from the selected candidate tree: '.$type.'.');
    }
}

function exemplarAssertLoadedCore(string $coreSource, array $blobs): void
{
    foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $type) {
        if (str_starts_with($type, 'Kitsune\\Core\\') && ! str_starts_with($type, 'Kitsune\\Core\\Tests\\')) {
            exemplarAssertCoreLoaded($type, $coreSource, $blobs);
        }
    }
}

function exemplarBootHost(string $hostRoot, string $autoload): HttpKernel
{
    $environment = ['COMPOSER_VENDOR_DIR' => dirname($autoload), 'KITSUNE_RELEASE_REQUIRE_MODULES' => '0'];
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        $environment['APP_'.$cache.'_CACHE'] = $hostRoot.'/bootstrap/cache/'.strtolower($cache).'.php';
    }
    foreach ($environment as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }

    $app = Application::configure(basePath: $hostRoot)->withRouting(using: static function (): void {
        Route::fallback(static fn (Context $context): JsonResponse => response()->json(['site' => $context->siteId()]))
            ->middleware(ResolveSiteFromRequest::class);
    })
        ->withMiddleware()
        ->withExceptions()
        ->create();
    $app->useStoragePath($hostRoot.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($hostRoot): void {
        $database = [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ];
        $app['config']->set([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => $database,
            'database.connections.other_site_batch' => $database,
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $hostRoot.'/storage/framework/views',
        ]);
    });
    if ($app->make(ConsoleKernel::class)->call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Could not migrate the disposable SQLite host.');
    }

    return $app->make(HttpKernel::class);
}

/** @return array{tree:string, blobs:array<string, string>} */
function exemplarVerifyCorePackage(string $root, string $tree, string $corePackage): array
{
    $prefix = 'packages/core/';
    $rows = explode("\0", exemplarRunGit($root, ['ls-tree', '-rz', $tree, '--', 'packages/core']));
    $expected = [];
    $sourceBlobs = [];
    foreach ($rows as $row) {
        if ($row === '') {
            continue;
        }
        if (preg_match('/\A100644 blob ([0-9a-f]{40})\t(packages\/core\/[^\0]+)\z/', $row, $parts) !== 1) {
            throw new RuntimeException('The candidate Core package tree has an unsupported entry.');
        }
        $relative = substr($parts[2], strlen($prefix));
        $file = $corePackage.'/'.$relative;
        if (is_link($file) || ! is_file($file) || exemplarBlobId((string) file_get_contents($file)) !== $parts[1]) {
            throw new RuntimeException('Installed Core package differs from candidate tree: '.$relative.'.');
        }
        $expected[$relative] = true;
        if (str_starts_with($relative, 'src/')) {
            $sourceBlobs[$relative] = $parts[1];
        }
    }
    if ($expected === [] || $sourceBlobs === []) {
        throw new RuntimeException('The candidate tree has no Core package source.');
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($corePackage, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isLink()) {
            throw new RuntimeException('Installed Core package contains a symlink.');
        }
        if ($file->isFile()) {
            $relative = substr($file->getPathname(), strlen($corePackage) + 1);
            if (! isset($expected[$relative])) {
                throw new RuntimeException('Installed Core package has an untracked file: '.$relative.'.');
            }
        }
    }

    return [
        'tree' => trim(exemplarRunGit($root, ['rev-parse', '--verify', $tree.':packages/core'])),
        'blobs' => $sourceBlobs,
    ];
}
