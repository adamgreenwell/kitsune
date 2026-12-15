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
    $this->dir = sys_get_temp_dir().'/kitsune-runtime-inventory-'.bin2hex(random_bytes(8));
    File::makeDirectory($this->dir.'/app/vendor/composer', 0700, true);
    File::put($this->dir.'/app/composer.json', '{"name":"kitsune/kitsune","require":{"kitsune/core":"@dev"}}');
    File::put($this->dir.'/app/vendor/autoload.php', '<?php touch('.var_export($this->dir.'/booted', true).');');
    $this->versions = [
        ['name' => 'kitsune/person', 'version' => '1.2.0+1'],
        ['name' => 'kitsune/core', 'version' => 'dev-'.str_repeat('a', 40)],
    ];
    foreach ($this->versions as $record) {
        $directory = $this->dir.'/app/vendor/'.$record['name'];
        File::makeDirectory($directory, 0700, true);
        File::put($directory.'/composer.json', json_encode(['name' => $record['name']], JSON_THROW_ON_ERROR));
    }
});

afterEach(function (): void {
    File::deleteDirectory($this->dir);
});

function runtimeInventoryArchive(string $directory, string $file, array $locked, array|string $installed): string
{
    File::put($directory.'/app/composer.lock', json_encode(['packages' => $locked], JSON_THROW_ON_ERROR));
    File::put($directory.'/app/vendor/composer/installed.json', is_string($installed) ? $installed : json_encode(['packages' => $installed], JSON_THROW_ON_ERROR));
    (new Process(['/usr/bin/tar', '-czf', $directory.'/'.$file, '-C', $directory.'/app', '.'], env: ['COPYFILE_DISABLE' => '1']))->mustRun();

    return implode("\t", ['artifact', $file, 'native', 'any', filesize($directory.'/'.$file), hash_file('sha256', $directory.'/'.$file)]);
}

function qualifyRuntimeInventory(string $directory, array $artifacts): Process
{
    $commit = str_repeat('a', 40);
    $rows = [
        'kitsune-release-manifest-v1', "version\tv1.0.0-test.1", "channel\ttest", "source\t$commit",
        "tree\t$commit", "signature\trsa-pkcs1-sha256", ...$artifacts,
    ];
    foreach (['commerce' => 'excluded', 'core' => 'split', 'kitsune' => 'bundled', 'person' => 'bundled'] as $package => $publication) {
        $name = 'kitsune/'.$package;
        $hash = hash('sha256', json_encode(['name' => $name], JSON_THROW_ON_ERROR));
        $version = $package === 'person' ? '1.2.0+1' : 'dev-'.$commit;
        $rows[] = implode("\t", ['package', $name, $version, $commit, $hash, $publication]);
    }
    File::put($directory.'/manifest', implode("\n", $rows)."\n");
    $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/release-artifacts.php', 'qualify-runtime',
        '--manifest='.$directory.'/manifest', '--directory='.$directory]);
    $process->run();

    return $process;
}

it('checks every native archive without loading its PHP and binds the result to the manifest', function (): void {
    $rows = [];
    foreach (['a.tar.gz', 'b.tar.gz'] as $filename) {
        $rows[] = runtimeInventoryArchive($this->dir, $filename, $this->versions, array_reverse($this->versions));
    }
    $process = qualifyRuntimeInventory($this->dir, $rows);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and(file_exists($this->dir.'/booted'))->toBeFalse();
    $versions = ['kitsune/core' => $this->versions[1]['version'], 'kitsune/person' => '1.2.0+1'];
    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'manifest_sha256' => hash_file('sha256', $this->dir.'/manifest'),
        'runtimes' => ['a.tar.gz' => $versions, 'b.tar.gz' => $versions],
    ]);
});

it('refuses an inconsistent second archive without emitting a partial report', function (string $change): void {
    $first = runtimeInventoryArchive($this->dir, 'a.tar.gz', $this->versions, $this->versions);
    $locked = $installed = $this->versions;
    match ($change) {
        'two matching inventories with the wrong version' => $locked[1]['version'] = $installed[1]['version'] = '1.2.0',
        'lost build metadata' => $locked[0]['version'] = $installed[0]['version'] = '1.2.0',
        'wrong installed version' => $installed[1]['version'] = '1.2.1',
        'duplicate' => $installed[] = $installed[0],
        'malformed record' => $locked[] = ['name' => 'kitsune/person'],
        'unknown' => $installed[] = $locked[] = ['name' => 'kitsune/unknown', 'version' => '1.0.0'],
        'excluded' => $installed[] = $locked[] = ['name' => 'kitsune/commerce', 'version' => 'dev-'.str_repeat('a', 40)],
        'missing bundled dependency' => $installed = $locked = [$locked[1]],
        'missing vendor directory' => File::deleteDirectory($this->dir.'/app/vendor/kitsune'),
        'extra vendor files' => File::makeDirectory($this->dir.'/app/vendor/kitsune/extra'),
        'mixed case requirement' => File::put($this->dir.'/app/composer.json', '{"name":"kitsune/kitsune","require":{"Kitsune/Missing":"@dev"}}'),
        'missing required dependency' => File::put($this->dir.'/app/composer.json', '{"name":"kitsune/kitsune","require":{"kitsune/another":"@dev"}}'),
        'missing core' => $installed = $locked = [$locked[0]],
        'unexpected root dependency' => $installed[] = $locked[] = ['name' => 'kitsune/kitsune', 'version' => '1.0.0'],
        'wrong root' => File::put($this->dir.'/app/composer.json', '{"name":"another/root","require":{}}'),
        'modified bundled manifest' => File::append($this->dir.'/app/vendor/kitsune/person/composer.json', "\n"),
        'wrong split identity' => File::put($this->dir.'/app/vendor/kitsune/core/composer.json', '{"name":"kitsune/person"}'),
    };
    $second = runtimeInventoryArchive($this->dir, 'b.tar.gz', $locked, $installed);
    $process = qualifyRuntimeInventory($this->dir, [$first, $second]);
    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('refused')
        ->and(file_exists($this->dir.'/booted'))->toBeFalse();
})->with(['two matching inventories with the wrong version', 'lost build metadata', 'wrong installed version', 'duplicate',
    'malformed record', 'unknown', 'excluded', 'missing bundled dependency', 'missing core', 'missing vendor directory', 'extra vendor files', 'mixed case requirement', 'missing required dependency', 'unexpected root dependency',
    'wrong root', 'modified bundled manifest', 'wrong split identity']);

it('refuses invalid JSON in the installed inventory without emitting a success report', function (): void {
    $row = runtimeInventoryArchive($this->dir, 'bad.tar.gz', $this->versions, '{');
    $process = qualifyRuntimeInventory($this->dir, [$row]);
    expect($process->getExitCode())->toBe(1)->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('refused');
});

it('requires a native runtime and verifies its digest before inspecting it', function (): void {
    $row = runtimeInventoryArchive($this->dir, 'a.tar.gz', $this->versions, $this->versions);
    $noRuntime = qualifyRuntimeInventory($this->dir, [str_replace("\tnative\t", "\tprovenance\t", $row)]);
    expect($noRuntime->getExitCode())->toBe(1)->and($noRuntime->getErrorOutput())->toContain('at least one native runtime');
    File::put($this->dir.'/a.tar.gz', str_repeat('x', filesize($this->dir.'/a.tar.gz')));
    $changed = qualifyRuntimeInventory($this->dir, [$row]);
    expect($changed->getExitCode())->toBe(1)->and($changed->getErrorOutput())->toContain('checksum');
});
