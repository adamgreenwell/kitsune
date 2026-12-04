# Choosing a plugin integration

Use the schema engine when editors can work with an entry type and its fields. Use a
standalone Filament Resource when a workflow needs its own models, storage, or admin
pages. One installation can combine both with blueprints for content structure and
Blade themes for public presentation.

This guide describes the current author workflow. The v1.2 extension contract will
identify the supported APIs and compatibility guarantees. Use first-party modules
such as `kitsune/person` to understand the implementation, and check the contract
before depending on a class, hook, or view.

## Schema-engine content

An editorial module can use a blueprint to define a `post` type, a related `tag` type,
and grants for writers and editors. The built-in Blog blueprint is a working example.
An Org owner applies it to the Org, selects where its types are enabled, and assigns
the appropriate roles.

| Responsibility | Kitsune provides | The extension or host provides |
| --- | --- | --- |
| Admin routing | The shared content Resource and type-aware routes under the selected Site. Core resolves the type and checks its availability. | Type handles that pass the reserved-handle rules and any independently registered routes. |
| Authorization | Entry policies and the configured create, view, update, publish, and delete checks. | Appropriate grants, role assignment, and policy checks for custom actions or endpoints. |
| Data scope | Scoped entry and relation reads and writes through the shared content Resource. | The intended Site and Org sharing rules for the content. Any separate model needs its own scope. |
| Admin UI | Forms, lists, and related content built from the configured fields. | Field definitions, labels, and any additional workflow beyond the shared Resource. |

The owner can apply the DAM blueprint to the same Org for asset management.
The host can select a Blade theme for public presentation and choose what content it
publishes. Verify Site enablement, entry grants, and theme selection independently.
[Schema engine and module boundaries](schema-engine-boundary.md) · [Blade themes](blade-themes.md)

## Standalone Filament Resources

