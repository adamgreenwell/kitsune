<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kitsune\Core\Auth\Permissions;
use Kitsune\Core\Fields\FieldConfig;
use Kitsune\Core\Filament\Schemas\FieldValueRenderer;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\FieldStorage;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Role;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use Kitsune\Core\Tests\Fixtures\PanelTenancy;
use Kitsune\Core\Tests\Fixtures\TestUser;

/**
 * What the relation picker offers, asked of the picker itself.
 *
 * ⚠️ A PHP TEST RATHER THAN A BROWSER ONE, deliberately, because the interesting variable is
 * the DATABASE DRIVER. `e2e/relation-picker.spec.js` drives the real control but runs against
 * SQLite only, so it cannot see a divergence between engines — and the defect this file was
 * written for was exactly that: `LIKE` is case-sensitive on PostgreSQL and case-insensitive
 * on SQLite and a default MySQL collation, so an author on Postgres could not find
 * "Course maintenance" by typing `course` while the same interaction worked elsewhere.
 * The four-engine matrix runs this; the browser suite could not have caught it.
 */
beforeEach(function (): void {
    $this->org = Org::create(['name' => 'Publisher', 'slug' => 'publisher']);
    app(Context::class)->setOrg($this->org);
    $this->site = Site::create(['org_id' => $this->org->id, 'handle' => 's', 'slug' => 's', 'name' => 'S']);
    app(Context::class)->setSite($this->site);

    $this->article = EntryType::create([
        'org_id' => $this->org->id, 'handle' => 'article',
        'name' => 'Article', 'plural_name' => 'Articles',
    ]);
    $this->note = EntryType::create([
        'org_id' => $this->org->id, 'handle' => 'note',
        'name' => 'Note', 'plural_name' => 'Notes',
    ]);

    Entry::create(['entry_type_id' => $this->article->id, 'title' => 'Course maintenance in week 3']);
    Entry::create(['entry_type_id' => $this->note->id, 'title' => 'Course notes, private']);

    /*
     * ⚠️ A PICKER IS USED BY SOMEBODY, and these tests had no user at all until the picker started applying
     * the viewer's `view` grants (ADR-033, #81). That is not incidental setup: a policy governs a record
     * somebody already holds and never the query that finds one, so this control is where the grant has to
     * be applied — and with nobody signed in the honest answer is that nothing is viewable.
     *
     * The owner role keeps every assertion below about the TARGET-TYPE constraint, which is what this file
     * is for. The permission constraint has its own test at the bottom.
     */
    config(['auth.providers.users.model' => TestUser::class]);

    /** @var TestUser $user */
    $user = TestUser::create(['email' => 'picker@kitsune.test']);
    $this->user = $user;

    DB::table('org_user')->insert(['org_id' => $this->org->getKey(), 'user_id' => $user->getKey()]);

    $owner = Role::create(['handle' => 'owner', 'name' => 'Owner', 'is_owner' => true]);
    $owner->assignTo($user->getKey());

    Auth::guard('web')->setUser($user);
});

afterEach(function (): void {
    Auth::guard('web')->logout();
    app(Context::class)->forget();
});

/** The picker for a relation field, built the way the admin builds it. */
function picker(Org $org, array $settings = [], int $cardinality = -1): Select
{
    $storage = FieldStorage::create([
        'org_id' => $org->id,
        'handle' => 'related_'.bin2hex(random_bytes(4)),
        'type' => 'relation',
        'pii_class' => 'none',
        'cardinality' => $cardinality,
        'settings' => $settings,
    ]);

    $component = FieldValueRenderer::formComponent(new FieldConfig($storage));

    expect($component)->toBeInstanceOf(Select::class);

    return $component;
}

it('finds a target whatever case the author types', function (): void {
    /*
     * ⚠️ THE ENGINE-DIVERGENCE CASE, and the reason the assertion uses a case that does NOT
     * match the stored title. The browser tests only ever typed substrings whose case already
     * matched, so they passed on every engine while Postgres was broken. Found by review.
     */
    $found = picker($this->org)->getSearchResults('course');

    expect(array_values($found))->toContain('Course maintenance in week 3');
});

it('finds a target by an exactly-matching substring too', function (): void {
    // The case that already worked, kept so a "fix" that only handles folded case fails.
    $found = picker($this->org)->getSearchResults('Course maintenance');

    expect(array_values($found))->toContain('Course maintenance in week 3');
});

