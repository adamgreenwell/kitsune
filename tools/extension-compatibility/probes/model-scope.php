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
        probe: 'model-scope',
        checker: 'rehearse-model-scope-exemplar.php',
        checkerDigest: '49224bfb32fda4ee05506a242595367dc081c89ba0f886c7cd48e9dfaed5d61a',
        manifest: 'model-scope-manifest.json',
        manifestDigest: '5dd3bd64f640efde1d44d446c815107b979e8952d17f8adf717e24285dd98c95',
        fixtureDigest: '98f53af4321b16db92aa6cc2983ea222a391896c1150309b45129bb8af03a59e',
        expectedObservation: 'note',
    );
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
