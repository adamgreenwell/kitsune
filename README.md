# Kitsune

> A multi-purpose content and application platform for Laravel.
> **Status: pre-alpha, under active development.**
> The [roadmap](docs/roadmap.md) tracks what exists today, item by item.
> 0.x development packages exist; v1.0 is not released. They carry no stable compatibility or security-support
> promise. Read the [versioning and upgrade policy](docs/versioning-and-upgrades.md) before retaining data.
>
> **[kitsunecms.org](https://kitsunecms.org)**

A [kitsune](https://en.wikipedia.org/wiki/Kitsune) is a supernatural fox spirit in Japanese folklore, possessing high intelligence, long life, and magical powers. In Japanese myth the word literally means "fox," but it describes a complex entity belonging to the class of supernatural beings known as *yōkai*.

The name is the pitch: **Kitsune is meant to become whatever you need it to be.** A content management system, a digital asset manager, an e-commerce store, an ERP — built from the same kernel, configured rather than forked.

---

## Three pillars

1. **Moldable** — becomes what you need by configuration, not by forking.
2. **Privacy first** — GDPR and CCPA obligations are achievable by construction. If you self-host, you're the data controller; making that workable is core's job, not yours.
3. **Accessible to everyone** — physical (real assistive-technology testing, not a boilerplate conformance claim), linguistic (usable and contributable-to without English), and economic (a one-person project and a thousand-person publisher both fit).

These conflict, deliberately. Maximum flexibility fights ease of use; audit trails fight erasure; enterprise features tax small installs. [`docs/decision-log.md`](docs/decision-log.md) names each conflict where it lands rather than resolving it silently — because a pillar that never costs anything is a slogan, not a commitment.


## Why the thinking is public too

This project is being built in the open from the first commit, including the parts that are just thinking.

Every architectural decision is recorded in [`docs/decision-log.md`](docs/decision-log.md) — **including the options that lost and the specific reason each one lost.** Some of those decisions have already been reversed by evidence, and the reversals are still in there. That's deliberate: an ADR that only records what survived is a marketing document, not an engineering record.

If you're evaluating whether to build on Kitsune later, the decision log is the honest answer to "do these people know what they're doing, and will they tell me when they're wrong."

## The documents

| Doc | What it answers |
|---|---|
| [`docs/index.md`](docs/index.md) | **Start a task.** Install, upgrade, restore and find the matching source; [build the versioned reading site locally](docs/documentation-site.md#build-and-verify-locally) |
| [`docs/decision-log.md`](docs/decision-log.md) | **Why.** Every decision, every rejected alternative, and the reason it lost |
| [`docs/roadmap.md`](docs/roadmap.md) | **What and when.** Phased plan to v1.0 and beyond, with honest timelines |
| [`docs/architecture.md`](docs/architecture.md) | **How.** Data model, admin routing, tenancy security model, module and migration contracts |
| [`docs/field-types.md`](docs/field-types.md) | **The field contract.** Storage strategies, the four faces every field type must answer, and the twelve types shipping in v1.0 |
| [`docs/accessibility-inventory.md`](docs/accessibility-inventory.md) | **What is inherited.** Measured WCAG and RTL conformance, what Filament supplies, and the gaps that are Kitsune's to build |
| [`docs/versioning-and-upgrades.md`](docs/versioning-and-upgrades.md) | **What a version promises.** Package and host-code boundaries, security maintenance, upgrade admission and recovery limits |

## Shape of the thing

- **A thin module kernel** — registry, hooks, lifecycle, RBAC, audit
- **A runtime schema engine built into core**: define entity types and fields in the admin, no PHP required ([ADR-001 amendment](docs/decision-log.md#amendment--the-schema-engine-stays-in-core-2026-10-23-257))
- **Multi-tenant from the kernel up**, enforced fail-closed rather than left to plugin authors
- **Blueprints** — installable bundles of entry types with their fields, roles with their grants, and entry type availability, applied into an org so a fresh install isn't a blank canvas. Seed content is a separate, opt-in phase, because seeding a value locks that field's shape ([ADR-039](docs/decision-log.md))
- **Headless-capable core** with an optional Blade theming layer
- **Source-agnostic migration adapters**, so moving in from an existing CMS is a plugin rather than a rewrite

### Stack

Not a plan. This is what CI runs on every pull request and every push to `main`: PHP 8.4 and 8.5 across SQLite, PostgreSQL, MySQL and MariaDB, plus a bare-clone job declaring no service containers at all.

| | |
|---|---|
| PHP | `^8.4` |
| Laravel | 13.x |
| Admin | [Filament 5 and Livewire](docs/versioning-and-upgrades.md#platforms-declared-requirements-versus-qualified-combinations) with Alpine, server-rendered |
| Database | PostgreSQL primary; MySQL 8.4 LTS / MariaDB 11.4 LTS tested baselines; SQLite for small single-site installs |

## Running it locally

Run these commands from the repository root in a fresh development checkout.

```bash
composer install                       # the monorepo: core, the skeleton's dev tooling, the test suite
composer skeleton:install              # local packages, browser fixtures, .env, app key and SQLite file
php skeleton/artisan migrate --seed    # schema and a small demo organisation
php skeleton/artisan serve             # http://127.0.0.1:8000/admin
```

**Use `composer skeleton:install` for this checkout.** A bare `composer install -d skeleton` can fail
with `kitsune/person` missing. [Packagist lists Core](https://packagist.org/packages/kitsune/core),
but the development app needs Core and Person from the same checkout. The root script temporarily
adds Composer path repositories for `packages/*` and `e2e/fixtures/*`, installs the local packages
and browser fixtures, then restores `skeleton/composer.json`. The [versioning policy](docs/versioning-and-upgrades.md)
explains what the published 0.x packages cover.

Sign in as `alpha@kitsune.test` with the password `password`. The seeded organisation is **Publisher Media**, with a
second organisation and a user of its own — `rival@kitsune.test` — because most of what is interesting about
the scoping kernel is only visible when there are two orgs to keep apart.

For the complete browser suite, prepare a disposable skeleton with `composer skeleton:commerce` before
`composer test:e2e`. The suite explicitly installs and enables optional commerce for its currency chooser tests;
the default application requirements above remain unchanged.

Readers — the people a site's paid or members-only content is for — are not staff and never reach the admin
([ADR-037](docs/decision-log.md)). The seeded reader `subscriber@kitsune.test` signs in at
`http://127.0.0.1:8000/publisher/account/sign-in` with the password `correct-horse-battery-staple`; Rival has a reader
with the same address and a password of its own, `rival-horse-battery-staple`, at `/rival/account/sign-in`, because
one address in two organisations is two readers.

### Reader accounts

A reader's sign-in pages are core's, placed by one line in the skeleton's `routes/web.php`; the reader's model,
table and guard are the skeleton's (`App\Models\Reader`). They answer 404 until an operator switches them on for an
organisation or a site, and they live under a site's public address — which a site `kitsune:blueprint apply` creates
does not have until it is given one:

```bash
php skeleton/artisan kitsune:site address https://blog.example --org=myblog --site=myblog   # a blueprint's first site has the org's slug
php skeleton/artisan kitsune:readers status --org=myblog          # is the guard usable, and what each site serves
php skeleton/artisan kitsune:readers mode sign-in --org=myblog    # off, sign-in or open; --site=<handle> for one site
```

Before a mode change closes reader access on a site with offered private files, the command counts the affected
file offers and sites, explains that reader pages and download links will return 404, and refuses until the same
command is run with `--force`. This also applies to `inherit` when reverting a setting switches accounts off.
An organisation-level change respects each site's and site group's overrides. Files, offers and entitlements stay
stored; switching reader accounts back on restores the access they allow. Sites with no affected offers need no
acknowledgement. These are counts of recorded offers, without checking every file's disk or every reader's grants.

An address is `https://` or `http://` and a host, with an optional path (`https://example.com/fr`). Moving a site that
already answers somewhere needs `--force`, because every link to the old address breaks, and another organisation may
then claim it, unless another of your sites still overlaps it.

**Sign-up and password recovery mail a link.** Where a site is `open`, anyone can ask for an account at
`/account/register`; wherever a reader can sign in, `/account/recover` mails a link to choose a new password, and the
sign-in page links to both. An account is made only when its link is used and a password chosen — typed twice — and a
link works once, for an hour, on the site that mailed it. In development the mail lands in
`storage/logs/laravel.log` (the `log` mailer), and a site with no host of its own builds its link from `APP_URL`, so
set `APP_URL` to the address you browse, such as `http://127.0.0.1:8000`. Outside `local`, both pages answer 503 until
mail can reach a reader: set `MAIL_MAILER` to a mailer that sends, `MAIL_FROM_ADDRESS` to an address of your own, and
give each site a public address with `kitsune:site address`. Signing in needs no mail, and `kitsune:readers status`
says which of these is missing. A reader's mail goes out under the site's own name.

Passwords — a reader's and the first owner's — are at least 15 characters. `KITSUNE_PASSWORD_MIN_CHARACTERS` raises
that, up to 64; nothing lowers it.

`find`, `export` and `erase` act on one reader — for an access or erasure request — and read the reader's address at
a prompt, or from the first line of standard input, never from an option, which other users on the machine can read;
`--reader=<id>` names one by number instead. `export` includes any link waiting for the reader, and `erase --force`
deletes the reader's account, every entitlement they hold and any such link, in one transaction. When the address has no
account, `export` can only report a pending sign-up link and exits 1. `erase --force` removes any such link
and exits 1 too, unless `--record` was supplied and the link was erased with a receipt. Use `--reader=<id>`
to look up data held under a known ID after the host deleted the account.

**Plan for restores.** Use `erase --force --record` to require a receipt. Then use `export-erasure-journal`
to save the Org's encrypted journal separately from the database backup. After a restore,
[replay the journal in maintenance mode](docs/backup-restore.md#rehearse-in-isolation). Repeating an old
`erase` command by address or ID can delete a different account that now uses it.

The pages' views and words are core's (`kitsune::readers`), and a site may override them under
`resources/views/vendor/kitsune/readers/` and `lang/vendor/kitsune/`, with no promise they keep their shape before
v1.1's theme layer.

**An installation made before reader accounts** gets core's half with `composer update` and nothing else — the skeleton
is copied at `create-project`, so its half is four edits to make by hand: `app/Models/Reader.php`, the
`0001_01_01_000020_create_readers_table.php` migration, the three settings in `AppServiceProvider::readerConfig()`
(called from `register()`), and the `ReaderRoutes::register();` line in `routes/web.php`, above the catch-all. Sign-up
and recovery need one more step after `composer update`: `php artisan migrate`, for core's `reader_tokens` table.

### Starting from nothing

The demo data is one way in; a blog of your own is the other — an empty installation, then one command:

```bash
php skeleton/artisan migrate
php skeleton/artisan kitsune:blueprint apply blog --org=myblog --owner=you@example.com
php skeleton/artisan serve
```

That creates the organisation `myblog`, its first site, and you as its owner, then applies the Blog blueprint.
Its site is reachable only through the admin until you give it an address — see *Reader accounts* above.
You are asked for a password twice, hidden — at least 15 characters, or more if `KITSUNE_PASSWORD_MIN_CHARACTERS`
says so — and it is never shown; where it could not be hidden, as over `ssh` or `docker exec` without `-t`, the
prompt is refused rather than shown. In a script, pipe it in instead with `--owner-password-stdin --no-interaction`,
for example `< owner-password.txt` from a file only you can read; it is never accepted as an argument or an
environment variable, which other users on the machine can read. `--owner` is refused on an installation that already has an organisation or an account — `migrate --seed`
above included — because it creates the *first* owner and nothing else.

For a site of pages instead, apply `marketing-site` — and either blueprint can be added to the other's organisation
afterwards, without `--owner`:

```bash
php skeleton/artisan kitsune:blueprint apply marketing-site --org=mysite --owner=you@example.com
php skeleton/artisan kitsune:blueprint apply blog --org=mysite
```

For a library of files — pictures, documents, anything Kitsune stores — apply `dam`: on an empty installation with
`--owner`, as above, or into an organisation that already has either of the others, without it:

```bash
php skeleton/artisan kitsune:blueprint apply dam --org=mylibrary --owner=you@example.com
php skeleton/artisan kitsune:blueprint apply dam --org=mysite
```

It adds one media type, **Assets**, recording who holds the rights to each file, the licence it is used under and when
that licence ends, and three roles — Asset manager, Asset contributor and Asset viewer — that an owner assigns under
Roles. Worth knowing before they do:

- An upload is **private** — behind sign-in, to whoever may view Assets — until someone makes it public.
- An **Asset contributor can make files public**, any of the organisation's and not only their own: uploading needs
  that permission ([ADR-042](docs/decision-log.md)). Only an Asset manager deletes.
- **Nothing acts on the licence's end date.** It is recorded; nothing is hidden or withdrawn when it passes.
- **Rights holder is personal data.** Choose it as the Assets type's *Subject identifier*, on its page under Entry
  types, so that a photographer's access request finds every file crediting them.
- A Blog or Marketing Site writer needs **Asset viewer** beside their own role to pick an asset in a relation field.

When a newer core ships a newer version of a blueprint, the same `apply` command upgrades it: it adds what the new
version declares, never changes or removes anything the organisation already has — its owner's edits included — and
refuses, saying why, a version that would ([ADR-039](docs/decision-log.md)).

Schema `apply` creates no sample entries. A blueprint can separately opt into `DeclaresSeedContent`, returning
`SeedEntryDeclaration` values with stable author keys and ordered relations to those keys. To request its content,
first apply that exact schema version, then select one existing site's **handle** and its current locale explicitly:

```bash
php skeleton/artisan kitsune:blueprint seed your-blueprint --org=mysite --site=main --locale=en
php skeleton/artisan kitsune:blueprint status
```

The shipped Blog, Marketing Site and DAM definitions remain schema-only. Seed never creates an org, site or owner,
and it refuses bootstrap options. Its separate receipt commits with all entries, relations, revisions, audit and
first-value storage locks. Retrying does not duplicate history or overwrite operator edits, trash or deleted entries.
Later definitions may add keys, but cannot change or remove recorded declarations. A slug collision fails by default;
`OnCollision::Skip` leaves that entry alone and does not make it a seed relation target. Media uploads require their
own file-custody workflow. The first nonempty field value permanently locks that storage, even if the entry is later
deleted. See [ADR-039](docs/decision-log.md) for the seed contract and recovery boundaries.

To take a blueprint back out of an organisation:

```bash
php skeleton/artisan kitsune:blueprint reverse blog --org=mysite
```

It removes what the blueprint created while nothing holds data for it — and otherwise refuses, saying what is in the
way and writing nothing ([ADR-039](docs/decision-log.md)). Seed receipts also report created content that has moved,
changed type or entered trash. Reverse never deletes that content or unlocks its fields; data-free seed bookkeeping
goes only with a successful ordinary schema reverse.

**The default public page is a placeholder.** On a fresh install, editors work in the admin.
Open `/admin/login` directly unless the host has changed the panel path. Only the `local` and
`testing` environments show a panel link and runtime details on the stock welcome page.
Use `APP_ENV=production` and `APP_DEBUG=false` for a public deployment. Control access to the
admin separately. A Site with a [selected Blade theme](docs/blade-themes.md) uses its own
templates. Public theming remains provisional through v1.1.

### Running the tests

After `composer install`, with PHP 8.4 or newer and Composer on `PATH`, run the full local gate:

```bash
bin/ci-local.sh
```

It runs `composer ci` (root Pint, configured PHPStan and the complete SQLite suite), then the separate
skeleton Pint check. It needs no Docker, Node or external services. Test PHP processes receive a private
512 MiB memory setting, Composer's five-minute process timeout is disabled, and a short temporary directory
is removed when the command exits. The host's INI files and existing temporary directory are untouched.
These settings belong to the development suite; Kitsune's application resource floor is unchanged.

Individual checks remain available:

```bash
vendor/bin/pest                        # the whole suite, SQLite in memory, no services required
vendor/bin/pint --test                 # formatting: the monorepo
vendor/bin/pint --test skeleton --config skeleton/pint.json   # and the skeleton, which has its own config
vendor/bin/phpstan analyse             # level 6, no baseline
```

⚠️ **Both Pint invocations, because the root config excludes `skeleton`.** The skeleton is an installable
Laravel application with Laravel's own conventions, so it is formatted against its own config — and running
only the first command passes locally while failing CI on any skeleton change.

The browser suite needs Node and a browser binary, and it starts its own server:

```bash
composer skeleton:commerce             # disposable browser app with the optional catalogue installed
npm ci
npx playwright install chromium
npx playwright test
```

The four-engine CI matrix can run locally with the optional containers in `compose.yaml`. They bind to
`127.0.0.1` with development-fixture credentials. If you need remote access for a shared test environment,
use a separate Compose configuration with an explicit bind address and environment-specific credentials.

```bash
docker compose up -d

vendor/bin/pest                                                    # SQLite, the default — no container
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_DATABASE=kitsune DB_USERNAME=kitsune DB_PASSWORD=kitsune vendor/bin/pest
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=53306 DB_DATABASE=kitsune DB_USERNAME=kitsune DB_PASSWORD=kitsune vendor/bin/pest
DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=53307 DB_DATABASE=kitsune DB_USERNAME=kitsune DB_PASSWORD=kitsune vendor/bin/pest
```

⚠️ **`DB_PORT` is not optional and its absence looks like a code regression.** The containers publish on
non-default ports; without it every test fails at setup with *"Connection refused"*, which reads as a broken
suite rather than a missing variable.

## Licensing

Kitsune core is licensed under the **[Mozilla Public License 2.0](LICENSE)**.

In plain terms:

- **Use it commercially.** Sell it, host it, build a business on it. No revenue caps, no seat limits, no "competing product" clauses.
- **Modify a core file → publish that file.** MPL's copyleft is *file-level*, so improvements to Kitsune itself come back.
- **Write a plugin in your own files → it's entirely yours.** Sell it closed-source if you like. A plugin that calls Kitsune's APIs without copying Kitsune's code is not a Modification under MPL §1.10.
- **No SaaS clause.** MPL has no network provision. Host it for customers without obligation.

> **Contributors:** do **not** add the Exhibit B "Incompatible With Secondary Licenses" notice to any source file. Kitsune uses plain MPL-2.0 deliberately, so that it stays compatible with GPL/LGPL/AGPL code. Exhibit B's presence in `LICENSE` is just part of the standard license text — it is not activated unless a file opts in.

### The name and the domain

The project lives at **[kitsunecms.org](https://kitsunecms.org)**. `kitsune.org` is held by someone else and is being pursued; if it lands, this becomes a redirect rather than a rename, and nothing that references the project has to move.

The **Kitsune name and logo are separate from the code license.** The code is yours to use; the name is not. The trademark policy is [`TRADEMARK.md`](TRADEMARK.md). Short version, and it will not surprise anyone who knows the WordPress Foundation's: you may say your work is *built for Kitsune*; you may not name your fork, product, or domain Kitsune.

## Contributing

Feature PRs aren't open yet — the extension API is deliberately unstable and undocumented until v1.2, and inviting plugin authors before it settles is the single most reliable way to wreck an ecosystem (see Standing Principle #2 in the decision log).

**Issues and discussion are open, in any language.** Especially valuable right now: prior-art knowledge from anyone who has shipped a runtime schema engine or watched one fail, and holes in the reasoning — the decision log makes falsifiable claims, so falsify one.

- [`CONTRIBUTING.md`](CONTRIBUTING.md) — what is useful today, the invariants that fail the build, and why there is a CLA
- [`GOVERNANCE.md`](GOVERNANCE.md) — who decides, the disclosed bus factor of one, and the binding commitments about what will never happen to the licence

The CLA text is published — [`CLA.md`](CLA.md), derived from the Apache Individual CLA v2.0 with a corporate section — and it carries its own *not yet in force* warning. The signing bot ships **switched off** until counsel has reviewed the agreement, because a bot collecting signatures against an unreviewed text produces a record that looks like consent and may not be.

## Prior art, gratefully

Kitsune's design is substantially shaped by studying what worked and what hurt in Drupal, October CMS, Winter CMS, Statamic, Directus, Strapi, Payload, Backdrop and ClassicPress. The specifics — with citations — are in the decision log's Standing Principles. Several of those projects paid for these lessons the hard way.
