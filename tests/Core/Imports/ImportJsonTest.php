<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('round trips large escaped JSON values without PCRE JIT', function (): void {
    $script = <<<'PHP'
        require $argv[1];

        $input = [
            'body' => str_repeat("Paragraph with a quoted \"term\".\n", 250_000),
            'fields' => [['name' => 'after \ { }', 'value' => true]],
        ];
        $encoded = json_encode($input, JSON_THROW_ON_ERROR);
        $decoded = Kitsune\Core\Imports\ImportJson::decode($encoded, associative: true);
        exit($decoded === $input ? 0 : 1);
        PHP;

    $process = new Process([
        PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1000000',
        '-r', $script, dirname(__DIR__, 3).'/packages/core/src/Imports/ImportJson.php',
    ]);
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});
