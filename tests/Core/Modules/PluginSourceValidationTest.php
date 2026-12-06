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
    $this->plugin = sys_get_temp_dir().'/kitsune-source-scan-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($this->plugin.'/src');
    File::put($this->plugin.'/composer.json', json_encode([
        'name' => 'fixture/content',
        'autoload' => ['psr-4' => ['Fixture\\Content\\' => 'src/']],
        'extra' => ['kitsune' => ['provider' => 'Fixture\\Content\\Provider', 'scoping' => ['site']]],
    ], JSON_THROW_ON_ERROR));
});

afterEach(function (): void {
    File::deleteDirectory($this->plugin);
});

it('scans models and query syntax without executing module source', function (): void {
    File::put($this->plugin.'/src/BasePage.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        use Illuminate\Database\Eloquent\Model;
        use Kitsune\Core\Tenancy\Concerns\EnforcesScope;

        abstract class BasePage extends Model
        {
            use EnforcesScope;

            protected $table = 'fixture_pages';
        }
        SOURCE);
    File::put($this->plugin.'/src/Page.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        use Illuminate\Support\Facades\DB as Database;
        use Illuminate\Validation\Rule;
        use Kitsune\Core\Tenancy\Attributes\SiteScoped;

        throw new \RuntimeException('Package source was executed.');

        #[SiteScoped]
        final class Page extends BasePage
        {
            public function draftCount(): int
            {
                return Database::table('fixture_pages')->where('state', 'draft')->count();
            }

            public function rules(): array
            {
                return ['code' => ['required|exists:fixture_pages,code', Rule::unique('fixture_pages')]];
            }

            public function textLabel(): string
            {
                return 'exists: support availability';
            }
        }
        SOURCE);

    $run = fn (bool $strict = false): Process => new Process([
        PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', ...($strict ? ['--strict'] : []), $this->plugin,
    ]);
    $result = $run();
    expect($result->run())->toBe(1)->and($result->getErrorOutput())->toBe('');
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($report['issues'], 'rule'))->toBe(['bare-validation-rule', 'bare-validation-rule', 'unscoped-raw-table-read']);
    expect($run(true)->run())->toBe(1);

    $file = $this->plugin.'/src/Page.php';
    File::put($file, str_replace(
        ["Database::table('fixture_pages')->where('state', 'draft')->count()", "Rule::unique('fixture_pages')", "'required|exists:fixture_pages,code'"],
        ["Database::table('fixture_pages')->where('fixture_pages.site_id', 1)->where('state', 'draft')->count()", "'string'", "'required'"],
        File::get($file),
    ));
    $result = $run();
    expect($result->run())->toBe(0);
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['issues'])->toBe([])
        ->and(array_column($report['review'], 'rule'))->toContain('review-query-boundary');
    $strictResult = $run(true);
    expect($strictResult->run())->toBe(3)->and($strictResult->getOutput())->toBe($result->getOutput());

    $compliant = File::get($file);
    File::put($file, str_replace('#[SiteScoped]', '', $compliant));
    $result = $run();
    expect($result->run())->toBe(1);
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($report['issues'], 'rule'))->toBe(['one-model-scope']);

    File::put($file, str_replace('SiteScoped', 'OrgScoped', $compliant));
    $result = $run();
    expect($result->run())->toBe(1);
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($report['issues'], 'rule'))->toContain('model-scope-outside-manifest');
});

it('reports a model hook declared in an inherited nested trait once', function (): void {
    File::put($this->plugin.'/src/PageBoot.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        trait PageBoot
        {
            protected static function boot(): void
            {
                parent::boot();
            }
        }
        SOURCE);
    File::put($this->plugin.'/src/PageHooks.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        trait PageHooks
        {
            use PageBoot;
        }
        SOURCE);
    File::put($this->plugin.'/src/BasePage.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        use Illuminate\Database\Eloquent\Model;
        use Kitsune\Core\Tenancy\Concerns\EnforcesScope;

        abstract class BasePage extends Model
        {
            use EnforcesScope, PageHooks;
        }
        SOURCE);
    File::put($this->plugin.'/src/Page.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        use Kitsune\Core\Tenancy\Attributes\SiteScoped;

        #[SiteScoped]
        final class Page extends BasePage {}
        SOURCE);

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    expect($result->run())->toBe(3)->and($result->getErrorOutput())->toBe('');
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['issues'])->toBe([])
        ->and($report['review'])->toBe([[
            'file' => 'src/PageBoot.php',
            'line' => 6,
            'rule' => 'review-model-boot-or-query',
            'symbol' => 'boot',
        ]]);
});

