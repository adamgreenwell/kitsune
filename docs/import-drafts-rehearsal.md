# Internal draft import rehearsal

Use the [migration rehearsal runbook](migration-rehearsal-runbook.md) for the source and target scope, recovery
point and operator acceptance that go with this command.

For both `kitsune:import-drafts` and `kitsune:import-source`, copy the destination Org slug and Site handle
exactly, including capitalization and accents. A database that ignores these differences during lookup
still requires an exact match in the command.

The internal `kitsune:import-drafts` command is available when the host explicitly registers
`Kitsune\Core\Console\ImportDraftsCommand`. Use it with a disposable destination and existing
entry types. Each row supplies `source_type`, a stable string `source_id`, `entry_type`, `title`
and `slug`. JSON accepts optional `values` and `links` objects. CSV accepts the same objects in
`values_json` and `links_json` columns. Link values are ordered arrays of objects containing
`source_type` and `source_id`. The command maps each input `entry_type` token to a destination
handle supplied through a repeatable `--type` option.

Each property must appear only once within a JSON object. This also applies to the
objects embedded in CSV fields.

Check the numbers in the original file before approving a structured preview.
The finding `structured-inexact-number` holds the entire JSON document or the
affected CSV row if a number changes value during field validation or report
encoding. The host’s PHP `precision` and `serialize_precision` settings affect
these conversions. For example,
`1.20` and `1.2` are equivalent, but `1e-400` becoming zero blocks the preview.
Keep identifiers as strings. For decimal fields, export the intended value at
the configured scale and preview again.

Earlier saved reports contain the decoded values. They cannot recover digits
lost during import. Before reusing an older approval, preview the original file
again and compare the report. If it is held, check status and follow the
abandonment instructions below for an open execution.

```json
[
  {
    "source_type": "device",
    "source_id": "0042",
    "entry_type": "device",
    "title": "Notebook",
    "slug": "notebook",
    "values": {"summary": "A catalogue model."},
    "links": {"lead_image": [{"source_type": "image", "source_id": "18"}]}
  }
]
```

The destination type must declare the `summary` field and a `lead_image` relation that
accepts the media type of image `18`. Use the same `--source` and exact typed IDs
when moving between CSV and JSON so the same Site's mappings can be reused.

```sh
php artisan kitsune:import-drafts preview drafts.csv --org=demo --site=catalogue \
  --source=demo-catalogue --format=csv --type=device=device --complete > review.json
php artisan kitsune:import-drafts summarize review.json --org=demo --site=catalogue
php artisan kitsune:import-drafts digest review.json --org=demo --site=catalogue
php artisan kitsune:import-drafts apply review.json --org=demo --site=catalogue --approval="$approved_digest"
php artisan kitsune:import-drafts status review.json --org=demo --site=catalogue --approval="$approved_digest"
```

Report commands use the source, format, type mappings, completeness decision and media inventory
from the saved preview. If you supply `--source` with a draft report, it must match the saved source key exactly.
Omit `--format`, `--type`, `--complete` and `--media-manifest`
when working from a report. To change these inputs, preview again and review the new digest.
Only `preview` and `stage-media` accept `--media-root`. Apply uses the staged copy.

Use `--complete` when the input covers the intended import. Review the planned actions and findings
before approving the digest. `summarize` reads either a complete or a held report for the selected
Site. It counts planned draft actions, media descriptors, blocking findings, and source notices.
The source review summary shows each reported section's state and observation count, including
findings about incomplete coverage. Version 1 reports show `coverage` as `null`. Approve the
original report with `digest` after reviewing its full details.

If a reader marks a value as reviewed rich text, preview checks that the destination stores a single
inline rich-text value and that sanitizing it leaves the reviewed HTML unchanged. A
`reviewed-rich-text-mismatch` finding identifies the row and field. Check the field mapping and the
reviewed markup, then preview again. Apply repeats this check for saved reports.

WordPress findings can include a source field name.
`invalid-field-values` can identify a declared destination field. Keep the exact report and
approved digest for status checks and restarts. The status output reports committed draft and relation actions.
An action can also be `held` with a reason for a destination conflict, or `failed` with a reason for an explicit
write refusal whose transaction rolled back. An interrupted or unconfirmed action without a recorded reason
remains `pending`. An independently changed destination entry or schema requires a new review.
Before each pending draft or relation action, apply checks that the entry types are still
available at the destination Site. A disabled type stops the action and leaves committed receipts intact.
On a host with read replicas, the command reads destination data from the write connection
so preview, apply and status use current mappings and receipts.

