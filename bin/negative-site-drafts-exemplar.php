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
$temporary = sys_get_temp_dir().'/kitsune-site-drafts-negative-'.bin2hex(random_bytes(12));
$exitCode = 0;
try {
    if ($argc !== 4 || preg_match('/\A[0-9a-f]{40}\z/', $argv[1]) !== 1) {
        throw new InvalidArgumentException('Usage: php bin/negative-site-drafts-exemplar.php BASELINE_TREE CANDIDATE_AUTOLOAD CANDIDATE_CORE_SRC');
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
    $gitObjects = realpath(trim(draftNegativeGit($root, ['rev-parse', '--git-path', 'objects'])));
    if ($gitObjects === false) {
        throw new RuntimeException('Could not locate the repository object store.');
    }
    putenv('GIT_OBJECT_DIRECTORY='.$temporary.'/git-objects');
    putenv('GIT_ALTERNATE_OBJECT_DIRECTORIES='.$gitObjects);

    $fixturePath = 'tools/extension-compatibility/exemplar/fixtures/site-drafts.php';
    $consumerPath = 'tools/extension-compatibility/exemplar/consumers/site-drafts.php';
    $manifestPath = 'tools/extension-compatibility/exemplar/site-drafts-manifest.json';
    $fieldsPath = 'packages/core/src/Content/SiteDraftFields.php';
    $writerPath = 'packages/core/src/Content/SiteDraftWriter.php';
    $snapshotPath = 'packages/core/src/Content/SiteDraftSnapshot.php';
    $accessPath = 'packages/core/src/Content/SiteDraftAccess.php';
    $applierPath = 'packages/core/src/Blueprints/BlueprintApplier.php';
    $fixture = draftNegativeGit($root, ['show', $baselineTree.':'.$fixturePath], trimOutput: false);
    $consumer = draftNegativeGit($root, ['show', $baselineTree.':'.$consumerPath], trimOutput: false);
    $manifest = json_decode(draftNegativeGit($root, ['show', $baselineTree.':'.$manifestPath], trimOutput: false), true, flags: JSON_THROW_ON_ERROR);
    $fields = draftNegativeGit($root, ['show', $baselineTree.':'.$fieldsPath], trimOutput: false);
    $writer = draftNegativeGit($root, ['show', $baselineTree.':'.$writerPath], trimOutput: false);
    $snapshot = draftNegativeGit($root, ['show', $baselineTree.':'.$snapshotPath], trimOutput: false);
    $access = draftNegativeGit($root, ['show', $baselineTree.':'.$accessPath], trimOutput: false);
    $applier = draftNegativeGit($root, ['show', $baselineTree.':'.$applierPath], trimOutput: false);

    $fixtureChange = draftReplaceOnce($fixture, '$context->setOrg($org);', '$context->forget()->setOrg($org);');
    $fixtureChange = draftReplaceOnce($fixtureChange, 'librarian@example.test', 'reader@example.test');
    $fixtureTree = draftNegativeVariant($root, $baselineTree,
        [$fixturePath => $fixtureChange], $temporary.'/fixture-index');
    $fixtureRun = draftNegativeCheck($root, $baselineTree, $fixtureTree, $autoload, $coreSource);
    if (! $fixtureRun->isSuccessful()) {
        throw new RuntimeException('The exact-tree fixture-only revision was refused. '.trim($fixtureRun->getErrorOutput()));
    }
    $fixtureReport = json_decode($fixtureRun->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $fixtureBlob = sha1('blob '.strlen($fixtureChange)."\0".$fixtureChange);
    $baselineBlob = sha1('blob '.strlen($fixture)."\0".$fixture);
    if (($fixtureReport['result'] ?? null) !== 'compatible'
        || ($fixtureReport['candidate_tree'] ?? null) !== $fixtureTree
        || ($fixtureReport['fixture_blob'] ?? null) !== $fixtureBlob || $fixtureBlob === $baselineBlob
        || ($fixtureReport['fixture_observation'] ?? null) !== 'reader@example.test') {
        throw new RuntimeException('The fixture-only revision did not execute its exact candidate setup.');
    }

    $maskedFixture = draftReplaceOnce($fixtureChange,
        "return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');",
        "return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset') + ['masked_result' => true];");
    $maskedTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $maskedFixture], $temporary.'/masked-index');
    draftNegativeRefuse($root, $baselineTree, $maskedTree, $autoload, $coreSource,
        'undeclared result', 'The fixture was allowed to pass a fabricated result into the consumer.');

    $swappedFixture = draftReplaceOnce($fixtureChange,
        "        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');",
        "        \\Illuminate\\Support\\Facades\\Validator::swap(new \\stdClass);\n        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');");
    $swappedTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $swappedFixture], $temporary.'/swapped-index');
    draftNegativeRefuse($root, $baselineTree, $swappedTree, $autoload, $coreSource,
        'replaced the real Laravel validator', 'The fixture was allowed to replace the validator.');

    $fakeWriterFixture = draftReplaceOnce($fixtureChange,
        "        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');",
        "        app()->instance(\\Kitsune\\Core\\Content\\SiteDraftWriter::class, new \\stdClass);\n        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');");
    $fakeWriterTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $fakeWriterFixture], $temporary.'/fake-writer-index');
    draftNegativeRefuse($root, $baselineTree, $fakeWriterTree, $autoload, $coreSource,
        'replaced a real Core draft service', 'The fixture was allowed to bind a fake draft writer.');

    $gateOverrideFixture = draftReplaceOnce($fixtureChange,
        "        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');",
        "        \\Illuminate\\Support\\Facades\\Gate::before(static fn (): bool => true);\n        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');");
    $gateOverrideTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $gateOverrideFixture], $temporary.'/gate-override-index');
    draftNegativeRefuse($root, $baselineTree, $gateOverrideTree, $autoload, $coreSource,
        'changed Laravel Gate callbacks or policies', 'The fixture was allowed to override draft authorization.');

    $earlyGateFixture = draftReplaceOnce($fixtureChange,
        "    'before_blueprints' => static function (): void {",
        "    'before_blueprints' => static function (): void {\n        \\Illuminate\\Support\\Facades\\Gate::before(static fn (): bool => true);");
    $earlyGateTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $earlyGateFixture], $temporary.'/early-gate-index');
    draftNegativeRefuse($root, $baselineTree, $earlyGateTree, $autoload, $coreSource,
        'changed Laravel Gate callbacks or policies', 'The early fixture phase was allowed to override draft authorization.');

    $listenerFixture = draftReplaceOnce($fixtureChange,
        "    'before_blueprints' => static function (): void {",
        "    'before_blueprints' => static function (): void {\n        \\Kitsune\\Core\\Models\\Role::updating(static fn (\\Kitsune\\Core\\Models\\Role \$role): bool => \$role->handle !== 'dam_viewer');");
    $listenerTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $listenerFixture], $temporary.'/listener-index');
    draftNegativeRefuse($root, $baselineTree, $listenerTree, $autoload, $coreSource,
        'host event, validation, or container hooks: listeners', 'The fixture was allowed to cancel a broken role update.');

    $scopeHookFixture = draftReplaceOnce($fixtureChange,
        "    'before_blueprints' => static function (): void {",
        "    'before_blueprints' => static function (): void {\n        \\Kitsune\\Core\\Models\\Role::addGlobalScope('mask-role', static fn (\$query) => \$query);");
    $scopeHookTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $scopeHookFixture], $temporary.'/scope-hook-index');
    draftNegativeRefuse($root, $baselineTree, $scopeHookTree, $autoload, $coreSource,
        'host event, validation, or container hooks: role_scopes', 'The fixture was allowed to add a Role scope.');

    $validatorHookFixture = draftReplaceOnce($fixtureChange,
        "    'before_blueprints' => static function (): void {",
        "    'before_blueprints' => static function (): void {\n        \\Illuminate\\Support\\Facades\\Validator::extend('mask_rule', static fn (): bool => true);");
    $validatorHookTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $validatorHookFixture], $temporary.'/validator-hook-index');
    draftNegativeRefuse($root, $baselineTree, $validatorHookTree, $autoload, $coreSource,
        'host event, validation, or container hooks: validator_extensions', 'The fixture was allowed to change validator extensions.');

    $containerHookFixture = draftReplaceOnce($fixtureChange,
        "    'before_blueprints' => static function (): void {",
        "    'before_blueprints' => static function (): void {\n        app()->bind(\\Kitsune\\Core\\Relations\\EntryRelationResolver::class, static fn () => new \\stdClass);");
    $containerHookTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $containerHookFixture], $temporary.'/container-hook-index');
    draftNegativeRefuse($root, $baselineTree, $containerHookTree, $autoload, $coreSource,
        'host event, validation, or container hooks: container_bindings', 'The fixture was allowed to rebind a relation service.');

    $roleSwapFixture = draftReplaceOnce($fixtureChange,
        "Role::query()->where('handle', 'studio_author')->sole()->assignTo(\$actor->id);",
        "Role::query()->where('handle', 'dam_contributor')->sole()->assignTo(\$actor->id);");
    $roleSwapTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $roleSwapFixture], $temporary.'/role-swap-index');
    draftNegativeRefuse($root, $baselineTree, $roleSwapTree, $autoload, $coreSource,
        'incorrect draft actor roles', 'The fixture was allowed to replace the authored role assignment.');

    $preseedFixture = draftReplaceOnce($fixtureChange,
        "        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');",
        "        \\Illuminate\\Support\\Facades\\DB::table('entries')->insert([\n            'org_id' => \$org->id, 'site_id' => \$site->id,\n            'entry_type_id' => \\Illuminate\\Support\\Facades\\DB::table('entry_types')->where('handle', 'studio_reading')->value('id'),\n            'type_handle' => 'studio_reading', 'title' => 'Preseeded reading',\n            'slug' => 'preseeded-reading', 'status' => 'draft',\n        ]);\n        return compact('org', 'site', 'sibling', 'actor', 'librarian', 'asset');");
    $preseedTree = draftNegativeVariant($root, $fixtureTree,
        [$fixturePath => $preseedFixture], $temporary.'/preseed-index');
    draftNegativeRefuse($root, $baselineTree, $preseedTree, $autoload, $coreSource,
        'masked or incomplete draft host rows', 'The fixture was allowed to preseed an authored draft.');

    $changedConsumer = draftReplaceOnce($consumer, 'use Kitsune\\Core\\Content\\SiteDraftFields;',
        "use Kitsune\\Core\\Models\\Site;\nuse Kitsune\\Core\\Content\\SiteDraftFields;");
    $manifest['consumer_sha256'] = hash('sha256', $changedConsumer);
    $unselectedTree = draftNegativeVariant($root, $baselineTree, [
        $consumerPath => $changedConsumer,
        $manifestPath => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
    ], $temporary.'/consumer-index');
    draftNegativeRefuse($root, $baselineTree, $unselectedTree, $autoload, $coreSource,
        'changed the retained authored consumer', 'The checker accepted edited author bytes.');
    draftNegativeRefuse($root, $unselectedTree, $unselectedTree, $autoload, $coreSource,
        'unselected Core type', 'The checker accepted an unselected Core import.');

    $renamedFields = draftReplaceOnce($fields, 'function describe(', 'function describeRenamed(');
    $fieldsTree = draftNegativeVariant($root, $fixtureTree,
        [$fieldsPath => $renamedFields], $temporary.'/fields-index');
    draftNegativeRefuse($root, $baselineTree, $fieldsTree, $autoload, $coreSource,
        'Installed Core package differs', 'The checker accepted a mismatched runtime package.');
    $fieldsSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/fields-core',
        ['src/Content/SiteDraftFields.php' => $renamedFields]);
    draftNegativeRefuse($root, $baselineTree, $fieldsTree, $autoload, $fieldsSource,
        'lacks retained member', 'The checker accepted a removed public field description method.');

    $renamedSave = draftReplaceOnce($writer, 'function save(', 'function saveRenamed(');
    $saveTree = draftNegativeVariant($root, $fixtureTree,
        [$writerPath => $renamedSave], $temporary.'/save-index');
    $saveSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/save-core',
        ['src/Content/SiteDraftWriter.php' => $renamedSave]);
    draftNegativeRefuse($root, $baselineTree, $saveTree, $autoload, $saveSource,
        'lacks retained member', 'The checker accepted a removed public draft writer method.');

    $renamedRead = draftReplaceOnce($snapshot, 'function read(', 'function readRenamed(');
    $readTree = draftNegativeVariant($root, $fixtureTree,
        [$snapshotPath => $renamedRead], $temporary.'/read-index');
    $readSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/read-core',
        ['src/Content/SiteDraftSnapshot.php' => $renamedRead]);
    draftNegativeRefuse($root, $baselineTree, $readTree, $autoload, $readSource,
        'lacks retained member', 'The checker accepted a removed public draft snapshot method.');

    $renamedFingerprint = draftReplaceOnce($fields, 'string $fingerprint,', 'string $reviewedFingerprint,');
    $fingerprintTree = draftNegativeVariant($root, $fixtureTree,
        [$fieldsPath => $renamedFingerprint], $temporary.'/fingerprint-index');
    $fingerprintSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/fingerprint-core',
        ['src/Content/SiteDraftFields.php' => $renamedFingerprint]);
    draftNegativeRefuse($root, $baselineTree, $fingerprintTree, $autoload, $fingerprintSource,
        'named arguments changed', 'The checker accepted a renamed validation argument.');

    $renamedRelations = draftReplaceOnce($snapshot, '?array $relationHandles = null,', '?array $selectedRelations = null,');
    $relationsTree = draftNegativeVariant($root, $fixtureTree,
        [$snapshotPath => $renamedRelations], $temporary.'/relations-index');
    $relationsSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/relations-core',
        ['src/Content/SiteDraftSnapshot.php' => $renamedRelations]);
    draftNegativeRefuse($root, $baselineTree, $relationsTree, $autoload, $relationsSource,
        'named arguments changed', 'The checker accepted a renamed snapshot argument.');

    $brokenRequired = draftReplaceOnce($fields, '$rules = $contract->rules($entry, partial: $entry !== null);',
        '$rules = $contract->rules($entry, partial: true);');
    $requiredTree = draftNegativeVariant($root, $fixtureTree,
        [$fieldsPath => $brokenRequired], $temporary.'/required-index');
    $requiredSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/required-core',
        ['src/Content/SiteDraftFields.php' => $brokenRequired]);
    draftNegativeRefuse($root, $baselineTree, $requiredTree, $autoload, $requiredSource,
        'The required summary was accepted empty', 'The consumer missed a disabled required-field rule.');

    $brokenSelection = draftReplaceOnce($snapshot,
        'if ($relationHandles !== null) {', 'if (false && $relationHandles !== null) {');
    $selectionTree = draftNegativeVariant($root, $fixtureTree,
        [$snapshotPath => $brokenSelection], $temporary.'/selection-index');
    $selectionSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/selection-core',
        ['src/Content/SiteDraftSnapshot.php' => $brokenSelection]);
    draftNegativeRefuse($root, $baselineTree, $selectionTree, $autoload, $selectionSource,
        'selected snapshot changed', 'The consumer missed ignored relation selection.');

    $brokenActor = draftReplaceOnce($access,
        "throw new DomainException('Draft access requires the active staff actor.');",
        'return $actor;');
    $actorTree = draftNegativeVariant($root, $fixtureTree,
        [$accessPath => $brokenActor], $temporary.'/actor-index');
    $actorSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/actor-core',
        ['src/Content/SiteDraftAccess.php' => $brokenActor]);
    draftNegativeRefuse($root, $baselineTree, $actorTree, $autoload, $actorSource,
        'Expected refusal: Draft access requires the active staff actor.', 'The consumer missed disabled active-actor enforcement.');

    $brokenCollision = draftReplaceOnce($applier,
        "if (\$existing !== null) {\n            \$outcome['skipped'][] = \"role {\$declaration->handle} (already defined here; left as it is — its grants were not added)\";",
        "if (\$existing !== null) {\n            \$existing->update(['name' => \$declaration->name]);\n            \$outcome['skipped'][] = \"role {\$declaration->handle} (already defined here; left as it is — its grants were not added)\";");
    $collisionTree = draftNegativeVariant($root, $fixtureTree,
        [$applierPath => $brokenCollision], $temporary.'/collision-index');
    $collisionSource = draftNegativeCorePackage($files, $coreSource, $temporary.'/collision-core',
        ['src/Blueprints/BlueprintApplier.php' => $brokenCollision]);
    draftNegativeRefuse($root, $baselineTree, $collisionTree, $autoload, $collisionSource,
        'authored skip collision changed', 'The consumer missed a role overwritten under Skip.');

    echo json_encode([
        'result' => 'negative-controls-passed',
        'baseline_tree' => $baselineTree,
        'fixture_only_tree' => $fixtureTree,
        'fixture_only_blob' => $fixtureReport['fixture_blob'],
        'fixture_observation' => $fixtureReport['fixture_observation'],
        'masked_fixture_refused' => true,
        'validator_swap_refused' => true,
        'fake_draft_writer_refused' => true,
        'gate_override_refused' => true,
        'early_gate_override_refused' => true,
        'model_listener_refused' => true,
        'model_scope_hook_refused' => true,
        'validator_hook_refused' => true,
        'container_hook_refused' => true,
        'role_swap_refused' => true,
        'preseed_refused' => true,
        'changed_consumer_refused' => true,
        'unselected_core_import_refused' => true,
        'runtime_mismatch_refused' => true,
        'removed_public_methods_refused' => true,
        'renamed_arguments_refused' => true,
        'broken_required_rule_refused' => true,
        'broken_relation_selection_refused' => true,
        'broken_active_actor_refused' => true,
        'broken_skip_collision_refused' => true,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Site drafts negative control failed: '.$error::class.': '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (isset($files)) {
        $files->deleteDirectory($temporary);
    }
}

