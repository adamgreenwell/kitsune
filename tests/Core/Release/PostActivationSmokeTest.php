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
    $this->dir = realpath(sys_get_temp_dir()).'/kitsune-smoke-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->dir.'/bin', 0755, true);
    File::put($this->dir.'/bin/curl', <<<'BASH'
    #!/bin/bash
    printf '%s\n' "$@" >> "$SMOKE_CURL_LOG"
    case "${!#}" in
      */up) status=$UP_STATUS; transport=$UP_TRANSPORT ;;
      */admin/login) status=$LOGIN_STATUS; transport=$LOGIN_TRANSPORT ;;
      *) exit 89 ;;
    esac
    printf '%s' "$status"
    if (( transport )); then
      printf '%s\n' 'private transport detail' >&2
    fi
    exit "$transport"
    BASH);
    chmod($this->dir.'/bin/curl', 0755);
});

afterEach(function (): void {
    File::deleteDirectory($this->dir);
});

/**
 * Run the operator command with curl replaced by the fixture executable.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $responses
 */
function postActivationSmoke(string $dir, array $arguments, array $responses = []): Process
{
    $process = new Process(
        ['/bin/bash', dirname(__DIR__, 3).'/deploy/post-activation-smoke.sh', ...$arguments],
        $dir,
        array_replace(array_fill_keys(array_keys(getenv() + $_ENV), false), [
            'PATH' => $dir.'/bin',
            'SMOKE_CURL_LOG' => $dir.'/curl.log',
            'UP_STATUS' => '200',
            'UP_TRANSPORT' => '0',
            'LOGIN_STATUS' => '200',
            'LOGIN_TRANSPORT' => '0',
        ], $responses),
    );
    $process->setTimeout(25);
    $process->run();

    return $process;
}

it('requests only the two anonymous HTTPS GETs with bounded transport settings', function (string $origin, string $normalized): void {
    $process = postActivationSmoke($this->dir, [$origin]);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe("/up HTTP 200\n/admin/login HTTP 200\nPost-activation smoke passed.\n")
        ->and($process->getErrorOutput())->toBe('');

    $options = [
        '--disable', '--silent', '--request', 'GET', '--proto', '=https',
        '--max-redirs', '0', '--connect-timeout', '5', '--max-time', '10',
        '--output', '/dev/null', '--write-out', '%{http_code}', '--url',
    ];

    expect(file($this->dir.'/curl.log', FILE_IGNORE_NEW_LINES))->toBe([
        ...$options, $normalized.'/up',
        ...$options, $normalized.'/admin/login',
    ]);
})->with([
    'hostname' => ['https://stage.example.test', 'https://stage.example.test'],
    'explicit port and trailing slash' => ['https://stage.example.test:8443/', 'https://stage.example.test:8443'],
    'IPv6 origin' => ['https://[::1]:443', 'https://[::1]:443'],
    'uncompressed IPv6' => ['https://[2001:db8:1:2:3:4:5:6]', 'https://[2001:db8:1:2:3:4:5:6]'],
    'IPv6 with an IPv4 tail' => ['https://[::ffff:192.0.2.1]/', 'https://[::ffff:192.0.2.1]'],
]);

it('refuses invalid origins before starting curl', function (array $arguments): void {
    $process = postActivationSmoke($this->dir, $arguments);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('Usage:')
        ->and(File::exists($this->dir.'/curl.log'))->toBeFalse();
})->with([
    'no origin' => [[]],
    'extra argument' => [['https://stage.example.test', 'https://extra.example.test']],
    'HTTP origin' => [['http://stage.example.test']],
    'path' => [['https://stage.example.test/kitsune']],
    'query' => [['https://stage.example.test?sample=1']],
    'fragment' => [['https://stage.example.test#sample']],
    'user information' => [['https://operator@stage.example.test']],
    'zero port' => [['https://stage.example.test:0']],
    'out-of-range port' => [['https://stage.example.test:65536']],
    'triple colon' => [['https://[:::]']],
    'short IPv6 without compression' => [['https://[f:f:f]:443']],
    'multiple compression markers' => [['https://[2001::db8::1]']],
    'overfull compressed IPv6' => [['https://[2001:db8:1:2:3:4:5::6]']],
    'invalid IPv4 tail' => [['https://[::ffff:192.0.2.256]']],
]);

it('reports indeterminate product readiness when either route is unavailable', function (string $health, string $login): void {
    $process = postActivationSmoke($this->dir, ['https://stage.example.test'], [
        'UP_STATUS' => $health,
        'LOGIN_STATUS' => $login,
    ]);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe("/up HTTP $health\n/admin/login HTTP $login\n")
        ->and($process->getErrorOutput())->toBe("Post-activation smoke: product readiness is indeterminate.\n");
})->with([
    'Access sign-in redirect' => ['200', '302'],
    'maintenance response' => ['503', '503'],
    'Access refusal' => ['200', '403'],
]);

it('reports transport failure even if curl has received an HTTP status, and checks the other route', function (string $exit): void {
    $process = postActivationSmoke($this->dir, ['https://stage.example.test'], [
        'UP_TRANSPORT' => $exit,
    ]);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe("/admin/login HTTP 200\n")
        ->and($process->getErrorOutput())->toBe(
            "/up did not complete an HTTPS request (curl exit $exit).\n"
            ."Post-activation smoke: product readiness is indeterminate.\n",
        );
})->with([
    'partial transfer' => ['18'],
    'timeout' => ['28'],
    'TLS verification failure' => ['60'],
]);

it('treats a missing HTTP status as indeterminate', function (): void {
    $process = postActivationSmoke($this->dir, ['https://stage.example.test'], [
        'LOGIN_STATUS' => '000',
    ]);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe("/up HTTP 200\n")
        ->and($process->getErrorOutput())->toBe(
            "/admin/login returned no valid HTTP status.\n"
            ."Post-activation smoke: product readiness is indeterminate.\n",
        );
});
