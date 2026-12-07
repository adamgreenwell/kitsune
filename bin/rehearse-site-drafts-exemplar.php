<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Factory as ValidationFactory;
use Kitsune\Core\Blueprints\BlueprintDefinition;
use Kitsune\Core\Blueprints\BlueprintRegistrar;
use Kitsune\Core\Blueprints\Declarations\EntryTypeDeclaration;
use Kitsune\Core\Blueprints\Declarations\FieldDeclaration;
use Kitsune\Core\Blueprints\Declarations\RoleDeclaration;
use Kitsune\Core\Blueprints\OnCollision;
use Kitsune\Core\Content\SiteDraftAccess;
use Kitsune\Core\Content\SiteDraftFields;
use Kitsune\Core\Content\SiteDraftSnapshot;
use Kitsune\Core\Content\SiteDraftWriter;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Role;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Relations\EntryRelationResolver;
use Kitsune\Core\Relations\EntryRelationWriter;
use Kitsune\Core\Tenancy\Context;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Process\Process;

const DRAFT_EXEMPLAR_MANIFEST = 'tools/extension-compatibility/exemplar/site-drafts-manifest.json';
const DRAFT_EXEMPLAR_CONSUMER = 'tools/extension-compatibility/exemplar/consumers/site-drafts.php';
const DRAFT_EXEMPLAR_FIXTURE = 'tools/extension-compatibility/exemplar/fixtures/site-drafts.php';

