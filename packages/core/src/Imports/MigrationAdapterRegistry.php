<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use Closure;
use InvalidArgumentException;

/** @internal */
final class MigrationAdapterRegistry
{
    private const BUILT_IN = ['csv', 'json', 'wxr', 'wordpress', 'wordpress-direct', 'wordpress-wxr', 'wordpress-database'];

    /** @var array<string, Closure(): MigrationAdapter> */
    private array $factories = [];

    /** @param Closure(): MigrationAdapter $factory */
    public function register(string $handle, Closure $factory): void
    {
        if (preg_match('/^[a-z][a-z0-9.-]{0,63}$/D', $handle) !== 1 || in_array($handle, self::BUILT_IN, true)
            || isset($this->factories[$handle])) {
            throw new InvalidArgumentException('A migration adapter needs an available format handle.');
        }

        $this->factories[$handle] = $factory;
    }

    /** @return (Closure(): MigrationAdapter)|null */
    public function factory(string $handle): ?Closure
    {
        return $this->factories[$handle] ?? null;
    }
}
