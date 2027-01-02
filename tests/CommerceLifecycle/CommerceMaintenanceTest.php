<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Kitsune\Commerce\Console\PaymentReconcileCommand;
use Kitsune\Commerce\Console\StripeReplayCommand;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Tests\Fixtures\StripeInboxFixture;

it('checks the exact stored Org slug before starting reconciliation outside a transaction', function (): void {
    StripeInboxFixture::enable();
    $before = Org::create(['slug' => 'previous', 'name' => 'Previous']);
    $target = Org::create(['slug' => 'maintenance', 'name' => 'Maintenance']);
    app(Context::class)->setOrg($before);
    Artisan::registerCommand(app(StripeReplayCommand::class));
    Artisan::registerCommand(app(PaymentReconcileCommand::class));

    foreach (['kitsune:stripe-replay', 'kitsune:payments-reconcile'] as $command) {
        $this->artisan($command, ['--org' => strtoupper($target->slug)])->assertFailed();
        $this->artisan($command, ['--org' => 'mainténance'])->assertFailed();
        $this->artisan($command, ['--org' => $target->slug])->assertSuccessful();
        expect(app(Context::class)->orgId())->toBe($before->getKey());
    }
});
