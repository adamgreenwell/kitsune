# Choosing a plugin integration

Use the schema engine when editors can work with an entry type and its fields. Use a
standalone Filament Resource when a workflow needs its own models, storage, or admin
pages. One installation can combine both with blueprints for content structure and
Blade themes for public presentation.

This guide describes the current author workflow. See the
[extension surface audit](extension-surface.md) for the proposed v1.2 boundaries. The v1.2 extension contract will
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

### Private attachments in standalone Resources

An attachment replacement affects both the database and file storage. The host
supplies the write, delivery, and recovery paths for its Resource. The stock
Spatie upload component deletes removed attachments from deletable fields when it
saves the relationship. If the database rolls back after that removal, the
previous row can point to a missing file. Preserve the previous attachment
through commit.

Keep the shared intake disk private and the Core upload gate in place. In the
Kitsune panel, the gate requires access to a Site with an available media type
the uploader can view, create, and publish. The standalone Resource separately
authorizes its own edits and file delivery.
[Media staging decision](decision-log.md#adr-042--the-media-admin-shared-by-default-uploaded-through-one-path-and-withdrawn-from-the-web-when-deleted)

Kitsune leaves the temporary preview MIME list empty. In Filament Forms
v5.12.5, the stock Rich Editor dialog requests a temporary URL after staging
and before saving the file. Local image paste and drop request the same URL
before inserting the image. Livewire v4.4.11 raises
`FileNotPreviewableException` with this configuration. The dialog errors and
paste and drop skip the image.

A disposable host with Filament and its Spatie add-on v5.12.5, Livewire
v4.4.11, and Spatie Media Library 11.23.15 exercised the normal picker, local
file drop, and clipboard paste. Its uploader held Core's normal permissions
on a media type available at the selected Site. The host subclassed the Rich
Editor and kept the preview list empty. Its
`getUploadedFileAttachmentTemporaryUrl()` override returned a fixed placeholder
after resolving the staged upload and retained the `attachment` parameter and
the `Exposed` and `Renderless` attributes. Each image saved under its own
attachment UUID on a private disk. The saved content contained the UUIDs and
omitted staged URLs, placeholders, and signed delivery URLs. The stock picker
in a separate record staged the upload, failed at URL generation, and left the
record unchanged.

The owner reopened all three images, and a same-Site viewer retrieved the
picker image. Both received the exact saved bytes with `private` and
`no-store` cache directives. The viewer received HTTP 403 on edit. The host's
picker image route returned HTTP 404 to staff on a sibling Site or in another
Org and HTTP 401 to a guest. Exercise every enabled entry point against the
host's own policy and storage backend. A host that only edits content with
existing images can [disable new attachments](#editing-content-with-stored-private-images).

A separate local browser rehearsal used a replacement action for the picker.
It saved and reopened the file, then removed it and verified the retired URL
returned HTTP 404.
[Host rehearsals](https://github.com/adamgreenwell/kitsune/pull/578)

Give each new upload a unique private storage prefix independent of a database
row ID. Commit an attempt record with the disk and prefix before copying the file
out of staging. With Spatie, use a host path generator to derive the prefix from
the attempt identifier. Commit the new active attachment and a retirement receipt
for the previous attachment in the same database transaction. Schedule conversions
for the new attachment after that transaction commits. Keep the old attachment's
disk and prefix in the receipt so it can be processed after a restart.

Resolve the active attachment through the scoped parent record and apply the
Resource policy on every request, including when the URL is signed. The stock
Spatie provider tries a temporary URL for private media and falls back to the disk
URL. Set attachment visibility to private, configure generated links to use the
authorized route, and keep originals and derived files on private disks. The
[stored-image rehearsal](#editing-content-with-stored-private-images) shows one
way to route delivery through the host's policy.

After commit, process the scoped retirement receipt and verify on the primary
database that the old attachment is inactive before removing its files. Prevent
reactivation once retirement starts. Confirm removal from the owned prefixes on
the original and any separate derived-file disk before consuming the receipt.
Spatie's default file remover can report a storage error without throwing it to
the caller. Deleting a Spatie media row inside an open transaction removes its
files immediately, before the database commits.

Coordinate retirement with every path that writes derived files, including
queued, deferred, and inline conversions, responsive images, and regeneration.
The host must supply this coordination for its Spatie jobs. Have conversion and
retirement workers acquire mutually exclusive claims on the same attachment record
in the primary database. Check eligibility and acquire the claim in one atomic
operation. Hold a conversion claim from before reading the original through the
final file write and conversion metadata update. Leave retirement pending while a
conversion worker holds the claim. Once retirement starts, workers skip that
attachment. Recover an abandoned claim only after establishing that the original
worker and any storage write it started have stopped. A timeout or a disconnected
database session leaves the storage write's status unknown.

For a confirmed rollback, the host's `afterRollBack()` callback can run the
same reconciliation as the recovery worker. Use the upload attempt's shared
database claim. Before deleting the owned prefix, verify on the primary database
that no committed attachment uses it. Confirm removal of the attempt's files
before closing its record, and keep the attempt pending if cleanup fails.

If the transaction outcome is unknown, retain the bytes under the attempt's
private prefix until the worker can establish the committed state. Apply the
same stopped-writer check to any abandoned upload claim before recovery.

Exercise a cancelled replacement, an interrupted retirement, and a writer crash
after the private file is written. Pause a conversion after it copies its input,
then attempt retirement and confirm it waits. Verify that the completed
retirement leaves no files when the conversion starts first or when retirement
starts first. Repeat recovery in a fresh process and verify that the active
attachment and its conversions are intact. Run these checks on the storage
backend and queue configuration the host will use.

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

- In the extension's own CI, place the trusted Kitsune checkout and the extension
  checkout in sibling directories. Match the Kitsune checkout to the version used
  by the extension's CI dependency lock. After installing the trusted checkout's
  development dependencies, scan the extension before installing its dependencies
  and running its SDK tests. The Scope Notes example uses this sequence.
  Its PHPUnit configuration fails on an empty suite, skipped tests, incomplete
  tests and risky tests. Use the configuration shipped with the example so a
  local PHPUnit override cannot silently skip the isolation checks in CI.

  ```sh
  set -eu
  php "$kitsune_checkout/bin/check-plugin.php" --strict "$extension_checkout"
  composer --working-dir="$extension_checkout" install --no-plugins --no-scripts --no-interaction
  (cd "$extension_checkout" && vendor/bin/phpunit --configuration phpunit.xml.dist)
  ```

  Maintainers reviewing a submitted Composer archive use the separately documented
  [Plugin source review workflow](../CONTRIBUTING.md#rehearse-a-submitted-package-in-ci).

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

A separate v5.12.5 add-on rehearsal with Media Library 11.23.15 checked the
`SpatieMediaLibraryFileUpload` field and scoped Resource binding in PHP and
SQLite. The field retained existing private attachments when disabled and
counted kept media toward the upload limit.
[v5.12.5 review record](https://github.com/adamgreenwell/kitsune/issues/240)

A browser rehearsal with the same package versions used Core's media admission,
a private local disk, and a temporary URL builder that sent the stock field's
preview through the host's Site-scoped delivery route. The owner staged a PNG,
saved it in the note's private collection, and reopened the field. The preview
returned the original bytes with private, no-store cache directives. A same-Site
viewer could read the image and received HTTP 403 on edit. Staff on a sibling
Site or in another Org could open their own lists and received HTTP 404 for the
edit page and preview. The guest preview returned HTTP 401.

#### Editing content with stored private images

A separate browser rehearsal on Filament v5.12.4 and Media Library 11.23.15 used
a dedicated collection on a private disk. The stock picker received HTTP 403
from Core's staging gate until the uploader had permission on an available
media type. After admission, it staged the image and failed at preview URL
generation. For stored images, the disk's temporary URL builder pointed
to a Site-scoped host route. The route checked the parent record, its view policy,
and the attachment collection before serving bytes with `Cache-Control: private,
no-store`. The host disabled new attachments in the editor and hid its `attachFiles`
action with an empty schema.

The owner saved edits to the surrounding text and reopened the same image. A
same-Site viewer could open the image and was refused editing. A signed-out request
redirected to sign-in. Staff on a sibling Site or in another Org received HTTP 404
for the signed image URL. The attachment UUID and file bytes were preserved.
[Stored-image rehearsal](https://github.com/adamgreenwell/kitsune/pull/554)

#### Clean up cancelled private attachments

The earlier Laravel 13 fixture derived a fresh private directory for each
attempt and used an `afterRollBack()` callback on the host-owned transaction.
It exercised a savepoint rollback, an outer rollback after an inner
transaction returned successfully, and a committed retry with a fresh worker.
Both cancelled attempts left the previously committed originals and thumbnails
intact and queued no conversion jobs. For durable recovery, use the same
attempt reconciliation from a rollback callback or a recovery worker.
[Review evidence](https://github.com/adamgreenwell/kitsune/issues/240) · [Durable attachment workflow](#private-attachments-in-standalone-resources)
