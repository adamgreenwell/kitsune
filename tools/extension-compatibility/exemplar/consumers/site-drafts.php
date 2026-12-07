<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\ServiceProvider;
use Kitsune\Core\Blueprints\BlueprintDefinition;
use Kitsune\Core\Blueprints\BlueprintRegistrar;
use Kitsune\Core\Blueprints\Declarations\EntryTypeDeclaration;
use Kitsune\Core\Blueprints\Declarations\FieldDeclaration;
use Kitsune\Core\Blueprints\Declarations\RoleDeclaration;
use Kitsune\Core\Blueprints\OnCollision;
use Kitsune\Core\Content\SiteDraftFields;
use Kitsune\Core\Content\SiteDraftSnapshot;
use Kitsune\Core\Content\SiteDraftWriter;

final class ConsumerDraftBlueprint implements BlueprintDefinition
{
    public function handle(): string
    {
        return 'studio-learning';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function entryTypes(): array
    {
        return [
            new EntryTypeDeclaration(
                handle: 'studio_reading',
                name: 'Reading',
                pluralName: 'Readings',
                fields: [],
                icon: null,
                description: null,
                ordering: 0,
                onCollision: OnCollision::Fail,
                isMedia: false,
                accepts: null,
            ),
            new EntryTypeDeclaration('studio_lesson', 'Lesson', 'Lessons', [
                new FieldDeclaration(
                    handle: 'summary',
                    type: 'text',
                    label: 'Summary',
                    piiClass: 'none',
                    cardinality: 1,
                    settings: ['maxLength' => 30],
                    isIndexed: false,
                    isRequired: true,
                    helpText: null,
                    ordering: 0,
                    group: null,
                ),
                new FieldDeclaration('readings', 'relation', 'Readings', 'none', cardinality: 2, settings: ['targetTypes' => ['studio_reading']]),
                new FieldDeclaration('handout', 'relation', 'Handout', 'none', settings: ['targetTypes' => ['asset']]),
            ]),
        ];
    }

    public function roles(): array
    {
        return [
            new RoleDeclaration(handle: 'studio_author', name: 'Studio author', grants: [
                'studio_lesson' => ['create', 'update', 'view'],
                'studio_reading' => ['create', 'update', 'view'],
            ], onCollision: OnCollision::Fail),
            new RoleDeclaration('dam_viewer', 'Studio collision fixture', ['studio_lesson' => ['view']], onCollision: OnCollision::Skip),
        ];
    }
}

final class ConsumerDraftProvider extends ServiceProvider
{
    public function boot(BlueprintRegistrar $registrar): void
    {
        $registrar->register(definition: new ConsumerDraftBlueprint);
    }
}

/* Retained author bytes: the provider, declaration, calls, and outcomes stay here. */
return static function (array $world): void {
    $require = static function (bool $condition, string $message): void {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    };
    $refuse = static function (Closure $operation, string $scenario): void {
        try {
            $operation();
        } catch (DomainException) {
            return;
        }

        throw new RuntimeException('Expected refusal: '.$scenario);
    };
    $require(array_keys($world) === ['site_id', 'sibling_id', 'asset_id', 'actor', 'librarian', 'activate', 'reapply',
        'collision_before', 'collision_after', 'followed_reading_id', 'reading_group', 'with_unavailable_reading']
        && is_int($world['site_id']) && is_int($world['sibling_id']) && is_int($world['asset_id'])
        && $world['actor'] instanceof Authenticatable && $world['librarian'] instanceof Authenticatable
        && $world['activate'] instanceof Closure && $world['reapply'] instanceof Closure
        && is_string($world['collision_before']) && is_string($world['collision_after'])
        && is_int($world['followed_reading_id']) && is_string($world['reading_group'])
        && $world['with_unavailable_reading'] instanceof Closure,
        'The checker did not supply the reviewed draft host inputs.');
    $require($world['collision_before'] !== 'Studio collision fixture'
        && $world['collision_after'] === $world['collision_before'],
        'The authored skip collision changed the existing DAM viewer role.');
    $siteId = $world['site_id'];
    $siblingId = $world['sibling_id'];
    $assetId = $world['asset_id'];
    $actor = $world['actor'];
    $librarian = $world['librarian'];
    $activate = $world['activate'];
    $reapply = $world['reapply'];
    $blueprint = new ConsumerDraftBlueprint;
    $activate('author');
    $fields = app(SiteDraftFields::class);
    $writer = app(SiteDraftWriter::class);
    $snapshot = app(SiteDraftSnapshot::class);
    $writeReading = static function (string $title) use ($fields, $writer, $actor, $siteId, $require): int {
        $schema = $fields->describe($siteId, 'studio_reading', $actor);
        $result = $writer->save($siteId, 'studio_reading', $actor, $schema['fingerprint'], ['title' => $title]);
        $require($result['errors'] === [] && is_int($result['id']), 'Could not create an independent reading draft.');

        return $result['id'];
    };
    $first = $writeReading('First reading');
    $second = $writeReading('Second reading');

    $reviewed = $fields->describe(
        siteId: $siteId,
        typeHandle: 'studio_lesson',
        actor: $actor,
        expected: $blueprint->entryTypes()[1]->fields,
    );
    $activate('librarian');
    $refuse(
        static fn () => $fields->describe($siteId, 'studio_lesson', $actor),
        'field inspection with a different actor',
    );
    $refuse(
        static fn () => $fields->validate($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], ['summary' => 'Wrong actor']),
        'field validation with a different actor',
    );
    $activate('author');
    $summary = $reviewed['fields']['summary'];
    $readings = $reviewed['fields']['readings'];
    $require($reviewed['matches'] === true
        && $summary['type'] === 'text' && $summary['cardinality'] === 1 && $summary['required'] === true && $summary['inline'] === true
        && $readings['type'] === 'relation' && $readings['cardinality'] === 2 && $readings['required'] === false && $readings['inline'] === false,
        'The host lesson does not match its reviewed fields.');
    foreach ([
        new FieldDeclaration('summary', 'text', 'Summary', 'none', settings: ['maxLength' => 31], isRequired: true),
        new FieldDeclaration('summary', 'text', 'Summary', 'none', cardinality: 2, settings: ['maxLength' => 30], isRequired: true),
        new FieldDeclaration('summary', 'text', 'Summary', 'none', settings: ['maxLength' => 30]),
        new FieldDeclaration('missing-summary', 'text', 'Summary', 'none', settings: ['maxLength' => 30], isRequired: true),
    ] as $different) {
        $mismatch = $fields->describe($siteId, 'studio_lesson', $actor, [$different]);
        $require($mismatch['matches'] === false && $mismatch['fingerprint'] === $reviewed['fingerprint'],
            'The definition review accepted a different field constraint.');
    }