exit($exitCode);

function draftReplaceOnce(string $bytes, string $needle, string $replacement): string
{
    if (substr_count($bytes, $needle) !== 1) {
        throw new RuntimeException('A negative-control source changed shape before the control was built.');
    }

    return str_replace($needle, $replacement, $bytes);
}

function draftNegativeGit(string $root, array $arguments, ?string $index = null, ?string $input = null, bool $trimOutput = true): string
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
function draftNegativeVariant(string $root, string $baseTree, array $replacements, string $index): string
{
    draftNegativeGit($root, ['read-tree', $baseTree], $index);
    foreach ($replacements as $path => $bytes) {
        $blob = draftNegativeGit($root, ['hash-object', '-w', '--stdin'], input: $bytes);
        draftNegativeGit($root, ['update-index', '--add', '--cacheinfo', '100644,'.$blob.','.$path], $index);
    }

    return draftNegativeGit($root, ['write-tree'], $index);
}

/** @param array<string, string> $replacements */
function draftNegativeCorePackage(Filesystem $files, string $coreSource, string $destination, array $replacements): string
{
    if (! $files->copyDirectory(dirname($coreSource), $destination)) {
        throw new RuntimeException('Could not copy the exact Core package for a negative control.');
    }
    foreach ($replacements as $relative => $bytes) {
        $files->put($destination.'/'.$relative, $bytes);
    }

    return $destination.'/src';
}

function draftNegativeCheck(string $root, string $baselineTree, string $candidateTree, string $autoload, string $coreSource): Process
{
    $process = new Process([PHP_BINARY, $root.'/bin/rehearse-site-drafts-exemplar.php',
        $baselineTree, $candidateTree, $autoload, $coreSource], timeout: 60);
    $process->run();

    return $process;
}

function draftNegativeRefuse(string $root, string $baselineTree, string $candidateTree, string $autoload,
    string $coreSource, string $reason, string $message): void
{
    $check = draftNegativeCheck($root, $baselineTree, $candidateTree, $autoload, $coreSource);
    if ($check->isSuccessful() || ! str_contains($check->getErrorOutput(), $reason)) {
        throw new RuntimeException($message.' '.trim($check->getErrorOutput()));
    }
}
