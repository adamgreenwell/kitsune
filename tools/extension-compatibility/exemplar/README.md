# Draft retained consumer split

This is a local rehearsal for the v1.2 extension review. It does not add an
export to the proposed inventory or publish a compatibility promise.

The consumer manifest pins the authored batch call and its assertions. The
consumer names `Site::saveAllInHostOrder(sites: ...)`. The checker owns the
disposable host, migrations, real Core route middleware, and HTTP kernel. The
candidate fixture seeds Org and Site rows and supplies exact Site models. Its
bytes come from the candidate Git tree and may change between releases. The
checker verifies the installed Core package against that tree, confirms the
loaded Core classes came from those files, and reflects the batch method and
its named `sites` parameter before and after setup. It audits named Core types
and static calls in the consumer against the reviewed list.

For a staged draft tree, run:

```sh
source_tree=$(git write-tree)
php bin/rehearse-site-address-exemplar.php "$source_tree" "$source_tree" \
  /path/to/candidate/vendor/autoload.php /path/to/candidate/packages/core/src
php bin/negative-site-address-exemplar.php "$source_tree" \
  /path/to/candidate/vendor/autoload.php /path/to/candidate/packages/core/src
```

The negative control creates disposable Git trees in a temporary object store.
A fixture-only change registers a builder macro for the batch name and is
accepted with the retained consumer unchanged. A tree with that same fixture
and a renamed Core method is refused by the method reflection check. The
checker also refuses an unmodified Core package paired with the changed tree,
an edited retained consumer, an unselected Core import, and a renamed `sites`
parameter. These controls address concrete accidental masking paths. The
candidate fixture is still trusted, reviewed source, not sandboxed code.

The authored consumer still depends on the `Site` class identity, the batch
method and its `sites` named parameter, Eloquent model behavior, and the
documented Site address fields. A complete freeze needs the same split for the
other probes and a reviewed SDK package contract. This rehearsal checks the
Core package bytes but does not qualify a production archive or its dependency
lock. Host policy and audit admission, and the final export decision remain
separate release gates.

## Model scope and validation draft

The second rehearsal pins the author's four attributed model declarations,
`EnforcesScope`, `Rule::scopedUnique()` and `Rule::scopedExists()`, and their
cross-Site, cross-Org, Org-only, no-context, and scope-key write results. The
author also depends on the pivot attribute's `table` and `foreignKey` named
arguments and the `org_id` and `site_id` column convention. The candidate fixture
creates the disposable tables, Org and Site identities, and global rows. The
checker validates that setup and owns the scope switches. It gives the retained
consumer only integer identities and a fixed activation function. `Context`,
`Org`, and `Site` are therefore host setup dependencies in this rehearsal, not
author imports. The trusted checker still calls `Context::setOrg()`, `setSite()`
and `forget()` and expects exact Org and Site models; a candidate that changes
those first-party APIs needs a reviewed checker update. A candidate may revise
its fixture calls without changing the consumer, provided its exact installed
Core package matches the candidate Git tree and the rows satisfy the checked
identity, count, and membership assertions. The fixture is reviewed source,
not sandboxed code; this rehearsal does not prove every schema or trigger shape.

For a staged draft tree, run:

```sh
source_tree=$(git write-tree)
php bin/rehearse-model-scope-exemplar.php "$source_tree" "$source_tree" \
  /path/to/candidate/vendor/autoload.php /path/to/candidate/packages/core/src
php bin/negative-model-scope-exemplar.php "$source_tree" \
  /path/to/candidate/vendor/autoload.php /path/to/candidate/packages/core/src
```

The negative controls accept a fixture-only revision with a different context
setup call and observed row, then refuse changed
consumer bytes, an unselected Core import, a mismatched Core package, removed
public rule methods, disabled Site, Org and membership scoping, disabled
both create-time scope-key guards, disabled uniqueness/existence validation,
a fabricated fixture result, and a swapped validator. These checks
are draft evidence for reviewing the `model-scope` inventory entries. The
current 62-export inventory and original mixed probe remain unchanged; in
particular, their three `Context` method entries still require an explicit
freeze decision. The split does not qualify the other five probes, the SDK
package, or a production archive.

