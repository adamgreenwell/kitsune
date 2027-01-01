# Extension surface audit for v1.2

This is the proposed inventory for [#235](https://github.com/adamgreenwell/kitsune/issues/235).
The stable contract starts when the v1.2 release publishes the selected exports and
their compatibility probes. Until then, use the first-party and candidate workflows
described in this guide. [Extension compatibility and deprecation](extension-compatibility.md)

## Proposed author-facing boundaries

| Area | Candidate to retain | Implementation that stays internal |
| --- | --- | --- |
| Model scope and validation | The four scope attributes, `EnforcesScope`, and `Kitsune\Core\Validation\Rule::scopedUnique()` and `scopedExists()`. Audit the supported host context API alongside these primitives. | Raw query escapes, scope walkers, builder guards, and the generated API’s value conversion and validation rules. |
| Module package and boot | The Composer `extra.kitsune.provider`, `extra.kitsune.scoping`, and PSR-4 requirements. Evaluate the provider’s `registerModule()`, `bootModule()`, `migrationPath()`, `install()`, and `uninstall()` hooks with an independently admitted consumer. | The kernel, receipt storage, Laravel registration order, and internal admin, privacy, settings, and maintenance adapters. Approve the enable and disable events separately once their timing and payloads have compatibility probes. |
| Blueprint definition and registration | `BlueprintDefinition`, the declaration objects it accepts, and the proposed boot-time `BlueprintRegistrar::register()`. Keep apply, status, seed, and reverse available through the documented operator workflow. | `BlueprintRegistry`, `BlueprintApplier`, dependency order, receipts, and first-owner provisioning. Review the supported declaration parameters together, including those that compose CMS and DAM content. [Registration draft](https://github.com/adamgreenwell/kitsune/pull/475) |
| Blade themes | The theme layout, manifest, Site selection commands, and admitted template precedence. For contract 1, review the `ThemeView` values and methods below, plus `ThemeViewSelection::forRender(int $orgId, int $siteId, ?string $entryType)` for the host. | Theme discovery, renderers, raw Site and Entry models, request cache plumbing, route resolution, and media delivery internals. [Projection draft](https://github.com/adamgreenwell/kitsune/pull/466) · [Reviewed inline media](https://github.com/adamgreenwell/kitsune/pull/473) |
| Site draft content | The proposed `SiteDraftFields::describe()` and `validate()`, `SiteDraftSnapshot::read()`, and `SiteDraftWriter::save()`. Preserve the affirmative staff and Site checks, the reviewed field fingerprint, ordered allowed relations, and the revision comparison. | `EntryFieldContract`, `EntryRelationWriter`, storage rows, API serialization, audit internals, and private importer bookkeeping. [Field draft](https://github.com/adamgreenwell/kitsune/pull/476) · [Write draft](https://github.com/adamgreenwell/kitsune/pull/477) · [Snapshot draft](https://github.com/adamgreenwell/kitsune/pull/486) |
| Plugin author tools | The SDK test base and scope fixture, the explicit source validator workflow, and the optional Boost guidelines. Qualify the authoritative example as an installed package. | Static-analysis heuristics, review workflow plumbing, and trust-admission decisions. [Plugin integration guide](plugin-integrations.md) |

Site address batching remains a separate candidate under [#71](https://github.com/adamgreenwell/kitsune/issues/71)
and [#479](https://github.com/adamgreenwell/kitsune/pull/479). It needs verified
rollback recovery on a supported Laravel release before public admission.

### Candidate Blade contract

A theme uses a handle of up to 48 characters. Its manifest declares
`entry_types` and can opt into the new view with `"contract": 1`. Contract 1 exposes `siteName`, `homePath`, `locale`, `direction`, `entry`, and
`hostData`. The entry projection has `title`, `type`, and `path`. The host sets
the field and relation allowlist for the rendered Site. Its separate `hostData`
uses host-defined keys and the host’s access checks.

- `menu($handle)` provides authored links with labels, paths, and children.
- `related($handle)` supplies eligible published links in configured order.
- `field($handle)` supplies an allowlisted inline value, its type, and cardinality.
  Use normal Blade escaping for that value.
- `richText($handle)` supplies sanitized rich text for a selected field. Authorized
  public image delivery remains through the existing Site media path.

Qualify old templates and contract 1, each with its own published probe. Use the real
personal-site demo theme and a second consumer. Cover sibling Sites, another Org, RTL, menu
and related link shapes, explicit field selection, and long-lived contexts.
[Blade theme operator guide](blade-themes.md)

### CMS, DAM, and learning workflows

A blueprint provides the content types and fields. A versioned theme renders the
published projection and receives the host-selected values for that Site. Readers’
access to gated routes or private learning assets is a separate operation. The
fixture on [#235](https://github.com/adamgreenwell/kitsune/issues/235) used a
Site-bound entitlement and Core’s private media delivery to qualify a course PDF.
Treat the entitlement-writing and reader-account implementations as first-party
while their extension boundaries are under review.

The author workflow must keep a sibling Site and a foreign Org in its tests. Verify
grant, withdrawal, and delivery through the real entry point when a composition
uses private assets. Keep a plugin’s grades, progress, or other custom records under
its own permissions and storage policy.

A host can compare a draft with its own approval receipt using the proposed
`SiteDraftSnapshot::read()`. The read requires the active staff actor, the current
Site, an enabled entry type the actor can view, and permission to update the draft.
It reads the live draft attributes, latest recorded revision token, and selected
relation fields together under the draft lock. Edits without a revision can still
change the returned draft. The host defines the approval policy, receipt format,
and comparison.

For relation selection, `null` includes all attached relation fields and an empty
list includes none. Values follow their stored order, with relation row IDs
breaking ties. Pins return entry IDs and followed translation groups return group
references. An unknown relation handle or an unavailable target in a selected
field causes the read to fail.

## Existing first-party exceptions

The named exceptions in [CONTRIBUTING](../CONTRIBUTING.md#things-that-wont-be-merged)
retain the scope of their originating ADRs. The freeze can select an individual
export or leave it first-party.

| Existing surface | Disposition for this proposal |
| --- | --- |
| `ModuleServiceProvider`, `ModuleEnabled`, and `ModuleDisabled` | The [installed module rehearsal](extension-compatibility.md#rehearse-an-installed-module-lifecycle) exercises the provider lifecycle. The switch events remain internal because notification can precede a rollback. The proposal covers the provider lifecycle separately. |
| `ProvisionsMembership` | Retain the first-owner host exception. The signature tests pin `provisionAccount()`, `admitToOrg()`, and `admitToSite()`. The stock skeleton test exercises the sign-in lookup before Org selection, the Org and Site memberships, and the owner audit entry. Qualify the copied host model separately through the [upgrade workflow](upgrades.md). |
| `kitsune.readers.guard`, `ReaderAccount`, and `ReaderRoutes::register()` | Keep the existing host placement and account contract. Review additions through optional capabilities and leave reader-session internals outside theme and plugin projections. |
| `CatalogueRoutes::register()`, `CartRoutes::register()`, and `BoundedWebhookRequest::capture()` | Keep their existing first-party host placement. Provider admission, payments, and commerce data internals require separate qualification. |
| `SiteApiRoutes::register()` | The skeleton calls this internal entry point from its bootstrap. Keep it a first-party dependency while reviewing host upgrades. Qualify documented HTTP routes and token behavior with API consumers. [Site API tokens](api-tokens.md) |

In current first-party use, each switch event carries the package handle. For
a standalone switch, a listener failure is reported after the receipt commits.
In a caller-owned transaction, the operator checks the final receipt because
the caller or a listener can end the transaction. A failure can leave later
listeners uncalled. Repeating the same saved switch skips notification. [Module switch decisions](decision-log.md#adr-038--a-module-is-a-composer-package-core-keeps-a-receipt-for-and-the-kernel-is-a-record-and-a-refusal)

The [switch notification tests](../tests/ModuleLifecycle/ModuleSwitchNotificationTest.php)
run both commands with a separate database queue. A synchronous listener sees
the switch immediately. With queue deferral off, a worker can also handle the
event before the caller commits. Rolling back the switch leaves those
observations intact. A listener implementing `ShouldQueueAfterCommit` gets
a job after the outer commit. Rolling back either the switch's savepoint or
the outer transaction discards that job. A queued handle alone cannot tell
a worker whether the module is still enabled when the job runs.

The skeleton and first-party modules also call implementation classes directly.
The copied reader model implements `AnchorsReaderErasure` and uses
`ReaderColumnClass` alongside `ReaderAccount`. Review these dependencies as part
of the host upgrade, including the host-owned erasure anchor. Record direct
internal usages and migrate the ones that need an independent extension path. The personal-site
demo importer is the first case for the narrow draft
field and write services. Keep packaged baseline consumers when retiring the old
first-party calls.

## Record and verify the inventory

From a Kitsune development checkout, run the source survey.

```sh
php bin/inventory-extension-surface.php > extension-source-survey.json
```

The survey records PHP declarations, visible members and parameter names, literal
Artisan signatures, literal package configuration paths, and direct Core imports
from first-party packages and the skeleton, including its migrations and seeders.
Methods retain argument order in `parameters`. Look up each name in
`parameter_types` and check `return_type` for dependencies outside the proposed
inventory. Properties and class constants record their declared `type`. A missing
type declaration appears as JSON `null`. The survey resolves imported type names
and keeps `self`, `parent` and `static` relative to the declaration.

Check each symbol’s `declaration` alongside its members. It lists explicit
class modifiers (`abstract`, `final`, `readonly`), direct parents in `extends`,
direct interfaces in `implements` and directly used `traits`. For backed enums,
`backing_type` records `int` or `string`. Other declarations report `null`.
Adding a parent interface to `ThemeViewSelection` can require new methods
from existing themes even when `forRender()` stays unchanged. The proposal
test checks these declarations against the review list. The survey parses
source without loading the surveyed packages.

Review `trait_adaptations` alongside `traits`. Each `insteadof` rule names the
chosen trait and method and lists the excluded traits in `instead_of`.
An `as` rule records the optional `alias` and `modifier`. A null
`trait` means the source omitted the qualifier. A null `alias` means the
rule changes the original method. Follow parent classes, interfaces and
nested traits separately to review inherited members. The survey records
direct rules in source order.

For example, Commerce's `OrderAllocation` uses both `EnforcesScope` and
`ReadsOrderRows`. The rule selects `ReadsOrderRows::newEloquentBuilder()`.
The inventory test checks the reviewed rules, then loads each listed
first-party model to verify which method PHP selects. These internal choices need
review before the freeze. They grant no new extension guarantees.

Check `static` before calling a method on the class. For example,
`Rule::scopedUnique()` is static and its `defaulted_parameters` are `ignoreId`,
`using` and `normalise`. This list records which parameters declare a default,
including an explicit `null`. Review the source for the values and whether a
later required parameter prevents omission. A nullable type alone says nothing
about whether the caller can omit an argument.

`reference_parameters` lists the parameters passed by reference.
`variadic_parameter` names the variadic parameter or is `null` for a fixed
signature. A variadic parameter can also take references. Check
`returns_by_reference` separately for callers that bind the result by reference.

The [signature test](../tests/Core/Release/ExtensionSurfaceInventoryTest.php)
checks selected methods and properties, including methods selected individually
on a class. It also checks the members declared by candidate interfaces and traits
because implementing or using them affects the consuming class.

The test compares the proposed method declarations with a review list.
The survey marks `final` methods and records `abstract` methods, including
interface methods. Review new abstract hooks on proposed classes even if the
hook itself is outside the inventory. Existing subclasses must implement it. Each
`= ...` marks a declared default. Renaming an argument can break named calls,
and removing a default can break callers that omit it. When the list changes,
review the affected consumers before updating the expected declarations.
A separate test checks the runtime defaults on the listed first-party methods.
Keep that check in sync when adding a default. The list tracks the proposal
while the v1.2 selection remains open.

The same suite checks the proposed properties against the first-party runtime.
For example, a theme can receive a null `ThemeView::$entry`, and the class makes
its properties readonly. Review changes to either guarantee. For blueprints,
review both the names and backing values of `OnCollision` cases. A new case
can break an exhaustive `match`, and a renamed value can change the recorded
declaration. The four proposed scope attributes target classes only
and cannot repeat.
These checks leave the standalone source survey free of package execution.

Review the visible members of each candidate interface and trait even when
their signatures use only PHP scalar types. Adding a required method to
`ThemeViewSelection`, for example, would break every existing implementation.
The proposal selects `forRender()` and the four required `BlueprintDefinition`
methods individually.

The proposal selects `EnforcesScope` for use on a model. Laravel calls
`bootEnforcesScope()` and `newEloquentBuilder()` as part of that integration.
The skeleton uses `Site::withoutScopeBecause()` during staff Site discovery,
before it can set the Org context. That call depends on the host checking
membership through the user’s Site grants. All three methods are visible on
the model and remain outside the proposed standalone method exports.

When reviewing first-party usage, check the full receiver type. For example,
Commerce calls `getAuthIdentifier()` and `getConnection()` on a reader that
also implements Laravel’s `Authenticatable` and extends Eloquent’s `Model`.
Those methods belong to the Laravel contracts. Keep the frozen `ReaderAccount`
interface unchanged.

Five references need deliberate review when their signatures change.

- The host passes Core’s `Org` and `Site` models to `Context::setOrg()` and
  `setSite()`. The proposal selects these two methods and `forget()` individually.
- Pass the `ScopedUnique` and `ScopedExists` results of the two `Rule` factories
  to Laravel validation. Their constructors remain implementation details.
- A model using `EnforcesScope` receives `newEloquentBuilder()` with a
  `ScopedBuilder` return type. Use normal Eloquent queries on that model.
  The builder’s own methods remain outside the proposal.

Review new references against a retained consumer before changing the expected
list. The check covers declared PHP types. Review inherited members, PHPDoc
array shapes and dynamic calls separately.

The survey lists promoted properties under their owning class using each
property's read visibility, including properties declared by private constructors.
It preserves
`@internal` and labels the remaining declarations unclassified. Review inherited
and dynamic behavior, named routes, service bindings, setting and environment
keys, and operator commands against the actual host and package workflows.
Against [main at `8bd5f692`](https://github.com/adamgreenwell/kitsune/commit/8bd5f6924168df57d2c15939f255720f5aeaf6ce),
the candidate survey found 587 named PHP declarations, 31 command signatures,
and 14 configuration paths. Including the skeleton database files raised the
direct Core import count from 549 to 563 and the count of internal occurrences
from 185 to 187. The two newly counted internal references are the API token
schema and the media library.

The operator contract covers documented commands such as `kitsune:site`,
`kitsune:theme`, `kitsune:blueprint`, and `kitsune:module`. Keep the CLI signatures
and the corresponding command implementations in their respective reviews. The
same distinction applies to documented media disk settings, API configuration,
password settings, and the deployment starting point.
[Application and operator contract](versioning-and-upgrades.md)

### Compare a proposed inventory with the source

Run the survey with a candidate inventory to see exactly which declarations
the proposal assigns to each compatibility probe.

```sh
php bin/inventory-extension-surface.php --proposal tools/extension-compatibility/candidate-v1.2.json > extension-review.json
jq '.symbols["Kitsune\\Core\\Tenancy\\Context"] | {proposal_probe, methods: [.members[] | select(.proposal_probe) | .name]}' extension-review.json
```

The proposed scope probe selects `Context::setOrg()`, `setSite()` and `forget()`.
The type itself has a null `proposal_probe`. Selection works independently
in the other direction too. The theme proposal includes `ThemeView` and
`$siteName`, while its constructor remains internal. Each declaration keeps
its source `classification`. A null probe means the proposal omits that
declaration. It can still affect a consumer through inheritance or a trait.

The comparison matches exact declaration names, kinds and visibility. It
refuses unmatched PHP exports, including internal declarations and static
properties. Inspect inherited methods at the parent or trait that declares them.
Check property hooks at runtime, where a set-only virtual property fails
the readability check.

The report lists behaviors separately under `proposal.behaviors`. It reads the inventory
without running its probes or loading the surveyed classes. Run the
[compatibility rehearsal](extension-compatibility.md) to exercise consumers.
Only the published release inventory establishes a support promise.

### Review first-party imports of internal Core types

The [review list](../tests/Core/Release/Fixtures/first-party-internal-imports.txt)
pairs each directly imported Core type marked `@internal` with the file importing
it. At `850cbd3f`, 73 files imported 46 such types.

| Consumer | Imports | Files | What to review |
| --- | ---: | ---: | --- |
| Commerce | 182 | 68 | Check the affected workflow, including reader sessions, entitlement checks and transaction recovery. |
| Person | 1 | 1 | The provider registers a navigation link through `AdminSurface`. Commerce uses the same internal class for links and resources. |
| Skeleton | 4 | 4 | Check API route registration, token schema creation, the webhook request limit and media seeding when upgrading a host. |

These dependencies stay first-party. An import gives plugin authors no
compatibility guarantee. Before changing the list, inspect the call site and
the type’s classification. If an independent package needs the behavior,
review a narrow contract with a consumer probe. Removing an internal tag
also changes the list and requires review.

The inventory test compares sorted pairs, so moving an import to a different
file needs review even when the count stays the same. Reordering imports
within one file leaves the result unchanged. Imports of a Core namespace
such as `use Kitsune\Core\Readers;` require review too. Import individual
types so the survey can match each one to its declaration.

The survey collects `core_imports` from non-Core package `src`, `database`,
`routes` and top-level configuration files, plus the skeleton’s `app`,
`bootstrap`, `config`, `database`, `public` and `routes` directories. Inspect
fully qualified uses without imports, method calls and dynamic lookups
separately.

### Review configuration supplied by the host

Compare the package defaults in `configuration` with `configuration_calls`.
For example, [offline import profiles](import-drafts-rehearsal.md) use
`kitsune.imports.offline_wordpress` only when a host provides profiles.
Searching the defaults alone misses this key. Conversely, the password
minimum has both a package default and an environment override. Check
`KITSUNE_PASSWORD_MIN_CHARACTERS` alongside `kitsune.passwords.min_characters`.

Each call records the source path, line, function and literal key for direct
`config()`, `env()` and `getenv()` calls. It scans package source, top-level
package configuration files, package database and route directories, skeleton
configuration and the skeleton directories surveyed for imports. The survey reads
source without loading the host environment or recording fallback values.
This query lists the calls that need a closer look.

```sh
jq '.configuration_calls[] | select(.key == null)' extension-source-survey.json
```

A null key can mean a computed name, an array of updates, a call that returns
the configuration repository or an unpacked argument. Follow these calls in
the source. For example, `ReaderGuard::CONFIG` identifies the reader guard,
while the media library selects a disk key at runtime. Check repository
methods, facades and indirect calls separately. An unqualified function may
resolve to a function in the caller’s namespace. Verify its implementation
before assigning a compatibility guarantee.

### Review routes and services after boot

A package on disk can change the route table before an operator enables a
module. Compare a fresh development skeleton with and without Commerce and
with and without Sanctum. For each combination, try both an unset staff
provider and `users` as described in [Site API tokens](api-tokens.md).
Use disposable, trusted installations. Boot runs provider code and the cache
commands replace the host's existing caches. Keep the output private since
it includes paths and middleware.

Use a separate fresh Composer install for each package combination so package
discovery matches the installed code. Record the versions with `composer show`.
Run this Bash check from each installed `skeleton/` with clear caches.
It compares the same host across fresh PHP processes, preserving registration
order. Reserve the `generated::` prefix for Laravel. The comparison treats
all names with that prefix as unnamed.

```bash
(
set -eu
out=$(mktemp -d)
echo "$out"
snapshot() {
    php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$routes = [];
foreach ($app->make('router')->getRoutes() as $route) {
    $name = $route->getName();
    $routes[] = [
        'name' => str_starts_with($name ?? '', 'generated::') ? null : $name,
        'methods' => $route->methods(),
        'domain' => $route->getDomain(),
        'uri' => $route->uri(),
        'constraints' => $route->wheres,
        'action' => $route->getActionName(),
        'middleware' => $route->middleware(),
        'excluded' => $route->excludedMiddleware(),
        'resolved' => $app->make('router')->gatherRouteMiddleware($route),
    ];
}
$keys = [];
foreach (array_keys($app->getBindings() + $app->getDeferredServices()) as $key) {
    if (str_starts_with($key, 'Kitsune\\') || str_starts_with($key, 'kitsune.')) {
        $keys[] = $key;
    }
}
foreach (['kitsune.default_locale', 'kitsune.panel'] as $key) {
    if ($app->bound($key)) {
        $keys[] = $key;
    }
}
sort($keys);
echo json_encode(['routes' => $routes, 'keys' => array_values(array_unique($keys))],
    JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
PHP
}
snapshot > "$out/before.json"
trap 'php artisan route:clear; php artisan config:clear' EXIT
php artisan config:cache
php artisan route:cache
snapshot > "$out/cached.json"
php artisan route:clear
php artisan config:clear
trap - EXIT
snapshot > "$out/after.json"
status=0
diff -u "$out/before.json" "$out/cached.json" || status=1
diff -u "$out/before.json" "$out/after.json" || status=1
exit "$status"
)
```

The console boot covers matching binding and deferred service keys plus two
known instance keys. Check HTTP-only registrations, new
`instance()` calls, aliases, lifetimes and request-time registrations separately.
Compare all three middleware fields. A group can keep its name while its
members change order. That changes only the resolved list. A route can
also exclude middleware that the group does not yet contain. That change
appears only in the exclusions and can affect a later package upgrade.

Gathering middleware can instantiate controllers. The resolved list shows
the router’s ordered stack after group expansion and exclusions. Review
global HTTP middleware and closure bodies separately, and exercise
authorization with real requests.

On [0c073b1a](https://github.com/adamgreenwell/kitsune/commit/0c073b1a1d3f456638d28209d0126f4140980de0),
all eight profiles kept the same route order, exclusions and resolved
middleware across the three cache states. Each Commerce profile had
54 routes with exclusions. Where the Site API was registered, all twelve
routes resolved Site selection before Site API authentication.

On [712ff09c](https://github.com/adamgreenwell/kitsune/commit/712ff09c152335adad166046a8ea79cf17538b96)
with Laravel 13.50.0 and Filament 5.12.7, the development skeleton had 76
routes. Commerce added 54 named routes and two unnamed catalogue routes.
Sanctum 4.5.0 added one framework route. Only Sanctum **and** the configured
staff provider together added the twelve unnamed Site API routes, six at
the root and six under a Site prefix. All eight profiles exposed the same
22 service keys. Treat these counts as review evidence for that build.

On [8f64eeb8](https://github.com/adamgreenwell/kitsune/commit/8f64eeb85c5f1f086ae5a8499b30a3a20ead4dd7),
we repeated all eight profiles with SQLite and sent requests through Laravel’s
HTTP kernel before caching, after caching and after clearing both caches.
The route order, middleware and service keys stayed the same within each profile.
With Sanctum and the staff provider configured, all six API operations returned
JSON 401 to anonymous requests at the root, a one-segment prefix and a nested prefix.
Without either prerequisite, the public fallback could return HTML 200 for the
same prefixed schema URL. [Check activation](api-tokens.md#verify-activation-before-issuing-a-token)
before testing a token.

With and without Commerce, a token limited to viewing articles listed only
the article type. Reusing the schema ETag returned 304 on the issuing Site,
401 on a sibling Site and 401 in another Org. After revocation the issuing
Site also returned 401. These checks used synthetic staff accounts on PHP 8.6.0,
Laravel 13.50.0 and, where installed, Sanctum 4.5.0.

Keep the documented Site API paths and methods in the HTTP review. Leave
generated names, Commerce route names and panel navigation names internal.
Review `BlueprintRegistrar::register()` for boot-time use independently of
its underlying registry. A container key alone confers no compatibility
promise.

### Verify the selected exports

At the freeze, bind each selected export to its retained consumer probe and verify
the exact candidate installation. Admit the child changes that supply these
boundaries, review the first-party replacements, and qualify the combined packages.
The [compatibility checker](extension-compatibility.md) compares that published
inventory and retained consumer bytes for subsequent releases.
