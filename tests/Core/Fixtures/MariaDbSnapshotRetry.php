<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Tests\Fixtures;

use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use PDOException;

final class MariaDbSnapshotRetry
{
    /**
     * MariaDB with snapshot isolation can reject a locking read
     * before Kitsune reaches its authorization or host-claim decision.
     * Restart the test transaction so the same assertions still exercise it.
     */
    public static function run(Closure $operation, ?Closure $restoreFixture = null): mixed
    {
        try {
            return $operation();
        } catch (DeadlockException $error) {
            $connection = DB::connection();
            $cause = $error->getPrevious();

            if ($connection->getDriverName() !== 'mariadb'
                || ! $cause instanceof PDOException
                || ($cause->errorInfo[0] ?? null) !== 'HY000'
                || ($cause->errorInfo[1] ?? null) !== 1020
                || $connection->transactionLevel() !== 1) {
                throw $error;
            }

            // Laravel has unwound the inner savepoint. End the test's outer
            // transaction too, so the retry reads a new snapshot.
            $connection->rollBack();
            $connection->beginTransaction();
            $restoreFixture?->__invoke();

            return $operation();
        }
    }
}
