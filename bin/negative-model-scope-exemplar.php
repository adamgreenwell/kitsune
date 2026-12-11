<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
$temporary = sys_get_temp_dir().'/kitsune-model-scope-negative-'.bin2hex(random_bytes(12));
$exitCode = 0;
try {
    if ($argc !== 4 || preg_match('/\A[0-9a-f]{40}\z/', $argv[1]) !== 1) {
        throw new InvalidArgumentException('Usage: php bin/negative-model-scope-exemplar.php BASELINE_TREE CANDIDATE_AUTOLOAD CANDIDATE_CORE_SRC');
    }
    [, $baselineTree, $autoloadPath, $coreSourcePath] = $argv;
    $autoload = realpath($autoloadPath);
    $coreSource = realpath($coreSourcePath);
    if ($autoload === false || ! is_file($autoload) || $coreSource === false || ! is_dir($coreSource)) {
        throw new InvalidArgumentException('Expected a trusted candidate autoloader and Core source directory.');
    }
    if (! is_file($root.'/vendor/autoload.php')) {
        throw new RuntimeException('Install trusted checker dependencies in this checkout first.');
    }
    require $root.'/vendor/autoload.php';
    $files = new Filesystem;
    $files->makeDirectory($temporary, 0700);
    $files->makeDirectory($temporary.'/git-objects', 0700);
    $gitObjects = realpath(trim(modelScopeNegativeGit($root, ['rev-parse', '--git-path', 'objects'])));
    if ($gitObjects === false) {
        throw new RuntimeException('Could not locate the repository object store.');
    }
    putenv('GIT_OBJECT_DIRECTORY='.$temporary.'/git-objects');
    putenv('GIT_ALTERNATE_OBJECT_DIRECTORIES='.$gitObjects);

    $fixturePath = 'tools/extension-compatibility/exemplar/fixtures/model-scope.php';
    $consumerPath = 'tools/extension-compatibility/exemplar/consumers/model-scope.php';
    $manifestPath = 'tools/extension-compatibility/exemplar/model-scope-manifest.json';
    $rulePath = 'packages/core/src/Validation/Rule.php';
    $uniquePath = 'packages/core/src/Validation/ScopedUnique.php';
    $existsPath = 'packages/core/src/Validation/ScopedExists.php';
    $scopePath = 'packages/core/src/Tenancy/Concerns/EnforcesScope.php';
    $builderPath = 'packages/core/src/Tenancy/ScopedBuilder.php';
    $pivotPath = 'src/Tenancy/Attributes/OrgScopedThroughPivot.php';
    $fixture = modelScopeNegativeGit($root, ['show', $baselineTree.':'.$fixturePath], trimOutput: false);
    $consumer = modelScopeNegativeGit($root, ['show', $baselineTree.':'.$consumerPath], trimOutput: false);
    $manifest = json_decode(modelScopeNegativeGit($root, ['show', $baselineTree.':'.$manifestPath], trimOutput: false), true, flags: JSON_THROW_ON_ERROR);
    $rule = modelScopeNegativeGit($root, ['show', $baselineTree.':'.$rulePath], trimOutput: false);
    $unique = modelScopeNegativeGit($root, ['show', $baselineTree.':'.$uniquePath], trimOutput: false);
    $exists = modelScopeNegativeGit($root, ['show', $baselineTree.':'.$existsPath], trimOutput: false);
    $scope = modelScopeNegativeGit($root, ['show', $baselineTree.':'.$scopePath], trimOutput: false);
    $builder = modelScopeNegativeGit($root, ['show', $baselineTree.':'.$builderPath], trimOutput: false);

    $fixtureChange = modelScopeReplaceOnce($fixture, '$context->setOrg($studio);', '$context->forget()->setOrg($studio);');
    $fixtureChange = modelScopeReplaceOnce($fixtureChange, "['slug' => 'note']", "['slug' => 'reference']");
    $fixtureTree = modelScopeNegativeVariant($root, $baselineTree,
        [$fixturePath => $fixtureChange], $temporary.'/fixture-index');
    $fixtureRun = modelScopeNegativeCheck($root, $baselineTree, $fixtureTree, $autoload, $coreSource);
    if (! $fixtureRun->isSuccessful()) {
        throw new RuntimeException('The exact-tree fixture-only revision was refused. '.trim($fixtureRun->getErrorOutput()));
    }
    $fixtureReport = json_decode($fixtureRun->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $fixtureBlob = sha1('blob '.strlen($fixtureChange)."\0".$fixtureChange);
    $baselineBlob = sha1('blob '.strlen($fixture)."\0".$fixture);
    if (($fixtureReport['result'] ?? null) !== 'compatible'
        || ($fixtureReport['candidate_tree'] ?? null) !== $fixtureTree
        || ($fixtureReport['fixture_blob'] ?? null) !== $fixtureBlob || $fixtureBlob === $baselineBlob
        || ($fixtureReport['fixture_observation'] ?? null) !== 'reference') {
        throw new RuntimeException('The fixture-only revision did not execute its exact candidate setup.');
    }

    $maskedFixture = modelScopeReplaceOnce($fixtureChange,
        "'collaborator_ids' => [\$editorId, \$instructorId, \$librarianId],",
        "'collaborator_ids' => [\$editorId, \$instructorId, \$librarianId],\n        'masked_result' => true,");
    $maskedTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$fixturePath => $maskedFixture], $temporary.'/masked-index');
    modelScopeNegativeRefuse($root, $baselineTree, $maskedTree, $autoload, $coreSource,
        'undeclared result', 'The fixture was allowed to pass a fabricated result into the consumer.');

    $swappedFixture = modelScopeReplaceOnce($fixtureChange,
        "    return [\n        'orgs' =>",
        "    \\Illuminate\\Support\\Facades\\Validator::swap(new \\stdClass);\n    return [\n        'orgs' =>");
    $swappedTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$fixturePath => $swappedFixture], $temporary.'/swapped-index');
    modelScopeNegativeRefuse($root, $baselineTree, $swappedTree, $autoload, $coreSource,
        'replaced the real Laravel validator', 'The fixture was allowed to replace the validator.');

    $changedConsumer = modelScopeReplaceOnce($consumer, 'use Kitsune\\Core\\Validation\\Rule;',
        "use Kitsune\\Core\\Tenancy\\Context;\nuse Kitsune\\Core\\Validation\\Rule;");
    $manifest['consumer_sha256'] = hash('sha256', $changedConsumer);
    $unselectedTree = modelScopeNegativeVariant($root, $baselineTree, [
        $consumerPath => $changedConsumer,
        $manifestPath => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
    ], $temporary.'/consumer-index');
    modelScopeNegativeRefuse($root, $baselineTree, $unselectedTree, $autoload, $coreSource,
        'changed the retained authored consumer', 'The checker accepted edited author bytes.');
    modelScopeNegativeRefuse($root, $unselectedTree, $unselectedTree, $autoload, $coreSource,
        'unselected Core type', 'The checker accepted an unselected Core import.');

    $renamedRule = modelScopeReplaceOnce($rule, 'function scopedUnique(', 'function scopedUniqueRenamed(');
    $renamedTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$rulePath => $renamedRule], $temporary.'/renamed-index');
    modelScopeNegativeRefuse($root, $baselineTree, $renamedTree, $autoload, $coreSource,
        'Installed Core package differs', 'The checker accepted a mismatched runtime package.');
    $renamedSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/renamed-core',
        ['src/Validation/Rule.php' => $renamedRule]);
    modelScopeNegativeRefuse($root, $baselineTree, $renamedTree, $autoload, $renamedSource,
        'lacks the retained scopedUnique method', 'The checker accepted a removed public rule method.');

    $renamedExists = modelScopeReplaceOnce($rule, 'function scopedExists(', 'function scopedExistsRenamed(');
    $existsMethodTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$rulePath => $renamedExists], $temporary.'/exists-method-index');
    $existsMethodSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/exists-method-core',
        ['src/Validation/Rule.php' => $renamedExists]);
    modelScopeNegativeRefuse($root, $baselineTree, $existsMethodTree, $autoload, $existsMethodSource,
        'lacks the retained scopedExists method', 'The checker accepted a removed existence rule method.');

    $brokenSiteScope = modelScopeReplaceOnce($scope, 'static::addGlobalScope(new SiteScope);',
        '/* negative control: SiteScope removed */');
    $siteScopeTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$scopePath => $brokenSiteScope], $temporary.'/site-scope-index');
    $siteScopeSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/site-scope-core',
        ['src/Tenancy/Concerns/EnforcesScope.php' => $brokenSiteScope]);
    modelScopeNegativeRefuse($root, $baselineTree, $siteScopeTree, $autoload, $siteScopeSource,
        'sibling Site did not retain', 'The consumer missed a removed Site scope.');

    $brokenPivotScope = modelScopeReplaceOnce($scope, 'static::addGlobalScope(new OrgMembershipScope($attribute));',
        '/* negative control: OrgMembershipScope removed */');
    $pivotScopeTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$scopePath => $brokenPivotScope], $temporary.'/pivot-scope-index');
    $pivotScopeSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/pivot-scope-core',
        ['src/Tenancy/Concerns/EnforcesScope.php' => $brokenPivotScope]);
    modelScopeNegativeRefuse($root, $baselineTree, $pivotScopeTree, $autoload, $pivotScopeSource,
        'sibling Site did not retain', 'The consumer missed a removed membership scope.');

    $pivot = modelScopeNegativeGit($root, ['show', $baselineTree.':packages/core/'.$pivotPath], trimOutput: false);
    $renamedPivot = modelScopeReplaceOnce($pivot, "        public string \$orgKey = 'org_id',\n    ) {}",
        "        string \$organizationKey = 'org_id',\n    ) {\n        \$this->orgKey = \$organizationKey;\n    }\n\n    public string \$orgKey;");
    $renamedPivotTree = modelScopeNegativeVariant($root, $fixtureTree,
        ['packages/core/'.$pivotPath => $renamedPivot], $temporary.'/named-pivot-index');
    $renamedPivotSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/named-pivot-core',
        [$pivotPath => $renamedPivot]);
    modelScopeNegativeRefuse($root, $baselineTree, $renamedPivotTree, $autoload, $renamedPivotSource,
        'Unknown named parameter $orgKey', 'The rehearsal missed a renamed membership column parameter.');

    $membershipPath = 'src/Tenancy/Scopes/OrgMembershipScope.php';
    $membership = modelScopeNegativeGit($root, ['show', $baselineTree.':packages/core/'.$membershipPath], trimOutput: false);
    $defaultMembership = str_replace(
        ['$this->through->table', '$this->through->foreignKey', '$this->through->orgKey'],
        ["'fixture_org_collaborator'", "'collaborator_id'", "'org_id'"],
        $membership,
        $replacements,
    );
    if ($replacements !== 5) {
        throw new RuntimeException('The membership lookup changed shape before the control was built.');
    }
    $defaultMembershipTree = modelScopeNegativeVariant($root, $fixtureTree,
        ['packages/core/'.$membershipPath => $defaultMembership], $temporary.'/default-membership-index');
    $defaultMembershipSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/default-membership-core',
        [$membershipPath => $defaultMembership]);
    modelScopeNegativeRefuse($root, $baselineTree, $defaultMembershipTree, $autoload, $defaultMembershipSource,
        'The explicit Org membership column did not preserve scope.', 'The rehearsal accepted a lookup that ignored the configured pivot.');

    $brokenScope = modelScopeReplaceOnce($scope, 'static::addGlobalScope(new OrgScope);',
        '/* negative control: OrgScope removed */');
    $scopeTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$scopePath => $brokenScope], $temporary.'/scope-index');
    $scopeSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/scope-core',
        ['src/Tenancy/Concerns/EnforcesScope.php' => $brokenScope]);
    modelScopeNegativeRefuse($root, $baselineTree, $scopeTree, $autoload, $scopeSource,
        'independent Org did not receive', 'The consumer missed a removed Org scope.');

    $brokenWriteGuard = modelScopeReplaceOnce($scope,
        "\n            \$model->guardScopeWrite(\$declared);\n        });",
        "\n            /* negative control: create-time scope-key guard removed */\n        });");
    $brokenBuilderGuard = modelScopeReplaceOnce($builder,
        "protected function guardScopeKeys(array \$values): void\n    {\n",
        "protected function guardScopeKeys(array \$values): void\n    {\n        return;\n");
    $writeGuardTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$scopePath => $brokenWriteGuard, $builderPath => $brokenBuilderGuard], $temporary.'/write-guard-index');
    $writeGuardSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/write-guard-core',
        ['src/Tenancy/Concerns/EnforcesScope.php' => $brokenWriteGuard,
            'src/Tenancy/ScopedBuilder.php' => $brokenBuilderGuard]);
    modelScopeNegativeRefuse($root, $baselineTree, $writeGuardTree, $autoload, $writeGuardSource,
        'A Site-scoped model wrote to another Org.', 'The consumer missed a removed write guard.');

    $brokenUnique = modelScopeReplaceOnce($unique, 'if (EntryWriteReads::exists($query)) {',
        'if (false && EntryWriteReads::exists($query)) {');
    $uniqueTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$uniquePath => $brokenUnique], $temporary.'/unique-index');
    $uniqueSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/unique-core',
        ['src/Validation/ScopedUnique.php' => $brokenUnique]);
    modelScopeNegativeRefuse($root, $baselineTree, $uniqueTree, $autoload, $uniqueSource,
        'first Site did not receive', 'The consumer missed a disabled uniqueness rule.');

    $brokenExists = modelScopeReplaceOnce($exists, 'if (! EntryWriteReads::exists($query)) {', 'if (false) {');
    $existsTree = modelScopeNegativeVariant($root, $fixtureTree,
        [$existsPath => $brokenExists], $temporary.'/exists-index');
    $existsSource = modelScopeNegativeCorePackage($files, $coreSource, $temporary.'/exists-core',
        ['src/Validation/ScopedExists.php' => $brokenExists]);
    modelScopeNegativeRefuse($root, $baselineTree, $existsTree, $autoload, $existsSource,
        'validators ignored an author filter', 'The consumer missed a disabled existence rule.');

    echo json_encode([
        'result' => 'negative-controls-passed',
        'baseline_tree' => $baselineTree,
        'fixture_only_tree' => $fixtureTree,
        'fixture_only_blob' => $fixtureReport['fixture_blob'],
        'masked_fixture_refused' => true,
        'validator_swap_refused' => true,
        'changed_consumer_refused' => true,
        'unselected_core_import_refused' => true,
        'runtime_mismatch_refused' => true,
        'removed_rule_methods_refused' => true,
        'removed_org_scope_refused' => true,
        'removed_site_scope_refused' => true,
        'removed_membership_scope_refused' => true,
        'renamed_membership_column_parameter_refused' => true,
        'ignored_membership_configuration_refused' => true,
        'removed_write_guard_refused' => true,
        'broken_validation_refused' => true,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Model scope negative control failed: '.$error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($temporary);
    }
}

