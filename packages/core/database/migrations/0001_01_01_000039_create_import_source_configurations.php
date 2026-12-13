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
        Schema::create('import_source_configurations', function (Blueprint $table): void {
            $table->foreignId('site_id');
            $table->foreignId('org_id');
            $table->foreignId('import_source_id');
            $table->string('adapter', 48);
            $table->string('profile', 48);
            $table->char('endpoint_hash', 64);
            $table->char('identity_hash', 64);
            $table->text('ciphertext')->nullable();
            $table->char('key_id', 16)->nullable();
            $table->timestamp('changed_at');
            $table->primary(['site_id', 'org_id', 'import_source_id', 'adapter'], $this->constraint('import_source_configuration_pk'));
            $table->foreign(['site_id', 'org_id', 'import_source_id'], $this->constraint('import_source_configuration_fk'))
                ->references(['site_id', 'org_id', 'id'])->on('import_sources')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('import_source_configurations')
            && Schema::getConnection()->table('import_source_configurations')->exists()) {
            throw new LogicException('Refusing to roll back retained import source configurations.');
        }

        Schema::dropIfExists('import_source_configurations');
    }

    private function constraint(string $name): string
    {
        // Match the import journal's schema-wide index and database-wide foreign-key naming.
        $prefix = Schema::getConnection()->getTablePrefix();

        return $prefix === '' ? $name : 'kj_'.substr(hash('sha256', $prefix), 0, 16).'_'.$name;
    }
};
