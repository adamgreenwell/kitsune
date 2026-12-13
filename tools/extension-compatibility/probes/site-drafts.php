<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;

$root = sys_get_temp_dir().'/kitsune-site-drafts-probe-'.bin2hex(random_bytes(12));
$exitCode = 0;
$bufferLevel = ob_get_level();
try {
    $autoload = realpath($argv[1] ?? '');
    if (count($argv) !== 2 || $autoload === false || ! is_file($autoload)) {
        throw new InvalidArgumentException('Expected the trusted candidate vendor/autoload.php file.');
    }
    $coreSource = realpath(dirname($autoload).'/kitsune/core/src');
    if ($coreSource === false || ! is_dir($coreSource)) {
        throw new RuntimeException('The candidate autoloader does not install kitsune/core.');
    }

    $inputs = readRetainedSiteDraftInputs();
    $loader = require $autoload;
    $files = new Filesystem;
    if (! $files->makeDirectory($root, 0700)) {
        throw new RuntimeException('Could not create the disposable Site draft host.');
    }
    $created = true;
    foreach (['host/bootstrap/cache', 'host/storage/framework/views', 'host/storage/logs'] as $directory) {
        $files->ensureDirectoryExists($root.'/'.$directory);
    }
    foreach ($inputs as $path => $bytes) {
        $target = $root.'/'.$path;
        $files->ensureDirectoryExists(dirname($target));
        if ($files->put($target, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not stage the retained Site draft input '.$path.'.');
        }
    }

    require $root.'/site-drafts-runtime.php';
    draftExemplarCandidateLoader($loader);
    $manifest = draftExemplarManifest($inputs['site-drafts-manifest.json']);
    if (! hash_equals($manifest['consumer_sha256'], hash('sha256', $inputs['consumers/site-drafts.php']))) {
        throw new RuntimeException('The retained Site draft consumer differs from its manifest.');
    }
    draftExemplarExecute($autoload, $coreSource, $root.'/host', $root.'/consumers/site-drafts.php',
        $root.'/fixtures/site-drafts.php', $manifest);

    echo "compatible\n";
} catch (Throwable $error) {
    while (ob_get_level() > $bufferLevel) {
        ob_end_clean();
    }
    fwrite(STDERR, $error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($created)) {
        $files->deleteDirectory($root);
    }
}

exit($exitCode);

/** @return array<string, string> */
function readRetainedSiteDraftInputs(): array
{
    $directory = dirname(__DIR__).'/exemplar';
    $digests = [
        'consumers/site-drafts.php' => 'bbe9f059ace353dbc480a07a380d09853cb3b61d97e5cff5cc4f25fed8305ab4',
        'fixtures/site-drafts.php' => 'fb3198e5c96ce49ed4b30712c3786e54ec169529ce438cbedd3b0dc8baadf9b5',
        'site-drafts-manifest.json' => '41f7591dc38b7d3bbd3609335a2cf336f36dd91937ccd7219c7e4adbf14224a1',
        'site-drafts-runtime.php' => 'db74d07c1c67ef6ad5fbfcf472a21927ca56bc3f83a97440dd5dd30bce504472',
    ];
    $inputs = [];
    foreach ($digests as $relative => $digest) {
        $path = $directory.'/'.$relative;
        $bytes = realpath($path) === $path && is_file($path) ? @file_get_contents($path) : false;
        if (! is_string($bytes) || ! hash_equals($digest, hash('sha256', $bytes))) {
            throw new RuntimeException('Missing or changed retained Site draft input '.$relative.'.');
        }
        $inputs[$relative] = $bytes;
    }

    return $inputs;
}
