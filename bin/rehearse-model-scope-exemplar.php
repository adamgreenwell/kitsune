<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Process\Process;

const MODEL_SCOPE_MANIFEST = 'tools/extension-compatibility/exemplar/model-scope-manifest.json';
const MODEL_SCOPE_CONSUMER = 'tools/extension-compatibility/exemplar/consumers/model-scope.php';
const MODEL_SCOPE_FIXTURE = 'tools/extension-compatibility/exemplar/fixtures/model-scope.php';

$root = dirname(__DIR__);
require $root.'/tools/extension-compatibility/exemplar/model-scope-runtime.php';

$temporary = sys_get_temp_dir().'/kitsune-model-scope-exemplar-'.bin2hex(random_bytes(12));
$exitCode = 0;
try {
    if ($argc !== 5) {
        throw new InvalidArgumentException('Usage: php bin/rehearse-model-scope-exemplar.php BASELINE_TREE CANDIDATE_TREE CANDIDATE_AUTOLOAD CANDIDATE_CORE_SRC');
    }
    [, $baselineTree, $candidateTree, $autoloadPath, $coreSourcePath] = $argv;
    $autoload = realpath($autoloadPath);
    $coreSource = realpath($coreSourcePath);
    if ($autoload === false || ! is_file($autoload) || $coreSource === false || ! is_dir($coreSource)
        || basename($coreSource) !== 'src') {
        throw new InvalidArgumentException('Expected a trusted candidate autoloader and Core package src directory.');
    }
    if (! is_file($root.'/vendor/autoload.php')) {
        throw new RuntimeException('Install trusted checker dependencies in this checkout first.');
    }
    require $root.'/vendor/autoload.php';
    foreach ([Filesystem::class, ParserFactory::class, NodeFinder::class, NodeTraverser::class, NameResolver::class, Process::class] as $checkerClass) {
        if (! class_exists($checkerClass)) {
            throw new RuntimeException('A trusted checker dependency is missing: '.$checkerClass.'.');
        }
    }

    $baselineTree = modelScopeTree($root, $baselineTree);
    $candidateTree = modelScopeTree($root, $candidateTree);
    $manifest = modelScopeManifest(modelScopeTreeFile($root, $baselineTree, MODEL_SCOPE_MANIFEST));
    $consumer = modelScopeTreeFile($root, $baselineTree, MODEL_SCOPE_CONSUMER);
    if ($manifest !== modelScopeManifest(modelScopeTreeFile($root, $candidateTree, MODEL_SCOPE_MANIFEST))
        || $consumer !== modelScopeTreeFile($root, $candidateTree, MODEL_SCOPE_CONSUMER)
        || hash('sha256', $consumer) !== $manifest['consumer_sha256']) {
        throw new RuntimeException('The candidate changed the retained authored consumer or its manifest.');
    }
    modelScopeAuditConsumer($consumer, $manifest);
    $core = modelScopeVerifyCorePackage($root, $candidateTree, dirname($coreSource));
    $fixture = modelScopeTreeFile($root, $candidateTree, MODEL_SCOPE_FIXTURE);

    $files = new Filesystem;
    $files->makeDirectory($temporary, 0700);
    foreach (['host/bootstrap/cache', 'host/storage/framework/views', 'host/storage/logs'] as $directory) {
        $files->ensureDirectoryExists($temporary.'/'.$directory);
    }
    $files->put($temporary.'/consumer.php', $consumer);
    $files->put($temporary.'/fixture.php', $fixture);
    $files->put($temporary.'/core-blobs.json', json_encode($core['blobs'], JSON_THROW_ON_ERROR));
    $check = new Process([PHP_BINARY, __FILE__, '--execute', $autoload, $coreSource,
        $temporary.'/host', $temporary.'/consumer.php', $temporary.'/fixture.php', $temporary.'/core-blobs.json',
        $temporary.'/fixture-observation'], timeout: 30);
    $check->run();
    if (! $check->isSuccessful() || $check->getOutput() !== "compatible\n" || $check->getErrorOutput() !== ''
        || ! is_file($temporary.'/fixture-observation')) {
        throw new RuntimeException('The retained consumer failed against the candidate runtime. '.trim($check->getErrorOutput()));
    }
    $observation = (string) file_get_contents($temporary.'/fixture-observation');
    if ($observation === '') {
        throw new RuntimeException('The candidate fixture did not leave a checked runtime observation.');
    }

    echo json_encode([
        'result' => 'compatible',
        'baseline_tree' => $baselineTree,
        'candidate_tree' => $candidateTree,
        'consumer_sha256' => $manifest['consumer_sha256'],
        'fixture_blob' => modelScopeBlobId($fixture),
        'fixture_observation' => $observation,
        'runtime_core_tree' => $core['tree'],
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Model scope exemplar refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($temporary);
    }
}

exit($exitCode);

function modelScopeRunGit(string $root, array $arguments): string
{
    $process = new Process(['git', '-C', $root, ...$arguments], timeout: 30);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('Could not read the exact candidate Git tree. '.trim($process->getErrorOutput()));
    }

    return $process->getOutput();
}

