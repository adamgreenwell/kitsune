<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Release\SelfHostNativeHost;

require_once dirname(__DIR__, 3).'/bin/release/Files.php';
require_once dirname(__DIR__, 3).'/bin/release/SelfHostNativeHost.php';

it('requires mutually consistent systemd unit status before native maintenance', function (): void {
    $maskedAndStopped = "MainPID=0\nControlPID=0\nLoadState=masked\nActiveState=inactive\nSubState=dead\n";
    expect(fn () => SelfHostNativeHost::requireStoppedService($maskedAndStopped))->not->toThrow(RuntimeException::class);
    foreach ([
        str_replace('LoadState=masked', 'LoadState=loaded', $maskedAndStopped),
        str_replace('ActiveState=inactive', 'ActiveState=active', $maskedAndStopped),
        str_replace('MainPID=0', 'MainPID=44', $maskedAndStopped),
        str_replace('ControlPID=0', 'ControlPID=45', $maskedAndStopped),
        str_replace('SubState=dead', 'SubState=stop-sigterm', $maskedAndStopped),
        $maskedAndStopped."ActiveState=active\n",
    ] as $status) {
        expect(fn () => SelfHostNativeHost::requireStoppedService($status))->toThrow(RuntimeException::class, 'must be masked, inactive');
    }
});

it('requires both loopback listeners to belong to the installed Nginx master', function (): void {
    $ipv4 = 'LISTEN 0 511 127.0.0.1:8080 0.0.0.0:* users:(("nginx",pid=134,fd=5),("nginx",pid=123,fd=5))';
    $ipv6 = 'LISTEN 0 511 [::1]:8080 [::]:* users:(("nginx",pid=123,fd=6))';
    expect(fn () => SelfHostNativeHost::requireOwnedListeners("$ipv6\n$ipv4\n", '123'))->not->toThrow(RuntimeException::class)
        ->and(fn () => SelfHostNativeHost::requireOwnedListeners("$ipv4\n$ipv6", '12'))->toThrow(RuntimeException::class, 'not owned')
        ->and(fn () => SelfHostNativeHost::requireOwnedListeners($ipv4, '123'))->toThrow(RuntimeException::class, 'both native loopback')
        ->and(fn () => SelfHostNativeHost::requireOwnedListeners(str_replace('127.0.0.1', '0.0.0.0', "$ipv4\n$ipv6"), '123'))
        ->toThrow(RuntimeException::class, 'both native loopback');
});

it('keeps the native installer and upgrade host on the same installer lock', function (): void {
    $installer = file_get_contents(dirname(__DIR__, 3).'/deploy/self-host/native/install.sh');
    $lock = (new ReflectionClass(SelfHostNativeHost::class))->getConstant('LOCK');
    expect($installer)->toContain('local lock='.$lock)
        ->toContain('0:600:1')
        ->toContain('flock -n 9');
});

it('updates only the stock native upload limits for the matching FPM socket', function (string $php): void {
    $root = dirname(__DIR__, 3).'/deploy/self-host';
    $template = file_get_contents($root.'/native/nginx.conf');
    $current = str_replace('@PHP_VERSION@', $php, $template);
    $body = '    client_max_body_size 24m;';
    $upload = '        fastcgi_param PHP_VALUE "upload_max_filesize=20M\npost_max_size=24M";';
    $original = str_replace([$body."\n", $upload."\n"], '', $current, $changes);

    expect($changes)->toBe(2)
        ->and($template)->toContain("location = /index.php {\n")
        ->and($current)->toContain($upload."\n        fastcgi_pass unix:/run/php/php{$php}-fpm.sock;")
        ->and(file_get_contents($root.'/docker/nginx.conf'))->toContain(trim($body))
        ->and(file_get_contents($root.'/docker/Dockerfile'))->toContain("'post_max_size=24M' 'upload_max_filesize=20M'")
        ->and(SelfHostNativeHost::nginxUploadUpdate($php, $original))->toBe($current)
        ->and(SelfHostNativeHost::nginxUploadUpdate($php, $current))->toBeNull();

    foreach ([
        $original."# operator settings\n",
        str_replace('24m', '32m', $current),
        str_replace('127.0.0.1:8080', '0.0.0.0:8080', $original),
        str_replace($php, $php === '8.4' ? '8.5' : '8.4', $original),
        str_replace($upload."\n", '', $current),
    ] as $modified) {
        expect(fn () => SelfHostNativeHost::nginxUploadUpdate($php, $modified))
            ->toThrow(RuntimeException::class, 'Review the modified native Nginx configuration');
    }
})->with(['8.4', '8.5']);

it('requires the exact managed server as the only enabled Nginx server', function (): void {
    $configuration = "server { listen 127.0.0.1:8080; }\n";
    $included = "# configuration file /etc/nginx/conf.d/kitsune.conf:\n".$configuration;
    SelfHostNativeHost::requireExclusiveServer($configuration, "# server { disabled }\n".$included);

    foreach ([
        str_replace('kitsune.conf', 'operator.conf', $included),
        str_replace('8080', '8081', $included),
        $included."server { listen 127.0.0.1:8090; }\n",
        "server{listen 443;}\n".$included,
    ] as $expanded) {
        expect(fn () => SelfHostNativeHost::requireExclusiveServer($configuration, $expanded))
            ->toThrow(RuntimeException::class, 'does not exclusively serve');
    }
});
