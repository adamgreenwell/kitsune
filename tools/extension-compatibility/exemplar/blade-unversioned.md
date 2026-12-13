# Draft unversioned Blade consumer

The [authored theme](../probes/consumers/blade-unversioned) has an unversioned
manifest, a home template, a dedicated article template, and a shared entry
template. It uses the legacy Blade variables. The
[split probe](../probes/blade-unversioned.php) pins the four files before
loading the runtime and copies those bytes into the host. The competing
contract 1 theme belongs to the trusted host fixture. The original mixed
`blade-unversioned.php` probe remains available for comparison.

The checker compiles the views and exercises public dispatch in one process.
It verifies escaped names and titles, canonical prefixed paths, ordered
menu and related links, the shared entry fallback, and private no-store
rendering. The checker interleaves requests to an Arabic contract 1 sibling
and a legacy Site in another Org, then checks that each request uses the
current Site and that the unversioned article still renders identically.
The archive Site's draft article and the legacy article's address on the
versioned sibling return 404.

Run against a trusted installed runtime:

```sh
php tools/extension-compatibility/probes/blade-unversioned.php \
  /path/to/candidate/vendor/autoload.php
```

The proposed first-release inventory pins `blade-unversioned`
for the unversioned behavior. Keep its authored theme alongside the probe
for archive qualification. The [contract 1 rehearsal](blade-contract-one.md)
uses the same checker with its own authored theme.
