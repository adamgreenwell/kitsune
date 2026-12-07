<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

try {
    $runner = __DIR__.'/split-exemplar-runner.php';
    if (realpath($runner) !== $runner || ! is_file($runner)
        || hash_file('sha256', $runner) !== 'e7c60ba0c2a6bf4f94a0e8262ff70a5f1bc90bb57ad324230d1e30d868e7ffcf') {
        throw new RuntimeException('Missing or changed retained exemplar runner.');
    }
    require $runner;
    runSplitExemplar(
        $argv,
        probe: 'site-address-batch',
        checker: 'rehearse-site-address-exemplar.php',
        checkerDigest: '81ed9fa633245867429717b7bec1cc03036ab844f48856d2bc937acfbf115eae',
        manifest: 'consumer-manifest.json',
        manifestDigest: '8f5f66a8c48d448a1d8b9d681f1fc5398ee248a08bb77effe03e4e91fe84359c',
        fixtureDigest: 'd6ee6a11514626727cd25b388fe4d67c8a857e80c98eae25fed67f12d2476ae9',
    );
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
