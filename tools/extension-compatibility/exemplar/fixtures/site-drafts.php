<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint as SchemaTable;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kitsune\Core\Media\MediaLibrary;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Role;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Concerns\EnforcesScope;
use Kitsune\Core\Tenancy\Context;

#[OrgScopedThroughPivot(table: 'org_user', foreignKey: 'user_id')]
final class DraftFixtureOperator extends Authenticatable
{
    use EnforcesScope;

    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;
}

/* Candidate-owned host phases. The checker invokes and verifies each phase. */
return [
    'operator_class' => DraftFixtureOperator::class,
    'before_migrate' => static function (): void {
        Schema::create('users', static function (SchemaTable $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
        });
    },
    'before_blueprints' => static function (): void {
        foreach (['org', 'site', 'role'] as $scope) {
            Schema::create($scope.'_user', static function (SchemaTable $table) use ($scope): void {
                $scopeKey = $scope.'_id';
                $table->foreignId($scopeKey)->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->primary([$scopeKey, 'user_id']);
            });
        }
    },
    'seed' => static function (string $root): array {
        $context = app(Context::class);
        $org = Org::query()->where('slug', 'studio')->sole();
        $context->setOrg($org);
        $site = Site::query()->where('handle', 'authoring')->sole();
        $sibling = Site::create(['slug' => 'reading-room', 'handle' => 'reading-room', 'name' => 'Reading room']);
        $context->setSite($site);
        if (! EntryType::query()->where('handle', 'page')->exists()
            || ! EntryType::query()->where('handle', 'asset')->where('is_media', true)->exists()) {
            throw new RuntimeException('The built-in CMS and DAM blueprints did not apply.');
        }

        $actor = DraftFixtureOperator::create([
            'email' => 'author@example.test', 'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT),
        ]);
        DB::table('org_user')->insert(['org_id' => $org->id, 'user_id' => $actor->id]);
        DB::table('site_user')->insert([
            ['site_id' => $site->id, 'user_id' => $actor->id],
            ['site_id' => $sibling->id, 'user_id' => $actor->id],
        ]);
        Role::query()->where('handle', 'studio_author')->sole()->assignTo($actor->id);
        $damViewer = Role::query()->where('handle', 'dam_viewer')->sole();
        $damViewer->assignTo($actor->id);
        Auth::guard('web')->setUser($actor);

        $image = $root.'/handout.png';
        file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXWQAAAAASUVORK5CYII=', true));
        $librarian = DraftFixtureOperator::create([
            'email' => 'librarian@example.test', 'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT),
        ]);
        DB::table('org_user')->insert(['org_id' => $org->id, 'user_id' => $librarian->id]);
        DB::table('site_user')->insert(['site_id' => $site->id, 'user_id' => $librarian->id]);
        Role::query()->where('handle', 'dam_contributor')->sole()->assignTo($librarian->id);
        Auth::guard('web')->setUser($librarian);
        $asset = MediaLibrary::store($image, 'handout.png', EntryType::query()->where('handle', 'asset')->sole(), siteOnly: true);
        Auth::guard('web')->setUser($actor);
        if ($asset->site_id !== $site->id || ! $asset->mediaFile()->exists()) {
            throw new RuntimeException('The DAM asset did not store for the authored Site.');
        }

        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');
    },
];
