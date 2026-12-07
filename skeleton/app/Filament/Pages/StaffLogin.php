<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App\Filament\Pages;

use Filament\Auth\Pages\Login;

final class StaffLogin extends Login
{
    protected function throwFailureValidationException(): never
    {
        // Livewire runs this after rendering Filament's error and its accessible description.
        $this->js(<<<'JS'
            $wire.$el.querySelector('input[type="email"][aria-invalid="true"]')?.focus()
            JS);

        parent::throwFailureValidationException();
    }
}
