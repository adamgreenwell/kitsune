# Extension compatibility and deprecation

The compatibility promise starts with the first stable release that publishes the
v1.2 extension inventory. The freeze under [#235](https://github.com/adamgreenwell/kitsune/issues/235)
selects the supported PHP declarations and behaviors from the
[extension surface audit](extension-surface.md), including any supported Blade
inputs and menu shapes. Pre-freeze examples help authors rehearse the workflow.
The inventory establishes the supported contract. Maintainers may change
`@internal` code between releases.

## Deprecate a supported capability

1. Introduce and document the replacement. Keep the old declaration, argument names,
   and behavior available to existing consumers for the rest of that major.
2. Announce the first deprecated release, replacement, and migration guidance in
   the release notes and the affected reference. Include an appropriate runtime notice
   when the old behavior provides a reliable place to emit one.
3. Record the deprecation in the release inventory. Keep a test for an unchanged
   consumer of the old behavior and add one for the replacement.
4. Consider removal in the next major and describe the migration in that major’s
   upgrade guide.

## Check a release candidate

Use the most recent published inventory for the same major and its retained consumer
probes from the verified release source. Prepare the candidate inventory and a
trusted installation of the exact candidate packages. Run the check from a trusted
Kitsune development checkout.

```sh
php bin/check-extension-compatibility.php \
  /path/to/published-extensions.json /path/to/candidate-extensions.json \
  /path/to/candidate/vendor/autoload.php /path/to/published-probes /path/to/candidate-probes
```

To qualify the packaged runtime, use its archive and the SHA-256 recorded in
the candidate build manifest.

```sh
php bin/check-extension-compatibility.php --runtime-archive \
  /path/to/published-extensions.json /path/to/candidate-extensions.json \
  /path/to/application.tar.gz "$runtime_sha256" /path/to/published-probes /path/to/candidate-probes
```

The checker verifies the archive copy before extracting it into a private
temporary directory. The consumer checks use the autoloader from that copy
and the report includes the verified archive digest. Run compatibility
checks on a qualification host before moving the release inputs to the
offline signing host.

An inventory is a JSON object with a stable `release` such as `1.2.0` and an
`exports` list. Each export records these fields.

| Field | Value |
| --- | --- |
| `name` | A Kitsune PHP class or member name, or a lowercase dotted behavior identifier such as `blade.menu-children`. |
| `kind` | `class`, `interface`, `trait`, `enum`, `enum_case`, `method`, `protected_method`, `property`, or `behavior`. |
| `status` | `stable` or `deprecated`. A deprecated export also has `since`, `replacement`, and `migration_guide`. |
| `probe` | The name of a PHP script in the relevant probe directory, without `.php`. |
| `probe_sha256` | The SHA-256 of the complete probe script. Include its consumer source and fixture input in the script or pin the bytes of the separately installed consumer there. |

A `property` entry uses a name such as `Kitsune\Example\View::$title`
and describes a publicly readable instance property. The retained consumer
checks the value and shape it relies on.

Each probe receives the candidate’s Composer autoloader as its first argument. It
exercises the actual API or rendered behavior. It exits successfully and prints one
line containing `compatible` when the checks pass. The tool starts a separate PHP
process for runtime inspection and for each distinct probe.

A same-major candidate retains every published export and includes the same
probe bytes in its own probe directory. The checker verifies both copies.
It checks that the candidate exposes each selected PHP declaration, runs retained
consumers from the published probe directory, and runs probes for new exports from the candidate
directory. At the freeze, qualify the first inventory against its own probes. For a
new major, use the prior published inventory for comparison, qualify the new
inventory, and document the removed capabilities in the upgrade guide.

The candidate checker, rehearsal probes, and regression fixtures prepare this
workflow. The v1.2 freeze selects the supported inventory, publishes its retained
consumers, and makes the check a release admission step. [Versioning and upgrades](versioning-and-upgrades.md)

## Run the combined rehearsal

Use a disposable installation of the candidate packages and add the
[Composer module fixture](#rehearse-an-installed-module-lifecycle).
From a trusted Kitsune development checkout, run the retained pre-freeze checks together.

```sh
php bin/rehearse-extension-compatibility.php /path/to/candidate/vendor/autoload.php
```

The command uses the proposed inventory at
`tools/extension-compatibility/candidate-v1.2.json`. Its entries pin the
reviewed consumer bytes, so a changed probe fails the rehearsal until its
digest is deliberately updated during review. The `stable` status describes
the proposed v1.2 contract. The promise starts with the stable release that
publishes the selected inventory and probes.

The proposal lists 62 exports across seven probes. It covers scoped model
validation, module boot and lifecycle, Blueprint registration and additive
upgrades, scoped draft authoring, batched Site address changes, and both Blade
theme contracts. For PHP consumers, use the classes and members listed in the
inventory. Resolve Blueprint registration and the draft services through the
application container. Theme templates receive their view from the runtime.

The report includes the declaration and behavior counts with `mode` set to
`pre-freeze`. After the freeze, same-major release admission uses the
verified published baseline described above.

## Rehearse the candidate Blade contract

The independent contract 1 probe installs its own trusted theme in a disposable
Laravel host. It uses SQLite in memory and exercises the candidate's real
renderer through public HTTP requests. It checks three Sites across two Orgs,
including an Arabic path-prefixed Site, with repeated requests in one process.
The fixture exercises scalar and list fields, escaped text, rich text, menu and
relation order, canonical paths, and the private, no-store response policy.
Only published related entries appear in the rendered links.

Run the same probe against any trusted candidate autoloader.

```sh
php tools/extension-compatibility/probes/blade-contract-one.php /path/to/candidate/vendor/autoload.php
```

The probe prints `compatible` on success and can be run by the checker with a
candidate behavior inventory. The v1.2 freeze still selects the published probe
and supported behavior identifiers.

## Rehearse unversioned Blade templates

The independent unversioned probe compiles the host's templates, then renders its
home, dedicated entry, and fallback entry views over public HTTP routes. It checks
the documented Blade variables, canonical links, menu children, authored relation
order, and the exclusion of unpublished entries. It alternates between two Orgs
and a sibling Site that has already selected contract 1.

```sh
php tools/extension-compatibility/probes/blade-unversioned.php /path/to/candidate/vendor/autoload.php
```

## Rehearse scoped draft authoring

The independent draft probe registers a learning blueprint through a Laravel
service provider and applies it alongside the CMS and DAM blueprints using the
Kitsune console command. Its disposable host uses SQLite in memory and grants
a staff user authoring permissions for the learning blueprint. It checks field
inspection and validation with named arguments, draft creation and partial edits,
validation errors, default and selected snapshots, ordered relations, stale
fingerprint and revision refusals, and the
same draft slug in a sibling Site. A DAM contributor stores a Site asset and the
lesson author links it using the asset viewer role. The relation must survive a
partial lesson edit and blueprint reapplication.

```sh
php tools/extension-compatibility/probes/site-drafts.php /path/to/candidate/vendor/autoload.php
```

The v1.2 freeze selects which authoring behaviors the release inventory covers.
The proposed services bind the supplied actor to the active authenticated staff
user for field inspection, validation, draft writes, and snapshots. A host route
must use that current actor and must not accept an actor ID from the request.

## Rehearse additive blueprint upgrades

The upgrade probe registers each version through a service provider in a fresh
PHP process. It uses the documented apply command with one disposable SQLite
database. The second version adds a field to the existing type. Applying that
version again or attempting to change a previously declared field leaves the
database byte-for-byte unchanged.

```sh
php tools/extension-compatibility/probes/blueprint-upgrade.php /path/to/candidate/vendor/autoload.php
```

## Rehearse an installed module lifecycle

Run the probe against an unpacked native candidate. If
`studio/lesson-outline` is absent, the probe copies the
candidate's Composer files and vendor directory into a temporary workspace and
installs the retained fixture there using Composer. It resolves the
fixture locally with scripts, plugins, and network access disabled. It then
compares the existing package records and vendor files before running the
lifecycle commands. The trusted probe directory must retain its sibling
`fixtures/lesson-outline` directory for this mode.

```sh
php tools/extension-compatibility/probes/module-lifecycle.php /path/to/candidate/vendor/autoload.php
```

The probe also accepts a candidate with the retained fixture already installed.
In both modes it verifies the package version, manifest, provider, and migration
bytes. It runs each lifecycle command in a fresh PHP process with a disposable
SQLite database. It checks migration and install ordering, provider registration
and boot after enablement, retained data after disablement, and an uninstall hook
that refuses to remove data. After explicit removal of that synthetic data, it
checks that uninstall removes the fixture schema.
The fixture uses installation-wide test markers. The plugin SDK supplies separate
examples of Site and Org scope. [Plugin integration guide](plugin-integrations.md)

## Rehearse a batch of Site address changes

The independent address probe prepares two Site moves and one new Site in a
disposable SQLite host. An observer cancels the first attempt after an earlier
write. The probe checks rollback, confirms that caller-owned transactions and
mixed Orgs or connections are refused, then retries the same prepared models.
It checks saved copies, after-commit callbacks, and public resolution of the new
addresses, including a path-prefixed Site. [ADR-021](decision-log.md#adr-021--sites-a-third-structural-level-and-filaments-tenant-is-the-site)

This probe qualifies concurrency and rollback, not permission or audit admission.
Before exposing a batch through a host route, require current Org-owner authority
or an explicit address-management policy for every Site, confirm a live address
move or withdrawal, and audit each real change within the batch transaction.
The method refuses an outer transaction and does not perform those host checks.
Register a host `Site::saved` observer before the batch. For each effective
`base_url` or `url_strategy` change, write the audit row on the Site connection
and throw if the audit cannot be recorded. The batch owns and commits its
transaction before it returns, so an audit attempted afterward cannot roll
back its Site changes.

```sh
php tools/extension-compatibility/probes/site-address-batch.php /path/to/candidate/vendor/autoload.php
```

## Rehearse scoped models and validation

The independent model probe uses all four scope declarations on host-owned
records in a disposable SQLite installation. It creates a lesson with the same
slug in two Sites of one Org and a Site of another Org. It checks the visibility
of Site-owned lessons, an Org-owned library, collaborators with memberships in
one or both Orgs, and the global list of formats. The probe also checks a
normalized duplicate, an edit that keeps its own slug, and a lesson selection
that becomes invalid after switching Sites.

```sh
php tools/extension-compatibility/probes/model-scope.php /path/to/candidate/vendor/autoload.php
```
