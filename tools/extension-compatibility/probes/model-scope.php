<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Attributes\OrgScoped;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Attributes\SiteScoped;
use Kitsune\Core\Tenancy\Attributes\Unscoped;
use Kitsune\Core\Tenancy\Concerns\EnforcesScope;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Validation\Rule;

$root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/kitsune-model-scope-'.bin2hex(random_bytes(12));
$exitCode = 0;
try {
    $autoload = realpath($argv[1] ?? '');
    requireModelScopeCondition($autoload !== false && is_file($autoload), 'Expected the trusted candidate vendor/autoload.php file.');
    require $autoload;

    #[SiteScoped]
    final class FixtureLesson extends Model
    {
        use EnforcesScope;

        protected $fillable = ['slug'];

        public $timestamps = false;
    }

    #[OrgScoped]
    final class FixtureLibrary extends Model
    {
        use EnforcesScope;

        protected $fillable = ['slug'];

        public $timestamps = false;
    }

    #[OrgScopedThroughPivot(table: 'fixture_org_collaborator', foreignKey: 'collaborator_id')]
    final class FixtureCollaborator extends Model
    {
        use EnforcesScope;

        protected $fillable = ['slug'];

        public $timestamps = false;
    }

    #[Unscoped]
    final class FixtureFormat extends Model
    {
        use EnforcesScope;

        protected $fillable = ['slug'];

        public $timestamps = false;
    }

    $files = new Filesystem;
    $files->makeDirectory($root, 0700);
    foreach (['bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        $files->ensureDirectoryExists($root.'/'.$directory);
    }
    $environment = ['COMPOSER_VENDOR_DIR' => dirname($autoload), 'KITSUNE_RELEASE_REQUIRE_MODULES' => '0'];
    foreach (['CONFIG', 'EVENTS', 'PACKAGES', 'ROUTES', 'SERVICES'] as $cache) {
        $environment['APP_'.$cache.'_CACHE'] = $root.'/bootstrap/cache/'.strtolower($cache).'.php';
    }
    foreach ($environment as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }

    $app = Application::configure(basePath: $root)->withMiddleware()->withExceptions()->create();
    $app->useStoragePath($root.'/storage');
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($root): void {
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
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $root.'/storage/framework/views',
        ]);
    });

    requireModelScopeCondition($app->make(Kernel::class)->call('migrate', ['--force' => true]) === 0,
        'Could not migrate the disposable SQLite host.');
    exerciseScopedFixture($app->make(Context::class));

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