When the approved preview contains reviewed WordPress row omissions, `apply` and `status`
include a `source_omissions` list with each original notice position, code, and source ID in
the preview's notice order. Draft and relation outcomes appear in `records`, and file
outcomes appear in `media` when the approval includes files.

If database contention interrupts `apply`, run `status` with the saved report and approval
to see which actions committed. Once the competing database work clears, retry `apply`
with the same report and approval to continue the pending actions.

Structured previews identify document-wide failures at position zero. These include invalid UTF-8,
an invalid CSV header, or JSON that cannot be decoded as a list, including repeated members.
Row findings use the original one-based record position, excluding the CSV header. Quoted line
breaks are part of one CSV record. The report identifies missing or mistyped metadata, unmapped
entry types, malformed field objects, and conflicts found in the destination. A malformed quoted
CSV record can consume the remainder of the file. Repair the quoting and preview again to recover
its row boundaries. A held report exits with a failure status after writing its JSON and cannot be
approved or applied.

Unlike structured draft files, JSON objects in the media manifest, reviewed WordPress projection,
reviewed ACF report, and former-address inventory stop the command when a key repeats. The error
names the input to correct.

For media, add `--media-manifest` and `--media-root` to preview. The manifest is a JSON array
whose entries specify `source_type`, `source_id`, `path`, `original_name`, `size` in bytes,
`sha256` and the destination `entry_type_id` for an enabled media type. Each `source_type` and
`source_id` pair must be unique across the drafts and media manifest. Preview reports a
repeated media identity at its position after the draft rows. Each path is relative
to the local source directory. Run `stage-media` with the approved report, digest and media root
before applying. For a completed report, `purge-staged-media` takes the same report and approved
digest and verifies the managed file before removing its staging copy. For an abandoned report,
it releases the reservation after accounting for the staging copy. Cleanup can remove an
uncommitted managed copy with a recorded checksum, using the exact recorded version on S3.
An unconfirmed remote write requires operator review. On S3, staging cleanup uses the version
captured in the staging receipt. The approved media report uses
private files scoped to the selected Site. The journal records the checksum of the prepared file
before writing it. A retry can verify and adopt those exact bytes after an interruption. If
the managed file is absent and preparation produces a different checksum, the report requires
review. A later approved report reuses an unchanged mapped asset
without uploading it again. Changed descriptors and independently edited media entries appear as
conflicts in preview.

Media prune keeps prepared objects until the import adopts them or its staging cleanup releases
the reservation.

### When a source file changes

A replacement can have the same name and size as the reviewed file. Check
the SHA-256 against the media descriptor in the saved report.

| When the file changes | What to do |
| --- | --- |
| Before preview | An `unavailable-media-asset` finding holds the report. Check the path, permissions, format, size and digest. Preview again after correcting the source. |
| After approval, before the first staging copy | If `stage-media` reports that the source differs from the approved bytes, run `status`. The execution can be `active` with that file `pending`. Restore the exact approved file and retry `stage-media` with the same report and digest before applying. |
| After successful staging | A retry checks the private staging copy. Applying the report imports the approved image even if the file at the source path has changed. |

