<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;

beforeEach(function (): void {
    $this->org = Org::create(['name' => 'Batch', 'slug' => 'batch']);
    app(Context::class)->setOrg($this->org);
});

function addressBatchSite(string $handle, ?string $address = null): Site
{
    return new Site(['handle' => $handle, 'slug' => $handle, 'name' => $handle, 'locale' => 'en', 'base_url' => $address]);
}

it('locks the sorted origin and destination union before saving moves and creates in input order', function (): void {
    $first = addressBatchSite('first', 'https://b.test');
    $second = addressBatchSite('second', 'https://a.test');
    $first->save();
    $second->save();
    $new = addressBatchSite('admin-only');
    $first->base_url = 'https://c.test';
    $second->base_url = 'https://d.test';

    $sequence = [];
    DB::listen(function (QueryExecuted $query) use (&$sequence): void {
        if (str_starts_with($query->sql, 'insert into "site_host_claims"')) {
            $sequence[] = $query->bindings[0];
        }
    });
    Site::saving(function (Site $site) use (&$sequence): void {
        $sequence[] = $site->handle;
    });

    [$movedFirst, $created, $movedSecond] = Site::saveAllInHostOrder([$first, $new, $second]);

    expect($sequence)->toBe(['a.test', 'b.test', 'c.test', 'd.test', 'first', 'admin-only', 'second'])
        ->and($movedFirst->fresh()->canonical_host)->toBe('c.test')
        ->and($movedSecond->fresh()->canonical_host)->toBe('d.test')
        ->and($created->fresh()->canonical_host)->toBeNull()
        ->and($first->getRawOriginal('canonical_host'))->toBe('b.test')
        ->and($first->isDirty('base_url'))->toBeTrue()
        ->and($new->exists)->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
});

it('rolls back a cancelled batch and lets the same prepared models be retried', function (): void {
    $first = addressBatchSite('first', 'https://before.test');
    $first->save();
    $first->base_url = 'https://after.test';
    $second = addressBatchSite('second', 'https://created.test');
    $cancel = true;
    $committed = [];
    Site::saving(function (Site $site) use (&$cancel): ?bool {
        return $site->handle === 'second' && $cancel ? false : null;
    });
    Site::saved(function (Site $site) use (&$committed): void {
        DB::afterCommit(function () use ($site, &$committed): void {
            $committed[] = $site->handle;
        });
    });

    expect(fn () => Site::saveAllInHostOrder([$first, $second]))->toThrow(RuntimeException::class, 'cancelled')
        ->and($first->fresh()->canonical_host)->toBe('before.test')
        ->and($first->isDirty('base_url'))->toBeTrue()
        ->and($second->exists)->toBeFalse()
        ->and($committed)->toBe([])
        ->and(DB::table('site_host_claims')->where('canonical_host', 'after.test')->exists())->toBeFalse();

    $cancel = false;
    [$moved, $created] = Site::saveAllInHostOrder([$first, $second]);
    expect($moved->fresh()->canonical_host)->toBe('after.test')
        ->and($created->fresh()->canonical_host)->toBe('created.test')
        ->and($committed)->toBe(['first', 'second']);
});

it('refuses outer transactions opened through Laravel or directly through PDO', function (): void {
    $site = addressBatchSite('first', 'https://nested.test');
    DB::transaction(function () use ($site): void {
        expect(fn () => Site::saveAllInHostOrder([$site]))->toThrow(RuntimeException::class, 'own transaction');
    });

    $pdo = DB::connection()->getPdo();
    $pdo->beginTransaction();
    try {
        expect(fn () => Site::saveAllInHostOrder([$site]))->toThrow(RuntimeException::class, 'own transaction');
    } finally {
        $pdo->rollBack();
    }

    expect(Site::query()->count())->toBe(0)->and(DB::table('site_host_claims')->count())->toBe(0);
});

it('refuses another Org, another connection, and duplicate rows before acquiring claims', function (): void {
    $site = addressBatchSite('first', 'https://first.test');
    $site->save();
    $batch = [$site, addressBatchSite('foreign', 'https://foreign.test')->fill(['org_id' => $this->org->id + 1])];
    expect(fn () => Site::saveAllInHostOrder($batch))->toThrow(InvalidArgumentException::class, 'current Org');
    $batch[1] = addressBatchSite('other', 'https://other.test')->setConnection('secondary');
    expect(fn () => Site::saveAllInHostOrder($batch))->toThrow(InvalidArgumentException::class, 'one connection')
        ->and(fn () => Site::saveAllInHostOrder([$site, $site->fresh()]))->toThrow(InvalidArgumentException::class, 'only once')
        ->and(DB::table('site_host_claims')->pluck('canonical_host')->all())->toBe(['first.test']);
});

