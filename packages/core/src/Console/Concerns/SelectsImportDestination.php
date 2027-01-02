<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Console\Concerns;

use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;

/** @internal Both import commands restore the caller's context in their finally blocks. */
trait SelectsImportDestination
{
    private function selectImportDestination(Context $context, string $slug, string $handle, bool $includeTrashedOrg = false): ?Site
    {
        // The indexed lookups can fold case and accents. Check both identifiers exactly
        // before reading source data or acting on a destination-bound report.
        $orgs = $includeTrashedOrg ? Org::withTrashed() : Org::query();
        $org = $orgs->useWritePdo()->where('slug', $slug)->first();
        if ($org === null || $org->slug !== $slug) {
            return null;
        }

        $context->forget()->setOrg($org);
        $site = Site::query()->useWritePdo()->where('org_id', $org->id)->where('handle', $handle)->first();
        if ($site === null || $site->handle !== $handle) {
            return null;
        }

        $context->setSite($site)->setOrg($org);

        return $site;
    }
}
