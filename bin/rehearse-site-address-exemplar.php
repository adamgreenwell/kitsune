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
use Illuminate\Foundation\Http\Kernel as FrameworkHttpKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

if (in_array($argv[1] ?? null, ['--execute', '--execute-installed'], true)) {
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
    $blobsPath = $temporary.'/core-blobs.json';
    $files->put($consumerPath, $baselineConsumer);
    $files->put($fixturePath, $fixture);
    $files->put($blobsPath, json_encode($core['blobs'], JSON_THROW_ON_ERROR));

    $check = new Process([PHP_BINARY, __FILE__, '--execute', $autoload, $coreSource,
        $temporary.'/host', $consumerPath, $fixturePath, $blobsPath], timeout: 30);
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
    if (count($arguments) !== 8) {
        throw new InvalidArgumentException('The candidate execution inputs are incomplete.');
    }
    [, $mode, $autoload, $coreSource, $hostRoot, $consumerPath, $fixturePath, $blobsPath] = $arguments;
    $loader = require $autoload;
    if (! $loader instanceof ClassLoader || class_exists(Site::class, false)) {
        throw new RuntimeException('The candidate autoloader did not start with an unloaded Core Site.');
    }
    $blobs = json_decode((string) file_get_contents($blobsPath), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($blobs)) {
        throw new RuntimeException('The selected Core blob list is malformed.');
    }
    if ($mode === '--execute-installed') {
        if (realpath(dirname($autoload).'/kitsune/core/src') !== $coreSource) {
            throw new RuntimeException('Expected the Core source installed alongside the runtime autoloader.');
        }
    } else {
        exemplarSelectCoreLoader($loader, $autoload, $coreSource);
    }
    foreach ([Site::class, ResolveSiteFromRequest::class] as $entrypoint) {
        if (! class_exists($entrypoint)) {
            throw new RuntimeException('The selected candidate runtime lacks '.$entrypoint.'.');
        }
        exemplarAssertCoreLoaded($entrypoint, $coreSource, $blobs);
    }
    exemplarAssertBatchMethod($coreSource);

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
    exemplarAssertBatchMethod($coreSource);
    exemplarAssertLoadedCore($coreSource, $blobs);
    $consumer = require $consumerPath;
    if (! $consumer instanceof Closure) {
        throw new RuntimeException('The retained authored consumer did not return a batch function.');
    }
    exemplarCheckBehavior($world, $kernel, $consumer);
    exemplarAssertBatchMethod($coreSource);
    exemplarAssertLoadedCore($coreSource, $blobs);
    if (ob_get_clean() !== '') {
        throw new RuntimeException('The fixture or consumer emitted output outside the checker report.');
    }
}

