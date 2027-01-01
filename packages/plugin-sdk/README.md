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

The example module declares both `org` and `site` in its Composer manifest.
Each Site owns its learning notes. All Sites in one Org share note templates.

| Operation | Owning Site | Sibling Site | Site in another Org |
| --- | --- | --- | --- |
| Select the note | Yes | No | No |
| Reuse the note slug | No | Yes | Yes |
| Select the template | Yes | Yes | No |
| Reuse the template slug | No | No | Yes |

[NoteRules](examples/scope-notes/src/NoteRules.php) uses the scoped
validation factories. A duplicate slug fails on the owning Site. A sibling Site
and a Site in another Org can each reuse it. Only the owning Site can validate
the original note ID. The [example tests](examples/scope-notes/tests/NoteScopeTest.php)
also check that an Org alone or a missing context cannot select the note.
[NoteTemplateRules](examples/scope-notes/src/NoteTemplateRules.php) uses the
same rules with an Org-scoped model. The tests use `assertOrgIsolation()` for
both the lookup and the selection. They also update a template through a fresh
query from a sibling Site and verify that a foreign Org cannot update it.
The template table enforces uniqueness on `(org_id, slug)` and the note table
uses `(site_id, slug)`. Check permission separately before acting on a selection.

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

## Upgrade an extension

The SDK and example are candidates. Kitsune’s compatibility promise starts
when the stable v1.2.0 release publishes its extension inventory. It covers
only the declarations and behaviors in that inventory. A call in a first-party
module or test fixture does not establish a supported API.

Before updating a plugin, compare the inventories for your installed and target
releases. Check the release notes and the migration guide for each deprecated
export your plugin uses. Kitsune keeps the old declaration, argument names
and behavior available for the rest of that major. Run the unchanged plugin
tests against the target release, then migrate to the replacement and rerun
the same isolation and authorization checks. Before upgrading across majors,
check the upgrade guide for removals.

For example, if an export is first deprecated in 1.3.0, Kitsune must
retain it in 1.3.1 and 1.4.0. The earliest release that can remove it is 2.0.0.

See the [extension compatibility guide](https://github.com/adamgreenwell/kitsune/blob/main/docs/extension-compatibility.md)
for the inventory format and retained consumer checks.
