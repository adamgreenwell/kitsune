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