function exemplarCheckBehavior(array $world, HttpKernel $kernel, Closure $consumer): void
{
    $require = static function (bool $condition, string $message): void {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    };
    $refuse = static function (Closure $operation, string $exception, string $description): void {
        try {
            $operation();
        } catch (Throwable $error) {
            if ($error instanceof $exception && ! $error instanceof PDOException) {
                return;
            }

            throw $error;
        }

        throw new RuntimeException('The Site address batch accepted '.$description.'.');
    };

    $batch = $world['prepared'] ?? null;
    $outside = $world['outside'] ?? null;
    $otherConnection = $world['otherConnection'] ?? null;
    $require(get_debug_type($kernel) === FrameworkHttpKernel::class
        && is_array($batch) && array_is_list($batch) && count($batch) === 3
        && get_debug_type($batch[0]) === Site::class && get_debug_type($batch[1]) === Site::class
        && get_debug_type($batch[2]) === Site::class
        && get_debug_type($outside) === Site::class && get_debug_type($otherConnection) === Site::class,
        'The checker and candidate fixture did not supply exact Site models and the real HTTP kernel.');
    [$news, $studio, $media] = $batch;

    $require(DB::table('sites')->count() === 2
        && $news->getRawOriginal('base_url') === 'https://news.moving.test'
        && $media->getRawOriginal('base_url') === 'https://media.moving.test'
        && $news->getAttribute('base_url') === 'https://journal.moving.test'
        && $media->getAttribute('base_url') === 'https://archive.moving.test/library'
        && ! $studio->exists && ! $outside->exists && ! $otherConnection->exists,
        'The candidate fixture did not prepare the required move, create and refusal cases.');

    $prepared = static fn (): array => array_map(static fn (Site $input): array => [
        $input->exists, $input->getAttributes(), $input->getRawOriginal(),
    ], $batch);
    $originalInputs = $prepared();
    $storedBefore = static fn (): array => DB::table('sites')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    $originalRows = $storedBefore();
    $call = static fn (): array => $consumer($batch);

    $cancel = true;
    $written = [];
    $committed = [];
    Site::saving(static function (Site $candidate) use (&$cancel): ?bool {
        return $cancel && $candidate->getAttribute('handle') === 'studio' ? false : null;
    });
    Site::saved(static function (Site $saved) use (&$written, &$committed): void {
        $written[] = $saved->getAttribute('handle');
        DB::afterCommit(static function () use ($saved, &$committed): void {
            $committed[] = $saved->getAttribute('handle');
        });
    });

    $refuse($call, RuntimeException::class, 'an observer cancellation');
    $require($written === ['news'] && $storedBefore() === $originalRows && $prepared() === $originalInputs
        && $committed === [] && DB::transactionLevel() === 0, 'Cancellation changed the Sites or left transaction work behind.');

    $cancel = false;
    $written = [];
    DB::beginTransaction();
    try {
        $refuse($call, RuntimeException::class, 'a caller-owned Laravel transaction');
        $require(DB::transactionLevel() === 1 && $storedBefore() === $originalRows,
            'Batch refusal altered the caller-owned Laravel transaction.');
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    $pdo = DB::connection()->getPdo();
    $pdo->beginTransaction();
    try {
        $refuse($call, RuntimeException::class, 'a caller-owned PDO transaction');
        $require($pdo->inTransaction() && $storedBefore() === $originalRows,
            'Batch refusal altered the caller-owned PDO transaction.');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    $require($news->getConnection() !== $otherConnection->getConnection(), 'The fixture needs two database connections.');
    $refuse(static fn () => $consumer([$news, $outside]), InvalidArgumentException::class, 'mixed Orgs');
    $refuse(static fn () => $consumer([$news, $otherConnection]), InvalidArgumentException::class, 'mixed connections');
    $require($written === [] && $storedBefore() === $originalRows && $prepared() === $originalInputs && $committed === []
        && ! $outside->exists && ! $otherConnection->exists, 'A refused batch changed persisted Sites or consumed its inputs.');

    $saved = $call();
    $require(array_map(static fn (Site $item): string => $item->getAttribute('handle'), $saved) === ['news', 'studio', 'media']
        && $committed === ['news', 'studio', 'media'] && DB::transactionLevel() === 0,
        'Saved Sites or after-commit observers ran out of order.');
    $require($saved[0] !== $news && $saved[1] !== $studio && $saved[2] !== $media
        && $prepared() === $originalInputs, 'The retry consumed its prepared models.');
    $require($saved[0]->fresh()->getAttribute('canonical_host') === 'journal.moving.test'
        && $saved[1]->fresh()->getAttribute('canonical_host') === 'studio.moving.test'
        && $saved[2]->fresh()->getAttribute('canonical_host') === 'archive.moving.test'
        && $saved[2]->fresh()->getAttribute('path_prefix') === '/library',
        'The retried move persisted an incorrect address.');

    $read = static function (string $url) use ($kernel, $require): ?int {
        $request = Request::create($url);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $require($response->getStatusCode() === 200, 'The host could not resolve '.$url.'.');

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['site'];
    };
    $require($read('https://journal.moving.test/') === $news->getKey()
        && $read('https://archive.moving.test/library/article') === $media->getKey()
        && $read('https://studio.moving.test/') === $saved[1]->getKey()
        && $read('https://news.moving.test/') === null
        && $read('https://media.moving.test/') === null,
        'Public address resolution did not follow the committed moves.');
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

/** @return array{probe:string, consumer_sha256:string, allowed_core_types:list<string>, allowed_core_methods:list<string>} */
function exemplarManifest(string $bytes): array
{
    $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($manifest) || ($manifest['probe'] ?? null) !== 'site-address-batch'
        || ! is_string($manifest['consumer_sha256'] ?? null)
        || preg_match('/\A[0-9a-f]{64}\z/', $manifest['consumer_sha256']) !== 1
        || ($manifest['allowed_core_types'] ?? null) !== [Site::class]
        || ($manifest['allowed_core_methods'] ?? null) !== [Site::class.'::saveAllInHostOrder']
        || count($manifest) !== 4) {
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
    $declaration = $ast[0] ?? null;
    $import = $ast[1] ?? null;
    $entry = $ast[2] ?? null;
    $directive = $declaration instanceof Node\Stmt\Declare_ ? ($declaration->declares[0] ?? null) : null;
    if (count($ast) !== 3 || $directive === null || count($declaration->declares) !== 1
        || $declaration->stmts !== null || $directive->key->toString() !== 'strict_types'
        || ! $directive->value instanceof Node\Scalar\Int_ || $directive->value->value !== 1
        || ! $import instanceof Node\Stmt\Use_ || $import->type !== Node\Stmt\Use_::TYPE_NORMAL
        || count($import->uses) !== 1 || $import->uses[0]->name->toString() !== Site::class) {
        throw new RuntimeException('The authored consumer must declare strict types, import Site, and return the batch function.');
    }
    $closure = $entry instanceof Node\Stmt\Return_ ? $entry->expr : null;
    $body = $closure instanceof Node\Expr\Closure && count($closure->stmts) === 1 ? $closure->stmts[0] : null;
    $call = $body instanceof Node\Stmt\Return_ ? $body->expr : null;
    if (! $call instanceof Node\Expr\StaticCall || ! $call->class instanceof Node\Name
        || ! $call->name instanceof Node\Identifier
        || ! in_array($call->class->toString().'::'.$call->name->toString(), $manifest['allowed_core_methods'], true)) {
        throw new RuntimeException('The authored consumer must return only the selected Site batch call.');
    }
    $parameter = $closure->params[0] ?? null;
    $argument = $call->args[0] ?? null;
    if (count($closure->params) !== 1 || $parameter->default !== null || $parameter->byRef || $parameter->variadic
        || $parameter->attrGroups !== [] || ! $parameter->type instanceof Node\Identifier
        || $parameter->type->toString() !== 'array' || ! $closure->returnType instanceof Node\Identifier
        || $closure->returnType->toString() !== 'array' || $closure->attrGroups !== []
        || $closure->uses !== [] || $closure->byRef || ! $closure->static
        || count($call->args) !== 1 || ! $argument instanceof Node\Arg || $argument->name?->toString() !== 'sites'
        || $argument->byRef || $argument->unpack || ! $argument->value instanceof Node\Expr\Variable
        || $argument->value->name !== $parameter->var->name) {
        throw new RuntimeException('The authored consumer must pass its prepared Sites as the named sites argument.');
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
    $parameter = $parameters[0] ?? null;
    $parameterType = $parameter?->getType();
    $returnType = $method->getReturnType();
    if (! $method->isPublic() || ! $method->isStatic() || $method->getDeclaringClass()->getName() !== Site::class
        || realpath((string) $method->getFileName()) !== $coreSource.'/Models/Site.php'
        || count($parameters) !== 1 || $parameter->getName() !== 'sites' || $parameter->isOptional()
        || $parameter->isPassedByReference() || $method->returnsReference()
        || ! $parameterType instanceof ReflectionNamedType || $parameterType->getName() !== 'array' || $parameterType->allowsNull()
        || ! $returnType instanceof ReflectionNamedType || $returnType->getName() !== 'array' || $returnType->allowsNull()) {
        throw new RuntimeException('The retained Site batch signature or its named sites parameter changed.');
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
