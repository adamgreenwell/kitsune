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
freeze decision. The split does not qualify the other six probes, the SDK
package, or a production archive.
