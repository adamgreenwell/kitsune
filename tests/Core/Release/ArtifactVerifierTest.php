<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Kitsune\Release\ExtensionReleaseQualification;
use Kitsune\Release\Manifest;
use Kitsune\Release\Signature;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/kitsune-artifact-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->dir, 0700);
    File::put($this->dir.'/fixture.tar', 'fixture');
    $this->manifest = "kitsune-release-manifest-v1\nversion\tv1.0.0-test.213\nchannel\ttest\n"
        ."source\t".str_repeat('a', 40)."\ntree\t".str_repeat('b', 40)."\nsignature\trsa-pkcs1-sha256\n"
        ."artifact\tfixture.tar\tprovenance\tany\t7\t".hash('sha256', 'fixture')."\n"
        ."package\tkitsune/core\tdev-".str_repeat('a', 40)."\t".str_repeat('a', 40)."\t".str_repeat('c', 64)."\tsplit\n";
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
    $public = openssl_pkey_get_details($key)['key'];
    openssl_sign($this->manifest, $signature, $key, OPENSSL_ALGO_SHA256);
    $this->passphrase = bin2hex(random_bytes(24));
    openssl_pkey_export($key, $this->encryptedPrivateKey, $this->passphrase);
    File::put($this->dir.'/release.manifest', $this->manifest);
    File::put($this->dir.'/release.sig', $signature);
    File::put($this->dir.'/release.pub', $public);
    require_once dirname(__DIR__, 3).'/bin/release/Manifest.php';
    require_once dirname(__DIR__, 3).'/bin/release/Signature.php';
    require_once dirname(__DIR__, 3).'/bin/release/ExtensionReleaseQualification.php';
    $this->pin = Signature::fingerprint($public);
});

afterEach(function (): void {
    File::deleteDirectory($this->dir);
});

/** Execute the shipped command; no network, extraction, secret argument or service. */
function artifactVerifyCommand(string $directory, string $pin, array $extra = []): Process
{
    $process = new Process([
        PHP_BINARY, dirname(__DIR__, 3).'/bin/release-artifacts.php', 'verify',
        '--manifest='.$directory.'/release.manifest', '--signature='.$directory.'/release.sig',
        '--key='.$directory.'/release.pub', '--fingerprint='.$pin,
        '--version=v1.0.0-test.213', '--channel=test', '--directory='.$directory, ...$extra,
    ]);
    $process->run();

    return $process;
}

it('authenticates all artifact bytes through the shipped standalone command', function (): void {
    $process = artifactVerifyCommand($this->dir, $this->pin);

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    $receipt = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($receipt['verified'])->toBeTrue()
        ->and($receipt['version'])->toBe('v1.0.0-test.213')
        ->and($receipt['artifact_count'])->toBe(1)
        ->and(File::get($this->dir.'/fixture.tar'))->toBe('fixture');
});

it('does not mistake its own input access-time updates for changed content', function (): void {
    foreach (File::files($this->dir) as $file) {
        touch($file->getPathname(), $file->getMTime(), 1);
    }
    $process = artifactVerifyCommand($this->dir, $this->pin);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('refuses tampered, missing or indirect artifact bytes without writing or executing', function (string $change): void {
    match ($change) {
        'same-size corruption' => File::put($this->dir.'/fixture.tar', 'changed'),
        'truncated' => File::put($this->dir.'/fixture.tar', 'short'),
        'missing' => unlink($this->dir.'/fixture.tar'),
        'symlink' => (function (): void {
            rename($this->dir.'/fixture.tar', $this->dir.'/other');
            symlink($this->dir.'/other', $this->dir.'/fixture.tar');
        })(),
        'hardlink' => link($this->dir.'/fixture.tar', $this->dir.'/other'),
        'directory' => (function (): void {
            unlink($this->dir.'/fixture.tar');
            mkdir($this->dir.'/fixture.tar');
        })(),
    };

    $before = File::get($this->dir.'/release.manifest');
    $process = artifactVerifyCommand($this->dir, $this->pin);
    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('refused')
        ->and(File::get($this->dir.'/release.manifest'))->toBe($before)
        ->and(file_exists($this->dir.'/executed'))->toBeFalse();
})->with(['same-size corruption', 'truncated', 'missing', 'symlink', 'hardlink', 'directory']);

it('does not accept missing or oversized control files, duplicate options or execution requests', function (string $change): void {
    $extra = [];
    match ($change) {
        'missing signature' => unlink($this->dir.'/release.sig'),
        'missing key' => unlink($this->dir.'/release.pub'),
        'oversized manifest' => File::put($this->dir.'/release.manifest', str_repeat('x', 65537)),
        'duplicate option' => $extra = ['--channel=stable'],
        'execute request' => $extra = ['--execute'],
    };

    $process = artifactVerifyCommand($this->dir, $this->pin, $extra);
    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getOutput())->toBe('')
        ->and(file_exists($this->dir.'/executed'))->toBeFalse();
})->with(['missing signature', 'missing key', 'oversized manifest', 'duplicate option', 'execute request']);

/** @return array{int, string, string} */
function artifactSignCommand(string $directory, string $pin, string $encrypted, string $passphrase, string $version, string $channel, array $extra = []): array
{
    $process = proc_open([
        PHP_BINARY, dirname(__DIR__, 3).'/bin/release-artifacts.php', 'sign',
        '--manifest='.$directory.'/release.manifest', '--key='.$directory.'/release.pub',
        '--fingerprint='.$pin, '--version='.$version, '--channel='.$channel, ...$extra,
    ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'r']], $pipes);
    fwrite($pipes[0], $encrypted);
    fclose($pipes[0]);
    fwrite($pipes[3], $passphrase);
    fclose($pipes[3]);
    $signature = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    return [proc_close($process), $signature, $error];
}

