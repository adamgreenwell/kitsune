# Rehearse an existing-site migration

Use this runbook for a bounded import into an isolated Kitsune Site. Start with the operator's agreed scope and a
reviewed copy of the source. The output is a record of what migrated, what was held, and how to recover the target.
Production routing and source retention have their own decisions.

## Record the scope for this Site

Keep one private record per rehearsal. Record reference IDs or checksums for approved inputs and backups. Keep
credentials, keys, private source data and raw provider logs in the host's approved storage.

| Record | What the operator supplies |
|---|---|
| Source and permission | Source identity, owner, approved export or read-only copy, allowed data and assets, exclusions, permitted access and the snapshot time in UTC. |
| Mapping | Mapping revision, source IDs and types, destination field handles, relationship order, locale, original status, slug and former-address rules. Record skipped features and unsupported data. |
| Target | Hosting resource and actual runtime revision, database and storage, Org and Site, allowed operators, enabled types, and any isolated reader or provider test configuration. |
| Recovery | Origin recovery point, target recovery point before import, matching code and keys, person who can authorize recovery, and expected restore time and acceptable data loss. |
| Acceptance | Required public, staff and reader journeys, per-type counts and representative records, media byte checks, route outcomes, and who accepts each result. |

Record the permitted source and target actions before acquiring data or writing the destination. If a source uses
reader identities, paid data or licensed assets, record exactly what the sample can carry. Use substitutes for excluded
assets and make their coverage visible in the report.

## Capture and review the source

1. Capture the approved export or consistent read-only snapshot, its checksum, and any accompanying schema and media
   manifests. Record the window each input represents. For WordPress, confirm the selected blog and keep the reviewed
   field definitions and approved attachment files with the export. Use the [draft import guide](import-drafts-rehearsal.md)
   for reader options and limitations.
2. If a final migration from an active source is approved later, agree the write freeze or final delta window with the
   source owner. Record the cutoff and which content, relationships and media changed since rehearsal. Reconcile the
   final snapshot against that cutoff. Treat unexplained gaps or divergent inputs as review findings.
3. Confirm the target revision and destination from the actual running instance. A dedicated [Coolify rehearsal
   profile](../deploy/coolify/rehearsal/README.md) can provide the isolated target. Verify the origin over trusted HTTPS,
   confirm which effects the environment allows, and check that the host has registered the draft import command.
4. Make a consistent target recovery set before applying any writes. Follow [Back up and restore](backup-restore.md)
   for database, media, configuration, keys and erasure replay records. Restore the set in a fresh isolated target and
   verify its state before relying on it. Record any prerequisites the restore needs from the host.

## Apply and reconcile the rehearsal

Preview against the confirmed Org and Site. Review counts by source type and status, unsupported rows, collisions,
field mappings, relationship targets and approved media checksums. Save the original preview bytes and the digest the
operator approves. Capture the target's scoped state before and after preview to verify that preview left it intact.
An incomplete review, a changed digest, or a changed destination schema or record calls for a fresh preview.

Use the draft import guide to stage approved media, apply the report and read status. Record the execution outcome
and reconcile the selected target independently. Check stable source IDs, representative values, ordered relations,
draft status, private file checksums and custody, and the absence of new rows in unrelated Sites. Apply the same
approved report again and confirm completed actions retain their destination identities. If an import stops, check
status with the saved report before deciding to resume it, abandon it, or restore the target.

Walk the public, staff and reader journeys agreed in the scope record. Check the actual deployed revision, healthy
origin, the signed-out protection boundary, staff sign-in and editor readback, and any selected reader downloads in
the isolated environment. A route that serves the stock welcome page only proves the application responds. Record
any missing theme, archive or redirect behavior as a blocker for a public replacement. Keep the owner's acceptance
separate from application and hosting readback.

## Take the rehearsal Site offline

On a runtime whose `kitsune:site address` command supports `--clear`, the operator can return the
isolated Site to admin-only mode while retaining its imported entries, media, receipts and saved
redirects. Record the current address and run the draft import status check before clearing it.

```sh
php artisan kitsune:site address --clear --org=ORG --site=SITE --force
php artisan kitsune:import-drafts status reviewed-import.json \
  --org=ORG --site=SITE --approval=APPROVAL_DIGEST
```

Check the former public entry and redirect routes, staff access on the approved admin origin,
and the retained draft and receipts. Check any hosting routes and access settings separately.
Clearing the address releases the Site's claim. Another Site can take that address while the
rehearsal is offline.

When the Site is ready to serve again, set a reviewed public address.

```sh
php artisan kitsune:site address https://rehearsal.example/edition --org=ORG --site=SITE
```

Verify the new entry URLs and their saved redirects, and confirm that drafts remain private.
Generate a fresh [former-address report](import-drafts-rehearsal.md#plan-former-addresses)
when the address or route ownership changes. Keep any former address claimed by another Site
or a host application route on hold for hosting review. Use the verified recovery set below
when the stored data itself needs to return to an earlier state.

## Recover the target or review an authorized cutover

For a rehearsal, leave the source serving and keep routing pointed at its existing destination. If counts, media,
access checks or recovery fail, pause the rehearsal and record the failed check. Restore a verified recovery set into
a fresh isolated target. If the restore fails, keep both targets isolated until a verified set or an approved repair
is available. Check database integrity, Org and Site records, media bytes, keys, host health and live behavior again
before selecting the recovered target. Keep an unconfirmed media write in its recorded custody state until the
operator has accounted for it.

When a production cutover has its own approval, include the exact host and DNS/route changes, certificate and
redirect outcomes, monitoring owner, and rollback threshold in the private record. Check the approved release and
its host conditions with the [host runbook](../deploy/runbook/README.md) before switching. Apply only the reviewed
routes and redirects, then verify the actual provider state and public HTTPS, admin and reader requests from the
intended access paths. Keep both the scope decision and the operator's acceptance receipt.

Agree who can revert traffic and where writes should go during recovery. If traffic has moved, prevent split writes,
retain records created after the switch, and verify the prior origin before restoring its route. Reconcile those
records before reopening writes and verify the restored route from the provider and a client request. Record the
operator's decision and the recovery outcome.

Set the source retention window and any retirement step as a separate decision. Keep the source snapshot, approvals,
status, scope and recovery receipts for the agreed period. Record the limitations discovered in rehearsal so the next
operator can tell which checks still need an authorized source, host or human review. [Qualification issue #223](https://github.com/adamgreenwell/kitsune/issues/223)
