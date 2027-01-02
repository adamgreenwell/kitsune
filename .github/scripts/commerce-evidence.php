<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// Release checks use the reviewed IDs even if a case disappears from every JUnit report.
$serverCases = json_decode(file_get_contents(__DIR__.'/commerce-server-cases.json'), true, flags: JSON_THROW_ON_ERROR);
if (! is_array($serverCases) || array_is_list($serverCases)) {
    throw new RuntimeException('Missing commerce server case groups.');
}
$reviewed = [];
foreach ($serverCases as $group => $ids) {
    if (! is_array($ids) || ! array_is_list($ids) || $ids === []) {
        throw new RuntimeException("Missing IDs for {$group}.");
    }
    foreach ($ids as $id) {
        if (! is_string($id) || ! preg_match('/^[a-f0-9]{64}$/D', $id) || isset($reviewed[$id])) {
            throw new RuntimeException("Invalid or repeated commerce server case in {$group}.");
        }
        $reviewed[$id] = true;
    }
}

/** Pest prints shortened names in CI. Keep one outcome per complete case, without XML or dataset values. */
function commerceCases(string $xml, string $engine, string $suite, array $serverCases): array
{
    $files = [];
    foreach (['Commerce', 'Core/Commerce', 'CommerceLifecycle'] as $directory) {
        if ($engine === 'mysql' && (($directory === 'CommerceLifecycle') !== ($suite === 'commerce-lifecycle'))) {
            continue;
        }

        foreach (glob("tests/{$directory}/*Test.php") as $file) {
            $base = basename($file, '.php');
            // Standalone PHPUnit classes have no Pest namespace or reliable JUnit file path.
            // Only admit a bare name for a class declared in this file.
            $source = file_get_contents($file);
            $global = ! preg_match('/^namespace\s/m', $source)
                && preg_match('/^(?:final\s+)?class\s+'.preg_quote($base, '/').'\s+extends\s/m', $source);
            $class = $global ? $base : 'Tests\\'.str_replace('/', '\\', $directory).'\\'.$base;
            if (isset($files[$class])) {
                throw new RuntimeException("Ambiguous commerce test class in {$file}.");
            }
            $files[$class] = $file;
        }
    }

    // Pest includes invalid UTF-8 from structural field fixtures in the full report.
    // Allow XML parsing, but never derive a commerce identity from a substituted name.
    mb_substitute_character(0xFFFD);
    $report = simplexml_load_string(mb_scrub(file_get_contents($xml), 'UTF-8'), options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    if ($report === false || $report->getName() !== 'testsuites') {
        throw new RuntimeException('Invalid JUnit report.');
    }

    $cases = [];
    $seen = [];
    $unreviewed = [];
    foreach ($report->xpath('//testcase') as $case) {
        $class = (string) $case['class'];
        $file = $files[$class] ?? null;
        if ($file === null) {
            continue;
        }

        $name = (string) $case['name'];
        $id = hash('sha256', $class."\0".$name);
        if ($name === '' || str_contains($name, "\u{FFFD}") || isset($cases[$id]) || isset($case->failure) || isset($case->error)) {
            throw new RuntimeException("Invalid or repeated commerce test in {$file}.");
        }

        if (isset($serverCases[$class]) && ! in_array($id, $serverCases[$class], true)) {
            $unreviewed[] = "{$file}: {$id}";
        }

        $seen[$file] = true;
        $cases[$id] = isset($case->skipped) ? 'skip' : 'pass';
    }

    if ($cases === [] || array_diff($files, array_keys($seen)) !== []) {
        throw new RuntimeException('Missing commerce test suite.');
    }

    if ($unreviewed !== []) {
        throw new RuntimeException("Review new commerce server cases:\n".implode("\n", $unreviewed));
    }

    ksort($cases);

    return $cases;
}

if (($argv[1] ?? '') === 'record' && $argc === 5) {
    [, , $xml, $engine, $suite] = $argv;
    $php = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
    echo json_encode([
        'commit' => getenv('GITHUB_SHA'),
        'run' => getenv('GITHUB_RUN_ID'),
        'attempt' => getenv('GITHUB_RUN_ATTEMPT'),
        'lane' => "{$php}-{$engine}-{$suite}",
        'cases' => commerceCases($xml, $engine, $suite, $serverCases),
    ], JSON_THROW_ON_ERROR)."\n";

    exit;
}

if (($argv[1] ?? '') !== 'compare' || $argc !== 6) {
    throw new RuntimeException('Expected record XML ENGINE SUITE or compare DIRECTORY COMMIT RUN ATTEMPT.');
}

[, , $directory, $commit, $run, $attempt] = $argv;
$expected = null;
foreach (['8.4', '8.5'] as $php) {
    $passed = [];
    foreach (['sqlite', 'pgsql', 'mariadb', 'mysql'] as $engine) {
        $cases = [];
        foreach ($engine === 'mysql' ? ['primary', 'commerce-lifecycle'] : ['primary'] as $suite) {
            $lane = "{$php}-{$engine}-{$suite}";
            $record = json_decode(file_get_contents("{$directory}/commerce-{$attempt}-{$lane}/cases.json"), true, flags: JSON_THROW_ON_ERROR);
            if ($record['commit'] !== $commit || $record['run'] !== $run || $record['attempt'] !== $attempt
                || $record['lane'] !== $lane || ! is_array($record['cases']) || $record['cases'] === []) {
                throw new RuntimeException("Wrong or missing evidence for {$lane}.");
            }

            foreach ($record['cases'] as $id => $result) {
                if (! preg_match('/^[a-f0-9]{64}$/D', $id) || isset($cases[$id]) || ! in_array($result, ['pass', 'skip'], true)) {
                    throw new RuntimeException("Invalid or repeated case in {$lane}.");
                }
                $cases[$id] = $result;
            }
        }

        ksort($cases);
        $expected ??= array_keys($cases);
        if (array_keys($cases) !== $expected) {
            throw new RuntimeException("Different commerce cases on PHP {$php} / {$engine}.");
        }

        $successes = array_filter($cases, static fn (string $result): bool => $result === 'pass');
        if ($engine !== 'sqlite') {
            foreach ($serverCases as $group => $ids) {
                $missing = array_filter($ids, static fn (string $id): bool => ! isset($successes[$id]));
                if ($missing !== []) {
                    throw new RuntimeException("Missing or skipped {$group} on PHP {$php} / {$engine}: ".implode(', ', $missing));
                }
            }
        }
        $passed += $successes;
        printf("PHP %s / %s: %d passed, %d skipped\n", $php, $engine, count($successes), count($cases) - count($successes));
    }

    $missing = array_diff($expected, array_keys($passed));
    if ($missing !== []) {
        throw new RuntimeException("No passing engine on PHP {$php} for ".implode(', ', $missing));
    }
}
