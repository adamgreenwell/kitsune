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
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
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

function draftExemplarCandidateLoader(mixed $loader): ClassLoader
{
    if (! $loader instanceof ClassLoader || interface_exists(BlueprintDefinition::class, false)) {
        throw new RuntimeException('The candidate autoloader did not start with an unloaded Core BlueprintDefinition.');
    }

    return $loader;
}

/**
 * The exact-tree rehearsal supplies Core blob IDs. The stock release probe
 * receives the installed autoloader after archive verification and checks
 * that every loaded Core type comes from that installation.
 *
 * @param  array<string, string>|null  $blobs
 */
function draftExemplarExecute(
    string $autoload,
    string $coreSource,
    string $hostRoot,
    string $consumerPath,
    string $fixturePath,
    array $manifest,
    ?array $blobs = null,
): string {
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
    if (! is_string($email) || $email === '') {
        throw new RuntimeException('The checker could not observe the candidate fixture account.');
    }
    if (ob_get_clean() !== '') {
        throw new RuntimeException('The fixture or consumer emitted output outside the checker report.');
    }

    return $email;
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

function draftExemplarBlobId(string $bytes): string
{
    return sha1('blob '.strlen($bytes)."\0".$bytes);
}

function draftExemplarAssertPublicApi(string $coreSource, ?array $blobs, array $manifest): void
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

function draftExemplarAssertCoreLoaded(string $type, string $coreSource, ?array $blobs): void
{
    $file = realpath((string) (new ReflectionClass($type))->getFileName());
    if ($file === false || ! str_starts_with($file, $coreSource.'/')) {
        throw new RuntimeException('A Core type loaded outside the selected candidate source: '.$type.'.');
    }
    if ($blobs !== null) {
        $relative = 'src/'.substr($file, strlen($coreSource) + 1);
        if (! isset($blobs[$relative]) || draftExemplarBlobId((string) file_get_contents($file)) !== $blobs[$relative]) {
            throw new RuntimeException('A loaded Core type differs from the selected candidate tree: '.$type.'.');
        }
    }
}

function draftExemplarAssertLoadedCore(string $coreSource, ?array $blobs): void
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

/** @return array{site_id:int, sibling_id:int, asset_id:int, actor:Authenticatable, librarian:Authenticatable, activate:Closure, reapply:Closure, collision_before:string, collision_after:string, followed_reading_id:int, reading_group:string, with_unavailable_reading:Closure} */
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
    ] + draftExemplarReadingTargets($site->org_id, $readingTypeId, $activate);
}

/** @return array{followed_reading_id:int, reading_group:string, with_unavailable_reading:Closure} */
function draftExemplarReadingTargets(int $orgId, int $readingTypeId, Closure $activate): array
{
    $group = (string) Str::uuid();
    $followed = Entry::create([
        'entry_type_id' => $readingTypeId, 'title' => 'Followed reading', 'translation_group' => $group,
    ]);
    $activate('sibling');
    $hidden = Entry::create(['entry_type_id' => $readingTypeId, 'title' => 'Unavailable reading']);
    $activate('author');

    // Recreate a retained link to a target outside the current Site.
    $withUnavailableReading = static function (int $draftId, int $pinId, Closure $check) use ($orgId, $hidden): void {
        $link = DB::table('entry_relations')->where('org_id', $orgId)->where('source_entry_id', $draftId)
            ->whereNull('target_group_id')->where('target_entry_id', $pinId)->sole(['id']);
        $row = DB::table('entry_relations')->where('org_id', $orgId)->where('id', $link->id);
        if ($row->update(['target_entry_id' => $hidden->id]) !== 1) {
            throw new RuntimeException('Could not set the unavailable reading target.');
        }
        try {
            $check();
        } finally {
            if ($row->where('target_entry_id', $hidden->id)->update(['target_entry_id' => $pinId]) !== 1) {
                throw new RuntimeException('The unavailable reading link changed during the snapshot checks.');
            }
        }
    };

    return [
        'followed_reading_id' => $followed->id,
        'reading_group' => $group,
        'with_unavailable_reading' => $withUnavailableReading,
    ];
}
