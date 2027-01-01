<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Core\Blueprints\OnCollision;
use Kitsune\Core\Tenancy\Attributes\OrgScoped;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Attributes\SiteScoped;
use Kitsune\Core\Tenancy\Attributes\Unscoped;
use Symfony\Component\Process\Process;

function extensionSourceSurvey(): array
{
    static $report = null;
    if ($report === null) {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/inventory-extension-surface.php']);
        $process->mustRun();
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    return $report;
}

it('surveys declared symbols, command signatures, configuration and host imports', function (): void {
    $report = extensionSourceSurvey();

    $fieldContract = $report['symbols']['Kitsune\Core\Http\Api\EntryFieldContract'];
    $rules = $report['symbols']['Kitsune\Core\Validation\Rule'];
    $scopedUnique = array_column($rules['members'], null, 'name')['scopedUnique'];
    expect($fieldContract['classification'])->toBe('internal')
        ->and($fieldContract['members'][0]['classification'])->toBe('internal')
        ->and($report['symbols']['Kitsune\\Core\\Http\\Controllers\\CredentialMutationRequest']['classification'])->toBe('internal')
        ->and($rules['classification'])->toBe('unclassified')
        ->and($scopedUnique['visibility'])->toBe('public')
        ->and($scopedUnique['static'])->toBeTrue()
        ->and($scopedUnique['defaulted_parameters'])->toBe(['ignoreId', 'using', 'normalise'])
        ->and($scopedUnique['parameters'])->toContain('model', 'column')
        ->and($scopedUnique['return_type'])->toBe('\Kitsune\Core\Validation\ScopedUnique')
        ->and($scopedUnique['parameter_types']['using'])->toBe('?\Closure')
        ->and($report['configuration'])->toContain('kitsune.readers.guard')
        ->and(array_column($report['commands'], 'owner'))->toContain('Kitsune\Core\Console\SiteThemeCommand');

    $manifest = array_column($report['symbols']['Kitsune\Core\Modules\ModuleManifest']['members'], null, 'name');
    $credential = array_column($report['symbols']['Kitsune\Core\Credentials\CredentialUnavailable']['members'], null, 'name');
    $withdrawal = array_column($report['symbols']['Kitsune\Core\Media\MediaWithdrawalRefused']['members'], null, 'name');
    expect($manifest)->toHaveKeys(['package', 'provider', 'scoping', 'psr4'])
        ->not->toHaveKey('__construct')
        ->and($manifest['package'])->toMatchArray(['kind' => 'property', 'visibility' => 'public'])
        ->and($credential['reason'])->toMatchArray(['kind' => 'property', 'classification' => 'internal'])
        ->and($withdrawal['entryId'])->toMatchArray(['kind' => 'property', 'visibility' => 'public'])
        ->and($withdrawal['__construct']['parameters'])->toContain('operation', 'entryId')
        ->and($withdrawal)->not->toHaveKey('operation');

    $exportPage = $report['symbols']['Kitsune\\Commerce\\Exports\\ExportPage'];
    $exportMembers = array_column($exportPage['members'], null, 'name');
    $personMethods = array_column($report['symbols']['Kitsune\\Person\\PersonServiceProvider']['members'], null, 'name');
    expect($exportPage['classification'])->toBe('internal')
        ->and($exportMembers['MAX_BYTES']['classification'])->toBe('internal')
        ->and($personMethods['registerModule']['classification'])->toBe('unclassified');

    $imports = array_values(array_filter($report['core_imports'], fn (array $row): bool => $row['path'] === 'skeleton/app/Models/Reader.php'));
    expect(array_column($imports, 'symbol'))->toContain(
        'Kitsune\Core\Readers\Contracts\ReaderAccount',
        'Kitsune\Core\Readers\Contracts\AnchorsReaderErasure',
    );

    $databaseImports = array_filter($report['core_imports'], fn (array $row): bool => str_starts_with($row['path'], 'skeleton/database/'));
    $importsBySymbol = array_column($databaseImports, null, 'symbol');
    expect($importsBySymbol['Kitsune\Core\Http\Api\SiteTokenSchema'] ?? null)->toMatchArray([
        'path' => 'skeleton/database/api-migrations/0001_01_01_000021_create_site_api_tokens.php',
        'classification' => 'internal',
    ])->and($importsBySymbol['Kitsune\Core\Media\MediaLibrary'] ?? null)->toMatchArray([
        'path' => 'skeleton/database/seeders/DatabaseSeeder.php',
        'classification' => 'internal',
    ]);
});

it('requires review when a first-party file changes its direct imports of internal Core types', function (): void {
    $imports = [];
    $report = extensionSourceSurvey();
    foreach ($report['core_imports'] as $import) {
        // A namespace alias would otherwise hide any internal types accessed through it.
        expect(isset($report['symbols'][$import['symbol']]))->toBeTrue($import['symbol'].' in '.$import['path']);
        if ($import['classification'] === 'internal') {
            $imports[] = $import['symbol'].' '.$import['path'];
        }
    }
    sort($imports, SORT_STRING);

    // Compare consumers, including repeated imports. Moving a use statement within a file is harmless.
    expect($imports)->toBe(file(__DIR__.'/Fixtures/first-party-internal-imports.txt', FILE_IGNORE_NEW_LINES));
});

it('includes grouped Core imports and namespace aliases outside package source', function (string $directory): void {
    $report = surveyExtensionFixture(<<<'PHP'
        <?php
        use Kitsune\Core as Core;
        use Kitsune\Core\Modules\{AdminSurface as Admin, ModuleDiscovery};
        use Kitsune\Core\Readers;
        return env('EXAMPLE_SETTING');
        PHP, $directory);

    expect(array_column($report['core_imports'], 'symbol'))->toEqualCanonicalizing([
        'Kitsune\Core', 'Kitsune\Core\Modules\AdminSurface', 'Kitsune\Core\Modules\ModuleDiscovery', 'Kitsune\Core\Readers',
    ])->and(array_unique(array_column($report['core_imports'], 'path')))->toBe(['packages/sample/'.$directory.'/Surface.php'])
        ->and(array_column($report['configuration_calls'], 'key'))->toBe(['EXAMPLE_SETTING']);
})->with(['config', 'database', 'routes']);

it('surveys host configuration and environment calls separately from package defaults', function (): void {
    $report = extensionSourceSurvey();
    $calls = $report['configuration_calls'];
    $locations = array_map(static fn (array $call): array => [$call['function'], $call['key'], $call['path']], $calls);

    expect($report['configuration'])->not->toContain('kitsune.imports.offline_wordpress')
        ->and($locations)->toContain(
            ['config', 'kitsune.imports.offline_wordpress', 'packages/core/src/Imports/OfflineWordPressSource.php'],
            ['env', 'KITSUNE_PASSWORD_MIN_CHARACTERS', 'packages/core/config/kitsune.php'],
            ['getenv', 'KITSUNE_RELEASE_REQUIRE_MODULES', 'packages/core/src/Modules/ModuleKernel.php'],
        )
        ->and(array_column($calls, 'path'))->toContain('skeleton/app/Providers/AppServiceProvider.php');
});

it('records configuration call locations without evaluating key expressions or copying defaults', function (): void {
    $report = surveyExtensionFixture(<<<'PHP'
        <?php
        namespace Acme;
        use function config as setting;
        use function Other\env as env;
        throw new \LogicException('Never load package source.');
        setting(default: 'private-default', key: 'example.limit');
        \env('EXAMPLE_LIMIT', 'private-default');
        getenv(local_only: true, name: 'EXAMPLE_MODE');
        config("example.{$option}");
        config(['example.write' => 'private-value']);
        config();
        config(...$args);
        config(default: 'private-default');
        config(...$args, key: 'example.after_unpack');
        env('NOT_GLOBAL');
        Other\config('NOT_GLOBAL');
        $object->config('NOT_GLOBAL');
        config(...);
        PHP);

    $calls = $report['configuration_calls'];
    expect(array_column($calls, 'function'))->toBe(['config', 'env', 'getenv', 'config', 'config', 'config', 'config', 'config', 'config'])
        ->and(array_column($calls, 'key'))->toBe(['example.limit', 'EXAMPLE_LIMIT', 'EXAMPLE_MODE', null, null, null, null, null, 'example.after_unpack'])
        ->and(array_column($calls, 'line'))->toBe(range(6, 14))
        ->and(array_unique(array_column($calls, 'path')))->toBe(['packages/sample/src/Surface.php'])
        ->and(json_encode($calls, JSON_THROW_ON_ERROR))->not->toContain('private-default', 'private-value', 'example.write');
});

it('pairs namespaced package defaults with environment calls without counting nested returns', function (): void {
    $report = surveyExtensionFixture(<<<'PHP'
        <?php
        namespace Example;
        function unrelated() { return ['other' => 123]; }
        return ['limits' => ['size' => env('EXAMPLE_SIZE', 10)]];
        PHP, 'config');

    expect($report['configuration'])->toBe(['Surface.limits', 'Surface.limits.size'])
        ->and($report['configuration_calls'])->toBe([[
            'path' => 'packages/sample/config/Surface.php', 'line' => 4, 'function' => 'env', 'key' => 'EXAMPLE_SIZE',
        ]]);
});

/** @return array<string, mixed> */
function surveyExtensionFixture(string $fixture, string $directory = 'src'): array
{
    $sourceRoot = dirname(__DIR__, 3);
    $root = sys_get_temp_dir().'/kitsune-extension-surface-'.bin2hex(random_bytes(8));
    $package = $root.'/packages/sample/'.$directory;
    mkdir($package, 0777, true);
    mkdir($root.'/bin');
    mkdir($root.'/vendor');

    try {
        copy($sourceRoot.'/bin/inventory-extension-surface.php', $root.'/bin/inventory-extension-surface.php');
        file_put_contents($root.'/vendor/autoload.php', '<?php require '.var_export($sourceRoot.'/vendor/autoload.php', true).';');
        file_put_contents($package.'/Surface.php', $fixture);

        $process = new Process([PHP_BINARY, $root.'/bin/inventory-extension-surface.php']);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        unlink($package.'/Surface.php');
        unlink($root.'/vendor/autoload.php');
        unlink($root.'/bin/inventory-extension-surface.php');
        rmdir($package);
        rmdir($root.'/packages/sample');
        rmdir($root.'/packages');
        rmdir($root.'/vendor');
        rmdir($root.'/bin');
        rmdir($root);
    }
}

/** @return array<string, string> */
function proposedExtensionKinds(): array
{
    $root = dirname(__DIR__, 3);
    $candidate = json_decode(file_get_contents($root.'/tools/extension-compatibility/candidate-v1.2.json'), true, flags: JSON_THROW_ON_ERROR);

    return array_column($candidate['exports'], 'kind', 'name');
}

it('matches the extension proposal to individual declarations without publishing the rest of an owner', function (): void {
    $root = dirname(__DIR__, 3);
    $process = new Process([PHP_BINARY, $root.'/bin/inventory-extension-surface.php', '--proposal', $root.'/tools/extension-compatibility/candidate-v1.2.json']);
    $process->mustRun();
    $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $context = $report['symbols']['Kitsune\Core\Tenancy\Context'];
    $methods = array_column($context['members'], null, 'name');
    $theme = $report['symbols']['Kitsune\Core\Themes\ThemeView'];
    $view = array_column($theme['members'], null, 'name');
    $provider = array_column($report['symbols']['Kitsune\Core\Modules\ModuleServiceProvider']['members'], null, 'name');

    expect($report['proposal']['release'])->toBe('1.2.0')
        ->and($report['proposal']['behaviors']['blade.contract-one'])->toBe('blade-contract-one')
        ->and($context['proposal_probe'])->toBeNull()
        ->and($methods['setSite']['proposal_probe'])->toBe('model-scope')
        ->and(array_keys(array_filter(array_column($context['members'], 'proposal_probe', 'name'))))
        ->toEqualCanonicalizing(['setSite', 'setOrg', 'forget'])
        ->and($theme['proposal_probe'])->toBe('blade-contract-one')
        ->and($view['siteName']['proposal_probe'])->toBe('blade-contract-one')
        ->and($view['__construct']['proposal_probe'])->toBeNull()
        ->and($view['__construct']['classification'])->toBe('internal')
        ->and($provider['registerModule']['proposal_probe'])->toBe('module-lifecycle')
        ->and($provider['register']['proposal_probe'])->toBeNull()
        ->and(extensionSourceSurvey())->not->toHaveKey('proposal');
});

it('reports every unmatched proposal without emitting a partial survey', function (): void {
    $root = dirname(__DIR__, 3);
    $rejected = [
        'Kitsune\Core\Modules\AdminSurface' => 'class',
        'Kitsune\Core\Themes\ThemeView::__construct' => 'method',
        'Kitsune\Core\Modules\ModuleServiceProvider::registerModule' => 'method',
        'Kitsune\Core\Tenancy\Context::setSite' => 'protected_method',
        'Kitsune\Core\Filament\RichText\BlockDirection::$name' => 'property',
        'Kitsune\Core\Console\AuditPatternsCommand::$signature' => 'property',
        'Kitsune\Core\Themes\ThemeView' => 'interface',
        'Kitsune\Core\Absent' => 'class',
    ];
    $exports = [];
    foreach ($rejected as $name => $kind) {
        $exports[] = [
            'kind' => $kind, 'name' => $name, 'status' => 'stable',
            'probe' => 'sample', 'probe_sha256' => str_repeat('a', 64),
        ];
    }

    $path = tempnam(sys_get_temp_dir(), 'kitsune-proposal-');
    try {
        file_put_contents($path, json_encode(['release' => '1.2.0', 'exports' => $exports], JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, $root.'/bin/inventory-extension-surface.php', '--proposal', $path]);
        $process->run();
        expect($process->getExitCode())->toBe(1)
            ->and($process->getOutput())->toBe('')
            ->and($process->getErrorOutput())->toContain('Unmatched proposal', ...array_map(
                fn (string $name, string $kind): string => $kind.' '.$name,
                array_keys($rejected),
                array_values($rejected),
            ));
    } finally {
        unlink($path);
    }
});

it('keeps switch notifications separate from the proposed module provider contract', function (): void {
    $symbols = extensionSourceSurvey()['symbols'];
    $exports = proposedExtensionKinds();

    expect($exports)->toHaveKey('Kitsune\Core\Modules\ModuleServiceProvider');
    foreach (['Kitsune\Core\Events\Modules\ModuleEnabled', 'Kitsune\Core\Events\Modules\ModuleDisabled'] as $event) {
        expect($symbols[$event]['classification'])->toBe('internal')
            ->and($exports)->not->toHaveKey($event);
    }
});

it('reviews inheritance and composition even when declared methods stay unchanged', function (): void {
    $symbols = extensionSourceSurvey()['symbols'];
    $declarations = [];
    foreach (proposedExtensionKinds() as $name => $kind) {
        if (! in_array($kind, ['class', 'interface', 'trait', 'enum'], true)) {
            continue;
        }

        $symbol = $symbols[$name];
        expect($symbol['kind'])->toBe($kind, $name);
        $declarations[$name] = $symbol['declaration'];
    }

    $plain = ['modifiers' => [], 'extends' => [], 'implements' => [], 'traits' => [], 'trait_adaptations' => [], 'backing_type' => null];
    $final = array_replace($plain, ['modifiers' => ['final']]);
    $value = array_replace($plain, ['modifiers' => ['final', 'readonly']]);
    ksort($declarations);
    expect($declarations)->toBe([
        'Kitsune\Core\Blueprints\BlueprintDefinition' => $plain,
        'Kitsune\Core\Blueprints\BlueprintRegistrar' => $value,
        'Kitsune\Core\Blueprints\Declarations\EntryTypeDeclaration' => $value,
        'Kitsune\Core\Blueprints\Declarations\FieldDeclaration' => $value,
        'Kitsune\Core\Blueprints\Declarations\RoleDeclaration' => $value,
        'Kitsune\Core\Blueprints\OnCollision' => array_replace($plain, ['backing_type' => 'string']),
        'Kitsune\Core\Content\SiteDraftFields' => $value,
        'Kitsune\Core\Content\SiteDraftSnapshot' => $value,
        'Kitsune\Core\Content\SiteDraftWriter' => $value,
        'Kitsune\Core\Modules\ModuleServiceProvider' => array_replace($plain, [
            'modifiers' => ['abstract'],
            'extends' => ['Illuminate\Support\ServiceProvider'],
        ]),
        'Kitsune\Core\Tenancy\Attributes\OrgScoped' => $final,
        'Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot' => $final,
        'Kitsune\Core\Tenancy\Attributes\SiteScoped' => $final,
        'Kitsune\Core\Tenancy\Attributes\Unscoped' => $final,
        'Kitsune\Core\Tenancy\Concerns\EnforcesScope' => array_replace($plain, [
            'traits' => ['Kitsune\Core\Tenancy\Concerns\ReadsWrittenKeys'],
        ]),
        'Kitsune\Core\Themes\ThemeView' => $value,
        'Kitsune\Core\Themes\ThemeViewSelection' => $plain,
        'Kitsune\Core\Validation\Rule' => $final,
    ]);
});

it('resolves direct parents, interfaces and traits without booting the package', function (): void {
    $report = surveyExtensionFixture(<<<'PHP'
<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Example;

use Other\{Base as ParentType, Reader, Writer as Output, Support};

interface Combined extends Reader, Output {}

trait Helpers { use Support; }

abstract readonly class Adapter extends ParentType implements Combined, \Countable
{
    use Helpers, Support;
    use Extra;
}

final class Concrete {}

enum Option implements Reader { use Helpers; }

enum Status: int { case Ready = 1; }
PHP);
    $symbols = $report['symbols'];
    $plain = ['modifiers' => [], 'extends' => [], 'implements' => [], 'traits' => [], 'trait_adaptations' => [], 'backing_type' => null];
    expect($symbols['Example\Combined']['declaration'])->toBe(array_replace($plain, [
        'extends' => ['Other\Reader', 'Other\Writer'],
    ]))->and($symbols['Example\Helpers']['declaration'])->toBe(array_replace($plain, [
        'traits' => ['Other\Support'],
    ]))->and($symbols['Example\Adapter']['declaration'])->toBe([
        'modifiers' => ['abstract', 'readonly'],
        'extends' => ['Other\Base'],
        'implements' => ['Example\Combined', 'Countable'],
        'traits' => ['Example\Helpers', 'Other\Support', 'Example\Extra'],
        'trait_adaptations' => [],
        'backing_type' => null,
    ])->and($symbols['Example\Concrete']['declaration'])->toBe(array_replace($plain, [
        'modifiers' => ['final'],
    ]))->and($symbols['Example\Option']['declaration'])->toBe(array_replace($plain, [
        'implements' => ['Other\Reader'],
        'traits' => ['Example\Helpers'],
    ]))->and($symbols['Example\Status']['declaration'])->toBe(array_replace($plain, [
        'backing_type' => 'int',
    ]));
});

it('records resolved trait precedence and aliases in source order separately from declared members', function (): void {
    $report = surveyExtensionFixture(<<<'PHP'
        <?php
        namespace Sample;
        use External\{Source as Primary, Other as Secondary};

        trait Adapter {
            use Primary, Secondary, LocalReader {
                Primary::read insteadof Secondary, LocalReader;
                Secondary::read as protected fallback;
                describe as private;
                Primary::write as final;
                reset as resetReader;
            }
        }
        PHP);

    $adapter = $report['symbols']['Sample\Adapter'];
    expect($adapter['members'])->toBeEmpty()
        ->and($adapter['declaration']['trait_adaptations'])->toBe([
            ['trait' => 'External\Source', 'method' => 'read', 'instead_of' => ['External\Other', 'Sample\LocalReader']],
            ['trait' => 'External\Other', 'method' => 'read', 'alias' => 'fallback', 'modifier' => 'protected'],
            ['trait' => null, 'method' => 'describe', 'alias' => null, 'modifier' => 'private'],
            ['trait' => 'External\Source', 'method' => 'write', 'alias' => null, 'modifier' => 'final'],
            ['trait' => null, 'method' => 'reset', 'alias' => 'resetReader', 'modifier' => null],
        ]);
});

it('requires review when a package changes which trait supplies the scoped builder', function (): void {
    $choices = [];
    foreach (extensionSourceSurvey()['symbols'] as $owner => $symbol) {
        foreach ($symbol['declaration']['trait_adaptations'] as $rule) {
            if (strcasecmp($rule['method'], 'newEloquentBuilder') === 0
                || strcasecmp($rule['alias'] ?? '', 'newEloquentBuilder') === 0) {
                $choices[$owner][] = $rule;
            }
        }
    }

    $expected = [];
    foreach ([
        'Kitsune\Commerce\Persistence\ReadsOrderRows' => [
            'AccessAdjustmentEffect', 'AccessAdjustmentWork', 'AccessEffect', 'AccessReview', 'AccessReviewWork',
            'AccessWork', 'CheckoutAttempt', 'FinancialObservation', 'FinancialRefund', 'FinancialWork',
            'Order', 'OrderAccessToken', 'OrderAllocation', 'OrderClaim', 'OrderLine', 'OrderPrivacyWork',
            'PaymentReceipt', 'PrivacyDelivery', 'PrivacyHold', 'PrivacyTransition', 'RefundAttempt', 'RefundObligation',
        ],
        'Kitsune\Commerce\Privacy\ReadsRetentionRows' => ['RetentionPolicy', 'RetentionPolicyActivation'],
    ] as $trait => $models) {
        foreach ($models as $model) {
            $expected['Kitsune\\Commerce\\Models\\'.$model][] = [
                'trait' => $trait,
                'method' => 'newEloquentBuilder',
                'instead_of' => ['Kitsune\Core\Tenancy\Concerns\EnforcesScope'],
            ];
        }
    }
    expect($choices)->toBe($expected);

    // A model can also override the selected trait method with a declaration of its own.
    foreach ($expected as $model => [$rule]) {
        $actual = new ReflectionMethod($model, 'newEloquentBuilder');
        $source = new ReflectionMethod($rule['trait'], 'newEloquentBuilder');
        expect([$actual->getFileName(), $actual->getStartLine()])
            ->toBe([$source->getFileName(), $source->getStartLine()], $model);
    }
});

it('reviews the members a candidate interface or trait puts on consumers', function (): void {
    $symbols = extensionSourceSurvey()['symbols'];
    $exports = proposedExtensionKinds();

    // Even a scalar-only interface addition changes every implementation.
    // Using a trait also exposes methods that have no standalone author contract.
    $members = [];
    foreach ($exports as $owner => $kind) {
        if (! in_array($kind, ['interface', 'trait'], true)) {
            continue;
        }

        expect($symbols[$owner]['kind'])->toBe($kind);
        foreach ($symbols[$owner]['members'] as $member) {
            $name = $owner.'::'.($member['kind'] === 'property' ? '$' : '').$member['name'];
            $members[$name] = [$member['kind'], $member['visibility'], $exports[$name] ?? null];
        }
    }

    ksort($members);
    expect($members)->toBe([
        'Kitsune\Core\Blueprints\BlueprintDefinition::entryTypes' => ['method', 'public', 'method'],
        'Kitsune\Core\Blueprints\BlueprintDefinition::handle' => ['method', 'public', 'method'],
        'Kitsune\Core\Blueprints\BlueprintDefinition::roles' => ['method', 'public', 'method'],
        'Kitsune\Core\Blueprints\BlueprintDefinition::version' => ['method', 'public', 'method'],
        'Kitsune\Core\Tenancy\Concerns\EnforcesScope::bootEnforcesScope' => ['method', 'public', null],
        'Kitsune\Core\Tenancy\Concerns\EnforcesScope::newEloquentBuilder' => ['method', 'public', null],
        'Kitsune\Core\Tenancy\Concerns\EnforcesScope::withoutScopeBecause' => ['method', 'public', null],
        'Kitsune\Core\Themes\ThemeViewSelection::forRender' => ['method', 'public', 'method'],
    ]);
});

it('reviews the types and mutability of proposed extension properties', function (): void {
    $properties = [
        'Kitsune\Core\Blueprints\Declarations\EntryTypeDeclaration::$fields' => 'array',
        'Kitsune\Core\Themes\ThemeView::$direction' => 'string',
        'Kitsune\Core\Themes\ThemeView::$entry' => '?array',
        'Kitsune\Core\Themes\ThemeView::$homePath' => 'string',
        'Kitsune\Core\Themes\ThemeView::$hostData' => 'array',
        'Kitsune\Core\Themes\ThemeView::$locale' => 'string',
        'Kitsune\Core\Themes\ThemeView::$siteName' => 'string',
    ];
    $selected = array_keys(proposedExtensionKinds(), 'property', true);
    sort($selected);
    expect($selected)->toBe(array_keys($properties));

    // A readonly class makes every property readonly, even when a promoted
    // parameter has no readonly keyword. Check the effective runtime flags.
    foreach ($properties as $name => $type) {
        [$owner, $member] = explode('::$', $name);
        $property = new ReflectionProperty($owner, $member);
        expect($property->getDeclaringClass()->getName())->toBe($owner)
            ->and($property->isPublic())->toBeTrue()
            ->and($property->isStatic())->toBeFalse()
            ->and($property->isReadOnly())->toBeTrue()
            ->and((string) $property->getType())->toBe($type);
    }
});

it('reviews proposed blueprint cases and the values stored for them', function (): void {
    $exports = proposedExtensionKinds();
    expect(array_keys($exports, 'enum', true))->toBe([OnCollision::class]);

    $cases = [];
    foreach (OnCollision::cases() as $case) {
        $cases[OnCollision::class.'::'.$case->name] = $case->value;
    }
    ksort($cases);
    $selected = array_keys($exports, 'enum_case', true);
    sort($selected);
    expect($cases)->toBe([
        OnCollision::class.'::Fail' => 'fail',
        OnCollision::class.'::Skip' => 'skip',
    ])->and($selected)->toBe(array_keys($cases));
});

it('reviews where the proposed scope attributes can be applied', function (): void {
    $targets = [];
    foreach (array_keys(proposedExtensionKinds(), 'class', true) as $name) {
        $attributes = (new ReflectionClass($name))->getAttributes(Attribute::class);
        if ($attributes === []) {
            continue;
        }

        expect($attributes)->toHaveCount(1);
        $targets[$name] = $attributes[0]->newInstance()->flags;
    }

    ksort($targets);
    expect($targets)->toBe([
        OrgScoped::class => Attribute::TARGET_CLASS,
        OrgScopedThroughPivot::class => Attribute::TARGET_CLASS,
        SiteScoped::class => Attribute::TARGET_CLASS,
        Unscoped::class => Attribute::TARGET_CLASS,
    ]);
});

it('requires review when a proposed extension method changes how it can be called', function (): void {
    $exports = proposedExtensionKinds();
    $calls = [];
    foreach (extensionSourceSurvey()['symbols'] as $owner => $symbol) {
        $composed = in_array($exports[$owner] ?? null, ['interface', 'trait'], true);
        foreach ($symbol['members'] as $member) {
            $name = $owner.'::'.$member['name'];
            $kind = $exports[$name] ?? null;
            if ($member['kind'] !== 'method') {
                continue;
            }
            // Even an unlisted abstract hook would require every module to implement it.
            $required = $member['abstract'] && ($exports[$owner] ?? null) === 'class';
            if (! $composed && ! $required && ! in_array($kind, ['method', 'protected_method'], true)) {
                continue;
            }

            if ($kind !== null) {
                expect($member['classification'])->not->toBe('internal', $name);
                expect($member['visibility'])->toBe($kind === 'protected_method' ? 'protected' : 'public', $name);
            }

            $arguments = [];
            foreach ($member['parameters'] as $parameter) {
                $type = $member['parameter_types'][$parameter];
                $arguments[] = ($type === null ? '' : $type.' ')
                    .(in_array($parameter, $member['reference_parameters'], true) ? '&' : '')
                    .($parameter === $member['variadic_parameter'] ? '...' : '')
                    .'$'.$parameter
                    .(in_array($parameter, $member['defaulted_parameters'], true) ? ' = ...' : '');
            }
            $calls[$name] = ($member['abstract'] ? 'abstract ' : '').($member['final'] ? 'final ' : '')
                .$member['visibility'].($member['static'] ? ' static' : '')
                .' function '.($member['returns_by_reference'] ? '&' : '').'('.implode(', ', $arguments).')'
                .($member['return_type'] === null ? '' : ': '.$member['return_type']);
        }
    }

    // This is a review list for the proposal. A default marker records presence only.
    ksort($calls);
    expect($calls)->toBe([
        'Kitsune\Core\Blueprints\BlueprintDefinition::entryTypes' => 'abstract public function (): array',
        'Kitsune\Core\Blueprints\BlueprintDefinition::handle' => 'abstract public function (): string',
        'Kitsune\Core\Blueprints\BlueprintDefinition::roles' => 'abstract public function (): array',
        'Kitsune\Core\Blueprints\BlueprintDefinition::version' => 'abstract public function (): string',
        'Kitsune\Core\Blueprints\BlueprintRegistrar::register' => 'public function (\Kitsune\Core\Blueprints\BlueprintDefinition $definition): void',
        'Kitsune\Core\Blueprints\Declarations\EntryTypeDeclaration::__construct' => 'public function (string $handle, string $name, string $pluralName, array $fields = ..., ?string $icon = ..., ?string $description = ..., int $ordering = ..., \Kitsune\Core\Blueprints\OnCollision $onCollision = ..., bool $isMedia = ..., ?array $accepts = ...)',
        'Kitsune\Core\Blueprints\Declarations\FieldDeclaration::__construct' => 'public function (string $handle, string $type, string $label, string $piiClass, int $cardinality = ..., array $settings = ..., bool $isIndexed = ..., bool $isRequired = ..., ?string $helpText = ..., int $ordering = ..., ?string $group = ...)',
        'Kitsune\Core\Blueprints\Declarations\RoleDeclaration::__construct' => 'public function (string $handle, string $name, array $grants, \Kitsune\Core\Blueprints\OnCollision $onCollision = ...)',
        'Kitsune\Core\Content\SiteDraftFields::describe' => 'public function (int $siteId, string $typeHandle, \Illuminate\Contracts\Auth\Authenticatable $actor, array $expected = ...): array',
        'Kitsune\Core\Content\SiteDraftFields::validate' => 'public function (int $siteId, string $typeHandle, \Illuminate\Contracts\Auth\Authenticatable $actor, string $fingerprint, array $values, ?int $entryId = ...): array',
        'Kitsune\Core\Content\SiteDraftSnapshot::read' => 'public function (int $siteId, string $typeHandle, \Illuminate\Contracts\Auth\Authenticatable $actor, int $entryId, ?array $relationHandles = ...): array',
        'Kitsune\Core\Content\SiteDraftWriter::save' => 'public function (int $siteId, string $typeHandle, \Illuminate\Contracts\Auth\Authenticatable $actor, string $fingerprint, array $input, ?int $entryId = ..., ?int $expectedRevision = ...): array',
        'Kitsune\Core\Modules\ModuleServiceProvider::bootModule' => 'protected function (): void',
        'Kitsune\Core\Modules\ModuleServiceProvider::install' => 'public function (): void',
        'Kitsune\Core\Modules\ModuleServiceProvider::migrationPath' => 'public function (): ?string',
        'Kitsune\Core\Modules\ModuleServiceProvider::registerModule' => 'protected function (): void',
        'Kitsune\Core\Modules\ModuleServiceProvider::uninstall' => 'public function (): void',
        'Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot::__construct' => 'public function (string $table, string $foreignKey, string $orgKey = ...)',
        'Kitsune\Core\Tenancy\Concerns\EnforcesScope::bootEnforcesScope' => 'public static function (): void',
        'Kitsune\Core\Tenancy\Concerns\EnforcesScope::newEloquentBuilder' => 'public function ($query): \Kitsune\Core\Tenancy\ScopedBuilder',
        'Kitsune\Core\Tenancy\Concerns\EnforcesScope::withoutScopeBecause' => 'public static function (string $reason, callable $callback): mixed',
        'Kitsune\Core\Tenancy\Context::forget' => 'public function (): self',
        'Kitsune\Core\Tenancy\Context::setOrg' => 'public function (?\Kitsune\Core\Models\Org $org): self',
        'Kitsune\Core\Tenancy\Context::setSite' => 'public function (?\Kitsune\Core\Models\Site $site): self',
        'Kitsune\Core\Themes\ThemeView::field' => 'public function (string $handle): ?array',
        'Kitsune\Core\Themes\ThemeView::menu' => 'public function (string $handle): array',
        'Kitsune\Core\Themes\ThemeView::related' => 'public function (string $handle): array',
        'Kitsune\Core\Themes\ThemeView::richText' => 'public function (string $handle): ?\Illuminate\Support\HtmlString',
        'Kitsune\Core\Themes\ThemeViewSelection::forRender' => 'abstract public function (int $orgId, int $siteId, ?string $entryType): array',
        'Kitsune\Core\Validation\Rule::scopedExists' => 'public static function (string $model, ?string $column = ..., ?\Closure $using = ...): \Kitsune\Core\Validation\ScopedExists',
        'Kitsune\Core\Validation\Rule::scopedUnique' => 'public static function (string $model, string $column, mixed $ignoreId = ..., ?\Closure $using = ..., ?\Closure $normalise = ...): \Kitsune\Core\Validation\ScopedUnique',
    ]);
});

it('checks the defaults a caller gets when omitting proposed arguments', function (): void {
    // Only reflect the trusted first-party methods listed here. The standalone
    // source survey never executes a default expression or prints its value.
    $expected = [
        'Kitsune\Core\Blueprints\Declarations\EntryTypeDeclaration::__construct' => [
            'fields' => [], 'icon' => null, 'description' => null, 'ordering' => 0,
            'onCollision' => OnCollision::Fail, 'isMedia' => false, 'accepts' => null,
        ],
        'Kitsune\Core\Blueprints\Declarations\FieldDeclaration::__construct' => [
            'cardinality' => 1, 'settings' => [], 'isIndexed' => false, 'isRequired' => false,
            'helpText' => null, 'ordering' => 0, 'group' => null,
        ],
        'Kitsune\Core\Blueprints\Declarations\RoleDeclaration::__construct' => ['onCollision' => OnCollision::Fail],
        'Kitsune\Core\Content\SiteDraftFields::describe' => ['expected' => []],
        'Kitsune\Core\Content\SiteDraftFields::validate' => ['entryId' => null],
        'Kitsune\Core\Content\SiteDraftSnapshot::read' => ['relationHandles' => null],
        'Kitsune\Core\Content\SiteDraftWriter::save' => ['entryId' => null, 'expectedRevision' => null],
        'Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot::__construct' => ['orgKey' => 'org_id'],
        'Kitsune\Core\Validation\Rule::scopedExists' => ['column' => null, 'using' => null],
        'Kitsune\Core\Validation\Rule::scopedUnique' => ['ignoreId' => null, 'using' => null, 'normalise' => null],
    ];

    foreach ($expected as $name => $defaults) {
        [$owner, $method] = explode('::', $name);
        $actual = [];
        foreach ((new ReflectionMethod($owner, $method))->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                $actual[$parameter->getName()] = $parameter->getDefaultValue();
            }
        }
        expect($actual)->toBe($defaults, $name);
    }
});

