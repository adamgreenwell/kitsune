<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use Kitsune\Core\Blueprints\OnCollision;
use Kitsune\Core\Models\Org;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/tools/extension-compatibility/exemplar/site-drafts-runtime.php';

const DRAFT_EXEMPLAR_MANIFEST = 'tools/extension-compatibility/exemplar/site-drafts-manifest.json';
const DRAFT_EXEMPLAR_CONSUMER = 'tools/extension-compatibility/exemplar/consumers/site-drafts.php';
const DRAFT_EXEMPLAR_FIXTURE = 'tools/extension-compatibility/exemplar/fixtures/site-drafts.php';

if (($argv[1] ?? null) === '--execute') {
    try {
        draftExemplarExecuteExact($argv);
        echo "compatible\n";
        exit(0);
    } catch (Throwable $error) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        fwrite(STDERR, 'Site drafts execution refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}

$root = dirname(__DIR__);
$temporary = sys_get_temp_dir().'/kitsune-site-drafts-exemplar-'.bin2hex(random_bytes(12));
$exitCode = 0;
try {
    if ($argc !== 5) {
        throw new InvalidArgumentException('Usage: php bin/rehearse-site-drafts-exemplar.php BASELINE_TREE CANDIDATE_TREE CANDIDATE_AUTOLOAD CANDIDATE_CORE_SRC');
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

    $baselineTree = draftExemplarTree($root, $baselineTree);
    $candidateTree = draftExemplarTree($root, $candidateTree);
    $manifest = draftExemplarManifest(draftExemplarTreeFile($root, $baselineTree, DRAFT_EXEMPLAR_MANIFEST));
    $consumer = draftExemplarTreeFile($root, $baselineTree, DRAFT_EXEMPLAR_CONSUMER);
    if ($manifest !== draftExemplarManifest(draftExemplarTreeFile($root, $candidateTree, DRAFT_EXEMPLAR_MANIFEST))
        || $consumer !== draftExemplarTreeFile($root, $candidateTree, DRAFT_EXEMPLAR_CONSUMER)
        || hash('sha256', $consumer) !== $manifest['consumer_sha256']) {
        throw new RuntimeException('The candidate changed the retained authored consumer or its manifest.');
    }
    draftExemplarAuditConsumer($consumer, $manifest);
    $core = draftExemplarVerifyCorePackage($root, $candidateTree, dirname($coreSource));
    $fixture = draftExemplarTreeFile($root, $candidateTree, DRAFT_EXEMPLAR_FIXTURE);

    $files = new Filesystem;
    $files->makeDirectory($temporary, 0700);
    foreach (['host/bootstrap/cache', 'host/storage/framework/views', 'host/storage/logs'] as $directory) {
        $files->ensureDirectoryExists($temporary.'/'.$directory);
    }
    $files->put($temporary.'/consumer.php', $consumer);
    $files->put($temporary.'/fixture.php', $fixture);
    $files->put($temporary.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $files->put($temporary.'/core-blobs.json', json_encode($core['blobs'], JSON_THROW_ON_ERROR));
    $check = new Process([PHP_BINARY, __FILE__, '--execute', $autoload, $coreSource,
        $temporary.'/host', $temporary.'/consumer.php', $temporary.'/fixture.php', $temporary.'/manifest.json', $temporary.'/core-blobs.json',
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
        'fixture_blob' => draftExemplarBlobId($fixture),
        'fixture_observation' => $observation,
        'runtime_core_tree' => $core['tree'],
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Site drafts exemplar refused: '.$error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($temporary);
    }
}

exit($exitCode);

function draftExemplarExecuteExact(array $arguments): void
{
    if (count($arguments) !== 10) {
        throw new InvalidArgumentException('The candidate execution inputs are incomplete.');
    }
    [, , $autoload, $coreSource, $hostRoot, $consumerPath, $fixturePath, $manifestPath, $blobsPath, $observationPath] = $arguments;
    $loader = draftExemplarCandidateLoader(require $autoload);
    $blobs = json_decode((string) file_get_contents($blobsPath), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($blobs)) {
        throw new RuntimeException('The selected Core blob list is malformed.');
    }
    $manifest = draftExemplarManifest((string) file_get_contents($manifestPath));
    draftExemplarSelectCoreLoader($loader, $autoload, $coreSource);
    $observation = draftExemplarExecute($autoload, $coreSource, $hostRoot, $consumerPath, $fixturePath, $manifest, $blobs);
    if (file_put_contents($observationPath, $observation) !== strlen($observation)) {
        throw new RuntimeException('The checked fixture observation could not be saved.');
    }
}
function draftExemplarRunGit(string $root, array $arguments): string
{
    $process = new Process(['git', '-C', $root, ...$arguments], timeout: 30);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('Could not read the exact candidate Git tree. '.trim($process->getErrorOutput()));
    }

    return $process->getOutput();
}

function draftExemplarTree(string $root, string $tree): string
{
    if (preg_match('/\A[0-9a-f]{40}\z/', $tree) !== 1
        || trim(draftExemplarRunGit($root, ['rev-parse', '--verify', $tree.'^{tree}'])) !== $tree) {
        throw new InvalidArgumentException('Expected an exact 40-character Git source tree.');
    }

    return $tree;
}

function draftExemplarTreeFile(string $root, string $tree, string $path): string
{
    return draftExemplarRunGit($root, ['show', $tree.':'.$path]);
}

function draftExemplarAuditConsumer(string $bytes, array $manifest): void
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
        if (str_starts_with($type, 'Kitsune\\Core\\')) {
            throw new RuntimeException('The authored consumer calls an unselected Core method: '.$type.'::'.$call->name->toString().'.');
        }
    }
    foreach ($finder->findInstanceOf($ast, Node\Expr\ClassConstFetch::class) as $fetch) {
        if (! $fetch->class instanceof Node\Name || ! $fetch->name instanceof Node\Identifier) {
            continue;
        }
        $resolved = $fetch->class->getAttribute('resolvedName');
        $type = $resolved instanceof Node\Name ? $resolved->toString() : $fetch->class->toString();
        $name = $fetch->name->toString();
        if (str_starts_with($type, 'Kitsune\\Core\\')
            && ! ($name === 'class' && in_array($type, $manifest['allowed_core_types'], true))
            && ! ($type === OnCollision::class && in_array($name, ['Fail', 'Skip'], true))) {
            throw new RuntimeException('The authored consumer reads an unselected Core constant or case.');
        }
    }
}

function draftExemplarSelectCoreLoader(ClassLoader $loader, string $autoload, string $coreSource): void
{
    $installedSource = realpath(dirname($autoload).'/kitsune/core/src');
    if ($installedSource === false) {
        throw new RuntimeException('The candidate autoloader does not install kitsune/core.');
    }
    $mapped = [];
    foreach ($loader->getClassMap() as $type => $file) {
        if (! str_starts_with($type, 'Kitsune\\Core\\') || str_starts_with($type, 'Kitsune\\Core\\Tests\\')) {
            continue;
        }
        $actual = realpath($file);
        if ($actual === false || ! str_starts_with($actual, $installedSource.'/')) {
            throw new RuntimeException('The candidate Core classmap points outside its installed package: '.$type.'.');
        }
        $selected = $coreSource.substr($actual, strlen($installedSource));
        if (! is_file($selected)) {
            throw new RuntimeException('The selected candidate Core package lacks a mapped class: '.$type.'.');
        }
        $mapped[$type] = $selected;
    }
    $loader->setPsr4('Kitsune\\Core\\', [$coreSource]);
    $loader->addClassMap($mapped);
}

function draftExemplarVerifyCorePackage(string $root, string $tree, string $corePackage): array
{
    $rows = explode("\0", draftExemplarRunGit($root, ['ls-tree', '-rz', $tree, '--', 'packages/core']));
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
        if (is_link($file) || ! is_file($file) || draftExemplarBlobId((string) file_get_contents($file)) !== $parts[1]) {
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
        'tree' => trim(draftExemplarRunGit($root, ['rev-parse', '--verify', $tree.':packages/core'])),
        'blobs' => $sourceBlobs,
    ];
}
