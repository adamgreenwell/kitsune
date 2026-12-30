# Back up and restore

## Keep a recoverable set

A database file alone is not a recoverable installation. Keep a consistent database backup, private uploaded
media and other host-owned storage, the application's code/dependency versions and configuration, and the
matching application keys. Store secrets through the host's secure backup process, separate from public
artifacts, source control, tickets and build logs. Include the host's erasure replay records and recovery plan.

`APP_KEY` is backup-critical: stored credentials are encrypted using a key derived from it. Retain every
`APP_PREVIOUS_KEYS` value required by any retained backup and other encrypted Laravel data. Never generate a
new key as a shortcut for restoring an old database. A credential status count can prove key availability;
it does not prove ciphertext integrity or provider readiness.

For SQLite, use a consistent database backup mechanism or stop writes through the host's maintenance procedure;
copying an actively changing main file and ignoring its journal/WAL is not a restore plan. For a separate engine,
use its supported consistent backup tooling. This guide does not introduce a universal backup command, retention
period or a new automated backup product.

For each Org, [record reader erasures and export the encrypted journal](paid-retention-and-privacy.md#operator-and-restore-boundary).
Keep the journal up to date outside the backups it may need to repair. A journal captured with a snapshot
cannot include later erasures. Retain the original requests for cases that need manual reconciliation.

## Review staff access after a restore

A backup can bring back a staff session, a remembered sign-in or a grant that someone revoked
after the snapshot. A working login page tells you nothing about which browsers still have access.

**Offline checks**

1. Keep traffic closed and writers stopped. Finish the [recovery checks](upgrades.md) that compare
   the restored copy with the backup **before** changing the copy. Keep the verified backup intact.
2. Reconcile staff accounts, password changes, Org memberships and Site grants against records
   newer than the snapshot. If you cannot establish who should have access, keep the restore isolated.
3. Require fresh staff sign-in on the recovered installation. Check the effective session driver.
   Fresh native and Docker installs default to files under `storage/framework/sessions` in the
   application. Clear only the recovered installation's session data. This signs out other users of
   that store, including readers. On a shared backend, use the host's scoped invalidation procedure.
4. Revoke persistent sign-ins separately. For the default staff model, clear the restored users'
   `remember_token` values with an authorised offline database operation. A remembered browser
   can otherwise start a new session. For a custom provider, verify its own revocation procedure.
   Keep the application keys needed to decrypt stored data.
5. Verify the session store and staff tokens are cleared before starting services. Record only
   counts and outcomes. If records are unavailable or a check fails, keep traffic closed.

**Private sign-in checks**

During a rehearsal, prepare two test browsers before taking the snapshot. Keep an ordinary session
in one. In the other, choose **Remember me** and end the browser session while retaining persistent
cookies. After private startup, confirm both browsers must sign in again to open the dashboard.

During actual recovery, rely on the offline checks if those test browsers are unavailable.
In either case, sign in afresh and verify a permitted Site and a revoked Site using a test
account with those grants. Keep traffic closed if access differs from the reconciled records.

These steps cover staff browser access. Review API credentials, pending reset links and other
access mechanisms separately. An ordinary process restart does not perform this recovery procedure.

## Reconcile reader choices

A reader who withdrew permission after a snapshot can appear to have granted it on the restored
Site. The erasure journal covers erasure requests. A withdrawal on an account that still exists
needs a separate check.

After verifying the restored bytes, keep traffic, workers and outbound processing stopped.
For each affected Site, disable the purposes whose decisions may be stale. For example, from
the restored application directory, substitute the Org slug and Site handle in these commands.

```bash
php artisan kitsune:readers consent profiling --org=example --site=magazine --disable
php artisan kitsune:readers consent support_widget --org=example --site=magazine --disable
```

Check that both commands succeed. Disabling a purpose preserves its history and lets readers
withdraw a saved grant. **Reusing a previous notice version can reactivate an unexpired grant.**
Reconcile changes since the backup against independent records for each Site and purpose.
Keep processing disabled wherever the current choice is uncertain.

To ask again, use a previously unused [notice version](decision-log.md#per-site-consent-records-v11-issue-231)
and the approved retention period for that Site and purpose. A fresh notice requires a new grant.
It cannot reconstruct missing withdrawals. Document gaps when handling subject requests.

During private checks, sign in as a test reader at the Site's `/account/privacy` page. Confirm the
old grant is ineffective, grant just one purpose and verify the other stays off. Withdraw the
grant and check the next request and the reader's export. Confirm that a request with `Sec-GPC: 1`
leaves both purposes off even with a saved grant.

## Rehearse in isolation

1. Restore into an isolated environment with no public traffic or provider business actions. Use the matching
   source/dependency versions, database, storage and keys. Keep mail and payment processing disabled or in a
   deliberately isolated test configuration.
2. Verify database integrity and representative Org/Site content, access boundaries, media bytes and credential
   key availability. Complete the [offline staff checks](#review-staff-access-after-a-restore).
   [Reconcile reader choices](#reconcile-reader-choices) before processing resumes.
   A restore can bring erased readers back.
   Put the restored application in Laravel maintenance mode (`php artisan down` from its application directory).
   Stopping the web server alone does not enable this mode.
3. Follow the host's erasure replay procedure.
   [Replay each Org's reader journal](paid-retention-and-privacy.md#operator-and-restore-boundary)
   against the restored stores. Replay checks the original account's erasure anchor, a stable identifier that
   distinguishes it from another account using the same address or ID. If replay fails or reports unavailable
   receipts, keep the restore isolated. Reconcile the original requests, including any that predate erasure
   anchors, before proceeding.
4. Follow the [upgrade guide](upgrades.md) if the target code differs. Reconcile media through its documented
   read-only inspection path before any separately authorised repair. Record actual verification results and
   remaining failures; a restore command acknowledgement is not recovered service.
5. Once erasures are reconciled, leave maintenance mode (`php artisan up`) for isolated service checks.
   Run the [private sign-in checks](#review-staff-access-after-a-restore).
   Expose the restored installation only after the operator verifies the application and host and authorises
   the cutover. A successful isolated rehearsal does not authorise production promotion.

When the optional support module is implemented, its outbound admission must stay outside restored database
and configuration backups (ADR-036). Before starting a restored app or worker, leave that admission unset;
isolate a whole-host clone and revoke any copied admission before it starts. Reconcile local erasure records
before reconnecting original provider links. A restore rehearsal must prove queued support work cannot reach
those links while admission is absent.

The [credential operations guide](credential-operations.md#rotating-app_key) contains the exact bounded rotation,
strict status and previous-key retention procedure. Commerce exports and privacy obligations have their own
[operator guide](commerce-exports.md); an export does not replace a full backup, and a backup does not replace a
complete subject export.
