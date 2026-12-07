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
