<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint as SchemaTable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Kitsune\Core\Blueprints\BlueprintDefinition;
use Kitsune\Core\Blueprints\BlueprintRegistrar;
use Kitsune\Core\Blueprints\Declarations\EntryTypeDeclaration;
use Kitsune\Core\Blueprints\Declarations\FieldDeclaration;
use Kitsune\Core\Blueprints\Declarations\RoleDeclaration;
use Kitsune\Core\Content\SiteDraftFields;
use Kitsune\Core\Content\SiteDraftSnapshot;
use Kitsune\Core\Content\SiteDraftWriter;
use Kitsune\Core\Media\MediaLibrary;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Role;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Concerns\EnforcesScope;
use Kitsune\Core\Tenancy\Context;

requireCandidateDraftProbeAutoload($argv[1] ?? '');

#[OrgScopedThroughPivot(table: 'org_user', foreignKey: 'user_id')]
final class DraftProbeOperator extends Authenticatable
{
    use EnforcesScope;

    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;
}

final class DraftProbeBlueprint implements BlueprintDefinition
{
    public function handle(): string
    {
        return 'studio-learning';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function entryTypes(): array
    {
        return [
            new EntryTypeDeclaration('studio_reading', 'Reading', 'Readings'),
            new EntryTypeDeclaration('studio_lesson', 'Lesson', 'Lessons', [
                new FieldDeclaration('summary', 'text', 'Summary', 'none', settings: ['maxLength' => 30], isRequired: true),
                new FieldDeclaration('readings', 'relation', 'Readings', 'none', cardinality: 2, settings: ['targetTypes' => ['studio_reading']]),
                new FieldDeclaration('handout', 'relation', 'Handout', 'none', settings: ['targetTypes' => ['asset']]),
            ]),
        ];
    }

    public function roles(): array
    {
        return [
            new RoleDeclaration('studio_author', 'Studio author', [
                'studio_lesson' => ['create', 'update', 'view'],
                'studio_reading' => ['create', 'update', 'view'],
            ]),
        ];
    }
}

final class DraftProbeProvider extends ServiceProvider
{
    public function boot(BlueprintRegistrar $registrar): void
    {
        $registrar->register(new DraftProbeBlueprint);
    }
}

$root = sys_get_temp_dir().'/kitsune-draft-probe-'.bin2hex(random_bytes(12));
$files = new Filesystem;
$exitCode = 0;

try {
    foreach (['bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        $files->ensureDirectoryExists($root.'/'.$directory);
    }
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        setDraftProbeEnvironment("APP_{$cache}_CACHE", $root.'/bootstrap/cache/'.strtolower($cache).'.php');
    }
    $app = Application::configure(basePath: $root)->withProviders([DraftProbeProvider::class])
        ->withMiddleware()
        ->withExceptions()
        ->create();
    $app->useStoragePath($root.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($root): void {
        $app['config']->set([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'auth.providers.users.model' => DraftProbeOperator::class,
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'hashing.bcrypt.rounds' => 4,
            'logging.default' => 'single',
            'filesystems.disks.kitsune-private' => ['driver' => 'local', 'root' => $root.'/storage/app/fixture-assets', 'throw' => true],
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $root.'/storage/framework/views',
        ]);
    });
    $console = $app->make(Kernel::class);
    $console->bootstrap();
    // A host owns its accounts. Provision only the columns the independent consumer needs.
    Schema::create('users', static function (SchemaTable $table): void {
        $table->id();
        $table->string('email')->unique();
        $table->string('password');
    });
    requireDraftProbeCondition($console->call('migrate', ['--force' => true]) === 0, 'Disposable migration failed.');

    foreach (['org', 'site', 'role'] as $scope) {
        Schema::create($scope.'_user', static function (SchemaTable $table) use ($scope): void {
            $scopeKey = $scope.'_id';
            $table->foreignId($scopeKey)->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary([$scopeKey, 'user_id']);
        });
    }

    $blueprint = new DraftProbeBlueprint;
    $arguments = ['action' => 'apply', '--org' => 'studio', '--site' => 'authoring'];
    // Exercise composition with the built-in CMS and DAM on the same Site.
    $handles = ['marketing-site', 'dam', $blueprint->handle()];
    $apply = static function (array $handles) use ($console, $arguments): void {
        foreach ($handles as $handle) {
            $exit = $console->call('kitsune:blueprint', $arguments + ['handle' => $handle]);
            requireDraftProbeCondition($exit === 0, 'Could not apply the '.$handle.' blueprint. '.trim($console->output()));
        }
    };
    $apply($handles);

    $context = $app->make(Context::class);
    $org = Org::query()->where('slug', 'studio')->sole();
    $context->setOrg($org);
    $site = Site::query()->where('handle', 'authoring')->sole();
    $sibling = Site::create(['slug' => 'reading-room', 'handle' => 'reading-room', 'name' => 'Reading room']);
    $context->setSite($site);
    requireDraftProbeCondition(EntryType::query()->where('handle', 'page')->exists(), 'The CMS blueprint was not applied.');
    requireDraftProbeCondition(EntryType::query()->where('handle', 'asset')->where('is_media', true)->exists(), 'The DAM blueprint was not applied.');

    $actor = DraftProbeOperator::create(['email' => 'author@example.test', 'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT)]);
    DB::table('org_user')->insert(['org_id' => $org->id, 'user_id' => $actor->id]);
    DB::table('site_user')->insert([
        ['site_id' => $site->id, 'user_id' => $actor->id],
        ['site_id' => $sibling->id, 'user_id' => $actor->id],
    ]);
    Role::query()->where('handle', 'studio_author')->sole()->assignTo($actor->id);
    Role::query()->where('handle', 'dam_viewer')->sole()->assignTo($actor->id);
    Auth::guard('web')->setUser($actor);
    $image = $root.'/handout.png';
    file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWQAAAAASUVORK5CYII=', true));
    $librarian = DraftProbeOperator::create(['email' => 'librarian@example.test', 'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT)]);
    DB::table('org_user')->insert(['org_id' => $org->id, 'user_id' => $librarian->id]);
    DB::table('site_user')->insert(['site_id' => $site->id, 'user_id' => $librarian->id]);
    Role::query()->where('handle', 'dam_contributor')->sole()->assignTo($librarian->id);
    Auth::guard('web')->setUser($librarian);
    $asset = MediaLibrary::store($image, 'handout.png', EntryType::query()->where('handle', 'asset')->sole(), siteOnly: true);
    Auth::guard('web')->setUser($actor);
    requireDraftProbeCondition($asset->site_id === $site->id && $asset->mediaFile()->exists(), 'DAM asset did not store for the Site.');

    $fields = $app->make(SiteDraftFields::class);
    $writer = $app->make(SiteDraftWriter::class);
    $snapshot = $app->make(SiteDraftSnapshot::class);
    $writeReading = static function (string $title) use ($fields, $writer, $actor, $site): int {
        $schema = $fields->describe($site->id, 'studio_reading', $actor);
        $result = $writer->save($site->id, 'studio_reading', $actor, $schema['fingerprint'], ['title' => $title]);
        requireDraftProbeCondition($result['errors'] === [] && is_int($result['id']), 'Could not create an independent reading draft.');

        return $result['id'];
    };
    $first = $writeReading('First reading');
    $second = $writeReading('Second reading');

    $reviewed = $fields->describe($site->id, 'studio_lesson', $actor, $blueprint->entryTypes()[1]->fields);
    $summary = $reviewed['fields']['summary'];
    $readings = $reviewed['fields']['readings'];
    requireDraftProbeCondition($reviewed['matches'] === true
        && $summary['type'] === 'text' && $summary['cardinality'] === 1 && $summary['required'] === true && $summary['inline'] === true
        && $readings['type'] === 'relation' && $readings['cardinality'] === 2 && $readings['required'] === false && $readings['inline'] === false,
        'The host lesson does not match its reviewed fields.');

    $validated = $fields->validate($site->id, 'studio_lesson', $actor, $reviewed['fingerprint'], ['summary' => 'Independent authoring']);
    requireDraftProbeCondition($validated['values']['summary'] === 'Independent authoring' && $validated['errors'] === [],
        'The inline field did not round-trip.');
    $missing = $fields->validate($site->id, 'studio_lesson', $actor, $reviewed['fingerprint'], []);
    requireDraftProbeCondition(isset($missing['errors']['values.summary']), 'The required summary was accepted empty.');

    $input = [
        'title' => 'Independent lesson', 'slug' => 'lesson',
        'values' => $validated['values'] + ['readings' => [$second, $first], 'handout' => [$asset->id]],
    ];
    $save = $writer->save($site->id, 'studio_lesson', $actor, $reviewed['fingerprint'], $input);
    requireDraftProbeCondition($save['errors'] === [] && is_int($save['id']) && is_int($save['revision']), 'The lesson draft did not save.');
    $read = static fn () => $snapshot->read($site->id, 'studio_lesson', $actor, $save['id'], ['readings', 'handout']);
    $created = $read();
    requireDraftProbeCondition($created['id'] === $save['id'] && $created['title'] === 'Independent lesson'
        && $created['slug'] === 'lesson' && $created['status'] === 'draft' && $created['revision'] === $save['revision']
        && $created['values']['summary'] === 'Independent authoring' && $created['relations']['readings'] === [$second, $first]
        && $created['relations']['handout'] === [$asset->id],
        'The saved draft does not match the authored revision or relation order.');

    $update = $writer->save($site->id, 'studio_lesson', $actor, $reviewed['fingerprint'], [
        'title' => 'Revised lesson', 'values' => ['readings' => [$first, $second]],
    ], $save['id'], $save['revision']);
    requireDraftProbeCondition($update['errors'] === [] && is_int($update['revision']) && $update['revision'] !== $save['revision'],
        'The reviewed update did not produce a new revision.');
    $edited = $read();
    requireDraftProbeCondition($edited['title'] === 'Revised lesson' && $edited['revision'] === $update['revision']
        && $edited['id'] === $save['id'] && $edited['slug'] === 'lesson' && $edited['status'] === 'draft'
        && $edited['relations']['readings'] === [$first, $second] && $edited['values']['summary'] === 'Independent authoring',
        'The partial edit did not retain the lesson identity, summary and ordered relations.');
    requireDraftProbeCondition($edited['relations']['handout'] === [$asset->id], 'The partial edit dropped the DAM asset link.');
    $staleRejected = false;
    try {
        $writer->save($site->id, 'studio_lesson', $actor, $reviewed['fingerprint'], ['title' => 'Stale edit'], $save['id'], $save['revision']);
    } catch (DomainException) {
        $staleRejected = true;
    }
    requireDraftProbeCondition($staleRejected && $read() === $edited, 'The stale editor changed the saved revision.');

    $context->setSite($sibling);
    $siblingSchema = $fields->describe($sibling->id, 'studio_lesson', $actor);
    $separate = $writer->save($sibling->id, 'studio_lesson', $actor, $siblingSchema['fingerprint'], [
        'title' => 'Reading room lesson', 'slug' => 'lesson', 'values' => ['summary' => 'Separate Site'],
    ]);
    requireDraftProbeCondition($separate['errors'] === [] && is_int($separate['id']) && $separate['id'] !== $save['id'],
        'The sibling Site could not use the same declared lesson type and slug.');
    $context->setSite($site);
    requireDraftProbeCondition($read() === $edited, 'The independent Site write changed the original lesson.');

    $apply($handles);
    $context->setOrg($org);
    $context->setSite($site);
    requireDraftProbeCondition($read() === $edited, 'Reapplying the blueprints changed the retained lesson.');

    echo "compatible\n";
} catch (Throwable $error) {
    fwrite(STDERR, sprintf("%s: %s (%s:%d)\n", $error::class, $error->getMessage(), $error->getFile(), $error->getLine()));
    $exitCode = 1;
} finally {
    $files->deleteDirectory($root);
}

exit($exitCode);

function requireCandidateDraftProbeAutoload(string $path): void
{
    $autoload = realpath($path);
    if ($autoload === false || ! is_file($autoload)) {
        fwrite(STDERR, "Expected the trusted candidate vendor/autoload.php file.\n");
        exit(1);
    }

    require $autoload;
    setDraftProbeEnvironment('COMPOSER_VENDOR_DIR', dirname($autoload));
}

function setDraftProbeEnvironment(string $key, string $value): void
{
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}

function requireDraftProbeCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
