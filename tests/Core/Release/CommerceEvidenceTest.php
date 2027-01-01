<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/commerce-evidence-'.bin2hex(random_bytes(8));
    File::makeDirectory($this->dir);
    $this->runEvidence = function (string ...$args): Process {
        $script = dirname(__DIR__, 3).'/.github/scripts/commerce-evidence.php';
        $process = new Process([PHP_BINARY, $script, ...$args], $this->dir, [
            'GITHUB_SHA' => str_repeat('a', 40),
            'GITHUB_RUN_ID' => '123',
            'GITHUB_RUN_ATTEMPT' => '1',
        ]);
        $process->run();

        return $process;
    };
});

afterEach(function (): void {
    File::deleteDirectory($this->dir);
});

it('records exact Pest datasets and standalone PHPUnit cases without uploading names or skip details', function (): void {
    File::makeDirectory($this->dir.'/tests/Commerce', 0755, true);
    File::put($this->dir.'/tests/Commerce/OrderTest.php', '');
    File::put($this->dir.'/tests/Commerce/TransportTest.php', 'final class TransportTest extends TestCase {}');
    $name = str_repeat('shared prefix ', 8);
    $first = '<testcase class="Tests\Commerce\OrderTest" name="'.$name.'one"/>';
    $second = '<testcase class="Tests\Commerce\OrderTest" name="'.$name.'two"><skipped>fixture detail</skipped></testcase>';
    $transport = '<testcase class="TransportTest" name="external fixture"/>';
    $other = '<testcase class="Tests\Other\OrderTest" name="unrelated"/><testcase class="OrderTest" name="different file"/>';
    $record = function (string $cases): Process {
        File::put($this->dir.'/report.xml', '<testsuites><testsuite>'.$cases.'</testsuite></testsuites>');

        return ($this->runEvidence)('record', 'report.xml', 'sqlite', 'primary');
    };

    $result = $record($first.$second.$transport.str_replace('unrelated', "\xe8\xe9", $other));
    expect($result->isSuccessful())->toBeTrue()
        ->and($result->getOutput())->not->toContain('shared prefix', 'fixture', 'OrderTest');
    $data = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($data['cases'])->toHaveCount(3)
        ->and($data['cases'][hash('sha256', "Tests\\Commerce\\OrderTest\0".$name.'one')])->toBe('pass')
        ->and($data['cases'][hash('sha256', "Tests\\Commerce\\OrderTest\0".$name.'two')])->toBe('skip')
        ->and($record(str_replace('one', "\xe8\xe9", $first).$transport)->isSuccessful())->toBeFalse()
        ->and($record($first.$first.$transport)->isSuccessful())->toBeFalse()
        ->and($record($first)->isSuccessful())->toBeFalse()
        ->and($record($first.str_replace('/>', '><failure/></testcase>', $transport))->isSuccessful())->toBeFalse();
});

it('joins disjoint MySQL cases and requires a passing engine for each case on each PHP version', function (string $change, bool $success): void {
    $first = hash('sha256', 'primary');
    $second = hash('sha256', 'lifecycle');
    foreach (['8.4', '8.5'] as $php) {
        foreach (['sqlite-primary', 'pgsql-primary', 'mariadb-primary', 'mysql-primary', 'mysql-commerce-lifecycle'] as $job) {
            $lane = "{$php}-{$job}";
            $cases = match ($job) {
                'mysql-primary' => [$first => 'pass'],
                'mysql-commerce-lifecycle' => [$second => 'pass'],
                default => [$first => 'pass', $second => 'skip'],
            };
            $data = ['commit' => str_repeat('a', 40), 'run' => '123', 'attempt' => '1', 'lane' => $lane, 'cases' => $cases];
            if ($lane === '8.5-mysql-commerce-lifecycle') {
                match ($change) {
                    'skip' => $data['cases'][$second] = 'skip',
                    'wrong case' => $data['cases'] = [hash('sha256', 'other') => 'pass'],
                    'overlap' => $data['cases'][$first] = 'pass',
                    'attempt' => $data['attempt'] = '2',
                    'commit' => $data['commit'] = str_repeat('b', 40),
                    'lane' => $data['lane'] = '8.4-mysql-commerce-lifecycle',
                    'none' => null,
                };
            }
            File::makeDirectory($this->dir."/commerce-1-{$lane}");
            File::put($this->dir."/commerce-1-{$lane}/cases.json", json_encode($data, JSON_THROW_ON_ERROR));
        }
    }

    $result = ($this->runEvidence)('compare', '.', str_repeat('a', 40), '123', '1');
    expect($result->isSuccessful())->toBe($success);
})->with([
    ['none', true], ['skip', false], ['wrong case', false], ['overlap', false],
    ['attempt', false], ['commit', false], ['lane', false],
]);
