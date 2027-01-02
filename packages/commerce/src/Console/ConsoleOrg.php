<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Commerce\Console;

use Kitsune\Core\Models\Org;
use RuntimeException;

/** @internal Resolve the operator's explicit Org before entering commerce maintenance. */
final class ConsoleOrg
{
    public static function exact(string $slug): Org
    {
        // Org is global. Its indexed lookup can fold case or accents on the host database.
        // Check the persisted spelling by ID independently of the hydrated model.
        $org = Org::query()->useWritePdo()->where('slug', $slug)->first() ?? throw new RuntimeException;
        if ($org->getConnection()->table('orgs')->useWritePdo()->where('id', $org->getKey())->value('slug') !== $slug) {
            throw new RuntimeException;
        }

        return $org;
    }
}
