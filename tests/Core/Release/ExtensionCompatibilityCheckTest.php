<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Kitsune\Release\Signature;
use Symfony\Component\Process\Process;

function extensionCompatibilityInput(string $directory): array
{
    foreach (['published', 'candidate', 'cache'] as $name) {
        mkdir($directory.'/'.$name, 0700);
    }

    $vendor = var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true);
    file_put_contents($directory.'/autoload.php', '<?php require '.$vendor.'; require __DIR__."/contract.php";');
    $source = <<<'PHP'
        <?php
        namespace Kitsune\CompatibilityFixture;

        class Document
        {
            public readonly string $heading;

            public function __construct()
            {
                $this->heading = 'News & Notes';
            }

            public function title(string $locale): string
            {
                trigger_error('Use headline() in v1.3.0.', E_USER_DEPRECATED);

                return $this->line($locale);
            }

            public function headline(string $locale): string
            {
                return $this->line($locale);
            }

            protected function line(string $locale): string
            {
                return $locale === 'ar' ? 'Arabic' : 'English';
            }

            public function viewData(): array
            {
                return ['heading' => 'News & Notes', 'menu' => ['children' => ['archive']]];
            }
        }
        PHP;
    file_put_contents($directory.'/contract.php', $source);

    $phpProbe = <<<'PHP'
        <?php
        require $argv[1];

        $plugin = new class extends Kitsune\CompatibilityFixture\Document
        {
            protected function line(string $locale): string
            {
                return parent::line($locale).' from the existing plugin';
            }
        };
        set_error_handler(static fn (int $error, string $message): bool => $error === E_USER_DEPRECATED);
        if ($plugin->title(locale: 'ar') !== 'Arabic from the existing plugin') {
            throw new RuntimeException('Retained plugin changed.');
        }
        echo "compatible\n";
        PHP;
    $bladeProbe = <<<'PHP'
        <?php
        require $argv[1];
        set_error_handler(static function (int $error, string $message): never {
            throw new ErrorException($message, 0, $error);
        });
        $fs = new Illuminate\Filesystem\Filesystem;
        $compiler = new Illuminate\View\Compilers\BladeCompiler($fs, __DIR__.'/../cache');
        $template = $compiler->compileString('<h1>{{ $heading }}</h1><p>{{ $menu["children"][0] }}</p>');
        $document = new Kitsune\CompatibilityFixture\Document;
        extract($document->viewData());
        if (($heading ?? null) !== $document->heading) {
            throw new RuntimeException('The view property no longer matches the retained heading.');
        }
        ob_start();
        try {
            eval('?>'.$template);
        } finally {
            $rendered = ob_get_clean();
        }
        if ($rendered !== '<h1>News &amp; Notes</h1><p>archive</p>') {
            throw new RuntimeException('Retained theme changed.');
        }
        echo "compatible\n";
        PHP;
    $newProbe = <<<'PHP'
        <?php
        require $argv[1];
        if ((new Kitsune\CompatibilityFixture\Document)->headline(locale: 'ar') !== 'Arabic') {
            throw new RuntimeException('Replacement consumer changed.');
        }
        echo "compatible\n";
        PHP;
    foreach (['published', 'candidate'] as $release) {
        file_put_contents($directory.'/'.$release.'/php.php', $phpProbe);
        file_put_contents($directory.'/'.$release.'/theme.php', $bladeProbe);
    }
    file_put_contents($directory.'/candidate/replacement.php', $newProbe);

    $old = [
        'release' => '1.2.0',
        'exports' => [
            ['name' => 'Kitsune\CompatibilityFixture\Document::title', 'kind' => 'method',
                'probe' => 'php', 'probe_sha256' => hash('sha256', $phpProbe), 'status' => 'stable'],
            ['name' => 'Kitsune\CompatibilityFixture\Document::line', 'kind' => 'protected_method',
                'probe' => 'php', 'probe_sha256' => hash('sha256', $phpProbe), 'status' => 'stable'],
            ['name' => 'blade.menu-children', 'kind' => 'behavior',
                'probe' => 'theme', 'probe_sha256' => hash('sha256', $bladeProbe), 'status' => 'stable'],
            ['name' => 'Kitsune\CompatibilityFixture\Document::$heading', 'kind' => 'property',
                'probe' => 'theme', 'probe_sha256' => hash('sha256', $bladeProbe), 'status' => 'stable'],
        ],
    ];
    $new = $old;
    $new['release'] = '1.3.0';
    $new['exports'][0] = array_replace($new['exports'][0], [
        'status' => 'deprecated', 'since' => '1.3.0', 'replacement' => 'headline', 'migration_guide' => 'upgrade.md#headline',
    ]);
    $new['exports'][] = ['name' => 'Kitsune\CompatibilityFixture\Document::headline', 'kind' => 'method',
        'probe' => 'replacement', 'probe_sha256' => hash('sha256', $newProbe), 'status' => 'stable'];

    return [$source, $old, $new];
}

