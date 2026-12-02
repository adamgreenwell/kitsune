<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Symfony\Component\Process\Process;

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php bin/rehearse-extension-compatibility.php CANDIDATE_AUTOLOAD\n");
    exit(2);
}

$inventory = null;
$exitCode = 0;
try {
    $root = dirname(__DIR__);
    require $root.'/vendor/autoload.php';

    $candidate = realpath($argv[1]);
    if ($candidate === false || ! is_file($candidate)) {
        throw new InvalidArgumentException('Expected the trusted candidate vendor/autoload.php file.');
    }
    $probes = $root.'/tools/extension-compatibility/probes';
    $exports = rehearsalExports($probes);
    $document = json_encode(['release' => '1.2.0', 'exports' => $exports], JSON_THROW_ON_ERROR);
    $inventory = tempnam(sys_get_temp_dir(), 'kitsune-extension-rehearsal-');
    if ($inventory === false || file_put_contents($inventory, $document) !== strlen($document)) {
        throw new RuntimeException('Could not create the disposable rehearsal inventory.');
    }

    // Use the first-release check against its own probes, without a published baseline.
    $check = new Process([
        PHP_BINARY, $root.'/bin/check-extension-compatibility.php',
        $inventory, $inventory, $candidate, $probes, $probes,
    ], timeout: 240);
    $check->run();
    if (! $check->isSuccessful() || $check->getErrorOutput() !== '') {
        $message = trim($check->getErrorOutput());
        throw new RuntimeException($message !== '' ? $message : 'Compatibility checker exited with status '.$check->getExitCode().'.');
    }

    $result = json_decode($check->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $expectedProbes = count(array_unique(array_column($exports, 'probe')));
    if (($result['exports'] ?? null) !== count($exports) || ($result['probes'] ?? null) !== $expectedProbes) {
        throw new RuntimeException('The compatibility checker did not verify the full rehearsal.');
    }

    echo json_encode([
        'mode' => 'pre-freeze', 'exports' => count($exports), 'probes' => $expectedProbes,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Extension rehearsal refused. '.$error->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    if (is_string($inventory)) {
        unlink($inventory);
    }
}

exit($exitCode);

/** @return list<array{name:string, kind:string, status:string, probe:string, probe_sha256:string}> */
function rehearsalExports(string $directory): array
{
    $groups = [
        'blade-unversioned' => ['behavior' => ['blade.unversioned']],
        'blade-contract-one' => ['behavior' => ['blade.contract-one']],
        'site-drafts' => ['behavior' => ['content.scoped-drafts']],
        'site-address-batch' => ['behavior' => ['site.address-batch']],
        'module-lifecycle' => [
            'behavior' => ['module.lifecycle'],
            'class' => ['Kitsune\Core\Modules\ModuleServiceProvider'],
            'protected_method' => [
                'Kitsune\Core\Modules\ModuleServiceProvider::registerModule',
                'Kitsune\Core\Modules\ModuleServiceProvider::bootModule',
            ],
            'method' => [
                'Kitsune\Core\Modules\ModuleServiceProvider::migrationPath',
                'Kitsune\Core\Modules\ModuleServiceProvider::install',
                'Kitsune\Core\Modules\ModuleServiceProvider::uninstall',
            ],
        ],
        'model-scope' => [
            'behavior' => ['models.scope-validation'],
            'class' => [
                'Kitsune\Core\Tenancy\Attributes\OrgScoped',
                'Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot',
                'Kitsune\Core\Tenancy\Attributes\SiteScoped',
                'Kitsune\Core\Tenancy\Attributes\Unscoped',
                'Kitsune\Core\Validation\Rule',
            ],
            'trait' => ['Kitsune\Core\Tenancy\Concerns\EnforcesScope'],
            'method' => [
                'Kitsune\Core\Validation\Rule::scopedUnique',
                'Kitsune\Core\Validation\Rule::scopedExists',
                'Kitsune\Core\Tenancy\Context::setOrg',
                'Kitsune\Core\Tenancy\Context::setSite',
                'Kitsune\Core\Tenancy\Context::forget',
            ],
        ],
    ];

    $exports = [];
    foreach ($groups as $probe => $kinds) {
        $file = $directory.'/'.$probe.'.php';
        $digest = is_file($file) ? hash_file('sha256', $file) : false;
        if ($digest === false) {
            throw new RuntimeException('Missing rehearsal probe '.$probe.'.');
        }

        foreach ($kinds as $kind => $names) {
            foreach ($names as $name) {
                $exports[] = [
                    'name' => $name, 'kind' => $kind, 'status' => 'stable', 'probe' => $probe, 'probe_sha256' => $digest,
                ];
            }
        }
    }

    return $exports;
}