it('reads facade validation rules separately from submitted data', function (): void {
    File::put($this->plugin.'/src/Settings.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        use Illuminate\Support\Facades\Validator;

        final class Settings
        {
            public function validate(): array
            {
                return Validator::validate(['label' => 'exists: support availability'], ['label' => ['required', 'string']]);
            }

            public function validateRequest(\Illuminate\Http\Request $request): array
            {
                return $request->validateWithBag('labels', ['label' => ['required']], ['label.required' => 'exists: support availability']);
            }
        }
        SOURCE);

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    expect($result->run())->toBe(0)
        ->and(json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['issues' => [], 'review' => []]);
});

it('reviews validation rules passed to an injected factory without flagging data or messages', function (): void {
    $path = $this->plugin.'/src/Settings.php';
    File::put($path, <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        use Illuminate\Contracts\Validation\Factory;

        final class Settings
        {
            public function __construct(private Factory $factory) {}

            public function check(array $data): void
            {
                $this->factory->make($data, ['email' => ['unique:users,email']]);
                $this->factory->make(data: $data, rules: ['email' => ['exists:users,email']]);
                $this->factory->make(
                    ['label' => 'exists: support availability'],
                    ['email' => ['required']],
                    ['email.required' => 'unique: support availability'],
                );
            }
        }
        SOURCE);

    $run = fn (): Process => new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    $result = $run();
    expect($result->run())->toBe(3)->and($result->getErrorOutput())->toBe('');
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['issues'])->toBe([])
        ->and(array_column($report['review'], 'rule'))->toBe([
            'review-ambiguous-validation-rule',
            'review-ambiguous-validation-rule',
        ]);
});

it('checks the controller trait rule arguments separately from messages', function (): void {
    File::put($this->plugin.'/src/LabelsController.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        use Illuminate\Foundation\Validation\ValidatesRequests as ChecksRequests;
        use Illuminate\Http\Request;

        final class LabelsController
        {
            use ChecksRequests;

            public function store(Request $request): array
            {
                return $this->validate($request, ['label' => ['unique:public_labels,label']], [
                    'label.unique' => 'exists: support availability',
                ]);
            }

            public function update(Request $request): array
            {
                return $this->validateWithBag('labels', $request, ['label' => ['unique:public_labels,label']], [
                    'label.unique' => 'exists: support availability',
                ]);
            }
        }
        SOURCE);

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    expect($result->run())->toBe(1)->and($result->getErrorOutput())->toBe('');
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($report['issues'], 'rule'))->toBe(['bare-validation-rule', 'bare-validation-rule'])
        ->and($report['review'])->toBe([]);
});

it('reports inherited controller validation for review when the signature is ambiguous', function (): void {
    File::put($this->plugin.'/src/BaseController.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        abstract class BaseController
        {
            use \Illuminate\Foundation\Validation\ValidatesRequests;
        }
        SOURCE);
    File::put($this->plugin.'/src/LabelsController.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        final class LabelsController extends BaseController
        {
            public function store(\Illuminate\Http\Request $request): array
            {
                return $this->validate($request, ['label' => ['unique:public_labels,label']]);
            }
        }
        SOURCE);

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    expect($result->run())->toBe(3)->and($result->getErrorOutput())->toBe('');
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['issues'])->toBe([])
        ->and(array_column($report['review'], 'rule'))->toBe(['review-ambiguous-validation-rule']);
});

it('flags a possible rule literal inside an assigned array for review', function (): void {
    File::put($this->plugin.'/src/Settings.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        final class Settings
        {
            public function fieldDescriptions(): array
            {
                $descriptions = ['availability' => ['exists: support availability']];

                return $descriptions;
            }
        }
        SOURCE);

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    expect($result->run())->toBe(3);
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['issues'])->toBe([])
        ->and(array_column($report['review'], 'rule'))->toBe(['review-indirect-validation-rule']);
});