/** @param  array{string, string}|null  $archive */
function runExtensionCompatibilityFixture(string $directory, array $old, array $new, ?array $archive = null): Process
{
    foreach (['published' => $old, 'candidate' => $new] as $name => $inventory) {
        file_put_contents($directory.'/'.$name.'.json', json_encode($inventory, JSON_THROW_ON_ERROR));
    }

    $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/check-extension-compatibility.php',
        ...($archive === null ? [] : ['--runtime-archive']),
        $directory.'/published.json', $directory.'/candidate.json',
        ...($archive ?? [$directory.'/autoload.php']),
        $directory.'/published', $directory.'/candidate']);
    if ($archive !== null) {
        $process->setEnv(['TMPDIR' => $directory.'/extractions']);
    }
    $process->run();

    return $process;
}

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/kit-ext-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
    [$this->source, $this->published, $this->candidate] = extensionCompatibilityInput($this->dir);
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->dir);
});

it('runs the retained model scope consumer without the development checkout and checks its helper', function (): void {
    $root = dirname(__DIR__, 3);
    $bundle = $this->dir.'/retained';
    (new Filesystem)->copyDirectory($root.'/tools/extension-compatibility', $bundle);
    $inventory = json_decode(file_get_contents($bundle.'/candidate-v1.2.json'), true, flags: JSON_THROW_ON_ERROR);
    $probe = $bundle.'/probes/model-scope.php';
    $exports = array_filter($inventory['exports'], static fn (array $export): bool => $export['probe'] === 'model-scope');
    expect($exports)->not->toBeEmpty();
    foreach ($exports as $export) {
        expect(hash_file('sha256', $probe))->toBe($export['probe_sha256']);
    }

    $check = new Process([PHP_BINARY, $probe, $root.'/vendor/autoload.php'], $bundle);
    $check->mustRun();
    expect($check->getOutput())->toBe("compatible\n")
        ->and($check->getErrorOutput())->toBe('');

    file_put_contents($bundle.'/exemplar/model-scope-runtime.php', "\n", FILE_APPEND);
    $check->run();
    expect($check->isSuccessful())->toBeFalse()
        ->and($check->getOutput())->toBe('')
        ->and($check->getErrorOutput())->toContain('Missing or changed retained exemplar input model-scope-runtime.php');
});

