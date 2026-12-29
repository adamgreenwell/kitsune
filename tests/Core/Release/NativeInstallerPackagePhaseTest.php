<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Release\SelfHostUpgradeJournal;
use Symfony\Component\Process\Process;

it('dispatches recovery and its verification through the native installer', function (string $phase): void {
    $installer = dirname(__DIR__, 3).'/deploy/self-host/native/install.sh';
    $script = <<<'BASH'
        source "$1"
        exec() { printf '%s\n' "$@"; }
        run_native_upgrade '/trusted checkout' 8.4 "$2" '--backup=/private backup'
        BASH;

    $run = new Process(['bash', '-c', $script, 'dispatch', $installer, $phase]);
    $run->run();
    if ($phase === 'unknown') {
        expect($run->getExitCode())->toBe(1)
            ->and($run->getOutput())->toBe('')
            ->and($run->getErrorOutput())->toContain('choose an explicit native upgrade phase');

        return;
    }

    expect($run->getExitCode())->toBe(0)
        ->and(explode("\n", trim($run->getOutput())))->toBe([
            'env', '-i', 'PATH=/usr/bin:/bin', '/usr/bin/php8.4', '/trusted checkout/bin/self-host-upgrade.php',
            $phase, '--backup=/private backup',
        ]);
})->with(['recover-native', 'verify-native-recovery', 'unknown']);

it('requires loopback health and staff sign-in to return HTTP 200', function (string $health, string $login, string $diagnostic): void {
    $installer = dirname(__DIR__, 3).'/deploy/self-host/native/install.sh';
    $script = <<<'BASH'
        source "$1"

        curl() {
            case "${!#}" in
                http://127.0.0.1:8080/up) status=$HEALTH_STATUS ;;
                http://127.0.0.1:8080/admin/login) status=$LOGIN_STATUS ;;
                *) return 2 ;;
            esac
            if [[ "$status" = unavailable ]]; then return 7; fi
            printf '%s' "$status"
        }

        check_native_loopback
        printf 'installer may record completion\n'
        BASH;

    $run = new Process(['bash', '-c', $script, 'native-loopback-probe', $installer], env: [
        'HEALTH_STATUS' => $health, 'LOGIN_STATUS' => $login,
    ]);
    $run->run();

    if ($diagnostic === '') {
        expect($run->getExitCode())->toBe(0)
            ->and(trim($run->getOutput()))->toBe('installer may record completion');
    } else {
        expect($run->getExitCode())->toBe(1)
            ->and($run->getOutput())->toBe('')
            ->and($run->getErrorOutput())->toContain($diagnostic);
    }
})->with([
    ['200', '200', ''],
    ['200', '302', '/admin/login returned HTTP 302'],
    ['204', '200', '/up returned HTTP 204'],
    ['200', '503', '/admin/login returned HTTP 503'],
    ['200', 'unavailable', 'could not check the loopback route /admin/login'],
]);