## Site draft authoring draft

The third rehearsal splits the `site-drafts` probe's authored blueprint,
provider, field review, draft writes, snapshots, and assertions from its host
setup. The retained consumer imports only these nine Core types:
`BlueprintDefinition`, `BlueprintRegistrar`, `EntryTypeDeclaration`,
`FieldDeclaration`, `RoleDeclaration`, `OnCollision`, `SiteDraftFields`,
`SiteDraftWriter`, and `SiteDraftSnapshot`. Its used public members are the
blueprint's `handle()`, `version()`, `entryTypes()`, and `roles()`; registration;
the three declaration constructors; `EntryTypeDeclaration::$fields`; field `describe()`
and `validate()`; draft `save()` and `read()`; and the `OnCollision::Fail` and
`OnCollision::Skip` cases. The manifest records the full named-argument
signature for each called constructor and service method. The consumer uses
both named and positional calls and checks the returned field shapes, refusal
reasons, the existing role's `Skip` collision outcome, revision and relation
order, partial edits, Site separation, and blueprint reapplication.

The candidate fixture owns `MediaLibrary`, `EntryType`, `Org`, `Role`, `Site`,
`OrgScopedThroughPivot`, `EnforcesScope`, and `Context` imports, along with its
account table, memberships, roles, asset, and Org/Site context setup. The
checker creates the Laravel host, applies the built-in CMS and DAM blueprints,
checks persisted fixture identities, exact role assignments and row counts,
rejects preseeded authored drafts, and supplies only IDs, authenticated actors,
fixed scope switches, and the observed role name before and after blueprint
application to the consumer. It verifies the installed Core package and every
loaded Core type against the candidate Git tree. It checks concrete draft and
relation services, Gate callbacks and policies, Core `Role` and `Entry` model
listeners and scopes, validator extensions and resolver, and container bindings
and callbacks around each fixture phase and after the consumer. The trusted checker still invokes
`Context::forget()`, `setOrg()` and `setSite()` itself. This supports keeping
`Context` first-party in this rehearsal; future changes to those calls need a
reviewed checker update. The candidate fixture is reviewed source, not
sandboxed code.

For a staged draft tree, run:

```sh
source_tree=$(git write-tree)
php bin/rehearse-site-drafts-exemplar.php "$source_tree" "$source_tree" \
  /path/to/candidate/vendor/autoload.php /path/to/candidate/packages/core/src
php bin/negative-site-drafts-exemplar.php "$source_tree" \
  /path/to/candidate/vendor/autoload.php /path/to/candidate/packages/core/src
```

The negative control accepts a changed candidate fixture, including a revised
context call, and observes its changed account row. It refuses an extra
fixture result, a swapped validator, a fake draft writer, a Gate override,
model-event, model-scope, validator, and container hook changes, a different role
assignment, a preseeded authored draft, changed consumer bytes,
an unselected Core import, a mismatched Core package, removed
public draft methods, renamed named arguments, disabled required-field
validation, ignored relation selection, disabled active-actor enforcement, and
an existing role overwritten under `Skip`.

One authored method sits outside the 25 `site-drafts` entries:
`BlueprintDefinition::version()` is required by the current interface and is
listed under `blueprint-upgrade` in the same pre-freeze inventory. This checker
also reflects it and the retained blueprint implements it. The original
whole-script probe remains at SHA-256
`327cf4feb74610ac1ce10f444ce9d1601d93bf4ed7964e8dd782afc0c9f36cdd`.
That hash and the unchanged 62-export inventory are **pre-freeze evidence**,
not a stable SDK or Core export decision. This split also does not qualify the
remaining probes, an SDK package, or a production archive.
