<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('refuses a builder without Info-ZIP before preparing the runtime archive', function (?string $version): void {
    $directory = sys_get_temp_dir().'/kitsune-runtime-builder-'.bin2hex(random_bytes(6));
    File::makeDirectory($directory.'/bin', 0700, true);

    try {
        $finder = new ExecutableFinder;
        foreach (['dirname', 'realpath'] as $command) {
            symlink($finder->find($command), $directory.'/bin/'.$command);
        }
        File::put($directory.'/bin/git', "#!/bin/sh\nprintf 'commit\\n'\n");
        chmod($directory.'/bin/git', 0700);
        if ($version !== null) {
            File::put($directory.'/bin/unzip', "#!/bin/sh\nprintf '%s\\n' ".escapeshellarg($version)."\n");
            chmod($directory.'/bin/unzip', 0700);
        }

        $output = $directory.'/application.tar.gz';
        $process = new Process([
            $finder->find('bash'),
            dirname(__DIR__, 3).'/bin/build-runtime-bundle.sh',
            $directory,
            str_repeat('a', 40),
            $output,
        ], $directory, ['PATH' => $directory.'/bin', 'COMPOSER_DISABLE_NETWORK' => false]);
        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toBe(
                "Runtime bundle refused: Info-ZIP unzip is required on the build host to preserve dependency permissions\n",
            )
            ->and(file_exists($output))->toBeFalse()
            ->and(scandir($directory))->toBe(['.', '..', 'bin']);
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'missing unzip' => [null],
    'an alternative implementation' => ['BusyBox unzip'],
]);

it('checks the production lock before installing runtime dependencies', function (bool $replay, string $offline, int $audit, string $steps): void {
    $directory = sys_get_temp_dir().'/kitsune-runtime-audit-'.bin2hex(random_bytes(6));
    File::makeDirectory($directory.'/bin', 0700, true);

    try {
        // Exercise the builder up to install without downloading or installing a package.
        $commands = [
            'git' => <<<'SH'
                case "$*" in
                    *cat-file*) echo commit ;;
                    *rev-parse*) echo /unused ;;
                    *init*) for last do :; done; mkdir -p "$last/objects/info" ;;
                esac
                SH,
            'tar' => <<<'SH'
                if [ "$1" = --version ]; then echo 'tar (GNU tar)'; exit; fi
                for last do :; done
                mkdir -p "$last/skeleton" "$last/packages/core"
                echo '{"name":"kitsune/core"}' > "$last/packages/core/composer.json"
                SH,
            'unzip' => 'echo "UnZip 6.00 of 20 April 2009, by Info-ZIP."',
            'sha256sum' => 'echo "digest  composer.lock"',
            'composer' => <<<'SH'
                test "$1" = --no-plugins || exit 90
                echo "$2" >> "$TRACE"
                case "$2" in
                    update) cp "$FIXTURE" composer.lock ;;
                    audit)
                        test "$*" = '--no-plugins audit --locked --no-dev --abandoned=report' || exit 91
                        cmp "$FIXTURE" composer.lock || exit 92
                        exit "$AUDIT_STATUS" ;;
                    install) exit 77 ;;
                esac
                SH,
        ];
        foreach ($commands as $name => $script) {
            $file = $directory.'/bin/'.$name;
            File::put($file, "#!/bin/sh\n".$script."\n");
            chmod($file, 0700);
        }

        $output = $directory.'/application.tar.gz';
        $lock = $directory.'/saved.lock';
        File::put($lock, json_encode([
            'packages' => [[
                'name' => 'kitsune/core',
                'version' => 'dev-'.str_repeat('b', 40),
                'dist' => ['type' => 'path', 'url' => '../packages/core'],
            ]],
            'platform-overrides' => ['php' => '8.4.0'],
        ], JSON_THROW_ON_ERROR));
        $command = [
            (new ExecutableFinder)->find('bash'),
            dirname(__DIR__, 3).'/bin/build-runtime-bundle.sh',
            $directory,
            str_repeat('b', 40),
            $output,
        ];
        if ($replay) {
            $command[] = $lock;
        }
        $process = new Process($command, $directory, [
            'PATH' => $directory.'/bin:'.getenv('PATH'),
            'COMPOSER_DISABLE_NETWORK' => $offline,
            'TRACE' => $directory.'/trace',
            'FIXTURE' => $lock,
            'AUDIT_STATUS' => (string) $audit,
        ]);
        $process->run();

        expect($process->getExitCode())->toBe(str_ends_with($steps, 'install') ? 77 : 1, $process->getErrorOutput())
            ->and(file_exists($output))->toBeFalse();
        $trace = is_file($directory.'/trace') ? file($directory.'/trace', FILE_IGNORE_NEW_LINES) : [];
        expect(implode(' ', array_diff($trace, ['config'])))->toBe($steps);
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'fresh resolution' => [false, '0', 0, 'update validate audit install'],
    'advisories found' => [false, '0', 1, 'update validate audit'],
    'advisory service unavailable' => [false, '0', 100, 'update validate audit'],
    'offline resolution' => [false, '1', 0, ''],
    'saved lock with current advisories' => [true, '0', 1, 'validate audit'],
    'ambiguous network setting' => [true, 'true', 0, ''],
    'offline replay' => [true, '1', 100, 'validate install'],
]);
