# Private Stage origin

Use this profile to rehearse the release scripts on a dedicated Coolify resource.
It serves `stage.kitsunecms.org` only on the app container's IPv4 and IPv6
loopback interfaces. No ports are published. No DNS, Access policy, tunnel
connector or public site is created. Keep the resource private through setup.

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
