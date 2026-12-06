<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;

$root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/kitsune-site-batch-'.bin2hex(random_bytes(12));
$exitCode = 0;
try {
    $autoload = realpath($argv[1] ?? '');
    requireSiteBatchCondition($autoload !== false && is_file($autoload), 'Expected the trusted candidate vendor/autoload.php file.');
    require $autoload;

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

    $app = Application::configure(basePath: $root)->withRouting(using: static function (): void {
        Route::fallback(static fn (Context $context): JsonResponse => response()->json(['site' => $context->siteId()]))
            ->middleware(ResolveSiteFromRequest::class);
    })
        ->withMiddleware()
        ->withExceptions()
        ->create();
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
            'database.connections.other_site_batch' => $database,
            'logging.default' => 'single',
            'queue.default' => 'sync',
            'session.driver' => 'array',
            'view.compiled' => $root.'/storage/framework/views',
        ]);
    });

    requireSiteBatchCondition($app->make(ConsoleKernel::class)->call('migrate', ['--force' => true]) === 0,
        'Could not migrate the disposable SQLite host.');
    exerciseSiteBatch($app->make(Context::class), $app->make(HttpKernel::class));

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

function exerciseSiteBatch(Context $context, HttpKernel $kernel): void
{
    $org = Org::create(['name' => 'Harbor', 'slug' => 'harbor']);
    $otherOrg = Org::create(['name' => 'Workshop', 'slug' => 'workshop']);
    $context->setOrg($org);
    $site = static fn (string $handle, string $address): Site => new Site([
        'name' => ucfirst($handle), 'slug' => $handle, 'handle' => $handle, 'locale' => 'en', 'base_url' => $address,
    ]);
    $news = $site('news', 'https://news.moving.test');
    $media = $site('media', 'https://media.moving.test');
    requireSiteBatchCondition($news->save() && $media->save(), 'Could not prepare the initial Sites.');
    $news->base_url = 'https://journal.moving.test';
    $media->base_url = 'https://archive.moving.test/library';
    $studio = $site('studio', 'https://studio.moving.test');
    $batch = [$news, $studio, $media];
    $prepared = static fn (): array => array_map(static fn (Site $input): array => [
        $input->exists, $input->getAttributes(), $input->getRawOriginal(),
    ], $batch);
    $originalInputs = $prepared();
    $call = static fn (): array => Site::saveAllInHostOrder(sites: $batch);

    $cancel = true;
    $written = [];
    $committed = [];
    Site::saving(static function (Site $candidate) use (&$cancel): ?bool {
        return $cancel && $candidate->handle === 'studio' ? false : null;
    });
    Site::saved(static function (Site $saved) use (&$written, &$committed): void {
        $written[] = $saved->handle;
        DB::afterCommit(static function () use ($saved, &$committed): void {
            $committed[] = $saved->handle;
        });
    });

    $storedBefore = static fn (): array => Site::query()->orderBy('id')->get()
        ->map(static fn (Site $stored): array => $stored->getAttributes())->all();
    $originalRows = $storedBefore();
    requireSiteBatchRefusal($call, RuntimeException::class, 'an observer cancellation');
    requireSiteBatchCondition($written === ['news'] && $storedBefore() === $originalRows && $prepared() === $originalInputs
        && $committed === [] && DB::transactionLevel() === 0, 'Cancellation changed the Sites or left transaction work behind.');

    $cancel = false;
    $written = [];
    DB::beginTransaction();
    try {
        requireSiteBatchRefusal($call, RuntimeException::class, 'a caller-owned Laravel transaction');
        requireSiteBatchCondition(DB::transactionLevel() === 1 && $storedBefore() === $originalRows,
            'Batch refusal altered the caller-owned Laravel transaction.');
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    $pdo = DB::connection()->getPdo();
    $pdo->beginTransaction();
    try {
        requireSiteBatchRefusal($call, RuntimeException::class, 'a caller-owned PDO transaction');
        requireSiteBatchCondition($pdo->inTransaction() && $storedBefore() === $originalRows,
            'Batch refusal altered the caller-owned PDO transaction.');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    $outside = $site('other-org', 'https://other-org.moving.test');
    $outside->org_id = $otherOrg->id;
    $otherConnection = $site('other-connection', 'https://other-connection.moving.test')->setConnection('other_site_batch');
    requireSiteBatchCondition($news->getConnection() !== $otherConnection->getConnection(), 'The fixture needs two database connections.');
    requireSiteBatchRefusal(static fn () => Site::saveAllInHostOrder(sites: [$news, $outside]), InvalidArgumentException::class, 'mixed Orgs');
    requireSiteBatchRefusal(static fn () => Site::saveAllInHostOrder(sites: [$news, $otherConnection]), InvalidArgumentException::class, 'mixed connections');
    requireSiteBatchCondition($written === [] && $storedBefore() === $originalRows && $prepared() === $originalInputs && $committed === []
        && ! $outside->exists && ! $otherConnection->exists, 'A refused batch changed persisted Sites or consumed its inputs.');

    $saved = $call();
    requireSiteBatchCondition(array_map(static fn (Site $item): string => $item->handle, $saved) === ['news', 'studio', 'media']
        && $committed === ['news', 'studio', 'media'] && DB::transactionLevel() === 0, 'Saved Sites or after-commit observers ran out of order.');
    requireSiteBatchCondition($saved[0] !== $news && $saved[1] !== $studio && $saved[2] !== $media
        && $prepared() === $originalInputs, 'The retry consumed its prepared models.');
    requireSiteBatchCondition($saved[0]->fresh()->canonical_host === 'journal.moving.test'
        && $saved[1]->fresh()->canonical_host === 'studio.moving.test'
        && $saved[2]->fresh()->canonical_host === 'archive.moving.test' && $saved[2]->fresh()->path_prefix === '/library',
        'The retried move persisted an incorrect address.');

    $read = static function (string $url) use ($kernel): ?int {
        $request = Request::create($url);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        requireSiteBatchCondition($response->getStatusCode() === 200, 'The host could not resolve '.$url.'.');

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['site'];
    };
    requireSiteBatchCondition($read('https://journal.moving.test/') === $news->id
        && $read('https://archive.moving.test/library/article') === $media->id
        && $read('https://studio.moving.test/') === $saved[1]->id
        && $read('https://news.moving.test/') === null
        && $read('https://media.moving.test/') === null, 'Public address resolution did not follow the committed moves.');
}

/** @param class-string<Throwable> $exception */
function requireSiteBatchRefusal(Closure $operation, string $exception, string $description): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $exception && ! $error instanceof PDOException) {
            return;
        }

        throw $error;
    }

    throw new RuntimeException('The Site address batch accepted '.$description.'.');
}

function requireSiteBatchCondition(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