if (($argv[1] ?? null) === '--execute') {
    try {
        draftExemplarExecute($argv);
        echo "compatible\n";
        exit(0);
    } catch (Throwable $error) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        fwrite(STDERR, 'Site drafts execution refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}

$root = dirname(__DIR__);
$temporary = sys_get_temp_dir().'/kitsune-site-drafts-exemplar-'.bin2hex(random_bytes(12));
$exitCode = 0;
try {
    if ($argc !== 5) {
        throw new InvalidArgumentException('Usage: php bin/rehearse-site-drafts-exemplar.php BASELINE_TREE CANDIDATE_TREE CANDIDATE_AUTOLOAD CANDIDATE_CORE_SRC');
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

    $baselineTree = draftExemplarTree($root, $baselineTree);
    $candidateTree = draftExemplarTree($root, $candidateTree);
    $manifest = draftExemplarManifest(draftExemplarTreeFile($root, $baselineTree, DRAFT_EXEMPLAR_MANIFEST));
    $consumer = draftExemplarTreeFile($root, $baselineTree, DRAFT_EXEMPLAR_CONSUMER);
    if ($manifest !== draftExemplarManifest(draftExemplarTreeFile($root, $candidateTree, DRAFT_EXEMPLAR_MANIFEST))
        || $consumer !== draftExemplarTreeFile($root, $candidateTree, DRAFT_EXEMPLAR_CONSUMER)
        || hash('sha256', $consumer) !== $manifest['consumer_sha256']) {
        throw new RuntimeException('The candidate changed the retained authored consumer or its manifest.');
    }
    draftExemplarAuditConsumer($consumer, $manifest);
    $core = draftExemplarVerifyCorePackage($root, $candidateTree, dirname($coreSource));
    $fixture = draftExemplarTreeFile($root, $candidateTree, DRAFT_EXEMPLAR_FIXTURE);

    $files = new Filesystem;
    $files->makeDirectory($temporary, 0700);
    foreach (['host/bootstrap/cache', 'host/storage/framework/views', 'host/storage/logs'] as $directory) {
        $files->ensureDirectoryExists($temporary.'/'.$directory);
    }
    $files->put($temporary.'/consumer.php', $consumer);
    $files->put($temporary.'/fixture.php', $fixture);
    $files->put($temporary.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $files->put($temporary.'/core-blobs.json', json_encode($core['blobs'], JSON_THROW_ON_ERROR));
    $check = new Process([PHP_BINARY, __FILE__, '--execute', $autoload, $coreSource,
        $temporary.'/host', $temporary.'/consumer.php', $temporary.'/fixture.php', $temporary.'/manifest.json', $temporary.'/core-blobs.json',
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
        'fixture_blob' => draftExemplarBlobId($fixture),
        'fixture_observation' => $observation,
        'runtime_core_tree' => $core['tree'],
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Site drafts exemplar refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($temporary);
    }
}

exit($exitCode);

/** @param list<string> $arguments */
function draftExemplarExecute(array $arguments): void
{
    if (count($arguments) !== 10) {
        throw new InvalidArgumentException('The candidate execution inputs are incomplete.');
    }
    [, , $autoload, $coreSource, $hostRoot, $consumerPath, $fixturePath, $manifestPath, $blobsPath, $observationPath] = $arguments;
    $loader = require $autoload;
    if (! $loader instanceof ClassLoader || interface_exists(BlueprintDefinition::class, false)) {
        throw new RuntimeException('The candidate autoloader did not start with an unloaded Core BlueprintDefinition.');
    }
    $blobs = json_decode((string) file_get_contents($blobsPath), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($blobs)) {
        throw new RuntimeException('The selected Core blob list is malformed.');
    }
    $manifest = draftExemplarManifest((string) file_get_contents($manifestPath));
    draftExemplarSelectCoreLoader($loader, $autoload, $coreSource);
    draftExemplarAssertPublicApi($coreSource, $blobs, $manifest);

    ob_start();
    $fixture = require $fixturePath;
    if (! is_array($fixture) || array_keys($fixture) !== ['operator_class', 'before_migrate', 'before_blueprints', 'seed']
        || ! is_string($fixture['operator_class']) || ! is_subclass_of($fixture['operator_class'], Authenticatable::class)
        || ! $fixture['before_migrate'] instanceof Closure || ! $fixture['before_blueprints'] instanceof Closure
        || ! $fixture['seed'] instanceof Closure) {
        throw new RuntimeException('The candidate fixture did not return the reviewed host phases.');
    }
    $consumer = require $consumerPath;
    if (! $consumer instanceof Closure || ! is_subclass_of(ConsumerDraftProvider::class, ServiceProvider::class)) {
        throw new RuntimeException('The retained authored consumer did not return its provider and check function.');
    }
    draftExemplarAssertLoadedCore($coreSource, $blobs);
    $console = draftExemplarBootHost($hostRoot, $autoload, $fixture['operator_class']);
    Role::query();
    Entry::query();
    $gateState = draftExemplarGateState();
    draftExemplarAssertHostServices($gateState);
    $hostState = draftExemplarHostMutationState();
    ($fixture['before_migrate'])();
    draftExemplarAssertHostMutations($hostState);
    draftExemplarAssertHostServices($gateState);
    if ($console->call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Could not migrate the disposable SQLite host.');
    }
    $hostState = draftExemplarHostMutationState();
    ($fixture['before_blueprints'])();
    draftExemplarAssertHostMutations($hostState);
    draftExemplarAssertHostServices($gateState);
    $collisionBefore = null;
    $collisionAfter = null;
    $apply = static function () use ($console, &$collisionBefore, &$collisionAfter): void {
        $definition = new ConsumerDraftBlueprint;
        foreach (['marketing-site', 'dam', $definition->handle()] as $handle) {
            $exit = $console->call('kitsune:blueprint', [
                'action' => 'apply', '--org' => 'studio', '--site' => 'authoring', 'handle' => $handle,
            ]);
            if ($exit !== 0) {
                throw new RuntimeException('Could not apply the '.$handle.' blueprint. '.trim($console->output()));
            }
            if ($handle === 'dam' && $collisionBefore === null) {
                $collisionBefore = DB::table('roles')->where('handle', 'dam_viewer')->value('name');
            }
            if ($handle === $definition->handle() && $collisionAfter === null) {
                $collisionAfter = DB::table('roles')->where('handle', 'dam_viewer')->value('name');
            }
        }
    };
    $apply();
    draftExemplarAssertHostServices($gateState);
    $hostState = draftExemplarHostMutationState();
    $world = draftExemplarWorld(($fixture['seed'])($hostRoot), $fixture['operator_class'], $apply,
        $collisionBefore, $collisionAfter);
    draftExemplarAssertHostMutations($hostState);
    draftExemplarAssertHostServices($gateState);
    draftExemplarAssertPublicApi($coreSource, $blobs, $manifest);
    draftExemplarAssertLoadedCore($coreSource, $blobs);
    $hostState = draftExemplarHostMutationState();
    $consumer($world);
    draftExemplarAssertHostMutations($hostState);
    draftExemplarAssertHostServices($gateState);
    draftExemplarAssertPublicApi($coreSource, $blobs, $manifest);
    draftExemplarAssertLoadedCore($coreSource, $blobs);
    $email = DB::table('users')->where('id', $world['librarian']->getAuthIdentifier())->value('email');
    if (! is_string($email) || $email === '' || file_put_contents($observationPath, $email) === false) {
        throw new RuntimeException('The checker could not observe the candidate fixture account.');
    }
    if (ob_get_clean() !== '') {
        throw new RuntimeException('The fixture or consumer emitted output outside the checker report.');
    }
}

function draftExemplarRunGit(string $root, array $arguments): string
{
    $process = new Process(['git', '-C', $root, ...$arguments], timeout: 30);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('Could not read the exact candidate Git tree. '.trim($process->getErrorOutput()));
    }

    return $process->getOutput();
}

function draftExemplarTree(string $root, string $tree): string
{
    if (preg_match('/\A[0-9a-f]{40}\z/', $tree) !== 1
        || trim(draftExemplarRunGit($root, ['rev-parse', '--verify', $tree.'^{tree}'])) !== $tree) {
        throw new InvalidArgumentException('Expected an exact 40-character Git source tree.');
    }

    return $tree;
}

function draftExemplarTreeFile(string $root, string $tree, string $path): string
{
    return draftExemplarRunGit($root, ['show', $tree.':'.$path]);
}

/** @return array{probe:string, consumer_sha256:string, allowed_core_types:list<string>, named_arguments:array<string, list<string>>, cross_probe_member:string} */
function draftExemplarManifest(string $bytes): array
{
    $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($manifest) || ($manifest['probe'] ?? null) !== 'site-drafts'
        || ! is_string($manifest['consumer_sha256'] ?? null)
        || preg_match('/\A[0-9a-f]{64}\z/', $manifest['consumer_sha256']) !== 1
        || ! is_array($manifest['allowed_core_types'] ?? null)
        || ! is_array($manifest['named_arguments'] ?? null)
        || ($manifest['cross_probe_member'] ?? null) !== BlueprintDefinition::class.'::version') {
        throw new InvalidArgumentException('The retained consumer manifest is malformed.');
    }

    return $manifest;
}

function draftExemplarAuditConsumer(string $bytes, array $manifest): void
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
        if (str_starts_with($type, 'Kitsune\\Core\\')) {
            throw new RuntimeException('The authored consumer calls an unselected Core method: '.$type.'::'.$call->name->toString().'.');
        }
    }
    foreach ($finder->findInstanceOf($ast, Node\Expr\ClassConstFetch::class) as $fetch) {
        if (! $fetch->class instanceof Node\Name || ! $fetch->name instanceof Node\Identifier) {
            continue;
        }
        $resolved = $fetch->class->getAttribute('resolvedName');
        $type = $resolved instanceof Node\Name ? $resolved->toString() : $fetch->class->toString();
        $name = $fetch->name->toString();
        if (str_starts_with($type, 'Kitsune\\Core\\')
            && ! ($name === 'class' && in_array($type, $manifest['allowed_core_types'], true))
            && ! ($type === OnCollision::class && in_array($name, ['Fail', 'Skip'], true))) {
            throw new RuntimeException('The authored consumer reads an unselected Core constant or case.');
        }
    }
}

function draftExemplarBlobId(string $bytes): string
{
    return sha1('blob '.strlen($bytes)."\0".$bytes);
}

function draftExemplarSelectCoreLoader(ClassLoader $loader, string $autoload, string $coreSource): void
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

function draftExemplarAssertPublicApi(string $coreSource, array $blobs, array $manifest): void
{
    $authorTypes = [BlueprintDefinition::class, BlueprintRegistrar::class, EntryTypeDeclaration::class,
        FieldDeclaration::class, RoleDeclaration::class, OnCollision::class, SiteDraftFields::class,
        SiteDraftSnapshot::class, SiteDraftWriter::class];
    if ($manifest['allowed_core_types'] !== $authorTypes) {
        throw new RuntimeException('The reviewed author type list changed.');
    }
    foreach ([...$authorTypes, Entry::class, EntryType::class, Org::class, Role::class, Site::class, Context::class] as $type) {
        if (! class_exists($type) && ! interface_exists($type) && ! enum_exists($type)) {
            throw new RuntimeException('The selected candidate Core lacks '.$type.'.');
        }
        draftExemplarAssertCoreLoaded($type, $coreSource, $blobs);
    }
    $members = [
        BlueprintRegistrar::class.'::register', EntryTypeDeclaration::class.'::__construct',
        FieldDeclaration::class.'::__construct', RoleDeclaration::class.'::__construct',
        SiteDraftFields::class.'::describe', SiteDraftFields::class.'::validate',
        SiteDraftWriter::class.'::save', SiteDraftSnapshot::class.'::read',
    ];
    if (array_keys($manifest['named_arguments']) !== $members) {
        throw new RuntimeException('The reviewed author member list changed.');
    }
    foreach ($manifest['named_arguments'] as $member => $parameters) {
        [$type, $name] = explode('::', $member, 2);
        try {
            $method = new ReflectionMethod($type, $name);
        } catch (ReflectionException) {
            throw new RuntimeException('The selected candidate Core lacks retained member '.$member.'.');
        }
        if (! $method->isPublic() || $method->getDeclaringClass()->getName() !== $type
            || array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $method->getParameters()) !== $parameters) {
            throw new RuntimeException('The retained member or its named arguments changed: '.$member.'.');
        }
    }
    foreach (['handle', 'version', 'entryTypes', 'roles'] as $name) {
        if (! (new ReflectionMethod(BlueprintDefinition::class, $name))->isPublic()) {
            throw new RuntimeException('The authored BlueprintDefinition method changed: '.$name.'.');
        }
    }
    $fields = new ReflectionProperty(EntryTypeDeclaration::class, 'fields');
    if (! $fields->isPublic() || $fields->getDeclaringClass()->getName() !== EntryTypeDeclaration::class
        || array_map(static fn (OnCollision $case): string => $case->name, OnCollision::cases()) !== ['Fail', 'Skip']) {
        throw new RuntimeException('The authored declaration property or collision cases changed.');
    }
}

