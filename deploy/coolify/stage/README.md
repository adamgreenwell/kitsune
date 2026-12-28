# Private Stage origin

Use this profile to rehearse the release scripts on a dedicated Coolify resource.
It serves `stage.kitsunecms.org` only on the app container's IPv4 and IPv6
loopback interfaces. No ports are published. No DNS, Access policy, tunnel
connector or public site is created by default. Keep the resource private through setup.

## Installation

Use the Git checkout with Docker Compose, preserving this file's directory
layout. Set the base directory to `/deploy/coolify/stage` and the Compose
location to `/compose.yaml`. Use raw Compose, leave domains blank, disable
automatic deployment and ensure the builder can read the parent directory.
Use a dedicated project name on one machine. The host must support Compose
inline configs, IPv6 loopback and an unprivileged listener on port 443.
The app has one CPU and 1 GiB of memory. Allow additional resources for
the build and PostgreSQL, and outbound HTTPS for Git and Composer.

To rehearse locally, run these commands in this directory.

```sh
docker compose -p kitsune-stage up -d --build
docker compose -p kitsune-stage ps -a
docker compose -p kitsune-stage exec -T app /usr/local/bin/health.sh
docker compose -p kitsune-stage exec -T app git -C current rev-parse HEAD
```

The certificate job should exit zero. Wait for both long-running services
to become healthy. Health checks the active commit, reads the migrations
table as the application role and requires HTTP 200 for both `/up` and
`/admin/login` with certificate verification. These checks do not establish
browser access, media functionality or the native host runbook verdicts.

## Operations

* Set `DEPLOY_SHA` in Compose to a reviewed full commit on main. The profile
  revision and application revision are independent. A new revision runs
  `deploy/stage-deploy.sh` and its release script. Composer resolves the
  skeleton dependencies during installation. Preserve the resulting lock
  with the evidence for that release. A restart at the same commit reuses
  the active release.
* Run one app replica. Allow the deploy to finish before stopping. A container
  replacement can interrupt service. PostgreSQL migrations can take effect
  before activation. If a deploy fails, check the logs, current link, schema
  and smoke results before retrying. A failed smoke can leave the new release
  active. Reverting the commit alone does not reverse migrations.
* Before upgrades, stop writes and back up the application and database
  together with the login, authority, origin and trust volumes. For a cold
  backup stop both services first. Encrypt backups and restore the matching
  set together. Never print the environment file, passwords or CA key.
* Rerun the certificate job monthly and restart the app after renewal.
  It replaces the 90-day leaf in its last 30 days. Verify health again.
  The connector, when separately approved, needs only the published CA
  certificate for trust. Require hostname verification and Access protection
  before routing traffic. Verify setup ownership and restrict alternate hosts.

## Optional private tunnel

Leave the `tunnel` profile off during installation. Before connecting, protect
every hostname attached to this tunnel with a restricted Access policy.
Check that anonymous requests reach the Access sign-in screen and that no
bypass policy applies. Review ownership of the installation before allowing
other users. Keep the public project domain separate.

Configure the primary tunnel route for HTTPS to `127.0.0.1:443`, Origin
Server Name `stage.kitsunecms.org` and CA Pool `/trust/ca.crt`. Keep TLS
verification enabled and leave the HTTP Host header unchanged. The origin
rejects other hostnames. Never share a development connector or its token.

Set `COMPOSE_PROFILES=tunnel` and supply `CLOUDFLARE_TUNNEL_TOKEN` privately
as a runtime-only secret to Compose. The connector reads a mounted token
file. It shares app loopback and mounts only the public CA volume. The
application does not need the token. Keep credentials out of build arguments,
source files, command lines and logs.

After redeploying, verify that the connector actually started, that the
tunnel reports healthy, and that an authenticated browser can reach the
login page. Check anonymous access again. An origin smoke test covers
only the internal HTTPS hop.

Use Compose to restart the app and its dependent connector together.
Restarting the app container alone can leave the connector attached to
an old network namespace. If origin health passes but the tunnel loses
connectivity, recreate the connector after app readiness and repeat both
browser checks. To disconnect, stop and remove the connector and clear
the profile setting. Disabling a profile alone can leave its container
running. Preserve the application and database volumes.

## Measuring a PHP request

The private Stage profile gives each request routed to the PHP front controller
an nginx-generated `X-Kitsune-Stage-Request` response header. Match that value to
the `id` in the app container's `stage-fpm` line. The access record contains only
that ID, the FastCGI response status, FPM duration in microseconds and peak PHP
allocation in bytes. It replaces the pool's default access format. The nginx
access log stays off. Other logs,
including application exceptions, are separate and may still contain private data.
Keep captures private and publish only aggregate measurements.

Use the network panel to distinguish file staging requests from the subsequent
save. Record each request separately. Summing their peaks does not give the
memory used concurrently. PHP allocation excludes browser memory, nginx and
other workers. Compare FPM duration with browser wall time separately. A gateway
timeout can precede FPM completion, and a killed worker may leave no record.
Static responses and gateway errors generated outside this location need not
carry the ID.

Run this check locally from the repository root. It uses a disposable container
with no external network or mounted Stage data. It compares a successful GET
and a rejected POST with different PHP allocations, verifies their response IDs
and checks that test markers do not enter the FPM access records.

```sh
docker build -f deploy/coolify/stage/Dockerfile -t kitsune-stage:metrics deploy/coolify
deploy/coolify/stage/tests/metrics.sh kitsune-stage:metrics
```