function modelScopeTree(string $root, string $tree): string
{
    if (preg_match('/\A[0-9a-f]{40}\z/', $tree) !== 1
        || trim(modelScopeRunGit($root, ['rev-parse', '--verify', $tree.'^{tree}'])) !== $tree) {
        throw new InvalidArgumentException('Expected an exact 40-character Git source tree.');
    }

    return $tree;
}

function modelScopeTreeFile(string $root, string $tree, string $path): string
{
    return modelScopeRunGit($root, ['show', $tree.':'.$path]);
}

/** @return array{probe:string, consumer_sha256:string, allowed_core_types:list<string>, allowed_core_methods:list<string>} */
function modelScopeManifest(string $bytes): array
{
    $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($manifest) || ($manifest['probe'] ?? null) !== 'model-scope'
        || ! is_string($manifest['consumer_sha256'] ?? null)
        || preg_match('/\A[0-9a-f]{64}\z/', $manifest['consumer_sha256']) !== 1
        || ! is_array($manifest['allowed_core_types'] ?? null)
        || ! is_array($manifest['allowed_core_methods'] ?? null)) {
        throw new InvalidArgumentException('The retained consumer manifest is malformed.');
    }

    return $manifest;
}

function modelScopeAuditConsumer(string $bytes, array $manifest): void
{
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse($bytes) ?? []);
    $finder = new NodeFinder;
    foreach ($finder->findInstanceOf($ast, Node\Name::class) as $name) {
        $resolved = $name->getAttribute('resolvedName');
        $type = $resolved instanceof Node\Name ? $resolved->toString() : $name->toString();
        if (str_starts_with($type, 'Kitsune\\Core\\') && ! in_array($type, $manifest['allowed_core_types'], true)) {
            throw new RuntimeException('The authored consumer imports an unselected Core type: '.$type.'.');
        }
    }
    foreach ($finder->findInstanceOf($ast, Node\Expr\StaticCall::class) as $call) {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
            throw new RuntimeException('The authored consumer has an unreviewed dynamic static call.');
        }
        $resolved = $call->class->getAttribute('resolvedName');
        $type = $resolved instanceof Node\Name ? $resolved->toString() : $call->class->toString();
        if (str_starts_with($type, 'Kitsune\\Core\\')
            && ! in_array($type.'::'.$call->name->toString(), $manifest['allowed_core_methods'], true)) {
            throw new RuntimeException('The authored consumer calls an unselected Core method: '.$type.'::'.$call->name->toString().'.');
        }
    }
}

/** @return array{tree:string, blobs:array<string, string>} */
function modelScopeVerifyCorePackage(string $root, string $tree, string $corePackage): array
{
    $rows = explode("\0", modelScopeRunGit($root, ['ls-tree', '-rz', $tree, '--', 'packages/core']));
    $expected = [];
    $sourceBlobs = [];
    foreach ($rows as $row) {
        if ($row === '') {
            continue;
        }
        if (preg_match('/\A100644 blob ([0-9a-f]{40})\t(packages\/core\/[^\0]+)\z/', $row, $parts) !== 1) {
            throw new RuntimeException('The candidate Core package tree has an unsupported entry.');
        }
        $relative = substr($parts[2], strlen('packages/core/'));
        $file = $corePackage.'/'.$relative;
        if (is_link($file) || ! is_file($file) || modelScopeBlobId((string) file_get_contents($file)) !== $parts[1]) {
            throw new RuntimeException('Installed Core package differs from candidate tree: '.$relative.'.');
        }
        $expected[$relative] = true;
        if (str_starts_with($relative, 'src/')) {
            $sourceBlobs[$relative] = $parts[1];
        }
    }
    if ($expected === [] || $sourceBlobs === []) {
        throw new RuntimeException('The candidate tree has no Core package source.');
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($corePackage, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isLink()) {
            throw new RuntimeException('Installed Core package contains a symlink.');
        }
        if ($file->isFile()) {
            $relative = substr($file->getPathname(), strlen($corePackage) + 1);
            if (! isset($expected[$relative])) {
                throw new RuntimeException('Installed Core package has an untracked file: '.$relative.'.');
            }
        }
    }

    return [
        'tree' => trim(modelScopeRunGit($root, ['rev-parse', '--verify', $tree.':packages/core'])),
        'blobs' => $sourceBlobs,
    ];
}
