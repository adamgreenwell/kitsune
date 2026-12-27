# Kitsune plugin SDK

`kitsune/plugin-sdk` is a Composer development package for testing Kitsune
extensions. This v1.2 candidate includes a Laravel Testbench base, a scope fixture,
and assertions for the Site and Org boundaries.

## Test an extension

Require the SDK through the extension’s `require-dev` in Composer. Its
`PluginTestCase` boots Kitsune and runs migrations on an in-memory SQLite database
with foreign keys enabled. Register module or host fixture migrations in
`defineDatabaseMigrations()` using Testbench’s `load_migration_paths()`. Native
database coverage can use an explicitly configured disposable test database in a
test subclass. Laravel’s `RefreshDatabase` prepares the schema on that connection.

```php
$fixture = ScopeFixture::create();
$note = $fixture->inSite($fixture->site, fn () => Note::create(['slug' => 'handout']));

$fixture->assertSiteIsolation(fn (): bool => Note::whereKey($note->getKey())->exists());
```

Make a fresh query or request inside the callback on every call. Use
`assertSiteIsolation()` for records visible only to the owning Site. Use
`assertOrgIsolation()` for records also visible to sibling Sites and to the owning
Org when no Site is selected.

Both helpers check that another Org cannot read the record, with or without a
Site selected. They also check that a caller with no Org or Site cannot read it.
Each call restores the previous scope, even when the callback throws.

Also test permissions, route binding, write refusal, and module enablement through
the extension’s own entry points. Include checks for records shared across an Org
when the extension supports that behavior.

## Run the example

The example models a Site-scoped learning note with its own table and module
manifest. [NoteRules](examples/scope-notes/src/NoteRules.php) uses the scoped
validation factories. A duplicate slug fails on the owning Site. A sibling Site
and a Site in another Org can each reuse it. Only the owning Site can validate
the original note ID. The [example tests](examples/scope-notes/tests/NoteScopeTest.php)
also check that an Org alone or a missing context cannot select the note.
Validate after establishing the active Site and check permission before acting
on a selection.

From a trusted Kitsune checkout with development dependencies installed,

```sh
php bin/check-plugin.php --strict packages/plugin-sdk/examples/scope-notes
```

Run its test suite with Composer path packages from the same checkout.
The example requires a nonempty suite and fails if PHPUnit reports a skipped,
incomplete or risky test.

```sh
cd packages/plugin-sdk/examples/scope-notes
composer install
vendor/bin/phpunit --configuration phpunit.xml.dist
```

The example and the first-party module implementations illustrate the current
development workflow. The v1.2 freeze will record the supported extension
contracts. Use that contract when choosing base classes, interfaces, and hooks.

See the [extension compatibility guide](https://github.com/adamgreenwell/kitsune/blob/main/docs/extension-compatibility.md) for the release inventory and consumer checks.
