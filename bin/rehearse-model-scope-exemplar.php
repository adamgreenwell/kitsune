<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Factory as ValidationFactory;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Attributes\OrgScoped;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Attributes\SiteScoped;
use Kitsune\Core\Tenancy\Attributes\Unscoped;
use Kitsune\Core\Tenancy\Concerns\EnforcesScope;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Validation\Rule;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Process\Process;

const MODEL_SCOPE_MANIFEST = 'tools/extension-compatibility/exemplar/model-scope-manifest.json';
const MODEL_SCOPE_CONSUMER = 'tools/extension-compatibility/exemplar/consumers/model-scope.php';
const MODEL_SCOPE_FIXTURE = 'tools/extension-compatibility/exemplar/fixtures/model-scope.php';

if (in_array($argv[1] ?? null, ['--execute', '--execute-installed'], true)) {
    try {
        modelScopeExecute($argv);
        echo "compatible\n";
        exit(0);
    } catch (Throwable $error) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        fwrite(STDERR, 'Model scope execution refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}

$root = dirname(__DIR__);
$temporary = sys_get_temp_dir().'/kitsune-model-scope-exemplar-'.bin2hex(random_bytes(12));
$exitCode = 0;
try {
    if ($argc !== 5) {
        throw new InvalidArgumentException('Usage: php bin/rehearse-model-scope-exemplar.php BASELINE_TREE CANDIDATE_TREE CANDIDATE_AUTOLOAD CANDIDATE_CORE_SRC');
    }
    [, $baselineTree, $candidateTree, $autoloadPath, $coreSourcePath] = $argv;
    $autoload = realpath($autoloadPath);
    $coreSource = realpath($coreSourcePath);
    if ($autoload === false || ! is_file($autoload) || $coreSource === false || ! is_dir($coreSource)
        || basename($coreSource) !== 'src') {
        throw new InvalidArgumentException('Expected a trusted candidate autoloader and Core package src directory.');
    }
    if (! is_file($root.'/vendor/autoload.php')) {
        throw new RuntimeException('Install trusted checker dependencies in this checkout first.');
    }
    require $root.'/vendor/autoload.php';
    foreach ([Filesystem::class, ParserFactory::class, NodeFinder::class, NodeTraverser::class, NameResolver::class, Process::class] as $checkerClass) {
        if (! class_exists($checkerClass)) {
            throw new RuntimeException('A trusted checker dependency is missing: '.$checkerClass.'.');
        }
    }

    $baselineTree = modelScopeTree($root, $baselineTree);
    $candidateTree = modelScopeTree($root, $candidateTree);
    $manifest = modelScopeManifest(modelScopeTreeFile($root, $baselineTree, MODEL_SCOPE_MANIFEST));
    $consumer = modelScopeTreeFile($root, $baselineTree, MODEL_SCOPE_CONSUMER);
    if ($manifest !== modelScopeManifest(modelScopeTreeFile($root, $candidateTree, MODEL_SCOPE_MANIFEST))
        || $consumer !== modelScopeTreeFile($root, $candidateTree, MODEL_SCOPE_CONSUMER)
        || hash('sha256', $consumer) !== $manifest['consumer_sha256']) {
        throw new RuntimeException('The candidate changed the retained authored consumer or its manifest.');
    }
    modelScopeAuditConsumer($consumer, $manifest);
    $core = modelScopeVerifyCorePackage($root, $candidateTree, dirname($coreSource));
    $fixture = modelScopeTreeFile($root, $candidateTree, MODEL_SCOPE_FIXTURE);

    $files = new Filesystem;
    $files->makeDirectory($temporary, 0700);
    foreach (['host/bootstrap/cache', 'host/storage/framework/views', 'host/storage/logs'] as $directory) {
        $files->ensureDirectoryExists($temporary.'/'.$directory);
    }
    $files->put($temporary.'/consumer.php', $consumer);
    $files->put($temporary.'/fixture.php', $fixture);
    $files->put($temporary.'/core-blobs.json', json_encode($core['blobs'], JSON_THROW_ON_ERROR));
    $check = new Process([PHP_BINARY, __FILE__, '--execute', $autoload, $coreSource,
        $temporary.'/host', $temporary.'/consumer.php', $temporary.'/fixture.php', $temporary.'/core-blobs.json',
        $temporary.'/fixture-observation'], timeout: 30);
    $check->run();
    if (! $check->isSuccessful() || $check->getOutput() !== "compatible\n" || $check->getErrorOutput() !== ''
        || ! is_file($temporary.'/fixture-observation')) {
        throw new RuntimeException('The retained consumer failed against the candidate runtime. '.trim($check->getErrorOutput()));
    }
    $observation = (string) file_get_contents($temporary.'/fixture-observation');
    if ($observation === '') {
        throw new RuntimeException('The candidate fixture did not leave a checked runtime observation.');
    }

    echo json_encode([
        'result' => 'compatible',
        'baseline_tree' => $baselineTree,
        'candidate_tree' => $candidateTree,
        'consumer_sha256' => $manifest['consumer_sha256'],
        'fixture_blob' => modelScopeBlobId($fixture),
        'fixture_observation' => $observation,
        'runtime_core_tree' => $core['tree'],
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Model scope exemplar refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($temporary);
    }
}

exit($exitCode);

/** @param list<string> $arguments */
function modelScopeExecute(array $arguments): void
{
    if (count($arguments) !== 9) {
        throw new InvalidArgumentException('The candidate execution inputs are incomplete.');
    }
    [, $mode, $autoload, $coreSource, $hostRoot, $consumerPath, $fixturePath, $blobsPath, $observationPath] = $arguments;
    $loader = require $autoload;
    if (! $loader instanceof ClassLoader || class_exists(Rule::class, false)) {
        throw new RuntimeException('The candidate autoloader did not start with an unloaded Core Rule.');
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
        modelScopeSelectCoreLoader($loader, $autoload, $coreSource);
    }
    modelScopeAssertPublicApi($coreSource, $blobs);

    ob_start();
    modelScopeBootHost($hostRoot, $autoload);
    $factory = require $fixturePath;
    if (! $factory instanceof Closure) {
        throw new RuntimeException('The candidate fixture did not return a setup function.');
    }
    $world = modelScopeWorld($factory());
    modelScopeAssertPublicApi($coreSource, $blobs);
    modelScopeAssertLoadedCore($coreSource, $blobs);
    $consumer = require $consumerPath;
    if (! $consumer instanceof Closure) {
        throw new RuntimeException('The retained authored consumer did not return a check function.');
    }
    $consumer($world);
    modelScopeVerifyExplicitOrgPivotKey($world);
    modelScopeAssertPublicApi($coreSource, $blobs);
    modelScopeAssertLoadedCore($coreSource, $blobs);
    $slug = DB::table('fixture_formats')->where('id', $world['format_id'])->value('slug');
    if (! is_string($slug) || $slug === '' || file_put_contents($observationPath, $slug) === false) {
        throw new RuntimeException('The checker could not observe the candidate fixture row.');
    }
    if (ob_get_clean() !== '') {
        throw new RuntimeException('The fixture or consumer emitted output outside the checker report.');
    }
}

function modelScopeRunGit(string $root, array $arguments): string
{
    $process = new Process(['git', '-C', $root, ...$arguments], timeout: 30);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('Could not read the exact candidate Git tree. '.trim($process->getErrorOutput()));
    }

    return $process->getOutput();
}

function modelScopeTree(string $root, string $tree): string
{
    if (preg_match('/\A[0-9a-f]{40}\z/', $tree) !== 1
        || trim(modelScopeRunGit($root, ['rev-parse', '--verify', $tree.'^{tree}'])) !== $tree) {
        throw new InvalidArgumentException('Expected an exact 40-character Git source tree.');
    }

    return $tree;
}

function modelScopeTreeFile(string $root, string $tree, string $path): string
{
    return modelScopeRunGit($root, ['show', $tree.':'.$path]);
}

/** @return array{probe:string, consumer_sha256:string, allowed_core_types:list<string>, allowed_core_methods:list<string>} */
function modelScopeManifest(string $bytes): array
{
    $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($manifest) || ($manifest['probe'] ?? null) !== 'model-scope'
        || ! is_string($manifest['consumer_sha256'] ?? null)
        || preg_match('/\A[0-9a-f]{64}\z/', $manifest['consumer_sha256']) !== 1
        || ! is_array($manifest['allowed_core_types'] ?? null)
        || ! is_array($manifest['allowed_core_methods'] ?? null)) {
        throw new InvalidArgumentException('The retained consumer manifest is malformed.');
    }

    return $manifest;
}

function modelScopeAuditConsumer(string $bytes, array $manifest): void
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
        if (str_starts_with($type, 'Kitsune\\Core\\')
            && ! in_array($type.'::'.$call->name->toString(), $manifest['allowed_core_methods'], true)) {
            throw new RuntimeException('The authored consumer calls an unselected Core method: '.$type.'::'.$call->name->toString().'.');
        }
    }
}

