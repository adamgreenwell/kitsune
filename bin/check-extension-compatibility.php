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
function checkExtensionRuntime(string $publishedPath, string $candidatePath, string $autoloadPath, string $publishedProbes, string $candidateProbes): array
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
        $file = requireExtensionProbe($candidateProbes, $export['probe'], $export['sha256'], 'candidate');
        if ($retained) {
            $file = requireExtensionProbe($publishedProbes, $export['probe'], $export['sha256'], 'published');
        }

        $probeFiles[$file] = $export['probe'];
    }

    runExtensionCheck([PHP_BINARY, __FILE__, '--inspect-runtime', $candidatePath, $autoload], 'candidate exports', '');
    foreach ($probeFiles as $file => $name) {
        runExtensionCheck([PHP_BINARY, $file, $autoload], $name, "compatible\n");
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

/** @param list<string> $command */
function runExtensionCheck(array $command, string $label, string $expected): void
{
    $process = new Process($command, timeout: 30);
    $process->run();
    if (! $process->isSuccessful() || $process->getOutput() !== $expected || $process->getErrorOutput() !== '') {
        throw new RuntimeException('Failed '.$label.'. '.trim($process->getErrorOutput()));
    }
}
