<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Core\Imports\ImportJson;
use Kitsune\Core\Imports\InexactImportNumber;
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

it('checks structured number values independently of spelling and quoted text', function (): void {
    $json = '{"1e-400":["1e-400", "a\\"-4.2", -0.00, 1.20, 12E-1, -1230e+2, 9223372036854775807, -9223372036854775808, 0e99999]}';
    expect(ImportJson::decode($json, associative: true, checkNumbers: true))
        ->toBe(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
});

it('refuses a changed number in a nested structured value', function (string $literal): void {
    expect(fn () => ImportJson::decode('{"prices":[1,'.$literal.']}', checkNumbers: true))
        ->toThrow(InexactImportNumber::class);
})->with(['1e-400', '-1E-99999999999999999999', '1.23000000000000001', '9223372036854775809', '-9223372036854775809', '1e400']);

it('checks the decimal string that reaches field validation as well as the report', function (): void {
    $before = ini_set('precision', '14');
    try {
        $input = '1.230000000000001';
        expect((string) json_decode($input))->toBe('1.23')
            ->and(fn () => ImportJson::decode($input, checkNumbers: true))
            ->toThrow(InexactImportNumber::class);
    } finally {
        ini_set('precision', (string) $before);
    }
});

it('checks the structured number against the host report encoding', function (): void {
    $before = ini_set('serialize_precision', '17');
    try {
        expect(json_encode(0.1))->toBe('0.10000000000000001')
            ->and(fn () => ImportJson::decode('["end\\\\",0.1]', checkNumbers: true))
            ->toThrow(InexactImportNumber::class);
    } finally {
        ini_set('serialize_precision', (string) $before);
    }
});