function draftExemplarAssertCoreLoaded(string $type, string $coreSource, array $blobs): void
{
    $file = realpath((string) (new ReflectionClass($type))->getFileName());
    if ($file === false || ! str_starts_with($file, $coreSource.'/')) {
        throw new RuntimeException('A Core type loaded outside the selected candidate source: '.$type.'.');
    }
    $relative = 'src/'.substr($file, strlen($coreSource) + 1);
    if (! isset($blobs[$relative]) || draftExemplarBlobId((string) file_get_contents($file)) !== $blobs[$relative]) {
        throw new RuntimeException('A loaded Core type differs from the selected candidate tree: '.$type.'.');
    }
}

function draftExemplarAssertLoadedCore(string $coreSource, array $blobs): void
{
    foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $type) {
        if (str_starts_with($type, 'Kitsune\\Core\\') && ! str_starts_with($type, 'Kitsune\\Core\\Tests\\')) {
            draftExemplarAssertCoreLoaded($type, $coreSource, $blobs);
        }
    }
}

function draftExemplarBootHost(string $hostRoot, string $autoload, string $operatorClass): Kernel
{
    $environment = ['COMPOSER_VENDOR_DIR' => dirname($autoload), 'KITSUNE_RELEASE_REQUIRE_MODULES' => '0'];
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        $environment['APP_'.$cache.'_CACHE'] = $hostRoot.'/bootstrap/cache/'.strtolower($cache).'.php';
    }
    foreach ($environment as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }
    $app = Application::configure(basePath: $hostRoot)->withProviders([ConsumerDraftProvider::class])
        ->withMiddleware()->withExceptions()->create();
    $app->useStoragePath($hostRoot.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($hostRoot, $operatorClass): void {
        $database = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        $app['config']->set([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'auth.providers.users.model' => $operatorClass,
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => $database,
            'hashing.bcrypt.rounds' => 4,
            'logging.default' => 'single',
            'filesystems.disks.kitsune-private' => [
                'driver' => 'local', 'root' => $hostRoot.'/storage/app/fixture-assets', 'throw' => true,
            ],
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $hostRoot.'/storage/framework/views',
        ]);
    });
    $console = $app->make(Kernel::class);
    $console->bootstrap();

    return $console;
}