exit($exitCode);

function modelScopeReplaceOnce(string $bytes, string $needle, string $replacement): string
{
    if (substr_count($bytes, $needle) !== 1) {
        throw new RuntimeException('A negative-control source changed shape before the control was built.');
    }

    return str_replace($needle, $replacement, $bytes);
}

function modelScopeNegativeGit(string $root, array $arguments, ?string $index = null, ?string $input = null, bool $trimOutput = true): string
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
function modelScopeNegativeVariant(string $root, string $baseTree, array $replacements, string $index): string
{
    modelScopeNegativeGit($root, ['read-tree', $baseTree], $index);
    foreach ($replacements as $path => $bytes) {
        $blob = modelScopeNegativeGit($root, ['hash-object', '-w', '--stdin'], input: $bytes);
        modelScopeNegativeGit($root, ['update-index', '--add', '--cacheinfo', '100644,'.$blob.','.$path], $index);
    }

    return modelScopeNegativeGit($root, ['write-tree'], $index);
}

/** @param array<string, string> $replacements */
function modelScopeNegativeCorePackage(Filesystem $files, string $coreSource, string $destination, array $replacements): string
{
    if (! $files->copyDirectory(dirname($coreSource), $destination)) {
        throw new RuntimeException('Could not copy the exact Core package for a negative control.');
    }
    foreach ($replacements as $relative => $bytes) {
        $files->put($destination.'/'.$relative, $bytes);
    }

    return $destination.'/src';
}

function modelScopeNegativeCheck(string $root, string $baselineTree, string $candidateTree, string $autoload, string $coreSource): Process
{
    $process = new Process([PHP_BINARY, $root.'/bin/rehearse-model-scope-exemplar.php',
        $baselineTree, $candidateTree, $autoload, $coreSource], timeout: 60);
    $process->run();

    return $process;
}

function modelScopeNegativeRefuse(string $root, string $baselineTree, string $candidateTree, string $autoload,
    string $coreSource, string $reason, string $message): void
{
    $check = modelScopeNegativeCheck($root, $baselineTree, $candidateTree, $autoload, $coreSource);
    if ($check->isSuccessful() || ! str_contains($check->getErrorOutput(), $reason)) {
        throw new RuntimeException($message.' '.trim($check->getErrorOutput()));
    }
}