function modelScopeBlobId(string $bytes): string
{
    return sha1('blob '.strlen($bytes)."\0".$bytes);
}

function modelScopeSelectCoreLoader(ClassLoader $loader, string $autoload, string $coreSource): void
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

function modelScopeAssertPublicApi(string $coreSource, array $blobs): void
{
    foreach ([Org::class, Site::class, Context::class, Rule::class, OrgScoped::class,
        OrgScopedThroughPivot::class, SiteScoped::class, Unscoped::class] as $type) {
        if (! class_exists($type)) {
            throw new RuntimeException('The selected candidate Core lacks '.$type.'.');
        }
        modelScopeAssertCoreLoaded($type, $coreSource, $blobs);
    }
    if (! trait_exists(EnforcesScope::class)) {
        throw new RuntimeException('The selected candidate Core lacks EnforcesScope.');
    }
    modelScopeAssertCoreLoaded(EnforcesScope::class, $coreSource, $blobs);
    foreach (['scopedUnique' => ['model', 'column', 'ignoreId', 'using', 'normalise'],
        'scopedExists' => ['model', 'column', 'using']] as $name => $parameters) {
        try {
            $method = new ReflectionMethod(Rule::class, $name);
        } catch (ReflectionException) {
            throw new RuntimeException('The selected Core Rule lacks the retained '.$name.' method.');
        }
        if (! $method->isPublic() || ! $method->isStatic() || $method->getDeclaringClass()->getName() !== Rule::class
            || realpath((string) $method->getFileName()) !== $coreSource.'/Validation/Rule.php'
            || array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $method->getParameters()) !== $parameters) {
            throw new RuntimeException('The retained Rule::'.$name.' signature changed.');
        }
    }
}