    $validated = $fields->validate(
        siteId: $siteId,
        typeHandle: 'studio_lesson',
        actor: $actor,
        fingerprint: $reviewed['fingerprint'],
        values: ['summary' => 'Independent authoring'],
        entryId: null,
    );
    $require($validated['values']['summary'] === 'Independent authoring' && $validated['errors'] === [],
        'The inline field did not round-trip.');
    $missing = $fields->validate($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], []);
    $require(isset($missing['errors']['values.summary']), 'The required summary was accepted empty.');
    $nonInline = $fields->validate($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], [
        'summary' => 'Inline field', 'readings' => [$first],
    ]);
    $require($nonInline['values'] === [] && isset($nonInline['errors']['values.readings']),
        'Inline validation accepted a relation value.');

    $input = [
        'title' => 'Independent lesson', 'slug' => 'lesson',
        'values' => $validated['values'] + ['readings' => [$second, $first], 'handout' => [$assetId]],
    ];
    $save = $writer->save($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], $input);
    $require($save['errors'] === [] && is_int($save['id']) && is_int($save['revision']), 'The lesson draft did not save.');
    $read = static fn () => $snapshot->read(
        siteId: $siteId,
        typeHandle: 'studio_lesson',
        actor: $actor,
        entryId: $save['id'],
        relationHandles: ['readings', 'handout'],
    );
    $created = $read();
    $require($created['id'] === $save['id'] && $created['title'] === 'Independent lesson'
        && $created['slug'] === 'lesson' && $created['status'] === 'draft' && $created['revision'] === $save['revision']
        && $created['values']['summary'] === 'Independent authoring' && $created['relations']['readings'] === [$second, $first]
        && $created['relations']['handout'] === [$assetId],
        'The saved draft does not match the authored revision or relation order.');
    $activate('librarian');
    $refuse(
        static fn () => $writer->save($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'],
            ['title' => 'Wrong actor edit'], $save['id'], $save['revision']),
        'draft write with a different actor',
    );
    $refuse(
        static fn () => $snapshot->read($siteId, 'studio_lesson', $actor, $save['id']),
        'draft read with a different actor',
    );
    $activate('author');
    $require($read() === $created, 'A different actor changed the saved draft.');
    $partial = $fields->validate($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], [], entryId: $created['id']);
    $require($partial === ['values' => [], 'errors' => []], 'An existing draft required fields for a partial edit.');
    $inlineSnapshot = $snapshot->read($siteId, 'studio_lesson', $actor, $created['id'], relationHandles: []);
    $require($inlineSnapshot['values'] === ['summary' => 'Independent authoring'] && $inlineSnapshot['relations'] === [],
        'The selected snapshot changed its inline values or populated unselected relations.');
    $require($snapshot->read($siteId, 'studio_lesson', $actor, $created['id']) === $created,
        'The default snapshot did not include all attached relations.');
    $refuse(
        static fn () => $snapshot->read($siteId, 'studio_lesson', $actor, $created['id'], ['summary']),
        'selecting a field that is not a relation',
    );

    $invalidSave = $writer->save($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], [
        'title' => '', 'values' => ['readings' => [$first]],
    ], $created['id'], $created['revision']);
    $require($invalidSave['id'] === null && $invalidSave['revision'] === null
        && isset($invalidSave['errors']['title']) && $read() === $created,
        'Invalid input did not return field errors with the draft unchanged.');

    $otherFingerprint = hash('sha256', 'unreviewed lesson fields');
    $refuse(
        static fn () => $fields->validate($siteId, 'studio_lesson', $actor, $otherFingerprint, ['summary' => 'Unreviewed value'], $created['id']),
        'validation with an unreviewed field fingerprint',
    );
    $refuse(
        static fn () => $writer->save($siteId, 'studio_lesson', $actor, $otherFingerprint, ['title' => 'Unreviewed edit'], $created['id'], $created['revision']),
        'write with an unreviewed field fingerprint',
    );
    $require($read() === $created, 'A different field fingerprint changed the saved draft.');

    $update = $writer->save(
        siteId: $siteId,
        typeHandle: 'studio_lesson',
        actor: $actor,
        fingerprint: $reviewed['fingerprint'],
        input: ['title' => 'Revised lesson', 'values' => ['readings' => [$first, $second]]],
        entryId: $save['id'],
        expectedRevision: $save['revision'],
    );
    $require($update['errors'] === [] && is_int($update['revision']) && $update['revision'] !== $save['revision'],
        'The reviewed update did not produce a new revision.');
    $edited = $read();
    $require($edited['title'] === 'Revised lesson' && $edited['revision'] === $update['revision']
        && $edited['id'] === $save['id'] && $edited['slug'] === 'lesson' && $edited['status'] === 'draft'
        && $edited['relations']['readings'] === [$first, $second] && $edited['values']['summary'] === 'Independent authoring',
        'The partial edit did not retain the lesson identity, summary and ordered relations.');
    $require($edited['relations']['handout'] === [$assetId], 'The partial edit dropped the DAM asset link.');
    $require($edited['id'] !== $edited['revision'], 'The fixture must distinguish draft and revision IDs.');
    $positional = $writer->save($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], [
        'title' => 'Positionally revised lesson',
    ], $edited['id'], $edited['revision']);
    $edited = $read();
    $require($positional === ['id' => $edited['id'], 'revision' => $edited['revision'], 'errors' => []]
        && $edited['title'] === 'Positionally revised lesson' && $edited['relations']['readings'] === [$first, $second],
        'The positional update lost the draft identity or relation order.');
    $refuse(
        static fn () => $writer->save($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], ['title' => 'Stale edit'], $save['id'], $save['revision']),
        'write against an older revision',
    );
    $require($read() === $edited, 'The stale editor changed the saved revision.');

    $activate('sibling');
    $siblingSchema = $fields->describe($siblingId, 'studio_lesson', $actor);
    $separate = $writer->save($siblingId, 'studio_lesson', $actor, $siblingSchema['fingerprint'], [
        'title' => 'Reading room lesson', 'slug' => 'lesson', 'values' => ['summary' => 'Separate Site'],
    ]);
    $require($separate['errors'] === [] && is_int($separate['id']) && $separate['id'] !== $save['id'],
        'The sibling Site could not use the same declared lesson type and slug.');
    $activate('author');
    $require($read() === $edited, 'The independent Site write changed the original lesson.');

    $reapply();
    $activate('author');
    $require($read() === $edited, 'Reapplying the blueprints changed the retained lesson.');

    $follow = ['entry' => $world['followed_reading_id'], 'mode' => 'follow'];
    $group = ['group' => $world['reading_group']];
    $mixed = $writer->save($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], [
        'title' => 'Mixed reading references', 'slug' => 'mixed-readings',
        'values' => ['summary' => 'Followed and pinned', 'readings' => [$follow, $second], 'handout' => [$assetId]],
    ]);
    $require($mixed['errors'] === [] && is_int($mixed['id']) && is_int($mixed['revision']),
        'Could not save a draft with both a followed and a pinned reading.');
    $readMixed = static fn (?array $handles = null): array => $snapshot->read($siteId, 'studio_lesson', $actor, $mixed['id'], $handles);
    $require($readMixed()['relations']['readings'] === [$group, $second],
        'The snapshot did not return the followed group and pin in saved order.');
    $reordered = $writer->save($siteId, 'studio_lesson', $actor, $reviewed['fingerprint'], [
        'values' => ['readings' => [$second, $follow]],
    ], $mixed['id'], $mixed['revision']);
    $before = $readMixed();
    $require($reordered['errors'] === [] && $reordered['id'] === $before['id']
        && $reordered['revision'] === $before['revision'] && $before['relations']['readings'] === [$second, $group],
        'The snapshot did not preserve the reversed pin and group order.');

    $world['with_unavailable_reading']($mixed['id'], $second, static function () use ($readMixed, $refuse, $require, $before): void {
        $refuse(static fn () => $readMixed(['readings']), 'selected relation with an unavailable reading');
        $refuse(static fn () => $readMixed(), 'default snapshot with an unavailable reading');
        $require($readMixed([]) === array_replace($before, ['relations' => []]),
            'The unavailable reading changed the inline draft snapshot.');
        $require($readMixed(['handout']) === array_replace($before, ['relations' => ['handout' => $before['relations']['handout']]]),
            'The unavailable reading changed a separately selected relation.');
    });
    $require($readMixed() === $before, 'The refused snapshots changed the saved draft or its relations.');
};
