# Upgrade and compatibility

## Choose the instructions for your source

Use the documentation snapshot that matches the code under review or installed on your host. A development
snapshot, a clean CI result and a version label are not a stable-release or security-support promise. The
[security policy](../SECURITY.md#supported-versions) owns the current support statement. The
[versioning and upgrade policy](versioning-and-upgrades.md) separates core, modules, blueprints and copied host
code, records the latest-stable-minor/latest-patch maintenance model, and requires case-by-case fingerprints
and rehearsal for retained pre-v1.0 data. Its upgrade matrix keeps unqualified paths explicit. No support
duration, transition/EOL date or actual upgrade admission is invented here.

Before changing an installation, retain a [recoverable backup and its matching keys](backup-restore.md), inspect
the target release notes and migration requirements, and rehearse the exact change against a restored copy.
Record the actual PHP, database and dependency versions. Check separately whether the host skeleton needs edits:
it is copied at installation, not rewritten by a core Composer update.

Check the [Filament and Livewire requirements](versioning-and-upgrades.md#platforms-declared-requirements-versus-qualified-combinations)
before upgrading. Core limits the Filament versions it accepts because each upstream build needs
[reviewed replacement assets](decision-log.md#adr-008--build-on-full-filament-v5-panels).
If your application pins a version outside that range, adjust the constraint first.

Run these commands in the application to update Core and publish the assets for the resolved version.

```sh
composer update kitsune/core 'filament/*' --with-all-dependencies --minimal-changes
php artisan filament:assets
```

Verify the installed Filament version and the published asset hashes before serving traffic.

## Rehearse staff access after a Core update

For a Composer-managed host, compare your `app/Models/User.php` and
`app/Providers/AppServiceProvider.php` with the
[target model](../skeleton/app/Models/User.php) and
[target provider](../skeleton/app/Providers/AppServiceProvider.php) in the checkout
you plan to install. Merge the relevant changes into a disposable copy of your host restored from backup.
Keep your local fields, relationships and provider names.

- In `config/auth.php`, follow the staff panel guard’s `provider` setting.
  `RegistersOrgAwareProvider::on($this->app)` defaults to `users`. For a provider
  named `admins`, use `RegistersOrgAwareProvider::on($this->app, 'admins')`.
  Sign-in and session lookup both run before Org selection.
- If the model still loads every Site ID in `canAccessTenant()`, review the
  skeleton’s direct membership check. It accepts a Site and looks up the pivot
  for that account and Site. Preserve any additional restrictions your host applies.

Use the host’s account provisioning tools or fixtures to grant a test account
access to two Sites. Leave a third Site in the same Org and a Site in a second
Org unassigned. Keep an independent administrator account available for recovery.

1. Sign in, open both granted dashboards at `/admin/{site}` using each Site’s
   admin slug, and reload the first dashboard.
2. Confirm that an ungranted Site in the same Org and one in another Org both
   refuse access.
3. Use your host’s membership management process to revoke the first Site grant.
   Retry both dashboard URLs in the original session. Only the second Site
   should remain accessible.

The [first-owner tests](../tests/Core/Auth/SkeletonFirstOwnerTest.php) exercise the
checkout’s model against a fixture database. They cannot verify a deployed host’s
custom provider or model. Run the access checks on the restored host before rollout.

## Inspect a self-host installation

Run the inspection from a trusted Kitsune checkout. Use the filesystem paths for the actual installation.
For Docker, use a read-only view of the persistent volume. The command does not contact Docker or stop services.

```sh
php bin/self-host-upgrade.php inspect --mode=native --installation=/opt/kitsune --state=/var/lib/kitsune
php bin/self-host-upgrade.php inspect --mode=docker --state=/path/to/volume
```

`installed` means the installer receipts and expected layout were found. `incomplete` means there are
unclassified files, missing persistent state or invalid receipts. Keep those files and investigate before
running an installer again. An interrupted first native install also reports `incomplete` if the
installer wrote its release record and stopped before recording completion.
Earlier Docker receipts record only the source commit. A versioned Docker
receipt also identifies the exact release archive and manifest. The local image still needs to be matched
to the volume and verified release evidence.

Two application archives built from the same Git commit can contain different runtime dependencies.
Keep each archive with its signed manifest and signature, even when both builds use the same filename.
Check the installed release against the origin before selecting the target. If a rebuild changes the
archive digest, use the signed upgrade workflow. A matching commit alone cannot establish that a
dependency fix is installed.

To check the proposed release, supply its exact application archive and both the origin and target
manifests signed by the pinned release key. The key and its fingerprint come from an independent
trusted source. Pass the target machine's platform explicitly.

```sh
php bin/self-host-upgrade.php plan --mode=native --installation=/opt/kitsune --state=/var/lib/kitsune \
    --platform=linux-amd64 --key=/trusted/kitsune-release.pem --fingerprint="$KITSUNE_RELEASE_KEY_SHA256" \
    --origin-manifest="$ORIGIN_MANIFEST" --origin-signature="$ORIGIN_SIGNATURE" \
    --origin-version="$ORIGIN_VERSION" --origin-channel=stable \
    --target-manifest="$TARGET_MANIFEST" --target-signature="$TARGET_SIGNATURE" \
    --target-version="$TARGET_VERSION" --target-channel=stable --target-archive="$TARGET_ARCHIVE"
```

The plan verifies the signed release identities and the target archive's platform, size and digest. It
reports current receipt identity and any missing verification. Exit status 0 means the native receipt
already identifies the selected release archive. Status 2 means inspection or transition evidence is
still required. Status 1 means the input, release verification or proposed transition failed.
Keep both releases on the same channel. A different stable manifest must have a newer
version, ignoring build metadata after `+`. The planner refuses a downgrade or a metadata-only
change before requesting rehearsal evidence or Docker image identification.

Admission and execution are separate from this check. The plan reads neither the live SQLite ledger
nor the contents of the persisted configuration. It grants no permission to migrate or switch the
installation. Follow the [versioning policy](versioning-and-upgrades.md#which-installations-may-upgrade)
for the exact path, backup and rehearsal evidence.

### Keep configuration fixed during migration

Keep the persisted `.env` unchanged throughout a native or Docker upgrade. Even a comment
changes the bytes. Schedule [key rotation](credential-operations.md#rotating-app_key)
separately. Retaining the old key can keep encrypted data readable while staff still
need to sign in again.

The migration command compares the live file with the bytes captured for backup after
preparation, again after fencing a Docker volume, and after the migration callback returns.
These checks cannot detect a change reverted between reads or cover external environment
overrides. Keep other writers stopped until cutover finishes.

If a check fails, keep traffic closed. Inspect the journal and preserve the changed file
privately. Before fencing or schema work, the command records an abort. A fenced Docker
volume needs recovery even if migration never began. After schema work may have started,
follow the recovery procedure for the installation below. Restoring the backup brings back
its configuration. The check itself never overwrites an operator's changes.

### Check a page that was open before the upgrade

Native and Docker bundles keep compiled Blade templates in a build-specific subdirectory of
`storage/framework/views`. If you set `VIEW_COMPILED_PATH`, give the runtime user permission to
create a subdirectory there. The source commit and the bundled Composer lock determine its name.
Source checkouts and applications that install Core through Composer keep their own configuration.

On an isolated rehearsal copy, use a disposable draft and keep other editors out.
Keep the earlier build's compiled views while it remains a rollback target. Account
for these directories when sizing backups of persistent storage.

1. Load a page whose template changed between builds to populate the old cache.
   Open a saved draft in another tab. Record its Site, slug, title, body, status
   and latest revision. Change just the title and leave the edit unsaved.
2. Follow the upgrade procedure for your installation. Once the rehearsal target
   accepts writes, open the changed page in a **new** tab in the same browser
   session. Check the new content and confirm that the old content is gone.
   Leave the editor tab open and unrefreshed.
3. Submit the pending edit once. If the session expired or the result is unclear,
   inspect the record from a fresh page before retrying. A successful HTTP response
   alone cannot tell you whether the edit reached storage.
4. Restart the services or replace the target container. Reopen the draft from
   the list. For a successful save, expect the new title, one additional revision
   and the original revision intact. Verify the Site, slug, body and draft status
   are unchanged. Investigate any lost or duplicate edit before rollout.

### Compare the restored SQLite file with the backup

For native and Docker controller upgrades, use the **backup recorded for the
signed attempt** as the byte reference. Verify the restore before booting the application. The upgrade
helper uses SQLite’s backup API to create a standalone database. Its file header
can differ from the original database file, and committed changes may still be
in the original write-ahead log.

If the restored file differs from the recorded backup, keep the installation
offline and investigate. Matching rows or a successful integrity check cannot
clear that mismatch. After verification, check representative content and
permissions separately. [Backup and restore checks](backup-restore.md)

## Docker on a local engine

Use the reviewed [Docker profile](../deploy/self-host/docker/README.md) on a local Unix-socket
Docker context with a standard named volume. The controller checks the stopped origin container,
its data mount, and both exact image IDs. It binds the approval to the signed release manifests
and the volume's persistent identity. Keep the stopped origin container through publication or
recovery. A legacy commit-only receipt also requires the original image from the verified build.

Build the target with `deploy/self-host/docker/build.sh`. Put the following files in a dedicated
control directory readable by UID 33 inside the container. The helper mounts the directory
read-only. Keep signing keys elsewhere and restrict access to the rehearsal database.

| File | Input |
| --- | --- |
| `origin.manifest`, `origin.sig`, `target.manifest`, `target.sig`, `release.pem` | Both signed releases and the trusted release public key |
| Target archive under its signed basename | The same application archive used to build the target image |
| `pre-migration.sqlite` | The verified pre-migration snapshot from the isolated rehearsal |
| `approval.pem` | The independently trusted approval public key |
| `selection.json` | Release versions, channels, key fingerprints and the archive basename |
| `approval.json`, `approval.sig` | The generated request and its detached approval signature |

```json
{
  "origin_version": "v1.0.0",
  "origin_channel": "stable",
  "target_version": "v1.0.1",
  "target_channel": "stable",
  "release_fingerprint": "<release public key sha256>",
  "approval_fingerprint": "<approval public key sha256>",
  "target_archive": "kitsune-v1.0.1-linux-arm64.tar.gz"
}
```

Before stopping the service, check that the worker can load the controller. The helper mounts
the checkout’s `bin/` directory read-only at `/tools` and runs as UID and GID 33. A private
transfer can leave the files readable only by root. From the trusted checkout root, set
`origin_image` to the exact local image ID of the installed release and run the inventory
step without attaching the installation or its controls.

```sh
docker run --rm --pull never --network none --read-only --security-opt no-new-privileges \
    --user 33:33 --cap-drop ALL --mount "type=bind,src=$PWD/bin,dst=/tools,readonly" \
    --entrypoint php "$origin_image" /tools/self-host-docker-upgrade.php origin
```

Check the JSON output for the expected `receipt` and a `packages` entry for each installed
module. If the inventory is empty or incomplete, check the selected image and package
permissions before continuing. If PHP cannot open the helper,
check directory traversal and file read access for that account on the mounted tree,
including `bin/release/`. Keep the data volume, approval material and private keys separate.
The inventory checks the image and helper only. The signed request still needs the stopped
installation and its snapshot.

Stop the origin container and all external writers. The controller refuses external queues.
Use the full container ID and image ID from `docker inspect` and `docker image inspect`. Keep the
`sha256:` prefix on the image ID. Choose a new custody volume with room for the SQLite and media
backup. Keep an encrypted off-host copy of the verified backup and allow space for a separate
restored copy.

```sh
upgrade=deploy/self-host/docker/upgrade.sh
docker volume create "$custody"
"$upgrade" prepare-volume "$target_image" "$custody"
"$upgrade" request "$origin_container" "$target_image" "$data" "$custody" "$controls" > "$controls/approval.json"
```

Have the approval owner review the rehearsal and sign the emitted bytes with the approval key.
Store the detached signature as `approval.sig`, then migrate and stage with ingress disabled.

```sh
"$upgrade" migrate "$origin_container" "$target_image" "$data" "$custody" "$controls"
"$upgrade" stage "$origin_container" "$target_image" "$data" "$custody" "$controls"
```

Migration holds the entrypoint's volume lock, verifies the backup against the rehearsal, fences
startup, then runs core and module migrations. The JSON readback reports the journal phase and
backup location inside the custody volume. Use `abort` for a recorded interruption before the fence
while the origin receipt still matches. If the fence was written, use recovery before opening
traffic. Repeat `stage` after an interrupted receipt handoff.

Start a temporary container with the exact target image and application volume, using
`--network none` and no published ports. For HTTPS, bind the dedicated `/run/kitsune-tls` directory read-only or bind
both `fullchain.pem` and `privkey.pem` individually there as read-only files. Use the same mounts
on the published container. Record private readiness, then record the traffic boundary before replacing the
temporary container with one that publishes the app's loopback port.

```sh
"$upgrade" confirm-private "$origin_container" "$target_image" "$data" "$custody" "$controls" "$private_target"
"$upgrade" begin-traffic "$origin_container" "$target_image" "$data" "$custody" "$controls" "$private_target"
docker stop "$private_target"
published_target=$(docker run -d --pull never --restart unless-stopped --name kitsune-upgraded \
  --publish "127.0.0.1:${KITSUNE_PORT:-8080}:8080" \
  --mount "type=volume,src=$data,dst=/var/lib/kitsune,volume-nocopy" "$target_image")
"$upgrade" confirm-traffic "$origin_container" "$target_image" "$data" "$custody" "$controls" "$published_target"
```

Published readback verifies
`/up` and `/admin/login` on the inspected loopback port using the persisted hostname and TLS
verification where applicable. Keep any external proxy closed until the checks pass. From
`opening_traffic` onward, finish with the signed target and `confirm-traffic`. Writes may already
exist in the upgraded database. If the confirmation reply is lost, repeat `confirm-traffic` with
the same signed approval and running target. It rechecks the published installation and returns
the recorded completion.

For recovery before `opening_traffic`, stop all containers using the upgrade volume and create
a fresh, unattached volume. Recovery verifies the copy before writing the selected origin image's receipt. A versioned origin image can restore an earlier source-only receipt as its matching versioned receipt.
Keep the upgrade volume for inspection. Record the exact destination name for each attempt.

```sh
docker volume create "$restored_data"
"$upgrade" prepare-volume "$target_image" "$restored_data"
"$upgrade" recover "$origin_container" "$target_image" "$data" "$custody" "$controls" "$restored_data"
```

If the recovery reply is missing, keep ingress closed and leave the destination unattached.
Run this check **before starting the original image**, using the same signed approval and
volume names. Starting the app can change the files being checked.

```sh
"$upgrade" verify-recovery "$origin_container" "$target_image" "$data" "$custody" "$controls" "$restored_data"
```

The check mounts all three volumes read-only. It requires the journal to record `restored`
for the signed attempt, checks the origin receipt and compares the backup and restored files
against the recorded inventory. It also checks that the prepared mount and restored
files belong to the runtime user and group (33:33). Directories must have mode 0700
and files 0600, including the receipt and lock. Verification leaves permissions unchanged.
The journal omits the destination name. Even an earlier interrupted copy can pass if its
contents are identical. Use your record of the final attempt to identify the volume.

- If recovery stopped before the journal recorded `restored`, the destination may already
  boot. Keep it offline for inspection. For a still-recoverable attempt, repeat `recover`
  with the same approval and a **new** empty, prepared volume.
- If the journal says `restored` but verification fails, check the volume names, receipt and
  backup before proceeding. Keep traffic closed. Never use a successful health check alone
  to select a copy or edit the journal to force a retry.

After successful recovery or verification, [complete the offline staff checks](backup-restore.md#review-staff-access-after-a-restore)
and [reconcile reader choices](backup-restore.md#reconcile-reader-choices) on the restored volume.
Start only the selected origin image and restored volume privately.
Check `/up` and `/admin/login` and run the private sign-in checks before routing traffic to it.

To reattach the restored install in Compose, keep the original service stopped. Use the exact
origin image and an override with `volumes.data.external: true` and `volumes.data.name` set to the
restored volume. Verify the rendered mount before starting. Use new custody for a later upgrade
from the restored volume.

## Prepare a native upgrade target

Check the upgrade tooling before scheduling downtime. Use a separate, trusted checkout of
the reviewed Kitsune source with its locked Composer dependencies. The root project lists
its packages under `require-dev`, so a root `composer install --no-dev` omits the Dotenv
parser that `migrate-native` uses to check the installed configuration. Keep the tooling
outside the installed and staged applications.

On Ubuntu, inspect the tooling from the physical checkout root.

```sh
cd -P .
namei -l "$PWD/vendor/autoload.php"
stat -c '%h links' "$PWD/vendor/autoload.php"
```

The checkout, its parent directories below `/`, and `vendor/` must be real directories
owned by root with no group or other write access. The autoloader must be a regular
root-owned file with the same write restrictions and one hard link. A transferred
dependency tree can retain the build user’s ownership. If these checks fail, prepare
a fresh, trusted copy with the intended ownership before stopping services. A verified
admission alone does not check the tooling’s ownership.

[Verify the target release and archive](release-artifacts.md#offline-verifier) first. In Bash as
root, set `staging` to the canonical path of a new sibling of the current installation, such as
`/opt/kitsune-next`. Set `TARGET_ARCHIVE` to the verified file you will pass as `--target-archive`.
Use the native installer's permission rules when extracting it. Admission checks both the contents
and modes of the staged files.

```bash
(
    set -euo pipefail
    umask 022
    : "${TARGET_ARCHIVE:?Set TARGET_ARCHIVE to the verified archive}"
    LC_ALL=C tar --list --verbose --gzip --file="$TARGET_ARCHIVE" |
        awk 'substr($0, 1, 1) !~ /^[-d]$/ { exit 1 } END { if (NR == 0) exit 1 }'
    mkdir -m 0755 -- "$staging"
    mkdir -m 0755 -- "$staging/app"
    tar --extract --gzip --file="$TARGET_ARCHIVE" --directory="$staging/app" \
        --no-same-owner --no-same-permissions
)
```

The listing check accepts regular files and directories. Move the bundled `app/storage`
directory outside `$staging`. Set `state` to the same canonical absolute path you will pass as
`--state` and create these links.

```bash
(
    set -eu
    ln -sT -- "$state/.env" "$staging/app/.env"
    ln -sT -- "$state/storage" "$staging/app/storage"
    ln -sT -- "$state/storage/app/public" "$staging/app/public/storage"
)
```

Create `$staging/.release` with mode `0600`. Write the target manifest's version, its source
commit, and the lowercase SHA-256 of the verified target archive on three newline-terminated
lines, in that order. The staging root should contain `app/` and `.release`.

## Request approval for a rehearsed native upgrade

After a native rehearsal, retain its **pre-migration** SQLite snapshot and the staged target that was
verified and extracted from the signed archive. Keep both outside the running application. For
`request-native-admission`, use the same manifest and archive options as `plan` and add these options.

| Option | Input |
| --- | --- |
| `--origin-archive` | The exact application archive from the installed release |
| `--staging` | The uninstalled target tree in a sibling directory of the current installation |
| `--pre-migration-snapshot` | The standalone SQLite origin snapshot from the rehearsal |
| `--journal` | An existing mode-`0700` directory for the installation identity and upgrade journal |

The command checks the release plan and compares both application trees with their signed
archives. The installed receipt pins the origin archive digest. Keep both archives outside the
installation and allow temporary space to copy and unpack the larger archive. The checks run
one archive at a time. Added or missing files, changes to file contents and changes to file
or directory permissions inside the application all count as differences. The installer and
reference extraction both use a `0022` umask. Persistent state links are checked separately
from their contents.
Generated files under `bootstrap/cache` are excluded.

If the installed code differs, stop. Preserve your local files and compare them with the original
release in a separate directory. Reconcile changes in a disposable copy and rehearse a
host-specific upgrade. The managed installer cannot merge local edits into a signed target.
Do not overwrite the running application to make the check pass.

The command also fingerprints the pre-migration SQLite snapshot.
It prints an approval payload that includes the exact target archive digest. The installation
identity is tied to the canonical `--state` path. Retain the payload exactly as printed for offline
review and detached RSA-SHA256 signing.

Before maintenance, run `verify-native-admission` with both archives and the same release, staging and journal inputs. Omit the request's `--pre-migration-snapshot` option.
Use `--approval` for the original payload, `--approval-signature` for the detached signature,
`--approval-key` and `--approval-fingerprint` for the independently pinned approval key, and
`--attempt-nonce` from the approved request. Verification prints the exact plan ID.

The native installer accepts the same upgrade phases with an `upgrade` prefix, for example
`install.sh upgrade inspect --mode=native --installation=/opt/kitsune --state=/var/lib/kitsune`.
A regular installer rerun verifies the requested release. An interrupted upgrade blocks a regular
installer rerun until the journal is resolved. After an interrupted first install, correct the failure
and rerun with the same verified release inputs. The installer checks the saved release record,
reuses the persistent configuration and database, and records completion once `/up` and
`/admin/login` both return HTTP 200 on loopback. Finish the initial install before starting a
signed upgrade to another release. An installed release returns success without rerunning package
setup or migrations.

### Migrate a fenced native installation

The native migration phase is for the dedicated Ubuntu installer with code at `/opt/kitsune`, state
at `/var/lib/kitsune`, and the private journal at `/var/lib/kitsune-upgrades/journal`. Prepare a
root-owned private backup directory at `/var/lib/kitsune-upgrades/backups`. Use a trusted checkout
with its Composer dependencies installed.

Close ingress and stop scheduled commands and other application writers. Persistently mask and stop
both `nginx.service` and the PHP-FPM service selected in the managed Nginx configuration. A
persistent systemd mask survives a reboot. Use `migrate-native` with the verification inputs, plus
`--backup` pointing to a fresh name under the backup directory. The command checks both masks
under the installer lock, verifies the backup and origin ledger, then runs the staged application's
migrations as `www-data`. Installed module receipts must match the origin manifest and have a
package in the target manifest and staged Composer inventory. After core migrations, changed modules
run through the existing module upgrade command. The phase checks the new receipt versions and
preserves each module's installed timestamp and enabled setting. A change to the module's installed files
requires a changed Composer version so the target can defer that module's provider until its
upgrade finishes. Versioned modules must advance in SemVer order. For example, on the test
channel, `1.0.0-1` precedes `1.0.0-alpha`, and changing only the build metadata after `+`
does not advance a version. A lower module version or a switch between development and versioned module receipts
requires a separately qualified transition. Earlier development bundles that record `dev-main` with a commit-specific signed
version require an installer-specific transition before using this path with installed modules.

The command leaves services fenced after the `migrated` phase. Only the request, verification and
migration commands accept and require `--origin-archive`. Omit it for all subsequent commands,
including recovery. Run `stage-native` with the remaining verification inputs to move the target
into place and retain the previous application. If staging
stops between renames, repeat the same command with the same approval and staging path.

Run `confirm-native-private` with the signed approval and release manifest inputs. The command
starts short-lived PHP-FPM and Nginx services on private Unix sockets and checks `/up` and
`/admin/login`. The installed service units remain masked. The journal advances to `activated`
after both checks pass, the probe services stop, and the fence is checked again.

Use `recover-native` with the original signed approval, both manifests and the backup path printed
by migration while services are still fenced. Omit `--staging` and `--target-archive`; recovery uses
the archive digest in the signed approval and the retained local code. Before migration begins, it records the abort without replacing state. Once
migration has begun, it verifies and restores the backup and retains the failed state and code
for diagnosis. Recovery refuses an attempt that has reached traffic publication.

**If recovery itself stops between directory renames**, either `/var/lib/kitsune` or
`/opt/kitsune` can be temporarily absent. Keep Nginx and PHP-FPM masked and stopped,
keep other writers stopped and preserve the directories ending in `.restore-<plan>`,
`.before-<plan>` or `.failed-<plan>`. Do not recreate the missing directory or run
a fresh install.

If the journal still reads `migration_started`, `migrated`, `staging_service` or
`activated`, repeat `recover-native` from a trusted checkout outside both directories.
Use the same approval, manifests and backup path. If the command refuses the backup,
code or restored state, keep services fenced and inspect the reported mismatch.

Once the journal records `restored`, run `verify-native-recovery` with the same
options as `recover-native` from the trusted checkout. Keep services masked and
writers stopped. The command takes the installer lock, recreating it under
`/run/lock` after a reboot if needed. It checks the
signed attempt, original release receipts, runtime fingerprint, cleared boot cache
and restored state against the recorded backup. Every directory and file under
restored storage must belong to the runtime user and group, with mode 0700 for
directories and 0600 for files. Verification reports drift without changing permissions.
The database comparison includes
the stored module receipts. The retained failed trees are for diagnosis and sit
outside this check. Verification leaves the journal and restored files
unchanged. You can repeat it before starting the application.

If verification fails, keep services fenced and investigate the mismatch. The
`restored` phase alone only records the earlier restore. Require a successful
verification exit. Then [complete the offline staff checks](backup-restore.md#review-staff-access-after-a-restore)
and [reconcile reader choices](backup-restore.md#reconcile-reader-choices) on the restored copy
before unmasking and starting PHP-FPM and Nginx.
Check `/up` and `/admin/login` on loopback and run the private sign-in checks before reopening ingress. A new upgrade
attempt needs a fresh signed approval.

After the private check, run `publish-native` with the same inputs as `confirm-native-private`.
The command checks `/etc/nginx/conf.d/kitsune.conf` against the current and original installer
templates for the installed PHP-FPM version. It also checks that Nginx includes that file
and serves only the managed loopback server. Edits, extra server blocks and invalid includes
stop publication before `opening_traffic`. Preserve any host-specific settings and review the
effective configuration with `sudo nginx -T` locally. Keep the output private. You can still
recover while the journal reads `activated`.

After recording `opening_traffic`, the command replaces an unchanged original template with the
[current upload limits](../deploy/self-host/native/README.md#upload-limits) while both services
are still masked. It checks the full Nginx configuration before unmasking the services, starts
PHP-FPM and Nginx, then confirms both health routes on the installed loopback listener.

If publication stops partway through, repeat
the same signed command to finish forward. If it keeps failing, close ingress and inspect the
installed service configuration and journal before retrying. The recovery command refuses once `opening_traffic` is
recorded, since the new release may already have accepted writes. Target installation qualification
and operator acceptance are tracked under [#218](https://github.com/adamgreenwell/kitsune/issues/218).

## Check a retained pre-v1.0 database

The Forge and stage release script inspects the original Kitsune migration records and the affected
live schema before `migrate`. It refuses an incomplete ledger, an unrecorded partial schema and
historical original-table shapes that are missing required columns or constraints. If it refuses,
preserve the database and its keys, inspect a restored copy with the matching
[schema baseline audit](schema-upgrade-baseline-audit.md), and rehearse the case before proceeding.

The check covers the known historical in-place edits. The versioning policy still requires an origin
fingerprint, a recoverable backup and an isolated rehearsal for each retained installation. In a
local rehearsal, populated fixtures created from the exact `v0.1.0` and `v0.2.0` migrations kept all
original values in six tables and their original migration records when upgraded using the current
runtime. The `v0.1.1` migration trees match `v0.1.0` byte for byte. The SQLite, PostgreSQL, MySQL and
MariaDB replays also checked site and org isolation.

## Review custom reader privacy forms

The bundled privacy form includes the notice version and the number of days shown to the reader.
If your application overrides `resources/views/vendor/kitsune/readers/privacy.blade.php`, update the
override with Core. In each grant form, set the hidden field `notice` to the policy's `notice_version`
and `retention_days` to the number of days shown. Missing or outdated values return HTTP 409 without
recording a grant. Display the current choices and the error summary so the reader can review them
and decide again. Keep withdrawal available even after a purpose is disabled.

If you provide reader translations, add `privacy.unsaved` and `privacy.review`. The `privacy.expiry`
message now uses the `:count` placeholder and separate forms for one day and multiple days.

## Blueprint changes are bounded

`php artisan kitsune:blueprint status` and the org's recorded blueprint receipt describe what was applied. A
newer blueprint can add compatible structure, but existing fields and operator data are not silently rewritten
to match a template. Reapplying the same version is not proof that an upgrade from another version works.
Read [the blueprint instructions](../README.md#starting-from-nothing) and ADR-039 before choosing an apply.

`php artisan kitsune:schema-sync` reports proposed storage changes; `--force` applies them. Inspect the report
first and use the host's maintenance/backup process before applying changes. The
[field-type guide](field-types.md#7-indexing) explains why storage/index changes differ across SQLite,
PostgreSQL, MySQL and MariaDB. A code rollback does not undo a data migration; restore or reverse only through a
tested procedure that covers the actual data and key state.

## First-party modules, before the extension freeze

`php artisan kitsune:module status` reports module receipts. Installing a Composer package, installing its
module record and enabling it are separate operations. Inspect the
[module decision](decision-log.md#adr-038--a-module-is-a-composer-package-core-keeps-a-receipt-for-and-the-kernel-is-a-record-and-a-refusal)
before changing them. Disabled modules may still own data needed for a complete export or erasure.

The extension surface is deliberately unstable before v1.2. The current named host seams are first-party
exceptions, not a third-party SDK or permission to depend on arbitrary internal classes. Existing reader-model
contracts do not gain mandatory methods during an upgrade; new host capabilities require explicit integration.
The [contribution rules](../CONTRIBUTING.md) and ADR-038/039 retain the exact exceptions and limits.

## Leave with your data

Reader requests have a [scoped export path](../README.md#reader-accounts). Commerce exports have their own
[permission, decryption and delivery boundaries](commerce-exports.md). These are not a generic whole-site
migration export. The [roadmap](roadmap.md) records the remaining portability work; do not infer an unimplemented
command from the project's portability commitment.
