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
        ], $directory, ['PATH' => $directory.'/bin']);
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
