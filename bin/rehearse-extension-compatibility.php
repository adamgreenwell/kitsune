<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Release\ExtensionContract;
use Symfony\Component\Process\Process;

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php bin/rehearse-extension-compatibility.php CANDIDATE_AUTOLOAD\n");
    exit(2);
}

$exitCode = 0;
try {
    $root = dirname(__DIR__);
    require $root.'/vendor/autoload.php';
    require $root.'/bin/release/ExtensionContract.php';

    $candidate = realpath($argv[1]);
    if ($candidate === false || ! is_file($candidate)) {
        throw new InvalidArgumentException('Expected the trusted candidate vendor/autoload.php file.');
    }
    $probes = $root.'/tools/extension-compatibility/probes';
    $inventory = $root.'/tools/extension-compatibility/candidate-v1.2.json';
    $contract = ExtensionContract::read($inventory);

    // Use the first-release check against its own probes, without a published baseline.
    $check = new Process([
        PHP_BINARY, $root.'/bin/check-extension-compatibility.php',
        $inventory, $inventory, $candidate, $probes, $probes,
    ], timeout: 240);
    $check->run();
    if (! $check->isSuccessful() || $check->getErrorOutput() !== '') {
        $message = trim($check->getErrorOutput());
        throw new RuntimeException($message !== '' ? $message : 'Compatibility checker exited with status '.$check->getExitCode().'.');
    }

    $result = json_decode($check->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $expectedProbes = count(array_unique(array_column($contract->exports, 'probe')));
    if (($result['exports'] ?? null) !== count($contract->exports) || ($result['probes'] ?? null) !== $expectedProbes) {
        throw new RuntimeException('The compatibility checker did not verify the full rehearsal.');
    }

    echo json_encode([
        'mode' => 'pre-freeze', 'exports' => count($contract->exports), 'probes' => $expectedProbes,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Extension rehearsal refused. '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
}

exit($exitCode);