function exerciseScopedFixture(Context $context): void
{
    Schema::create('fixture_lessons', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('site_id')->constrained('sites');
        $table->foreignId('org_id')->constrained('orgs');
        $table->string('slug');
        $table->unique(['site_id', 'slug']);
    });
    Schema::create('fixture_libraries', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('org_id')->constrained('orgs');
        $table->string('slug');
        $table->unique(['org_id', 'slug']);
    });
    Schema::create('fixture_collaborators', static function (Blueprint $table): void {
        $table->id();
        $table->string('slug')->unique();
    });
    Schema::create('fixture_org_collaborator', static function (Blueprint $table): void {
        $table->foreignId('org_id')->constrained('orgs');
        $table->foreignId('collaborator_id')->constrained('fixture_collaborators');
        $table->primary(['org_id', 'collaborator_id']);
    });
    Schema::create('fixture_formats', static function (Blueprint $table): void {
        $table->id();
        $table->string('slug')->unique();
    });

    $harbor = Org::create(['name' => 'Harbor', 'slug' => 'harbor']);
    $studio = Org::create(['name' => 'Studio', 'slug' => 'studio']);
    $site = static fn (string $handle): Site => Site::create(['name' => ucfirst($handle), 'slug' => $handle, 'handle' => $handle]);
    $context->setOrg(org: $harbor);
    $notes = $site('notes');
    $recordings = $site('recordings');
    $context->setOrg($studio);
    $lessons = $site('lessons');
    $context->forget();
    $format = FixtureFormat::create(['slug' => 'note']);
    $editor = FixtureCollaborator::create(['slug' => 'harbor-editor']);
    $instructor = FixtureCollaborator::create(['slug' => 'studio-instructor']);
    $librarian = FixtureCollaborator::create(['slug' => 'shared-librarian']);
    DB::table('fixture_org_collaborator')->insert([
        ['org_id' => $harbor->id, 'collaborator_id' => $editor->id],
        ['org_id' => $studio->id, 'collaborator_id' => $instructor->id],
        ['org_id' => $harbor->id, 'collaborator_id' => $librarian->id],
        ['org_id' => $studio->id, 'collaborator_id' => $librarian->id],
    ]);

    $context->setSite(site: $notes);
    $firstLibrary = FixtureLibrary::create(['slug' => 'reference']);
    $first = FixtureLesson::create(['slug' => 'handout']);
    $validSlug = static fn (string $slug, ?int $except = null, ?string $within = null): bool => Validator::make(
        ['slug' => $slug], ['slug' => [Rule::scopedUnique(
            model: FixtureLesson::class,
            column: 'slug',
            ignoreId: $except,
            using: $within === null ? null : static fn (Builder $query) => $query->where('slug', $within),
            normalise: static fn ($value) => strtolower($value),
        )]],
    )->passes();
    $validLesson = static fn (int $id): bool => Validator::make(['lesson' => $id], [
        'lesson' => [Rule::scopedExists(model: FixtureLesson::class, column: 'id', using: static fn (Builder $query) => $query->where('slug', 'handout'))],
    ])->passes();
    $collaborators = static fn (): array => FixtureCollaborator::query()->orderBy('id')->pluck('id')->all();
    requireModelScopeCondition(! $validSlug('HANDOUT') && $validSlug('HANDOUT', $first->id)
        && $validLesson($first->id), 'The first Site did not receive its reviewed validation behavior.');
    $appendix = FixtureLesson::create(['slug' => 'appendix']);
    requireModelScopeCondition($validSlug('HANDOUT', within: 'appendix') && ! $validSlug('APPENDIX', within: 'appendix')
        && ! $validLesson($appendix->id), 'The validators ignored a host lesson filter.');

    $context->setSite($recordings);
    requireModelScopeCondition($validSlug('HANDOUT') && FixtureLibrary::query()->sole()->id === $firstLibrary->id
        && $collaborators() === [$editor->id, $librarian->id] && FixtureFormat::query()->sole()->id === $format->id,
        'The sibling Site did not retain its independent lesson and Org-shared records.');
    requireModelScopeCondition(! $validLesson($first->id), 'A lesson from the previous Site still validated.');
    $second = FixtureLesson::create(['slug' => 'handout']);
    requireModelScopeCondition($second->org_id === $harbor->id && $second->site_id === $recordings->id
        && FixtureLesson::query()->sole()->id === $second->id && $validLesson($second->id)
        && ! $validSlug('handout'), 'The sibling did not validate its own saved lesson.');

    $context->setSite($lessons);
    requireModelScopeCondition($validSlug('handout') && FixtureLibrary::query()->count() === 0
        && $collaborators() === [$instructor->id, $librarian->id] && FixtureFormat::query()->sole()->id === $format->id,
        'The independent Org did not receive the intended records.');
    $third = FixtureLesson::create(['slug' => 'handout']);
    requireModelScopeCondition($third->org_id === $studio->id && $third->site_id === $lessons->id
        && FixtureLesson::query()->sole()->id === $third->id && $validLesson($third->id),
        'The independent Org did not validate its own lesson.');

    $context->setOrg($harbor);
    requireModelScopeCondition($context->orgId() === $harbor->id && $context->siteId() === null
        && FixtureLesson::query()->count() === 0 && FixtureLibrary::query()->sole()->id === $firstLibrary->id,
        'The Org-only view did not retain Org-owned records.');
    $context->forget();
    requireModelScopeCondition(FixtureLesson::query()->count() === 0 && FixtureLibrary::query()->count() === 0
        && FixtureCollaborator::query()->count() === 0 && FixtureFormat::query()->sole()->id === $format->id
        && ! $validLesson($first->id),
        'The bootstrap view did not retain global-only records.');
}

function requireModelScopeCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
