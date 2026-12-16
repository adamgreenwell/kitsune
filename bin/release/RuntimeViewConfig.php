<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Release;

use RuntimeException;

/** Only the native and Docker archives put timestamp-normalized views over persistent storage. */
final class RuntimeViewConfig
{
    public static function install(string $app, string $commit, string $lockDigest): void
    {
        $directory = $app.'/config';
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0755))) {
            throw new RuntimeException('The runtime configuration directory could not be prepared.');
        }

        // A source change and a dependency-only rebuild can each change Blade templates.
        // Keep host paths out of the archive. Laravel resolves them on the installed machine.
        $build = hash('sha256', $commit."\n".$lockDigest);
        $config = <<<'CONFIG'
            <?php

            /*
             * This Source Code Form is subject to the terms of the Mozilla Public
             * License, v. 2.0. If a copy of the MPL was not distributed with this
             * file, You can obtain one at https://mozilla.org/MPL/2.0/.
             */

            declare(strict_types=1);

            $root = env('VIEW_COMPILED_PATH', storage_path('framework/views'));
            if (! is_string($root) || trim($root) === '') {
                throw new RuntimeException('Use a nonempty path for compiled views.');
            }

            return ['compiled' => rtrim($root, '/').'/kitsune-@BUILD@'];

            CONFIG;
        $bytes = str_replace('@BUILD@', $build, $config);
        $file = @fopen($directory.'/view.php', 'xb');
        if ($file === false) {
            throw new RuntimeException('The runtime builder requires an unused config/view.php path.');
        }

        try {
            if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file)) {
                throw new RuntimeException('The runtime view configuration could not be written.');
            }
        } finally {
            fclose($file);
        }
    }
}
