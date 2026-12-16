<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Console\Concerns;

use Closure;
use Illuminate\Database\Connection;
use ReflectionProperty;

/** @internal Run an operator command against current data without opening a transaction. */
trait ReadsFromWriter
{
    /**
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    private static function usingWritePdo(Connection $connection, Closure $run): mixed
    {
        if (in_array('usingWritePdo', get_class_methods($connection), true)) {
            return $connection->usingWritePdo($run);
        }

        return self::usingWritePdoFallback($connection, $run);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    private static function usingWritePdoFallback(Connection $connection, Closure $run): mixed
    {
        // Laravel 13 before usingWritePdo() exposes this flag only as protected state.
        // Match the framework's later guard: the flag survives a database reconnect,
        // while clearing the read PDO does not. Preserve an enclosing guard's value.
        $mode = new ReflectionProperty($connection, 'readOnWriteConnection');
        $previous = $mode->getValue($connection);
        $connection->useWriteConnectionWhenReading();

        try {
            return $run();
        } finally {
            $connection->useWriteConnectionWhenReading($previous);
        }
    }
}
