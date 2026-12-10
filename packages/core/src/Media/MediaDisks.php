<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Media;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\ReadThroughFilesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The disks core defines for itself — ADR-042 decisions 4 and 4a.
 *
 * @internal
 *
 * ⚠️ NEVER SERVED, AND THAT IS THE WHOLE REASON THIS EXISTS. ADR-041 sent private files to Laravel's `local`,
 * which the framework's shipped configuration marks `serve => true`: it registers signed `GET` and `PUT` routes at
 * `storage/{path}`, so any `temporaryUrl()` minted on it is a bearer URL that skips `EntryPolicy` and outlives the
 * row it was minted for. A disk with `serve` off has no web route at all, signed or not, and the only way to its
 * bytes is the panel route that authorises first. That removes the hole at its root rather than policing every
 * caller that might mint one.
 *
 * ⚠️ OUTSIDE `local`'S ROOT, NOT A FOLDER INSIDE IT. `local` is rooted at `storage/app/private`, and a disk nested
 * under a served one is served by it: `storage.local` would sign a URL for a path in the nested folder as readily
 * as for anything else under its root. The skeleton ignores `storage/app/kitsune` in git, as it ignores
 * `storage/app/private`, so a site kept in version control does not commit its private files.
 *
 * ⚠️ DEFINED UNCONDITIONALLY, OVER ANY DISK A HOST GAVE THE SAME NAME. The name is core's, and the promise made
 * about it — no route serves it — is only true while core decides its definition. A host that wants private media
 * somewhere else points `kitsune.media.disks.private` at a disk of its own, and answers for that disk's serving.
 */
final class MediaDisks
{
    /** Where private media lives unless a host points `kitsune.media.disks.private` elsewhere. */
    public const PRIVATE = 'kitsune-private';

    /**
     * Where Livewire stages an upload before anything has accepted it — ADR-042 decision 4.
     *
     * ⚠️ A SIBLING OF `kitsune/private`, NEVER ITS PARENT. `MediaStaging::sweep()` deletes everything on this disk
     * by age, so a root that contained the private disk — or `storage/app/kitsune` itself, whose `.gitignore` keeps
     * private files out of version control — would put stored media inside the sweep. `MediaDisksTest` holds every
     * local root apart from this one in both directions.
     *
     * ⚠️ AND LOCAL, WHICH IS A SECURITY PROPERTY RATHER THAN A DEFAULT. On a disk whose driver is `s3`, Livewire
     * presigns a PUT straight to the bucket, and the endpoint's middleware and rules never run at all.
     */
    public const INTAKE = 'kitsune-intake';

    /** Written into `filesystems.disks` from `register()`, so `config:cache` captures it and a boot finds it. */
    public static function define(Repository $config): void
    {
        $config->set('filesystems.disks.'.self::PRIVATE, [
            'driver' => 'local',
            'root' => storage_path('app/kitsune/private'),
            'serve' => false,
            /*
             * `false`, as Laravel's own `local` has it: `MediaLibrary::write()` reads a failed write from
             * `writeStream()` returning false, and `MediaDisposal` reports a refused delete rather than throwing.
             */
            'throw' => false,
            'report' => false,
        ]);

        $config->set('filesystems.disks.'.self::INTAKE, [
            'driver' => 'local',
            'root' => storage_path('app/kitsune/intake'),
            'serve' => false,
            /*
             * `false`, as `PRIVATE` has it and for a reason of Livewire's: it reads a staged file's original name
             * from a sidecar, and with `throw` on, a sidecar the sweep has already removed would be an exception
             * where Livewire expects an empty answer.
             */
            'throw' => false,
            'report' => false,
        ]);
    }

    /**
     * Refuse a boot in which either of core's disk names no longer holds core's definition — Codex, #152.
     *
     * ⚠️ `define()` WRITES THE NAMES, AND A LATER PROVIDER CAN WRITE THEM AGAIN. Core registers before the host's own
     * providers, so a host's `register()` or `boot()` can replace either definition after core has written it — and
     * every promise made about these disks is about the definition. Redefined as `s3`, Livewire presigns a PUT to the
     * bucket past the endpoint's gate and rule; redefined as a served local disk, Laravel routes it at `storage/{path}`.
     * So once every provider has booted, each name must still be local, unserved and rooted where core put it.
     *
     * ⚠️ AND EVERY OTHER KEY AS CORE WROTE IT — Codex, #152. The first version checked those three, so `throw` switched on
     * passed as intact, and Livewire's read of a sidecar the sweep removed, `MediaLibrary::write()` and `MediaDisposal`
     * all expect a failure answered as `false`. `links`, `lock` and `permissions` change behaviour as much. Naming the
     * keys that matter would leave the next one to be found, so the definition is compared whole: every key core wrote,
     * and none added, the root as the filesystem resolves it.
     *
     * @throws RuntimeException naming the disk and the keys that changed — never their values, which on an object store
     *                          would be its credentials
     */
    public static function refuseRedefinition(Repository $config): void
    {
        $core = new ConfigRepository;
        self::define($core);

        foreach ([self::PRIVATE, self::INTAKE] as $name) {
            /** @var array<string, mixed> $written */
            $written = $core->get("filesystems.disks.{$name}");
            $changed = self::changedKeys($written, $config->get("filesystems.disks.{$name}"));

            if ($changed !== []) {
                throw new RuntimeException(sprintf(
                    'Refusing to boot: the [%s] disk is core\'s — local, never served, rooted at [%s], answering a failure '
                    .'with false (ADR-042 decisions 4 and 4a) — and something after core\'s provider changed its [%s]. '
                    .'Leave the name to core: private media goes elsewhere by pointing `kitsune.media.disks.private` at a '
                    .'disk of your own, and the intake has no alternative.',
                    $name,
                    (string) $written['root'],
                    implode(', ', $changed),
                ));
            }
        }
    }

