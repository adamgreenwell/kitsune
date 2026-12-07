<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;

/* Candidate-owned setup. Its Core calls may change with the candidate source. */
return static function (): array {
    Schema::create('fixture_lessons', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('site_id')->constrained('sites');
        $table->foreignId('org_id')->constrained('orgs');
        $table->string('slug');
        $table->unique(['site_id', 'slug']);
    });
    Schema::create('fixture_libraries', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('org_id')->constrained('orgs');
        $table->string('slug');
        $table->unique(['org_id', 'slug']);
    });
    Schema::create('fixture_collaborators', static function (Blueprint $table): void {
        $table->id();
        $table->string('slug')->unique();
    });
    Schema::create('fixture_org_collaborator', static function (Blueprint $table): void {
        $table->foreignId('org_id')->constrained('orgs');
        $table->foreignId('collaborator_id')->constrained('fixture_collaborators');
        $table->primary(['org_id', 'collaborator_id']);
    });
    Schema::create('fixture_formats', static function (Blueprint $table): void {
        $table->id();
        $table->string('slug')->unique();
    });

    $harbor = Org::create(['name' => 'Harbor', 'slug' => 'harbor']);
    $studio = Org::create(['name' => 'Studio', 'slug' => 'studio']);
    $context = app(Context::class);
    $site = static fn (string $handle): Site => Site::create([
        'name' => ucfirst($handle), 'slug' => $handle, 'handle' => $handle,
    ]);
    $context->setOrg($harbor);
    $notes = $site('notes');
    $recordings = $site('recordings');
    $context->setOrg($studio);
    $lessons = $site('lessons');
    $context->forget();

    $formatId = DB::table('fixture_formats')->insertGetId(['slug' => 'note']);
    $editorId = DB::table('fixture_collaborators')->insertGetId(['slug' => 'harbor-editor']);
    $instructorId = DB::table('fixture_collaborators')->insertGetId(['slug' => 'studio-instructor']);
    $librarianId = DB::table('fixture_collaborators')->insertGetId(['slug' => 'shared-librarian']);
    DB::table('fixture_org_collaborator')->insert([
        ['org_id' => $harbor->id, 'collaborator_id' => $editorId],
        ['org_id' => $studio->id, 'collaborator_id' => $instructorId],
        ['org_id' => $harbor->id, 'collaborator_id' => $librarianId],
        ['org_id' => $studio->id, 'collaborator_id' => $librarianId],
    ]);

    return [
        'orgs' => [$harbor, $studio],
        'sites' => [$notes, $recordings, $lessons],
        'format_id' => $formatId,
        'collaborator_ids' => [$editorId, $instructorId, $librarianId],
    ];
};
