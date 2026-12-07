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

## Run the combined rehearsal

The proposed v1.2 inventory covers 63 entries across seven probes. It includes
both Blade rendering contracts, an installed Composer module, scoped validation,
Blueprint registration and additive upgrades, scoped draft authoring, and
ordered Site address changes. These rehearsals prepare the proposal for
[#235](https://github.com/adamgreenwell/kitsune/issues/235). The compatibility
promise begins when a stable release publishes the selected inventory.

Run against a trusted production Composer install with the retained lesson
fixture installed. Keep the `exemplar`, `fixtures`, and `probes` directories
together so the checker can verify the reviewed inputs.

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
php tools/extension-compatibility/probes/site-address-batch.php /path/to/candidate/vendor/autoload.php
```

For the archive check below, the module probe can install its pinned fixture
through offline Composer in a private temporary directory. The archive's
installed dependency graph stays intact.

The draft services use the active authenticated staff actor and established
Site. The address method owns the outer transaction. Before a host route calls
it, enforce current Org address-management permissions and confirm effective
moves. Audit each effective address change on the Site connection within the
batch transaction. See [ADR-021](decision-log.md#adr-021--sites-a-third-structural-level-and-filaments-tenant-is-the-site)
and the [retained examples](../tools/extension-compatibility/exemplar/README.md).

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
| `probe_sha256` | The SHA-256 of the complete probe script. Keep its consumer source and fixture input in that script. |

A `property` entry uses a name such as `Kitsune\Example\View::$title`
and describes a publicly readable instance property. The retained consumer
checks the value and shape it relies on.

Each probe receives the candidate’s Composer autoloader as its first argument. It
exercises the actual API or rendered behavior. It exits successfully and prints one
line containing `compatible` when the checks pass. The tool starts a separate PHP
process for runtime inspection and for each distinct probe.

A same-major candidate retains every published export and includes the same
probe bytes in its own probe directory. The checker verifies both copies.
It checks the candidate’s PHP declarations, runs retained consumers from the
published probe directory, and runs probes for new exports from the candidate
directory. At the freeze, qualify the first inventory against its own probes. For a
new major, use the prior published inventory for comparison, qualify the new
inventory, and document the removed capabilities in the upgrade guide.

The candidate checker and synthetic regression fixtures prepare this workflow. The
v1.2 freeze still needs to select the inventory, retain the real consumers, and make
the check a release admission step. [Versioning and upgrades](versioning-and-upgrades.md)
