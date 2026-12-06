// @ts-check
const { execFileSync, spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { BLOG_OWNER, plantCrossOrgRows, seedReaderDownload, seedReaderGrant } = require('./accounts');
const { seedStorefrontAdmin } = require('./storefront-fixture');
const { seedPublicCatalogue } = require('./public-catalogue-fixture');

/*
 * Rebuilds the skeleton's database before the browser suite runs.
 *
 * The admin specs assert on isolation between two seeded orgs, so they need
 * a known dataset. Rebuilding rather than reusing keeps the suite honest:
 * a test that passes only against a database someone left lying around is
 * not a test.
 */
module.exports = async () => {
    const skeleton = path.join(__dirname, '..', 'skeleton');
    const run = (args) => execFileSync('php', ['artisan', ...args], { cwd: skeleton, stdio: 'inherit' });

    // Check before migrate:fresh. A stale config cache could ignore the browser cache override, or
    // send the limiter to a database other than the disposable fixture the setup rebuilds.
    const cacheProbe = spawnSync('php', ['artisan', 'tinker', '--execute', [
        '$default = config("database.default");',
        '$database = config("cache.stores.database");',
        '$limiter = config("cache.limiter") ?? config("cache.default");',
        'if (config("cache.default") !== "database") { echo "default cache store"; }',
        'elseif ($limiter !== "database") { echo "rate limiter store"; }',
        'elseif (($database["driver"] ?? null) !== "database"',
        '    || ($database["connection"] ?? $default) !== $default',
        '    || ($database["lock_connection"] ?? $default) !== $default',
        '    || ($database["table"] ?? null) !== "cache"',
        '    || ($database["lock_table"] ?? "cache_locks") !== "cache_locks") { echo "fixture cache tables"; }',
        'else { echo "browser cache ready"; }',
    ].join(' ')], { cwd: skeleton, encoding: 'utf8' });
    const cacheStatus = cacheProbe.status === 0 ? cacheProbe.stdout.trim() : '';
    if (cacheStatus !== 'browser cache ready') {
        const checks = ['default cache store', 'rate limiter store', 'fixture cache tables'];
        const failedCheck = checks.includes(cacheStatus) ? cacheStatus : 'application configuration probe';
        throw new Error('The browser suite requires its cache and limiter to use the fixture database. Failed check: ' + failedCheck);
    }

    /*
     * ⚠️ EMPTY FIRST, AND SEEDED SECOND. The Blog blueprint's org and its first owner are made by the command, on an
     * installation with no organisation and no account — the only place `--owner` works — so the seeder runs after it.
     */
    run(['migrate:fresh', '--no-interaction']);

    /*
     * ⚠️ PHASE 5's ONE COMMAND, WHOLE — ADR-039, and ADR-026 as amended: an empty installation to a blog its owner signs
     * in to. The password goes over standard input, never argv or the environment, as the command requires; and the
     * output is refused if it shows it, or a hash of it.
     */
    const applied = execFileSync('php', [
        'artisan', 'kitsune:blueprint', 'apply', 'blog', '--org=inkwell',
        `--owner=${BLOG_OWNER.email}`, '--owner-password-stdin', '--no-interaction',
    ], { cwd: skeleton, encoding: 'utf8', input: `${BLOG_OWNER.password}\n` });

    if (! applied.includes(`its first owner ${BLOG_OWNER.email}`) || ! applied.includes('Applied blog 1.0.0 into inkwell.')) {
        throw new Error(`global-setup: the Blog apply did not create inkwell with its owner and apply Blog:\n${applied}`);
    }

    if (applied.includes(BLOG_OWNER.password) || applied.includes('$2y$')) {
        throw new Error('global-setup: the Blog apply printed the owner\'s password, or its hash');
    }

    /*
     * ⚠️ AND `--owner` IS REFUSED ONCE AN ORG EXISTS, before standard input is read: given none, a read would refuse
     * with "no password on its first line", so the org's own refusal is the proof that the check came first.
     */
    let second = null;

    try {
        execFileSync('php', [
            'artisan', 'kitsune:blueprint', 'apply', 'blog', '--org=inkwell',
            '--owner=second@kitsune.test', '--owner-password-stdin', '--no-interaction',
        ], { cwd: skeleton, encoding: 'utf8', input: '', stdio: ['pipe', 'pipe', 'pipe'] });
    } catch (error) {
        second = error;
    }

    if (! second || second.status !== 1 || ! String(second.stdout).includes('Refusing `--owner`: organisation [inkwell] already exists')) {
        throw new Error(`global-setup: a second \`--owner\` into inkwell was not refused as an existing org:\n${second?.stdout ?? 'it exited 0'}`);
    }

    run(['db:seed', '--no-interaction']);

    /*
     * The person module, installed and enabled explicitly — ADR-038. `migrate:fresh` drops the `modules`
     * table, so the receipt has to be written again on every run: requiring the package puts its CODE in
     * vendor, and that is deliberately not the same as running it.
     */
    run(['kitsune:module', 'install', 'kitsune/person', '--no-interaction']);
    run(['kitsune:module', 'enable', 'kitsune/person', '--no-interaction']);

    // The optional catalogue's currency chooser is part of this browser run, never a default install choice.
    run(['kitsune:module', 'install', 'kitsune/commerce', '--no-interaction']);
    run(['kitsune:module', 'enable', 'kitsune/commerce', '--no-interaction']);
    seedStorefrontAdmin();
    seedPublicCatalogue();

    /*
     * ⚠️ THE BROWSER SUITE'S TEST MODULE, ENABLED HERE AND NOWHERE ELSE — ADR-040's admin half. `composer
     * skeleton:install` puts it in vendor switched off; it declares three credentials so the credentials page has
     * something to set, and it is never published. Enabled for the whole run, so every owner's sidebar carries the
     * *Credentials* link on every page of every spec — AGENTS.md §9's failure class, exercised by the whole suite.
     */
    run(['kitsune:module', 'install', 'kitsune/e2e-credential-slots', '--no-interaction']);
    run(['kitsune:module', 'enable', 'kitsune/e2e-credential-slots', '--no-interaction']);

    run(['kitsune:module', 'install', 'kitsune/e2e-editable-columns', '--no-interaction']);
    run(['kitsune:module', 'enable', 'kitsune/e2e-editable-columns', '--no-interaction']);

    /*
     * ⚠️ THE SKELETON'S OWN READERS (ADR-037): its `AppServiceProvider` declares the reader guard, so every owner's
     * sidebar carries the *Entitlements* link on every page of every spec, and `DatabaseSeeder` made readers 1–4. Publisher's
     * first reader gets a producer's grant the page did not make; anything but a grant stops the run here.
     */
    seedReaderGrant();

    /*
     * ⚠️ AND A FILE OFFERED TO READERS (ADR-041, the reader's download route): a private PDF kept to Publisher, offered by
     * its owner through `MediaVisibility::offer()`, and its name granted to reader 1 — `reader-downloads.spec.js` signs
     * reader 1 in and downloads it. Stored old, so no image list's first page changes; `entitlements.spec.js` erases
     * reader 1's rows before it counts them, so the grant is not among them, and the download spec grants it again.
     */
    seedReaderDownload();

    /*
     * ⚠️ AND PUBLISHER MEDIA'S OWNERS SEE READERS' ADDRESSES (ADR-037 decision 1): switched on by the operator's console,
     * the one thing that writes it, for the org alone — Rival keeps the platform's `hidden`, and `entitlements.spec.js`
     * opens both. Then Rival's reader is planted on both orgs' sites, here rather than in that spec, so the scans that
     * run before it (`accessibility.spec.js`) and after it (`rtl.spec.js`) meet a row that names nobody too.
     */
    const addresses = execFileSync('php', ['artisan', 'kitsune:readers', 'addresses', 'shown', '--org=publisher-media', '--no-interaction'], {
        cwd: skeleton, encoding: 'utf8',
    });

    if (! addresses.includes('Readers\' addresses on [publisher-media]: shown.')) {
        throw new Error(`global-setup: readers' addresses were not shown on publisher-media:\n${addresses}`);
    }

    plantCrossOrgRows();

    /*
     * ⚠️ THE BLOG BLUEPRINT, APPLIED BY ITS COMMAND — Phase 5, ADR-039. Not by the seeder: what `blog-blueprint.spec.js`
     * meets is then what the command wrote, through core's own registration under package discovery, on every build.
     * Applied above, with its owner; applied again here, because a second apply at the same version is a no-op and the
     * output says so; and the writer's role is assigned through `Role::assignTo()`, the audited path, because a
     * blueprint assigns nobody.
     */
    const again = execFileSync('php', ['artisan', 'kitsune:blueprint', 'apply', 'blog', '--org=inkwell', '--no-interaction'], {
        cwd: skeleton, encoding: 'utf8',
    });

    if (! again.includes('already applied at this version')) {
        throw new Error(`global-setup: a second Blog apply into inkwell was not a no-op:\n${again}`);
    }

    /*
     * ⚠️ AND THE MARKETING SITE, BY ITS COMMAND, INTO THE SAME ORG — kitsunecms.org's likely shape, and ADR-030's
     * blueprint. No `--owner`: the org exists, and the installation's one first owner is Blog's above. Applied twice for
     * the same reason Blog is: a second apply at the same version is a no-op, and the output says so.
     */
    const marketing = execFileSync('php', ['artisan', 'kitsune:blueprint', 'apply', 'marketing-site', '--org=inkwell', '--no-interaction'], {
        cwd: skeleton, encoding: 'utf8',
    });

    if (! marketing.includes('Applied marketing-site 1.1.0 into inkwell.')
        || ! marketing.includes('2 roles were created and nobody holds them: an owner assigns them under Roles (ADR-033).')) {
        throw new Error(`global-setup: the Marketing Site did not apply into inkwell:\n${marketing}`);
    }

    const marketingAgain = execFileSync('php', ['artisan', 'kitsune:blueprint', 'apply', 'marketing-site', '--org=inkwell', '--no-interaction'], {
        cwd: skeleton, encoding: 'utf8',
    });

    if (! marketingAgain.includes('already applied at this version')) {
        throw new Error(`global-setup: a second Marketing Site apply into inkwell was not a no-op:\n${marketingAgain}`);
    }

    /*
     * ⚠️ AND THE DAM, THE SAME WAY — ADR-039, the DAM as built. A media type in an org that already has Blog's and the
     * Marketing Site's types, beside the seeded global `image`, so `dam-blueprint.spec.js` meets the library where it
     * will usually be: added to a site that exists. Applied twice for the same reason again.
     */
    const dam = execFileSync('php', ['artisan', 'kitsune:blueprint', 'apply', 'dam', '--org=inkwell', '--no-interaction'], {
        cwd: skeleton, encoding: 'utf8',
    });

    if (! dam.includes('Applied dam 1.0.0 into inkwell.')
        || ! dam.includes('3 roles were created and nobody holds them: an owner assigns them under Roles (ADR-033).')) {
        throw new Error(`global-setup: the DAM did not apply into inkwell:\n${dam}`);
    }

    const damAgain = execFileSync('php', ['artisan', 'kitsune:blueprint', 'apply', 'dam', '--org=inkwell', '--no-interaction'], {
        cwd: skeleton, encoding: 'utf8',
    });

    if (! damAgain.includes('already applied at this version')) {
        throw new Error(`global-setup: a second DAM apply into inkwell was not a no-op:\n${damAgain}`);
    }

    /* Each writer their own blueprint's role, through `Role::assignTo()`, the audited path: a blueprint assigns nobody. */
    execFileSync('php', [
        'artisan', 'tinker', '--execute',
        "$o = Kitsune\\Core\\Models\\Org::where('slug', 'inkwell')->firstOrFail(); app(Kitsune\\Core\\Tenancy\\Context::class)->setOrg($o);"
            + " Kitsune\\Core\\Models\\Role::where('handle', 'blog_writer')->firstOrFail()"
            + "->assignTo(App\\Models\\User::where('email', 'blog-writer@kitsune.test')->value('id'));"
            + " Kitsune\\Core\\Models\\Role::where('handle', 'marketing_writer')->firstOrFail()"
            + "->assignTo(App\\Models\\User::where('email', 'marketing-writer@kitsune.test')->value('id'));"
            + " Kitsune\\Core\\Models\\Role::where('handle', 'dam_contributor')->firstOrFail()"
            + "->assignTo(App\\Models\\User::where('email', 'dam-contributor@kitsune.test')->value('id'));"
            + " Kitsune\\Core\\Models\\Role::where('handle', 'dam_viewer')->firstOrFail()"
            + "->assignTo(App\\Models\\User::where('email', 'dam-viewer@kitsune.test')->value('id'));",
    ], { cwd: skeleton, stdio: 'inherit' });

    run(['filament:assets']);

    /*
     * ⚠️ THE PUBLIC MEDIA PATH, WRITTEN OUT SO A BROWSER CAN FETCH IT — ADR-041, and review found why it has
     * to be fetched rather than computed. `MediaIntake::storedName()` generates the filename from
     * `random_bytes`, on purpose, so a spec cannot know it; and a PHP assertion that
     * `MediaDelivery::urlFor()` equals `Storage::disk('public')->url(...)` calls the same method on both
     * sides and cannot fail. It passed happily while a bare install served 403 at that URL, because nothing
     * created `public/storage`.
     *
     * So the seeded path is emitted here and `media-delivery.spec.js` requests it over HTTP. That asserts the
     * whole chain a public file depends on: the bytes reached the public disk, `storage:link` ran during
     * installation, and the web server serves the result without PHP in the path.
     */
    const seeded = execFileSync('php', [
        'artisan', 'tinker', '--execute',
        "echo optional(DB::table('media_files')->where('visibility','public')->first())->path;",
    ], { cwd: skeleton, encoding: 'utf8' }).trim();

    if (! seeded) {
        throw new Error('global-setup: the seeder produced no public media file for media-delivery.spec.js');
    }

    /*
     * ⚠️ AND THE MEDIA FIXTURES BY ID — the rival org's file, which nobody in Publisher can walk the admin to, and the
     * shared and site-only pair `media-sharing.spec.js` compares at a second site. Joined through `media_files` so each
     * id is a media entry with bytes behind it, not merely a row carrying the title.
     *
     * ⚠️ AND REFUSED UNLESS THEY ARE STORED AS THE SPECS ASSUME (ADR-042 decision 2). A spec asserting that the shared
     * photo is listed at `publisher-fr` passes just as well against a seeder that kept it to one site and a list that
     * admits everything; the storage is checked here, once, where a wrong fixture is a setup failure rather than a
     * test that proves the wrong thing.
     */
    const media = JSON.parse(execFileSync('php', [
        'artisan', 'tinker', '--execute',
        "echo json_encode(DB::table('media_files')->join('entries', 'entries.id', '=', 'media_files.entry_id')"
            + "->whereIn('entries.title', ['Rival private asset', 'Shared course photo', 'Course map'])"
            + "->get(['entries.id', 'entries.title', 'entries.site_id', 'entries.slug'])->keyBy('title'));",
    ], { cwd: skeleton, encoding: 'utf8' }).trim());

    const rival = media['Rival private asset'];
    const shared = media['Shared course photo'];
    const siteOnly = media['Course map'];

    if (! rival || rival.site_id !== null) {
        throw new Error('global-setup: the rival org\'s media file is missing, or was not stored shared');
    }

    if (! shared || shared.site_id !== null || shared.slug !== null) {
        throw new Error('global-setup: "Shared course photo" is missing, or was not stored shared with no slug');
    }

    if (! siteOnly || siteOnly.site_id === null || siteOnly.slug === null) {
        throw new Error('global-setup: "Course map" is missing, or was not kept to one site with a slug');
    }

    const rivalFileId = String(rival.id);

    /*
     * ⚠️ AND THE HIDDEN-LINK FIXTURE, refused unless it is there: the shared photo links to an article only `publisher`
     * sees, which `media-sharing.spec.js` saves the photo at `publisher-fr` to keep. Without the link that spec would pass
     * against a save that detached nothing because there was nothing to detach.
     */
    const fixtures = JSON.parse(execFileSync('php', [
        'artisan', 'tinker', '--execute',
        "echo json_encode(['notes' => DB::table('entries')->whereIn('slug', ['note-fr', 'nested-note'])->pluck('id', 'slug'),"
            + " 'week4' => DB::table('entries')->where('slug', 'course-maintenance-week-4')->value('id'),"
            + ` 'links' => DB::table('entry_relations')->where('source_entry_id', ${Number(shared.id)})->pluck('target_entry_id')]);`,
    ], { cwd: skeleton, encoding: 'utf8' }).trim());

    if (! fixtures.notes['note-fr'] || ! fixtures.notes['nested-note']) {
        throw new Error('global-setup: the articles at publisher-fr and publisher-nested were not seeded');
    }

    if (! fixtures.links.map(Number).includes(Number(fixtures.week4))) {
        throw new Error('global-setup: the shared photo does not link to the publisher-only article');
    }

    /*
     * ⚠️ AND WHERE THE SERVER STAGES UPLOADS, asked of the application rather than guessed: `media-staging.spec.js`
     * lists it before and after each request. Refused unless Livewire stages on core's intake disk (ADR-042 decision
     * 4), which is the configuration that spec exists to exercise.
     */
    const staging = JSON.parse(execFileSync('php', [
        'artisan', 'tinker', '--execute',
        "echo json_encode(['disk' => config('livewire.temporary_file_upload.disk'), 'path' => Storage::disk('kitsune-intake')->path('')]);",
    ], { cwd: skeleton, encoding: 'utf8' }).trim());

    if (staging.disk !== 'kitsune-intake') {
        throw new Error(`global-setup: Livewire stages on [${staging.disk}], not on core's intake disk`);
    }

    /*
     * ⚠️ AND THE TWO FILES `media-deletion.spec.js` DELETES, with where each sits on the public disk: the spec fetches
     * their URLs and, to make a delete refuse, takes write permission from the directory that holds them.
     */
    const scorecards = JSON.parse(execFileSync('php', [
        'artisan', 'tinker', '--execute',
        "echo json_encode(DB::table('media_files')->join('entries', 'entries.id', '=', 'media_files.entry_id')"
            + "->whereIn('entries.title', ['Withdrawn scorecard', 'Pinned scorecard'])->where('media_files.visibility', 'public')"
            + "->get(['entries.id', 'entries.title', 'media_files.path'])->keyBy('title'));",
    ], { cwd: skeleton, encoding: 'utf8' }).trim());

    if (! scorecards['Withdrawn scorecard'] || ! scorecards['Pinned scorecard']) {
        throw new Error('global-setup: the seeder produced no public scorecards for media-deletion.spec.js');
    }

    /*
     * ⚠️ AND THE GLOBAL `image` TYPE BY ID, which `entity-type-builder.spec.js` types into a URL because the gate it
     * tests leaves no link to read one from. It was `1` while the seeder ran first; Blog's types now come before it.
     */
    const imageTypeId = execFileSync('php', [
        'artisan', 'tinker', '--execute',
        "echo DB::table('entry_types')->whereNull('org_id')->where('handle', 'image')->value('id');",
    ], { cwd: skeleton, encoding: 'utf8' }).trim();

    if (! /^\d+$/.test(imageTypeId)) {
        throw new Error('global-setup: the seeder produced no global image type for entity-type-builder.spec.js');
    }

    const publicRoot = execFileSync('php', [
        'artisan', 'tinker', '--execute', "echo Storage::disk('public')->path('');",
    ], { cwd: skeleton, encoding: 'utf8' }).trim();

    fs.mkdirSync(path.join(__dirname, '..', '.playwright'), { recursive: true });
    fs.writeFileSync(
        path.join(__dirname, '..', '.playwright', 'media-fixture.json'),
        JSON.stringify({
            publicPath: seeded,
            rivalFileId,
            sharedPhotoId: String(shared.id),
            courseMapId: String(siteOnly.id),
            hiddenTargetId: String(fixtures.week4),
            frNoteId: String(fixtures.notes['note-fr']),
            nestedNoteId: String(fixtures.notes['nested-note']),
            intakePath: staging.path,
            withdrawn: { id: String(scorecards['Withdrawn scorecard'].id), path: scorecards['Withdrawn scorecard'].path },
            pinned: { id: String(scorecards['Pinned scorecard'].id), path: scorecards['Pinned scorecard'].path },
            publicRoot,
            imageTypeId,
        }, null, 4) + '\n',
    );
};