it('signs through stdin and fd3 without a secret file or secret argument', function (): void {
    [$exit, $signature, $error] = artifactSignCommand(
        $this->dir, $this->pin, $this->encryptedPrivateKey, $this->passphrase, 'v1.0.0-test.213', 'test',
    );
    expect($exit)->toBe(0)->and($error)->toBe('')->and(strlen($signature))->toBe(384)
        ->and(openssl_verify($this->manifest, $signature, File::get($this->dir.'/release.pub'), OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(File::files($this->dir))->toHaveCount(4);
});

it('requires an independent compatibility qualification for the exact stable release manifest', function (): void {
    $stable = str_replace(
        ['v1.0.0-test.213', "channel\ttest", 'dev-'.str_repeat('a', 40)],
        ['v1.2.0+build.1', "channel\tstable", '1.2.0'],
        $this->manifest,
    );
    File::put($this->dir.'/release.manifest', $stable);
    $sign = fn (array $extra = [], string $version = 'v1.2.0+build.1'): array => artifactSignCommand(
        $this->dir, $this->pin, $this->encryptedPrivateKey, $this->passphrase, $version, 'stable', $extra,
    );

    [$exit, $signature, $error] = $sign();
    expect($exit)->toBe(1)->and($signature)->toBe('')->and($error)->toContain('compatibility qualification');

    $statement = ExtensionReleaseQualification::statement(Manifest::parse($stable), null);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
    $public = openssl_pkey_get_details($key)['key'];
    openssl_sign($statement, $approval, $key, OPENSSL_ALGO_SHA256);
    File::put($this->dir.'/qualification.json', $statement);
    File::put($this->dir.'/qualification.sig', $approval);
    File::put($this->dir.'/qualification.pub', $public);
    $options = [
        '--qualification='.$this->dir.'/qualification.json',
        '--qualification-signature='.$this->dir.'/qualification.sig',
        '--qualification-key='.$this->dir.'/qualification.pub',
        '--qualification-fingerprint='.Signature::fingerprint($public),
    ];

    [$exit, $signature, $error] = $sign($options);
    expect($exit)->toBe(0)->and($error)->toBe('')
        ->and(openssl_verify($stable, $signature, File::get($this->dir.'/release.pub'), OPENSSL_ALGO_SHA256))->toBe(1);

    File::put($this->dir.'/release.manifest', str_replace(str_repeat('b', 40), str_repeat('d', 40), $stable));
    [$exit, $signature, $error] = $sign($options);
    expect($exit)->toBe(1)->and($signature)->toBe('')->and($error)->toContain('differs from the selected release manifest');

    $patch = str_replace("version\tv1.2.0+build.1\n", "version\tv1.2.1\n", $stable);
    File::put($this->dir.'/release.manifest', $patch);
    $statement = ExtensionReleaseQualification::statement(Manifest::parse($patch), Manifest::parse($stable));
    openssl_sign($statement, $approval, $key, OPENSSL_ALGO_SHA256);
    File::put($this->dir.'/qualification.json', $statement);
    File::put($this->dir.'/qualification.sig', $approval);

    [$exit, $signature, $error] = $sign([...$options, '--published-manifest-sha256='.hash('sha256', 'another published release')], 'v1.2.1');
    expect($exit)->toBe(1)->and($signature)->toBe('')->and($error)->toContain('published baseline');

    [$exit, $signature, $error] = $sign([...$options, '--published-manifest-sha256='.hash('sha256', $stable)], 'v1.2.1');
    expect($exit)->toBe(0)->and($error)->toBe('')
        ->and(openssl_verify($patch, $signature, File::get($this->dir.'/release.pub'), OPENSSL_ALGO_SHA256))->toBe(1);
});

it('refuses a stale or inapplicable previous-major compatibility baseline', function (string $publishedVersion, string $version, string $diagnostic): void {
    $first = str_replace(
        ['v1.0.0-test.213', "channel\ttest", 'dev-'.str_repeat('a', 40)],
        [$publishedVersion, "channel\tstable", substr($publishedVersion, 1)],
        $this->manifest,
    );
    $candidate = str_replace("version\t{$publishedVersion}\n", "version\t{$version}\n", $first);

    expect(fn () => ExtensionReleaseQualification::statement(Manifest::parse($candidate), Manifest::parse($first)))
        ->toThrow(InvalidArgumentException::class, $diagnostic);
})->with([
    ['v1.2.0', 'v1.2.0+build.2', 'earlier published stable extension contract version'],
    ['v1.2.0', 'v2.0.1', 'previous-major baseline is only allowed for the first release'],
    ['v1.2.0', 'v2.1.0', 'previous-major baseline is only allowed for the first release'],
    ['v1.2.0', 'v3.0.0', 'previous-major baseline is only allowed for the first release'],
    ['v8.2.0', 'v10.0.0', 'previous-major baseline is only allowed for the first release'],
]);

it('allows a previous-major baseline for the first release in the next major', function (string $publishedVersion, string $version): void {
    $first = str_replace(
        ['v1.0.0-test.213', "channel\ttest", 'dev-'.str_repeat('a', 40)],
        [$publishedVersion, "channel\tstable", substr($publishedVersion, 1)],
        $this->manifest,
    );
    $candidate = str_replace("version\t{$publishedVersion}\n", "version\t{$version}\n", $first);

    expect(ExtensionReleaseQualification::statement(Manifest::parse($candidate), Manifest::parse($first)))
        ->toContain('"published_manifest_sha256":"'.hash('sha256', $first).'"');
})->with([
    ['v1.2.0', 'v2.0.0'],
    ['v1.2.0', 'v2.0.0+build.2'],
    ['v9.3.0', 'v10.0.0'],
]);