it('keeps the packaged site disabled throughout the native package phase', function (string $scenario, int $status): void {
    $installer = dirname(__DIR__, 3).'/deploy/self-host/native/install.sh';
    $script = <<<'BASH'
        source "$1"
        work=$(mktemp -d)
        trap 'rm -rf -- "$work"' EXIT
        directory=$work/nginx
        default=$directory/sites-enabled/default

        # Match the Ubuntu command-line options on macOS development machines.
        if [[ $OSTYPE == darwin* ]]; then
            ln() { if [[ $1 == -T ]]; then shift; fi; command ln "$@"; }
            stat() { command stat -f '%Lp:%l' "${!#}"; }
        fi

        apt-get() {
            printf '%s %s %s\n' "$(umask)" "${DEBIAN_FRONTEND:-unset}" "$*"
            if [[ $1 == update ]]; then
                if [[ $SCENARIO == update-failure ]]; then return 23; fi
                return 0
            fi
            # Simulate nginx-common's postinst before the service starts.
            [[ -f "$default" && ! -L "$default" ]] || return 24
            grep -q '^# Kitsune ' "$default"
            if grep -qv '^#' "$default"; then return 25; fi
            case $SCENARIO in
                interrupted) return 26 ;;
                changed) echo 'operator change' > "$default" ;;
                linked) ln "$default" "$work/second" ;;
                permissions) chmod 0666 "$default" ;;
                replaced) mv "$default" "$work/original"; ln -s "$work/original" "$default" ;;
            esac
        }

        case $SCENARIO in
            existing) mkdir -p "$directory/sites-enabled"; echo 'operator site' > "$default" ;;
            redirected) mkdir "$directory"; ln -s "$work" "$directory/sites-enabled" ;;
            retry)
                set +e
                (set -e; SCENARIO=interrupted; install_host_packages "$directory" php-fpm nginx 9>&-)
                status=$?
                set -e
                [[ $status == 26 && -f "$default" ]] || exit 27
                ;;
        esac
        install_host_packages "$directory" php-fpm nginx 9>&-
        [[ ! -e "$default" && ! -L "$default" ]] || exit 28
        printf 'caller %s\n' "$(umask)"
        BASH;

    $run = new Process(['bash', '-c', $script, 'native-package-probe', $installer], env: [
        'DEBIAN_FRONTEND' => false,
        'SCENARIO' => $scenario,
    ]);
    $run->run();

    expect($run->getExitCode())->toBe($status, $run->getErrorOutput());

    if ($status === 0) {
        $phase = [
            '0022 unset update',
            '0022 noninteractive install -y --no-install-recommends php-fpm nginx',
        ];
        expect(explode("\n", trim($run->getOutput())))->toBe([
            ...($scenario === 'retry' ? $phase : []),
            ...$phase,
            'caller 0077',
        ]);
    } elseif ($scenario === 'update-failure') {
        expect(trim($run->getOutput()))->toBe('0022 unset update');
    } elseif (in_array($scenario, ['existing', 'redirected'], true)) {
        expect($run->getOutput())->not->toContain('install -y')
            ->and($run->getErrorOutput())->toContain('installation refused');
    } else {
        expect($run->getErrorOutput())->toContain('nginx default site changed');
    }
})->with([
    ['fresh', 0],
    ['update-failure', 23],
    ['retry', 0],
    ['existing', 1],
    ['redirected', 1],
    ['changed', 1],
    ['linked', 1],
    ['permissions', 1],
    ['replaced', 1],
]);

it('leaves interrupted native upgrades for recovery before the installer changes anything', function (string $scenario): void {
    $repository = dirname(__DIR__, 3);
    require_once $repository.'/bin/release/SelfHostUpgradeJournal.php';

    $directory = realpath(sys_get_temp_dir()).'/kitsune-installer-journal-'.bin2hex(random_bytes(8));
    $record = $directory.'/upgrades.jsonl';
    $journal = null;

    try {
        if ($scenario !== 'absent') {
            mkdir($directory, 0700);
        }

        if (in_array($scenario, ['active', 'terminal', 'locked'], true)) {
            $journal = SelfHostUpgradeJournal::open($directory);
            $plan = str_repeat('a', 64);
            $journal->begin($plan);
            if ($scenario === 'terminal') {
                $journal->record($plan, SelfHostUpgradeJournal::ABORTED);
            }
            if ($scenario !== 'locked') {
                $journal->close();
            }
        } elseif ($scenario === 'invalid') {
            file_put_contents($record, '{incomplete');
            chmod($record, 0600);
        }

        $bytes = is_file($record) ? file_get_contents($record) : null;
        $script = <<<'BASH'
            source "$1/deploy/self-host/native/install.sh"
            require_install_journal_available "$2" "$3" "$1"
            printf 'installer may continue\n'
            BASH;
        $run = new Process(['bash', '-c', $script, 'native-journal-probe', $repository, $directory, PHP_BINARY]);
        $run->run();

        if (in_array($scenario, ['absent', 'terminal'], true)) {
            expect($run->isSuccessful())->toBeTrue()
                ->and(trim($run->getOutput()))->toBe('installer may continue');
        } else {
            expect($run->getExitCode())->toBe(1)
                ->and($run->getOutput())->toBe('')
                ->and($run->getErrorOutput())->toContain('resolve the native upgrade journal');
        }
        expect(is_file($record) ? file_get_contents($record) : null)->toBe($bytes);
    } finally {
        $journal?->close();
        if (is_file($record)) {
            unlink($record);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
})->with(['absent', 'active', 'terminal', 'locked', 'missing record', 'invalid']);
