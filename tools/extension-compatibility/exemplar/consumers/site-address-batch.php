<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel as FrameworkHttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Kitsune\Core\Models\Site;

/* Published bytes: the author call and every expected outcome live here, not in setup. */
return static function (array $world): void {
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

    $kernel = $world['kernel'] ?? null;
    $batch = $world['prepared'] ?? null;
    $outside = $world['outside'] ?? null;
    $otherConnection = $world['otherConnection'] ?? null;
    $keys = array_keys($world);
    sort($keys);
    $require($keys === ['kernel', 'otherConnection', 'outside', 'prepared']
        && $kernel instanceof HttpKernel && get_debug_type($kernel) === FrameworkHttpKernel::class
        && is_array($batch) && count($batch) === 3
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
    $call = static fn (): array => Site::saveAllInHostOrder(sites: $batch);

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
    $refuse(static fn () => Site::saveAllInHostOrder(sites: [$news, $outside]), InvalidArgumentException::class, 'mixed Orgs');
    $refuse(static fn () => Site::saveAllInHostOrder(sites: [$news, $otherConnection]), InvalidArgumentException::class, 'mixed connections');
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
};
