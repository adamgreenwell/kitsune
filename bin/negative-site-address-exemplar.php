<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

$exitCode = 0;
$root = dirname(__DIR__);
$temporary = sys_get_temp_dir().'/kitsune-extension-negative-'.bin2hex(random_bytes(12));

try {
    if ($argc !== 4 || preg_match('/\A[0-9a-f]{40}\z/', $argv[1]) !== 1) {
        throw new InvalidArgumentException('Usage: php bin/negative-site-address-exemplar.php BASELINE_TREE CANDIDATE_AUTOLOAD CANDIDATE_CORE_SRC');
    }
    [, $baselineTree, $autoloadPath, $coreSourcePath] = $argv;
    $autoload = realpath($autoloadPath);
    $coreSource = realpath($coreSourcePath);
    if ($autoload === false || ! is_file($autoload) || $coreSource === false || ! is_dir($coreSource)) {
        throw new InvalidArgumentException('Expected a trusted candidate autoloader and Core source directory.');
    }
    if (! is_file($root.'/vendor/autoload.php')) {
        throw new RuntimeException('Install the trusted checker dependencies in this checkout first.');
    }
    require $root.'/vendor/autoload.php';

    $files = new Filesystem;
    $files->makeDirectory($temporary, 0700);
    $files->makeDirectory($temporary.'/git-objects', 0700);
    $gitObjects = realpath(trim(negativeGit($root, ['rev-parse', '--git-path', 'objects'])));
    if ($gitObjects === false) {
        throw new RuntimeException('Could not locate the repository object store.');
    }
    putenv('GIT_OBJECT_DIRECTORY='.$temporary.'/git-objects');
    putenv('GIT_ALTERNATE_OBJECT_DIRECTORIES='.$gitObjects);
    $fixturePath = 'tools/extension-compatibility/exemplar/fixtures/site-address-batch.php';
    $consumerPath = 'tools/extension-compatibility/exemplar/consumers/site-address-batch.php';
    $manifestPath = 'tools/extension-compatibility/exemplar/consumer-manifest.json';
    $sitePath = 'packages/core/src/Models/Site.php';
    $fixture = negativeGit($root, ['show', $baselineTree.':'.$fixturePath], trimOutput: false);
    $site = negativeGit($root, ['show', $baselineTree.':'.$sitePath], trimOutput: false);
    $needle = 'return static function (): array {';
    if (substr_count($fixture, $needle) !== 1 || substr_count($site, 'public static function saveAllInHostOrder(') !== 1) {
        throw new RuntimeException('The fixture or named method changed shape before the control was built.');
    }
    $changedFixture = str_replace($needle,
        $needle."\n    \\Illuminate\\Database\\Eloquent\\Builder::macro('saveAllInHostOrder', static fn (array \$sites): array => \$sites);", $fixture);
    $renamedSite = str_replace('public static function saveAllInHostOrder(',
        'public static function saveAllInHostOrderRenamed(', $site);

    $fixtureOnlyTree = negativeVariantTree($root, $baselineTree, [$fixturePath => $changedFixture], $temporary.'/fixture-index');
    $fixtureRun = negativeCheck($root, $baselineTree, $fixtureOnlyTree, $autoload, $coreSource);
    if (! $fixtureRun->isSuccessful()) {
        throw new RuntimeException('The exact-tree fixture-only change was not accepted. '.trim($fixtureRun->getErrorOutput()));
    }
    $fixtureReport = json_decode($fixtureRun->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    if (($fixtureReport['result'] ?? null) !== 'compatible') {
        throw new RuntimeException('The exact-tree fixture-only change did not report compatibility.');
    }

    $consumer = negativeGit($root, ['show', $baselineTree.':'.$consumerPath], trimOutput: false);
    $manifest = json_decode(negativeGit($root, ['show', $baselineTree.':'.$manifestPath], trimOutput: false), true, flags: JSON_THROW_ON_ERROR);
    $changedConsumer = str_replace('use Kitsune\\Core\\Models\\Site;',
        "use Kitsune\\Core\\Models\\Org;\nuse Kitsune\\Core\\Models\\Site;", $consumer);
    if ($changedConsumer === $consumer) {
        throw new RuntimeException('The authored consumer changed shape before the AST control was built.');
    }
    $manifest['consumer_sha256'] = hash('sha256', $changedConsumer);
    $unselectedTree = negativeVariantTree($root, $baselineTree, [
        $consumerPath => $changedConsumer,
        $manifestPath => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
    ], $temporary.'/ast-index');
    $changedRetained = negativeCheck($root, $baselineTree, $unselectedTree, $autoload, $coreSource);
    if ($changedRetained->isSuccessful()
        || ! str_contains($changedRetained->getErrorOutput(), 'changed the retained authored consumer')) {
        throw new RuntimeException('The checker accepted a changed retained consumer. '.trim($changedRetained->getErrorOutput()));
    }
    $unselected = negativeCheck($root, $unselectedTree, $unselectedTree, $autoload, $coreSource);
    if ($unselected->isSuccessful() || ! str_contains($unselected->getErrorOutput(), 'unselected Core type')) {
        throw new RuntimeException('The AST audit accepted an unselected Core import. '.trim($unselected->getErrorOutput()));
    }

    $brokenTree = negativeVariantTree($root, $fixtureOnlyTree, [$sitePath => $renamedSite], $temporary.'/broken-index');
    if (! $files->copyDirectory(dirname($coreSource), $temporary.'/core-package')) {
        throw new RuntimeException('Could not copy the exact Core source for the negative control.');
    }
    $files->put($temporary.'/core-package/src/Models/Site.php', $renamedSite);
    $mismatched = negativeCheck($root, $baselineTree, $brokenTree, $autoload, $coreSource);
    if ($mismatched->isSuccessful() || ! str_contains($mismatched->getErrorOutput(), 'Installed Core package differs')) {
        throw new RuntimeException('The fixture changed but the checker did not reject a mismatched runtime.');
    }
    $broken = negativeCheck($root, $baselineTree, $brokenTree, $autoload, $temporary.'/core-package/src');
    if ($broken->isSuccessful()
        || ! str_contains($broken->getErrorOutput(), 'lacks the retained saveAllInHostOrder method')) {
        throw new RuntimeException('The changed fixture masked the retained consumer’s named-method break. '.trim($broken->getErrorOutput()));
    }

    $renamedParameterSite = str_replace('$sites', '$siteModels', $site);
    $renamedParameterTree = negativeVariantTree($root, $fixtureOnlyTree,
        [$sitePath => $renamedParameterSite], $temporary.'/parameter-index');
    if (! $files->copyDirectory(dirname($coreSource), $temporary.'/parameter-package')) {
        throw new RuntimeException('Could not copy the Core package for the named-parameter control.');
    }
    $files->put($temporary.'/parameter-package/src/Models/Site.php', $renamedParameterSite);
    $renamedParameter = negativeCheck($root, $baselineTree, $renamedParameterTree,
        $autoload, $temporary.'/parameter-package/src');
    if ($renamedParameter->isSuccessful()
        || ! str_contains($renamedParameter->getErrorOutput(), 'named sites parameter changed')) {
        throw new RuntimeException('The checker accepted a renamed sites parameter. '.trim($renamedParameter->getErrorOutput()));
    }

    echo json_encode([
        'result' => 'negative-controls-passed',
        'baseline_tree' => $baselineTree,
        'fixture_only_tree' => $fixtureOnlyTree,
        'fixture_only_blob' => $fixtureReport['fixture_blob'],
        'unselected_tree' => $unselectedTree,
        'broken_tree' => $brokenTree,
        'renamed_parameter_tree' => $renamedParameterTree,
        'changed_consumer_refused' => true,
        'ast_export_refused' => true,
        'runtime_mismatch_refused' => true,
        'named_method_break_refused' => true,
        'named_parameter_break_refused' => true,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Site address negative control failed: '.$error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($temporary);
    }
}

exit($exitCode);

function negativeGit(string $root, array $arguments, ?string $index = null, ?string $input = null, bool $trimOutput = true): string
{
    $process = new Process(['git', '-C', $root, ...$arguments], env: $index === null ? null : ['GIT_INDEX_FILE' => $index], timeout: 30);
    if ($input !== null) {
        $process->setInput($input);
    }
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('Could not build a disposable Git source tree. '.trim($process->getErrorOutput()));
    }

    return $trimOutput ? trim($process->getOutput()) : $process->getOutput();
}

/** @param array<string, string> $replacements */
function negativeVariantTree(string $root, string $baseTree, array $replacements, string $index): string
{
    negativeGit($root, ['read-tree', $baseTree], $index);
    foreach ($replacements as $path => $bytes) {
        $blob = negativeGit($root, ['hash-object', '-w', '--stdin'], input: $bytes);
        negativeGit($root, ['update-index', '--add', '--cacheinfo', '100644,'.$blob.','.$path], $index);
    }

    return negativeGit($root, ['write-tree'], $index);
}

function negativeCheck(string $root, string $baselineTree, string $candidateTree, string $autoload, string $coreSource): Process
{
    $process = new Process([
        PHP_BINARY, $root.'/bin/rehearse-site-address-exemplar.php', $baselineTree, $candidateTree, $autoload, $coreSource,
    ], timeout: 60);
    $process->run();

    return $process;
}
