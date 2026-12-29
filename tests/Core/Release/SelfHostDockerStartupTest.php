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
    $this->checkout = dirname(__DIR__, 3);
    $this->state = realpath(sys_get_temp_dir()).'/kitsune-docker-origin-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->state);
});

afterEach(function (): void {
    File::deleteDirectory($this->state);
});

function dockerProfileSection(string $checkout, string $script, string $start, string $end): string
{
    $shell = file_get_contents($checkout.'/deploy/self-host/docker/'.$script);
    $initial = strpos($shell, $start);
    expect($initial)->not->toBeFalse();
    $final = strpos($shell, $end, $initial);
    expect($final)->not->toBeFalse();

    return substr($shell, $initial, $final - $initial);
}

it('checks the initial origin before publishing the install receipt', function (string $url, bool $valid): void {
    $startup = dockerProfileSection($this->checkout, 'start.sh', 'if [ ! -e "$config" ]; then', '# Read the serving scheme');
    $fixture = <<<'BASH'
    set -euo pipefail
    state=$1
    config=$state/.env
    database=$state/database.sqlite
    storage=$state/storage
    installed=$state/.installed
    image_release=$state
    KITSUNE_APP_URL=$2
    refuse() { printf '%s\n' "$1" >&2; exit 1; }
    publish_record() { echo 'ready to persist'; exit 90; }

    BASH;
    $process = new Process(['bash', '-c', $fixture.$startup, 'fixture', $this->state, $url], $this->checkout);
    $process->run();

    if ($valid) {
        expect($process->getExitCode())->toBe(90)
            ->and($process->getOutput())->toBe("ready to persist\n");
    } else {
        expect($process->getExitCode())->toBe(1)
            ->and($process->getOutput())->toBe('')
            ->and($process->getErrorOutput())->toBe("KITSUNE_APP_URL must be an HTTP or HTTPS origin\n");
    }

    expect(scandir($this->state))->toBe(['.', '..']);
})->with([
    'malformed IPv6' => ['https://[f:f:f]:8080', false],
    'valid IPv6' => ['https://[::1]:8080', true],
    'IPv6 with an IPv4 tail' => ['https://[::ffff:192.0.2.1]:8080', true],
    'default local origin' => ['http://localhost:8080', true],
    'zero port' => ['https://[::1]:0', false],
    'subpath' => ['https://[::1]:8080/admin', false],
]);

it('checks the saved origin before starting services and preserves the configuration', function (string $url, bool $valid): void {
    $startup = dockerProfileSection($this->checkout, 'start.sh', 'origin=$(php -r', 'scheme=${origin%%:*}');
    $config = $this->state.'/.env';
    $database = $this->state.'/database.sqlite';
    $key = base64_encode(str_repeat('x', 32));
    $content = "APP_KEY=base64:$key\nAPP_URL=\"$url\"\nAPP_ENV=production\nAPP_DEBUG=false\n"
        ."DB_CONNECTION=sqlite\nDB_DATABASE=$database\n";
    File::put($config, $content);
    $fixture = <<<'BASH'
    set -euo pipefail
    config=$1
    database=$2
    refuse() { printf '%s\n' "$1" >&2; exit 1; }

    BASH;
    $process = new Process(
        ['bash', '-c', $fixture.$startup.'printf "%s\n" "$origin"', 'fixture', $config, $database],
        $this->checkout,
    );
    $process->run();

    expect($process->getExitCode())->toBe($valid ? 0 : 1)
        ->and($process->getOutput())->toBe($valid ? "https:8080\n" : '')
        ->and($process->getErrorOutput())->toBe($valid ? '' : "review the private volume configuration, APP_URL origin, APP_KEY and SQLite path\n")
        ->and(File::get($config))->toBe($content)
        ->and(File::exists($database))->toBeFalse();
})->with([
    'malformed IPv6' => ['https://[f:f:f]:8080', false],
    'unclosed IPv6 bracket' => ['https://[::1x:8080', false],
    'unbracketed IPv6' => ['https://::1:8080', false],
    'valid IPv6' => ['https://[::1]:8080', true],
    'IPv6 with an IPv4 tail' => ['https://[::ffff:192.0.2.1]:8080', true],
    'DNS hostname' => ['https://preview.example.test:8080', true],
    'subpath' => ['https://preview.example.test:8080/install-preview', false],
    'query' => ['https://preview.example.test:8080?mode=preview', false],
    'fragment' => ['https://preview.example.test:8080#preview', false],
]);