it('accounts for Kitsune types outside the proposed extension signatures', function (): void {
    $symbols = extensionSourceSurvey()['symbols'];
    $exports = proposedExtensionKinds();

    // A method may be selected without exporting its owner. Interfaces and traits
    // also put their declarations on the consuming class without a method export.
    $outside = [];
    $remaining = array_filter($exports, static fn (string $kind): bool => in_array($kind, ['method', 'protected_method', 'property'], true));
    foreach ($symbols as $owner => $symbol) {
        $composed = in_array($exports[$owner] ?? null, ['interface', 'trait'], true);
        foreach ($symbol['members'] as $member) {
            $name = $owner.'::'.($member['kind'] === 'property' ? '$' : '').$member['name'];
            if (! $composed && ! isset($remaining[$name])) {
                continue;
            }
            unset($remaining[$name]);

            $types = $member['parameter_types'] ?? [];
            $types[':result'] = $member['return_type'] ?? $member['type'] ?? null;
            foreach ($types as $position => $type) {
                foreach (preg_split('/[?()|&]/', (string) $type, flags: PREG_SPLIT_NO_EMPTY) as $part) {
                    $dependency = ltrim($part, '\\');
                    if (str_starts_with($dependency, 'Kitsune\\') && ! isset($exports[$dependency])) {
                        $outside[] = [$name, $position, $dependency];
                    }
                }
            }
        }
    }

    expect($remaining)->toBeEmpty();
    sort($outside);
    expect($outside)->toBe([
        ['Kitsune\Core\Tenancy\Concerns\EnforcesScope::newEloquentBuilder', ':result', 'Kitsune\Core\Tenancy\ScopedBuilder'],
        ['Kitsune\Core\Tenancy\Context::setOrg', 'org', 'Kitsune\Core\Models\Org'],
        ['Kitsune\Core\Tenancy\Context::setSite', 'site', 'Kitsune\Core\Models\Site'],
        ['Kitsune\Core\Validation\Rule::scopedExists', ':result', 'Kitsune\Core\Validation\ScopedExists'],
        ['Kitsune\Core\Validation\Rule::scopedUnique', ':result', 'Kitsune\Core\Validation\ScopedUnique'],
    ]);
});

