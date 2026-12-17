# Contributing to Kitsune

Thanks for looking. Read the short version first, because it will save you time:

> **Kitsune is pre-alpha: 0.x development packages exist, and v1.0 is not released.** They carry no stable compatibility or security-support promise. There *is* code — a working admin, a runtime schema engine and a tenancy kernel — and [`docs/roadmap.md`](docs/roadmap.md) tracks what exists item by item. What is not open is feature pull requests, and the extension API is deliberately unstable until v1.2. If you build a plugin against anything you find here before then, it will break, and that is a promise rather than a risk. The [versioning and upgrade policy](docs/versioning-and-upgrades.md) separates package promises, host-owned code and retained-data upgrade admission.

What *is* wanted right now is further down under [What's useful today](#whats-useful-today).

---

## Start with the decision log

[`docs/decision-log.md`](docs/decision-log.md) is the most important document in this repository. It records every architectural decision, every alternative that was considered, and the specific reason each one lost.

Read it before opening an issue or a PR. Most "why don't you just…" questions are already answered there, usually with the evidence that settled them.

Two entries are reversals — decisions that were made, then disproven, and are still recorded as failures rather than quietly edited out:

- **ADR-003** — Inertia + React was chosen, then reversed to Blade + Livewire on plugin-ecosystem evidence
- **ADR-012** — `ResourceConfiguration` was chosen, then disproven by an instrumented spike

That is the standard the log is held to. It is an engineering record, not a highlight reel.

### Changing an architectural decision

**Amend the ADR. Don't route around it in a pull request.**

If you think a settled decision is wrong, open an issue titled `ADR-0XX: <what should change>` and make the case. Bring evidence — measurements, prior art, a failing case. If it holds up, the ADR gets amended with the new reasoning and the old reasoning stays visible.

A PR that quietly contradicts a decision without amending its ADR will be closed regardless of how good the code is. The log only stays useful if it stays true.

---

## What's useful today

Concretely, in rough order of value:

1. **Prior-art knowledge.** Have you shipped a runtime schema engine, a multi-tenant CMS, or a plugin ecosystem? Have you watched one fail? The Standing Principles in the decision log came from studying Drupal, October, Winter, Statamic, Directus, Strapi, Payload, Backdrop and ClassicPress. If you know where a body is buried, please say so.
2. **Holes in the reasoning.** The decision log makes falsifiable claims. Falsify one.
3. **The open questions.** Listed at the bottom of the decision log, and kept honest — an answered question is removed from that list rather than left on it, which is why the relation-manager unknown this line used to name is no longer there.
4. **Documentation fixes.** Typos, broken links, unclear passages.

### A note on the wiki

The [GitHub wiki](https://github.com/adamgreenwell/kitsune/wiki) holds two kinds of page and they never overlap.

**Generated pages** — the ADR index and roadmap status — are built from `docs/` by `php bin/wiki-sync.php` and carry a do-not-edit banner. Edit the source document and regenerate; a fix applied to the wiki is overwritten on the next sync.

**Hand-written pages** cover ground `docs/` does not: orientation, FAQs, how-tos. Those are edited in the wiki directly.

`docs/` is the source of truth either way. It is versioned with the code and gated by the amendment rule above; nothing gates a wiki page. **If a wiki page contradicts `docs/`, the document wins.**

The [versioned reading artifact](docs/documentation-site.md) is generated from that same source by
`php bin/docs-build.php`. Edit Markdown, not generated HTML. Its immutable snapshots, local search and source
copies are development documentation, with publication and release/support commitments kept separate.

**Issues and discussions are open. Feature PRs are not.**

---

## Language

**Open an issue in whatever language you're comfortable writing in.** "Open source" meaning "open to everyone who reads English" isn't the goal here.

One honest caveat, so nobody is caught out: the maintainer reads English natively and gets by in German and Italian. Anything else goes through machine translation. In practice that means:

- Replies may be slower
- Nuance, idiom, humour and tone will sometimes be lost, in both directions
- **If a reply reads as blunt, dismissive or confusing, it is far more likely the translation than the intent.** Please say so and we'll try again
- For **security reports and anything touching the CLA or licensing**, English is safer if you can manage it — a mistranslation there has consequences that a misunderstood feature request doesn't. If you can't, still report it; we'll work it out carefully

None of this is a reason to write in English if you'd rather not. It's just so you know what you're getting.

---

## The Contributor License Agreement

Kitsune requires a signed CLA before any pull request is merged. Here is the honest reason, because a project that asks you to sign something owes you a straight explanation:

**Kitsune may be dual-licensed in the future.** The core is [MPL-2.0](LICENSE) and will stay open source — that is not in question. But some organizations cannot accept copyleft of any kind, and selling them a separate commercial license is a legitimate way to fund maintenance. Doing that requires holding or being licensed all rights in the codebase.

**In practical terms: signing the CLA means your contribution could end up in a commercially licensed version of Kitsune that someone pays for.** You keep the copyright to your work. You grant the project the rights it needs to relicense.

If that is not acceptable to you, that is a completely reasonable position, and you should not sign. Contribute via issues and discussion instead — that is genuinely valuable and requires nothing.

**Why this is settled now rather than later:** the first PR merged without a CLA permanently forecloses the option for that code, absent tracking every past contributor down for a signature. Some never answer. Some say no. It is one of very few decisions in this project that cannot be reversed, which is why it is being made before it can be made badly. MongoDB, Grafana and Elastic all did the same thing early.

**Why not a DCO instead:** a Developer Certificate of Origin certifies you have the right to submit the code. It does not grant relicensing rights, so it would quietly close the door the CLA exists to keep open.

**The text is written: [`CLA.md`](CLA.md)**, derived from the Apache Individual CLA v2.0 with a corporate section, and it carries its own "not yet in force" warning. This paragraph used to say the text *would* be published, which had been stale since the file landed.

What is genuinely still missing is counsel's review, and the signing bot ships **switched off** until that happens — `.github/workflows/cla.yml` is gated on a repository variable rather than commented out, so enabling it is a settings change. A bot collecting signatures against an unreviewed agreement produces a record that looks like consent and may not be.

---

## Licensing rules for code

Kitsune core is **plain MPL-2.0**. Two rules matter, and both are easy to get wrong.

### 1. Never add the Exhibit B notice

The `LICENSE` file contains both Exhibit A and Exhibit B because that is the standard MPL-2.0 text. **Exhibit B is an opt-out and Kitsune does not take it.**

Adding this to a source file would make Kitsune incompatible with GPL, LGPL and AGPL code:

```
This Source Code Form is "Incompatible With Secondary Licenses", as
defined by the Mozilla Public License, v. 2.0.
```

Don't. A PR containing it will be rejected.

### 2. Every source file gets the Exhibit A header

```php
<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */
```

### Why this matters to plugin authors

MPL's copyleft is **file-level**, which is the whole reason it was chosen:

- **Modify a Kitsune core file** → that file stays MPL and your changes must be published
- **Write a plugin in your own new files** → it's entirely yours. Sell it closed-source if you want

A plugin that *calls* Kitsune's APIs without copying Kitsune's code is not a "Modification" under MPL §1.10. So: **extend through hooks and interfaces, never by patching core.** Your file boundary is your license boundary.

---

## Rules that fail the build

These are not style preferences. They are correctness and security invariants, enforced in CI.

### Every model declares its scope

Kitsune has three structural levels — **Org** (the customer; the billing and user boundary), **SiteGroup** (the brand) and **Site** (anything with its own base URL) — but only **two of them scope data** (ADR-021). SiteGroup exists for settings inheritance, not for row ownership. So every model belongs to an org, to a site, or to neither.

Filament's tenancy scopes Resources automatically **and nothing else** — a model without a Resource gets no scoping at all, and Filament's own source says *"Filament does not guarantee multi-tenant security; it is your responsibility to implement correctly."*

So the kernel enforces it instead of trusting anyone to remember:

```php
#[SiteScoped]              // entries and most content — Filament's tenancy scopes these
#[OrgScoped]               // billing, settings, shared media, readers (the host's) — KITSUNE scopes these
#[OrgScopedThroughPivot]   // users: many orgs through a pivot, so there is no org_id to compare
#[Unscoped]                // genuinely global: modules, system entry types
```

**A model with none of the four throws in development and refuses to serve in production.** Fail closed, always. There is no fifth option and there is no opting out.

⚠️ **The attribute is a declaration, not an enforcement.** It does nothing unless the model also `use`s `EnforcesScope`. `User` carried `#[Unscoped]` and no trait for two phases — labelled correctly and completely unconstrained. If you add the attribute, add the trait.

⚠️ **Read this part twice.** Filament's tenancy segment is the **Site**, so its automatic global scope enforces *site* isolation only. **Org is a level Filament does not model at all**, which means an `#[OrgScoped]` model gets **no framework scope whatsoever** — it must receive a Kitsune-authored global scope. A cross-org leak in `users`, shared media or org settings would be caught by nothing Filament does. This is the invariant with no safety net under it.

**Do not write the word "tenant" in Kitsune's own code.** Filament calls its route segment a tenant; Kitsune means a Site. Say `Org` or `Site` explicitly, and reserve "tenant" for the Filament API boundary — `tenantMiddleware()`, `Filament::getTenant()`, the `{tenant}` route parameter.

### Validation uses the scoped variants

Laravel's `unique` and `exists` rules don't use Eloquent, so they ignore global scopes. Using them leaks information across scope boundaries — site B discovers a slug exists because site A holds it, and site A may belong to a different org.

Use `scopedUnique()` and `scopedExists()`. They're the defaults in Kitsune's form layer; you have to go out of your way to get this wrong, so don't.

### Composite lookup indexes lead with their scope key

Use `site_id` for `#[SiteScoped]` models, `org_id` for `#[OrgScoped]` models, and the pivot's `(foreign_key, org_id)` for `#[OrgScopedThroughPivot]`. A Site belongs to exactly one Org, so a Site-leading index also serves that Org boundary.

- A **globally scarce name** can have a global unique index when a documented bootstrap query claims or resolves it before scope exists through `withoutScopeBecause()`. Explain both conditions beside the index in the migration. The Site address index enforces exact uniqueness on `(canonical_host, path_prefix)`. `Site::refuseOverlappingClaim()` guards overlapping claims. [ADR-021](docs/decision-log.md#adr-021--sites-a-third-structural-level-and-filaments-tenant-is-the-site)
- An **Org-shared row** in a Site-scoped table can use an Org-leading lookup index when the row can have `site_id IS NULL` and every query the index serves explicitly fences the current Org with `org_id = ?`. Keep the Site-leading indexes for Site-only reads and explain the choice beside the new index in the migration. [ADR-042, decision 2](docs/decision-log.md#adr-042--the-media-admin-shared-by-default-uploaded-through-one-path-and-withdrawn-from-the-web-when-deleted)

### Anything reachable from a URL is untrusted

`{type}` in `admin/{tenant}/c/{type}` is user-controlled input. Middleware 404s unknown types, types belonging to another org, and types disabled for the current site (ADR-022). If you add a route parameter, it gets the same treatment.

### Tests

New behaviour needs a test. Test-driven development is the working discipline here, not an aspiration (ADR-024).

**Anything touching a scope boundary** needs a test that asserts the boundary holds, written from the attacker's side. There are **two** boundaries and both need covering:

- **Cross-site within one org** — site A cannot reach site B's data
- **Cross-org** — org A cannot reach org B's data. This is the one with no framework safety net, so it is the more important of the two

**Every model** needs a test asserting it declares a scope. An undeclared model fails the build anyway; the test says so in a readable way.

**Every field type** needs the five from [`docs/field-types.md`](docs/field-types.md) §9: storage round-trip, validation, a cross-org boundary test, and index creation on all three engines.

**Every admin route shape** needs at least one **browser** test that loads a page *outside* `/c/{type}`.

That last one looks arbitrary until you know where it came from, so here is the story. The relation-manager spike found a bug that 500d the dashboard, and **the feature suite was 7-of-8 green while it did.** Filament calls `getUrl()` on each Resource's navigation item while rendering the sidebar; under ADR-012's design that throws on any page *outside* `/c/{type}`. The suite only ever requested pages *inside* it, so nothing ever rendered the failing case. It took seconds to find in a browser.

The lesson generalises: the load-bearing risk in this architecture is **URL generation across page boundaries**, and that is precisely the seam a feature test does not cross. When you add a route parameter, assume it leaks somewhere you are not looking, and go look with a browser.

---

## Code standards

| | |
|---|---|
| PHP | `^8.4` — property hooks and asymmetric visibility are used deliberately, see ADR-013 |
| Style | Laravel Pint, default preset. `vendor/bin/pint` before pushing |
| Static analysis | PHPStan / Larastan level 6+. No new baseline entries without justification in the PR |
| Tests | **Pest** for unit and feature, **Playwright** for the browser layer (ADR-024). Note Pint above is a *formatter*, not a test tool |
| Running the suite | The Pest layer must run green on a bare clone — SQLite, no Docker, no Node. The engine matrix and browser layer are CI's job |
| AI tooling | `laravel/boost` is a **dev** dependency and must never become a runtime dependency of `kitsune/core` (ADR-025) |
| Database | Must pass on PostgreSQL, MySQL **and SQLite**. All three differ on generated columns — SQLite needs VIRTUAL rather than STORED — so go through the driver abstraction, never raw SQL in field types |

---

## Commits and pull requests

Before committing, run `bin/ci-local.sh` after installing the development dependencies. It runs the complete
SQLite `composer ci` gate and the separate skeleton Pint check, with isolated test-process memory and timeout
settings; see [Running the tests](README.md#running-the-tests). It changes no host PHP configuration and
requires no Docker, Node or external services.

Commits follow [Conventional Commits](https://www.conventionalcommits.org/):

```
feat: add media field type
fix: scope entry relations to org
docs: clarify blueprint rollback
chore: bump filament to 5.5
refactor: extract field storage driver
test: add cross-org boundary assertions
```

Keep the subject under 72 characters. Use the body to explain **why**, not what — the diff already says what.

Pull requests should:

- Reference the issue or ADR they relate to
- Stay focused. One concern per PR
- Include tests
- Pass CI

---

## Security

**Do not open a public issue for a security vulnerability.**

Data isolation between orgs, and between sites within an org, is the highest-severity category in this project — a cross-org leak is the worst thing that can happen to Kitsune, and it will be treated that way.

[`SECURITY.md`](SECURITY.md) is published, and it routes disclosure through GitHub's **private vulnerability reporting** flow rather than an email address — encrypted in transit, and the report stays attached to its eventual fix.

⚠️ **This paragraph used to say `SECURITY.md` *would* be published**, and told you to contact the maintainer privately in the meantime without naming a channel. It was stale from the day that file landed, and of everywhere in this document that could have gone stale it was the worst: a reporter following it is routed away from the disclosure path that exists, in the section whose only job is to describe it.

---

## Things that won't be merged

Not to be discouraging — just so nobody wastes an afternoon:

- **Anything contradicting a decision log entry** without amending the ADR first
- **A model without a tenancy declaration**
- **The Exhibit B notice**, anywhere
- **A new public API surface before v1.2.** The extension API is intentionally unstable; broadening it early is how ecosystems get broken later (Standing Principle #2)

  ⚠️ **Amended 2026-09-20 by [ADR-038](docs/decision-log.md): the Phase 3 module kernel is a named exception, and a narrow one.** ADR-011 puts the module *system* inside v1.0 while deferring the plugin SDK and the API freeze to v1.2, so building it is authorised and making it a public contract is not. Three symbols a module can reach — a base service provider and two enable/disable events — plus one `@internal` admin seam. It is first-party only: there is no third-party validation, tenancy audit or allowlist before v1.2/v1.4, so nothing outside this repository may rely on it, and 0.x carries no stability promise (Phase 6). Anything wider than that still won't be merged. **Historical citation notice (superseded 2026-10-22):** ~~⚠️ The "(Standing Principle #1)" citation above is also **misrouted**, here and in ten other places: the v1.2 clause lives in Standing Principle **#2**. The rule is settled project law either way; repointing the citations is an ADR amendment of its own, not an edit to make in passing~~

  **Amended 2026-10-22 ([ADR-033 citation amendment](docs/decision-log.md#citation-amendment--2026-10-22-issue-258)):** the active citations now point to Principle #2. The earlier notice above preserves why the correction required an amendment; the first-party exceptions and freeze are unchanged.

  ⚠️ **Amended 2026-10-02 by [ADR-039](docs/decision-log.md): one more named exception** — `Kitsune\Core\Auth\Contracts\ProvisionsMembership`, the interface the host's user model implements so core can create the first owner without naming the host's columns or pivots. Three methods; first-party only before v1.2, on ADR-038's footing; 0.x carries no stability promise

  ⚠️ **Amended 2026-10-06 by [ADR-040](docs/decision-log.md)'s entitlements: a third named exception** — one config key, `kitsune.readers.guard`, and the reader-model shape it requires: the guard is not a panel's, and its model is `#[OrgScoped]` with `EnforcesScope` and its own `org_id`, never membership-scoped, with printable-ASCII keys of at most 255 bytes that are never re-issued. It obliges a host's code, not just its configuration, which is why it is named rather than left `@internal` (Standing Principle **#2**'s v1.2 freeze). First-party only before v1.2, on ADR-038's footing; 0.x carries no stability promise

  ⚠️ **Amended 2026-10-07 by [ADR-037](docs/decision-log.md), as built: the third exception widens by two symbols** — `Kitsune\Core\Readers\Contracts\ReaderAccount`, the five methods a host's reader model implements so core's sign-in can find, create, export and erase a reader without naming the host's columns (`ProvisionsMembership`'s move), and `Kitsune\Core\Readers\ReaderRoutes::register()`, the one line a host's `routes/web.php` calls to place the reader pages. ⚠️ **The contract never grows**: a host's model is frozen at `create-project`, so a method added later would be a fatal error on every installed site; a later capability arrives as a new interface core asks for with `instanceof`. Everything else reader accounts add is `@internal`, and the `kitsune::readers` views and words carry no promise in 0.x
  ⚠️ **Amended 2026-10-13 by [ADR-040](docs/decision-log.md)'s public catalogue: a fourth named exception** — `Kitsune\Commerce\Catalogue\CatalogueRoutes::register()`, the one first-party host call that delegates `/catalogue` under each site's configured prefix. Installation and enablement claim no host URL; the host places this call before its catch-all, with ordinary host and panel routes retaining precedence. Everything else in this read surface is `@internal`. First-party only before v1.2, on ADR-038's footing; 0.x carries no stability promise
  ⚠️ **Amended 2026-10-14 by [ADR-040](docs/decision-log.md)'s cart contract: a fifth named exception** — `Kitsune\Commerce\Carts\CartRoutes::register()`, the independent first-party host placement for `/cart` and its POST actions. ADR-038's internal module seam also gains a default-null `readerData()` factory and `ModuleReaderData` adapter so disabled modules remain part of complete reader export and erasure. Core's internal reader-session namespace and recovery-cookie lifecycle remain active when optional modules are disabled. No host-model method is added, no disabled provider is registered/booted, and no third-party or 0.x stability promise is made.
  ⚠️ **Amended 2026-10-15 by [ADR-040](docs/decision-log.md)'s verified Stripe inbox: a sixth named exception** — `Kitsune\Core\Http\BoundedWebhookRequest::capture()`, the first-party host front-controller call that bounds a reserved signed webhook body before Laravel captures and parses JSON. Existing hosts must add it before exposing the commerce webhook URL. It adds no host-model method, third-party extension API or 0.x stability promise. The webhook routes remain internal leaves of the existing CartRoutes opt-in.
- **Raw SQL in field types.** Postgres, MySQL and SQLite all differ; that's what the driver abstraction is for
- **Marketplace or plugin-directory infrastructure.** Standing Principle #5 — Winter CMS still hasn't shipped one 5.5 years after forking. Composer and Packagist do this job

---

## Review a module's source

Use a trusted Kitsune development checkout to scan a separate, unpacked module before
installing it or running its code. The scanner uses the checkout's Composer development
dependencies. Point it at the directory that contains the module's `composer.json`.

```sh
composer install
php bin/check-plugin.php /path/to/reviewed-module
```

The command uses the module manifest's PSR-4 roots and parses PHP with a dedicated
parser loader. It refuses namespaces that overlap the trusted checkout's installed
Composer prefixes. It checks declarations against their source paths without running
Composer's application autoloader or loading the module. It reports a JSON list of
findings with relative files, lines and rules. Exit 1 means a source check failed.
Exit 2 means the scanner could not validate the input or its manifest. Exit 0 means
no finding in the declared PHP source roots. Routes, migrations, templates, config
and package dependencies still need separate review.
Running this command after an unreviewed Composer install cannot undo code that
Composer or its dependencies already loaded.

Use `php bin/check-plugin.php --strict /path/to/reviewed-module` in CI to also
fail on findings that require review. Exit 3 means the scan found review items
and no confirmed violations.

Review the items in `review` with the package author. They include raw queries with a
visible scope predicate, validation factory calls with an unresolved receiver, dynamic
calls and deliberate kernel boundary crossings. The
source scan cannot establish runtime authorization or which Org and Site a caller
actually selects. Use the module verifier in a disposable host, then test requests from
a sibling Site and another Org. The CLI is a development tool for the pre-alpha
repository.

### Verify the installed module

Record the reviewed unpacked library before installing it. Verify the installed copy
against that receipt and Composer's resolved metadata before loading the module.

```sh
php bin/check-plugin.php --strict "$source"
php bin/check-plugin-distribution.php record "$source" > "$receipt"
composer --working-dir="$consumer" install --no-plugins --no-scripts --no-interaction
php bin/check-plugin-distribution.php verify "$installed" "$receipt" "$consumer/vendor/composer/installed.json"
php bin/check-plugin.php --strict "$installed"
```

Use a disposable consumer and disable Composer plugins and scripts while installing the
reviewed distribution. Use a consumer whose trusted Composer configuration selects that
package. Pass its reviewed release version as the third `record` argument when the
package manifest omits `version`, preserving a leading `v` when Composer records one.
The receipt includes non-PHP files and the package metadata that influences
Composer's installation. Keep the receipt from the review for the independent
verification step. The service-free CI suite exercises this sequence and refuses changed
files and changed resolver metadata. For runtime checks, use a trusted consumer and
verify its generated autoloader and dependencies separately.

### Rehearse a submitted package in CI

Regular CI runs the inspection step against a locally packaged SDK example.
It checks both archive digests, the file receipt and strict scanner outcomes.
Run `python3 -I .github/scripts/test-plugin-review.py` from the repository root
with development dependencies installed, Python 3.11 or later, Bash and jq.
This rehearsal uses synthetic artifact metadata and a test version. It skips
the GitHub download and does not qualify a submitted release.

The manual **Plugin source review** workflow on the trusted default branch
accepts a same-repository Actions artifact, its archive SHA-256, and the commit
SHA of the uploading workflow run. Upload the original Composer archive as a
single file named `distribution.zip` in an artifact named `plugin-submission`.
In a trusted workflow in this repository, the upload step can use the exact
archive already downloaded and reviewed by the operator.

```yaml
- uses: actions/upload-artifact@v7
  with:
    name: plugin-submission
    path: distribution.zip
    if-no-files-found: error
```

Supply the artifact ID and SHA-256 from that upload and the commit SHA from its
workflow run. Verify the Composer version against the release metadata,
preserving the leading `v` when the tag has one (for example `v1.2.3` for tag
`v1.2.3`), and compute the SHA-256 of the original distribution before uploading.
The provenance report records the supplied version. When `composer.json` omits
its version, the package receipt uses the supplied version for exact comparison
with Composer's installed package metadata.

The job checks both archives, inspects the package source, and retains the
provenance, file receipt, and strict source report. Installation and runtime
checks follow in a separate disposable consumer. The Composer archive and its
expanded contents each have a 128 MiB budget, with up to 25,000 archive members
and 64 path segments.

## Governance

[`GOVERNANCE.md`](GOVERNANCE.md) — who decides, how maintainers earn commit rights, what happens if the maintainer disappears, and binding commitments about what will never happen to the licence — **is published now**, before there is anything to govern.

This is deliberate and it is not a formality. Winter CMS forked October CMS over *process*, five weeks before the license change everyone remembers as the cause. Licensing gets blamed; governance is usually the actual trigger. Better to write it down while it costs nothing.
