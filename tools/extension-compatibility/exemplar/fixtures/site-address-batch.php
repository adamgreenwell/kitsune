<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;

/* Candidate-owned data setup. The checker owns the app, route, migration, and HTTP kernel. */
return static function (): array {
    $org = Org::create(['name' => 'Harbor', 'slug' => 'harbor']);
    $otherOrg = Org::create(['name' => 'Workshop', 'slug' => 'workshop']);
    app(Context::class)->setOrg($org);
    $site = static fn (string $handle, string $address): Site => new Site([
        'name' => ucfirst($handle), 'slug' => $handle, 'handle' => $handle, 'locale' => 'en', 'base_url' => $address,
    ]);
    $news = $site('news', 'https://news.moving.test');
    $media = $site('media', 'https://media.moving.test');
    if (! $news->save() || ! $media->save()) {
        throw new RuntimeException('Could not prepare the initial Sites.');
    }
    $news->base_url = 'https://journal.moving.test';
    $media->base_url = 'https://archive.moving.test/library';
    $studio = $site('studio', 'https://studio.moving.test');

    $outside = $site('other-org', 'https://other-org.moving.test');
    $outside->org_id = $otherOrg->id;
    $otherConnection = $site('other-connection', 'https://other-connection.moving.test')->setConnection('other_site_batch');

    return [
        'prepared' => [$news, $studio, $media],
        'outside' => $outside,
        'otherConnection' => $otherConnection,
    ];
};
