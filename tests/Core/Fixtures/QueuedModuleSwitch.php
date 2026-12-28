<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Kitsune\Core\Events\Modules\ModuleDisabled;
use Kitsune\Core\Events\Modules\ModuleEnabled;

class QueuedModuleSwitch implements ShouldQueue
{
    public string $connection = 'switches';

    /** @var list<array{class-string, string}> */
    public array $calls = [];

    public function handle(ModuleEnabled|ModuleDisabled $event): void
    {
        $this->calls[] = [$event::class, $event->handle];
    }
}
