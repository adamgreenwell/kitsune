# The ADR-034 runbook

ADR-034 makes the skeleton trust `127.0.0.1` and `::1` for `X-Forwarded-For` only. That is safe while
a list of properties holds on the server itself, and those properties are not Kitsune's to test: no
unit test can see whether a second relay reaches nginx over loopback, or whether sshd still refuses
port forwarding for a session opened yesterday. Issue #111 lists the full set. The current
manifest covers nginx and relays on both topologies, with tunnel logs and PHP throttling on
tunnel hosts. Measured topology, sshd and Cloudflare account and zone checks are pending.

## What a verdict means

Every check reports one of three outcomes, and the third is the point.

| Verdict | Meaning |
|---|---|
| **PASS** | The condition was measured, and it holds. |
| **FAIL** | The condition was measured, and it does not hold. |
| **VOID** | The condition **could not be measured**. |

A run exits non-zero on a VOID exactly as it does on a FAIL, because a host that could not be
measured must never read as a host that is correct. Every check is written so that its own failure
mode is VOID rather than a quiet PASS — the design's long review found that checks fail by passing
vacuously far more often than by missing a condition outright.

Three rules make silence fail with everything else:

- **`manifest.txt` is a promise.** It lists the check ids that must produce a verdict, per topology.
  An id with no verdict is VOID. It is committed and read as an input, never generated from a run.
- **Every family that does not refuse ends with a sentinel** carrying its own verdict count, printed
  from an EXIT trap. The host scripts are piped over ssh, so a dropped connection truncates a family
  mid-stream. Each family is judged on its own stream. A sentinel that is missing, printed twice,
  malformed or short voids that whole family, and so does one that names a check twice or reports a
  check the manifest does not promise, or a verdict the sentinel does not name, or a verdict, sentinel
  or refusal glued onto output that did not end its line. A check given two verdicts is VOID, never
  the last of them, and a voided check still shows every verdict its family gave it. A run that does
  not pass keeps each family's raw output and says where.
- **A refusal is written into the stream.** A family that refuses — a precondition it cannot meet, or
  a verdict its own guard rejects — prints `REFUSED <family> <reason>` and withholds its sentinel, and
  either one voids the whole family with the reason shown. A refusal exits 1, as a FAIL does, so the
  exit status cannot say it. A rejected verdict is quoted in the reason and never printed as a verdict,
  so without this a refusal after every promised verdict left a stream that added up.

## Running it

```bash
deploy/runbook/run.sh --host forge@stage.example --expect tunnel
```

- `--expect tunnel` selects the manifest rows for a host behind a Cloudflare Tunnel.
  `--expect dns-only` selects the rows for a Forge server without a tunnel. Choose the value using
  the known host configuration. A wrong value selects the wrong checks and can still pass while
  topology measurement is pending.
- `--token-file` can supply a **read-only** Cloudflare API token to a selected Cloudflare
  family. The committed manifest has no such family, so the example can run without a token.
- `--egress-trace` names an **https** endpoint that answers with this machine's address as a server sees
  it. Behind a tunnel a check asks the edge, on the same connection as the request it is making; a host
  with no edge has nothing to ask, so the operator supplies one. It is the operator's to choose, because
  a default would send every run's address to whoever this file happened to name.
- The host needs **passwordless sudo** for this user. The scripts arrive on the remote shell's stdin,
  so a sudo that prompted would read the password from the script itself.

A successful run verifies the selected manifest checks. A full ADR-034 qualification also
requires evidence for the conditions still tracked in #111.

## After activation

Confirm the reviewed release is active on stage or Forge, then run this command
against the approved HTTPS origin.

```bash
deploy/post-activation-smoke.sh https://stage.example.test
```

The command makes an anonymous GET to `/up` and `/admin/login` at that origin,
using curl's TLS verification and discarding response bodies. Each request gets
five seconds to connect and ten seconds total. Both routes must return HTTP 200.
Any other status or incomplete request reports indeterminate product readiness
and exits nonzero. This includes an Access redirect or HTTP 503 maintenance response.

Use the deployment record to identify the active revision. The smoke reports
availability of those two routes.

### Stage deployment

Set `POST_ACTIVATION_SMOKE_ORIGIN` in the stage runner's environment to use the
same check during deployment. Use the approved origin that already reaches the
application from stage. The runner validates the origin before building the release,
then runs the check after activation and any configured PHP-FPM reload. If the
check fails, the runner exits nonzero with the new release active and the previous
releases retained. Confirm `current` and investigate the origin before choosing
recovery. Migrations precede activation, so a symlink change cannot undo them.

