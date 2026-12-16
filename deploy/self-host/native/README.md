# Kitsune on a native Ubuntu host

Use a dedicated Ubuntu 22.04, 24.04 or 26.04 LTS machine on AMD64 or ARM64, with systemd running,
Bash, curl, OpenSSL, iproute2 and the standard Ubuntu package tools. The
[read-only package preflight](../../../bin/native-install-preflight.sh) prints the PHP choice and required
packages. Ubuntu 26.04 uses Ubuntu PHP 8.5. Ubuntu 22.04 and 24.04 use PHP 8.4 from the
[Surý Ubuntu repository](https://packages.sury.org/php/README.txt).

## Verify and install

Use the generated `install_run` command described in the
[release verification workflow](../../../docs/release-artifacts.md#generate-a-concrete-distribution-record)
to download the application archive, manifest and detached signature together. Independently confirm the public
key fingerprint. Inspect the installer and its Nginx configuration in the matching release source.
Run it on the dedicated target with available ports 80 and 8080.

```sh
sudo deploy/self-host/native/install.sh "$manifest" "$signature" "$public_key" "$fingerprint" \
  "$version" "$channel" "$application_archive"
```

The installer verifies the release before extraction. It installs the PHP and Nginx packages,
prepares SQLite and loads the Kitsune site on loopback. Before APT installs Nginx, the installer places a comment-only
file at `/etc/nginx/sites-enabled/default` so Ubuntu skips enabling its port 80 site during package setup.
A fresh install refuses an existing default site. If APT fails, leave the placeholder in place during
package recovery. A retry checks the file and removes it after APT succeeds. If the file has changed,
review it before retrying. The installed application lives
at `/opt/kitsune/app`; the persistent configuration, database and media live under `/var/lib/kitsune`.

The installer prints the terminal command for creating the first owner. Run it with your org slug
and email, then open <http://localhost:8080/admin/login>. Configure production TLS and network exposure
as a separate host operation after creating the owner. The installer leaves Kitsune's web listener
on loopback.

## Diagnose startup

From a checkout of the matching release, use the package preflight to identify the PHP-FPM unit.
The commands below report its state alongside Nginx, show the local listener and check the HTTP
health endpoint. A healthy installation returns HTTP 200 on loopback.

```sh
plan=$(bash bin/native-install-preflight.sh)
php_version=$(printf '%s\n' "$plan" | sed -n 's/^php=//p')
php_fpm="php${php_version}-fpm.service"
systemctl show --property=Id,ActiveState,SubState nginx.service "$php_fpm"
ss -ltn 'sport = :8080'
curl --noproxy '*' --fail --silent --show-error --max-time 5 \
  --output /dev/null --write-out '%{http_code}\n' http://127.0.0.1:8080/up
```

If a service failed, read its recent messages on the host.

```sh
sudo journalctl --no-pager --lines=50 --unit=nginx.service --unit="$php_fpm"
systemctl show --property=Id,Result,StartLimitIntervalUSec,StartLimitBurst nginx.service "$php_fpm"
```

If `Result=start-limit-hit`, check the journal for the original failure before starting the service
again. Correct the cause and let the unit's start interval elapse. During an upgrade, check the
[recorded phase](../../../docs/upgrades.md) before retrying. Keep fenced services stopped until
the upgrade procedure starts them.

If the installer reports existing state or a release mismatch, preserve the data directory and
check the installed release and backup before retrying. For a support request, share the unit state,
health result and relevant message after removing private paths or values. Keep the data directory
and its `.env` private.

## Upload limits

The Kitsune Nginx server accepts request bodies up to 24 MiB. For the application entry point,
PHP-FPM accepts up to 20 MiB per file and 24 MiB per POST, including form data. These limits
match the Docker profile and leave the system PHP settings alone. Application rules can impose
smaller limits. If an upload returns HTTP 413, check the total request size and any reverse
proxy in front of Kitsune.

## Recover or upgrade

On an interrupted fresh install, rerun the same reviewed release with the same inputs.
For an interrupted upgrade, follow the journal and recovery procedure in [the upgrade guide](../../../docs/upgrades.md). The installer
preserves the existing key and SQLite data. On a completed installation, it reports the installed
state and directs you to [upgrades](../../../docs/upgrades.md). Keep a backup of the entire data
directory while the site is stopped and store a protected copy of `APP_KEY`.

## Reruns and upgrades

A normal installer rerun verifies the manifest and archive, compares the release receipt, and
returns success for the already installed release. Use the signed upgrade workflow for a
different release. The installer accepts its commands with an `upgrade` prefix. See
[upgrade and compatibility](../../../docs/upgrades.md) for preparation, migration, staging,
traffic handoff and recovery.

If the installer asks you to resolve the upgrade journal, preserve the directory and its contents.
An empty journal directory can also trigger this refusal. Verify whether an upgrade was prepared
or interrupted before proceeding. Deleting the journal can remove the information needed for recovery.
