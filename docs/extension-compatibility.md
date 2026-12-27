# Extension compatibility and deprecation

The compatibility promise starts with v1.2.0, once its stable release publishes the
extension inventory. The freeze under [#235](https://github.com/adamgreenwell/kitsune/issues/235)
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

For example, suppose an export is stable in 1.2.0 and deprecated in 1.3.0.
Set `status` to `deprecated` and `since` to `1.3.0` in the 1.3.0 inventory.
Keep both values in 1.3.1, 1.4.0 and every subsequent 1.x release. Retain
the original probe and its digest alongside the replacement’s probe.
When comparing releases within one major, a newly listed export that is
already deprecated must also name the current release in `since`.
The [SDK upgrade workflow](../packages/plugin-sdk/README.md#upgrade-an-extension)
shows how plugin authors can check both paths during an upgrade.

## Rehearse installed Blade behavior

From a trusted Kitsune checkout, run these provisional consumer probes against
a disposable Composer installation. They record the installed runtime's
behavior for Blade contract 1 and unversioned themes while
[#235](https://github.com/adamgreenwell/kitsune/issues/235) selects the public
contract. Each prints `compatible` on success. Release qualification uses the
separate inventory, retained probe digests, and verified archive described below.

```sh
php tools/extension-compatibility/probes/blade-contract-one-split.php /path/to/candidate/vendor/autoload.php
php tools/extension-compatibility/probes/blade-unversioned-split.php /path/to/candidate/vendor/autoload.php
```

## Rehearse scoped draft authoring

Use the same disposable installed runtime to rehearse a host-defined learning
blueprint alongside Blog and DAM. The probe checks field validation, draft
revisions, ordered relations, and draft authoring on a sibling Site while
[#235](https://github.com/adamgreenwell/kitsune/issues/235) selects the public
contract.

```sh
php tools/extension-compatibility/probes/site-drafts.php /path/to/candidate/vendor/autoload.php
```

## Rehearse an installed module lifecycle

Use a disposable Kitsune installation with PHP's SQLite driver. Install the
retained `studio/lesson-outline` fixture with Composer. The probe verifies its version
and exact fixture files, then exercises the normal module commands in fresh PHP
processes against disposable SQLite. It checks install and boot order, data
retention after disablement, and uninstall refusal until the synthetic data is
cleared. This records provisional runtime behavior while
[#235](https://github.com/adamgreenwell/kitsune/issues/235) selects the public contract.

```sh
kitsune_checkout=/path/to/trusted/kitsune-checkout
candidate=/path/to/disposable-candidate
cd "$candidate"
composer config repositories.lesson-outline --json \
  "{\"type\":\"path\",\"url\":\"$kitsune_checkout/tools/extension-compatibility/fixtures/lesson-outline\",\"options\":{\"symlink\":false}}"
COMPOSER_DISABLE_NETWORK=1 composer require studio/lesson-outline:1.0.0 \
  --update-no-dev --minimal-changes --no-plugins --no-scripts --no-interaction
php "$kitsune_checkout/tools/extension-compatibility/probes/module-lifecycle.php" \
  "$candidate/vendor/autoload.php"
```

Save a copy of the Composer lock before adding the fixture. Compare it with the
resulting lock to confirm that the candidate's existing package versions and
references match. The probe prints
`compatible` when all lifecycle checks pass.

## Rehearse scoped models and validation

Run this provisional probe against a disposable Composer installation with
PHP's SQLite driver. It checks all four scope declarations on host-owned models,
including sibling Sites, separate Orgs, shared memberships, and global formats.
It also checks normalized uniqueness and scoped existence. The fixture sets the
current Site and Org as part of host setup. This records installed runtime
behavior while [#235](https://github.com/adamgreenwell/kitsune/issues/235) selects
the public contract.

```sh
php tools/extension-compatibility/probes/model-scope.php /path/to/candidate/vendor/autoload.php
```

## Rehearse additive blueprint upgrades

Run this provisional probe against a disposable Composer installation with
PHP's SQLite driver. It registers and applies each fixture blueprint version
in a fresh PHP process against the same SQLite database. It reads back the
added field and the original field's settings. Reapplying the additive version
or refusing an attempt to narrow the original field leaves the fixture's
database bytes unchanged. [#235](https://github.com/adamgreenwell/kitsune/issues/235)
selects the public contract.

```sh
php tools/extension-compatibility/probes/blueprint-upgrade.php /path/to/candidate/vendor/autoload.php
```

## Run the combined rehearsal

The proposed v1.2 inventory covers both Blade rendering contracts, an installed
Composer module, scoped validation, Blueprint registration and additive upgrades,
and scoped draft authoring. These rehearsals prepare the proposal for
[#235](https://github.com/adamgreenwell/kitsune/issues/235). The compatibility
promise begins when a stable release publishes the selected inventory.

Run against a trusted production Composer install with the retained lesson
fixture installed. Retain a copy of `tools/extension-compatibility/` from the
reviewed source alongside the inventory. Keep its `exemplar`, `fixtures` and
`probes` directories together. The model scope probe verifies the digest of
`exemplar/model-scope-runtime.php` before running that copy. The retained
consumers can run outside the development checkout.

```sh
php bin/rehearse-extension-compatibility.php /path/to/candidate/vendor/autoload.php
```

The report names the `pre-freeze` mode, export count and probe count. For a
focused run, pass the same autoloader to the relevant command.

```sh
php tools/extension-compatibility/probes/blade-contract-one.php /path/to/candidate/vendor/autoload.php
php tools/extension-compatibility/probes/blade-unversioned.php /path/to/candidate/vendor/autoload.php
php tools/extension-compatibility/probes/site-drafts.php /path/to/candidate/vendor/autoload.php
php tools/extension-compatibility/probes/module-lifecycle.php /path/to/candidate/vendor/autoload.php
php tools/extension-compatibility/probes/model-scope.php /path/to/candidate/vendor/autoload.php
php tools/extension-compatibility/probes/blueprint-upgrade.php /path/to/candidate/vendor/autoload.php
```

For the archive check below, the module probe can install its pinned fixture
through offline Composer in a private temporary directory. The archive's
installed dependency graph stays intact.

The draft services use the active authenticated staff actor and established
Site. See the [retained examples](../tools/extension-compatibility/exemplar/README.md).
Site address batching remains a separate candidate under [#71](https://github.com/adamgreenwell/kitsune/issues/71)
while rollback recovery depends on a local Laravel patch.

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
| `probe_sha256` | The SHA-256 of the complete probe script. The script verifies the exact bytes of any companion consumer or fixture files. |

A `property` entry uses a name such as `Kitsune\Example\View::$title`
and describes a publicly readable instance property. The retained consumer
checks the value and shape it relies on.

Each probe receives the candidate’s Composer autoloader as its first argument. It
exercises the actual API or rendered behavior. On success, it exits with status
zero, writes exactly `compatible` followed by a line feed to standard output, and
leaves standard error empty. The tool starts a separate PHP process for runtime
inspection and for each distinct probe.

When qualifying an archive, the retained `module-lifecycle` probe also receives
`--stock-runtime` followed by the path to the candidate copy of its probe script.
It uses that path to verify the supplied fixture, and installs the fixture in a
private temporary directory alongside the extracted archive.

A same-major candidate retains every published export and includes the same
probe bytes in its own probe directory. Keep the exact spelling and capitalization
of each published PHP type, including the namespace and the type that owns an
exported member. A case-only rename can break the first autoload on a
case-sensitive filesystem even when a probe using an already loaded type passes.

The checker verifies both copies of each retained probe.
It checks the candidate’s PHP declarations, runs retained consumers from the
published probe directory, and runs probes for new exports from the candidate
directory. At the freeze, qualify the first inventory against its own probes. For a
new major, use the prior published inventory for comparison, qualify the new
inventory, and document the removed capabilities in the upgrade guide.

Stable signing requires a signed qualification for the exact manifest starting
at v1.2.0. The freeze still needs to select the inventory and retain the published
consumers. [Release artifact qualification](release-artifacts.md#qualify-stable-extension-releases) · [Versioning and upgrades](versioning-and-upgrades.md)