/** @return array<string, mixed> */
function draftExemplarGateState(): array
{
    $gate = Gate::getFacadeRoot();
    if (get_debug_type($gate) !== AccessGate::class) {
        throw new RuntimeException('The candidate fixture replaced the real Laravel Gate.');
    }
    $state = ['object' => $gate];
    foreach (['abilities', 'policies', 'beforeCallbacks', 'afterCallbacks', 'stringCallbacks',
        'guessPolicyNamesUsingCallback', 'defaultDenialResponse'] as $property) {
        $state[$property] = (new ReflectionProperty(AccessGate::class, $property))->getValue($gate);
    }

    return $state;
}

/** @return array<string, mixed> */
function draftExemplarHostMutationState(): array
{
    $events = app('events');
    $validator = app('validator');
    $container = app();
    if (get_debug_type($events) !== Dispatcher::class || get_debug_type($validator) !== ValidationFactory::class) {
        throw new RuntimeException('The candidate fixture replaced the real event dispatcher or validator.');
    }
    $listeners = [];
    foreach ($events->getRawListeners() as $name => $callbacks) {
        if (str_ends_with($name, ': '.Role::class) || str_ends_with($name, ': '.Entry::class)) {
            $listeners[$name] = $callbacks;
        }
    }
    $state = [
        'events' => $events,
        'listeners' => $listeners,
        'wildcards' => (new ReflectionProperty(Dispatcher::class, 'wildcards'))->getValue($events),
        'role_scopes' => (new Role)->getGlobalScopes(),
        'entry_scopes' => (new Entry)->getGlobalScopes(),
        'validator' => $validator,
        'container' => $container,
    ];
    foreach (['extensions', 'implicitExtensions', 'dependentExtensions', 'replacers', 'resolver'] as $property) {
        $state['validator_'.$property] = (new ReflectionProperty(ValidationFactory::class, $property))->getValue($validator);
    }
    foreach (['bindings', 'instances', 'extenders', 'reboundCallbacks', 'globalBeforeResolvingCallbacks',
        'globalResolvingCallbacks', 'globalAfterResolvingCallbacks', 'beforeResolvingCallbacks',
        'resolvingCallbacks', 'afterResolvingCallbacks', 'afterResolvingAttributeCallbacks'] as $property) {
        $state['container_'.$property] = (new ReflectionProperty(Container::class, $property))->getValue($container);
    }

    return $state;
}

