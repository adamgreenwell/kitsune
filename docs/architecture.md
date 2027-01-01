# Kitsune — Core Architecture

**Companion to:** [`decision-log.md`](decision-log.md) (*why*) and [`roadmap.md`](roadmap.md) (*what and when*). This doc is the ***how***.
**Created:** 2026-09-07
**Status:** Design. Verified against Filament v5.7.8 source and a working measurement spike. Open items flagged inline.

---

## 1. Platform baseline

| | | |
|---|---|---|
| **PHP** | **`^8.4`** minimum; CI tests **8.4 and 8.5**; the alpha targets **8.5** on Ubuntu 26.04 | 8.4 security-supported to **Dec 2028**; 8.5 to **Dec 2029**. 8.3 is *already* security-only (active support ended Dec 2025), so it's a poor floor for a greenfield project. Revisit the floor at v1.0 |
| **Laravel** | 13.x | Bugfixes to Q3 2027, security to 2028-03-17 |
| **Filament** | [5.x version range](versioning-and-upgrades.md#platforms-declared-requirements-versus-qualified-combinations) | Bound to the reviewed editor, upload and Support assets ([ADR-008](decision-log.md#adr-008--build-on-full-filament-v5-panels)) |
| **Database** | PostgreSQL primary; MySQL 8.4 LTS / MariaDB 11.4 LTS tested baselines; **SQLite for small single-site installs** | Postgres/MySQL use STORED generated columns. **SQLite cannot `ALTER TABLE ADD COLUMN` a STORED generated column, but can add a VIRTUAL one, and VIRTUAL columns can be indexed** (as expression indexes) — so index-on-demand works there too, via the driver abstraction. Serves pillar three: no database server required |
| **License** | plain MPL-2.0 (never Exhibit B) | |

**Why PHP 8.4 is the right floor for *this* project specifically** — beyond "newer is nicer":

- **Property hooks** let the `Entry` model expose JSON-backed dynamic fields as real typed properties with `get`/`set` hooks, instead of magic `__get`/`__set`. That means PHPStan can actually analyze field access, and IDEs can complete it. For a schema engine whose entire premise is dynamic fields, this is the difference between a statically-analyzable core and a bag of magic.
- **Asymmetric visibility** (`public private(set)`) fits field and storage definitions, which are read everywhere and written only by the schema engine.
- **Lazy objects** defer expensive schema hydration until something actually touches it.
- **`#[\Deprecated]`** directly serves Standing Principle #2 — deprecate, never remove.

---

## 2. Admin routing — the decision that shapes everything

Two designs were tested with an instrumented spike (Laravel 12 + Filament v5.7.8), not reasoned about. One of them is **impossible**, not merely slow.

### ❌ Rejected: `ResourceConfiguration` (one Resource registered N times)

This was the design in the first roadmap draft. **It cannot support org-owned entity types at all.**

`panel()` runs during service-provider boot — before routing, auth, and tenancy. Instrumented on a real authenticated request:

```
panel() ran | Filament::getTenant()=NULL | auth()->id()=NULL | request()->route()=NULL
```

Filament says so in its own source (`IdentifyTenant.php:15-19`): *"Tenant identification occurs in this middleware... Queries in earlier middleware or service providers will not be tenant-scoped."*

The tenant is a **route parameter**, so there is one route table shared by every tenant. You'd have to register the **union of every tenant's types**, on every request. 500 tenants × 20 types = 10,000 configurations = **40,000 routes per request.**

Measured cost — exactly 4 route registrations per configuration, linear, no knee:

| Configs | Admin routes | Boot (median) |
|---|---|---|
| 0 | 7 | 145 ms |
| 200 | 807 | 186 ms |
| 1000 | 4007 | 238 ms |
| 2000 | 8007 | 333 ms |

**And it is not cacheable.** `Panel::cacheComponents()` deliberately writes `'resourceConfigurations' => []`.

**Worst of all, `route:cache` breaks it silently.** Cached at N=200, then changed the DB:

- Types added → new routes don't exist, 404 until you re-cache
- Types removed → **822 stale routes survive and stay reachable.** `getConfiguration()` returns `null` and `getSlug()` silently falls back to the default. If the configuration carried your tenant/type scope, that's a **scoping failure that returns HTTP 200, not an error.**

That last line is the six-month bug. It's why this is rejected rather than optimized.

### ✅ Adopted: entity type as a route parameter

One `EntryResource`, with the type as a path segment:

```
admin/{tenant}/c/{type}                  → entries.index
admin/{tenant}/c/{type}/create           → entries.create   (404 for a media type: its files arrive through the list's Upload action, ADR-042 decision 3)
admin/{tenant}/c/{type}/{record}         → entries.view
admin/{tenant}/c/{type}/{record}/edit    → entries.edit
```

> **`{tenant}` is Filament's route parameter name**, and is the one place the word survives under ADR-021's naming rule. It resolves to a Kitsune **Site**. Everything downstream of the route — models, columns, scopes — says `Org` or `Site`.

**7 admin routes total, with 201 types in the database.** Flat in N, forever.

Verified properties:

- `Page::route(string $path)` accepts arbitrary paths — officially documented: *"Any parameters defined in the route's path will be available to the page class."*
- **`route:cache` is fully compatible.** A type inserted *after* caching returned HTTP 200 and appeared in the sidebar. `{type}` is a parameter — there is nothing to go stale
- You keep the **full Resource**: route-model binding, policies, relation managers, breadcrumbs, global search. No custom Pages needed
- Full rendered request at 207 nav items: 353 ms vs Design A's 369 ms. Speed isn't the differentiator at moderate N — **org-specificity and cache correctness are**

### Required implementation details

Three of these are not optional. Skip any one and it breaks.

1. **`$slug = 'c'`, pages at `/{type}`, `/{type}/create`, `/{type}/{record}`, `/{type}/{record}/edit`.** Register hard-coded segments *before* wildcards.

2. **Never add `{type}` to `mount()`.** `ListRecords::mount(): void` and `EditRecord::mount(int|string $record): void` are signature-locked — adding a parameter is a **PHP fatal error**. Use Livewire's `boot{Trait}()` hook, exactly as Filament does for parent records:

   ```php
   #[Locked] public string $type;
   public function bootInteractsWithEntryType(): void { /* resolve from route */ }
   ```

   Read `request()->route()->parameter('type')`, falling back to `original_request()->route()->parameter('type')`.

3. **⚠️ `->tenantMiddleware([IdentifyEntryType::class], isPersistent: true)` — non-negotiable.** This middleware sets `URL::defaults(['type' => $type])`. Without it, `Resource::getUrl()` auto-injects only `tenant` and `record`, so **every Livewire update 500s** with *"Missing required parameter: type"* the moment the table renders a record link. The decisive test, same code, only the flag toggled:

   ```
   isPersistent: true   → HTTP 200, $type='article', record links work
   isPersistent: false  → HTTP 500 "Missing required parameter"
   ```

   It works because Livewire stores the original path in its snapshot memo and re-matches the real route on update requests.

4. **⚠️ `protected static bool $shouldRegisterNavigation = false;` on the Resource — and navigation supplied explicitly via `Panel::navigation(Closure)`. This is a correctness requirement, not a performance one.** Filament auto-registers one navigation item per Resource and calls `getUrl()` on it while rendering the sidebar. With `{type}` in the URI and no `{type}` in the *current* request, that throws `UrlGenerationException` and **500s every page that is not already under `/c/{type}` — the dashboard included.** Measured:

   ```
   GET /admin/{site}  →  500  UrlGenerationException
   Missing required parameter for [Route: filament.admin.resources.c.index]
   [URI: admin/{tenant}/c/{type}] [Missing parameter: type]
   ```

   The replacement closure runs at render time, *after* tenant identification, and emits one item per entry type with `{type}` supplied explicitly. **It fires exactly 5× per request** (layout, sidebar ×2, topbar ×2) and does not memoize — measured, not estimated. **Memoize it, or you do 5 identical DB queries per page.** Cache per site.

5. **⚠️ `original_request()` is namespaced — import it.** It lives in `Filament\Support`, not the global namespace, so a bare call fatals with *"Call to undefined function"*. Add `use function Filament\Support\original_request;` to every file that reads it.

   The failure mode is the dangerous kind: on the initial `GET` the route parameter is present, so `??` short-circuits and the function is never evaluated. The page renders perfectly. The fatal fires **only on the first Livewire update**, which is the first time anyone clicks anything.

6. **Override `getGlobalSearchResultUrl()`** to pass `['type' => $record->type_handle]`.

7. Use `route:cache`. **Skip `filament:cache-components`** — it caches nothing useful here.

   **⚠️ A bare `php artisan optimize` does not skip it.** Filament registers `filament:optimize` as an optimize task under the key `filament`, and that command runs `filament:cache-components`. `optimize` also exits 0 when one of its tasks fails, and `filament:optimize` always reports success. So `deploy/release.sh` runs `config:cache`, `event:cache`, `route:cache`, `view:cache` and `icons:cache` one at a time, and refuses to release when a provider registers an optimize task it does not know.

### Rejected along the way

**Nested / parent resources** won't work. `ParentResourceRegistration` hard-requires a real parent Eloquent model and relationship, and Filament disables global search under nested resources entirely.

---

## 3. Data model

### Orgs, site groups and sites

Three structural levels (ADR-021). "Tenant" is **banned from Kitsune's own code** — Filament calls its route segment a tenant; Kitsune means a **Site**. Use `Org` and `Site` explicitly, and the word "tenant" only at the Filament API boundary.

```
orgs                           -- the customer; billing and user boundary
  id, name, slug, settings json
  timestamps, soft deletes

org_user                       -- membership; the reason User cannot use org_id
  org_id, user_id
  PRIMARY (org_id, user_id)
  INDEX (user_id, org_id)      -- the scope asks "is this user in that org?"

site_groups                    -- the brand; settings inheritance
  id, org_id, handle, name, settings json

sites                          -- anything with its own base URL
  id, org_id, site_group_id, handle, name
  slug            string       -- GLOBALLY unique; the admin route key,
                               -- because /admin/{site} has no org segment
  locale          string       -- this site's language; entries have no locale column
  url_strategy    enum         -- path | subdomain | domain
  base_url        string       -- 'https://publisher.example', 'https://example.com/fr'
  theme           string
  is_primary      bool
  settings        json
  UNIQUE (org_id, handle)

credentials                    -- ADR-040: write-only, per org; one row per (org, slot, mode)
  id, org_id
  slot            string       -- a module's declared name: 'commerce.stripe-secret-key'
  mode            string       -- 'test' | 'live' | 'none' — NOT NULL, so the unique index constrains
  ciphertext      text NULL    -- AES-256-GCM under a key derived from APP_KEY; NULL once removed
  key_id          string NULL  -- which derived key sealed it, so a page can tell without decrypting
  changed_at      timestamp
  UNIQUE (org_id, slot, mode)

org_credential_modes           -- ADR-040: which of an org's credentials are in force; absent = test
  id, org_id UNIQUE, mode, changed_at

entitlements                     -- ADR-040: may this reader reach this? one row per (site, reader, entitlement, source)
  id, org_id, site_id NOT NULL
  reader_id       string(255)    -- the declared reader guard's key; no FK; varbinary on MySQL/MariaDB
  entitlement     string(100)    -- 'course.advanced-php'; shape checked, existence never
  source          string(100)    -- why: 'commerce.order:4821', 'core.comp'; varbinary on MySQL/MariaDB
  expires_at      datetime NULL  -- UTC; NULL = no end; this source counts while now < expires_at
  revoked_at      datetime NULL  -- UTC; a revoked source stays revoked until an owner comps
  changed_at      datetime       -- UTC
  UNIQUE (site_id, reader_id, entitlement, source)

readers                          -- ADR-037, as built: the HOST's table (the skeleton's), beside org_user; one org each
  id                             -- never re-issued, so an erased reader's sessions and rows name nobody new
  org_id                         -- FK, cascade; #[OrgScoped] with EnforcesScope, never through a pivot
  email           string(255)    -- lower-case ASCII (the HTML type=email grammar), so every engine compares alike
  password NULL, email_verified_at NULL, remember_token NULL, timestamps
  UNIQUE (org_id, email)         -- one address in two orgs is two readers

reader_tokens                    -- ADR-037, part two: core's mailed links, one live per subject; used by deleting the row
  org_id, site_id                -- FKs, cascade; #[OrgScoped] with EnforcesScope; the link works on site_id alone
  purpose         string(8)      -- register | recover
  subject         string(255)    -- the normalised address (register) or the reader's key (recover); varbinary on MySQL/MariaDB
  token_hash      char(64)       -- SHA-256 of a 256-bit secret that is in the mail and nowhere else
  expires_at      datetime       -- UTC, sixty minutes after the mint
  UNIQUE (org_id, purpose, subject), UNIQUE (org_id, token_hash), INDEX (org_id, expires_at)
```

**`orgs` carries no mode, by design** (ADR-040, the credential store as built): `Org` is unscoped and a save of it is
unaudited, and the mode decides whether real money moves. Nothing derived from a credential's value is stored — no
hash, length, prefix or last four — and a per-org export lists slot, mode, state and `changed_at`, never ciphertext or
key id. Neither table is an entry type, and v1.1's generated REST API never exposes them. An owner sets, replaces and
removes credentials on one page, `/admin/{site}/credentials`, whose value travels in a plain POST outside Livewire and
is never shown back (ADR-040, the admin half).

**A reader holds an entitlement while any of its sources is live** (ADR-040, entitlements as built), and a revoke stamps
one source, so a refund removes only what its order gave. The reader is whoever the host's declared reader guard
(`kitsune.readers.guard`, ADR-037) signs in — never a panel user — and with nothing declared every check answers no.
Rows are deleted only by the org's hard delete, a site's delete once nothing live remains on it, and a reader's erasure
(`kitsune:entitlements forget`). A row is personal data outside `pii_class`, the source included, and `kitsune:entitlements
export` hands a reader's back. It is never an entry type, and v1.1's generated REST API never exposes it. An owner sees
a site's rows, gives a comp and revokes one source on one page, `/admin/{site}/entitlements`, which lists nothing while
no usable reader guard is declared and puts no reader's identifier in an address or the session (ADR-040, the page).
Where the operator shows them — `kitsune:readers addresses`, per organisation, `hidden` by default — each row names its
reader's address in a column beside the identifier, read once for the page and kept nowhere; the page holds at 25 rows
(ADR-037 decisions 1–3).

**A reader's identity is the host's and their front door is core's** (ADR-037, as built). The skeleton ships the
`readers` table, `App\Models\Reader` and the `readers` guard; core reads and writes the row through `ReaderAccount`'s
five methods, and otherwise only finds it by its key within the org — the guard's `canonical()`, an export, and the
entitlements page's names — and serves the sign-in pages at `{prefix}/account` under each site's prefix, placed by
`ReaderRoutes::register()` in the host's `routes/web.php`. A site serves them while its `reader_accounts` setting is
`sign-in` or `open` (`off` by default). Sign-up (`open` only) and recovery mail a link from `reader_tokens`; it works
once, for an hour, on the site that mailed it, and outside `local` and `testing` both pages answer 503 until mail can
reach a reader. No reader account event is audited, and nothing logs an address. A private file kept to one site can be
offered to readers who hold one entitlement there (`media_files.reader_entitlement`, *Offer to readers*); a holder signs
in and downloads it from `{prefix}/account/downloads/{id}`, and everyone else gets one 404 after the same work, whatever
the reason (ADR-041 decisions 1–4).

**Site carries locale.** `publisher.example` (en) and `publisher-fr.example` (fr) are two sites in one group. One mechanism covers all three URL strategies — a path prefix is just a `base_url` of `https://example.com/fr`.

**Settings resolve org → site group → site** (ADR-022) — sparse overrides, shallow-merged on top-level keys. A level stores a key only if it overrides it; absent means inherit. Every resolved value shows its origin in the admin.

```
entry_type_availability          -- per-site entry types, same inheritance
  entry_type_id  FK
  scope_type     enum   org | site_group | site
  scope_id       int
  is_enabled     bool
  UNIQUE (entry_type_id, scope_type, scope_id)
```

Absent at every level = enabled. `IdentifyEntryType` middleware 404s on a type disabled for the current site, alongside its existing checks.

### Schema definitions

`org_id NULL` = a global system type available to every org. Non-null = org-owned. This is what resolves the boot-order problem cleanly: **the route table never depends on org or site state.**

⚠️ **An entry may only be typed by a global type or by its own org's — enforced since 2026-09-21, and independent before that.** Every scope guard asks about a row's own scope keys; none asked whether `entries.entry_type_id` named a type belonging to `entries.org_id`, so an entry could be created in one org's site carrying another org's type and pass. The skeleton seeder did it to itself, which is why nothing caught it: the row is a dead letter rather than a leak — `IdentifyEntryType` 404s it and `EntryType::visibleFor()` hides the type from the other org — so it broke no test while its values landed under another org's field definitions in a shared storage row. `Entry::guardEntryTypeOwnership()` refuses it on create and on retype (ADR-009).

**Amended 2026-10-23 — system identity is not a deletion lock (ADR-038, issue #256).** The earlier row below
called `is_system` "undeletable". That claim is withdrawn: the flag describes a system type and supplies an
admin badge; it grants no authority and adds no deletion refusal. In the schema admin, only an owner may
delete their current org's types, and global or other-org types cannot join a delete selection. Programmatic
deletion of an unused type remains supported, including a module uninstalling its global type. Model,
quiet/eventless and builder deletes (including force deletes, projections and scope suspension) refuse any
live or trashed entries or surviving revisions that reference the type. A mixed admin selection is atomic.
Permanent org teardown deliberately cascades its owned types and history; soft deletion does not. Direct SQL
is outside these PHP guards; guarded builders refuse `truncate()`.

```
entry_types
  id
  org_id             FK nullable          -- NULL = global
  handle             string               -- machine name, "product"
  name, plural_name, icon, description
  is_system          bool                 -- descriptive system badge; not a deletion lock (ADR-038)
  is_media           bool                 -- media type: set at creation — by the admin's toggle or a blueprint's isMedia (ADR-039) — locked; MediaLibrary::store() refuses any other type (ADR-042)
  ordering
  settings           json                 -- revisions on/off, sluggable, publishable; a media type's `accepts`, the formats it takes (ADR-042 decision 33)
  timestamps
  UNIQUE (org_id, handle)

field_storage                             -- Drupal's FieldStorageConfig
  id
  org_id             FK nullable
  handle             string               -- "body", "price"
  type               string               -- text|number|relation|media|...
  cardinality        int                  -- -1 = unlimited
  is_indexed         bool                 -- drives generated-column creation
  is_locked          bool                 -- true once any data exists
  settings           json
  timestamps
  UNIQUE (org_id, handle)

fields                                    -- Drupal's FieldConfig: per-type presentation
  id
  entry_type_id      FK
  field_storage_id   FK
  label, help_text
  is_required        bool
  default_value      json
  ordering, group    nullable
  settings           json                 -- widget-level config
  UNIQUE (entry_type_id, field_storage_id)
```

The storage/config split is stolen deliberately from Drupal: storage is defined once and reusable across entity types, presentation is per-type, and **`is_locked` flips true the moment data exists.** That guard ships in v1, not later.

⚠️ **Deleting a `field_storage` row is refused while any `fields` row OR any relation pivot points at it — enforced since 2026-09-21.** `fields.field_storage_id` is `ON DELETE CASCADE`, so the delete took those rows away **in the database**, where `Field::guardCascade()` never runs: a foreign-key cascade dispatches nothing. Measured before the fix — one field row before, zero after, no refusal. What it costs is strategy-dependent: `redactField()` resolves storage by handle within the org, not through `fields`, so **inline** values stay erasable; **relational** values do not, because `entry_relations.field_storage_id` is `nullOnDelete()` and the pivots keep the data while losing every way of being matched to a field; **promoted** values do not either, since `promoted_by` can no longer be matched to a storage row (ADR-020). The refusal is on the **reference**, not on whether data is held. The order that completes is erase with `redactField()` — audited, and it reaches history — then the fields, then the storage; "remove the fields first" alone dead-ends for a field whose values appear in any revision, because `Field::guardCascade()` counts history on its own terms. A database-level cascade from `orgs` is untouched: it happens inside the database, without a builder.

### Content

```
entries
  id
  site_id            FK **nullable** indexed   -- NULL = shared across the org
  org_id             FK    indexed             -- denormalized; needed when site_id is NULL
  entry_type_id      FK    indexed
  type_handle        string indexed            -- denormalized for routing lookups
  translation_group  uuid  indexed             -- links siblings across sites in a group
  origin_id          FK nullable               -- null on the origin row
  status             enum draft|published|archived
  slug               nullable indexed          -- NULL for org-shared entries; they are not publicly addressable (enforced, ADR-042)
  title              nullable                  -- promoted out of JSON for lists and search
  values             json                      -- all field data
  author_id          FK
  published_at, timestamps, soft deletes
  INDEX  (site_id, entry_type_id, status)
  INDEX  (site_id, entry_type_id, updated_at)   -- the entry list's order (#82)
  INDEX  (site_id, updated_at)                  -- the dashboard's recent entries (#102)
  INDEX  (org_id, entry_type_id, updated_at)    -- a media list, which admits the org's shared rows (ADR-042; AGENTS.md §4 as amended)
  UNIQUE (site_id, entry_type_id, slug)
  UNIQUE (translation_group, site_id)

entry_revisions
  id, entry_id, values json, status, author_id, note, created_at
```

### Relations — a real table, not JSON

```
entry_relations
  id
  org_id                                  -- org-scoped: a relation may link a site entry
                                          -- to an org-shared media entry
  source_entry_id    FK
  field_storage_id   FK                   -- which field this relation belongs to
  target_entry_id    FK
  ordering
  INDEX (source_entry_id, field_storage_id)
  INDEX (target_entry_id)
```

**Why not JSON:** reverse lookups ("what references this asset?") and referential integrity. A JSON array of IDs cannot answer "what points at me" without a full scan, and cascade-on-delete becomes application code that will eventually be wrong.

### Indexing — the mechanism that avoids Drupal's join explosion

When a `field_storage` row is marked `is_indexed`, `SchemaManager` adds a **stored generated column** over the JSON plus a composite index that always leads with the scope key — `site_id`, since `entries` is `#[SiteScoped]`:

```sql
-- MySQL. `values` is reserved and must be quoted; see field-types.md §7
-- for the PostgreSQL and SQLite forms, all three verified against live engines.
ALTER TABLE `entries`
  ADD COLUMN `idx_price__decimal12_2` DECIMAL(12,2)
    GENERATED ALWAYS AS (
      CASE WHEN JSON_TYPE(JSON_EXTRACT(`values`, '$.price'))
                IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL')
           THEN CAST(`values`->>'$.price' AS DECIMAL(12,2)) END
    ) STORED;
CREATE INDEX `idx_price__decimal12_2_site_idx` ON `entries` (`site_id`, `idx_price__decimal12_2`);
```

Two things in that statement are load-bearing, and both come from `entries` being **one table shared by every org** while `field_storage` is `UNIQUE (org_id, handle)` — so two orgs may each define `price` (ADR-028).

- **The column carries the field type, not the org.** Naming by handle alone let one org's type silently reinterpret another's data, and let either drop the other's column. Rows projecting identically share the column; dropping is reference-counted.
- **The `CASE` makes the expression total.** The projection reads that JSON key from every row in the table. Unguarded, another org's `"contact us"` stops the column being created at all on PostgreSQL and MySQL, and indexes as `0` on SQLite. A value of the wrong JSON type projects to `NULL`.

One table, one row per entry, real indexes on the fields that need them. This is the direct answer to Drupal core issue #3022864 — the 27-join, 697-second production query caused by table-per-field.

**Generated-column syntax and JSON path operators differ across all three engines** — and SQLite additionally cannot `ALTER TABLE ADD COLUMN` a STORED generated column at all, taking a VIRTUAL one instead (§1). Abstract this behind one driver interface from the first commit; do not let raw SQL leak into the field types.

### Kernel and modules

```
modules                                   -- global; code is code. ADR-038: no `settings` column — module
                                          -- settings belong in ADR-022's store, and module secrets in
                                          -- ADR-040's credential store. An ABSENT row means disabled
  id, handle, version, is_enabled, installed_at

org_modules                               -- per-org enablement. DEFERRED by ADR-038 until a consumer asks for
                                          -- it; per-install is the only switch in Phase 3, and a second
                                          -- inheritance model beside org -> site group -> site needs a reason
  org_id, module_handle, is_enabled, settings json

blueprints                                -- the manifest commits WITH the rows, so manifest set and applied_at
                                          -- null means "rows committed, finish not run", which the next run
                                          -- completes (ADR-039, amended 2026-10-02); a different version is
                                          -- merged, writing version, manifest and applied_at = null with its
                                          -- rows, so a merge stopped after them is finished the same way
                                          -- (ADR-039, the merge, as built); a reverse deletes the row, with
                                          -- the rows it records, in one transaction, and the next apply
                                          -- writes a new one (ADR-039, the reverse, as built)
  id, org_id, handle, version, applied_at, manifest json
```

---

## 4. Tenancy: the security model

Filament's tenancy scopes Resources automatically **and nothing else.** Its own source comment: *"Filament does not guarantee multi-tenant security; it is your responsibility to implement correctly."* Kitsune's kernel therefore enforces this rather than trusting plugin authors.

### Invariants — every one is a build-failing test

1. **Every model declares its scope. Fail closed** — undeclared means exception in dev, refuse-to-serve in prod.

   ```php
   #[SiteScoped]   // entries and most content, entitlements — Filament's tenancy scopes these
   #[OrgScoped]    // billing, settings, shared media, credentials, readers (the host's) — KITSUNE scopes these
   #[OrgScopedThroughPivot]   // users: many orgs through org_user, so there is no org_id to compare
   #[Unscoped]     // genuinely global: modules, system entry types
   ```

   ⚠️ **Filament's tenancy segment is the Site (ADR-021), so its automatic scoping enforces *site* isolation and not *org* isolation** — org is a level Filament does not model. `#[OrgScoped]` models get **no framework scope at all** and must receive a Kitsune-authored global scope. A cross-org leak in `users` or shared media would be caught by nothing Filament does.
2. **`{type}` is user-controlled URL input and must be validated on every request.** Nothing stops someone hitting `/admin/{tenant}/c/anything`. `IdentifyEntryType` middleware **404s** on a type that doesn't exist, that belongs to another org, or that is disabled for the current site (ADR-022). This is a security boundary, not a convenience.
3. **Reserved type handles.** A type literally named `create` collides with `/{type}/create`. Maintain a reserved word list — at minimum `create`, `edit`, `delete`, plus every Filament page segment — and reject it at type-creation time.
4. **`scopedUnique()` / `scopedExists()` are the defaults** in Kitsune's form layer. Laravel's `unique` and `exists` do not use Eloquent and therefore ignore global scopes; the failure mode is site B being blocked from a slug site A holds — a cross-site, and potentially cross-org, information leak.
5. **No query before site identification touches org- or site-scoped data.** The route table is scope-independent by design (§2), so this is now structurally true rather than a rule to remember.
6. **Composite lookup indexes lead with the scope key by default.** A globally scarce name may use an exact unique index for a pre-context bootstrap under [ADR-021](decision-log.md#adr-021--sites-a-third-structural-level-and-filaments-tenant-is-the-site). A lookup that admits Org-shared rows without a Site may lead with `org_id` under [ADR-042, decision 2](decision-log.md#adr-042--the-media-admin-shared-by-default-uploaded-through-one-path-and-withdrawn-from-the-web-when-deleted). See the [contributor index rules](../CONTRIBUTING.md#composite-lookup-indexes-lead-with-their-scope-key) for query and migration requirements.
7. **Two deliberately hostile tests live in core** — cross-**site** isolation within one org, and cross-**org** isolation. The second is the one with no framework safety net. The most valuable tests in the codebase.
8. **A reader never reaches a panel, and a reader page never takes staff for a reader** (ADR-037, as built). A reader's guard is no panel's and their model no `FilamentUser`; a reader route answers 404 under a panel's path and calls `Auth::shouldUse()` on the reader guard, so `auth()->user()` there is the reader or nobody. Links and redirects on reader pages are paths built from the site, never from the `Host` header.

### Per-type authorization

One `Entry` model means one Eloquent policy for all types — neither routing design gives per-type authorization for free. `EntryPolicy` resolves permissions against `type_handle` and the RBAC layer, with permissions named `entry.{type_handle}.{view|create|update|delete|publish}`. Blueprints seed these ~~when they create a type~~ as the grants of the roles they declare, derived from the types the same apply creates — or, for a role a merge adds, an earlier version created (ADR-039, the merge, as built) — never the owner flag, never the wildcard, never on a role the blueprint did not create (ADR-039, amended 2026-10-02).

> **Shipped 2026-09-13 — [ADR-033](decision-log.md), [#81](https://github.com/adamgreenwell/kitsune/issues/81).** The paragraph above fixed the naming and settled nothing about where any of it lives; the ADR settles that.
>
> **Where the type comes from.** With a record in hand it is the **record's own** `type_handle`, never the request's — a record reached through a URL for another type is exactly the confusion an attacker would arrange. Without one (`viewAny`, `create`) it is the type `IdentifyEntryType` bound into the container. **No type at all means no**, because a policy that fell back to "allowed" when it could not tell which type it was asked about would be an open door on every path that never establishes one — console commands, queue jobs, and anything a module adds.
>
> **Two actions the vocabulary does not name.** `restore` and `forceDelete` resolve against `delete`: both operate on a deleted row, so the authority that removed it governs it. Mapping them to `update` would let an editor who may not delete an entry resurrect one, or erase it permanently.
>
> ⚠️ **A permission check is not a tenancy check, and the policy makes both.** Review found it asking only about the record's `type_handle`: `SiteScope` constrains the query that LOADS an entry and says nothing about the object afterwards, and an instance update or delete writes by primary key without reapplying it. So a record loaded under one site and used after a context switch was authorised by the grants of the site the caller had moved to — and an owner was the worst case, because the bypass answers for the *current* org. The policy asks whether the current scope's own query would return the record (`site_id` matching, or `site_id IS NULL` inside the same org, which is ADR-021's org-shared case) before it resolves any permission at all. A test pins that answer to the query's, shape by shape, because a hand-written copy of a scope's clause that may drift is worse than none.
>
> ⚠️ **The owner bypass is NOT a `Gate::before` hook**, which is what ADR-033 said first and amends. A before-hook applies to every ability in the application, including policies the host wrote for its own models — so core would be deciding that an org owner may do anything in somebody else's code. It lives inside `Permissions::allows()`, where its blast radius is the permissions Kitsune defines.
>
> ⚠️ **Three enforcement points, and a hidden link is not one of them.** Navigation is filtered by `view`, because it is supplied explicitly and one resource serves every type — but a link that is absent while the URL still answers is the classic shape of this bug, and ADR-024 says this is the class the PHP suite structurally cannot see. `e2e/permissions.spec.js` asserts the **403 at the URL** as well as the absent link. The refusal is deliberately 403 and not 404: `IdentifyEntryType` 404s a type that does not exist, belongs to another org, or is disabled here, and conflating the two would hide a tenancy failure behind a permission message or the reverse.
>
> ⚠️ **`publish` is enforced rather than merely registered**, because AGENTS.md #14 forbids publishing a constraint that nothing consults — a permission a reader believes in and no code checks is worse than an absent one. `EntryResource` withholds the `published` option from the status control **and** refuses the value in validation, both from one method so they cannot drift. `archived` stays available: withholding the whole control would take a different action with it, and `archive` is not one of the five names above.
>
> ⚠️ **An entry that is ALREADY published keeps that option, whoever is editing it**, and the first version did not — review found the permission turning into a licence to unpublish. `publish` is permission to move an entry *into* the published state; withholding the option outright also withheld the entry's own current value, so a copy-editor could not fix a typo on a published article without demoting or archiving it first. The distinction is the transition rather than the value, and the **stored** status is what decides — so the concession cannot be used to reach the state.
>
> ⚠️ **A relation manager is its own route, so the schema gate has to be asked there too.** `FieldsRelationManager::canViewForRecord()` authorized on org ownership alone, so a non-owner correctly refused the entry-type edit page could still submit that Livewire component and create, edit or delete **fields** — rewriting the schema through the back of the page they had just been refused. Its own docblock already said why in its own words; the predicate was simply not asked. One `mayEditSchema()`, asked twice, rather than two predicates that agree until somebody edits one.
>
> ⚠️ **Schema editing is owner-only in v1.0, and RBAC existing is what made that a requirement.** Before permissions, every member of an org could do everything the tenancy scopes allowed, so an unguarded entry-type builder was consistent; afterwards a copy-editor could still create, rewrite and delete the org's schema while being refused `/c/product`. A permission system that governs the content and not the shape of the content governs the smaller half. There is no `schema.manage` to ask for — the vocabulary above is five actions on **entries** and nothing else, and inventing a subject widens the extension surface that Standing Principle #2 keeps shut until v1.2. **So an org cannot delegate schema editing without making somebody an owner**, which is a real limitation rather than an oversight.
>
> ⚠️ **A policy is not a query scope, and every place that LISTS entries needs the grant applied separately.** `EntryPolicy::view()` is asked about a record somebody already holds; Eloquent never consults it while *building* a query — so the relation picker, the related-records table and the attach dialog each named titles of types the same user is refused at the URL. `Permissions::constrainToViewable()` is that predicate, defined once and applied to all three, because a constraint written three times is two places for it to be forgotten. It hides relations that exist, deliberately: a title is the whole of what those views show, so failing closed is the direction.
>
> ⚠️ **Filament asks `deleteAny`, `forceDeleteAny` and `restoreAny` for bulk actions**, not the singular abilities, and a policy method that does not exist is a denial — including for an owner, because the bypass deliberately lives inside these methods rather than in `Gate::before`. All three are defined, and since ADR-042 decision 31 all three are reached — the entry lists' trash asks `restoreAny` and `forceDeleteAny` — where, with a method missing, the failure reads as a broken button rather than as a missing method.

---

## 5. The kernel

A module is a Composer package with a manifest. ~~Kernel responsibilities, and nothing more~~ Kernel
responsibilities *(amended 2026-10-06 by ADR-040: the credential store joins them, because its second consumer was
already on the roadmap; and entitlements, the kernel guard ADR-040 decided, as built in Phase 5a)*:

```
Module registry     discovery and registration from checked, enabled receipts
Lifecycle           install / upgrade / uninstall, with migrations and rollback
Hooks               Laravel events, documented naming convention
Settings            scoped config store, resolved org → site group → site (ADR-022)
Credentials         write-only per-org secrets, and test/live mode (ADR-040)
Entitlements        the fail-closed guard "may this reader reach this?", per site (ADR-040)
RBAC                roles, permissions, per-org assignment
Audit               who changed what, when, in which org and site
Blueprints          a kernel primitive, not a module (ADR-039)
Schema engine       built into core; no module receipt or enable/disable switch (ADR-001, amended)
```

The schema engine remains in `kitsune/core`: fields, schema changes and the shared content models are available
without installing a module. It has no `extra.kitsune` manifest, separate provider or receipt. The module lifecycle
does not install, disable or uninstall it. `kitsune/person` is a module that uses this engine, rather than the
engine's package. [ADR-001 and ADR-038](decision-log.md#amendment--the-schema-engine-stays-in-core-2026-10-23-257)
record the decision and preserve the earlier first-party-module proposal; [the assessment](schema-engine-boundary.md)
separates measured current behavior from the work an optional engine would require. This changes documentation,
not existing migration ownership, stored data or the resource floor.

⚠️ **"A kernel primitive, not a module" is narrowed by ADR-039, and until then it was asserted here and in the
roadmap and argued nowhere.** The only definition the log carries is ADR-009's, about tenancy: in core, enforced
by the kernel rather than by extension authors' discipline. Applied to blueprints that means the *mechanism* —
the format, the apply flow, the receipt and the refusal — is core code nothing can replace, while a blueprint's
*payload* may ship inside `kitsune/core`, inside a module, or be handed to the apply command by an operator.
Read as "a blueprint may never arrive inside a package", the line would contradict Standing Principle #5's own
answer that Composer and Packagist do that job. ~~One payload ships inside `kitsune/core` today: Blog
(`Kitsune\Core\Blueprints\FirstParty\BlogBlueprint`), registered by core's own provider.~~ Three ship inside
`kitsune/core`: Blog, the Marketing Site and the DAM (`Kitsune\Core\Blueprints\FirstParty\BlogBlueprint`,
`MarketingSiteBlueprint` and `DamBlueprint`), registered by core's own provider.

See [Choosing a plugin integration](plugin-integrations.md) for the routing, authorization,
scope, and UI responsibilities of each extension path.

### Module manifest

Composer resolves package dependencies. Kitsune adds no module dependency resolver or provider load-order
contract ([ADR-038](decision-log.md#adr-038--a-module-is-a-composer-package-core-keeps-a-receipt-for-and-the-kernel-is-a-record-and-a-refusal)).
An installed package is not automatically an enabled module: ordinary runtime registration requires an enabled
receipt, a version matching Composer and an accepted manifest. The existing lifecycle owns enable and disable.

⚠️ **Amended 2026-09-20 by [ADR-038](decision-log.md).** The manifest is an `extra.kitsune` block in the module's own
`composer.json`, not a `kitsune.yaml` — a YAML parser on the boot path is a floor cost (ADR-027) and a second source of
truth beside the file discovery must read anyway. The mandatory key is `scoping:`, not `tenancy:` (AGENTS.md §1). Four
keys in the original sketch are **not implemented** because Composer already carries them — `handle`, `name`, `version`
and `requires` — and `provides` is a content-provisioning DSL that Phase 5's blueprints must own rather than something
to freeze three releases early. What ships:

```json
{
  "name": "kitsune/person",
  "extra": {
    "kitsune": {
      "provider": "Kitsune\\Person\\PersonServiceProvider",
      "scoping": ["unscoped:global"]
    }
  }
}
```

`scoping` is mandatory. A module that doesn't declare it does not load — and neither does one whose own models
contradict the declaration, in either direction, because an attribute without `EnforcesScope` is a comment with syntax
(AGENTS.md §2). This is the one line that turns "every author must remember" into "the kernel won't let you forget."

The sketch this replaced read `tenancy: aware  # aware | agnostic`, with `handle`, `name`, `version`, `requires` and
`provides` beside it.

---

## 6. Migration adapters — source-agnostic

The v1.3 importer translates each source into one canonical representation. An adapter reads and interprets the source. Core owns destination mapping, preview, approval and writes. WordPress and structured CSV or JSON are the first sources.

### Proposed reader contract

Open one source snapshot for discovery and data reads. The following interface names describe the proposal in [ADR-007](decision-log.md#adr-007--migration-a-source-agnostic-adapter-framework). The supported PHP types and wire format are pending qualification under [#242](https://github.com/adamgreenwell/kitsune/issues/242) and the [extension surface review](https://github.com/adamgreenwell/kitsune/issues/235).

```php
interface MigrationAdapter
{
    public function open(SourceConfiguration $source): MigrationSnapshot;
}
```

The snapshot exposes the adapter identifier and version, input format version, source fingerprint, section coverage and
source findings. It yields typed source data using one consistent view, and Core closes it on success or failure.
Local file readers bind the bytes they consume. An offline database reader uses an isolated copy and holds one
read-only consistent snapshot across discovery and data reads, including when the copy permits concurrent writes.
Iterate in deterministic order within each section. Core counts the records it receives. Adapter or upstream
counts are diagnostic. A truncated or inconsistent read is incomplete.
Supply content records as an ordered list with consecutive zero-based keys.
Report row findings by their one-based position in that list.

The operator selects the source and destination. Core admits the destination and authorizes the operation before
loading source credentials or opening the snapshot. The adapter receives its own source configuration and reads data through the
snapshot. Destination models, credentials and write services belong to Core. Installed adapters execute as trusted
extension code. The host controls which adapters may be installed and supplies least-privilege source access.
Direct SQL adapters use SELECT-only credentials for the selected source tables.

The internal draft command can exercise a local-file reader supplied by an installed host provider. Register its
factory with `MigrationAdapterRegistry` and select its handle with `--format`. Core resolves the factory and
passes a `LocalSourceFile` after admitting the destination Site. The snapshot identifies the selected handle
and its version, such as `catalogue-export:v1`. Content and media rows supply source types.
For each local file, pass a `SourceMediaAsset` to `DraftSourceProjection` with its source type, string
source ID, relative path, original filename, byte count and lowercase SHA-256 digest. Core validates
the descriptor when building the projection. A registered reader cannot choose a destination entry type ID.
The command maps source
types through the operator's `--type` choices before reporting destination actions, and verifies media against the
operator's `--media-root`. Set `mediaIncluded` for a reviewed inventory, including a reviewed empty inventory.
If media review is incomplete, omit the descriptors and report the limitation as a blocker when the import requires them.
The operator can confirm the snapshot's exact source URL with
`--confirm-source-url`. Unconfirmed URL observations can be reviewed, while redirect planning requires a confirmed
source URL. The host registers the reader in PHP. Registration and projection types remain internal during qualification.

Supply both `blockers` and `notices` as lists in the projection's diagnostics, using empty lists when
there are no findings. Each finding is a PHP array. Include a UTF-8 string when supplying
a `source_id` in either list. The optional `row_blockers` map uses one-based record positions
as keys. Each value is a list of arrays containing only `code` followed by an optional `field`.
The map identifies the row. A misspelled group, a second position or a separate source ID
inside a row finding stops preview before a report is issued.

#### Run the registered reader example

The [catalogue reader](../tests/Core/Fixtures/CatalogueFixtureReader.php) and its
[command test](../tests/Core/Imports/ImportJournalTest.php) exercise this internal proposal.
Run the test from a development checkout with Composer dependencies installed.

```sh
vendor/bin/pest tests/Core/Imports/ImportJournalTest.php --filter 'previews and replays a host-registered'
```

The fixture reads one local JSON card of at most 64 KiB. It maps the string ID `0042` to
an item with one illustration. The card carries the image ID, byte count and SHA-256.
Core verifies `photo.png` under the operator's media root and maps the two source types
through `--type=item=catalogue --type=image=catalogue_asset`. A registered reader
supplies its own inventory. Omit `--media-manifest`.

For a reader in an installed provider, choose a unique handle of up to 64 characters.
Start with a lowercase ASCII letter, then use lowercase letters, digits, dots or hyphens.
The [registry](../packages/core/src/Imports/MigrationAdapterRegistry.php) reserves built-in handles.
Return that exact handle followed by `:v` and a positive decimal version without leading
zeros. The fixture registers `fixture-reader` and returns `fixture-reader:v1`.

The reader hashes the same bytes it decodes. Core records the supplied fingerprint.
A materialized projection can serve as its own snapshot once the reader has released
its resources. For a streaming source, release partial resources if `open()` fails.
After a successful open, Core calls `read()` once and `close()` even when reading fails.
The command withholds exception details. Use diagnostics for findings the operator
should see in a saved report.

An unknown property stops the read before a report exists. An incomplete
card produces a blocking report even with `--complete`. A complete card permits
[approval and replay](import-drafts-rehearsal.md) after the card is removed.
Replay reuses the draft, private file and relation. The schema and former address remain observations.

The fixture also switches between two valid 68-byte PNGs. Each passes preview
with its own digest. The card fingerprint covers the JSON bytes. The media
descriptor binds the separate file by size and SHA-256. Core checks the file
at preview and verifies the copy it uses for initial staging. After staging,
retry and apply use the approved private copy. The final relation points to
the original image even when the source path contains the other PNG.
See [recovery after a source file changes](import-drafts-rehearsal.md#when-a-source-file-changes).

### Canonical source data

| Section | Data supplied by the snapshot | Destination validation in Core |
|---|---|---|
| Schema | Stable source type and field handles, proposed field kind, cardinality, options and locations of unsupported definitions. | Map to supported field types and review additions or changes against the current schema. |
| Content | Typed source identity, title and slug where available, field values and ordered references to typed source identities. Keep source status as metadata. | Map to enabled destination types and fields, check required values and relation targets, and prepare draft actions. |
| Media | Typed identity, local file reference, original filename, byte length and checksum. References from content use the same identity as the media descriptor. | Admit the reviewed file under the approved source root and verify its bytes before staging into scoped private storage. |
| Former addresses | Typed source identity and an observed former URL. | Resolve through committed mappings and check current publication and route ownership under a separate redirect approval. |

A typed identity pairs a source type with a stable string ID. Preserve IDs such as `0042` and keep equal ID
strings in different source types distinct. Hold ambiguous identities, including aliases introduced by a database
collation. Keep relation order. Preserve the difference between an absent field and an explicit empty value.
Core validates the empty value against the mapped field before it can clear anything.

Every section can be omitted, reviewed empty, or reviewed with records. A supplied but incomplete section carries
its coverage limit and a finding with the source location. Core decides what coverage the requested operation
requires. A required incomplete section blocks that operation. A metadata-only report can still record a reviewed
body or media limitation when its requested operation excludes that data.

For example, a structured export can omit schema, supply two content records, and supply an empty reviewed media
inventory. The first record can link to the second by `page` and `0042`. Core can preview both records against an
existing page type, while the same snapshot yields no schema proposal. The media inventory contributes coverage
even when it contains zero descriptors.

### Destination planning and writing

The v1.3 design separates three identities. These are logical records. The released schema and adapter API
still need implementation and qualification.

| Record | Identity and responsibility |
|---|---|
| Migration | Stable identity bound to one destination Org and Site and an explicit source identity. Carries encrypted source configuration scoped to that destination. A rerun keeps this identity. A different destination or source starts a different migration. |
| Execution | Belongs to one migration. Records the adapter and input version, the exact approved plan, progress and the operator report. Resuming uses the same execution. A changed plan requires a new approval and execution. |
| Mapping | Unique within a migration by source record type and stable source identifier. Holds the destination record identity and the destination state observed after the last successful write. Mappings survive executions. Cross-format reuse requires an explicit common source and an unambiguous transformation to the same typed identifiers. |

Derive the recorded Org from the destination Site at creation. Look up migrations, executions and mappings
through the current Org and Site before reading configuration, reports or destination records. Refuse any scope
mismatch, including a mapped target outside the destination. Keep decrypted source credentials within the adapter
invocation and out of plans, reports and logs.

Use a canonical record type and stable source identifier for each map key, including media. Keep source identity
fixed once mappings exist. Cross-format matching requires evidence that the source identifiers correspond.
An ambiguous match is a dry-run conflict.

Dry-run combines source findings with Core's validation and presents the actions, coverage and blockers before
any destination write. Approval binds the saved preview bytes to the destination, migration, adapter version,
coverage, input digests, explicit mapping and expected destination state. Equivalent exports may share mappings
and still require distinct approvals. A report version defines its deterministic encoding and validation rules.
An older accepted report is verified using the byte format it was approved with.

Apply checks the saved report and current destination preconditions through the same scoped writer. Verify any
needed source bytes against their approved digests before using them. An interrupted execution can resume from
its saved actions and verified local files. Changes to the plan or its required preconditions need a fresh preview.
Hold independently edited or missing mapped targets for review. Source absence leaves existing rows alone.
Content approval admits draft writes. The first adapter contract reports schema proposals and checks content
against the existing destination schema. An operator can use the separate Blueprint workflow to apply a reviewed
schema change. Redirect activation also requires its own approval. Replay
retains completed destination identities and reports completed, skipped, failed and unresolved actions.

Allow only one execution to apply for a migration at a time. Commit the destination record, its mapping and
the successful action receipt in the same database transaction. Resolve relationships against existing or newly committed mappings and report unresolved targets. When remote
media cannot share that transaction, persist a scoped staging reservation before the upload. After interruption
or an unknown outcome, verify the bytes at the reserved key before adopting the object. Different bytes are a
conflict and must remain untouched. Keep uncertain outcomes distinct from completed mappings.

The [bounded draft journal](import-drafts-rehearsal.md) currently creates a
destination-specific version 2 report with explicit content and optional media
coverage. Accepted version 1 reports retain their original encoding and approval
digest. Explicit media coverage belongs to version 2. The separate former-address report has its own approval and route
ownership checks. The proposed source snapshot comes before these Core-built
reports and supplies the evidence for the destination operation the operator selects.

An adapter that supplies schema proposals or former-address observations produces a version 3 draft report. Each
provided section records its observed rows and either reviewed coverage or an incomplete finding. A reviewed empty
section contributes coverage. An incomplete section retains its finding and contributes no coverage. The draft
approval binds these sections along with the content actions. Applying it writes drafts and approved media.
Schema changes go through the Blueprint workflow, and redirect activation uses its own report and approval.
The schema comparison records the available destination type from the operator's map, plus differences in field
kind, cardinality, requiredness, and missing option values. It also reports unmapped types and unknown field kinds.
These findings describe the proposals. The content actions still use the destination schema and its validation rules.

The bounded WordPress readers snapshot the WXR file or selected InnoDB rows.
The reviewed field schema, local attachment inventory and former-address report
carry separate input evidence or approvals. Qualification still needs to prove
one consistent source view across schema, content, media, and former addresses.

### Evidence required to publish

- Use the [bounded draft workflow](import-drafts-rehearsal.md) to check typed IDs, ordered relations, review and
  replay. Use equivalent CSV and JSON with distinct approval digests and compare the results on both approved runs.
- Compare a reviewed WordPress export with an authorized offline database snapshot. Record which schema, body,
  taxonomy, media and address data each input actually covers. Verify that an omitted section differs from an
  explicitly empty section and that changes during source discovery cannot produce a false complete preview.
  Record source-specific ordering differences, including taxonomy order, and preserve the order in each reviewed input.
- Try the same reviewed report at a sibling Site and in a separate Org. Check refusal before source access or
  destination writes. Exercise changed target records, interruption, replay and unresolved media custody.
  Use a test adapter to verify source access begins only after admission and its snapshot closes on success and failure.
- Measure a representative snapshot and preview on the default SQLite, 1 vCPU and 1 GiB installation. Include
  per-item parsing, complete row and report materialization, and temporary-file use. Use bounded batches
  or local spooling where the measurements require them. Check the writer on SQLite, PostgreSQL, and the
  MySQL driver against both MySQL and MariaDB.

The merged draft readers and journal are the starting evidence. A reviewed real source, canonical schema proposals
and former-address observations, and qualification of the published adapter types remain tracked under
[#242](https://github.com/adamgreenwell/kitsune/issues/242).

---

## 7. Open items requiring a code spike

Honest list. None of these blocks starting; all of them should be settled before Phase 4 hardens.

| Item | Risk | Why |
|---|---|---|
| Storage benchmark at 10k / 100k / 1M entries | **Measured** | The [report](schema-scale-benchmark.md) and [portable runner](schema-scale-reproduction.md) cover the tested database and application profiles. InnoDB deep-page reads and realistic production concurrency remain open. |
| Blueprint rollback semantics | **Settled** | ADR-039: removal is refused while any entry or revision holds data. There is no rollback — `is_locked` never clears, so the reachable states are applied, and gone with the data destroyed. Built: `kitsune:blueprint reverse`. |
| Revision storage growth | Medium | Full-JSON snapshots per revision get expensive; consider diffs |
| Relation targets under translation | Medium | ADR-017 selects group targets with explicit row pins for translated relations. Existing `entry_relations.target_entry_id` values stay pinned. Implement group storage and resolver coverage before exposing them in the public schema. |

---

## 8. What this architecture buys

- **Flat routing cost.** 7 admin routes whether an org has 3 entity types or 300
- **`route:cache` is safe**, with no silent scoping failures
- **The boot-order collision is structurally gone** — the route table never depends on org or site state
- **One table, real indexes**, avoiding Drupal's documented join explosion
- **Tenancy enforced by the kernel**, not by plugin-author discipline
- **Migration is a framework**, so a new source is an adapter rather than a rewrite
- **Full Filament Resource features retained** — policies, relation managers, global search, breadcrumbs