Consider a training module with a custom grading workflow. It can own a
Site-scoped `TrainingNote` model and register a separate Filament Resource for
its list, create, and edit screens. Here, standalone describes the Resource and its
storage. The Resource still runs inside the host’s panel. The host registers the plugin on the
chosen panel. That panel registration and a Kitsune module’s install and enablement
are separate decisions. [Filament panel plugin guide](https://filamentphp.com/docs/5.x/plugins/building-a-panel-plugin) · [Kitsune module operations](module-operations.md)

| Responsibility | The extension or host provides |
| --- | --- |
| Admin routing | Register the Resource and its pages in the panel. Verify Site context on the list, individual record URLs, and custom actions after rebuilding the route cache. |
| Authorization | Define policies for list, create, and record operations. A user who can open the panel or edit a schema-engine entry may still lack permission to grade a note. |
| Data scope | Declare and enforce the model scope. Protect record lookup, relationships, and writes. Use scoped validation for uniqueness and existence. Scope each custom query and check both sibling Sites and another Org. |
| Admin UI | Supply the table, forms, navigation, and workflow. Verify that hidden navigation and actions agree with direct-route authorization. |

These Resources have their own schema and policy. Filament’s panel context can
support Resource queries, while Kitsune’s shared entry routes, field editor,
and entry permissions apply to schema-engine content. An independent Resource must
enforce its own boundary end to end. [Filament Resource overview](https://filamentphp.com/docs/5.x/resources/overview)

Test an authorized editor creating and updating a note in one Site. Check the saved
Org and Site keys and the visible rows. Then open the same record URL as an editor on
a sibling Site and on a Site in another Org. Check that a staff viewer who can open
the built-in content list cannot use the note Resource without its grant. Remove the
plugin from the host’s panel provider, rebuild the route cache, and verify that
the Resource routes disappear while the selected Blade theme still renders.

## Validate and review

- Use the [plugin SDK candidate](../packages/plugin-sdk/README.md) to test Site and
  Org isolation with a fresh query or request under each scope. Add authorization,
  write, and route tests for the extension’s own entry points.
- For a package with a Kitsune manifest, run the source validator from a trusted
  Kitsune development checkout.

  ```sh
  php bin/check-plugin.php --strict /path/to/extension
  ```

  | Exit status | What to do |
  | --- | --- |
  | `0` | Continue to your authorization and runtime tests. |
  | `1` | Fix the source violations listed under `issues`. |
  | `2` | Check the package path, manifest, and development checkout. The command could not complete the scan. |
  | `3` | Read the findings under `review` and check the flagged behavior in a disposable host. |

- The validator currently requires a Kitsune manifest. Use installed-source review
  and host tests for a conventional Filament package. Confirm which files were
  installed and which routes, models, and migrations the host actually enables. A static pass covers the source
  checks the validator recognizes. Admission to a supported allowlist also requires
  a scope and authorization audit. [Filament and the two extension tiers](decision-log.md#adr-008--build-on-full-filament-v5-panels)

## Supported third-party packages

Kitsune's supported third-party allowlist is empty. An allowlist entry will identify
the exact package and version, the reviewed Kitsune release and integration tier,
and the supported self-hosted configuration. Shared hosted installations require
a separate operator decision.

Review how the installed package registers its providers, Resources, routes and
models. Use a disposable installation to exercise each supported read, write and
file delivery path with an authorized user, a user with fewer permissions, and
users active on a sibling Site and in another Org. Confirm that stored records and
files stay unchanged after each refusal. Keep paths with missing evidence outside the allowlist.

Repeat the affected checks when the package or a relevant dependency changes, or
when the host changes its Resources, policies, models or storage configuration.
Before relying on a review for an upgrade, compare the installed package and
dependency references with the review record.

### Filament Media Library review

The reviewed standalone Resource used
`filament/spatie-laravel-media-library-plugin` v5.12.4
(`7fb91fe96fc532bb9ccc7d131c68ea051019bc9c`) and
`spatie/laravel-medialibrary` 11.23.15
(`1a38ea7eeb6dc089eec575eaaf04e43f37284839`). The disposable host supplied a
Site-scoped owner model, Resource policy, SQLite database and private local disk.
The 53 assertions used the SDK scope fixture to check record binding and the form
component's attachment metadata. They exercised private reads and replacement through
host-defined routes. The host refused record reads and writes on a sibling Site and
in another Org. It also refused replacement by a viewer who could read the record. [Review record](https://github.com/adamgreenwell/kitsune/issues/240)

The stock media table identifies an owning model and has no Site or Org columns.
The review leaves direct media access, generated or signed delivery, browser
uploads, the plugin's other Filament surfaces, and additional disks outside the
verified configuration. The candidate remains outside Kitsune's supported allowlist.
[Filament Media Library](https://filamentphp.com/plugins/filament-spatie-media-library) · [Reviewed Spatie migration](https://github.com/spatie/laravel-medialibrary/blob/1a38ea7eeb6dc089eec575eaaf04e43f37284839/database/migrations/create_media_table.php.stub)

#### Rich Editor attachments

The stock Rich Editor upload uses Livewire staging. In the disposable browser
rehearsal, the editor's upload received HTTP 403 until the operator had staging
permission for a first-party media type. With that permission, the PNG staged
successfully. The editor's submit action then asked Livewire for a preview URL
and failed. Kitsune disables preview URLs for staged files under [ADR-042](decision-log.md).

For previously stored attachments, the rehearsal used a dedicated media collection
and a private disk whose temporary URL builder pointed to a Site-scoped host route.
The route checked the scoped parent record, its view policy and the selected
attachment collection before serving bytes with `Cache-Control: private, no-store`.
The host disabled new attachments in the editor and replaced the `attachFiles`
action with a hidden action that had an empty schema.

The owner could edit and save the surrounding text and reopen the same image.
A same-Site viewer received the same image and was refused editing. A signed-out
request redirected to sign-in, and staff on a sibling Site or in another Org
received HTTP 404 for the signed image URL. The rehearsal retained the attachment
UUID and file bytes. Stock Rich Editor uploads remain outside the reviewed
configuration.

#### Clean up cancelled private attachments

An attachment write can leave a private original when its database transaction rolls
back. Give each upload attempt a fresh identifier and derive a directory from it on
the configured private disk. Persist the identifier with the media row so a worker can
resolve the same path. A retry receives a distinct directory even if the database
reuses a rolled-back row ID.

On Laravel 13, register an `afterRollBack()` callback on the host-owned transaction
before copying the file. Remove only that attempt's directory on rollback and run
conversions after commit. A replacement flow needs to preserve the previous
attachment through commit and clean it up afterward. Record cleanup failures for
retry against the same attempt directory.

The local rehearsal exercised a savepoint rollback, an outer rollback after an inner
transaction returned successfully, and a committed retry with a fresh worker. Both cancelled
attempts left the previously committed originals and thumbnails intact and queued
no work. Repeat the check for each storage and queue configuration the host supports.
[Review evidence](https://github.com/adamgreenwell/kitsune/issues/240)