/** @param array<string, mixed> $before */
function draftExemplarAssertHostMutations(array $before): void
{
    $after = draftExemplarHostMutationState();
    foreach ($before as $key => $value) {
        if ($key === 'container_instances') {
            foreach ($value as $name => $instance) {
                if (! array_key_exists($name, $after[$key]) || $after[$key][$name] !== $instance) {
                    throw new RuntimeException('The candidate fixture replaced an existing host service instance.');
                }
            }

            continue;
        }
        if ($after[$key] !== $value) {
            throw new RuntimeException('The candidate fixture changed host event, validation, or container hooks: '.$key.'.');
        }
    }
}

/** @param array<string, mixed> $gateState */
function draftExemplarAssertHostServices(array $gateState): void
{
    foreach ([BlueprintRegistrar::class, SiteDraftAccess::class, SiteDraftFields::class,
        SiteDraftWriter::class, SiteDraftSnapshot::class, EntryRelationResolver::class,
        EntryRelationWriter::class] as $type) {
        if (get_debug_type(app($type)) !== $type) {
            throw new RuntimeException('The candidate fixture replaced a real Core draft service: '.$type.'.');
        }
    }
    if (draftExemplarGateState() !== $gateState) {
        throw new RuntimeException('The candidate fixture changed Laravel Gate callbacks or policies.');
    }
}

