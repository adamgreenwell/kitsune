# Isolated migration rehearsal on Coolify

Use this profile to bring up a disposable Kitsune destination for import tests.
It starts with the Kitsune skeleton on SQLite. Choose the destination blueprint
after startup. The app uses one CPU and 1 GiB of memory, accepts HTTPS on its
container loopback interface, and runs with its network disabled. Use a terminal
attached to the app container for administration and fixture requests.

## Provision

1. Create a dedicated Git Compose resource from the profile branch in the
   rehearsal environment. Use `/deploy/coolify/rehearsal` as the base directory
   and `/compose.yaml` as the Compose location. Select **Raw (deploy file as-is)**
   and manage build arguments in the Dockerfile. Disable automatic deployments
   and leave the Domains and port mapping fields empty.
2. Keep the four named volumes dedicated to this resource. The first boot
   generates its application key and origin certificates. Retain these volumes
   when replacing a container. Each state volume is bound to the origin recorded
   on its first boot.
3. Set `KITSUNE_REHEARSAL_HOST` to a hostname reserved for rehearsals, or use
   the default `migration.example.test`. The host needs no DNS record. Leave
   `KITSUNE_REHEARSAL_SITE_API` unset for a standard installation. Set it to
   `true` only for a Site API rehearsal. This registers the Site API routes and
   applies the optional token migration. Disabling the flag removes the routes
   at startup and keeps previously created token data in SQLite. Revoke any test
   tokens when the API rehearsal is done.
4. Confirm the app is healthy, then check the resolved commit and image in the
   deployment record. The Dockerfile pins the Kitsune commit and base images.
   The fixture Composer lock adds Sanctum to the skeleton's dependency graph.
   The paired tag `kitsune-rehearsal:d146e9e682d1-filament-5.12.5-livewire-4.4.12-lock-f69818781a52`
   identifies Kitsune revision `d146e9e682d19971004906a08912c9573f01bed1` and the
   locked Filament and Livewire versions. The `lock-` suffix uses the first
   12 characters of the SHA-256 digest of `app-dependencies/composer.lock`,
   which includes Laravel 13.46.0, Carbon 3.15.2, and Guzzle 8.6.4.

From the app terminal, with the default host, verify the origin before
provisioning a fixture owner and Site:

```sh
curl --fail --silent --show-error --noproxy '*' \
  --cacert /run/kitsune-rehearsal-ca/ca.crt \
  --resolve migration.example.test:8443:127.0.0.1 \
  -H 'Host: migration.example.test' https://migration.example.test:8443/up
php artisan kitsune:blueprint apply marketing-site --org=migration --owner=owner@example.test
php artisan kitsune:site address https://migration.example.test --org=migration --site=migration
```

The app registers the host-shell draft import command for this rehearsal profile.
Run its read-only preview before approving any draft writes, and keep the exact
report and approval digest. Follow the [draft import guide](../../../docs/import-drafts-rehearsal.md).

Use fixture or approved offline source data. Use your chosen private transfer
method to place an offline fixture file in the app's dedicated storage before
running a rehearsal. Import plans and approval records belong with the operator.

## Qualify a profile change

When refreshing the application source or dependency lock, update both Compose
image tags with the first 12 characters of the source commit, the locked Filament
and Livewire versions, and the first 12 characters of the SHA-256 digest of
`app-dependencies/composer.lock` after `lock-`.
Resolve the fixture lock with the profile's PHP base and Composer against the
pinned checkout's skeleton, local Core and Person packages, and the explicit
Sanctum requirement. For a targeted dependency fix, update the named packages
and dependencies they require, then review the lock diff before building.
Keep the previous paired image available until the replacement has passed both
qualification modes and the retained state has been verified.

Run both variants on a Docker host with Compose v2, OpenSSL and jq:

```sh
docker compose build app
bash qualify.sh
bash qualify.sh true
```

Each command uses a fresh Compose project and removes its own containers and
volumes. The checks inspect actual isolation and memory limits, use verified HTTPS,
and compare persisted state after replacing the app container. The default check
verifies that Site API routes and token storage are absent. The opt-in check
verifies draft creation, publication refusal, and token revocation.
