<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use Kitsune\PluginSdk\Testing\ScopeFixture;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\Process\Process;

it('runs independent Site and Org isolation probes and restores the outer scope', function (): void {
    $context = app(Context::class);
    $outer = ScopeFixture::create();
    $context->setSite($outer->foreign);
    $fixture = ScopeFixture::create();

    expect($fixture->site->org_id)->toBe($fixture->sibling->org_id)
        ->and($fixture->foreign->org_id)->not->toBe($fixture->site->org_id)
        ->and($context->site())->toBe($outer->foreign);

    $entry = $fixture->inSite($fixture->site, function (): Entry {
        $type = EntryType::create(['handle' => 'training', 'name' => 'Training', 'plural_name' => 'Trainings']);

        return Entry::create(['entry_type_id' => $type->id, 'title' => 'Test note']);
    });

    $fixture->assertSiteIsolation(fn (): bool => Entry::whereKey($entry->id)->exists());
    $fixture->assertOrgIsolation(fn (): bool => Site::whereKey($fixture->site->id)->exists());
    expect($context->site())->toBe($outer->foreign);
});

it('fails when the same probe observes a sibling Site or another Org', function (string $boundary): void {
    $fixture = ScopeFixture::create();
    $leaking = $fixture->{$boundary};
    $context = app(Context::class);
    $context->setOrg($fixture->site->org);

    expect(fn () => $fixture->assertSiteIsolation(
        fn (): bool => in_array($context->siteId(), [$fixture->site->id, $leaking->id], true),
    ))->toThrow(AssertionFailedError::class, $boundary === 'sibling' ? 'A sibling Site' : 'Another Org')
        ->and($context->site())->toBeNull()
        ->and($context->orgId())->toBe($fixture->site->org_id);
})->with(['sibling', 'foreign']);

it('rejects a Site probe that also grants access to a foreign Org without a Site', function (): void {
    $fixture = ScopeFixture::create();
    $context = app(Context::class)->setSite($fixture->sibling);

    expect(fn () => $fixture->assertSiteIsolation(
        fn (): bool => $context->siteId() === $fixture->site->id
            || (! $context->hasSite() && $context->orgId() === $fixture->foreign->org_id),
    ))->toThrow(AssertionFailedError::class, 'Another Org without a Site')
        ->and($context->site())->toBe($fixture->sibling)
        ->and($context->orgId())->toBe($fixture->sibling->org_id);
});

it('rejects an Org probe that trusts any selected Org when no Site is active', function (): void {
    $fixture = ScopeFixture::create();
    $context = app(Context::class)->setOrg($fixture->site->org);

    expect(fn () => $fixture->assertOrgIsolation(
        fn (): bool => $context->orgId() === $fixture->site->org_id
            || (! $context->hasSite() && $context->hasOrg()),
    ))->toThrow(AssertionFailedError::class, 'Another Org without a Site')
        ->and($context->site())->toBeNull()
        ->and($context->orgId())->toBe($fixture->site->org_id);
});

it('preserves nested scope and propagates probe errors', function (): void {
    $fixture = ScopeFixture::create();
    $context = app(Context::class);

    $fixture->inSite($fixture->site, function () use ($fixture, $context): void {
        expect(fn () => $fixture->inSite($fixture->foreign, function (): never {
            throw new RuntimeException('Probe error');
        }))->toThrow(RuntimeException::class, 'Probe error')
            ->and($context->site())->toBe($fixture->site);

        expect(fn () => $fixture->assertSiteIsolation(function (): never {
            throw new RuntimeException('Read error');
        }))->toThrow(RuntimeException::class, 'Read error')
            ->and($context->site())->toBe($fixture->site);
    });
    expect($context->site())->toBeNull()->and($context->org())->toBeNull();
});

it('validates and runs the SDK example with the checkout dependencies offline', function (): void {
    $root = dirname(__DIR__, 3);
    $source = $root.'/packages/plugin-sdk/examples/scope-notes';
    $example = sys_get_temp_dir().'/kitsune-scope-notes-'.bin2hex(random_bytes(8));
    $files = new Filesystem;

    try {
        $files->ensureDirectoryExists($example);
        $files->copy($source.'/composer.json', $example.'/composer.json');
        $files->copy($source.'/phpunit.xml.dist', $example.'/phpunit.xml.dist');
        foreach (['database', 'src', 'tests'] as $directory) {
            $files->copyDirectory($source.'/'.$directory, $example.'/'.$directory);
        }

        $scan = new Process([PHP_BINARY, $root.'/bin/check-plugin.php', '--strict', $example]);
        $scan->mustRun();
        expect(json_decode($scan->getOutput(), true, flags: JSON_THROW_ON_ERROR))
            ->toMatchArray(['issues' => [], 'review' => []]);

        // PHPUnit loads the checkout's dependencies. Only the example needs a separate loader.
        (new Process(['composer', 'dump-autoload', '--no-plugins', '--no-scripts', '--no-interaction'],
            $example, ['COMPOSER_DISABLE_NETWORK' => '1', 'COMPOSER_HOME' => $example.'/composer-home']))->mustRun();
        $suite = new Process([PHP_BINARY, $root.'/vendor/bin/phpunit', '--configuration', 'phpunit.xml.dist',
            '--do-not-record-test-run-history'], $example);
        $suite->mustRun();

        $files->cleanDirectory($example.'/tests');
        expect($suite->run())->toBe(1)
            ->and($suite->getOutput())->toContain('No tests executed');

        $probe = <<<'PHP'
            <?php
            final class IsolationTest extends PHPUnit\Framework\TestCase
            {
                public function test_visibility(): void
                {
                    // PROBE
                }
            }
            PHP;
        foreach ([
            'Skipped' => 'self::markTestSkipped();',
            'Incomplete' => 'self::markTestIncomplete();',
            'Risky' => '// No assertions.',
        ] as $result => $body) {
            $files->put($example.'/tests/IsolationTest.php', str_replace('// PROBE', $body, $probe));
            expect($suite->run())->toBe(1)
                ->and($suite->getOutput())->toContain($result.': 1');
        }
    } finally {
        $files->deleteDirectory($example);
    }
});
