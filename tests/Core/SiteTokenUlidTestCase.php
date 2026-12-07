<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Tests;

/** Run the optional token migration on the existing ULID-keyed host fixture. */
abstract class SiteTokenUlidTestCase extends UlidHostTestCase
{
    protected static function additionalFixtureMigrations(): array
    {
        return [__DIR__.'/../SiteTokensUlid/migrations'];
    }
}
