<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Release;

use FilesystemIterator;
use InvalidArgumentException;

/** Inspect reviewed build outputs before signing. Never bootstrap the candidate application. */
final class RuntimePackageQualification
{
    /** @return array<string, array<string, string>> First-party dependency versions by runtime filename. */
    public static function inspect(Manifest $manifest, string $directory): array
    {
        Files::verify($manifest, $directory);
        $versions = [];
        foreach ($manifest->artifacts as $artifact) {
            if ($artifact['role'] !== 'native') {
                continue;
            }

            $versions[$artifact['name']] = SelfHostNativeArchive::withExtracted(
                $directory.'/'.$artifact['name'], $artifact['sha256'],
                static fn (string $root): array => self::compare($manifest, $root),
            );
        }
        if ($versions === []) {
            throw new InvalidArgumentException('The candidate must include at least one native runtime.');
        }

        return $versions;
    }

    /** @return array<string, string> */
    private static function compare(Manifest $manifest, string $root): array
    {
        $packages = array_column($manifest->packages, null, 'name');
        $project = json_decode(Files::control($root.'/composer.json', 1048576), false, 64, JSON_THROW_ON_ERROR);
        // Composer rewrites the project configuration during the build. It is not a dependency.
        if (($project->name ?? null) !== 'kitsune/kitsune' || ! is_object($project->require ?? null)
            || ($packages['kitsune/kitsune']['publication'] ?? null) !== 'bundled') {
            throw new InvalidArgumentException('The runtime must include the Kitsune skeleton as the root project.');
        }

        $locked = self::versions($root.'/composer.lock');
        if ($locked !== self::versions($root.'/vendor/composer/installed.json')) {
            throw new InvalidArgumentException('The locked and installed Kitsune package versions differ.');
        }
        if (! isset($locked['kitsune/core']) || isset($locked['kitsune/kitsune']) || array_diff_key($locked, $packages) !== []) {
            throw new InvalidArgumentException('The runtime must contain Core and only declared Kitsune dependencies.');
        }
        foreach (array_keys(get_object_vars($project->require)) as $name) {
            if (str_starts_with(strtolower((string) $name), 'kitsune/') && ! isset($locked[$name])) {
                throw new InvalidArgumentException('Check the spelling and presence of required Kitsune dependencies.');
            }
        }
        if (! is_dir($root.'/vendor/kitsune')) {
            throw new InvalidArgumentException('The runtime is missing its Kitsune package directory.');
        }
        foreach (new FilesystemIterator($root.'/vendor/kitsune') as $entry) {
            if (! $entry->isDir() || ! isset($locked['kitsune/'.$entry->getFilename()])) {
                throw new InvalidArgumentException('Unexpected files in the Kitsune package directory.');
            }
        }
        foreach ($packages as $name => $package) {
            if ($name === 'kitsune/kitsune') {
                continue;
            }
            // A separate split publisher alone says nothing about installation in this runtime.
            if (! isset($locked[$name])) {
                if ($package['publication'] === 'bundled') {
                    throw new InvalidArgumentException("The bundled package $name is missing from the runtime.");
                }

                continue;
            }
            if ($package['publication'] === 'excluded' || $locked[$name] !== $package['version']) {
                throw new InvalidArgumentException("The runtime package $name disagrees with the candidate manifest.");
            }
            $metadata = Files::control($root.'/vendor/'.$name.'/composer.json', 1048576);
            $identity = json_decode($metadata, false, 64, JSON_THROW_ON_ERROR);
            if (($identity->name ?? null) !== $name
                || ($package['publication'] === 'bundled' && ! hash_equals($package['sha256'], hash('sha256', $metadata)))) {
                throw new InvalidArgumentException("The runtime package metadata for $name disagrees with the candidate manifest.");
            }
        }

        return $locked;
    }

    /** @return array<string, string> */
    private static function versions(string $path): array
    {
        $inventory = json_decode(Files::control($path, 8388608), false, 64, JSON_THROW_ON_ERROR);
        if (! is_array($inventory->packages ?? null)) {
            throw new InvalidArgumentException('Expected a Composer production package list.');
        }
        $versions = [];
        foreach ($inventory->packages as $package) {
            $name = $package->name ?? null;
            $version = $package->version ?? null;
            if (! is_string($name) || $name === '' || ! is_string($version) || $version === ''
                || strtolower($name) !== $name || isset($versions[$name])) {
                throw new InvalidArgumentException('Invalid or duplicate Composer package record.');
            }
            $versions[$name] = $version;
        }
        ksort($versions, SORT_STRING);

        return array_filter($versions, static fn (string $name): bool => str_starts_with($name, 'kitsune/'), ARRAY_FILTER_USE_KEY);
    }
}
