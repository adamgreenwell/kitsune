# Kitsune in Docker

This profile serves a production Kitsune application with PHP-FPM, nginx and SQLite. It starts with an
empty database and keeps the same configuration and data across container replacement.

## Verify and build the image

Use the generated `install_run` command described in the
[release verification workflow](../../../docs/release-artifacts.md#generate-a-concrete-distribution-record)
to download the application archive, manifest and detached signature together. Obtain the trusted public key and
fingerprint through the release's independent trust channel. Build with the reviewed profile from the
matching release source.

```sh
deploy/self-host/docker/build.sh "$manifest" "$signature" "$public_key" "$fingerprint" \
  "$version" "$channel" "$application_archive" linux/arm64 "$image"
```

Use `linux/amd64` on AMD64. The command verifies a private copy of the archive before Docker receives it.
The resulting image records the application source commit and archive SHA-256. It retains the
verified manifest and signature at `/usr/local/share/kitsune-release/` for later inspection. Use the
independently trusted key and fingerprint when verifying those retained copies. The image uses the
PHP 8.4 official FPM image family and includes the built app, SQLite, nginx and runtime libraries.
The final build checks that the application user can load the required extensions in PHP CLI and FPM. It also
checks that PHP build helpers, PEAR, PECL, the Phar command, compilers, Composer and Node tooling
are absent from the runtime PATH. PHP can still read Phar archives. Build custom extensions in
the extensions stage and enable them in the final image before these checks.
The versioned artifact and production trust-root publication are tracked in [#213](https://github.com/adamgreenwell/kitsune/issues/213).

## Start and create the first owner

```sh
export KITSUNE_IMAGE="$image"
docker compose -f deploy/self-host/docker/compose.yaml up -d
docker compose -f deploy/self-host/docker/compose.yaml exec app \
  php artisan kitsune:blueprint apply blog --org=myblog --owner=you@example.test
```

Open <http://localhost:8080/admin/login>. The first-owner command prompts for a password in your terminal.
Use `KITSUNE_PORT` to change the initial local port. The Compose profile binds to loopback. The app runs as
the image's `www-data` user, UID 33. Run a single application container per data volume.

For public HTTPS, supply `/run/kitsune-tls/fullchain.pem` and `/run/kitsune-tls/privkey.pem`
as read-only files readable by UID 33. Bind a dedicated directory at `/run/kitsune-tls`
read-only or use two individual read-only bind mounts. Prefer the directory when your renewal
tool replaces files. An individual bind can keep pointing to the old file after replacement.
Recreate the container after renewal and check the certificate it serves.

Repeat the mounts on the private and published upgrade containers. The helper checks each
container separately and rejects partial pairs, overlapping mounts and writable TLS mounts.
It does not compare host paths between containers. Set `KITSUNE_APP_URL` to the HTTPS
origin on first start. nginx terminates TLS inside the container on port 8080. Initialize the owner through
the terminal before exposing that port publicly. Use the persisted `.env` to change the origin later and
keep `SESSION_SECURE_COOKIE=true` for HTTPS. The container health check probes the local nginx listener.
Check the public certificate separately when setting up the public address.

## Diagnose startup

From the same Compose project, check the container state and recent startup messages. The state
listing includes stopped containers and shows the published address and health when available.
If Compose could not create a container, use the error from `docker compose up` to diagnose the
Docker-side failure.

```sh
docker compose -f deploy/self-host/docker/compose.yaml ps -a
docker compose -f deploy/self-host/docker/compose.yaml logs --tail 50 app
```

For the default HTTP profile, probe the published loopback port and expect HTTP 200.

```sh
published=$(docker compose -f deploy/self-host/docker/compose.yaml port app 8080)
curl --noproxy '*' --fail --silent --show-error --max-time 5 \
  --output /dev/null --write-out '%{http_code}\n' "http://$published/up"
```

To identify the local image, compare its revision and archive digest with the verified manifest.

```sh
docker image inspect "$KITSUNE_IMAGE" \
  --format '{{ index .Config.Labels "org.opencontainers.image.revision" }} {{ index .Config.Labels "org.kitsunecms.runtime-archive.sha256" }}'
```

If startup reports a volume lock, find the container already serving that volume. If it reports a
missing database, missing configuration or release mismatch, preserve the volume and check the
installed release and backup before retrying. For a support request, share the revision, health
state and relevant message after removing private paths or values. Keep the volume and its
`.env` private.

## Restart, recover and upgrade

The named volume at `/var/lib/kitsune` holds the SQLite file, the private `.env` with `APP_KEY`, and
application storage including media. Back up the whole volume, including its hidden receipt and configuration files, with the app stopped. Keep an encrypted
copy of `APP_KEY` alongside the [backup and restore](../../../docs/backup-restore.md) instructions.

Restart or recreate the container with the same image and volume. New installs record the precise archive
and manifest before writing configuration or running migrations. An interrupted first run can resume using
the same release archive and manifest, with its original configuration and key. A volume that contains application state without a
completion or matching interruption receipt needs inspection. Preserve the volume while investigating the
failure. Volumes from earlier builds can still restart when their completed source receipt matches.

An established volume with a missing database, missing configuration or different release is refused.
Follow the [upgrade guidance](../../../docs/upgrades.md) before planning a release change.
`docker compose down` keeps the volume. `docker compose down -v` deletes it.
