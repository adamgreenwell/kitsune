<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Release\ExtensionContract;
use Kitsune\Release\SelfHostNativeArchive;
use Symfony\Component\Process\Process;

require __DIR__.'/release/ExtensionContract.php';

$arguments = $argv ?? [];

try {
    if (count($arguments) === 4 && $arguments[1] === '--inspect-runtime') {
        require $arguments[3];
        ExtensionContract::read($arguments[2])->assertRuntimeExports();
        exit(0);
    }

    $useArchive = ($arguments[1] ?? null) === '--runtime-archive';
    if (count($arguments) !== ($useArchive ? 8 : 6)) {
        fwrite(STDERR, 'Usage: php bin/check-extension-compatibility.php PUBLISHED_JSON CANDIDATE_JSON CANDIDATE_AUTOLOAD PUBLISHED_PROBES CANDIDATE_PROBES'.PHP_EOL
            .'   or: php bin/check-extension-compatibility.php --runtime-archive PUBLISHED_JSON CANDIDATE_JSON ARCHIVE SHA256 PUBLISHED_PROBES CANDIDATE_PROBES'.PHP_EOL);
        exit(2);
    }

    require dirname(__DIR__).'/vendor/autoload.php';

    if ($useArchive) {
        [, , $publishedPath, $candidatePath, $archive, $digest, $publishedProbes, $candidateProbes] = $arguments;
        if (preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
            throw new InvalidArgumentException('Expected the verified runtime archive SHA-256.');
        }
        require __DIR__.'/release/Manifest.php';
        require __DIR__.'/release/Files.php';
        require __DIR__.'/release/SelfHostNativeArchive.php';
        $result = SelfHostNativeArchive::withExtracted($archive, $digest, static fn (string $application): array => checkExtensionRuntime(
            $publishedPath, $candidatePath, $application.'/vendor/autoload.php', $publishedProbes, $candidateProbes,
            moduleScratch: dirname($application).'/module-rehearsal',
        ));
        $result['runtime_archive_sha256'] = $digest;
    } else {
        [, $publishedPath, $candidatePath, $autoloadPath, $publishedProbes, $candidateProbes] = $arguments;
        $result = checkExtensionRuntime($publishedPath, $candidatePath, $autoloadPath, $publishedProbes, $candidateProbes);
    }

    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Extension compatibility refused: '.$error->getMessage().PHP_EOL);
    exit(1);
}

/** @return array{published: string, candidate: string, exports: int, probes: int} */
function checkExtensionRuntime(string $publishedPath, string $candidatePath, string $autoloadPath, string $publishedProbes, string $candidateProbes, ?string $moduleScratch = null): array
{
    $published = ExtensionContract::read($publishedPath);
    $candidate = ExtensionContract::read($candidatePath);
    $candidate->retain($published);
    $autoload = realpath($autoloadPath);
    if ($autoload === false || ! is_file($autoload)) {
        throw new InvalidArgumentException('Expected the trusted candidate autoloader.');
    }

    $probeFiles = [];
    foreach ($candidate->exports as $key => $export) {
        $retained = $candidate->sameMajorAs($published) && isset($published->exports[$key]);
        $candidateFile = requireExtensionProbe($candidateProbes, $export['probe'], $export['sha256'], 'candidate');
        $file = $candidateFile;
        if ($retained) {
            $file = requireExtensionProbe($publishedProbes, $export['probe'], $export['sha256'], 'published');
        }

        $probeFiles[$file] = [$export['probe'], $candidateFile];
    }

    runExtensionCheck([PHP_BINARY, __FILE__, '--inspect-runtime', $candidatePath, $autoload], 'candidate exports', '');
    foreach ($probeFiles as $file => [$name, $candidateFile]) {
        $command = [PHP_BINARY, $file, $autoload];
        // Laravel package discovery must use the same vendor tree as the archive autoloader.
        $environment = $moduleScratch === null ? [] : ['COMPOSER_VENDOR_DIR' => dirname($autoload)];
        $timeout = 30;
        if ($moduleScratch !== null && $name === 'module-lifecycle') {
            if (! is_dir($moduleScratch) && ! mkdir($moduleScratch, 0700)) {
                throw new RuntimeException('Could not create the private module rehearsal directory.');
            }
            // The retained module probe installs its own offline fixture alongside the archive.
            $command = [...$command, '--stock-runtime', $candidateFile];
            $environment['TMPDIR'] = $moduleScratch;
            $timeout = 60;
        }
        runExtensionCheck($command, $name, "compatible\n", $environment, $timeout);
    }

    return [
        'published' => $published->release, 'candidate' => $candidate->release,
        'exports' => count($candidate->exports), 'probes' => count($probeFiles),
    ];
}

function requireExtensionProbe(string $root, string $name, string $sha256, string $source): string
{
    $directory = realpath($root);
    if ($directory !== false) {
        $file = $directory.DIRECTORY_SEPARATOR.$name.'.php';
        if (realpath($file) === $file && is_file($file) && hash_file('sha256', $file) === $sha256) {
            return $file;
        }
    }

    throw new InvalidArgumentException('Missing or changed '.$source.' consumer probe '.$name.'.');
}

/**
 * @param  list<string>  $command
 * @param  array<string, string>  $environment
 */
function runExtensionCheck(array $command, string $label, string $expected, array $environment = [], int $timeout = 30): void
{
    $process = new Process($command, env: $environment, timeout: $timeout);
    $process->run();
    if (! $process->isSuccessful() || $process->getErrorOutput() !== '') {
        throw new RuntimeException('Failed '.$label.'. '.trim($process->getErrorOutput()));
    }
    if ($process->getOutput() !== $expected) {
        $detail = $expected === '' ? 'Expected empty standard output.' : 'Expected a single compatible line on standard output.';

        throw new RuntimeException('Failed '.$label.'. '.$detail);
    }
}
