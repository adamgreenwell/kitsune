# Site API tokens

Kitsune's v1.1 product API uses bearer credentials bound to a single Site and a staff account. The
credential carries explicit entry-type abilities such as `entry.article.view`. Each request also
requires the account's current permission, Org and Site membership, and an enabled entry type.

## Enable token access

Install Laravel Sanctum 4.5 or later in the 4.x series in the host application. Run the normal schema
migrations before applying the optional token migration. In a Composer-managed Kitsune skeleton, use:

```sh
composer require 'laravel/sanctum:^4.5'
php artisan migrate --path=database/api-migrations
```

An unpacked self-host runtime bundle has Composer references to sibling package
sources. If preparing a bundle with Sanctum, place the `packages/` directory
from the bundle's exact source commit beside the unpacked application directory
before running the Composer command. Use a new unpacked candidate so the installed
release remains reproducible. The [runtime build guide](release-artifacts.md#build-the-self-host-runtime-archive)
describes the source commit recorded by the builder.

Set `api.staff_provider` in the host's `config/kitsune.php`. A fresh skeleton uses Laravel's
default `users` provider and may have no `config/` directory. Create the directory with
`mkdir -p config` if needed. For a new file, use the following contents.

```php
<?php

return [
    'api' => [
        'staff_provider' => 'users',
    ],
];
```

If the file already exists, merge the setting into the existing array. On a customized host,
choose the provider from `auth.providers` whose staff table owns both membership pivots.
The migration supports the skeleton membership layout and host staff models using
integer, ULID or UUID identifiers with matching membership column types. A host with different
membership tables must supply the equivalent foreign keys.

The v1.1 skeleton registers the generated content routes when Sanctum and the staff provider
are configured. On an existing skeleton install, bring the `SiteApiRoutes` import and
`withRouting(..., then: ...)` registration into the host's `bootstrap/app.php` if its copied
bootstrap predates the feature. Preserve any other routing callbacks in that file. The content
routes run outside the session-backed web group and use the `kitsune-site-api` bearer guard. Send
requests to the Site's canonical host and include its full path prefix. If the host caches its
routes or configuration, rebuild those caches after changing the API setup.

A host that uses Sanctum only for Kitsune may set `sanctum.routes` to `false` to omit Sanctum's SPA
cookie route.

## Verify activation before issuing a token

After rebuilding any caches, check the application routes.

```sh
php artisan route:list --path=api/v1/schema
```

Look for both `api/v1/schema` and `{apiSite}/api/v1/schema` pointing to
`ContentSchemaController`. If either is missing, check the Sanctum install, the provider
setting and the routing callback above.

Next, send an anonymous GET to the selected Site. Replace the example URL with its canonical
address, including the full Site prefix. Leave out the prefix for a Site at the host root.

```sh
curl -i -H 'Accept: application/json' https://example.test/news/fr/api/v1/schema
```

Expect HTTP 401 with a JSON response. When the API routes are absent, the public fallback
can answer a prefixed request with HTTP 200 and an HTML page. A successful status alone
does not confirm API access. After issuing a token, repeat the request with authorization
and check the [schema response](#discover-a-sites-fields).

## Issue and revoke

Run issuance from a private operator terminal. Replace the example Org, Site handle and staff ID
with the actual values. Repeat `--ability` for each permission needed by the client.

```sh
php artisan kitsune:api-token issue --org=example --site=magazine --actor=42 \
  --name=publisher --ability=entry.article.view --ability=entry.article.create --days=30
```

The command prints the bearer credential once. The number before the pipe is the token ID. Store the
full credential in the client's secret manager and send it in the `Authorization: Bearer …` header
over HTTPS and request JSON with `Accept: application/json`. Use a lifetime from 1 to 365 days. The command defaults to 30 days.

```sh
php artisan kitsune:api-token revoke --org=example --site=magazine --id=7
```

Revocation applies on the next request. Removing the account's membership in the Site or Org deletes
its affected credentials permanently. Adding that membership back requires a new credential. A role
change takes effect on the next request, and disabling an entry type makes its operations unavailable
for that Site. Missing, expired or revoked credentials return 401. Type and record endpoints
return 404 when their required entry-type ability or current staff permission is missing. A request
that passes the initial type check and also needs the publish ability returns 403 if that ability
or permission is missing.

## Discover a Site's fields

Send a GET request to `/api/v1/schema` under the Site's canonical URL, including its full path prefix
when it has one. Include the bearer header and request JSON. The response's `data` list contains the
entry types for which the token and account allow viewing or editing. Each type includes its handle
and a JSON Schema object for configured field values. The response includes required fields, choice
keys, and configured item and length bounds. The response is private and varies by authorization.
A private client can retain it and send its `ETag` with `If-None-Match` on a later GET or HEAD.
Kitsune authenticates the request and regenerates the schema with current Site settings, permissions
and field definitions. It returns 304 when that authorized representation and token are unchanged.
Keep schema responses out of shared caches. Entry responses keep their existing no-store policy.

## Read entries

- `GET /api/v1/entries/{type}` returns an entry list in ascending ID order. Pass `limit` from 1 to
  100, with a default of 25. When `pagination.next_after` has an ID, send it as `after` to fetch
  the next page. A null value ends the list.
- `GET /api/v1/entries/{type}/{id}` returns one entry. Each entry includes its ID, type, title,
  slug, status, and configured field values. Relation lists retain their authored order and include
  only readable targets. A row pin is the existing integer entry ID. A group link is an object such
  as `{"group":"a5773ed2-5df9-4ffe-92d8-cf2f51de66f2","entry":42}`, where `entry` identifies
  the readable member on the token's Site. Links without a readable member on that Site are omitted.

Unreadable types or entries return 404. Invalid pagination arguments return 422 with field error
messages. The same Site and token requirements apply to both operations.


## Create and update entries

- `POST /api/v1/entries/{type}` requires the type's create ability and returns 201 with
  `data.id`. Send a title and the required values listed in the `create` schema from discovery.
- `PATCH /api/v1/entries/{type}/{id}` requires the type's update ability. It returns 200 with
  `data.id`. The `update` schema accepts just the fields to change. An omitted relation preserves its stored links.

Send a JSON object. The top-level keys are `title`, `slug`, `status` and `values`. A configured slug
field belongs in `values` under its handle. Otherwise `slug` accepts lowercase letters, digits
and single hyphens between segments. New entries start as drafts unless the request supplies another
status. Setting a draft or archived entry to `published` also requires the type's publish ability.

A supplied relation list replaces the field. An integer pins an exact entry. An object such as
`{"entry":42}` follows a translation group when the target has one, and pins other entries.
Set `mode` to `"pin"` to pin a translated entry, or `"follow"` to require a translation group.
A new target must be readable to the token on its Site. You can send back a `{"group":"…","entry":42}`
object from the read response to retain an existing group link on that field. The group identifies
what is retained even if its eligible entry has changed. A write that fails relation validation
leaves the entry and its history unchanged.

Invalid field values return 422. A missing publish ability returns 403. A storage conflict
returns 409. Entry writes return 415 for a request without a JSON content type and 400 for
malformed JSON.

## Upload media

Send `POST /api/v1/media/{type}` with a multipart `file` and an optional `title`. The token and
staff account need both create and publish abilities for the enabled media type. Discovery lists
the accepted extensions and intake size limits in `media_upload`. PHP or the web server can
impose a lower upload limit.

Uploads use the existing intake rules and stay private on the token's Site. Media sharing and
public delivery use their existing admin controls. A successful upload returns 201 with
`data.id`. A refused file returns 422. Requests that supply JSON instead of a multipart form
return 415.
