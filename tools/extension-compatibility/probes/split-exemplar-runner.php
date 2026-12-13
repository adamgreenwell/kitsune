<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/**
 * Reuse the exact-tree rehearsal's behavior checks with the installed runtime.
 *
 * @param  list<string>  $arguments
 */
function runSplitExemplar(
    array $arguments,
    string $probe,
    string $checker,
    string $checkerDigest,
    string $manifest,
    string $manifestDigest,
    string $fixtureDigest,
    ?string $expectedObservation = null,
): void {
    $autoload = realpath($arguments[1] ?? '');
    if (count($arguments) !== 2 || $autoload === false || ! is_file($autoload)) {
        throw new InvalidArgumentException('Expected the trusted candidate vendor/autoload.php.');
    }
    $source = realpath(dirname($autoload).'/kitsune/core/src');
    if ($source === false || ! is_dir($source)) {
        throw new RuntimeException('The runtime autoloader has no installed Core source.');
    }

    $exemplar = dirname(__DIR__).'/exemplar';
    $checkerBytes = splitExemplarRead(dirname(__DIR__, 3).'/bin/'.$checker, $checkerDigest);
    $manifestBytes = splitExemplarRead($exemplar.'/'.$manifest, $manifestDigest);
    $contract = json_decode($manifestBytes, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($contract) || ($contract['probe'] ?? null) !== $probe || ! is_string($contract['consumer_sha256'] ?? null)) {
        throw new RuntimeException('The retained exemplar manifest has the wrong probe or no consumer digest.');
    }

    $inputs = [
        'checker.php' => $checkerBytes,
        'consumer.php' => splitExemplarRead($exemplar.'/consumers/'.$probe.'.php', $contract['consumer_sha256']),
        'fixture.php' => splitExemplarRead($exemplar.'/fixtures/'.$probe.'.php', $fixtureDigest),
        'core-blobs.json' => json_encode(splitExemplarCoreBlobs($source), JSON_THROW_ON_ERROR),
    ];

    $temporary = sys_get_temp_dir().'/kitsune-'.$probe.'-probe-'.bin2hex(random_bytes(12));
    if (! mkdir($temporary, 0700)) {
        throw new RuntimeException('Could not create the private exemplar rehearsal directory.');
    }

    try {
        foreach (['host/bootstrap/cache', 'host/storage/framework/views', 'host/storage/logs'] as $directory) {
            if (! mkdir($temporary.'/'.$directory, 0700, true)) {
                throw new RuntimeException('Could not create the private exemplar host.');
            }
        }
        foreach ($inputs as $name => $bytes) {
            if (file_put_contents($temporary.'/'.$name, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Could not stage the exemplar input '.$name.'.');
            }
        }

        $output = $temporary.'/stdout';
        $errors = $temporary.'/stderr';
        $receipt = $temporary.'/observation';
        $command = [PHP_BINARY, $temporary.'/checker.php', '--execute-installed', $autoload, $source,
            $temporary.'/host', $temporary.'/consumer.php', $temporary.'/fixture.php', $temporary.'/core-blobs.json'];
        if ($expectedObservation !== null) {
            $command[] = $receipt;
        }
        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $output, 'w'],
            2 => ['file', $errors, 'w'],
        ], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not run the retained exemplar checker.');
        }
        if (proc_close($process) !== 0 || file_get_contents($output) !== "compatible\n" || file_get_contents($errors) !== '') {
            throw new RuntimeException('The retained exemplar failed. '.trim((string) file_get_contents($errors)));
        }
        if ($expectedObservation !== null && (! is_file($receipt) || file_get_contents($receipt) !== $expectedObservation)) {
            throw new RuntimeException('The exemplar checker did not observe the expected fixture row.');
        }

        echo "compatible\n";
    } finally {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($temporary);
    }
}

function splitExemplarRead(string $path, string $digest): string
{
    $bytes = realpath($path) === $path && is_file($path) ? file_get_contents($path) : false;
    if (! is_string($bytes) || ! hash_equals($digest, hash('sha256', $bytes))) {
        throw new RuntimeException('Missing or changed retained exemplar input '.basename($path).'.');
    }

    return $bytes;
}

/** @return array<string, string> */
function splitExemplarCoreBlobs(string $source): array
{
    // Archive mode already verified the private runtime copy. Record its installed
    // source bytes so the shared checker can still verify every loaded Core type.
    $blobs = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->isLink() || ! $file->isFile()) {
            throw new RuntimeException('Expected regular files under the installed Core source.');
        }
        $path = $file->getPathname();
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('Could not read the installed Core source.');
        }
        $blobs['src/'.substr($path, strlen($source) + 1)] = sha1('blob '.strlen($bytes)."\0".$bytes);
    }

    return $blobs;
}
