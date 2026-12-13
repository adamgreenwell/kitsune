# Draft Blade contract 1 consumer

The authored files in [`probes/consumers/blade-contract-one`](../probes/consumers/blade-contract-one)
are an ordinary theme manifest, a home template, an article template, and a
shared entry template. They depend on the versioned `$kitsune` view. The
[split probe](../probes/blade-contract-one.php) pins each file's digest and
writes only those verified bytes into the disposable host. The original mixed
`blade-contract-one.php` probe stays available for comparison. The split probe
is proposed evidence for the v1.2 inventory.

The trusted checker owns the host configuration, SQLite records, field
allowlist, and HTTP observations. It requests three Sites in two Orgs in one
process, including an RTL sibling with a canonical path prefix. It checks
ordered menu children and related links, inline and rich text, escaped text,
the nullable title and shared entry fallbacks, and private no-store rendering.
Each Site with a selected rich text field renders its own public image and the
alternative text of its unavailable private image. The plain value omits both
image references.
It also clears and restores the sibling's selection through the Artisan
command, checking the host fallback and the unchanged neighboring homes.

Run against a trusted installed runtime:

```sh
php tools/extension-compatibility/probes/blade-contract-one.php \
  /path/to/candidate/vendor/autoload.php
```

For an archive rehearsal, use the proposed first-release inventory with the
verified archive digest and its retained probe directory. The inventory pins
`blade-contract-one` for the versioned entries. A template edit must
be refused even when it leaves the rendered HTML unchanged.

The [unversioned Blade rehearsal](blade-unversioned.md) checks the legacy
variables with its own authored files and assertions.