it('distinguishes an inline internal tag from a prose mention', function (): void {
    $report = surveyExtensionFixture(<<<'PHP'
<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Example;

/** A host-private helper. @internal */
class InlineTag
{
    public function run(): void {}
}

/**
 * A host-private boundary. @internal
 */
class MultilineTag
{
    public function run(): void {}
}

/** This prose mentions @internal before saying more. */
class ProseMention
{
    public function run(): void {}

    /** Not @internal */
    public function short(): void {}
}

/** Not @internal */
class ShortMention
{
    public function run(): void {}
}
PHP);

    expect($report['symbols']['Example\\InlineTag']['classification'])->toBe('internal')
        ->and($report['symbols']['Example\\InlineTag']['members'][0]['classification'])->toBe('internal')
        ->and($report['symbols']['Example\\MultilineTag']['classification'])->toBe('internal')
        ->and($report['symbols']['Example\\MultilineTag']['members'][0]['classification'])->toBe('internal')
        ->and($report['symbols']['Example\\ProseMention']['classification'])->toBe('unclassified')
        ->and($report['symbols']['Example\\ProseMention']['members'][0]['classification'])->toBe('unclassified')
        ->and($report['symbols']['Example\\ProseMention']['members'][1]['classification'])->toBe('unclassified')
        ->and($report['symbols']['Example\\ShortMention']['classification'])->toBe('unclassified');
});

