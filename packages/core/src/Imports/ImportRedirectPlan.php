<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use DomainException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use Kitsune\Core\Http\SiteAddressResolver;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Models\SiteEntryRedirect;
use Kitsune\Core\Readers\ReaderLinks;
use Kitsune\Core\Themes\PublicEntryPaths;
use Kitsune\Core\Themes\PublicEntryRedirects;
use stdClass;

/**
 * @internal Generates an operator report after draft import.
 *
 * @phpstan-type Target array{entry_id:int, type:string, slug:?string, state:string, fingerprint:string}
 */
final readonly class ImportRedirectPlan
{
    public function __construct(
        private ImportJournal $journal,
        private PublicEntryPaths $paths,
        private PublicEntryRedirects $redirects,
        private SiteAddressResolver $siteAddresses,
    ) {}

    public static function digest(string $report): string
    {
        $digest = hash_init('sha256');
        hash_update($digest, "kitsune.import-redirects.v1\0");
        hash_update($digest, $report);

        return hash_final($digest);
    }

    public static function reviewedDigest(Site $site, string $report): string
    {
        try {
            $reviewed = json_decode($report, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The redirect report is not valid JSON. Save a new redirect preview.', previous: $failure);
        }
        if (! $reviewed instanceof stdClass || ($reviewed->org_id ?? null) !== $site->org_id
            || ($reviewed->site_id ?? null) !== $site->id || ($reviewed->version ?? null) !== 1) {
            throw new DomainException('The redirect report does not belong to the selected Org and Site.');
        }

        $envelope = get_object_vars($reviewed);
        if (array_keys($envelope) !== ['version', 'org_id', 'site_id', 'source_key', 'approved_import', 'inventory_sha256', 'source_blog', 'entry_route', 'rows']
            || ! is_string($reviewed->source_key) || ! ImportPlan::validKey($reviewed->source_key)
            || ! is_string($reviewed->approved_import) || preg_match('/^[0-9a-f]{64}$/D', $reviewed->approved_import) !== 1
            || ! is_string($reviewed->inventory_sha256) || preg_match('/^[0-9a-f]{64}$/D', $reviewed->inventory_sha256) !== 1
            || ! is_string($reviewed->source_blog) || ! is_string($reviewed->entry_route) || $reviewed->entry_route === ''
            || ! is_array($reviewed->rows) || ! array_is_list($reviewed->rows)) {
            throw new InvalidArgumentException('The redirect report envelope is invalid. Save a new redirect preview.');
        }
        foreach ($reviewed->rows as $row) {
            if (! $row instanceof stdClass || array_keys(get_object_vars($row)) !== [
                'identity_basis', 'source_type', 'source_id', 'old_url', 'old_address', 'destination', 'disposition', 'findings',
                'former_path', 'former_type', 'former_slug', 'target_path', 'host_route',
            ] || ! is_array($row->findings) || ! array_is_list($row->findings)) {
                throw new InvalidArgumentException('The redirect report contains an invalid row. Save a new redirect preview.');
            }
        }
        if (self::encodeReport($envelope) !== $report) {
            throw new InvalidArgumentException('The redirect report is outside its canonical byte format. Save a new redirect preview.');
        }

        return self::digest($report);
    }

    public function preview(Site $site, string $approvedReport, string $approval, ?string $inventory, string $entryRoute): string
    {
        return self::encodeReport($this->report($site, $approvedReport, $approval, $inventory, $entryRoute, lock: false));
    }

    /** @return list<int> */
    public function apply(
        Site $site, string $approvedReport, string $approval, ?string $inventory, string $entryRoute, string $reviewed, string $redirectApproval,
    ): array {
        if (! hash_equals(self::digest($reviewed), $redirectApproval)) {
            throw new DomainException('The redirect approval does not match the reviewed report.');
        }

        // The existing approval binds the exact bytes, so the transaction only needs the digest.
        unset($reviewed);

        return $site->getConnection()->transaction(function () use ($site, $approvedReport, $approval, $inventory, $entryRoute, $redirectApproval): array {
            $destination = Site::query()->where('org_id', $site->org_id)->whereKey($site->id)->lockForUpdate()->first();
            if ($destination === null) {
                throw new DomainException('The redirect destination Site is unavailable.');
            }

            $current = $this->report($destination, $approvedReport, $approval, $inventory, $entryRoute, lock: true);
            if (! hash_equals($redirectApproval, self::digest(self::encodeReport($current)))) {
                throw new DomainException('The former addresses or destinations changed. Review a new redirect report.');
            }

            $ids = [];
            foreach ($current['rows'] as $row) {
                if ($row['disposition'] !== 'candidate') {
                    continue;
                }

                $entry = Entry::query()->where('org_id', $destination->org_id)->where('site_id', $destination->id)
                    ->findOrFail($row['destination']['entry_id']);
                $type = $row['former_type'];
                $slug = $row['former_slug'];
                if (PublicEntryPaths::path($destination, $type, $slug) !== $row['former_path']) {
                    throw new DomainException('The former path changed. Review a new redirect report.');
                }
                $request = Request::create($row['old_address']['origin']);
                $ids[] = $this->redirects->record($request, $destination, $entry, $type, $slug, $entryRoute)->id;
            }

            return $ids;
        }, attempts: 3);
    }

    /** @return array{version: int, org_id: int, site_id: int, source_key: string, approved_import: string, inventory_sha256: string, source_blog: string, entry_route: string, rows: list<array<string, mixed>>} */
    private function report(Site $site, string $approvedReport, string $approval, ?string $inventory, string $entryRoute, bool $lock): array
    {
        $plan = ImportPlan::restore($approvedReport);
        if ($plan->orgId !== $site->org_id || $plan->siteId !== $site->id) {
            throw new DomainException('The import approval belongs to a different Org or Site.');
        }
        $receipts = $this->journal->completedDraftIds($plan, $approval);

        $identityBasis = $inventory === null ? 'source-observed' : 'inventory-asserted';
        $inventory ??= self::sourceInventory($plan);
        $sourceKey = $plan->sourceKey;
        $sourceAddress = $plan->sourceAddress;
        // Redirect review needs the approved identities and URLs, not the decoded draft actions.
        unset($plan);

        try {
            $input = ImportJson::decode($inventory, depth: 32);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The redirect inventory must be valid JSON with unique object keys.', previous: $failure);
        }

        if (! $input instanceof stdClass || array_diff(array_keys(get_object_vars($input)), ['source_key', 'source_blog', 'addresses']) !== []
            || ($input->source_key ?? null) !== $sourceKey || ! is_string($input->source_blog ?? null)
            || ! is_array($input->addresses ?? null) || ! array_is_list($input->addresses)) {
            throw new InvalidArgumentException('Supply a redirect inventory for the completed import source.');
        }
        $blog = self::address($input->source_blog);
        $confirmed = $sourceAddress === null ? null : self::address($sourceAddress);
        if ($blog === null || $confirmed === null || $blog['origin'] !== $confirmed['origin'] || $blog['path'] !== $confirmed['path'] || $blog['query'] !== null || $blog['fragment'] !== null) {
            throw new InvalidArgumentException('Supply the confirmed source blog URL in the redirect inventory.');
        }

        $inventoryDigest = hash('sha256', $inventory);
        $sourceBlog = $input->source_blog;
        unset($inventory);

        $destinations = $this->destinations($site, array_values($receipts), $lock);
        $origin = ReaderLinks::origin($site) ?? ($site->canonical_host === '' ? config('app.url') : null);
        $request = is_string($origin) && self::address($origin) !== null ? Request::create($origin) : null;
        $rows = [];
        $keys = [];
        $handoffKeys = [];
        $handoffPaths = [];
        foreach ($input->addresses as $row) {
            if (! $row instanceof stdClass || array_diff(array_keys(get_object_vars($row)), ['source_type', 'source_id', 'url']) !== []
                || ! is_string($row->source_type ?? null) || ! is_string($row->source_id ?? null) || ! is_string($row->url ?? null)) {
                throw new InvalidArgumentException('Each redirect inventory row requires a source type, source ID and old URL.');
            }

            $entryId = $receipts[DraftRelations::identity($row->source_type, $row->source_id)] ?? null;
            $destination = $entryId === null ? null : ($destinations[$entryId] ?? null);
            $address = self::address($row->url);
            $result = $this->evaluate($address, $blog, $site, $destination['target'] ?? null, $destination['supported'] ?? false, $request, $entryRoute, $lock);
            if ($result['former_path'] !== null) {
                $keys[$result['former_path']][] = count($rows);
            }
            if ($address !== null && $address['fragment'] === null) {
                $handoffKeys[$address['origin'].$address['path'].'?'.($address['query'] ?? '')][] = count($rows);
            }
            $flatObservedPath = $identityBasis === 'source-observed' && $blog['path'] === ''
                && $address !== null && self::isFlatPermalink($address);
            $hostRoute = $request === null ? null : self::hostRoute(
                $address, $blog['path'], $row->source_type, $row->source_id, $result, $request->getSchemeAndHttpHost(),
                $flatObservedPath,
            );
            if ($hostRoute !== null && $address !== null) {
                $handoffPaths[count($rows)] = ['path' => $address['path'], 'flat_observed' => $flatObservedPath];
            }
            $rows[] = [
                'identity_basis' => $identityBasis,
                'source_type' => $row->source_type,
                'source_id' => $row->source_id,
                'old_url' => $row->url,
                'old_address' => $address,
                'destination' => $destination['target'] ?? null,
                ...$result,
                'host_route' => $hostRoute,
            ];
        }
        unset($input, $receipts, $destinations);

        foreach ($keys as $positions) {
            if (count($positions) === 1) {
                continue;
            }
            foreach ($positions as $position) {
                $rows[$position]['disposition'] = 'held';
                $rows[$position]['findings'][] = 'duplicate-former-address';
            }
        }

        foreach ($handoffKeys as $positions) {
            if (count($positions) > 1) {
                foreach ($positions as $position) {
                    if ($rows[$position]['host_route'] !== null) {
                        $rows[$position]['findings'][] = 'duplicate-old-request';
                        $rows[$position]['host_route'] = null;
                        unset($handoffPaths[$position]);
                    }
                }
            }
        }

        unset($keys, $handoffKeys);

        if ($handoffPaths !== []) {
            $formerRequest = Request::create($blog['origin']);
            $formerHost = $formerRequest->getHost();
            $knownHost = Site::requestHost($formerHost) === Site::requestHost($request?->getHost() ?? '')
                || $this->siteAddresses->hasNamedClaim($formerHost);
            $owners = $this->siteAddresses->resolvePaths($formerHost, array_column($handoffPaths, 'path'));
            foreach (array_combine(array_keys($handoffPaths), $owners) as $position => $owner) {
                $handoff = $handoffPaths[$position];
                $boundEntryRoute = $knownHost ? null : $this->paths->boundHostRouteUses(
                    $formerRequest, $handoff['path'], $entryRoute,
                );
                // A bound route also makes a hostless Site claim reachable on an external host.
                $claimedSitePath = $owner !== null
                    && ($owner->id !== $site->id || ($handoff['flat_observed'] && $owner->path_prefix === $handoff['path']))
                    && ($owner->canonical_host !== '' || $knownHost || $boundEntryRoute !== null);
                if ($claimedSitePath
                    || ($knownHost && ! $this->paths->routesThrough($formerRequest, $handoff['path'], $entryRoute))
                    || $boundEntryRoute === false) {
                    $rows[$position]['findings'][] = 'former-address-not-owned';
                    $rows[$position]['host_route'] = null;
                }
            }
        }

        unset($handoffPaths, $owners);

        return [
            'version' => 1,
            'org_id' => $site->org_id, 'site_id' => $site->id, 'source_key' => $sourceKey,
            'approved_import' => $approval, 'inventory_sha256' => $inventoryDigest,
            'source_blog' => $sourceBlog, 'entry_route' => $entryRoute,
            'rows' => $rows,
        ];
    }

    /** @param array<string, mixed> $report */
    private static function encodeReport(array $report): string
    {
        return json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sourceInventory(ImportPlan $plan): string
    {
        $addresses = $plan->sourceReview->formerAddresses ?? null;
        if ($addresses === null || ! in_array('former_addresses', $plan->coverage ?? [], true)) {
            throw new InvalidArgumentException('Supply a redirect inventory or approve a draft report with complete former-address observations.');
        }
        if ($plan->sourceAddress === null) {
            throw new InvalidArgumentException('The former-address observations require a confirmed source URL.');
        }

        return json_encode([
            'source_key' => $plan->sourceKey, 'source_blog' => $plan->sourceAddress, 'addresses' => $addresses,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  list<int>  $entryIds
     * @return array<int, array{target: Target, supported: bool}>
     */
    private function destinations(Site $site, array $entryIds, bool $lock): array
    {
        // Keep the same ascending destination lock order while limiting hydrated models.
        $entryIds = array_unique($entryIds);
        sort($entryIds, SORT_NUMERIC);
        $destinations = [];
        foreach (array_chunk($entryIds, 500) as $batch) {
            $query = Entry::query()->useWritePdo()->where('org_id', $site->org_id)->where('site_id', $site->id)
                ->whereKey($batch)->orderBy('id');
            if ($lock) {
                $query->lockForUpdate();
            }
            foreach ($query->get() as $entry) {
                $destinations[$entry->id] = [
                    'target' => [
                        'entry_id' => $entry->id, 'type' => $entry->type_handle, 'slug' => $entry->slug, 'state' => $entry->status,
                        'fingerprint' => hash('sha256', json_encode($entry->getRawOriginal(), JSON_THROW_ON_ERROR)),
                    ],
                    'supported' => $entry->status === 'published' && $this->redirects->supports($entry, $site),
                ];
            }
        }

        return $destinations;
    }

    /**
     * @param  array{origin: string, path: string, request_uri: string, query: ?string, fragment: ?string}|null  $address
     * @param  array{origin: string, path: string, request_uri: string, query: ?string, fragment: ?string}  $blog
     * @param  Target|null  $target
     * @return array{disposition: string, findings: list<string>, former_path: ?string, former_type: ?string, former_slug: ?string, target_path: ?string}
     */
    private function evaluate(?array $address, array $blog, Site $site, ?array $target, bool $supported, ?Request $request, string $entryRoute, bool $lock): array
    {
        $findings = [];
        $formerPath = $formerType = $formerSlug = null;
        $canonical = ($target['slug'] ?? null) === null ? null : PublicEntryPaths::path($site, $target['type'], $target['slug']);
        if ($address === null) {
            $findings[] = 'invalid-old-url';
        } else {
            if ($address['origin'] !== $blog['origin']) {
                $findings[] = 'outside-source-origin';
            }
            if (! str_starts_with($address['path'].'/', $blog['path'].'/')) {
                $findings[] = 'outside-source-blog-path';
            }
            if ($request === null || $request->getSchemeAndHttpHost() !== $address['origin']) {
                $findings[] = 'old-origin-needs-host-routing';
            }
            $segments = explode('/', ltrim(substr($address['path'], strlen($blog['path'])), '/'));
            if ($address['query'] !== null || $address['fragment'] !== null || count($segments) !== 2
                || ! PublicEntryPaths::validType($segments[0]) || ! PublicEntryPaths::validSlug($segments[1])) {
                $findings[] = 'unsupported-former-address';
            } elseif ($findings === []) {
                [$formerType, $formerSlug] = $segments;
                $formerPath = PublicEntryPaths::path($site, $formerType, $formerSlug);
                if ($formerPath !== $address['path']) {
                    $findings[] = 'old-path-needs-host-routing';
                    $formerPath = $formerType = $formerSlug = null;
                } elseif ($request !== null && ! $this->paths->ownsPath($request, $site, $formerPath, $entryRoute)) {
                    $findings[] = 'former-address-not-owned';
                } elseif ($formerPath !== $canonical) {
                    $entries = Entry::query()->useWritePdo()->where('org_id', $site->org_id)->where('site_id', $site->id)
                        ->ofType($formerType)->where('slug', $formerSlug)->published();
                    $redirects = SiteEntryRedirect::query()->useWritePdo()->where('org_id', $site->org_id)->where('site_id', $site->id)
                        ->where('source_key', SiteEntryRedirect::sourceKey($formerType, $formerSlug));
                    if ($lock) {
                        $entries->lockForUpdate();
                        $redirects->lockForUpdate();
                    }
                    $occupied = $entries->first(['slug', 'type_handle']);
                    $previous = $redirects->first(['target_entry_id']);
                    if ($occupied?->slug === $segments[1] && $occupied->type_handle === $segments[0]) {
                        $findings[] = 'former-address-is-a-published-entry';
                    }
                    if ($previous !== null && $previous->target_entry_id !== ($target['entry_id'] ?? null)) {
                        $findings[] = 'former-address-has-another-target';
                    }
                }
            }
        }
        if ($target === null) {
            $findings[] = 'destination-mapping-missing';
        } elseif ($target['state'] !== 'published') {
            $findings[] = 'destination-unpublished';
        } elseif (! $supported || $canonical === null || $request === null
            || ! $this->paths->ownsPath($request, $site, $canonical, $entryRoute)) {
            $findings[] = 'destination-not-routable';
        }

        return [
            'disposition' => $findings !== [] ? 'held' : ($formerPath === $canonical ? 'no-op' : 'candidate'),
            'findings' => $findings, 'former_path' => $formerPath, 'former_type' => $formerType, 'former_slug' => $formerSlug, 'target_path' => $canonical,
        ];
    }

    /**
     * @param  array{origin: string, path: string, request_uri: string, query: ?string, fragment: ?string}|null  $address
     * @param  array{disposition: string, findings: list<string>, former_path: ?string, former_type: ?string, former_slug: ?string, target_path: ?string}  $row
     * @return array{origin: string, request_uri: string, location: string}|null
     */
    private static function hostRoute(
        ?array $address, string $blogPath, string $sourceType, string $sourceId, array $row, string $destinationOrigin, bool $flatObservedPath,
    ): ?array {
        if ($address === null || $address['fragment'] !== null || $row['disposition'] !== 'held' || $row['target_path'] === null
            || array_diff($row['findings'], ['unsupported-former-address', 'old-origin-needs-host-routing', 'old-path-needs-host-routing']) !== []) {
            return null;
        }

        if (in_array('unsupported-former-address', $row['findings'], true)) {
            $relative = ltrim(substr($address['path'], strlen($blogPath)), '/');
            $dated = $address['query'] === null && preg_match('/^[0-9]{4}\/[0-9]{2}(?:\/[0-9]{2})?\/[a-z0-9]+(?:-[a-z0-9]+)*$/D', $relative) === 1;
            $byId = $address['path'] === $blogPath && preg_match('/^[1-9][0-9]{0,63}$/D', $sourceId) === 1
                && match (true) {
                    $address['query'] === 'p='.$sourceId => true,
                    $sourceType === 'page' => $address['query'] === 'page_id='.$sourceId,
                    $sourceType === 'post', $sourceType === 'attachment' => false,
                    default => preg_match('/^[a-z0-9_-]{1,20}$/D', $sourceType) === 1
                        && $address['query'] === 'post_type='.$sourceType.'&p='.$sourceId,
                };
            if (! $dated && ! $flatObservedPath && ! $byId) {
                return null;
            }
        }

        return [
            'origin' => $address['origin'],
            'request_uri' => $address['request_uri'],
            'location' => $destinationOrigin.$row['target_path'],
        ];
    }

    /** @param array{path: string, request_uri: string, query: ?string} $address */
    private static function isFlatPermalink(array $address): bool
    {
        $path = $address['path'];

        return $address['query'] === null && strlen($path) <= 256
            && in_array($address['request_uri'], [$path, $path.'/'], true)
            && preg_match('~^/[a-z0-9]+(?:-[a-z0-9]+)*$~D', $path) === 1;
    }

    /** @return array{origin: string, path: string, request_uri: string, query: ?string, fragment: ?string}|null */
    private static function address(string $url): ?array
    {
        $parts = parse_url($url);
        if ($parts === false || preg_match('/[\x00-\x20\\\\]/', $url) === 1
            || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $origin = $scheme.'://'.strtolower($parts['host']);
        if ($port !== null && $port !== ($scheme === 'https' ? 443 : 80)) {
            $origin .= ':'.$port;
        }

        $path = $parts['path'] ?? '/';
        $query = $parts['query'] ?? null;

        return [
            'origin' => $origin, 'path' => rtrim($path, '/'),
            'request_uri' => $path.($query === null ? '' : '?'.$query), 'query' => $query, 'fragment' => $parts['fragment'] ?? null,
        ];
    }
}