    /**
     * The keys in which a disk's definition differs from the one core wrote: each changed, missing or added — all of
     * them, when it is no definition at all. A key set to null is one left out, as Laravel reads both; the root is
     * compared as the filesystem resolves it.
     *
     * @param  array<string, mixed>  $written
     * @return list<string>
     */
    private static function changedKeys(array $written, mixed $disk): array
    {
        if (! is_array($disk)) {
            return array_keys($written);
        }

        $changed = [];

        foreach (array_keys($written + $disk) as $key) {
            $same = $key === 'root'
                ? is_string($disk['root'] ?? null) && self::normalised($disk['root']) === self::normalised((string) $written['root'])
                : ($disk[$key] ?? null) === ($written[$key] ?? null);

            if (! $same) {
                $changed[] = (string) $key;
            }
        }

        return $changed;
    }

    /**
     * Refuse a configuration in which another disk or a public link reaches into core's, or core's reaches into it.
     *
     * ⚠️ THE NAMES ARE CORE'S, AND THE ROOTS CAN STILL COLLIDE — Codex, #152. `define()` decides what the two names mean,
     * but not where the host's own disks are. Two overlaps break a promise made here, and both are refused:
     *
     * - core's root inside a disk that is served, or inside a directory a public link exposes — the "never served" disk
     *   is then served through the other one, signed or not;
     * - another disk's root, or a link's, inside core's — the intake sweep deletes everything on its disk by age, and a
     *   directory the web serves inside the private disk exposes whatever lands there.
     *
     * Core's root inside a disk that is neither served nor linked is allowed: Laravel 10 and earlier rooted `local` at
     * `storage/app`, and a disk nothing serves exposes nothing. That host's own code can still reach core's files
     * through it, which is the host's to govern.
     *
     * ⚠️ ONCE EVERY PROVIDER HAS BOOTED, AND IT THROWS. The configuration is final then; `config:cache` boots the
     * application before it exports, so `deploy/release.sh` stops on an overlap before a release goes live, as Laravel
     * stops on two served disks claiming one URL.
     *
     * @throws RuntimeException naming both sides and the fix
     */
    public static function refuseOverlaps(Repository $config): void
    {
        $reaches = [];

        foreach ((array) $config->get('filesystems.disks', []) as $name => $disk) {
            if (is_array($disk) && ($disk['driver'] ?? null) === 'local' && is_string($disk['root'] ?? null) && $disk['root'] !== '') {
                $reaches[] = [
                    'what' => "the [{$name}] disk",
                    'name' => (string) $name,
                    'root' => self::normalised($disk['root']),
                    'exposed' => (bool) ($disk['serve'] ?? false),
                ];
            }
        }

        foreach ((array) $config->get('filesystems.links', []) as $link => $target) {
            if (is_string($target) && $target !== '') {
                $reaches[] = ['what' => "the public link at [{$link}]", 'name' => null, 'root' => self::normalised($target), 'exposed' => true];
            }
        }

        foreach ([self::PRIVATE, self::INTAKE] as $core) {
            $own = array_values(array_filter($reaches, static fn (array $reach): bool => $reach['name'] === $core))[0] ?? null;

            if ($own === null) {
                continue;
            }

            foreach ($reaches as $other) {
                if ($other['name'] === $core) {
                    continue;
                }

                $inside = str_starts_with($own['root'], $other['root']);
                $holds = str_starts_with($other['root'], $own['root']);

                if (($inside && $other['exposed']) || $holds) {
                    throw new RuntimeException(sprintf(
                        'Refusing to boot: core\'s [%s] disk, rooted at [%s], %s %s at [%s]. Core\'s disks are never '
                        .'served, and the intake disk is swept by age (ADR-042 decision 4); give %s a root outside '
                        .'[%s], or move it so that it does not contain core\'s. If the configuration is cached, clear '
                        .'bootstrap/cache/config.php first.',
                        $core,
                        rtrim($own['root'], '/'),
                        $holds ? 'contains' : 'sits inside',
                        $other['what'],
                        rtrim($other['root'], '/'),
                        $other['what'],
                        rtrim($own['root'], '/'),
                    ));
                }
            }
        }
    }

    /** The disk a visibility is stored on, read from this configuration as `MediaLibrary::diskFor()` reads it. */
    public static function configured(Repository $config, string $visibility): string
    {
        $key = $visibility === 'public' ? 'public' : 'private';
        $disk = $config->get("kitsune.media.disks.{$key}");

        return is_string($disk) && $disk !== '' ? $disk : ($key === 'public' ? 'public' : self::PRIVATE);
    }

    /**
     * A disk's configuration as the framework builds it — through every `scoped` layer — ADR-042 decision 5.
     *
     * ⚠️ AS `FilesystemManager::createScopedDriver()` DOES IT: prefixes join from the base disk inward, the outermost
     * visibility set wins, and the url is the base disk's, since a scoped entry's own is never read. A local disk's root
     * is its root with the joined prefix under it; an object store's `prefix` is the key prefix its objects sit under —
     * its own `root`, then the joined prefix.
     *
     * @return array{driver: string, root: ?string, url: ?string, bucket: ?string, endpoint: ?string, host: ?string, prefix: string, visibility: ?string, serve: bool}
     */
    public static function resolved(Repository $config, string $disk): array
    {
        return self::resolvedEntry($config, $config->get("filesystems.disks.{$disk}"), $disk);
    }