### Forge deployment

During an approved host rehearsal, add the origin validation before the shared
release build and the HTTPS check after Forge's `$ACTIVATE_RELEASE()` macro.
Use the checkout selected by the existing Forge deploy script. [Forge deployment tasks](https://laravel.com/forge/docs/sites/deployments#running-tasks-during-deployments)

```bash
# After entering the release directory and before the release build
smoke_origin=https://alpha.example.test
bash deploy/post-activation-smoke.sh --validate-origin "$smoke_origin" || exit 1

# After activation and any existing queue restart
bash deploy/post-activation-smoke.sh "$smoke_origin" || exit 1
```

The Forge rehearsal must record the deploy result, active revision and retained
releases after a failed check. Hosts whose approved origin requires an interactive
access challenge should use a separate operator check from an authorized network
that can reach the application.

## Layout

| Path | What it is |
|---|---|
| `run.sh` | The orchestrator: dispatch, the completeness gate, the exit code. Runs on the operator's machine. |
| `manifest.txt` | The promised check ids, per topology. |
| `host/common.sh` | Verdicts, records, the sentinel, and the guards every host check needs. Sent ahead of each host family in the same stream, never run on its own. |
| `host/*.sh` | One file per family that must run **on** the server, as root, piped over ssh. |
| `host/probe-log.sh` | Not a family: the instrument the outside families drive to see what nginx received. It installs a temporary nginx configuration and checks that removal restores the baseline. |
| `host/throttle-store.php` | Not a family: the instrument `outside/throttle.php` drives to ask the host's own application which rate-limiter bucket filled. Runs as the release owner, never as root, and reads without writing. |
| `outside/*.php` | One file per family that must reach the server from somewhere else, over the real network. Runs on the operator's machine. |
| `outside/lib.php` | Not a family: the one copy of the helpers the outside families share — the verdict protocol, running a command, driving an instrument, and reading the running configuration, down to which hostnames it serves and which of those root an application. What each family then does about one that roots none is its own. |

Tests live in `tests/Core/Release/Runbook*Test.php` and run the real scripts against fixtures, in the
style of `ReleaseScriptTest`: a deploy script is prose until something executes it.

## What a run does to the server, and to signing in

The throttle checks affect sign-in for anyone sharing the operator's egress address. The
probe log checks temporarily change the running nginx configuration.

- **Sign-in is locked out on purpose, for up to 60 seconds.** The throttle family signs in wrongly
  **seven times plus once more for every hostname the server serves the application at** — ten against a
  host serving it at three, and a hostname that roots no application, such as a `www`→apex redirect
  vhost, is recorded and left alone —
  from the machine it runs on, which is what fills and then trips Filament's login throttle. That
  throttle's key holds the component, the method and the address — and **no hostname** — so the lockout
  covers **every hostname the app serves at once**, for the operator and for anyone sharing that egress
  address. On a host that is broken in the way the check is looking for, it covers every visitor. Run it
  against stage or a not-yet-live alpha, in a maintenance window, never a server real admins are using.
- **The probe log changes the running nginx, and undoes itself.** One `conf.d` snippet gated on a 128-bit
  nonce, two reloads, a 900-second dead-man timer, and a removal that is refused unless the configuration
  hashes back to its baseline. A family that installed one FAILs loudly if it is not removed — that is a
  check of its own, not a footnote on another.
- **It signs nothing in.** Every attempt uses an address under `.invalid` and a fixed string that is not a
  password, so no real account is ever touched and no lockout of a user's own can follow.
- **It reads the host's application once per window.** `host/throttle-store.php` boots the release as its
  owner to read the two limiters' cache keys for the addresses it is asked about, and the numbers the
  release's own Livewire declares for one of them. It never writes, never warms a cache, and refuses to
  run as root.

## How it is being built

Family by family, each proven on the stage server before the next begins, because the design's own
history is that these checks stay wrong while they are prose. `manifest.txt` lists a family only when
its script exists, and the tests assert that the ids the scripts can emit and the ids the manifest
promises are the same set, under exactly the topologies each family declares it runs on — so a family
cannot land without being promised, cannot be promised without landing, and cannot quietly lose the rows
for one topology.

The order, and why: the plumbing and the completeness gate first, since nothing else is trustworthy
until an unrun family fails; then nginx, relays, the probe log and tunnel hostnames, the PHP-level
throttle, sshd (last of the host families — it restarts a live daemon), and the Cloudflare inventory,
which waits on the operator's token.
