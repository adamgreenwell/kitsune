<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Core\Models\Site;

/**
 * @param  list<Site>  $sites
 * @return list<Site>
 */
return static function (array $sites): array {
    return Site::saveAllInHostOrder(sites: $sites);
};