function modelScopeAssertCoreLoaded(string $type, string $coreSource, array $blobs): void
{
    $file = realpath((string) (new ReflectionClass($type))->getFileName());
    if ($file === false || ! str_starts_with($file, $coreSource.'/')) {
        throw new RuntimeException('A Core type loaded outside the selected candidate source: '.$type.'.');
    }
    $relative = 'src/'.substr($file, strlen($coreSource) + 1);
    if (! isset($blobs[$relative]) || modelScopeBlobId((string) file_get_contents($file)) !== $blobs[$relative]) {
        throw new RuntimeException('A loaded Core type differs from the selected candidate tree: '.$type.'.');
    }
}

function modelScopeAssertLoadedCore(string $coreSource, array $blobs): void
{
    foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $type) {
        if (str_starts_with($type, 'Kitsune\\Core\\') && ! str_starts_with($type, 'Kitsune\\Core\\Tests\\')) {
            modelScopeAssertCoreLoaded($type, $coreSource, $blobs);
        }
    }
}

function modelScopeBootHost(string $hostRoot, string $autoload): void
{
    $environment = ['COMPOSER_VENDOR_DIR' => dirname($autoload), 'KITSUNE_RELEASE_REQUIRE_MODULES' => '0'];
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        $environment['APP_'.$cache.'_CACHE'] = $hostRoot.'/bootstrap/cache/'.strtolower($cache).'.php';
    }
    foreach ($environment as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }
    $app = Application::configure(basePath: $hostRoot)->withMiddleware()->withExceptions()->create();
    $app->useStoragePath($hostRoot.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($hostRoot): void {
        $database = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        $app['config']->set([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => $database,
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $hostRoot.'/storage/framework/views',
        ]);
    });
    if ($app->make(Kernel::class)->call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Could not migrate the disposable SQLite host.');
    }
}