it('sends direct scope-write suspension to review', function (): void {
    File::put($this->plugin.'/src/Settings.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        use Kitsune\Core\Tenancy\ScopeWrites as WriteChecks;

        final class Settings
        {
            public function marker(): string
            {
                self::suspend();

                return WriteChecks::suspend(static fn (): string => 'fixture');
            }

            private static function suspend(): void {}
        }
        SOURCE);

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    expect($result->run())->toBe(3)->and($result->getErrorOutput())->toBe('');
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['issues'])->toBe([])
        ->and(array_column($report['review'], 'rule'))->toBe(['review-query-boundary']);
});

it('accepts a known framework service provider in strict mode', function (): void {
    File::put($this->plugin.'/src/HealthProvider.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        final class HealthProvider extends \Illuminate\Support\ServiceProvider {}
        SOURCE);

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    expect($result->run())->toBe(0);
    expect(json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['issues' => [], 'review' => []]);
});

it('refuses a module that registers itself through Composer file autoload', function (): void {
    $path = $this->plugin.'/composer.json';
    $manifest = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
    $manifest['autoload']['files'] = ['bootstrap.php'];
    File::put($path, json_encode($manifest, JSON_THROW_ON_ERROR));

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', $this->plugin]);
    expect($result->run())->toBe(2)
        ->and($result->getErrorOutput())->toContain('autoloads through `files`');
});

it('refuses a submitted namespace that can shadow trusted scope enforcement', function (): void {
    $manifestPath = $this->plugin.'/composer.json';
    $manifest = json_decode(File::get($manifestPath), true, flags: JSON_THROW_ON_ERROR);
    $manifest['autoload']['psr-4']['Kitsune\\Core\\Tenancy\\Concerns\\'] = 'shim/';
    File::put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    File::ensureDirectoryExists($this->plugin.'/shim');
    File::put($this->plugin.'/shim/EnforcesScope.php', <<<'SOURCE'
        <?php
        namespace Kitsune\Core\Tenancy\Concerns;

        trait EnforcesScope {}
        SOURCE);
    File::put($this->plugin.'/src/Page.php', <<<'SOURCE'
        <?php
        namespace Fixture\Content;

        #[\Kitsune\Core\Tenancy\Attributes\SiteScoped]
        final class Page extends \Illuminate\Database\Eloquent\Model
        {
            use \Kitsune\Core\Tenancy\Concerns\EnforcesScope;
        }
        SOURCE);

    $run = fn (): Process => new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', '--strict', $this->plugin]);
    $result = $run();
    expect($result->run())->toBe(2)
        ->and($result->getErrorOutput())->toContain('overlaps a trusted installed namespace');

    unset($manifest['autoload']['psr-4']['Kitsune\\Core\\Tenancy\\Concerns\\']);
    $manifest['autoload']['psr-4']['\\'] = 'src/';
    File::put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    $result = $run();
    expect($result->run())->toBe(2)
        ->and($result->getErrorOutput())->toContain('empty after normalization');

    unset($manifest['autoload']['psr-4']['\\']);
    File::put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    File::deleteDirectory($this->plugin.'/shim');
    $result = $run();
    expect($result->run())->toBe(0)
        ->and(json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['issues' => [], 'review' => []]);

    $manifest['autoload']['psr-4'] = ['Kitsune\\Independent\\' => 'src/'];
    $manifest['extra']['kitsune']['provider'] = 'Kitsune\\Independent\\Provider';
    File::put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    File::put($this->plugin.'/src/Page.php', str_replace('Fixture\\Content', 'Kitsune\\Independent', File::get($this->plugin.'/src/Page.php')));
    $result = $run();
    expect($result->run())->toBe(0)
        ->and(json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['issues' => [], 'review' => []]);
});

it('requires every named declaration to match the package source path', function (): void {
    File::put($this->plugin.'/src/Provider.php', '<?php namespace Fixture\Content; final class Provider {}');
    File::put($this->plugin.'/src/Other.php', '<?php namespace Fixture\Content; final class Provider {}');
    File::put($this->plugin.'/src/Note.PHP', '<?php namespace Fixture\Content; final class Note {}');

    $result = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-plugin.php', $this->plugin]);
    expect($result->run())->toBe(1)->and($result->getErrorOutput())->toBe('');
    $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($report['issues'], 'rule'))->toBe([
        'nonportable-source-extension', 'source-symbol-outside-psr4', 'duplicate-source-symbol',
    ]);
});
