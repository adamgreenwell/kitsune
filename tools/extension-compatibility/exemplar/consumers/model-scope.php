<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Kitsune\Core\Tenancy\Attributes\OrgScoped;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Attributes\SiteScoped;
use Kitsune\Core\Tenancy\Attributes\Unscoped;
use Kitsune\Core\Tenancy\Concerns\EnforcesScope;
use Kitsune\Core\Validation\Rule;

#[SiteScoped]
final class ConsumerLesson extends Model
{
    use EnforcesScope;

    protected $table = 'fixture_lessons';

    protected $fillable = ['slug'];

    public $timestamps = false;
}

#[OrgScoped]
final class ConsumerLibrary extends Model
{
    use EnforcesScope;

    protected $table = 'fixture_libraries';

    protected $fillable = ['slug'];

    public $timestamps = false;
}

#[OrgScopedThroughPivot(table: 'fixture_org_collaborator', foreignKey: 'collaborator_id')]
final class ConsumerCollaborator extends Model
{
    use EnforcesScope;

    protected $table = 'fixture_collaborators';

    protected $fillable = ['slug'];

    public $timestamps = false;
}

#[Unscoped]
final class ConsumerFormat extends Model
{
    use EnforcesScope;

    protected $table = 'fixture_formats';

    protected $fillable = ['slug'];

    public $timestamps = false;
}

/* Retained author bytes: model declarations, API calls, and expected outcomes stay here. */
return static function (array $world): void {
    $require = static function (bool $condition, string $message): void {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    };
    $refuse = static function (Closure $operation, string $message): void {
        try {
            $operation();
        } catch (RuntimeException) {
            return;
        }

        throw new RuntimeException($message);
    };
    $activate = $world['activate'] ?? null;
    $siteIds = $world['site_ids'] ?? null;
    $orgIds = $world['org_ids'] ?? null;
    $formatId = $world['format_id'] ?? null;
    $collaboratorIds = $world['collaborator_ids'] ?? null;
    $require(array_keys($world) === ['activate', 'site_ids', 'org_ids', 'format_id', 'collaborator_ids']
        && $activate instanceof Closure && is_array($siteIds) && array_keys($siteIds) === ['notes', 'recordings', 'lessons']
        && is_array($orgIds) && array_keys($orgIds) === ['harbor', 'studio']
        && is_int($formatId) && is_array($collaboratorIds)
        && array_keys($collaboratorIds) === ['editor', 'instructor', 'librarian'],
        'The checker did not supply the reviewed scope identities and activation function.');

    $activate('notes');
    $firstLibrary = ConsumerLibrary::create(['slug' => 'reference']);
    $first = ConsumerLesson::create(['slug' => 'handout']);
    $foreignLesson = new ConsumerLesson(['slug' => 'foreign-write']);
    $foreignLesson->org_id = $orgIds['studio'];
    $foreignLesson->site_id = $siteIds['lessons'];
    $refuse(static fn () => $foreignLesson->save(), 'A Site-scoped model wrote to another Org.');
    $siblingLesson = new ConsumerLesson(['slug' => 'sibling-write']);
    $siblingLesson->org_id = $orgIds['harbor'];
    $siblingLesson->site_id = $siteIds['recordings'];
    $refuse(static fn () => $siblingLesson->save(), 'A Site-scoped model wrote to a sibling Site.');
    $foreignLibrary = new ConsumerLibrary(['slug' => 'foreign-write']);
    $foreignLibrary->org_id = $orgIds['studio'];
    $refuse(static fn () => $foreignLibrary->save(), 'An Org-scoped model wrote to another Org.');
    $require(DB::table('fixture_lessons')->whereIn('slug', ['foreign-write', 'sibling-write'])->count() === 0
        && DB::table('fixture_libraries')->where('slug', 'foreign-write')->count() === 0,
        'A refused scope-key write still reached storage.');
    $validSlug = static fn (string $slug, ?int $except = null, ?string $within = null): bool => Validator::make(
        ['slug' => $slug], ['slug' => [Rule::scopedUnique(
            model: ConsumerLesson::class,
            column: 'slug',
            ignoreId: $except,
            using: $within === null ? null : static fn (Builder $query) => $query->where('slug', $within),
            normalise: static fn ($value) => strtolower($value),
        )]],
    )->passes();
    $validLesson = static fn (int $id): bool => Validator::make(['lesson' => $id], [
        'lesson' => [Rule::scopedExists(model: ConsumerLesson::class, column: 'id', using: static fn (Builder $query) => $query->where('slug', 'handout'))],
    ])->passes();
    $collaborators = static fn (): array => ConsumerCollaborator::query()->orderBy('id')->pluck('id')->all();
    $require(! $validSlug('HANDOUT') && $validSlug('HANDOUT', $first->id) && $validLesson($first->id),
        'The first Site did not receive its reviewed validation behavior.');
    $appendix = ConsumerLesson::create(['slug' => 'appendix']);
    $require($validSlug('HANDOUT', within: 'appendix') && ! $validSlug('APPENDIX', within: 'appendix')
        && ! $validLesson($appendix->id), 'The validators ignored an author filter.');

    $activate('recordings');
    $require($validSlug('HANDOUT') && ConsumerLibrary::query()->sole()->id === $firstLibrary->id
        && $collaborators() === [$collaboratorIds['editor'], $collaboratorIds['librarian']]
        && ConsumerFormat::query()->sole()->id === $formatId,
        'The sibling Site did not retain its independent lesson and Org-shared records.');
    $require(! $validLesson($first->id), 'A lesson from the previous Site still validated.');
    $second = ConsumerLesson::create(['slug' => 'handout']);
    $require($second->org_id === $orgIds['harbor'] && $second->site_id === $siteIds['recordings']
        && ConsumerLesson::query()->sole()->id === $second->id && $validLesson($second->id)
        && ! $validSlug('handout'), 'The sibling did not validate its own saved lesson.');

    $activate('lessons');
    $require($validSlug('handout') && ! $validLesson($first->id) && ! $validLesson($second->id)
        && ConsumerLibrary::query()->count() === 0
        && $collaborators() === [$collaboratorIds['instructor'], $collaboratorIds['librarian']]
        && ConsumerFormat::query()->sole()->id === $formatId,
        'The independent Org did not receive the intended records.');
    $third = ConsumerLesson::create(['slug' => 'handout']);
    $require($third->org_id === $orgIds['studio'] && $third->site_id === $siteIds['lessons']
        && ConsumerLesson::query()->sole()->id === $third->id && $validLesson($third->id),
        'The independent Org did not validate its own lesson.');

    $activate('harbor');
    $require(ConsumerLesson::query()->count() === 0 && ConsumerLibrary::query()->sole()->id === $firstLibrary->id,
        'The Org-only view did not retain Org-owned records.');
    $activate('none');
    $require(ConsumerLesson::query()->count() === 0 && ConsumerLibrary::query()->count() === 0
        && ConsumerCollaborator::query()->count() === 0 && ConsumerFormat::query()->sole()->id === $formatId
        && ! $validLesson($first->id),
        'The bootstrap view did not retain global-only records.');
};