    /**
     * `resolved()` of an entry — a disk's, or a `read-through` disk's half, which may be written inline.
     *
     * @return array{driver: string, root: ?string, url: ?string, bucket: ?string, endpoint: ?string, host: ?string, prefix: string, visibility: ?string, serve: bool}
     */
    private static function resolvedEntry(Repository $config, mixed $entry, string $disk): array
    {
        [$entry, $prefix, $visibility] = self::unscoped($config, $entry, $disk);

        if (! is_array($entry) || ! is_string($entry['driver'] ?? null)) {
            throw new RuntimeException(sprintf('Refusing to read the [%s] disk: it, or a disk it is scoped over, is not configured.', $disk));
        }

        $base = trim((string) ($entry['prefix'] ?? ''), '/');
        $prefix = trim($base === '' ? $prefix : ($prefix === '' ? $base : $base.'/'.$prefix), '/');
        $local = $entry['driver'] === 'local';

        /*
         * ⚠️ AN OBJECT STORE'S OWN `root` IS A KEY PREFIX INSIDE THE STORE, innermost — Laravel hands it to the adapter,
         * and wraps the disk's `prefix` and every scoped layer around that. Review found `root` left out: an S3 disk at
         * `root` 'site' and another at `prefix` 'site' in the same bucket are one place, and compared as two, so a
         * withdrawal took the file itself for its private copy and deleted it; while two disks with sibling roots
         * compared as one, and refused every trash.
         */
        $storeRoot = $local ? '' : trim((string) ($entry['root'] ?? ''), '/');
        $prefix = $storeRoot === '' ? $prefix : trim($storeRoot.($prefix === '' ? '' : '/'.$prefix), '/');

        return [
            'driver' => $entry['driver'],
            'root' => $local && is_string($entry['root'] ?? null) && $entry['root'] !== '' ? self::normalised(rtrim($entry['root'], '/').($prefix === '' ? '' : '/'.$prefix)) : null,
            'url' => is_string($entry['url'] ?? null) && $entry['url'] !== '' ? $entry['url'] : null,
            'bucket' => is_string($entry['bucket'] ?? $entry['container'] ?? null) ? ($entry['bucket'] ?? $entry['container']) : null,
            'endpoint' => is_string($entry['endpoint'] ?? null) ? $entry['endpoint'] : null,
            // An SFTP or FTP server's, which names the store as a bucket does an object store's (review of slice 5c).
            'host' => is_string($entry['host'] ?? null) ? $entry['host'] : null,
            'prefix' => $prefix,
            'visibility' => $visibility ?? (is_string($entry['visibility'] ?? null) ? $entry['visibility'] : null),
            'serve' => (bool) ($entry['serve'] ?? false),
        ];
    }

    /**
     * The entry under every `scoped` layer over a disk's entry, and what those layers add: their prefixes joined, the
     * outermost last, and the outermost visibility one sets — as `FilesystemManager::createScopedDriver()` builds them.
     *
     * @return array{0: mixed, 1: string, 2: ?string}
     */
    public static function unscoped(Repository $config, mixed $entry, string $disk): array
    {
        $prefix = '';
        $visibility = null;
        $seen = [];

        while (is_array($entry) && ($entry['driver'] ?? null) === 'scoped') {
            $parent = $entry['disk'] ?? null;

            if (is_string($parent) && (isset($seen[$parent]) || count($seen) >= 8)) {
                throw new RuntimeException(sprintf('Refusing to read the [%s] disk: its scoped disks form a cycle.', $disk));
            }

            $own = trim((string) ($entry['prefix'] ?? ''), '/');
            $prefix = $own === '' ? $prefix : ($prefix === '' ? $own : $own.'/'.$prefix);
            $visibility ??= is_string($entry['visibility'] ?? null) ? $entry['visibility'] : null;

            if (is_string($parent)) {
                $seen[$parent] = true;
            }

            $entry = is_string($parent) ? $config->get("filesystems.disks.{$parent}") : $parent;
        }

        return [$entry, $prefix, $visibility];
    }

    /**
     * Every disk the web may serve a file from without Kitsune in the way — ADR-042 decision 5.
     *
     * ⚠️ AS THE FRAMEWORK SERVES, NOT AS A NAME SUGGESTS. A disk is served when it has a url (a scoped disk inherits its
     * base disk's); when it is a local disk with `serve` on and public visibility, which Laravel's route answers with no
     * signature; or when its media directory meets the document root, a directory a public link exposes, or such a
     * disk's root. A local disk
     * served only to signatures is not, because Kitsune mints none (finding 4). An object store with no url that is
     * public by its own policy cannot be seen from here — a recorded limit; nor can a `read-through` disk a driver of the
     * host's own builds, with no url of its own and served only through a half, since only building it could say what
     * its halves are, and a disk nothing uses is not built to be asked (review of slice 5c). Core's private and intake disks, and the
     * configured private disk, are never listed: `refuseUnsafeMediaDisks()` refuses a private disk that is served.
     *
     * @return list<string>
     */
    public static function servedDisks(Repository $config): array
    {
        $public = self::configured($config, 'public');
        $private = self::configured($config, 'private');
        $served = [$public];

        foreach (array_keys((array) $config->get('filesystems.disks', [])) as $name) {
            $name = (string) $name;

            if (in_array($name, [$public, $private, self::PRIVATE, self::INTAKE], true)) {
                continue;
            }

            if (self::servedBy($config, $name)) {
                $served[] = $name;
            }
        }

        return $served;
    }

