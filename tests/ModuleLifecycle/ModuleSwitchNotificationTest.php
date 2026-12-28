<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Kitsune\Core\Events\Modules\ModuleDisabled;
use Kitsune\Core\Events\Modules\ModuleEnabled;
use Kitsune\Core\Models\Module;
use Kitsune\Core\Modules\ModuleDiscovery;
use Kitsune\Core\Tests\Fixtures\CommittedModuleSwitch;
use Kitsune\Core\Tests\Fixtures\QueuedModuleSwitch;

it('reports the saved state and the notification failure separately', function (bool $enabled, string $action, string $event, bool $outerTransaction): void {
    $handle = 'kitsune/fixture-module';
    $receipt = Module::create([
        'handle' => $handle,
        'version' => ModuleDiscovery::version($handle),
        'is_enabled' => ! $enabled,
        'installed_at' => now(),
    ]);
    $calls = 0;
    Event::listen($event, function () use (&$calls): void {
        $calls++;
        throw new RuntimeException('Fixture listener failed.');
    });

    $connection = $receipt->getConnection();
    if ($outerTransaction) {
        $connection->beginTransaction();
    }

    try {
        $arguments = ['action' => $action, 'package' => $handle];
        expect(Artisan::call('kitsune:module', $arguments))->toBe(1)
            ->and(Artisan::output())->toContain(
                'A module notification listener failed.',
                $outerTransaction ? "Check the module receipt for the final state of {$handle}." : 'The switch already committed.',
                'Other listeners may have been skipped.',
                'Fixture listener failed.',
            )->and($receipt->fresh()->is_enabled)->toBe($enabled);

        expect(Artisan::call('kitsune:module', $arguments))->toBe(0)
            ->and(Artisan::output())->toContain('already')
            ->and($calls)->toBe(1);
    } finally {
        if ($outerTransaction) {
            $connection->rollBack();
        }
    }

    expect($receipt->fresh()->is_enabled)->toBe($outerTransaction ? ! $enabled : $enabled);
})->with([[true, 'enable', ModuleEnabled::class], [false, 'disable', ModuleDisabled::class]])
    ->with([false, true]);

it('directs the operator to the receipt when a listener ends the caller transaction', function (bool $commit): void {
    $handle = 'kitsune/fixture-module';
    $receipt = Module::create([
        'handle' => $handle,
        'version' => ModuleDiscovery::version($handle),
        'is_enabled' => false,
        'installed_at' => now(),
    ]);
    $connection = $receipt->getConnection();
    $calls = 0;
    Event::listen(ModuleEnabled::class, function () use ($connection, $commit, &$calls): void {
        $calls++;
        if ($commit) {
            $connection->commit();
        } else {
            $connection->rollBack();
        }

        throw new RuntimeException('Fixture listener failed after ending the transaction.');
    });

    $arguments = ['action' => 'enable', 'package' => $handle];
    $connection->beginTransaction();
    try {
        expect(Artisan::call('kitsune:module', $arguments))->toBe(1)
            ->and(Artisan::output())->toContain(
                'The switch joined a caller transaction.',
                "Check the module receipt for the final state of {$handle}.",
                'Fixture listener failed after ending the transaction.',
            )->not->toContain('already committed', "Enabled {$handle}.")
            ->and($connection->getPdo()->inTransaction())->toBeFalse()
            ->and($receipt->fresh()->is_enabled)->toBe($commit)
            ->and($calls)->toBe(1);

        if ($commit) {
            expect(Artisan::call('kitsune:module', $arguments))->toBe(0)
                ->and(Artisan::output())->toContain('already enabled')
                ->and($calls)->toBe(1);
        } else {
            $connection->beginTransaction();
            expect(Artisan::call('kitsune:module', $arguments))->toBe(1)
                ->and(Artisan::output())->toContain('A module notification listener failed.')
                ->and($calls)->toBe(2)
                ->and($connection->getPdo()->inTransaction())->toBeFalse()
                ->and($receipt->fresh()->is_enabled)->toBeFalse();
        }
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
})->with([false, true]);

it('distinguishes switch notification from the final receipt on an independent queue', function (bool $enabled, string $action, string $event, string $outcome): void {
    // A queue sharing the receipt connection could roll back an immediate enqueue and hide the difference.
    config([
        'database.connections.switches' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
        'queue.connections.switches' => ['driver' => 'database', 'connection' => 'switches', 'table' => 'jobs', 'queue' => 'default', 'after_commit' => false],
    ]);
    DB::connection('switches')->getSchemaBuilder()->create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->integer('attempts');
        $table->integer('reserved_at')->nullable();
        $table->integer('available_at');
        $table->integer('created_at');
    });
    $queue = Queue::connection('switches');
    $immediate = app()->instance(QueuedModuleSwitch::class, new QueuedModuleSwitch);
    $deferred = app()->instance(CommittedModuleSwitch::class, new CommittedModuleSwitch);
    $sync = [];
    Event::listen($event, function ($notification) use (&$sync): void {
        $sync[] = [$notification::class, $notification->handle];
    });
    Event::listen($event, QueuedModuleSwitch::class);
    Event::listen($event, CommittedModuleSwitch::class);

    $handle = 'kitsune/fixture-module';
    $receipt = Module::create([
        'handle' => $handle, 'version' => ModuleDiscovery::version($handle),
        'is_enabled' => ! $enabled, 'installed_at' => now(),
    ]);
    $connection = $receipt->getConnection();
    $arguments = ['action' => $action, 'package' => $handle];
    $expected = [[$event, $handle]];
    $nested = $outcome !== 'standalone';
    $saved = in_array($outcome, ['standalone', 'commit'], true);

    try {
        if ($nested) {
            $connection->beginTransaction();
            $connection->beginTransaction();
        }

        expect(Artisan::call('kitsune:module', $arguments))->toBe(0)
            ->and($receipt->fresh()->is_enabled)->toBe($enabled)
            ->and($sync)->toBe($expected)
            ->and($queue->size())->toBe($nested ? 1 : 2);
        $queue->pop()->fire();
        expect($immediate->calls)->toBe($expected)->and($deferred->calls)->toBe([]);

        expect(Artisan::call('kitsune:module', $arguments))->toBe(0)
            ->and(Artisan::output())->toContain('already')
            ->and($sync)->toBe($expected)
            ->and($queue->size())->toBe($nested ? 0 : 1);

        if ($nested) {
            $outcome === 'inner rollback' ? $connection->rollBack() : $connection->commit();
            expect($queue->size())->toBe(0);
            $outcome === 'outer rollback' ? $connection->rollBack() : $connection->commit();
        }

        expect($receipt->fresh()->is_enabled)->toBe($saved ? $enabled : ! $enabled)
            ->and($queue->size())->toBe($saved ? 1 : 0);
        if ($saved) {
            $queue->pop()->fire();
        }
        expect($deferred->calls)->toBe($saved ? $expected : [])
            ->and($immediate->calls)->toBe($expected)
            ->and($sync)->toBe($expected)
            ->and($queue->size())->toBe(0);
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }
        DB::purge('switches');
    }
})->with([[true, 'enable', ModuleEnabled::class], [false, 'disable', ModuleDisabled::class]])
    ->with(['standalone', 'commit', 'inner rollback', 'outer rollback']);
