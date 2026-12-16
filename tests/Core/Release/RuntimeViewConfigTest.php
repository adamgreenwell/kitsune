<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\View\Compilers\BladeCompiler;
use Kitsune\Release\RuntimeViewConfig;

beforeEach(function (): void {
    require_once dirname(__DIR__, 3).'/bin/release/RuntimeViewConfig.php';
    $this->bundle = sys_get_temp_dir().'/kitsune-view-bundle-'.bin2hex(random_bytes(8));
    File::makeDirectory($this->bundle, 0700);
    $this->app->useStoragePath($this->bundle.'/storage');
});

afterEach(function (): void {
    File::deleteDirectory($this->bundle);
});

it('renders new templates over a warm persistent cache and keeps the old build usable', function (): void {
    $load = function (string $name, string $commit, string $lock): BladeCompiler {
        $app = $this->bundle.'/'.$name;
        mkdir($app);
        RuntimeViewConfig::install($app, str_repeat($commit, 40), str_repeat($lock, 64));
        $config = require $app.'/config/view.php';

        return new BladeCompiler(new Filesystem, $config['compiled']);
    };

    $path = $this->bundle.'/form.blade.php';
    $render = static function (BladeCompiler $compiler, string $source) use ($path): string {
        file_put_contents($path, $source);
        touch($path, 0); // All templates in a reproducible archive have the same timestamp.
        clearstatcache();
        if ($compiler->isExpired($path)) {
            $compiler->compile($path);
        }

        return file_get_contents($compiler->getCompiledPath($path));
    };

    $old = $load('old', 'a', 'b');
    $new = $load('new', 'c', 'b');
    $updated = $load('dependency', 'c', 'd');
    $replay = $load('replay', 'c', 'd');

    expect($render($old, 'old terms'))->toContain('old terms')
        ->and($render($new, 'new terms'))->toContain('new terms')
        ->and($render($updated, 'updated component'))->toContain('updated component')
        ->and($replay->getCompiledPath($path))->toBe($updated->getCompiledPath($path))
        ->and($render($old, 'old terms'))->toContain('old terms');
});

it('keeps an explicit compiled view root and refuses to overwrite existing application configuration', function (): void {
    $override = $this->bundle.'/custom';
    $before = $_ENV['VIEW_COMPILED_PATH'] ?? null;
    $_ENV['VIEW_COMPILED_PATH'] = $override.'/';

    try {
        RuntimeViewConfig::install($this->bundle, str_repeat('a', 40), str_repeat('b', 64));
        $path = $this->bundle.'/config/view.php';
        $config = require $path;
        expect($config['compiled'])->toStartWith($override.'/kitsune-');
        file_put_contents($path, 'host settings');
        expect(fn () => RuntimeViewConfig::install($this->bundle, str_repeat('c', 40), str_repeat('d', 64)))
            ->toThrow(RuntimeException::class, 'unused config/view.php')
            ->and(file_get_contents($path))->toBe('host settings');
    } finally {
        if ($before === null) {
            unset($_ENV['VIEW_COMPILED_PATH']);
        } else {
            $_ENV['VIEW_COMPILED_PATH'] = $before;
        }
    }
});
