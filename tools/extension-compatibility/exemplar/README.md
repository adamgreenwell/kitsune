# Draft retained consumers

These examples support the proposed v1.2 inventory. The stable release that
publishes the selected inventory establishes the compatibility promise. See the
[combined rehearsal](../../../docs/extension-compatibility.md#run-the-combined-rehearsal)
for the normal entry point and focused probe commands.

## Blade themes

The [contract 1 theme](blade-contract-one.md) exercises the named template
inputs and read methods on published pages, including Site-specific field
selection, related content, and authorized inline media. The
[unversioned theme](blade-unversioned.md) exercises the retained legacy behavior.

## Site address batches

The authored consumer calls `Site::saveAllInHostOrder(sites: $sites)`. The
host fixture supplies prepared Site models. The checker observes cancellation,
rollback, retry, saved order, unchanged inputs and public address resolution.
The inventory selects the batch call. Host authorization, confirmation and
audit are separate responsibilities.

## Model scope and validation

The authored consumer declares the four model scopes and exercises scoped
uniqueness and existence rules across Sites and Orgs. The trusted checker
establishes Org and Site context for the isolated host. This proposal also
retains the host calls `Context::setOrg(org: ...)`,
`Context::setSite(site: ...)`, and `Context::forget()`.

## Site draft authoring

The authored consumer registers a Blueprint during provider boot. It reviews
and validates fields, creates a draft, and applies a partial edit while
preserving the related DAM asset. It exercises Blueprint collision handling,
stale revisions, selected snapshots, visible relations, wrong-actor refusal
and both orders of followed translation groups mixed with pinned entry IDs.
The host supplies authenticated staff identities and scope changes.

The probes pin the authored consumer and its trusted fixture inputs by
SHA-256. Keep this directory beside `probes` when retaining the source for an
archive qualification.

## Verify the development controls

Run the three control scripts from a development checkout with Composer
dependencies installed. Use the Git tree for the selected Core source and
its matching `src` directory. These checks need the complete Core package
tree, including files omitted from runtime archives.

```sh
php bin/negative-site-address-exemplar.php "$tree" "$autoload" "$core_src"
php bin/negative-model-scope-exemplar.php "$tree" "$autoload" "$core_src"
php bin/negative-site-drafts-exemplar.php "$tree" "$autoload" "$core_src"
```

Each script accepts a fixture-only change and checks that the corresponding
rehearsal refuses the reviewed incompatible changes. The scripts use
disposable Git objects and packages. Release archives use the combined
rehearsal above.
