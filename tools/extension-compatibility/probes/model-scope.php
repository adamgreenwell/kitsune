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
        || hash_file('sha256', $runner) !== '30eab5f0f962ad45142bfd0f23dfcc20c1294102ef1823bde77b2b9b81f2d9c8') {
        throw new RuntimeException('Missing or changed retained exemplar runner.');
    }
    require $runner;
    runSplitExemplar(
        $argv,
        probe: 'model-scope',
        checker: 'model-scope-runtime.php',
        checkerDigest: '02058473381bf34b559ead64c288f6c56c985435895a24380adddc9fa352f3f0',
        manifest: 'model-scope-manifest.json',
        manifestDigest: '5dd3bd64f640efde1d44d446c815107b979e8952d17f8adf717e24285dd98c95',
        fixtureDigest: '98f53af4321b16db92aa6cc2983ea222a391896c1150309b45129bb8af03a59e',
        expectedObservation: 'note',
    );
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
