<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_action_diagnostics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('org_id');
            $table->foreignId('site_id');
            $table->foreignId('import_source_id');
            $table->foreignId('import_execution_id');
            $table->unsignedInteger('position');
            $table->string('reason_code', 64);
            $table->unique(['site_id', 'import_execution_id', 'position'], $this->constraint('import_action_diagnostic_position_unique'));
            $table->foreign(['site_id', 'org_id', 'import_source_id', 'import_execution_id'], $this->constraint('import_action_diagnostic_execution_fk'))
                ->references(['site_id', 'org_id', 'import_source_id', 'id'])->on('import_executions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_action_diagnostics');
    }

    private function constraint(string $name): string
    {
        // Keep the names distinct for installations sharing a schema.
        $prefix = Schema::getConnection()->getTablePrefix();

        return $prefix === '' ? $name : 'kj_'.substr(hash('sha256', $prefix), 0, 16).'_'.$name;
    }
};
