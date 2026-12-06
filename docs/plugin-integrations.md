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
supplies the write, delivery, and recovery paths for its Resource. Some single-file
fields remove the previous file while saving the form. If the database rolls back
after that removal, the previous row can point to a missing file.

Kitsune disables previews of staged uploads across the installation. Filament's
Rich Editor asks for a temporary preview URL when an image is attached through
its dialog, by paste, or by drop. The stock attachment action therefore fails
before any attachment provider runs. A host can replace that action with a fixed
placeholder while an accepted image is pending, then resolve its saved ID
through an authorized private route. Adapt or disable paste and drop as well.
The shared intake disk must stay private, and the upload gate must stay in place.
Test attach, save, reload, and removal in a real browser. Check that the saved
body holds attachment IDs instead of staged URLs or placeholder bytes. A PHP
form test alone does not establish this browser path.

Give each new upload a unique private storage prefix independent of a database
row ID. Commit an attempt record before writing any bytes. Commit the new active
attachment and a receipt to retire the previous one in the same database
transaction. Deliver files through an authorized route for the active attachment.
The stock Spatie provider may return a URL usable by anyone who holds it, or a
direct public URL if the disk cannot sign one. After commit, process the scoped
retirement receipt and verify that the old attachment is inactive before
removing its files. List its owned prefix to confirm removal before consuming
the receipt: Spatie's default file remover reports storage errors without
failing. Deleting a Spatie media row inside an open transaction removes its
files immediately, before the database commits.

Coordinate retirement with every path that writes derived files, including
queued, deferred, and inline conversions, responsive images, and regeneration.
Stock Spatie jobs do not hold this claim. A worker acquires a per-attachment
claim in the primary database before reading the original and holds it through
its final file write. Leave retirement pending while a worker holds the claim.
Once retirement starts, workers skip that attachment. If a worker stops
responding, establish that it can no longer write before recovering its claim.
Queue counts and elapsed time alone cannot establish this.

If the commit outcome is unknown, keep the bytes under the attempt's private
prefix for reconciliation. Use a database claim shared by the writer and
recovery process. Recovery can claim an attempt only after the writer releases
its claim or is shown unable to write, for example because its database session
has ended. Before deleting the owned prefix, verify on the primary database
that no committed attachment uses it.

Exercise a canceled replacement, an interrupted retirement, and a writer crash
after the private file is written. Pause a conversion after it copies its input,
then attempt retirement and confirm it waits. Verify that the completed
retirement leaves no files when the conversion starts first or when retirement
starts first. Repeat recovery in a fresh process and verify that the active
attachment and its conversions are intact. Run these checks on the storage
backend the host will use.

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