/**
 * @param  array{activate:Closure, org_ids:array<string, int>, collaborator_ids:array<string, int>}  $world
 */
function modelScopeVerifyExplicitOrgPivotKey(array $world): void
{
    Schema::create('fixture_custom_membership', static function (Blueprint $table): void {
        $table->foreignId('membership_org_id')->constrained('orgs');
        $table->foreignId('member_id')->constrained('fixture_collaborators');
        $table->primary(['membership_org_id', 'member_id']);
    });
    DB::table('fixture_custom_membership')->insert([
        ['membership_org_id' => $world['org_ids']['harbor'], 'member_id' => $world['collaborator_ids']['instructor']],
        ['membership_org_id' => $world['org_ids']['studio'], 'member_id' => $world['collaborator_ids']['editor']],
    ]);
    $model = new #[OrgScopedThroughPivot(table: 'fixture_custom_membership', foreignKey: 'member_id', orgKey: 'membership_org_id')] class extends Model
    {
        use EnforcesScope;

        protected $table = 'fixture_collaborators';
    };

    foreach (['notes' => ['studio-instructor'], 'lessons' => ['harbor-editor'], 'none' => []] as $scope => $expected) {
        $world['activate']($scope);
        if ($model->newQuery()->orderBy('slug')->pluck('slug')->all() !== $expected) {
            throw new RuntimeException('The explicit Org membership column did not preserve scope.');
        }
    }

    $parameters = (new ReflectionMethod(OrgScopedThroughPivot::class, '__construct'))->getParameters();
    if (array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters) !== ['table', 'foreignKey', 'orgKey']
        || ! $parameters[2]->isDefaultValueAvailable() || $parameters[2]->getDefaultValue() !== 'org_id') {
        throw new RuntimeException('The explicit Org membership constructor signature changed.');
    }
}