it('rejects malformed address batches before taking locks or notifying observers', function (string $shape): void {
    $first = addressBatchSite('first', 'https://first.test');
    $second = addressBatchSite('second', 'https://second.test');
    $batch = match ($shape) {
        'keyed' => ['first' => $first],
        'sparse' => [0 => $first, 2 => $second],
        'wrong first item' => [null, $first],
        'wrong later item' => [$first, new stdClass],
        'repeated new Site' => [$first, $first],
    };

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $saves = [];
    Site::saving(function (Site $site) use (&$saves): void {
        $saves[] = $site->handle;
    });

    expect(fn () => Site::saveAllInHostOrder($batch))->toThrow(InvalidArgumentException::class)
        ->and($queries)->toBe([])
        ->and($saves)->toBe([])
        ->and(DB::transactionLevel())->toBe(0);

    Site::saveAllInHostOrder([$first, $second]);
    expect($saves)->toBe(['first', 'second']);
})->with(['keyed', 'sparse', 'wrong first item', 'wrong later item', 'repeated new Site']);

it('refuses an observer changing the prepared address or adding another Site write', function (string $observer): void {
    $site = addressBatchSite('original', 'https://original.test');
    $site->save();
    $site->base_url = 'https://prepared.test';

    Site::saving(function (Site $saving) use ($observer): void {
        if ($observer === 'change') {
            $saving->base_url = 'https://observer.test';

            return;
        }

        if ($observer === 'change-connection') {
            $saving->setConnection('secondary');

            return;
        }

        $extra = addressBatchSite('observer', 'https://observer.test');
        if ($observer === 'other-connection') {
            $extra->setConnection('secondary');
        }

        $extra->save();
    });

    expect(fn () => Site::saveAllInHostOrder([$site]))->toThrow(RuntimeException::class, 'batch')
        ->and($site->fresh()->canonical_host)->toBe('original.test')
        ->and(DB::table('site_host_claims')->pluck('canonical_host')->all())->toBe(['original.test']);
})->with(['change', 'change-connection', 'append', 'other-connection']);

it('refuses a Site save from a committing listener before the batch commits', function (bool $anotherConnection): void {
    $prepared = addressBatchSite('prepared', 'https://prepared.test');
    $extra = addressBatchSite('extra', 'https://extra.test');
    if ($anotherConnection) {
        config(['database.connections.batch_secondary' => config('database.connections.'.config('database.default'))]);
        $extra->setConnection('batch_secondary');
    }
    $attempted = false;
    Event::listen(TransactionCommitting::class, function () use ($extra, &$attempted): void {
        if ($attempted) {
            return;
        }

        $attempted = true;
        $extra->save();
    });

    expect(fn () => Site::saveAllInHostOrder([$prepared]))->toThrow(RuntimeException::class, 'open Site address batch')
        ->and(DB::table('sites')->count())->toBe(0)
        ->and(DB::table('site_host_claims')->count())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

    [$retry] = Site::saveAllInHostOrder([addressBatchSite('retry', 'https://retry.test')]);
    expect($retry->fresh()->canonical_host)->toBe('retry.test')
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
})->with(['same connection' => false, 'another connection' => true]);

it('allows a Site save from an after-commit callback once the batch has committed', function (bool $nested): void {
    $prepared = addressBatchSite('prepared', 'https://prepared.test');
    $after = addressBatchSite('after', 'https://after.test');
    Site::saved(function (Site $site) use ($after, $nested): void {
        if ($site->handle === 'prepared') {
            DB::afterCommit(function () use ($after, $nested): void {
                if ($nested) {
                    DB::transaction(function () use ($after): void {
                        $after->save();
                    });

                    return;
                }

                $after->save();
            });
        }
    });

    [$saved] = Site::saveAllInHostOrder([$prepared]);

    expect($saved->exists)->toBeTrue()
        ->and($after->exists)->toBeTrue()
        ->and(DB::table('sites')->orderBy('handle')->pluck('handle')->all())->toBe(['after', 'prepared']);
})->with(['plain' => false, 'new transaction' => true]);