it('runs the unchanged plugin and theme plus the replacement consumer on the candidate', function (): void {
    $report = runExtensionCompatibilityFixture($this->dir, $this->published, $this->candidate);
    expect($report->getExitCode())->toBe(0)
        ->and(json_decode($report->getOutput(), true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['published' => '1.2.0', 'candidate' => '1.3.0', 'exports' => 5, 'probes' => 3]);
});

it('explains unexpected probe stdout without printing it', function (): void {
    $probe = '<?php echo "These checks are compatible\\n";';
    file_put_contents($this->dir.'/candidate/replacement.php', $probe);
    $candidate = $this->candidate;
    $candidate['exports'][4]['probe_sha256'] = hash('sha256', $probe);

    $report = runExtensionCompatibilityFixture($this->dir, $this->published, $candidate);
    expect($report->getExitCode())->toBe(1)
        ->and($report->getOutput())->toBe('')
        ->and($report->getErrorOutput())->toContain('Failed replacement. Expected a single compatible line on standard output.')
        ->not->toContain('These checks are compatible');
});

it('checks every verified runtime archive before qualifying a release', function (): void {
    $runtime = $this->dir.'/runtime';
    $extractions = $this->dir.'/extractions';
    mkdir($runtime.'/vendor', 0700, true);
    mkdir($extractions, 0700);
    copy($this->dir.'/autoload.php', $runtime.'/vendor/autoload.php');
    copy($this->dir.'/contract.php', $runtime.'/vendor/contract.php');
    $archive = $this->dir.'/runtime-amd64.tar.gz';
    chmod($runtime.'/vendor', 0555);
    (new Process(['/usr/bin/tar', '-czf', $archive, '-C', $runtime, '.']))->mustRun();
    chmod($runtime.'/vendor', 0755);
    $digest = hash_file('sha256', $archive);

    $moduleProbe = <<<'PHP'
        <?php
        $scratch = dirname($argv[1], 3).'/module-rehearsal';
        if ($argv[2] !== '--stock-runtime' || $argv[3] !== dirname(__DIR__).'/candidate/module-lifecycle.php'
            || getenv('COMPOSER_VENDOR_DIR') !== dirname($argv[1])
            || getenv('TMPDIR') !== $scratch || ! is_dir($scratch) || (fileperms($scratch) & 0777) !== 0700) {
            throw new RuntimeException('Unexpected module rehearsal arguments or environment.');
        }
        echo "compatible\n";
        PHP;
    foreach (['published', 'candidate'] as $release) {
        file_put_contents($this->dir.'/'.$release.'/module-lifecycle.php', $moduleProbe);
    }
    $module = ['name' => 'module.fixture-rehearsal', 'kind' => 'behavior',
        'probe' => 'module-lifecycle', 'probe_sha256' => hash('sha256', $moduleProbe), 'status' => 'stable'];
    $publishedProbeInventory = $this->published;
    $publishedProbeInventory['exports'][] = $module;
    $candidateProbeInventory = $this->candidate;
    $candidateProbeInventory['exports'][] = $module;
    $report = runExtensionCompatibilityFixture($this->dir, $publishedProbeInventory, $candidateProbeInventory, [$archive, $digest]);
    expect($report->getExitCode())->toBe(0)
        ->and(json_decode($report->getOutput(), true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['published' => '1.2.0', 'candidate' => '1.3.0', 'exports' => 6, 'probes' => 4, 'runtime_archive_sha256' => $digest])
        ->and(scandir($extractions))->toBe(['.', '..']);

    $refused = runExtensionCompatibilityFixture($this->dir, $this->published, $this->candidate, [$archive, hash('sha256', 'another release')]);
    expect($refused->getExitCode())->toBe(1)
        ->and($refused->getErrorOutput())->toContain('differs from the verified release')
        ->and(scandir($extractions))->toBe(['.', '..']);

    $inventory = json_encode($this->published, JSON_THROW_ON_ERROR);
    file_put_contents($this->dir.'/extension-inventory.json', $inventory);
    copy($archive, $this->dir.'/runtime-arm64.tar.gz');
    $arm64Artifact = "artifact\truntime-arm64.tar.gz\tnative\tlinux-arm64\t".filesize($archive)."\t".$digest."\n";
    $manifest = "kitsune-release-manifest-v1\nversion\tv1.2.0\nchannel\tstable\n"
        ."source\t".str_repeat('a', 40)."\ntree\t".str_repeat('b', 40)."\nsignature\trsa-pkcs1-sha256\n"
        ."artifact\textension-inventory.json\tprovenance\tany\t".strlen($inventory)."\t".hash('sha256', $inventory)."\n"
        ."artifact\truntime-amd64.tar.gz\tnative\tlinux-amd64\t".filesize($archive)."\t".$digest."\n"
        .$arm64Artifact
        ."package\tkitsune/core\t1.2.0\t".str_repeat('a', 40)."\t".str_repeat('c', 64)."\tsplit\n";
    file_put_contents($this->dir.'/candidate.manifest', $manifest);

    $qualify = new Process([
        PHP_BINARY, dirname(__DIR__, 3).'/bin/qualify-extension-release.php', $this->dir.'/candidate.manifest',
        $this->dir, $this->dir.'/published',
    ]);
    $qualify->mustRun();
    expect(json_decode($qualify->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'format' => 'kitsune-extension-qualification-v1',
        'candidate_manifest_sha256' => hash('sha256', $manifest),
        'published_manifest_sha256' => null,
    ]);

    $published = $this->dir.'/published-artifacts';
    mkdir($published, 0700);
    file_put_contents($published.'/extension-inventory.json', $inventory);
    file_put_contents($published.'/release.manifest', $manifest);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
    $public = openssl_pkey_get_details($key)['key'];
    openssl_sign($manifest, $signature, $key, OPENSSL_ALGO_SHA256);
    file_put_contents($published.'/release.pub', $public);
    file_put_contents($published.'/release.sig', $signature);
    require_once dirname(__DIR__, 3).'/bin/release/Manifest.php';
    require_once dirname(__DIR__, 3).'/bin/release/Signature.php';

    $candidateInventory = json_encode($this->candidate, JSON_THROW_ON_ERROR);
    $next = str_replace(
        ["version\tv1.2.0\n", strlen($inventory)."\t".hash('sha256', $inventory)],
        ["version\tv1.3.0\n", strlen($candidateInventory)."\t".hash('sha256', $candidateInventory)],
        $manifest,
    );
    file_put_contents($this->dir.'/candidate.manifest', $next);
    file_put_contents($this->dir.'/extension-inventory.json', $candidateInventory);
    $qualifyNext = new Process([
        PHP_BINARY, dirname(__DIR__, 3).'/bin/qualify-extension-release.php', $this->dir.'/candidate.manifest',
        $this->dir, $this->dir.'/candidate', $published.'/release.manifest', $published.'/release.sig',
        $published.'/release.pub', Signature::fingerprint($public), 'v1.2.0', $published, $this->dir.'/published',
    ]);
    $qualifyNext->mustRun();
    expect(json_decode($qualifyNext->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'format' => 'kitsune-extension-qualification-v1',
        'candidate_manifest_sha256' => hash('sha256', $next),
        'published_manifest_sha256' => hash('sha256', $manifest),
    ]);

    $incompatible = $this->dir.'/runtime-arm64-changed.tar.gz';
    file_put_contents($runtime.'/vendor/contract.php', str_replace("'Arabic' : 'English'", "'Changed' : 'English'", $this->source));
    (new Process(['/usr/bin/tar', '-czf', $incompatible, '-C', $runtime, '.']))->mustRun();
    $changedArtifact = "artifact\truntime-arm64-changed.tar.gz\tnative\tlinux-arm64\t"
        .filesize($incompatible)."\t".hash_file('sha256', $incompatible)."\n";
    file_put_contents($this->dir.'/candidate.manifest', str_replace($arm64Artifact, $changedArtifact, $next));

    expect($qualifyNext->run())->toBe(1)
        ->and($qualifyNext->getOutput())->toBe('')
        ->and($qualifyNext->getErrorOutput())->toContain('runtime-arm64-changed.tar.gz', 'Failed replacement.');
});

it('refuses runtime visibility or invocation regressions while the inventory is unchanged', function (string $from, string $to, string $diagnostic): void {
    file_put_contents($this->dir.'/contract.php', str_replace($from, $to, $this->source));
    $report = runExtensionCompatibilityFixture($this->dir, $this->published, $this->candidate);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain($diagnostic);
})->with([
    ['public function title', 'public function removed', 'does not expose'],
    ['public function title', 'protected function title', 'does not expose'],
    ['public function title', '/** @internal */ public function title', 'does not expose'],
    ['public function title', '/** A host-private helper. @internal */ public function title', 'does not expose'],
    ['public function title', "/**\n * A host-private helper. @internal\n */ public function title", 'does not expose'],
    ['class Document', "/**\n * A host-private boundary. @internal\n */ class Document", 'does not expose'],
    ['public readonly string $heading', 'private readonly string $heading', 'Document::$heading'],
    ['public readonly string $heading', '/** @internal */ public readonly string $heading', 'Document::$heading'],
    ['public readonly string $heading', 'public readonly string $Heading', 'Document::$heading'],
    ['public readonly string $heading;', 'public string $heading { set {} }', 'Document::$heading'],
    ['public function title(string $locale)', 'public function title(string $language)', 'Failed php'],
    ['protected function line(string $locale)', 'protected function line(string $locale, int $scale = 1)', 'Failed php'],
    ["'children' => ['archive']", "'children' => ['renamed']", 'Failed theme'],
    ["'heading' =>", "'title' =>", 'Failed theme'],
]);

it('does not treat a prose mention of an internal annotation as the annotation', function (string $from, string $to): void {
    file_put_contents($this->dir.'/contract.php', str_replace($from, $to, $this->source));
    $report = runExtensionCompatibilityFixture($this->dir, $this->published, $this->candidate);
    expect($report->getExitCode())->toBe(0)->and($report->getErrorOutput())->toBe('');
})->with([
    ['public function title', '/** This public API mentions @internal before a later decision. */ public function title'],
    ['class Document', '/** This public API mentions @internal before a later decision. */ class Document'],
    ['public function title', '/** Not @internal */ public function title'],
    ['class Document', '/** Not @internal */ class Document'],
]);

it('checks the declaration of a retained enum case even when the consumer can still use it', function (string $declaration, bool $exposed): void {
    file_put_contents($this->dir.'/contract.php', $this->source."\n".$declaration);
    $probe = <<<'PHP'
        <?php
        require $argv[1];
        if (Kitsune\CompatibilityFixture\Layout::Compact->name !== 'Compact') {
            throw new RuntimeException('The layout changed.');
        }
        echo "compatible\n";
        PHP;
    foreach (['published', 'candidate'] as $release) {
        file_put_contents($this->dir.'/'.$release.'/layout.php', $probe);
    }

    $case = 'Kitsune\CompatibilityFixture\Layout::Compact';
    $inventory = ['release' => '1.2.0', 'exports' => [
        ['name' => $case, 'kind' => 'enum_case', 'probe' => 'layout', 'probe_sha256' => hash('sha256', $probe), 'status' => 'stable'],
    ]];
    $report = runExtensionCompatibilityFixture($this->dir, $inventory, $inventory);

    if ($exposed) {
        expect($report->getExitCode())->toBe(0)->and($report->getErrorOutput())->toBe('');
    } else {
        expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('does not expose '.$case);
    }
})->with([
    ['enum Layout { case Compact; }', true],
    ['enum Layout { /** Not @internal */ case Compact; }', true],
    ['enum Layout { /** @internal */ case Compact; }', false],
    ['enum Layout: int { /** A private layout. @internal */ case Compact = 1; }', false],
    ['/** @internal */ enum Layout { case Compact; }', false],
    ['enum Layout { case compact; }', false],
]);

it('retains the published type spelling even when PHP already loaded the class', function (int $index, string $changed): void {
    // The fixture requires Document before the probes run. PHP then accepts either spelling,
    // even though a case-sensitive autoloader may only find one on the first request.
    $published = $this->candidate;
    array_pop($published['exports']); // Only retain the original consumers.
    $published['exports'][] = array_replace($published['exports'][1], [
        'name' => 'Kitsune\CompatibilityFixture\Document', 'kind' => 'class',
    ]);
    $next = $published;
    $next['release'] = '1.4.0';
    $next['exports'][$index]['name'] = $changed;

    $report = runExtensionCompatibilityFixture($this->dir, $published, $next);
    expect($report->getExitCode())->toBe(1)
        ->and($report->getErrorOutput())->toContain('Same-major change of type spelling for '.$published['exports'][$index]['name']);
})->with([
    'class' => [4, 'Kitsune\CompatibilityFixture\DOCUMENT'],
    'deprecated method' => [0, 'Kitsune\CompatibilityFixture\DocUment::title'],
    'protected method' => [1, 'Kitsune\Compatibilityfixture\Document::line'],
    'property' => [3, 'Kitsune\CompatibilityFixture\document::$heading'],
]);

it('refuses an earlier inventory even when the minor numbers exceed integer range', function (): void {
    $published = $this->published;
    $published['release'] = '1.100000000000000000000.0';
    $candidate = $published;
    $candidate['release'] = '1.99999999999999999999.9';

    $report = runExtensionCompatibilityFixture($this->dir, $published, $candidate);
    expect($report->getExitCode())->toBe(1)
        ->and($report->getErrorOutput())->toContain('earlier release');
});

it('keeps the first deprecation release and both consumers through later same-major upgrades', function (string $release): void {
    $published = $this->candidate;
    copy($this->dir.'/candidate/replacement.php', $this->dir.'/published/replacement.php');
    $next = array_replace($published, ['release' => $release]);

    $report = runExtensionCompatibilityFixture($this->dir, $published, $next);
    expect($report->getExitCode())->toBe(0)
        ->and(json_decode($report->getOutput(), true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['published' => '1.3.0', 'candidate' => $release, 'exports' => 5, 'probes' => 3]);

    $next['exports'][0]['since'] = $release;
    $report = runExtensionCompatibilityFixture($this->dir, $published, $next);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('Same-major loss of the deprecation history');

    $next['exports'][0] = $this->published['exports'][0];
    $report = runExtensionCompatibilityFixture($this->dir, $published, $next);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('Same-major loss of the deprecation history');
})->with(['patch' => '1.3.1', 'minor' => '1.4.0']);

it('refuses to backdate a new deprecation within a major', function (bool $newExport): void {
    $published = $this->published;
    if ($newExport) {
        array_shift($published['exports']);
    }
    $candidate = $this->candidate;
    $report = runExtensionCompatibilityFixture($this->dir, $published, $candidate);
    expect($report->getExitCode())->toBe(0);

    $candidate['exports'][0]['since'] = $published['release'];
    $report = runExtensionCompatibilityFixture($this->dir, $published, $candidate);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('must name this release');
})->with(['previously stable' => false, 'first listed' => true]);

it('refuses forgetting a deprecated export or changing its retained consumer', function (): void {
    $published = $this->candidate;
    $next = $published;
    $next['release'] = '1.4.0';
    array_shift($next['exports']);
    $report = runExtensionCompatibilityFixture($this->dir, $published, $next);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('Same-major removal');

    $next = $published;
    $next['release'] = '1.4.0';
    $next['exports'][0]['probe_sha256'] = str_repeat('1', 64);
    $report = runExtensionCompatibilityFixture($this->dir, $published, $next);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('replacement of the retained probe');

    // Rehearse an edit to a retained fixture without touching either inventory.
    file_put_contents($this->dir.'/published/php.php', "<?php echo \"compatible\\n\";\n");
    $report = runExtensionCompatibilityFixture($this->dir, $this->published, $this->candidate);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('Missing or changed published consumer probe php');
});

it('refuses a candidate that cannot carry the retained consumers forward', function (bool $omit): void {
    $path = $this->dir.'/candidate/theme.php';
    if ($omit) {
        unlink($path);
    } else {
        file_put_contents($path, '<?php echo "compatible\n";');
    }

    $report = runExtensionCompatibilityFixture($this->dir, $this->published, $this->candidate);
    expect($report->getExitCode())->toBe(1)
        ->and($report->getErrorOutput())->toContain('Missing or changed candidate consumer probe theme.');
})->with([true, false]);

it('allows a new major to retire an old export and requires its own consumer', function (): void {
    file_put_contents($this->dir.'/contract.php', str_replace('public function title', 'private function previousTitle', $this->source));
    $new = ['release' => '2.0.0', 'exports' => array_slice($this->candidate['exports'], -1)];
    unlink($this->dir.'/candidate/php.php');
    unlink($this->dir.'/candidate/theme.php');
    $report = runExtensionCompatibilityFixture($this->dir, $this->candidate, $new);
    expect($report->getExitCode())->toBe(0)->and($report->getOutput())->toContain('"probes":1');
});

it('refuses an incomplete deprecation or an edit to an already published inventory', function (): void {
    $new = $this->candidate;
    unset($new['exports'][0]['migration_guide']);
    $report = runExtensionCompatibilityFixture($this->dir, $this->published, $new);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('migration guide');

    $new = $this->published;
    $new['exports'][0]['probe_sha256'] = str_repeat('1', 64);
    $report = runExtensionCompatibilityFixture($this->dir, $this->published, $new);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('A published release cannot identify');
});

it('refuses use before the stable extension freeze', function (): void {
    $published = array_replace($this->published, ['release' => '1.1.9']);
    $report = runExtensionCompatibilityFixture($this->dir, $published, $this->candidate);
    expect($report->getExitCode())->toBe(1)->and($report->getErrorOutput())->toContain('from v1.2.0 onward');
});
