<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Studio\LessonOutline;

use Illuminate\Support\Facades\DB;
use Kitsune\Core\Modules\ModuleServiceProvider;
use RuntimeException;

final class OutlineServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        $this->app->instance('outline.registered', true);
    }

    protected function bootModule(): void
    {
        if (! $this->app->bound('outline.registered')) {
            throw new RuntimeException('The outline provider must register before boot.');
        }

        $this->app->instance('outline.booted', DB::table('outline_markers')->where('name', 'ready')->exists());
    }

    public function migrationPath(): string
    {
        return __DIR__.'/../database/migrations';
    }

    public function install(): void
    {
        DB::table('outline_markers')->insert(['name' => 'ready']);
    }

    public function uninstall(): void
    {
        if (DB::table('outline_markers')->where('name', 'retained')->exists()) {
            throw new RuntimeException('Remove the retained synthetic outline before uninstalling.');
        }
    }
}