/** @return array{site_id:int, sibling_id:int, asset_id:int, actor:Authenticatable, librarian:Authenticatable, activate:Closure, reapply:Closure, collision_before:string, collision_after:string} */
function draftExemplarWorld(mixed $fixture, string $operatorClass, Closure $apply, mixed $collisionBefore, mixed $collisionAfter): array
{
    if (! is_string($collisionBefore) || $collisionBefore === ''
        || ! is_string($collisionAfter) || $collisionAfter === '') {
        throw new RuntimeException('The checker did not observe the DAM role around authored blueprint application.');
    }
    if (! is_array($fixture) || array_keys($fixture) !== ['org', 'site', 'sibling', 'actor', 'librarian', 'asset']) {
        throw new RuntimeException('The candidate fixture returned an undeclared result instead of draft host inputs.');
    }
    ['org' => $org, 'site' => $site, 'sibling' => $sibling, 'actor' => $actor,
        'librarian' => $librarian, 'asset' => $asset] = $fixture;
    if (get_debug_type($org) !== Org::class || get_debug_type($site) !== Site::class
        || get_debug_type($sibling) !== Site::class || get_debug_type($asset) !== Entry::class
        || get_debug_type($actor) !== $operatorClass || get_debug_type($librarian) !== $operatorClass) {
        throw new RuntimeException('The candidate fixture did not supply exact Core and host model identities.');
    }
    foreach ([$org, $site, $sibling, $actor, $librarian, $asset] as $model) {
        if (! $model->exists || ! is_int($model->getKey())) {
            throw new RuntimeException('The candidate fixture supplied an unpersisted model identity.');
        }
    }
    if ($site->id === $sibling->id || $actor->id === $librarian->id
        || $site->org_id !== $org->id || $sibling->org_id !== $org->id
        || $site->handle !== 'authoring' || $sibling->handle !== 'reading-room'
        || $asset->site_id !== $site->id) {
        throw new RuntimeException('The candidate fixture supplied incorrect Site, actor, or asset relationships.');
    }
    $lessonTypeId = DB::table('entry_types')->where('handle', 'studio_lesson')->value('id');
    $readingTypeId = DB::table('entry_types')->where('handle', 'studio_reading')->value('id');
    $assetTypeId = DB::table('entry_types')->where('handle', 'asset')->value('id');
    if (! is_int($lessonTypeId) || ! is_int($readingTypeId) || ! is_int($assetTypeId)
        || DB::table('orgs')->count() !== 1 || DB::table('sites')->count() !== 2
        || DB::table('users')->count() !== 2 || DB::table('org_user')->count() !== 2
        || DB::table('site_user')->count() !== 3 || DB::table('role_user')->count() !== 3
        || DB::table('orgs')->where('id', $org->id)->where('slug', 'studio')->count() !== 1
        || DB::table('sites')->where('id', $site->id)->where('org_id', $org->id)->where('handle', 'authoring')->count() !== 1
        || DB::table('sites')->where('id', $sibling->id)->where('org_id', $org->id)->where('handle', 'reading-room')->count() !== 1
        || DB::table('entries')->whereIn('entry_type_id', [$lessonTypeId, $readingTypeId])->count() !== 0
        || DB::table('entries')->where('id', $asset->id)->where('site_id', $site->id)->where('entry_type_id', $assetTypeId)->count() !== 1) {
        throw new RuntimeException('The candidate fixture supplied masked or incomplete draft host rows.');
    }
    foreach ([[$org->id, $actor->id], [$org->id, $librarian->id]] as [$orgId, $userId]) {
        if (DB::table('org_user')->where('org_id', $orgId)->where('user_id', $userId)->count() !== 1) {
            throw new RuntimeException('The candidate fixture supplied incorrect Org memberships.');
        }
    }
    foreach ([[$site->id, $actor->id], [$sibling->id, $actor->id], [$site->id, $librarian->id]] as [$siteId, $userId]) {
        if (DB::table('site_user')->where('site_id', $siteId)->where('user_id', $userId)->count() !== 1) {
            throw new RuntimeException('The candidate fixture supplied incorrect Site memberships.');
        }
    }
    foreach ([[$actor->id, ['dam_viewer', 'studio_author']], [$librarian->id, ['dam_contributor']]] as [$userId, $expected]) {
        $actual = DB::table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $userId)->orderBy('roles.handle')->pluck('roles.handle')->all();
        if ($actual !== $expected) {
            throw new RuntimeException('The candidate fixture supplied incorrect draft actor roles.');
        }
    }
    if (get_debug_type(app('validator')) !== ValidationFactory::class
        || Validator::getFacadeRoot() !== app('validator')) {
        throw new RuntimeException('The candidate fixture replaced the real Laravel validator.');
    }
    $context = app(Context::class);
    if (get_debug_type($context) !== Context::class) {
        throw new RuntimeException('The candidate fixture replaced the real Core context.');
    }
    $context->forget();
    $org = Org::query()->findOrFail($org->id);
    $context->setOrg($org);
    $site = Site::query()->findOrFail($site->id);
    $sibling = Site::query()->findOrFail($sibling->id);
    $actor = $operatorClass::query()->findOrFail($actor->id);
    $librarian = $operatorClass::query()->findOrFail($librarian->id);
    $context->setSite($site);
    $asset = Entry::query()->findOrFail($asset->id);
    if (! $asset->mediaFile()->exists()) {
        throw new RuntimeException('The candidate fixture did not retain a real DAM asset.');
    }
    $activate = static function (string $case) use ($context, $site, $sibling, $actor, $librarian): void {
        try {
            match ($case) {
                'author' => [$context->setSite($site), Auth::guard('web')->setUser($actor)],
                'librarian' => [$context->setSite($site), Auth::guard('web')->setUser($librarian)],
                'sibling' => [$context->setSite($sibling), Auth::guard('web')->setUser($actor)],
                default => throw new InvalidArgumentException('Unknown retained draft host case.'),
            };
        } catch (Throwable $error) {
            throw new RuntimeException('The checker could not activate the reviewed draft host case.', previous: $error);
        }
    };
    $activate('author');

    return [
        'site_id' => $site->id,
        'sibling_id' => $sibling->id,
        'asset_id' => $asset->id,
        'actor' => $actor,
        'librarian' => $librarian,
        'activate' => $activate,
        'reapply' => $apply,
        'collision_before' => $collisionBefore,
        'collision_after' => $collisionAfter,
    ];
}

/** @return array{tree:string, blobs:array<string, string>} */
function draftExemplarVerifyCorePackage(string $root, string $tree, string $corePackage): array
{
    $rows = explode("\0", draftExemplarRunGit($root, ['ls-tree', '-rz', $tree, '--', 'packages/core']));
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
        if (is_link($file) || ! is_file($file) || draftExemplarBlobId((string) file_get_contents($file)) !== $parts[1]) {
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
        'tree' => trim(draftExemplarRunGit($root, ['rev-parse', '--verify', $tree.':packages/core'])),
        'blobs' => $sourceBlobs,
    ];
}