it('uses the same IPv6 origin for Docker upgrade readiness', function (string $url, ?string $endpoint): void {
    $readback = dockerProfileSection($this->checkout, 'upgrade.sh', 'endpoint=$(docker exec', 'read -r scheme hostname');
    $readback = strtr($readback, [
        '"/srv/kitsune/vendor/autoload.php"' => '"vendor/autoload.php"',
        '"/var/lib/kitsune/.env"' => '$argv[1]',
    ]);
    $config = $this->state.'/.env';
    File::put($config, "APP_URL=$url\n");

    // Substitute the disposable configuration path where Docker would mount the saved file.
    $fixture = <<<'BASH'
    set -euo pipefail
    config=$1
    active=fixture
    docker() { shift 2; "$@" "$config"; }
    refuse() { printf '%s\n' "$1" >&2; exit 1; }

    BASH;
    $process = new Process(
        ['bash', '-c', $fixture.$readback.'printf "%s\n" "$endpoint"', 'fixture', $config],
        $this->checkout,
    );
    $process->run();

    expect($process->getExitCode())->toBe($endpoint === null ? 1 : 0)
        ->and($process->getOutput())->toBe($endpoint === null ? '' : "$endpoint\n")
        ->and($process->getErrorOutput())->toBe($endpoint === null ? "the target origin cannot be used for health readback\n" : '');
})->with([
    'IPv6 with an IPv4 tail' => ['https://[::ffff:192.0.2.1]:8080', 'https [::ffff:192.0.2.1] 8080 https://[::ffff:192.0.2.1]:8080'],
    'malformed IPv6' => ['https://[f:f:f]:8080', null],
]);

it('checks Docker upgrade mounts and layer changes together', function (string $mounts, string $changes, string $error): void {
    $profile = dockerProfileSection($this->checkout, 'upgrade.sh', 'profile_mounts() {', 'profile_mounts "$origin_container"');
    $fixture = <<<'BASH'
    set -euo pipefail
    data=fixture
    mounts_fixture=$1
    changes_fixture=$2
    refuse() { printf '%s\n' "$1" >&2; exit 1; }
    docker() {
        case "$1:$2" in
            inspect:--type) printf '/var/lib/kitsune volume fixture true\n%s\n' "$mounts_fixture" ;;
            inspect:--format) echo '["/usr/bin/tini","--","/usr/local/bin/kitsune-start"] www-data' ;;
            diff:fixture) printf '%s\n' "$changes_fixture" ;;
            *) exit 2 ;;
        esac
    }

    BASH;
    $process = new Process(['bash', '-c', $fixture.$profile.'profile_mounts fixture; profile_layer fixture', 'fixture', $mounts, $changes]);
    expect($process->run())->toBe($error === '' ? 0 : 1)
        ->and($process->getOutput())->toBe('')
        ->and(trim($process->getErrorOutput()))->toBe($error);
})->with(function (): iterable {
    $directory = '/run/kitsune-tls bind  false';
    $certificate = '/run/kitsune-tls/fullchain.pem bind  false';
    $key = '/run/kitsune-tls/privkey.pem bind  false';
    $pair = "$certificate\n$key";
    $parents = "C /run\nA /run/kitsune-tls";
    $files = "$parents\nA /run/kitsune-tls/fullchain.pem\nA /run/kitsune-tls/privkey.pem";

    $incomplete = 'mount either the read-only TLS directory or both read-only TLS files';
    $unexpected = 'the container uses additional mounts or does not own the selected writable data volume';
    $edited = 'the selected container has local changes outside runtime cache paths';

    yield 'HTTP with runtime cache' => ['', 'A /tmp/kitsune-scheme', ''];
    yield 'read-only directory' => [$directory, $parents, ''];
    yield 'separate read-only files' => [$pair, $files, ''];
    yield 'reverse inspect order' => ["$key\n$certificate", $files, ''];
    yield 'only certificate' => [$certificate, '', $incomplete];
    yield 'only key' => [$key, '', $incomplete];
    yield 'writable key' => ["$certificate\n/run/kitsune-tls/privkey.pem bind  true", '', $unexpected];
    yield 'overlapping mounts' => ["$directory\n$pair", '', $incomplete];
    yield 'extra mount' => ["$pair\n/run/kitsune-tls/other bind  false", '', $unexpected];
    yield 'parents without TLS mounts' => ['', $parents, $edited];
    yield 'unmounted files' => ['', $files, $edited];
    yield 'directory with local files' => [$directory, $files, $edited];
    yield 'unrelated TLS file' => [$pair, "$files\nA /run/kitsune-tls/other", $edited];
    yield 'edited application' => [$pair, "$files\nC /srv/kitsune/public/index.php", $edited];
});

it('keeps recovery writable and mounts all three volumes read-only for verification', function (string $phase, string $suffix): void {
    $selection = dockerProfileSection($this->checkout, 'upgrade.sh', 'volume_mode=', 'if [[ "$phase" == confirm-private');
    $mounts = dockerProfileSection($this->checkout, 'upgrade.sh', 'exec docker run', '    --tmpfs /tmp:');
    $fixture = <<<'BASH'
    set -euo pipefail
    phase=$1
    controls=/controls
    data=original
    custody=private
    worker=(--rm)
    local_volume() { test "$1" = copy; }
    docker() { test "$1" = ps; }

    BASH;
    $script = $fixture.$selection.str_replace('exec docker run', 'printf "%s\n"', $mounts).'--end';
    $process = new Process(['bash', '-c', $script, 'fixture', $phase, '', '', '', '', '', 'copy'], $this->checkout);
    $process->mustRun();
    $arguments = explode("\n", $process->getOutput());
    expect($arguments)->toContain(
        "type=volume,src=original,dst=/var/lib/kitsune,volume-nocopy$suffix",
        "type=volume,src=private,dst=/custody,volume-nocopy$suffix",
        "type=volume,src=copy,dst=/restored,volume-nocopy$suffix",
        'type=bind,src=/controls,dst=/controls,readonly',
    );
})->with([['recover', ''], ['verify-recovery', ',readonly']]);