it('limits returned options without splitting the follow and pin choices for one entry', function (): void {
    $plain = Entry::create(['entry_type_id' => $this->article->id, 'title' => 'Picker budget 00 ordinary']);
    $translated = [];
    for ($number = 1; $number <= 27; $number++) {
        $translated[$number] = Entry::create([
            'entry_type_id' => $this->article->id,
            'title' => sprintf('Picker budget %02d translated', $number),
            'translation_group' => (string) Str::uuid(),
        ])->id;
    }

    $picker = picker($this->org);
    $mixedOptions = array_keys($picker->getSearchResults('picker budget'));
    $translatedOptions = array_keys($picker->getSearchResults('translated'));

    expect($mixedOptions)->toHaveCount(49)
        ->and(array_slice($mixedOptions, 0, 3))->toBe([$plain->id, 'follow:'.$translated[1], 'pin:'.$translated[1]])
        ->and(array_slice($mixedOptions, -2))->toBe(['follow:'.$translated[24], 'pin:'.$translated[24]])
        ->and($translatedOptions)->toHaveCount(50)
        ->and(array_slice($translatedOptions, -2))->toBe(['follow:'.$translated[25], 'pin:'.$translated[25]]);
});

it('can read Site entries and shared media in order through the Org index', function (): void {
    $image = EntryType::create([
        'org_id' => $this->org->id, 'handle' => 'image', 'name' => 'Image', 'plural_name' => 'Images',
        'is_media' => true,
    ]);
    Entry::create(['entry_type_id' => $image->id, 'site_id' => null, 'title' => 'Course illustration']);
    PanelTenancy::enter($this->site);

    $component = picker($this->org);
    $connection = DB::connection();
    $connection->enableQueryLog();

    try {
        expect(array_values($component->getSearchResults('course')))->toBe([
            'Course illustration',
            'Course maintenance in week 3',
            'Course notes, private',
        ]);
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $search = collect($queries)->sole(fn (array $query): bool => in_array('%course%', $query['bindings'], true));
    $sql = $search['query'];
    $bindings = $search['bindings'];
    $orderedColumns = ['org_id', 'title', 'id', 'deleted_at', 'site_id', 'type_handle', 'translation_group'];
    $index = collect($connection->getSchemaBuilder()->getIndexes('entries'))
        ->sole(fn (array $index): bool => $index['columns'] === $orderedColumns)['name'];
    $driver = $connection->getDriverName();

    // Tiny fixtures can favor a table scan. Ask native engines whether this index can provide the order.
    if ($driver === 'pgsql') {
        $connection->statement('SET LOCAL enable_seqscan = off');
        $connection->statement('SET LOCAL enable_bitmapscan = off');
        $connection->statement('SET LOCAL enable_sort = off');
        $plan = (string) $connection->selectOne('EXPLAIN (FORMAT JSON) '.$sql, $bindings)->{'QUERY PLAN'};

        expect($plan)->toContain($index)->not->toContain('"Node Type": "Sort"');

        return;
    }

    if ($driver === 'mysql' || $driver === 'mariadb') {
        $grammar = $connection->getQueryGrammar();
        $table = 'from '.$grammar->wrapTable('entries');
        $sql = str_replace($table, $table.' force index ('.$grammar->wrap($index).')', $sql);
        $plan = collect($connection->select('EXPLAIN '.$sql, $bindings));

        expect($plan->contains(fn ($row): bool => ($row->key ?? null) === $index))->toBeTrue()
            ->and(strtolower($plan->pluck('Extra')->implode(' | ')))
            ->not->toContain('filesort')
            ->not->toContain('temporary');

        return;
    }

    $plan = collect($connection->select('EXPLAIN QUERY PLAN '.$sql, $bindings))->pluck('detail')->implode(' | ');

    expect($plan)->toContain($index)->not->toContain('TEMP B-TREE');
});

it('offers only the entry types the field targets', function (): void {
    /*
     * The picker mirrors `RelationType::elementValidationRules()` rather than restating it: a
     * picker offering a wider set would let an author choose something the save then refuses.
     *
     * ⚠️ THIS COVERS THE SEARCH ONLY, and the label resolvers are a VALIDATION path too —
     * Filament uses `getOptionLabelsUsing()` to validate a multiple select's submitted options,
     * so an unconstrained resolver let a forged id pass form validation and fail later inside
     * `EntryRelation::guardTargetType()`, as an exception after the entry had saved. Review
     * found that, and the predicate is now defined ONCE and applied to all three callbacks.
     *
     * It is not asserted here because `getOptionLabel()` and `getOptionLabels()` resolve the
     * component's own STATE, which needs a form container rather than a bare component — unlike
     * `getSearchResults()`, which takes its argument. Stated rather than silently skipped: what
     * protects the label path today is that it shares this predicate, not a test.
     */
    $constrained = array_values(picker($this->org, ['targetTypes' => ['article']])->getSearchResults('course'));

    expect($constrained)->toContain('Course maintenance in week 3')
        ->and($constrained)->not->toContain('Course notes, private');

    // An empty target list means "any type", which is what the validation rule does.
    $unconstrained = array_values(picker($this->org)->getSearchResults('course'));

    expect($unconstrained)->toContain('Course maintenance in week 3')
        ->and($unconstrained)->toContain('Course notes, private');
});

it('does not offer an entry on a SIBLING SITE of the same org', function (): void {
    /*
     * ⚠️ THE BOUNDARY THAT ACTUALLY APPLIES, and the cross-org test below does not prove it.
     * `Entry` is `#[SiteScoped]`, so site is the scope the picker inherits — and a test that
     * changes the org AND the site at once passes even against a merely org-scoped query.
     * Review found exactly that: the attacker-side assertion for the boundary under test was
     * missing, which AGENTS.md requires for every scope boundary.
     *
     * Same org, second site, searched from the first.
     */
    $sibling = Site::create(['org_id' => $this->org->id, 'handle' => 'sib', 'slug' => 'sib', 'name' => 'Sib']);
    app(Context::class)->setSite($sibling);
    Entry::create(['entry_type_id' => $this->article->id, 'title' => 'Course notes on the sibling site']);

    // Back to the original site, which is where the picker is being used.
    app(Context::class)->setSite($this->site);

    $found = array_values(picker($this->org)->getSearchResults('course'));

    expect($found)->toContain('Course maintenance in week 3')
        ->and($found)->not->toContain('Course notes on the sibling site');
});

it('does not offer another org\'s entries', function (): void {
    /*
     * The wider boundary, kept as well as the sibling-site one above: ADR-021 says cross-org
     * leakage has no framework safety net, and a picker is a search box pointed at a table.
     */
    $rival = Org::create(['name' => 'Rival', 'slug' => 'rival']);
    app(Context::class)->setOrg($rival);
    $rivalSite = Site::create(['org_id' => $rival->id, 'handle' => 'r', 'slug' => 'r', 'name' => 'R']);
    app(Context::class)->setSite($rivalSite);
    $rivalType = EntryType::create([
        'org_id' => $rival->id, 'handle' => 'article',
        'name' => 'Article', 'plural_name' => 'Articles',
    ]);
    Entry::create(['entry_type_id' => $rivalType->id, 'title' => 'Course secrets of a rival']);
    $rivalImage = EntryType::create([
        'org_id' => $rival->id, 'handle' => 'image', 'name' => 'Image', 'plural_name' => 'Images',
        'is_media' => true,
    ]);
    Entry::create(['entry_type_id' => $rivalImage->id, 'site_id' => null, 'title' => 'Course illustration of a rival']);

    app(Context::class)->setOrg($this->org);
    app(Context::class)->setSite($this->site);

    $found = array_values(picker($this->org)->getSearchResults('course'));

    expect($found)->toContain('Course maintenance in week 3')
        ->and($found)->not->toContain('Course secrets of a rival')
        ->and($found)->not->toContain('Course illustration of a rival');
});

it('states a finite cardinality as a bound on the control', function (): void {
    /*
     * ⚠️ WITHOUT THIS THE BOUND WAS ENFORCED ONLY AFTER THE AUTHOR HAD DONE THE WORK.
     * `multiple()` is unbounded, so a relation declared with cardinality 2 let an author pick
     * a third target; the save then reached `EntryRelation::guardCardinality()`, which THROWS.
     * They saw a 500 instead of "you may select at most 2".
     *
     * The repeater path already applied `maxItems()`, so one control kind honoured the
     * declared bound and the other did not. Found by review — and missed here because the
     * seeded relation field is unlimited, so no fixture exercised a finite one.
     */
    expect(picker($this->org, [], 2)->getMaxItems())->toBe(2);

    // -1 is the explicit unlimited, and must not become a bound of any kind.
    expect(picker($this->org, [], -1)->getMaxItems())->toBeNull();
});

it('is not a multi-select at all when cardinality is 1', function (): void {
    // The other end of the same question: one target is a scalar control, not a bounded list.
    $single = picker($this->org, [], 1);

    expect($single->isMultiple())->toBeFalse()
        ->and($single->getMaxItems())->toBeNull();
});

it('offers no entry of a type the author may not view', function (): void {
    /*
     * ⚠️ A POLICY IS NOT A QUERY SCOPE, which is the whole of this finding. `EntryPolicy::view()` is asked
     * about a record somebody already holds, and Eloquent never consults one while BUILDING a query — so a
     * picker that queried `Entry` directly named the titles of a type the same user is refused at the URL.
     * An article editor could enumerate note titles through the search box.
     *
     * The field targets nothing in particular here, which is the harder case: "any type" used to mean no
     * constraint at all.
     */
    $editor = TestUser::create(['email' => 'editor@kitsune.test']);
    DB::table('org_user')->insert(['org_id' => $this->org->getKey(), 'user_id' => $editor->getKey()]);

    $role = Role::create(['handle' => 'article-only', 'name' => 'Article only']);
    $role->grant('entry.article.view');
    $role->assignTo($editor->getKey());

    Auth::guard('web')->setUser($editor);

    $options = array_values(picker($this->org)->getSearchResults('Course'));

    expect($options)->toContain('Course maintenance in week 3')
        ->and($options)->not->toContain('Course notes, private');
});

it('offers nothing at all to somebody who is not signed in', function (): void {
    // Fail closed: the same answer `Permissions::allows()` gives with no user, rather than the convenient
    // one. A picker rendered outside a panel is not a shape production produces, and it must not be the
    // shape that discloses every title in the org.
    Auth::guard('web')->logout();

    expect(array_values(picker($this->org)->getSearchResults('Course')))->toBe([]);
});

/** One relation field's storage, kept so the relations and the labels can name the same one. */
function relationStorage(Org $org, array $settings = []): FieldStorage
{
    return FieldStorage::create([
        'org_id' => $org->id,
        'handle' => 'linked_'.bin2hex(random_bytes(4)),
        'type' => 'relation',
        'pii_class' => 'none',
        'cardinality' => -1,
        'settings' => $settings,
    ]);
}

it('keeps a relation the entry already holds, while withholding its title', function (): void {
    /*
     * ⚠️ A MISSING LABEL IS AN INVALID OPTION, AND THAT FROZE THE WHOLE RECORD — the defect review found.
     * `SyncsFieldRelations::mutateFormDataBeforeFill()` hydrates every id the entry is related through,
     * including one pointing at a type this editor may not view: an owner links an article to a note, and
     * the article's editor holds `entry.article.*` alone. Filament validates a select's submitted options
     * through these callbacks, so the withheld id failed the `in` rule — and the editor could not save a
     * TITLE change, on a field they were not editing. A permission narrowing one relation silently froze
     * the record.
     *
     * ⚠️ SO THE LABEL IS WITHHELD AND THE VALUE IS KEPT. The grant protects the TITLE — the enumeration
     * channel — and the id is already in the form state by the time this runs.
     */
    $storage = relationStorage($this->org);

    $source = Entry::create(['entry_type_id' => $this->article->id, 'title' => 'The source article']);
    $visible = Entry::create(['entry_type_id' => $this->article->id, 'title' => 'A sibling article']);
    $withheld = Entry::create(['entry_type_id' => $this->note->id, 'title' => 'Course notes, private']);

    // Linked by somebody who may see both — an owner, which the fixture's user is.
    $source->syncFieldRelations($storage, [$visible->getKey(), $withheld->getKey()]);

    // Now the editor, who may view articles only.
    $editor = TestUser::create(['email' => 'labels@kitsune.test']);
    DB::table('org_user')->insert(['org_id' => $this->org->getKey(), 'user_id' => $editor->getKey()]);
    $role = Role::create(['handle' => 'articles-only', 'name' => 'Articles only']);
    $role->grant('entry.article.view');
    $role->assignTo($editor->getKey());
    Auth::guard('web')->setUser($editor);
    Permissions::forget();

    $labels = FieldValueRenderer::relationLabels(
        [$visible->getKey(), $withheld->getKey()],
        new FieldConfig($storage),
        $source,
    );

    // Both ids are labelled, which is what lets the form save; only one of them is NAMED.
    expect(array_keys($labels))->toBe([$visible->getKey(), $withheld->getKey()])
        ->and($labels[$visible->getKey()])->toBe('A sibling article')
        ->and($labels[$withheld->getKey()])->not->toContain('Course notes');

    expect($labels[$withheld->getKey()])->toContain('you may not view');
});

it('does not label an id the entry is not related to', function (): void {
    /*
     * ⚠️ THE EXCEPTION IS FOR A LINK THE RECORD ALREADY HOLDS, THROUGH THIS FIELD, and that is what keeps
     * the previous round's fix intact: a FORGED id still fails validation rather than passing it and being
     * refused later by `EntryRelation::guardTargetType()` — an exception after the entry had saved.
     */
    $storage = relationStorage($this->org);

    $source = Entry::create(['entry_type_id' => $this->article->id, 'title' => 'The source article']);
    $unrelated = Entry::create(['entry_type_id' => $this->note->id, 'title' => 'Course notes, unrelated']);

    $editor = TestUser::create(['email' => 'forged@kitsune.test']);
    DB::table('org_user')->insert(['org_id' => $this->org->getKey(), 'user_id' => $editor->getKey()]);
    $role = Role::create(['handle' => 'articles-only-2', 'name' => 'Articles only']);
    $role->grant('entry.article.view');
    $role->assignTo($editor->getKey());
    Auth::guard('web')->setUser($editor);
    Permissions::forget();

    $labels = FieldValueRenderer::relationLabels(
        [$unrelated->getKey()],
        new FieldConfig($storage),
        $source,
    );

    expect($labels)->toBe([]);

    // And with NO record at all — a create form — there is nothing to preserve either.
    expect(FieldValueRenderer::relationLabels([$unrelated->getKey()], new FieldConfig($storage), null))->toBe([]);
});

it('still refuses a held relation the FIELD no longer targets', function (): void {
    /*
     * ⚠️ ONLY THE PERMISSION IS RELAXED, NOT THE FIELD'S CONTRACT. A stored relation whose target type has
     * since been removed from `targetTypes` would be refused by `EntryRelation::guardTargetType()` on the
     * next write, so labelling it here would swap a validation message for an exception after the entry had
     * saved — the exact trade an earlier round reversed.
     */
    $storage = relationStorage($this->org);

    $source = Entry::create(['entry_type_id' => $this->article->id, 'title' => 'The source article']);
    $note = Entry::create(['entry_type_id' => $this->note->id, 'title' => 'Course notes, once allowed']);

    // Linked while the field accepted any type, then narrowed to articles only.
    $source->syncFieldRelations($storage, [$note->getKey()]);

    /*
     * ⚠️ WRITTEN BELOW THE MODEL, BECAUSE THE MODEL NO LONGER ALLOWS IT. The link armed the field's lock, and a
     * locked field refuses a narrowed `targetTypes` — this fixture used to reach the state through `$storage`, an
     * instance loaded before the lock was armed, whose stale copy of `is_locked` let the narrowing through. That was
     * the defect, and `guardShape()` asks the database now. A row narrowed before the lock existed, or by hand, is
     * still a state this renderer has to handle, so it is written the way such a row would have been.
     */
    DB::table('field_storage')->where('id', $storage->id)->update(['settings' => json_encode(['targetTypes' => ['article']])]);

    expect($source->relatedIdsForField($storage->fresh()))->toBe([$note->getKey()]);

    $labels = FieldValueRenderer::relationLabels(
        [$note->getKey()],
        new FieldConfig($storage->fresh()),
        $source,
    );

    expect($labels)->toBe([]);
});

it('names a relation an editor may view, without the record in hand', function (): void {
    /*
     * The ordinary case, kept so the exception above is not the only path exercised: a viewable target is
     * labelled from its title whether or not the caller could say what the record already holds. This is
     * also the create form's shape, where there is no record and nothing withheld.
     */
    $storage = relationStorage($this->org);
    $visible = Entry::create(['entry_type_id' => $this->article->id, 'title' => 'A sibling article']);

    expect(FieldValueRenderer::relationLabels([$visible->getKey()], new FieldConfig($storage), null))
        ->toBe([$visible->getKey() => 'A sibling article']);
});
