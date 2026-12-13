<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Release\ExtensionContract;
use Kitsune\Release\ExtensionReleaseQualification;
use Kitsune\Release\Files;
use Kitsune\Release\Manifest;
use Kitsune\Release\Signature;
use Symfony\Component\Process\Process;

foreach (['Manifest', 'Files', 'Signature', 'ExtensionContract', 'ExtensionReleaseQualification'] as $helper) {
    require_once __DIR__.'/release/'.$helper.'.php';
}

try {
    $arguments = $argv ?? [];
    if (! in_array(count($arguments), [4, 11], true)) {
        throw new InvalidArgumentException('Use CANDIDATE_MANIFEST ARTIFACTS PROBES followed, for subsequent releases, by BASELINE_MANIFEST SIGNATURE KEY FINGERPRINT VERSION ARTIFACTS PROBES.');
    }
    [, $candidatePath, $candidateDirectory, $candidateProbes] = $arguments;
    $candidate = Manifest::parse(Files::control($candidatePath, Manifest::MAX_BYTES));
    $published = null;
    $publishedDirectory = $candidateDirectory;
    $publishedProbes = $candidateProbes;
    if (count($arguments) === 11) {
        [, , , , $publishedPath, $signature, $key, $fingerprint, $version, $publishedDirectory, $publishedProbes] = $arguments;
        $published = Signature::verify(
            Files::control($publishedPath, Manifest::MAX_BYTES),
            Files::control($signature, 1024),
            Files::control($key, 16384),
            $fingerprint,
            $version,
            'stable',
        );
    }

    $statement = ExtensionReleaseQualification::statement($candidate, $published);
    Files::verify($candidate, $candidateDirectory);
    require dirname(__DIR__).'/vendor/autoload.php';

    $temporary = sys_get_temp_dir().'/kitsune-extension-qualification-'.bin2hex(random_bytes(12));
    if (! mkdir($temporary, 0700)) {
        throw new RuntimeException('Could not create a private extension qualification directory.');
    }

    try {
        $candidateInventory = $temporary.'/candidate.json';
        $publishedInventory = $published === null ? $candidateInventory : $temporary.'/published.json';
        copyVerifiedExtensionInventory($candidate, $candidateDirectory, $candidateInventory);
        if ($published !== null) {
            copyVerifiedExtensionInventory($published, $publishedDirectory, $publishedInventory);
        }

        $archives = array_filter($candidate->artifacts, static fn (array $artifact): bool => $artifact['role'] === 'native');
        if ($archives === []) {
            throw new InvalidArgumentException('The candidate manifest must include a native runtime archive.');
        }
        foreach ($archives as $archive) {
            if (! str_ends_with($archive['name'], '.tar.gz')) {
                throw new InvalidArgumentException('Expected every native candidate runtime as a tar.gz archive.');
            }
            $process = new Process([
                PHP_BINARY, __DIR__.'/check-extension-compatibility.php', '--runtime-archive',
                $publishedInventory, $candidateInventory, $candidateDirectory.'/'.$archive['name'], $archive['sha256'],
                $publishedProbes, $candidateProbes,
            ], timeout: 900);
            $process->mustRun();
            $result = json_decode($process->getOutput(), flags: JSON_THROW_ON_ERROR);
            if (! $result instanceof stdClass || ($result->candidate ?? null) !== $candidate->extensionContractVersion()
                || ($result->published ?? null) !== ($published ?? $candidate)->extensionContractVersion()
                || ($result->runtime_archive_sha256 ?? null) !== $archive['sha256']) {
                throw new RuntimeException('The compatibility result does not identify the selected release inventories and runtime.');
            }
        }
    } finally {
        foreach (glob($temporary.'/*.json') ?: [] as $inventory) {
            unlink($inventory);
        }
        rmdir($temporary);
    }

    fwrite(STDOUT, $statement);
} catch (Throwable $error) {
    fwrite(STDERR, 'Extension release qualification refused: '.$error->getMessage().PHP_EOL);
    exit(1);
}

function copyVerifiedExtensionInventory(Manifest $manifest, string $directory, string $destination): void
{
    foreach ($manifest->artifacts as $artifact) {
        if ($artifact['name'] !== 'extension-inventory.json' || $artifact['role'] !== 'provenance' || $artifact['platform'] !== 'any') {
            continue;
        }
        $bytes = Files::control($directory.'/'.$artifact['name'], Manifest::MAX_BYTES);
        if (strlen($bytes) !== $artifact['size'] || ! hash_equals($artifact['sha256'], hash('sha256', $bytes))
            || file_put_contents($destination, $bytes) !== strlen($bytes)
            || ExtensionContract::read($destination)->release !== $manifest->extensionContractVersion()) {
            throw new InvalidArgumentException('The extension inventory does not match the verified release version and digest.');
        }

        return;
    }

    throw new InvalidArgumentException('Expected extension-inventory.json as a platform-independent provenance artifact.');
}