    /** Whether the web may serve this disk's files without Kitsune in the way — the rule `servedDisks()` states. */
    public static function servedBy(Repository $config, string $disk): bool
    {
        $entry = $config->get("filesystems.disks.{$disk}");

        if (! is_array($entry)) {
            return false;
        }

        // One Laravel never finishes building serves nothing, whatever url it carries (review of slice 5c).
        if (self::cycles($config, $disk)) {
            return false;
        }

        // A local disk served with `serve` and public visibility is found below: its own root is one of the web's.
        $resolved = self::resolved($config, $disk);
        if ($resolved['url'] !== null || self::declaresS3ReadAccess($config, $entry, $disk, $resolved['visibility'])) {
            return true;
        }

        /*
         * ⚠️ AND A `read-through` DISK WHERE ANY HALF IS — review of slice 5c. It answers `url()` from the half that holds
         * the file, and Laravel builds it with its primary's configuration: a half written inline with a url of its own
         * served the disk's files while nothing here said so. Of any other disk, the one place is the disk itself.
         */
        $webRoots = null;

        try {
            // Read by configuration: a disk nothing names or serves is not built to be asked (review of slice 5c).
            $places = self::places($config, $disk, false);
        } catch (RuntimeException) {
            // A half that is not configured, or halves that name each other: Laravel cannot build the disk, and the web
            // serves nothing through it — and a disk nothing uses must not stop every step that asks (review of 5c).
            return false;
        }

        foreach ($places as $place) {
            if ($place['resolved']['url'] !== null) {
                return true;
            }

            if ($place['resolved']['root'] === null) {
                continue;
            }

            $media = $place['resolved']['root'].self::joined($place['under'], 'media').'/';

            foreach ($webRoots ??= self::webRoots($config) as $web) {
                if (str_starts_with($media, $web) || str_starts_with($web, $media)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function declaresS3ReadAccess(Repository $config, mixed $entry, string $disk, ?string $visibility): bool
    {
        [$base] = self::unscoped($config, $entry, $disk);
        if (! is_array($base) || ($base['driver'] ?? null) !== 's3') {
            return false;
        }

        $options = is_array($base['options'] ?? null) ? $base['options'] : [];

        // The explicit ACL takes precedence over visibility in Flysystem's S3 adapter.
        $acl = $options['ACL'] ?? null;

        return ($acl === null
            ? $visibility === 'public'
            : in_array($acl, ['public-read', 'public-read-write', 'authenticated-read'], true))
            || isset($options['GrantRead']) || isset($options['GrantFullControl']);
    }

    /**
     * Whether a disk can hold a file at all: it is not local, or its root exists — asked of its configuration, and
     * nothing is built.
     *
     * ⚠️ BUILDING A LOCAL DISK CREATES ITS ROOT. A served or private disk that was configured and never used would be
     * created by the first step that asked it for a copy, from a read-only listing as much as from a move. A disk whose
     * root does not exist holds nothing, so custody does not ask it. A disk that is not configured is refused: the
     * caller decides whether it can be left out.
     *
     * ⚠️ AND A LOCAL DISK WITH NO ROOT CANNOT BE BUILT AT ALL — review of slice 5b. Laravel hands the adapter what the
     * configuration holds, so a root left unset — an optional disk whose environment variable is empty — throws when the
     * disk is built. Such a disk holds nothing, and asking it would stop whatever asked.
     *
     * ⚠️ A ROOT THAT CANNOT BE LOOKED AT FAILS THE STEP — Adam, decision 25, 2026-09-30. `is_dir()` answered false for a
     * root the volume refused to stat — a directory above it the user may not search, an I/O error, a network mount
     * reconnecting — as for one that is not there, so every step that asks left that disk out: a trash, an erasure and a
     * withdrawal among them, and a served disk still holding a trashed file was taken to hold nothing. Absence is read as
     * the volume says it (`MediaBytes::statOf()`, slice 5c's rule for a name); anything else is refused, and the step
     * stops with nothing done, until the root can be looked at.
     *
     * @throws RuntimeException for a disk that is not configured
     * @throws MediaCustodyFailure `root`, for a local disk whose root the volume will not say is there or not
     */
    public static function mayHold(Repository $config, string $disk): bool
    {
        $resolved = self::resolved($config, $disk);

        // A read-through disk whose halves name each other is never built, and holds nothing (review of slice 5c).
        if ($resolved['driver'] === 'read-through' && self::cycles($config, $disk)) {
            return false;
        }

        if ($resolved['driver'] === 'local') {
            if ($resolved['root'] === null) {
                return false;
            }

            try {
                // Without the slash a resolved root ends in, which would refuse a file where the root should be as unknown
                // (ENOTDIR) rather than say it is there and no directory.
                $stat = MediaBytes::statOf($disk, '/', '/'.trim($resolved['root'], '/'));
            } catch (MediaCustodyFailure) {
                throw new MediaCustodyFailure('root', $disk, '/');
            }

            return $stat !== null && ($stat['mode'] & 0170000) === 0040000;
        }

        return true;
    }

    /**
     * Refuse to move a byte while the configured disks cannot keep the promise — ADR-042 decision 5.
     *
     * The public and private disks must be two places, and the private one must be one the web does not serve: a
     * withdrawn file would otherwise stay public.
     *
     * ⚠️ AND NO SERVED OBJECT STORE MAY REACH THE PRIVATE DISK'S OBJECTS — review of slice 5b. `servedBy()` reads a disk's
     * own url and root, so a private object store with no url of its own passed while a served one reached the same
     * bucket prefix — as one place, or through another endpoint, which cannot be told apart from one place. A pair where
     * both disks are local is not asked: `servedBy()` already refuses a local private disk whose media directory meets
     * a served local disk's root, and asking would build a served disk whose root does not exist.
     */
    public static function refuseUnsafeMediaDisks(Repository $config): void
    {
        $public = self::configured($config, 'public');
        $private = self::configured($config, 'private');

        /*
         * ⚠️ AND NEITHER IS A `read-through` DISK — review of slice 5c. Custody writes, reads and removes a file on the
         * configured disks, and on a read-through disk a read copies the file into its primary, a delete removes it from
         * both halves, only one of which was read, and its listing is its primary's: a half of it can be core's private
         * disk, or another custody asks, so one file was counted as two copies, and removing either failed. Custody does
         * not hold one (ADR-042 decision 5, open for Adam).
         */
        foreach ([$public, $private] as $disk) {
            if (self::readsThroughAtAll($config, $disk)) {
                throw new RuntimeException(sprintf(
                    'Refusing: kitsune.media.disks.%s names [%s], a read-through disk — its reads copy a file into its '
                    .'primary, its deletes remove it from both halves, and its listing is its primary\'s — which custody does '
                    .'not hold (ADR-042 decision 5). Point it at the disk the files should live on. Nothing was moved.',
                    $disk === $public ? 'public' : 'private',
                    $disk,
                ));
            }
        }

        self::refuseCoincidingMediaDisks($config, $public, $private);

        if (self::servedBy($config, $private)) {
            throw new RuntimeException(sprintf(
                'Refusing: kitsune.media.disks.private names [%s], which the web serves through a URL, S3 ACL, '
                .'serve option, public link or the document root. A withdrawn file could stay public (ADR-042 '
                .'decision 5). '
                .'Nothing was moved.',
                $private,
            ));
        }

        $privateIsLocal = self::resolved($config, $private)['driver'] === 'local';

        foreach (self::servedDisks($config) as $served) {
            if ($served === $public || ($privateIsLocal && self::resolved($config, $served)['driver'] === 'local')) {
                continue;
            }

            $place = self::onePlace($config, $private, $served);

            if ($place !== false) {
                throw new RuntimeException(sprintf(
                    'Refusing: kitsune.media.disks.private names [%s], and [%s], which the web serves, reaches the same '
                    .'objects — %s — so a withdrawn file would stay public (ADR-042 decision 5). Nothing was moved.',
                    $private,
                    $served,
                    match (true) {
                        self::readsThroughAtAll($config, $private) || self::readsThroughAtAll($config, $served) => $place === true
                            ? 'the same places, through a read-through disk'
                            : 'a read-through disk whose halves reach them, which cannot be told apart from one',
                        $place === true => 'one bucket and key prefix',
                        default => 'one bucket through two endpoints with nesting key prefixes, which cannot be told apart from one',
                    },
                ));
            }
        }
    }

    /**
     * Refuse when a disk shares its `media/` directory with any of the others, or cannot be told apart from one that
     * does — ADR-042 decision 5.
     *
     * Two names, one place: a "copy" from one to the other is the file itself, and deleting "the other copy" deletes the
     * only one. Local disks are compared by their media directories as the filesystem resolves them, and a nest counts;
     * others by driver, bucket, endpoint and prefix — and one bucket through two endpoints is refused too, because
     * whether that is one store cannot be told (slice 5b); a `read-through` disk by the places its halves reach, and one
     * that reaches the other's files through a half, or more than the other reaches, is refused as one that cannot be
     * told apart from it (slice 5c).
     */
    public static function refuseCoincidingMediaDisks(Repository $config, string $disk, string ...$others): void
    {
        foreach ($others as $other) {
            $place = self::onePlace($config, $disk, $other);

            if ($place === false) {
                continue;
            }

            if ($place === null && (self::readsThroughAtAll($config, $disk) || self::readsThroughAtAll($config, $other))) {
                throw new RuntimeException(sprintf(
                    'Refusing: the [%s] and [%s] disks cannot be told apart — a read-through disk reaches the other\'s files '
                    .'through a half, or reaches more than the other does — so a copy from one to the other could be the file '
                    .'itself (ADR-042 decision 5). Point them at places that do not overlap. Nothing was moved.',
                    $disk,
                    $other,
                ));
            }

            if ($place === null) {
                throw new RuntimeException(sprintf(
                    'Refusing: the [%s] and [%s] disks name one bucket through two endpoints with nesting key prefixes, so '
                    .'whether they are one store cannot be told — a copy from one to the other could be the file itself '
                    .'(ADR-042 decision 5). Give them key prefixes that do not nest, or one endpoint. Nothing was moved.',
                    $disk,
                    $other,
                ));
            }

            throw new RuntimeException(sprintf(
                'Refusing: the [%s] and [%s] disks share their media/ directory, so a file cannot be withdrawn from one '
                .'to the other — the copy would be the file itself (ADR-042 decision 5). Point kitsune.media.disks.public '
                .'and kitsune.media.disks.private at two places. Nothing was moved.',
                $disk,
                $other,
            ));
        }
    }

    /**
     * Whether two disks are one place: true when they are, false when they are provably two, and null when it cannot be
     * told — one bucket, key prefixes that nest, and two endpoints — ADR-042 decision 5.
     *
     * ⚠️ TWO ENDPOINTS MAY NAME ONE STORE. A region's endpoint and a custom domain, or a path-style and a virtual-host
     * address, reach the same objects under different names, and nothing in the configuration says which. The earlier
     * comparison read them as two places, which let a step take the file itself for another copy and delete it; review
     * of slice 5b found it. Every caller refuses the uncertain answer as it refuses one place. So do two hosts, for a
     * store named by its server's host rather than a bucket (review of slice 5c).
     *
     * ⚠️ A `read-through` DISK IS THE PLACES ITS HALVES REACH — review of slice 5c. Compared as one object store with no
     * bucket, any two were one place, so prune never scanned the second; and one whose half was the public disk was
     * another place, so prune listed the public disk's files through it as extra copies, and removing one removed the
     * public file. Each is compared place by place (`places()`): two places when every pair is two, one when each place
     * of either is one with a place of the other, and otherwise — a half that is the other disk, or reaches it — one that
     * cannot be told apart from it.
     *
     * It builds a local disk to resolve its media directory, so it is asked only of a disk that can hold something.
     */
    public static function onePlace(Repository $config, string $a, string $b): ?bool
    {
        if ($a === $b) {
            return true;
        }

        $first = self::places($config, $a);
        $second = self::places($config, $b);
        $answers = [];

        foreach ($first as $i => $one) {
            foreach ($second as $j => $two) {
                $answers[$i][$j] = self::placeOf($config, $one, $two);
            }
        }

        if (count($first) === 1 && count($second) === 1) {
            return $answers[0][0];
        }

        $all = array_merge(...$answers);

        if (! in_array(true, $all, true) && ! in_array(null, $all, true)) {
            return false;
        }

        foreach ($answers as $row) {
            if (! in_array(true, $row, true)) {
                return null;
            }
        }

        foreach (array_keys($second) as $j) {
            if (! in_array(true, array_column($answers, $j), true)) {
                return null;
            }
        }

        return true;
    }

    /**
     * Whether a disk is a `read-through` one by its configuration, or scoped over one, or built as one by a driver of the
     * host's own — for the words a refusal gives (review of slice 5c).
     */
    private static function readsThroughAtAll(Repository $config, string $disk): bool
    {
        return self::readsThrough($config, $disk) || self::builtReadThrough($config, $disk);
    }

    /**
     * Whether a disk is a `read-through` one, or scoped over one: compared by the places its halves reach.
     */
    public static function readsThrough(Repository $config, string $disk): bool
    {
        [$entry] = self::unscoped($config, $config->get("filesystems.disks.{$disk}"), $disk);

        return is_array($entry) && ($entry['driver'] ?? null) === 'read-through';
    }

    /**
     * Whether a disk is a `read-through` one whose halves name each other — one Laravel never finishes building, so it is
     * never built here: it holds nothing and serves nothing (`ReadThroughCycle`, review of slice 5c).
     */
    public static function cycles(Repository $config, string $disk): bool
    {
        try {
            if (! self::readsThrough($config, $disk)) {
                return false;
            }

            self::places($config, $disk, false);
        } catch (ReadThroughCycle) {
            return true;
        } catch (RuntimeException) {
            return false;
        }

        return false;
    }

    /** Refuse to build a local disk through a link whose target directory is absent. */
    public static function refuseDanglingRoots(Repository $config, string $disk): void
    {
        self::refuseDanglingRootOf($config, $config->get("filesystems.disks.{$disk}"), $disk, '', 0);
    }

    private static function refuseDanglingRootOf(Repository $config, mixed $entry, string $disk, string $under, int $depth): void
    {
        [$base, $scoped] = self::unscoped($config, $entry, $disk);
        if (! is_array($base)) {
            return;
        }

        $driver = $base['driver'] ?? null;
        $prefix = self::joined(self::joined(trim((string) ($base['prefix'] ?? ''), '/'), $scoped), $under);

        // The adapter may create its root at construction and its prefixed directory at first write.
        if ($driver === 'local' && is_string($base['root'] ?? null) && $base['root'] !== '') {
            $root = $base['root'].($prefix === '' ? '' : '/'.$prefix);
            clearstatcache(true, $root);
            if (! is_dir($root)) {
                self::normalised($root, $disk);
            }
        }

        if ($driver !== 'read-through') {
            return;
        }

        if ($depth >= 8) {
            throw new ReadThroughCycle(sprintf('Refusing to build the [%s] disk: its read-through disks form a cycle.', $disk));
        }

        foreach ([$base['primary'] ?? null, $base['fallback'] ?? null] as $half) {
            self::refuseDanglingRootOf($config, is_string($half) ? $config->get("filesystems.disks.{$half}") : $half, $disk, $prefix, $depth + 1);
        }
    }

    /**
     * Whether a disk a driver of the host's own builds is a read-through one — only the instance can say, so it is built;
     * a disk of the framework's own drivers says what it is in its configuration, and is not (review of slice 5c).
     */
    public static function builtReadThrough(Repository $config, string $disk): bool
    {
        [$entry] = self::unscoped($config, $config->get("filesystems.disks.{$disk}"), $disk);

        if (! is_array($entry) || in_array($entry['driver'] ?? null, ['local', 'ftp', 'sftp', 's3', 'scoped', 'read-through'], true)) {
            return false;
        }

        try {
            return Storage::disk($disk) instanceof ReadThroughFilesystem;
        } catch (Throwable) {
            // One that cannot be built fails where custody first uses it.
            return false;
        }
    }

    /**
     * Whether two disks' media directories nest without being one directory: a local disk rooted inside another's
     * `media/`, or an object store's prefix inside another's `media/` prefix in the same bucket — ADR-042 decision 5.
     *
     * ⚠️ `onePlace()` IS TRUE OF BOTH, AND ONLY ONE IS AN ALIAS — review of slice 5b. Two names for one directory list the
     * same files at the same paths; a directory inside another is listed by the outer one under longer paths, where no
     * row names them, so the inner disk's files read as the outer's orphans. An object store nests when its prefix lies
     * inside another's `media/` prefix in the same bucket: `site/media/x` inside `site`, not `site/archive` beside it.
     * It builds a local disk to resolve its media directory, so it is asked only of a disk that can hold something.
     */
    public static function nested(Repository $config, string $a, string $b): bool
    {
        return self::within($config, $a, $b) || self::within($config, $b, $a);
    }

    /**
     * Whether the first disk's media directory lies inside the second's — nested, and the inner of the two. Of a
     * `read-through` disk, whether any place it reaches does (review of slice 5c).
     *
     * With `$build` false the inner disk is read from its configuration alone, as a scoped disk always is: a host's disk
     * that nothing here would otherwise touch is not built to be asked — building one may need a package the install
     * does not have (review of slice 5b).
     */
    public static function within(Repository $config, string $inner, string $outer, bool $build = true): bool
    {
        if ($inner === $outer) {
            return false;
        }

        foreach (self::places($config, $inner, $build) as $one) {
            foreach (self::places($config, $outer) as $two) {
                $media = self::mediaDirectories($config, $one, $two, $build);

                if ($media !== null && $media[0] !== $media[1] && str_starts_with($media[0], $media[1])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The places a disk reaches: the disk itself, or — for a `read-through` disk, or one scoped over one — the places
     * each of its halves reaches, with the prefix that layer sends its halves under each one's own, as Laravel sends a
     * path through it: its entry's own prefix, then every scoped disk's over it (review of slice 5c).
     *
     * @return list<array{disk: ?string, resolved: array{driver: string, root: ?string, url: ?string, bucket: ?string, endpoint: ?string, host: ?string, prefix: string, visibility: ?string, serve: bool}, under: string, half: bool}>
     */
    private static function places(Repository $config, string $disk, bool $build = true): array
    {
        return self::placesOf($config, $config->get("filesystems.disks.{$disk}"), $disk, $disk, '', 0, $build);
    }

    /**
     * @param  ?string  $name  the disk name the entry was read by, so a local one is built by it; null for an inline half
     * @param  string  $under  the prefix the read-through layers above send it, the outermost last
     * @param  bool  $build  whether a disk a driver of the host's own builds may be built to read its halves
     * @return list<array{disk: ?string, resolved: array{driver: string, root: ?string, url: ?string, bucket: ?string, endpoint: ?string, host: ?string, prefix: string, visibility: ?string, serve: bool}, under: string, half: bool}>
     */
    private static function placesOf(Repository $config, mixed $entry, ?string $name, string $disk, string $under, int $depth, bool $build = true): array
    {
        [$base, $scoped] = self::unscoped($config, $entry, $disk);

        /*
         * ⚠️ ONE A DRIVER OF THE HOST'S OWN BUILDS NAMES ITS HALVES IN ITS INSTANCE ALONE — review of slice 5c. Read by its
         * configuration, it was one place of a driver nothing here knows, and so two places with every disk: its half the
         * private disk, served, it was not refused, and a trash left the file on the web through it; its half the public
         * disk, a person was told to take the public file off through it — each step that compared disks had to be taught
         * it in turn. Laravel builds one only from a `primary` and a `fallback`, and the instance's configuration keeps
         * both. Its own prefix is not read — merged over its primary's configuration, it cannot be told from the
         * primary's — so it is taken to reach its halves' media directories whole: a disk it may not reach is taken for
         * one it may, which keeps it from any step that would remove a copy there, the safe side.
         *
         * ⚠️ ONLY WHERE THE STEP BUILDS IT ANYWAY — review of slice 5c, twice. Built to be asked, a host's disk nothing
         * names or serves was built by every listing of the served disks — every trash, and a read-only check — which
         * created its root, and where its halves led back to it recursed until memory ran out, a fatal error no catch
         * can answer. So whether a disk is served, whether it forms a cycle, and the inner disk of a nesting read from its
         * configuration alone (`$build` false), and such a disk is one place there: one served only through a half, with
         * no url of its own, is not counted as served.
         */
        if ($build && $name !== null && $scoped === '' && is_array($base) && self::builtReadThrough($config, $name)) {
            $built = Storage::disk($name)->getConfig();
            $base = ['driver' => 'read-through', 'primary' => $built['primary'] ?? null, 'fallback' => $built['fallback'] ?? null];
        }

        if (! is_array($base) || ($base['driver'] ?? null) !== 'read-through') {
            return [['disk' => $name, 'resolved' => self::resolvedEntry($config, $entry, $disk), 'under' => $under, 'half' => $depth > 0]];
        }

        if ($depth >= 8) {
            throw new ReadThroughCycle(sprintf('Refusing to read the [%s] disk: its read-through disks form a cycle.', $disk));
        }

        $layer = self::joined(trim((string) ($base['prefix'] ?? ''), '/'), $scoped);
        $places = [];

        foreach (['primary', 'fallback'] as $key) {
            $half = $base[$key] ?? null;
            $places = [...$places, ...self::placesOf(
                $config,
                is_string($half) ? $config->get("filesystems.disks.{$half}") : $half,
                is_string($half) ? $half : null,
                $disk,
                self::joined($layer, $under),
                $depth + 1,
                $build,
            )];
        }

        return $places;
    }

    /** Two prefixes, the first outermost in the path, either empty. */
    private static function joined(string $first, string $second): string
    {
        return $first === '' ? $second : ($second === '' ? $first : $first.'/'.$second);
    }

    /**
     * Whether two places are one — `onePlace()` of two disks that are not `read-through` ones.
     *
     * @param  array{disk: ?string, resolved: array{driver: string, root: ?string, url: ?string, bucket: ?string, endpoint: ?string, host: ?string, prefix: string, visibility: ?string, serve: bool}, under: string, half: bool}  $one
     * @param  array{disk: ?string, resolved: array{driver: string, root: ?string, url: ?string, bucket: ?string, endpoint: ?string, host: ?string, prefix: string, visibility: ?string, serve: bool}, under: string, half: bool}  $two
     */
    private static function placeOf(Repository $config, array $one, array $two): ?bool
    {
        $media = self::mediaDirectories($config, $one, $two);

        if ($media === null) {
            return false;
        }

        [$first, $second, $sameEndpoint] = $media;

        if (! str_starts_with($first, $second) && ! str_starts_with($second, $first)) {
            return false;
        }

        return $sameEndpoint ? true : null;
    }

    /**
     * Two places' media directories, comparable: local ones as the filesystem resolves them, or stores' key prefixes in
     * one bucket, with whether their endpoints and hosts are the same; null when they are not in one namespace.
     *
     * @param  array{disk: ?string, resolved: array{driver: string, root: ?string, url: ?string, bucket: ?string, endpoint: ?string, host: ?string, prefix: string, visibility: ?string, serve: bool}, under: string, half: bool}  $one
     * @param  array{disk: ?string, resolved: array{driver: string, root: ?string, url: ?string, bucket: ?string, endpoint: ?string, host: ?string, prefix: string, visibility: ?string, serve: bool}, under: string, half: bool}  $two
     * @return array{0: string, 1: string, 2: bool}|null
     */
    private static function mediaDirectories(Repository $config, array $one, array $two, bool $buildOne = true): ?array
    {
        [$a, $b] = [$one['resolved'], $two['resolved']];

        /*
         * Local disks by their media directories as the filesystem resolves them — the instance's, so a faked disk counts
         * at its own root. Only a disk configured as local is built here: building an object store needs its SDK.
         */
        if ($a['driver'] === 'local' && $b['driver'] === 'local') {
            return [self::localMediaRoot($config, $one, $buildOne), self::localMediaRoot($config, $two), true];
        }

        if ($a['driver'] !== $b['driver'] || $a['bucket'] !== $b['bucket']) {
            return null;
        }

        return [
            self::joined(self::joined($a['prefix'], $one['under']), 'media').'/',
            self::joined(self::joined($b['prefix'], $two['under']), 'media').'/',
            $a['endpoint'] === $b['endpoint'] && $a['host'] === $b['host'],
        ];
    }

    /**
     * A local place's media directory: its disk instance's, so a faked disk counts at its own root — except a scoped disk,
     * which is not built here (it needs Flysystem's path-prefixing package) and is rooted as the framework would root it,
     * and a `read-through` disk's half written inline, which has no name to build.
     *
     * @param  array{disk: ?string, resolved: array{root: ?string}, under: string, half: bool}  $place
     */
    private static function localMediaRoot(Repository $config, array $place, bool $build = true): string
    {
        $disk = $place['disk'];
        $root = $place['resolved']['root'];
        $media = self::joined($place['under'], 'media');
        /*
         * Building a local disk creates its root, and one with no root cannot be built: a read-through disk's half is
         * built only where its root exists already, since nothing may build the read-through disk itself — prune does not
         * scan one it cannot tell from a scanned disk, and reconcile skips one it reads as the public disk (review of
         * slice 5c). A disk asked for itself is asked once `mayHold()` says it can hold something, and is built, so a
         * faked one counts at its own root.
         */
        $built = $disk === null || ! $build || ($place['half'] && ($root === null || ! is_dir($root)))
            || ($config->get("filesystems.disks.{$disk}.driver") ?? null) === 'scoped' || ! MediaBytes::local($disk)
            ? null
            : self::normalised(Storage::disk($disk)->path($media));

        return $built ?? ($root ?? '').$media.'/';
    }

    /** @param  array<string, mixed>  $entry */
    private static function servesPublicly(array $entry): bool
    {
        return ($entry['driver'] ?? null) === 'local'
            && (bool) ($entry['serve'] ?? false)
            && ($entry['visibility'] ?? 'private') === 'public';
    }

    /**
     * Directories the web serves as they are: the document root, public link targets, and the roots of local disks
     * served with a url or with `serve` and public visibility.
     *
     * @return list<string>
     */
    private static function webRoots(Repository $config): array
    {
        $roots = [];

        foreach ((array) $config->get('filesystems.links', []) as $target) {
            if (is_string($target) && $target !== '') {
                $roots[] = self::normalised($target);
            }
        }

        /*
         * ⚠️ AND THE WEB SERVER'S DOCUMENT ROOT ITSELF — review. A link's target counts because its source sits in
         * `public/`; a disk rooted in `public/` is served the same way, with nothing in the configuration to say so, and
         * a private disk there would take every withdrawn file onto the web.
         */
        $roots[] = self::normalised(public_path());

        foreach (array_keys((array) $config->get('filesystems.disks', [])) as $name) {
            $entry = $config->get("filesystems.disks.{$name}");

            if (! is_array($entry)) {
                continue;
            }

            try {
                $resolved = self::resolved($config, (string) $name);
            } catch (RuntimeException) {
                continue;
            }

            if ($resolved['root'] !== null && ($resolved['url'] !== null || self::servesPublicly($entry))) {
                $roots[] = $resolved['root'];
            }

            // A read-through disk's half written inline, with a url of its own: named halves are found by name above.
            try {
                $places = $resolved['driver'] === 'read-through' ? self::places($config, (string) $name, false) : [];
            } catch (RuntimeException) {
                $places = [];
            }

            foreach ($places as $place) {
                if ($place['disk'] === null && $place['resolved']['root'] !== null && $place['resolved']['url'] !== null) {
                    $roots[] = $place['resolved']['root'];
                }
            }
        }

        return $roots;
    }

    /**
     * A root as the filesystem resolves it, ending in a slash so a prefix is a directory rather than a name.
     *
     * ⚠️ ONE COMPONENT AT A TIME, AS THE FILESYSTEM WALKS IT. Symlinks are how deployments share storage — a release's
     * `storage` is commonly a link to a shared directory — so each part that exists is resolved through `realpath()`.
     * A part that does not exist yet is kept as written: the intake disk before its first upload, whose directory
     * `mkdir` will create.
     *
     * ⚠️ AND `..` STEPS BACK FROM WHAT HAS BEEN RESOLVED SO FAR — Codex, #152. The first version resolved the nearest
     * existing parent and kept the rest literally, so `<base>/missing/../public/intake` stayed as written while `mkdir`
     * creates `missing` and writes into `<base>/public/intake`, and a served disk at `<base>/public` held the intake
     * unnoticed. Collapsing `..` as text instead would be wrong through a symlink, whose `..` is its target's parent;
     * stepping back from the resolved path is right in both cases.
     */
    private static function normalised(string $root, ?string $diskToBuild = null): string
    {
        $path = str_replace('\\', '/', $root);

        if (! str_starts_with($path, '/')) {
            $path = str_replace('\\', '/', (string) getcwd()).'/'.$path;
        }

        $resolved = '';

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                $resolved = dirname($resolved === '' ? '/' : $resolved);
                $resolved = $resolved === '/' ? '' : $resolved;

                continue;
            }

            $next = $resolved.'/'.$part;
            if ($diskToBuild !== null) {
                clearstatcache(true, $next);

                // PHP 8.6 recursive mkdir can create the missing target of an existing link.
                if (is_link($next) && ! is_dir($next)) {
                    throw new RuntimeException(sprintf('Refusing to build the [%s] disk: a local root passes through a link without a target directory.', $diskToBuild));
                }
            }
            $real = realpath($next);
            $resolved = $real !== false ? rtrim(str_replace('\\', '/', $real), '/') : $next;
        }

        return $resolved.'/';
    }
}