/** @return array{activate:Closure, site_ids:array<string, int>, org_ids:array<string, int>, format_id:int, collaborator_ids:array<string, int>} */
function modelScopeWorld(mixed $fixture): array
{
    if (! is_array($fixture) || array_keys($fixture) !== ['orgs', 'sites', 'format_id', 'collaborator_ids']) {
        throw new RuntimeException('The candidate fixture returned an undeclared result instead of scope identities.');
    }
    [$orgs, $sites, $formatId, $collaboratorIds] = array_values($fixture);
    if (! is_array($orgs) || count($orgs) !== 2 || ! is_array($sites) || count($sites) !== 3
        || ! is_int($formatId) || ! is_array($collaboratorIds) || count($collaboratorIds) !== 3) {
        throw new RuntimeException('The candidate fixture did not supply the required scope identities.');
    }
    foreach ($orgs as $org) {
        if (get_debug_type($org) !== Org::class || ! $org->exists || ! is_int($org->getKey())) {
            throw new RuntimeException('The candidate fixture did not supply exact persisted Org models.');
        }
    }
    foreach ($sites as $site) {
        if (get_debug_type($site) !== Site::class || ! $site->exists || ! is_int($site->getKey())) {
            throw new RuntimeException('The candidate fixture did not supply exact persisted Site models.');
        }
    }
    [$harbor, $studio] = $orgs;
    [$notes, $recordings, $lessons] = $sites;
    [$editorId, $instructorId, $librarianId] = $collaboratorIds;
    if (count(array_unique(array_map(static fn (Org $org): int => $org->getKey(), $orgs))) !== 2
        || count(array_unique(array_map(static fn (Site $site): int => $site->getKey(), $sites))) !== 3
        || count(array_unique($collaboratorIds)) !== 3 || $notes->org_id !== $harbor->id
        || $recordings->org_id !== $harbor->id || $lessons->org_id !== $studio->id
        || array_map(static fn (Site $site): string => $site->handle, $sites) !== ['notes', 'recordings', 'lessons']) {
        throw new RuntimeException('The candidate fixture supplied incorrect Org and Site relationships.');
    }
    foreach ($collaboratorIds as $id) {
        if (! is_int($id)) {
            throw new RuntimeException('The candidate fixture supplied a non-integer collaborator identity.');
        }
    }
    if (DB::table('orgs')->count() !== 2 || DB::table('sites')->count() !== 3
        || DB::table('orgs')->where('id', $harbor->id)->where('slug', 'harbor')->count() !== 1
        || DB::table('orgs')->where('id', $studio->id)->where('slug', 'studio')->count() !== 1
        || DB::table('sites')->where('id', $notes->id)->where('org_id', $harbor->id)->where('handle', 'notes')->count() !== 1
        || DB::table('sites')->where('id', $recordings->id)->where('org_id', $harbor->id)->where('handle', 'recordings')->count() !== 1
        || DB::table('sites')->where('id', $lessons->id)->where('org_id', $studio->id)->where('handle', 'lessons')->count() !== 1
        || DB::table('fixture_lessons')->count() !== 0 || DB::table('fixture_libraries')->count() !== 0
        || DB::table('fixture_formats')->count() !== 1 || DB::table('fixture_collaborators')->count() !== 3
        || DB::table('fixture_org_collaborator')->count() !== 4
        || DB::table('fixture_formats')->where('id', $formatId)->count() !== 1) {
        throw new RuntimeException('The candidate fixture supplied masked or incomplete model rows.');
    }
    foreach ([[$harbor->id, $editorId], [$studio->id, $instructorId],
        [$harbor->id, $librarianId], [$studio->id, $librarianId]] as [$orgId, $collaboratorId]) {
        if (DB::table('fixture_org_collaborator')->where('org_id', $orgId)->where('collaborator_id', $collaboratorId)->count() !== 1) {
            throw new RuntimeException('The candidate fixture supplied incorrect collaborator memberships.');
        }
    }
    if (get_debug_type(app('validator')) !== ValidationFactory::class
        || Validator::getFacadeRoot() !== app('validator')) {
        throw new RuntimeException('The candidate fixture replaced the real Laravel validator.');
    }

    $context = app(Context::class);
    $context->forget();
    $harbor = Org::query()->findOrFail($harbor->id);
    $studio = Org::query()->findOrFail($studio->id);
    $context->setOrg(org: $harbor);
    $notes = Site::query()->findOrFail($notes->id);
    $recordings = Site::query()->findOrFail($recordings->id);
    $context->setOrg(org: $studio);
    $lessons = Site::query()->findOrFail($lessons->id);
    $context->forget();
    $activate = static function (string $scope) use ($context, $harbor, $notes, $recordings, $lessons): void {
        try {
            match ($scope) {
                'notes' => $context->setSite(site: $notes),
                'recordings' => $context->setSite(site: $recordings),
                'lessons' => $context->setSite(site: $lessons),
                'harbor' => $context->setOrg(org: $harbor),
                'none' => $context->forget(),
                default => throw new InvalidArgumentException('Unknown retained scope case.'),
            };
        } catch (Throwable $error) {
            throw new RuntimeException('The checker could not activate the reviewed scope case.', previous: $error);
        }
    };

    return [
        'activate' => $activate,
        'site_ids' => ['notes' => $notes->id, 'recordings' => $recordings->id, 'lessons' => $lessons->id],
        'org_ids' => ['harbor' => $harbor->id, 'studio' => $studio->id],
        'format_id' => $formatId,
        'collaborator_ids' => ['editor' => $editorId, 'instructor' => $instructorId, 'librarian' => $librarianId],
    ];
}

/** @return array{tree:string, blobs:array<string, string>} */
function modelScopeVerifyCorePackage(string $root, string $tree, string $corePackage): array
{
    $rows = explode("\0", modelScopeRunGit($root, ['ls-tree', '-rz', $tree, '--', 'packages/core']));
    $expected = [];
    $sourceBlobs = [];
    foreach ($rows as $row) {
        if ($row === '') {
            continue;
        }
        if (preg_match('/\A100644 blob ([0-9a-f]{40})\t(packages\/core\/[^\0]+)\z/', $row, $parts) !== 1) {
            throw new RuntimeException('The candidate Core package tree has an unsupported entry.');
        }
        $relative = substr($parts[2], strlen('packages/core/'));
        $file = $corePackage.'/'.$relative;
        if (is_link($file) || ! is_file($file) || modelScopeBlobId((string) file_get_contents($file)) !== $parts[1]) {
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
        'tree' => trim(modelScopeRunGit($root, ['rev-parse', '--verify', $tree.':packages/core'])),
        'blobs' => $sourceBlobs,
    ];
}
