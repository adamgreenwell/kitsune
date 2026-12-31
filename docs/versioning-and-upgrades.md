# Versioning, compatibility and upgrades

This policy records Adam's choices for [#211](https://github.com/adamgreenwell/kitsune/issues/211).
Kitsune has 0.x development packages; **v1.0 is not released**. Adopting this document does not publish a
release, admit an installation, qualify an upgrade or authorize a deployment.

## Versions and the contract they cover

At v1.0, stable release numbers describe compatibility with the documented application and operator contract:

- **Patch:** compatible corrections. Security corrections may reject unsafe or invalid behavior previously
  accepted by mistake; release notes must describe the change and required operator action.
- **Minor:** compatible additions to that contract, with documented migration and host-integration steps.
- **Major:** incompatible changes, with an explicit upgrade guide and a separately qualified upgrade path.

A version number is not a promise of zero downtime, an automatically reversible migration or support for
every dependency version Composer can resolve. Existing 0.x packages gain no retroactive stability promise.

| Artifact | Compatibility boundary | What an operator must check |
|---|---|---|
| `kitsune/core` | The declared application/operator contract for the release. Internal implementation remains internal. | Release notes, supported platform matrix, admitted upgrade origin and migration requirements. |
| First-party modules | Each module must declare its compatible core versions and migration requirements. | The exact module/core combination, receipt and enablement state. Composer installation, module installation and enablement are separate operations. Disabled modules may still own retained data needed for export and erasure. |
| Blueprints | The declaration version and installed receipt describe an ADR-039 merge, separately from the containing package's version. | Review the apply against current operator-owned structure and data. Reapplying the same version is not an upgrade test, and reverse is bounded by receipts and current state. |
| Host-owned skeleton | A starting project copied at installation, not a centrally rewritten application. | Merge required changes to models, routes, configuration and other host code deliberately. A core Composer update does not apply them or validate local customizations. |

### The extension freeze is still v1.2