To import a replacement, check each file’s outcome in `status` and review
any committed mappings. For an active execution, [abandon the approval](#resume-or-replace-an-approval)
and run `purge-staged-media` with the original report and digest. Then
preview the replacement and review any conflicts before approving it.

## Resume or replace an approval

Each Site processes one active approval per source. If an apply stops, run
`status` with its exact report, digest, Org and Site. Use the recorded destination
IDs and revisions to account for committed drafts and links. Review a held action before preparing a new
approval. For a recoverable interruption or local write refusal, resolve the cause, finish any pending
`stage-media` work with the same approval, then retry `apply`. A successful receipt replaces the reported
refusal for that action.

If the destination has changed, check the report's status before replacing it.
A stale report can become active before its revision check stops the apply.
Review the committed drafts, links and media for any `open` or `active` execution,
then close the approval you are replacing.

```sh
php artisan kitsune:import-drafts abandon review.json --org=demo --site=catalogue --approval="$approved_digest"
```

The next review reuses the committed records and their mappings.
For an abandoned report with media reservations, run `purge-staged-media` with
its exact report and digest to reconcile staging. Then preview the source again.
Review conflicts and use the new approval with the current destination revisions
and existing mappings.

## Review report coverage

The [registered reader example](architecture.md#run-the-registered-reader-example) exercises
preview, refusal, media staging and replay with a synthetic catalogue card.

Source records identify the destination type by an `entry_type` handle mapped with `--type`.
Registered readers must supply each record as a PHP array and omit `entry_type_id` and
`expected_revision_id`, even when the value would be `null`. Use valid UTF-8 for identifiers,
titles, field values and relation targets. Field values must also be representable in JSON.
Use plain `stdClass` objects, arrays, scalars and null. Convert object wrappers and
custom serializers to those types in the reader. When a reader supplies PHP floats, each value must survive conversion to the string
used for validation and the JSON number written to the report. This includes values
in lists. Preserve the original numeric text until the reader has checked its precision.
Keep NUL bytes (U+0000) out of draft titles, field values and field keys, including nested
values. PostgreSQL can truncate a title at that byte. A generated column can also fail when
PostgreSQL converts the entire field document to `jsonb`, even if another field is indexed.
The literal six characters `\u0000` in decoded text are safe to store.
A row that breaks these rules gets an `invalid-record` finding at its one-based position.
If the reader already reported row blockers for that position, the preview keeps those
findings and skips the row.
Valid rows remain visible for review. Correct the reader and preview again before applying.

Use the same PHP precision settings for preview, staging and apply. Before staging
media or writing drafts, the journal checks all approved field values for rounding
on the current host. If that check fails, restore the preview settings and compare
against the original source before retrying. A completed apply still returns its
receipt when only `precision` changes. Changing `serialize_precision` can prevent
even status from reading a report whose canonical JSON would change.

For an older approval with an affected title or field, check status and review any committed drafts.
Abandon an open or active execution and purge staged media as described above.
Correct the source and review a new preview before staging media or applying drafts.

The journal resolves the destination type and records the current draft revision when it
builds the report.

Version 2 reports list their covered sections. `content` covers draft values and links to mapped
records on existing entry types. `media` appears when the review includes a media inventory. Use
`--media-manifest` with an empty JSON array to record an explicitly empty inventory for CSV or JSON.
WordPress projections always include their reviewed attachment inventory. Schema changes and
redirects require separate review. An existing version 1 report still uses its original bytes and digest.

## Review a WordPress projection

Run `php bin/inspect-wordpress-acf.php SOURCE_DIR [PHP_FILES...]` from the trusted
development checkout to prepare a schema report from a disposable source copy.
The command reads `acf-json/*.json` and the explicitly selected PHP files or a
top-level `fields.php`. It parses literal ACF registrations, including the
`acf/include_fields` hook from ACF’s Generate PHP tool, without executing the
source. Supply ACF Local JSON with one field-group object per file. ACF’s
Export As JSON download contains an array and is not accepted as a Local JSON
file. Other ACF definition types in `acf-json` also block the report for review.
Stock settings for text, textarea, number, true/false, and image fields can
appear in the report without a blocker. Review the exact input hashes and any
reported custom settings, conditional rules, or unsupported definitions before
import.

The `kitsune:import-drafts preview` command can preview a reviewed local projection using
`--format=wordpress-direct` or `--format=wordpress-wxr`. Choose an explicit source key,
map the post types to destination entry types, and provide a private media descriptor
for every attachment in the projection. Attachment IDs, byte sizes and checksums must
match. The command hashes the exact projection and includes its findings and limits
in the report the operator approves. Unknown projection fields and links to attachments
outside the reviewed input are refused. Blockers prevent approval, including with
`--complete`. WXR reports keep their export limits visible in `source_notices`.

The projection modes read reviewed local files. Content
bodies and original publication state stay in source custody while destination records
remain drafts. Check taxonomy, authors, comments, headings, redirects and extension
behavior against the intended migration scope before treating a source as complete.
Preview reports `wordpress-parent-link-not-imported` for each record with a
source parent. It identifies the child by source ID and record position. Review
each reported relationship before approval and map it explicitly in the
destination when the target content needs that hierarchy.

Raw WXR and offline database previews report `wordpress-featured-image-not-imported`
for a draft whose source has featured-image metadata. Rehosting the approved file
preserves the attachment bytes. Review the affected source records and add the
relationship explicitly when the destination uses a featured image.

Raw WordPress previews report `wordpress-excerpt-not-imported` for mapped
records with a native excerpt. Review the affected source records and carry the
excerpt into a destination field when it matters to the migration.

Raw WordPress previews add one `wordpress-authorship-not-imported` notice when
any proposed draft has a creator in WXR or a positive stored post author ID.
The offline reader uses the post table. Author names, IDs, and account records
stay in source custody. Review attribution separately before publishing the
imported drafts. An unchanged saved report retains its original approval. A
fresh preview that adds the notice requires a fresh approval.

Raw WordPress previews add one `wordpress-publication-date-not-imported` notice
when a proposed draft comes from a published post with a stored UTC publication
date. The original date stays in the WXR export or offline database. If the
destination needs it for display or ordering, review the source date and record
it in a destination field before publishing the draft.

Raw WordPress previews report `wordpress-comments-not-imported` for mapped records
with comment entries in the WXR export or a positive stored post comment count in
an offline database. The notice identifies the affected post by source ID and
report position. Comment text, identities, IP addresses, and metadata stay in
source custody. The stored count can omit pending or other uncounted comments.
Inventory those separately if they are in scope for the migration.

Raw WordPress previews hold mapped posts that have a source password, including
metadata-only imports. The finding identifies the source ID. The post and its
former address stay out of the draft report. Keep the restricted post in source
custody and prepare a fresh export or offline copy that excludes it if the
rehearsal covers public content only.

The raw WXR preview uses `wordpress-taxonomy-links-not-imported` for records
with WordPress term assignments. These include default categories, tags, post
formats and custom taxonomies. The notice identifies the post and its position
in the report. When taxonomy is in scope, supply the reviewed map below.


For a local WXR 1.2 export, use `--format=wxr --wordpress-blog=ADDRESS --acf-schema=REPORT`.
The blog address must match the export. Only this preview format accepts `--acf-schema`.
Use `--wordpress-connection` and `--wordpress-prefix` only for an offline database preview
with explicit connection settings. Use `--wordpress-blog` for those two raw preview formats
and for `wordpress-addresses`. A registered reader uses `--confirm-source-url` instead.
The command rejects these options where it cannot check them. When applying a saved
report, supply the approved digest and omit the source options.

Supply the same media manifest and root for
attachments, plus the same explicit destination type map. The reader snapshots the
local file and streams items. It does not retrieve attachment URLs. The approved digest
binds the export bytes, the reviewed ACF report and the projected records. Only the WXR
path needs PHP XMLReader.

Raw previews decode HTML character references once in post titles and term names
from WordPress CDATA or stored database values. Review the resulting titles in the
draft report. To correct an earlier title on an imported draft, make and approve a
fresh preview.

A reviewed optional ACF number or image stored as an empty string clears the mapped value or
relationship. A missing optional value leaves the destination field alone. Required values and
invalid field references produce findings in preview.


For an offline MySQL or MariaDB copy, configure a separate Laravel connection with a
read-only account limited to the selected prefix's `options`, `posts`, and `postmeta`
tables. Use `--format=wordpress-database --wordpress-connection=NAME` and pass the
confirmed blog URL, exact `--wordpress-prefix`, reviewed ACF report, and type map.
The positional path in database mode is the reviewed ACF report. The reader confirms
the source URL against the prefix's `home` option and requires InnoDB for a read-only
repeatable-read snapshot. It fingerprints all post metadata in the snapshot and
keeps only the keys needed for the reviewed field and attachment mappings.
Configure source credentials in the host environment.

Add `--source-review` to either raw WordPress preview to attach the reviewed ACF field proposals and
former-address observations to a version 3 report. The ACF proposals describe the fields in the supplied
report. The schema section records that other WordPress schema definitions are outside that report's coverage.
WXR collects the exported links for mapped published posts in the same snapshot. Missing or invalid links
mark the address section incomplete and preserve the usable observations. An offline database snapshot reports
the address inventory as unavailable because this reader has no verified permalink source. Draft approval
continues to cover the content and media actions. Use Blueprint for reviewed schema changes and the separate
former-address workflow for redirect approval.

Read `schema_comparison` alongside the source proposals. It shows which type the operator mapped and which proposed
fields are missing or differ in kind, cardinality, requiredness, or option values. For a media reference,
`destination-field-media-target-unavailable` means the destination relation accepts no media type enabled
for this Site. Check the field’s allowed target types and the Site’s enabled media types. This advisory can
appear even when an optional field is empty. The row checks still block an actual link to an unavailable target.

Use `records`, `media` and
`source_review.former_addresses` to review draft actions, media descriptors and observed former links. The draft
report includes all three when the input supplies them. The separate redirect report checks whether each former
address can point to a published destination.
For a host-registered adapter, pass its exact source URL to `--confirm-source-url` during preview before using its
observations for redirect planning. Raw WordPress sources use the URL confirmed by `--wordpress-blog`.

## Review WordPress rows outside the migration

The database preview holds records whose types or statuses do not match the
draft import. An operator can supply `--wordpress-exclusions=reviewed-rows.json`
with individually reviewed source rows. The source key, exact blog address and
table prefix must match the preview invocation. For each row, record the string
post ID, exact post type and status, and the SHA-256 of its UTF-8 post content.
For a source with the `wp_` prefix, a read-only inspection can select those
values with the following query.

```sql
SELECT CAST(ID AS CHAR) AS source_id, post_type, post_status,
       SHA2(CONVERT(post_content USING utf8mb4), 256) AS content_sha256
FROM wp_posts
WHERE ID IN (42);
```

```json
{
  "format": 1,
  "source_key": "editorial-archive",
  "source_blog": "https://source.example.test",
  "table_prefix": "wp_",
  "rows": [
    {
      "source_id": "42",
      "post_type": "post",
      "post_status": "auto-draft",
      "content_sha256": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"
    }
  ]
}
```

The report lists each accepted omission by source ID. It identifies editor
auto-drafts and revisions separately from other reviewed rows, including pending
posts. A missing row or mismatched type, status, or content hash blocks approval.
Exclusions for attachments or importable records also block approval. The approval
digest covers the full database snapshot and the exact exclusion file. Apply uses
the saved report. A reviewed source copy remains available when the migration
needs additional preparation.

## Review WordPress taxonomy links

Use `--wordpress-taxonomy=reviewed-taxonomy.json` with a local WXR or an
offline WordPress database. The source must provide term definitions and post
memberships. Declare the destination type of each term
with the ordinary type map, for example `--type=wp.term.category=category` and
`--type=wp.term.post_tag=tag`. On posts, define relations scoped to the matching
term entry types. The taxonomy map names those relations and, where relevant,
the parent relation on the term type.

```json
{
  "format": 1,
  "terms": {"category": "parent_category", "post_tag": null},
  "memberships": {"post": {"category": "categories", "post_tag": "tags"}}
}
```

Use `null` for a taxonomy with no parent relation. The source taxonomy and slug
resolve each assignment to a term ID. The resulting draft identity
uses the taxonomy and that ID, and each relation keeps the order present
in WXR. For a database snapshot, the reader uses `term_order` with numeric
`term_taxonomy_id` as the tie breaker. Switching formats can reorder multi-term
relations on a newly approved report. WordPress can also attach taxonomies to
objects other than posts. The offline reader ignores WordPress's built-in
link categories. Review other taxonomies against the mapped post types when
preparing the offline copy. A new approved report can clear a previously imported
relation when the corresponding reviewed membership is now empty. Term
entries remain drafts, including terms with no attached post in the export.

Preview blocks approval if selected term definitions are absent from the source, a
mapped membership or parent is unresolved, or parent links form a cycle. Unmapped
assignments remain visible as notices. WordPress can omit term definitions
from filtered exports. Check the coverage before confirming `--complete`.
A WXR export can describe a category or tag in both its dedicated element and a
generic term element. The reader accepts a pair when the taxonomy, ID, slug, title
and parent agree. In a mapped taxonomy, conflicting definitions or repeats of the
same element stop preview.
The reviewed map and source snapshot contribute to the report's approval. To
use the map with the offline database reader, grant SELECT on the same prefix's
`terms`, `term_taxonomy` and `term_relationships` tables in addition to its
metadata tables. All six tables must use InnoDB. The term tables are read in the
same read-only snapshot. The reader holds metadata locks on the source tables
through the snapshot, so an engine change waits for the reader to finish. If
you have confirmed that a declared taxonomy in the offline database has no
terms, add its name to the map's optional `allow_empty_terms` list, for example
`"allow_empty_terms": ["category"]`. Preview reports each allowed empty taxonomy
as `wordpress-taxonomy-empty-allowed`. Applying the newly reviewed report can
clear the corresponding managed relations. WXR previews cannot use this allowance.
Detached relationships on mapped posts block approval, including
when the deleted taxonomy row leaves no way to identify the original object
type. Previously projected WordPress inputs cannot accept a taxonomy map.

### Store access for an offline WordPress copy

The host can also register the internal `Kitsune\Core\Console\ImportSourceConfigurationCommand` and
admit named offline profiles under `kitsune.imports.offline_wordpress` in the application's configuration.
Each profile contains `database` and either a canonical absolute `unix_socket` or a `host` and integer
`port`. Use an explicit socket path or the TCP address `127.0.0.1` for a local copy. The host controls
access to local and private-network profiles and verifies that each points to an offline copy separate
from its own database. Use an account with SELECT access limited to the reviewed WordPress tables.

The following example uses a host-admitted profile called `offline-copy`. At the hidden prompt, enter a
single JSON object with `blog`, `prefix`, `username` and `password`. For automation, pipe one bounded JSON
line from approved secret storage and add `--stdin --no-interaction`.

```sh
php artisan kitsune:import-source set --org=demo --site=catalogue --source=offline-blog --profile=offline-copy
php artisan kitsune:import-drafts preview acf.json --org=demo --site=catalogue --source=offline-blog \
  --format=wordpress-database --stored-wordpress-source --type=post=article --complete > review.json
```

Keep the saved profile and reviewed blog and prefix for that source. Re-run `set` to replace its login.
Use `kitsune:import-source remove --org=demo --site=catalogue --source=offline-blog --force` to remove the
login while retaining mapping history. For a different endpoint or source identity, choose a new source key.
Review and approve the resulting report through the ordinary draft workflow.

Stored access accepts `--wordpress-taxonomy` and `--wordpress-exclusions` with the same reviewed files
and SELECT grants as the environment-configured database connection. The selected source key, saved blog
address and saved table prefix must match the exclusion inventory before opening the offline connection.

During an application-key rotation, retain the previous keys in `APP_PREVIOUS_KEYS`. Use
`kitsune:import-source status` for installation-wide counts and
`kitsune:import-source reencrypt --org=demo --site=catalogue --source=offline-blog` for each retained
source. Refresh cached configuration and restart workers before checking key usage. Keep previous keys
until both the import and credential censuses clear and the matching backups
have expired. The import census checks key availability. A successful preview checks the saved envelope
and source access. Keep the matching keys with backups and replace the login if its sealing key is lost.

## Review WordPress body fields

Use `--wordpress-body=post=body` in raw WXR or offline database preview to map
one WordPress post type to an existing single rich-text field on its destination
entry type. Preview uses paragraph breaks and line breaks for plain-text bodies.
Review the converted HTML in the report. It flags markup normalization and
classic layout separately. A classic HTML body whose line breaks may change
its WordPress layout holds approval for that source record. So does a WordPress
block outside the supported static rich-text subset (paragraphs, headings,
lists, quotes and code), including dynamic and reusable blocks even when they
carry stored fallback HTML. Unsupported source elements such as `div`, tables,
description lists, heading levels outside `h2`–`h4`, and styled inline wrappers
also hold approval: unwrapping them would merge or erase visible structure.
Attributes the destination would discard, including list numbering, IDs and
classes, hold for the same reason. WordPress's `<!--nextpage-->` marker holds
because removing it would join separately paginated source pages.
Links whose URL schemes would be replaced with `#` also hold. To recover,
replace raw classic line breaks with reviewed `<p>` or `<br>` markup **without retaining
those raw newlines**. Rewrite unsupported elements and links as reviewed rich
text, or put
reviewed static block output in a separate WXR or offline database copy and
preview again. Keep the original
source available. Alternatively, leave that body unmapped and rebuild the
destination draft manually. Blockers name the source ID and destination field.
When the preview locates a blocked WordPress block comment, `source_byte_offset`
counts bytes from zero at the beginning of the source body. Look up that offset
in the UTF-8 text of `post_content` for a database export or in the decoded
`content:encoded` value for WXR. The report can contain unpublished content.
Store it with the private source materials.
Preview makes no destination changes. Apply checks the reviewed rich text against
the current field and normalization before writing drafts.

The reader retains up to 512 KiB per source body and 16 MiB of bodies per report.
The normalized values also have a 16 MiB report budget. Password-protected bodies
and recognized inline media hold approval. Media mentioned in a body needs reviewed
rehosting before conversion can proceed. The preview also holds recognized
URL-bearing attributes and CSS asset references that rich-text sanitization
would remove. Any nonempty inline or embedded CSS style is held because the
destination sanitizer removes it; review its layout and asset references in a
separate source copy. A bare URL that WordPress may auto-embed also holds until
its destination link, media or static representation is reviewed. The reader keeps the WordPress source
bytes local and includes the original body digest in its source fingerprint.
Unparseable or overly deep markup has its own blocker; simplify the markup in a
separate reviewed source copy before previewing again. A source-byte verification
blocker means the body could not be safely read or its digest did not match; check
the export, encoding and source snapshot before retrying.
The original WXR or offline database source remains the reference for held
content; the report does not reproduce it. Shortcode-shaped tokens, including
WordPress's `[[escaped]]` notation, hold approval because the source export
cannot supply plugin renderers or reproduce escape behavior. Replace them with
reviewed static output in a separate source copy or leave the body unmapped.
For database input, confirm the source table and connection
character sets before preview. A database with misdeclared text encoding can
produce a self-consistent digest of mojibake; use a corrected offline source
copy or reviewed WXR rather than guessing the original encoding in the adapter.

### Supply reviewed static bodies

Keep the original WXR or offline database export and add
`--wordpress-reviewed-bodies=PATH` to a preview with a body mapping. The JSON
file has `format` set to `1`, the exact preview `source_key`, the confirmed
`source_blog` and a `rows` list. Each row carries the `source_type` and
`source_id`, the SHA-256 of the original decoded body in `body_sha256`, and
the reviewed replacement in `html`. Include each selected post at most once.

Preview checks the original body and its digest before accepting the reviewed
HTML through the existing rich-text checks. The approval binds the original
source, review file and draft values. The report names the replaced body in
its notices and holds approval if a reviewed post is missing, has changed or
cannot be read. The review file is limited to 32 MiB, with up to 512 KiB of
HTML per row and 16 MiB of HTML total. Keep the file with the private source
materials.

When reviewed HTML contains inline images, build its image inventory using the
digest and image order of that HTML. The body review still identifies the
original WordPress body. Check the preview's text, links, images and layout
before approving the resulting draft actions.

For supported inline images, add `--wordpress-inline-media=PATH` at preview along
with the local media manifest and root. The inventory is a JSON list. Each row
contains `source_type`, `source_id`, `body_sha256`, the destination media relation
handle in `relation`, and an `images` list in body order. Every occurrence contains
the exact `url` from the body, the WordPress `attachment_id`, and the
`descriptor_sha256` of the approved attachment descriptor. It also needs a
`pairing_basis`: `url-path` requires the URL pathname to end with the exact
`_wp_attached_file` path on a segment boundary; `operator-reviewed` records an
explicit exception for resized images, CDN rewrites, or another nonmatching URL.
The path check catches obvious swaps, but a matching path does not prove what a
remote URL serves. Compare each source image with the local attachment metadata
and file before approval. For every `operator-reviewed` occurrence, inspect the
exact URL and attachment together in this inventory; preview adds a
`wordpress-inline-pairing-needs-review` notice for its source record. The approval
digest binds the exact inventory bytes. Repeat occurrences in
the inventory when a body uses the same image more than once. The attachment path
must match the offline source, and the destination field must accept its media type.
Calculate `descriptor_sha256` from PHP's compact JSON encoding of the descriptor,
with keys ordered as `source_type`, `source_id`, `path`, `original_name`, `size`,
`sha256`, and `entry_type_id`. Include `entry_type_id` even if its value is null.
The preview holds unsupported embeds, responsive source sets, mismatches, and unused
inventory. The importer reads attachment bytes from the local root.

Stage and apply the reviewed report to retain the image positions and caption text in
the draft. Captions become paragraphs next to their image. The staff editor previews
rehosted files through the existing media authorization. A public entry template can
call `{{ $richText('body') }}` in an unversioned theme or
`{{ $kitsune->richText('body') }}` in a contract 1 theme whose host has selected
the body field. An operator can use the media library to make individual assets
public. Until then, the public view preserves the caption or alternative text.

## Plan former addresses

For WXR, generate the inventory from the same local export used for preview. Pass the
same source key, confirmed blog URL and destination type mapping.

```bash
php artisan kitsune:import-drafts wordpress-addresses wordpress.xml \
  --org=ORG --site=SITE --source=SOURCE --wordpress-blog=https://old.example/blog \
  --type=post=article > former-addresses.json
```

This read-only action copies the item links of published records in the mapped post
types. A missing, repeated per-item or invalid link stops the inventory export. Review the
addresses against the source before using them. For offline database copies, supply an
inventory from the source operator because custom permalink rules can change the paths.

Once an approved draft import is complete, use `plan-redirects` with the same report,
approval digest, Org and Site. If the approved report has complete former-address
observations and a confirmed source URL, the planner can read that inventory from
the report. These rows use `source-observed` as their identity basis.

To review a separate inventory, supply `--redirect-inventory=PATH` with a local
JSON object containing `source_key`, `source_blog`, and an `addresses` list. Each
row has an asserted `source_type`, `source_id`, and absolute `url`. The source blog
must match the URL the raw import reader verified. The redirect report links the
source identity to its committed entry and records its current destination state.

The report is read-only. It holds unpublished destinations, duplicate addresses,
host-owned routes and old URLs that the Site's former-address mechanism cannot serve.
Dated URLs, query-string URLs and URLs on another origin need separate routing review.

Use `redirect-digest` with the exact saved redirect report after reviewing its findings.
The command checks the report envelope and JSON bytes before producing the approval digest.
Run `apply-redirects` with the same approved import report, choice of inventory, Org and Site.
Pass the saved redirect report as `--redirect-report` and its separately approved digest
as `--redirect-approval`. The writer applies candidates in one transaction and checks the
current routes and destinations again. Changes require a fresh report. It reuses an
already-recorded redirect when it still has the same destination.

A held dated URL or an exact WordPress ID-based permalink can include a `host_route`
proposal with the old origin, exact request URI, and destination URL. Only the built-in
WordPress readers interpret ID queries. For other readers, a matching query such as
`?p=17` stays held without a hosting proposal, even if the source URL was confirmed.
Regenerate any saved redirect report that proposed such a route before applying it.
The original draft approval remains valid. At the source
blog path, the supported plain queries are `?p=ID`, `?page_id=ID` for pages, and
`?post_type=TYPE&p=ID` for custom post types. A known old
origin or blog prefix change can also produce a proposal. The plan excludes wrong
source IDs, unrelated origins, duplicate requests and known route conflicts.
A confirmed source snapshot at the root of the former hostname can also report
a flat legacy permalink such as `/old-story/`. When its mapped destination is published and routable, the held
row can carry the exact request URI as a hosting proposal. The hosting operator
reviews it before activation.
When another Site or a host application route already serves the old address, the
report holds it without a hosting proposal.
This includes routes bound to a separate former hostname; a route on another hostname
does not claim that address.
For an external former hostname, a route without a hostname binding does not prove
that this installation serves it; the hosting operator still checks actual ownership.
A route bound to that hostname can also expose a hostless Site path claim there, so
the report holds the proposal when another Site owns the old path.
Any named Site claim on the former hostname also establishes that this application
may serve a hostless Site at a different path on that hostname.
The hosting operator reviews ownership and the destination independently before
using these proposals. `apply-redirects` handles only the Site's former addresses.