it('resolves signature dependencies without loading the surveyed classes', function (): void {
    $report = surveyExtensionFixture(<<<'PHP'
<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Example;

use Other\{Reader as Input, Writer};

abstract class Projection
{
    public const string FORMAT = 'plain';

    protected Input|Writer $source;

    private function __construct(public ?Input $reader, private Writer $writer) {}

    abstract public function select((Input&Writer)|null $from, $fallback): self;

    abstract protected function both(): Input&Writer;

    public function legacy() {}
}
PHP);

    $members = array_column($report['symbols']['Example\Projection']['members'], null, 'name');
    expect($members)->not->toHaveKey('__construct')->not->toHaveKey('writer')
        ->and($members['FORMAT']['type'])->toBe('string')
        ->and($members['source']['type'])->toBe('\Other\Reader|\Other\Writer')
        ->and($members['reader']['type'])->toBe('?\Other\Reader')
        ->and($members['select']['parameters'])->toBe(['from', 'fallback'])
        ->and($members['select']['parameter_types'])->toBe(['from' => '(\Other\Reader&\Other\Writer)|null', 'fallback' => null])
        ->and($members['select']['return_type'])->toBe('self')
        ->and($members['both']['return_type'])->toBe('\Other\Reader&\Other\Writer')
        ->and($members['legacy'])->toMatchArray(['parameter_types' => [], 'return_type' => null]);
});

it('distinguishes calling conventions without exposing default expressions', function (): void {
    $report = surveyExtensionFixture(<<<'PHP'
<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

namespace Example;

abstract class Registry
{
    abstract protected static function &lookup(?string $key, &$value = null, string $mode = 'fixture-default', &...$rest): mixed;

    final public function plain(?string $key) {}
}
PHP);

    $members = array_column($report['symbols']['Example\Registry']['members'], null, 'name');
    expect($members['lookup'])->toMatchArray([
        'abstract' => true,
        'final' => false,
        'static' => true,
        'returns_by_reference' => true,
        'defaulted_parameters' => ['value', 'mode'],
        'reference_parameters' => ['value', 'rest'],
        'variadic_parameter' => 'rest',
    ])->and($members['plain'])->toMatchArray([
        'abstract' => false,
        'final' => true,
        'static' => false,
        'returns_by_reference' => false,
        'defaulted_parameters' => [],
        'reference_parameters' => [],
        'variadic_parameter' => null,
    ])->and(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain('fixture-default');
});