v1.0 does **not** freeze a third-party PHP extension API. Standing Principle #2 and ADR-011 defer that
contract to v1.2. A public method, event or configuration key is not automatically part of it. Existing named
first-party exceptions in [CONTRIBUTING](../CONTRIBUTING.md#things-that-wont-be-merged) retain their exact
limits; the host-owned reader-model contract does not gain mandatory methods during an upgrade.

The v1.2 audit must name the supported surface and resolve accidental exposure before declaring it stable
([#235](https://github.com/adamgreenwell/kitsune/issues/235)). The compatibility promise starts with v1.2.0;
its stable release must publish the selected inventory and covers only the declarations and behaviors named there.
Once frozen, announce a deprecation with its replacement and migration instructions in release notes and the
relevant documentation. **Never remove deprecated public extension surface within the same major.**
The SDK and remaining release-admission work in [#238](https://github.com/adamgreenwell/kitsune/issues/238)
remain open. The [candidate extension compatibility guide](extension-compatibility.md) describes the release
checks and signing qualification without selecting exports or authorizing publication.

## Security maintenance

Adam selected **the latest stable minor, at its latest patch**, as the security-maintenance model. This is
one maintained minor line, not a promise to backport fixes to every minor of a major. Operators on an older
patch update to the latest patch; moving from an older minor requires that release's documented upgrade path.

| Version | Current security-support status |
|---|---|
| 0.x development packages, including v0.1.0, v0.1.1 and v0.2.0 | No stable-version security-maintenance commitment. Reports are still welcome through the private reporting channel. |
| v1.0 and later stable minors | Not yet released. No currently supported stable release is declared by this document. |

Before the first stable release, its announcement and [SECURITY.md](../SECURITY.md#supported-versions) must
name the actual supported minor and current patch. Before a later release supersedes a supported minor,
publish its transition instructions and the maintainer's chosen notice/overlap and end-of-support terms.
**No calendar support duration, transition window, EOL date or superseded-major coverage has been chosen.**
Those decisions remain explicit release gates, not dates inferred from a version number or this model.

Private reporting and disclosure follow [SECURITY.md](../SECURITY.md). The existing acknowledgement within
5 working days and initial assessment within 10 working days remain honest targets, not a contractual SLA.
This policy adds no staff or new response guarantee. Actual intake, notifications, continuity and private
coordination still need the human rehearsal in [#212](https://github.com/adamgreenwell/kitsune/issues/212).

## Platforms: declared requirements versus qualified combinations

The current manifests declare the following. A release must publish the exact tested versions separately;
these ranges alone do not prove that every resolvable combination works or that a retained-data upgrade passed.

| Component | Current declaration or test target | Evidence boundary |
|---|---|---|
| PHP | `^8.4`; CI targets 8.4 and 8.5 | A future PHP version satisfying the constraint is not automatically qualified. |
| Laravel | Core `^13.0`; skeleton `^13.17` | Check the resolved graph and host code, not only core's lower bound. |
| Filament / Livewire | Core `>=5.12.3 <5.12.8` / `^4.1` | Filament's narrow range covers the reviewed replacement assets. The release matrix identifies the exact tested versions. |
| SQLite | Supported default for small installs; CI uses the runner's SQLite | A stable release's matrix must record its actual SQLite version and required features. |
| PostgreSQL / MySQL / MariaDB | CI service images `postgres:17-alpine`, `mysql:8.4`, `mariadb:11.4` | PostgreSQL 17, MySQL 8.4 LTS, and MariaDB 11.4 LTS are the tested server baselines. Image tags and green fresh-schema tests do not qualify later engine versions or old schemas. Record resolved engine versions and upgrade evidence. |

Two disposable local engine rehearsals on 2026-12-07 moved isolated MariaDB **10.6.28** data directories
to **11.4.14** on ARM64 Docker. One contained a hand-written schema modeled on Org/Site ownership, with
foreign keys, JSON, an indexed generated column, and two rows including one org-shared row. After a dump
and clean stop, the same data volume started under 11.4 with `MARIADB_AUTO_UPGRADE=1`; an explicit
`mariadb-upgrade --force` checked the user tables. Both rows and generated values remained readable,
the foreign-key join found no orphan, and `CHECK TABLE` passed. In a separate probe, 10.6 created a
first `TIMESTAMP` with implicit `ON UPDATE CURRENT_TIMESTAMP`. Its stored table definition survived the
upgrade: omitting that column from an update moved its 2001 value to the server clock, while explicitly
setting it to itself kept the 2001 value. The entrypoint logged old system-table layout errors before its
automatic system-table upgrade finished; the subsequent full upgrade and table checks passed.

The ARM64 probes used hand-written tables and kept their logical dumps as evidence. A separate rehearsal seeded the Kitsune skeleton at
[`28b28904`](https://github.com/adamgreenwell/kitsune/commit/28b289044e925734246a32fcca70f9d1de4c26e4)
on MariaDB 10.6.28 using Linux AMD64 emulation in Docker Desktop. The seed produced 48 application tables
and 41 migration records across three Orgs and seven Sites. The rehearsal restored a backup of the stopped
data directory into a new disposable volume and verified that the logical data matched the origin. On that
restored 10.6 server, Core's MySQL driver added a generated summary column and an Org-leading index. Eight
entries had generated values, including Arabic text.

After a clean shutdown, MariaDB 11.4.14 opened the retained data directory. Docker Desktop's emulation had
created an empty cache directory that MariaDB treated as an invalid database. The rehearsal moved that
directory out of the fixture before invoking
[`mariadb-upgrade --force`](https://mariadb.com/docs/server/clients-and-utilities/deployment-tools/mariadb-upgrade).
All eight upgrade phases completed, and the Kitsune tables passed the server checks. Data and schema dumps
taken with the 11.4 client against both server versions matched byte for byte. Laravel reported no
pending migrations. Scoped reads returned the expected rows for the selected Site, its sibling, and the
foreign Org, and returned zero rows without context. An application write rolled back cleanly, and the
generated field lookup used the retained index.

This evidence covers the disposable fixture under CPU emulation. Existing installations still require the
origin, backup, restore, and host checks below. Native hosted hardware and MySQL 8.0-to-8.4 upgrades require
their own rehearsal.

Current module constraints are not a released compatibility matrix: commerce requires core `self.version`,
while person and svg-sanitizer require core `@dev`; the skeleton also requires core/person `@dev`.
Stable artifacts and the installer must declare and qualify their actual package graph before release
([#213](https://github.com/adamgreenwell/kitsune/issues/213)).

Changes to requirements need explicit compatibility review and release guidance. The designed default floor
remains **1 vCPU, 1 GB RAM, SQLite, no container runtime or external services** (ADR-027). A separate database,
cache/search service, Node runtime or always-on worker must not become necessary for default onboarding.
Native and optional Docker installation paths have separate acceptance gates; one does not qualify the other.

## Which installations may upgrade

Adam selected **case-by-case origin fingerprinting and rehearsal for retained pre-v1.0 databases**. No
blanket automatic upgrade support is promised for every 0.x tag, development checkout or migration ledger.
The [schema baseline audit](schema-upgrade-baseline-audit.md) records why: historical edits to an already
recorded migration do not run again, and a tag alone does not identify an installed database's current shape.

An admitted case needs exact installed source/dependencies, core/module receipts, schema and migration-ledger
fingerprints, host changes, a recoverable backup and a successful isolated rehearsal of its origin-to-target
path. [#217](https://github.com/adamgreenwell/kitsune/issues/217) owns the origin-specific repairs and retained
data evidence. The decision here chooses the admission model; it neither implements those repairs nor admits
an existing installation.

Preserve historical unknowns. A current entry type, field mapping or auth provider cannot recreate a missing
revision type, past relation state, promotion owner or audit identity. Refuse operations that cannot be made
safe without that information; do not silently invent history or choose a winning Org for conflicting Site claims.

An operator may rebuild a disposable pre-alpha installation **only after explicitly confirming that its data
need not be preserved**. Pre-alpha status alone is not permission to drop data. An unadmitted retained origin
stays preserved pending inspection and a supported path.

### Upgrade acceptance matrix

These are open evidence requirements, not passing results. A supported row must link exact source/destination,
platform and retained-data results plus its operator procedure. No stable origin-to-target pair exists yet.

| Origin or path | What exists | What is still required |
|---|---|---|
| Retained 0.x or development database | Source tags and the historical schema audit. | Case admission, actual schema/ledger fingerprint, retained-data migration and refusal/recovery evidence on each admitted engine (#217). |
| Fresh v1.0 native installation | The designed recommended default and resource floor. | Signed artifacts, safe first-owner handoff, native install and floor/host acceptance (#213–#215). |
| Fresh v1.0 Docker installation | The optional, equally supported design path. | Its own signed artifacts, first-owner and install/operator acceptance (#213, #214, #216). |
| Stable patch/minor upgrade, native or Docker | This compatibility and support policy. | Exact version pair, backups/restore, retained-data and host-edit checks, migration failure recovery and actual operator acceptance (#218). |
| Module update or blueprint apply | Lifecycle and receipt contracts in ADR-038/039. | Exact compatible package combination and sequenced migration/apply evidence preserving receipts, enablement, retained data and operator choices. |
| Cross-major upgrade | No stable-major pair yet. | An explicit compatibility decision, release-specific guide and independently qualified path; no inferred in-place support. |

### Development upgrade rehearsal, 29 December 2026

The [native and Docker procedures](upgrades.md) were exercised with disposable SQLite
installations and test signatures. The following identifiers distinguish the two builds
from other dependency resolutions of the same source.

| Build | Source commit | Application archive SHA-256 |
|---|---|---|
| Origin | `126183092ad63db73b3557003c9076ad9da0baea` | `ff7aaa44f83655ab90476fbcd4eb61e6bdd6a323954f2a802836afbf689ce78b` |
| Target | `845524a730222af71b38aa9153155e0e8a497e68` | `6c226f47f4cbeb343518f548dd01f59cc67c2bce29c7359a9e61abf95254aec9` |

The embedded `composer.lock` files recorded Laravel 13.49.0 and Livewire 4.4.14 in both
builds. Filament moved from 5.12.5 to 5.12.7. The upgrade created `import_source_configurations` and updated the enabled
Person module. Each installation had a synthetic owner and reader, private media and
data encrypted under the current and previous application keys.

- **Native Ubuntu on ARM64.** Ubuntu 22.04.5 and 24.04.5 used PHP 8.4.29. Ubuntu 26.04.1
  used PHP 8.5.4. Each guest ran installation and upgrade with one CPU and 1 GiB of RAM.
  The 26.04 guest initialized at 2 GiB before resizing. A reboot after staging left Nginx
  and PHP-FPM masked. Recovery restored the origin before traffic resumed. A regular
  installer rerun refused the different release and accepted the installed release
  without changing SQLite.
- **Docker.** Linux ARM64 and QEMU-emulated AMD64 used separate origin and target images.
  Each application container had one CPU and 1 GiB of RAM. After private activation,
  recovery restored the backup into a fresh named volume. The interrupted volume retained
  the new table. The original image started on the restored volume and served both
  `/up` and `/admin/login` with HTTP 200.

On each path the restored SQLite file matched the backup byte for byte. The new table
and its migration entry were absent. The original module receipt, accounts, configuration,
media and both encrypted markers passed readback. A fresh signed attempt completed the
upgrade. Recovery was refused after traffic handoff. A reader created after the upgrade
survived another guest reboot or container replacement.

A second Ubuntu 22.04.5 ARM64 run interrupted `recover-native` twice during the same
recovery. A test hook killed the process just before the pending state moved into
`/var/lib/kitsune`, then on retry just before the original code moved back into
`/opt/kitsune`. After each reboot the affected path was absent, both services stayed
masked and stopped, port 8080 was closed and the journal still read `staging_service`.
[Repeating recovery](upgrades.md#migrate-a-fenced-native-installation) with the original
approval restored the exact SQLite backup and the original release and module receipts.
A fresh signed attempt then reached `complete`.

These checks covered controlled process interruptions and loopback traffic.
Native AMD64, power loss during writes, official release artifacts and independent
operator acceptance remain outside this rehearsal. The stable upgrade row above stays open.

### Open draft across a build switch, 31 December 2026

The [open-form rehearsal](upgrades.md#check-a-page-that-was-open-before-the-upgrade)
used the following ARM64 development archives. Both Composer locks list Laravel 13.50.0,
Filament 5.12.7 and Livewire 4.4.14. The stock homepage changed between builds.

| Build | Source commit | Application archive SHA-256 |
|---|---|---|
| Origin | `d75890fee94c94f707fe055a879011c077a28932` | `dc09760c8f348a3b1ed7cd45181ed70a6df3b0e9c9209f3c580bdf2b2a896eee` |
| Target | `ba963f0a13311c3f31e962e313ce0812e555802e` | `abb08a4fcedc72e4b1da26b17d4e900b0e7a0db5125374deb3423c8423e3ba53` |

- **Native layout.** A disposable Ubuntu container switched the application at
  the same path over persistent storage. With either the default compiled-view
  root or a custom root, a new tab displayed the target homepage. An editor tab
  opened before the switch saved a draft title that survived a cache rebuild
  and service restart. Forcing both builds to share the original compiled-view
  directory reproduced the stale homepage. This check isolated view caching
  and form behavior outside the native upgrade controller.
- **Docker controller.** The first test-signed attempt recovered after private
  activation. The restored database matched the backup byte for byte. The
  original database differed from the restore in three header bytes, with
  identical SQL dumps. The second attempt started from that restored volume.
  Chromium submitted the open form after handoff on loopback. The draft
  survived container replacement. The controller refused recovery at `complete`
  and left the empty destination untouched.

On both paths, SQLite readback confirmed the original revision was unchanged
and exactly one new draft revision held the edited title. The Site, author,
slug and field values were unchanged. Each application ran with one CPU and
1 GiB. All 46 migration files matched across the two archives. Repeat these
checks against the supported release pair.

The [v1.0 acceptance issue](https://github.com/adamgreenwell/kitsune/issues/220) retains separate code, native,
Docker, host and human gates. A policy PR, a clean CI run or a successful fresh install cannot close those gates.

## Operator procedure and recovery limits

This is the required sequence to plan and rehearse. It is not a new universal upgrade command or a claim that
the unfinished [safe upgrade tooling](https://github.com/adamgreenwell/kitsune/issues/218) already exists.

1. **Identify the case.** Record installed and target code, resolved dependencies, receipts, schema/ledger
   fingerprints and host changes. Read the target-specific release notes. Refuse an origin without an admitted,
   evidenced path; do not substitute its version label for the database inspection.
2. **Keep a recoverable set.** Back up the consistent database, private uploads and other host-owned storage,
   code/dependency versions, configuration and matching application/previous keys. Keep secrets outside source,
   tickets and public artifacts. A database or subject export alone is not a complete installation backup.
   For SQLite, use a consistent backup mechanism or stop writes as the host's procedure requires; copying a live
   main file without its journal/WAL is not a restore plan.
3. **Prove restoration in isolation.** Restore that set with matching keys and apply the host's erasure replay
   procedure, because a backup can resurrect erased data. Verify representative Org/Site content, media bytes,
   access boundaries and key availability. Follow the existing
   [credential and backup-key instructions](credential-operations.md#rotating-app_key). No new application key
   can recover data encrypted with a lost old key. Keep provider business actions and outbound mail disabled or
   within a separately authorized isolated test setup.
4. **Rehearse the exact upgrade.** Use the admitted origin, target, engine, hosting path and host customizations.
   Follow its tested maintenance and migration order. Core schema must be ready before code using it runs;
   modules follow their compatible core and lifecycle sequence. Blueprint changes are explicit separate applies.
   Stop concurrent writers and restart persistent workers as that procedure requires. Do not guess that old
   code can keep writing safely while the schema changes.
5. **Inspect storage changes and failures.** Review field-storage proposals before an authorized schema-sync
   apply. Do not use `migrate:fresh`, uninstall/reinstall or receipt edits to repair retained data. An earlier
   successful migration or partial DDL can remain after a later failure; inspect actual schema and retry safety
   before repeating a failed operation.
6. **Verify before cutover.** Check actual application behavior, isolation/authorization, retained rows, erasure
   replay, media, keys and host conditions. Keep incomplete checks visible. A migration acknowledgement or a
   symlink switch does not establish a recovered service. Authorize host promotion separately.
7. **Recover against actual state.** Code rollback does not reverse database writes, lost columns or already
   applied DDL. Use an inspected fix-forward path or restore the consistent set with matching keys and required
   erasure replay, under the host's tested write/maintenance procedure. There is no general guarantee of lossless
   reversal of destructive migration, restored unknown history, automatic rollback or zero downtime.

The existing [release builder](../deploy/release.sh) runs migrations before its strict retained-credential
key and field-storage gates; its source forbids `migrate:fresh` and replacing `APP_KEY`. It is not evidence
that every origin above can upgrade. The [host runbook](../deploy/runbook/README.md) has separate intrusive
host checks and maintenance-window requirements; reading this policy does not authorize running them.

The merged [installation](install.md), [backup/restore](backup-restore.md) and [upgrade](upgrades.md) guides
describe the current operator boundaries; unfinished installer, signing and retained-upgrade work stays explicit.
The cold module-upgrade correction in [#313](https://github.com/adamgreenwell/kitsune/pull/313) is merged.
In a fresh process, the fully spelled `php artisan kitsune:module upgrade <package>` command skips module runtime
registration during application boot, verifies the new manifest and model declarations, and runs pending
migrations for an equal-version development package. It preserves the version receipt and enabled switch; partly
applied DDL still needs inspection and a safe retry. This code path does not qualify a retained-origin release
upgrade. Link actual origin-specific acceptance evidence when available; do not replace it with this document's
requirements or a successful documentation build.

## Release communication and decisions still open

Each release must state its actual artifact versions, qualified platforms and upgrade origins, required host
edits, migrations and recovery limits, security coverage and known unresolved gates. Security fixes follow
coordinated disclosure; ordinary deprecations name their replacement and migration path. Stable extension
deprecations retain the no-removal-within-a-major rule above.

Before v1.0, record the supported stable version and maintainer decisions about support duration and eventual
transition/EOL terms; finish signed artifacts, safe onboarding, platform/upgrade evidence and operational
security intake. None of those decisions is supplied by a 0.x package number, this policy or a documentation
merge. No release, tag, deployment, provider operation or live admission is authorized here.