it('allows a nested transaction callback to save a Site after the batch commits', function (): void {
    $prepared = addressBatchSite('prepared', 'https://prepared.test');
    $after = addressBatchSite('after', 'https://after.test');
    Site::saved(function (Site $site) use ($after): void {
        if ($site->handle !== 'prepared') {
            return;
        }

        DB::transaction(function () use ($after): void {
            DB::afterCommit(function () use ($after): void {
                DB::transaction(function () use ($after): void {
                    $after->save();
                });
            });
        });
    });

    [$saved] = Site::saveAllInHostOrder([$prepared]);

    expect($saved->exists)->toBeTrue()
        ->and($after->exists)->toBeTrue()
        ->and(DB::table('sites')->orderBy('handle')->pluck('handle')->all())->toBe(['after', 'prepared']);
});

it('preserves a nested after-commit batch failure after the outer batch commits', function (): void {
    $prepared = addressBatchSite('prepared', 'https://prepared.test');
    Site::saved(function (Site $site): void {
        if ($site->handle !== 'prepared') {
            return;
        }

        DB::afterCommit(function (): void {
            Site::saving(function (Site $inside): void {
                if ($inside->handle === 'inner') {
                    throw new RuntimeException('Nested batch refused.');
                }
            });
            Site::saveAllInHostOrder([addressBatchSite('inner', 'https://inner.test')]);
        });
    });

    expect(fn () => Site::saveAllInHostOrder([$prepared]))->toThrow(RuntimeException::class, 'Nested batch refused.')
        ->and(DB::table('sites')->pluck('handle')->all())->toBe(['prepared'])
        ->and(DB::table('site_host_claims')->pluck('canonical_host')->all())->toBe(['prepared.test']);
});

it('keeps the batch guard when a listener replaces the request Context', function (): void {
    $prepared = addressBatchSite('prepared', 'https://prepared.test');
    Site::saving(function (Site $site): void {
        if ($site->handle !== 'prepared') {
            return;
        }

        app()->instance(Context::class, (new Context)->setOrg($this->org));
        addressBatchSite('extra', 'https://extra.test')->save();
    });

    expect(fn () => Site::saveAllInHostOrder([$prepared]))->toThrow(RuntimeException::class, 'open Site address batch')
        ->and(DB::table('sites')->count())->toBe(0)
        ->and(DB::table('site_host_claims')->count())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

    [$retry] = Site::saveAllInHostOrder([addressBatchSite('retry', 'https://retry.test')]);
    expect($retry->fresh()->canonical_host)->toBe('retry.test');
});

it('clears stale transaction records when a rollback observer fails once', function (): void {
    $observerFails = true;
    $committed = false;
    Site::saving(function (Site $site) use (&$observerFails, &$committed): void {
        if ($site->handle !== 'prepared') {
            return;
        }

        DB::afterCommit(function () use (&$committed): void {
            $committed = true;
        });
        DB::afterRollBack(function () use (&$observerFails): void {
            if ($observerFails) {
                $observerFails = false;
                throw new RuntimeException('Rollback observer failed.');
            }
        });

        throw new RuntimeException('Prepared save was refused.');
    });

    expect(fn () => Site::saveAllInHostOrder([addressBatchSite('prepared', 'https://prepared.test')]))
        ->toThrow(RuntimeException::class, 'Rollback observer failed.');

    $connection = DB::connection();
    $pending = app('db.transactions')->getPendingTransactions()->filter(
        static fn ($record): bool => $record->connection === $connection->getName(),
    );
    expect($pending)->toHaveCount(0)
        ->and($connection->getRawPdo())->toBeNull();

    $connection->reconnectIfMissingConnection();
    $connection->transaction(static fn (): null => null);
    expect($committed)->toBeFalse();
});

it('rolls back the union when a prepared Site has moved or disappeared', function (bool $deleted): void {
    $site = addressBatchSite('first', 'https://before.test');
    $site->save();
    $stale = $site->fresh();
    $stale->base_url = 'https://planned.test';
    if ($deleted) {
        $site->delete();
    } else {
        $site->update(['base_url' => 'https://current.test']);
    }

    expect(fn () => Site::saveAllInHostOrder([$stale]))->toThrow(RuntimeException::class,
        $deleted ? 'no longer available' : 'loaded while it answered')
        ->and(DB::table('site_host_claims')->where('canonical_host', 'planned.test')->exists())->toBeFalse();
})->with(['moved' => false, 'deleted' => true]);
