<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament\Concerns;

use Livewire\Attributes\Locked;

/** @internal */
trait RemembersSiteTime
{
    /**
     * The site's timezone when each form opened and the instants its pickers displayed.
     *
     * @var array<string, array{timezone: string, fields: array<string, array{wall: string, instant: string}>}>
     */
    #[Locked]
    public array $siteTimeForms = [];

    protected function beforeFill(): void
    {
        $this->siteTimeForms = [];
    }
}
