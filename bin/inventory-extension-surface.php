<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Release\ExtensionContract;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $root = dirname(__DIR__);
    $proposal = null;
    $arguments = $argv ?? [];
    if (count($arguments) !== 1) {
        if (count($arguments) !== 3 || $arguments[1] !== '--proposal') {
            throw new InvalidArgumentException('Usage: php bin/inventory-extension-surface.php [--proposal INVENTORY_JSON]');
        }
        require __DIR__.'/release/ExtensionContract.php';
        $proposal = ExtensionContract::read($arguments[2]);
    }

    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $resolve = new NodeTraverser(new NameResolver);
    $paths = extensionPhpPaths(glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: []);

    $symbols = [];
    $staticProperties = [];
    $commands = [];
    $calls = [];
    foreach ($paths as $path) {
        $relative = substr($path, strlen($root) + 1);
        $tree = $resolve->traverse($parser->parse(extensionSource($path)) ?? []);
        array_push($calls, ...extensionConfigurationCalls($finder, $tree, $relative));
        foreach ($finder->findInstanceOf($tree, Node\Stmt\ClassLike::class) as $class) {
            if ($class->namespacedName === null) {
                continue;
            }

            $name = $class->namespacedName->toString();
            $members = [];
            $internal = extensionInternal($class);
            foreach ($class->stmts as $statement) {
                if ($statement instanceof Node\Stmt\ClassMethod) {
                    array_push($members, ...extensionMethodMembers($statement, $internal));
                } elseif ($statement instanceof Node\Stmt\Property) {
                    foreach ($statement->props as $property) {
                        if ($property->name->toString() === 'signature' && $property->default instanceof Node\Scalar\String_) {
                            $commands[] = ['owner' => $name, 'path' => $relative, 'signature' => $property->default->value];
                        }
                        if (! $statement->isPrivate()) {
                            $members[] = extensionMember('property', $property->name->toString(), $statement, $statement->isProtected(), $internal);
                            if ($statement->isStatic()) {
                                $staticProperties[$name][$property->name->toString()] = true;
                            }
                        }
                    }
                } elseif ($statement instanceof Node\Stmt\ClassConst && ! $statement->isPrivate()) {
                    foreach ($statement->consts as $constant) {
                        $members[] = extensionMember('constant', $constant->name->toString(), $statement, $statement->isProtected(), $internal);
                    }
                } elseif ($statement instanceof Node\Stmt\EnumCase) {
                    $members[] = extensionMember('enum_case', $statement->name->toString(), $statement, false, $internal);
                }
            }

            $symbols[$name] = [
                'path' => $relative,
                'line' => $class->getStartLine(),
                'kind' => match (true) {
                    $class instanceof Node\Stmt\Interface_ => 'interface',
                    $class instanceof Node\Stmt\Trait_ => 'trait',
                    $class instanceof Node\Stmt\Enum_ => 'enum',
                    default => 'class',
                },
                'classification' => $internal ? 'internal' : 'unclassified',
                'declaration' => extensionDeclaration($class),
                'members' => $members,
            ];
        }
    }

    $configuration = [];
    $packageConfigs = glob($root.'/packages/*/config/*.php') ?: [];
    foreach ($packageConfigs as $path) {
        $tree = $resolve->traverse($parser->parse(extensionSource($path)) ?? []);
        array_push($calls, ...extensionConfigurationCalls($finder, $tree, substr($path, strlen($root) + 1)));
        foreach ($tree as $node) {
            foreach ($node instanceof Node\Stmt\Namespace_ ? $node->stmts : [$node] as $statement) {
                if ($statement instanceof Node\Stmt\Return_ && $statement->expr instanceof Node\Expr\Array_) {
                    extensionConfigKeys($statement->expr, pathinfo($path, PATHINFO_FILENAME), $configuration);
                }
            }
        }
    }

    $additionalPaths = extensionPhpPaths([
        $root.'/skeleton/config',
        ...(glob($root.'/packages/*/database', GLOB_ONLYDIR) ?: []),
        ...(glob($root.'/packages/*/routes', GLOB_ONLYDIR) ?: []),
    ]);
    foreach ($additionalPaths as $path) {
        $tree = $resolve->traverse($parser->parse(extensionSource($path)) ?? []);
        array_push($calls, ...extensionConfigurationCalls($finder, $tree, substr($path, strlen($root) + 1)));
    }

    $imports = [];
    $hostPaths = extensionPhpPaths([
        $root.'/skeleton/app',
        $root.'/skeleton/bootstrap',
        $root.'/skeleton/database',
        $root.'/skeleton/public',
        $root.'/skeleton/routes',
    ]);
    foreach ([...$paths, ...$hostPaths, ...$packageConfigs, ...$additionalPaths] as $path) {
        $relative = substr($path, strlen($root) + 1);
        if (str_starts_with($relative, 'packages/core/')) {
            continue;
        }

        $source = $parser->parse(extensionSource($path)) ?? [];
        if (in_array($path, $hostPaths, true)) {
            array_push($calls, ...extensionConfigurationCalls($finder, $resolve->traverse($source), $relative));
        }
        $declarations = [
            ...$finder->findInstanceOf($source, Node\Stmt\Use_::class),
            ...$finder->findInstanceOf($source, Node\Stmt\GroupUse::class),
        ];
        foreach ($declarations as $statement) {
            $prefix = $statement instanceof Node\Stmt\GroupUse ? $statement->prefix->toString().'\\' : '';
            foreach ($statement->uses as $use) {
                $symbol = $prefix.$use->name->toString();
                if ($symbol === 'Kitsune\\Core' || str_starts_with($symbol, 'Kitsune\\Core\\')) {
                    $imports[] = [
                        'symbol' => $symbol, 'path' => $relative, 'line' => $use->getStartLine(),
                        'classification' => $symbols[$symbol]['classification'] ?? 'unclassified',
                    ];
                }
            }
        }
    }

    if ($proposal !== null) {
        $probes = [];
        $behaviors = [];
        foreach ($proposal->exports as $export) {
            if ($export['kind'] === 'behavior') {
                $behaviors[$export['name']] = $export['probe'];
            } else {
                $probes[$export['kind'].' '.$export['name']] = $export['probe'];
            }
        }

        foreach ($symbols as $owner => $symbol) {
            $key = $symbol['kind'].' '.$owner;
            $symbols[$owner]['proposal_probe'] = null;
            if ($symbol['classification'] !== 'internal') {
                $symbols[$owner]['proposal_probe'] = $probes[$key] ?? null;
                unset($probes[$key]);
            }

            // A proposed method does not imply selection of the enclosing type, or vice versa.
            foreach ($symbol['members'] as $index => $member) {
                $symbols[$owner]['members'][$index]['proposal_probe'] = null;
                if ($member['classification'] === 'internal') {
                    continue;
                }
                $kind = $member['kind'];
                if ($kind === 'method' && $member['visibility'] === 'protected') {
                    $kind = 'protected_method';
                }
                if ($kind === 'property' && ($member['visibility'] !== 'public' || isset($staticProperties[$owner][$member['name']]))) {
                    continue;
                }
                $key = $kind.' '.$owner.'::'.($kind === 'property' ? '$' : '').$member['name'];
                $symbols[$owner]['members'][$index]['proposal_probe'] = $probes[$key] ?? null;
                unset($probes[$key]);
            }
        }
        if ($probes !== []) {
            throw new InvalidArgumentException('Unmatched proposal: '.implode(', ', array_keys($probes)));
        }
    }

    ksort($symbols);
    sort($configuration);
    echo json_encode([
        'symbols' => $symbols, 'commands' => $commands, 'configuration' => $configuration,
        'configuration_calls' => $calls,
        'core_imports' => $imports,
        ...($proposal === null ? [] : ['proposal' => ['release' => $proposal->release, 'behaviors' => (object) $behaviors]]),
    ],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Extension inventory refused: '.$error->getMessage().PHP_EOL);
    exit(1);
}

/**
 * @param  array<Node>  $tree
 * @return list<array{path: string, line: int, function: string, key: ?string}>
 */
function extensionConfigurationCalls(NodeFinder $finder, array $tree, string $path): array
{
    $calls = [];
    foreach ($finder->findInstanceOf($tree, Node\Expr\FuncCall::class) as $call) {
        if (! $call->name instanceof Node\Name || $call->isFirstClassCallable()) {
            continue;
        }

        $function = $call->name->toLowerString();
        if (! in_array($function, ['config', 'env', 'getenv'], true)) {
            continue;
        }

        // A named default can precede the key. Never copy defaults or render expressions.
        $parameter = $function === 'getenv' ? 'name' : 'key';
        $key = null;
        foreach ($call->getArgs() as $index => $argument) {
            if ($argument->unpack) {
                continue;
            }
            $isKey = $argument->name === null ? $index === 0 : $argument->name->toString() === $parameter;
            if ($isKey && $argument->value instanceof Node\Scalar\String_) {
                $key = $argument->value->value;
                break;
            }
        }

        $calls[] = ['path' => $path, 'line' => $call->getStartLine(), 'function' => $function, 'key' => $key];
    }

    return $calls;
}

/**
 * @param  list<string>  $directories
 * @return list<string>
 */
function extensionPhpPaths(array $directories): array
{
    $paths = [];
    foreach ($directories as $directory) {
        if (! is_dir($directory)) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }
    }

    sort($paths);

    return $paths;
}

function extensionSource(string $path): string
{
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException('Could not read '.$path.'.');
    }

    return $source;
}

function extensionInternal(Node $node): bool
{
    return preg_match('~(?:^/\*\*|^\h*\*)\h*@internal(?=\s|\*/|$)|^(?:/\*\*|\h*\*)[^\r\n]*[.!?]\h+@internal\h*(?:\*/)?$~m', $node->getDocComment()?->getText() ?? '') === 1;
}

/**
 * @return array{modifiers:list<string>, extends:list<string>, implements:list<string>, traits:list<string>,
 *     trait_adaptations:list<array{trait:?string, method:string, instead_of?:list<string>, alias?:?string, modifier?:?string}>,
 *     backing_type:?string}
 */
function extensionDeclaration(Node\Stmt\ClassLike $symbol): array
{
    $modifiers = [];
    $parents = [];
    if ($symbol instanceof Node\Stmt\Class_) {
        if ($symbol->isAbstract()) {
            $modifiers[] = 'abstract';
        }
        if ($symbol->isFinal()) {
            $modifiers[] = 'final';
        }
        if ($symbol->isReadonly()) {
            $modifiers[] = 'readonly';
        }
        if ($symbol->extends !== null) {
            $parents[] = $symbol->extends;
        }
    } elseif ($symbol instanceof Node\Stmt\Interface_) {
        $parents = $symbol->extends;
    }

    $interfaces = $symbol instanceof Node\Stmt\Class_ || $symbol instanceof Node\Stmt\Enum_
        ? $symbol->implements
        : [];
    $name = static fn (Node\Name $type): string => $type->toString();
    $traits = [];
    $adaptations = [];
    foreach ($symbol->getTraitUses() as $use) {
        foreach ($use->traits as $trait) {
            $traits[] = $trait->toString();
        }
        foreach ($use->adaptations as $rule) {
            $source = ['trait' => $rule->trait?->toString(), 'method' => $rule->method->toString()];
            if ($rule instanceof Node\Stmt\TraitUseAdaptation\Precedence) {
                $adaptations[] = $source + ['instead_of' => array_map($name, $rule->insteadof)];
            } elseif ($rule instanceof Node\Stmt\TraitUseAdaptation\Alias) {
                $adaptations[] = $source + [
                    'alias' => $rule->newName?->toString(),
                    'modifier' => $rule->newModifier === null ? null : Modifiers::toString($rule->newModifier),
                ];
            }
        }
    }

    return [
        'modifiers' => $modifiers,
        'extends' => array_map($name, $parents),
        'implements' => array_map($name, $interfaces),
        'traits' => $traits,
        'trait_adaptations' => $adaptations,
        'backing_type' => $symbol instanceof Node\Stmt\Enum_ ? $symbol->scalarType?->toString() : null,
    ];
}

function extensionType(?Node $type): ?string
{
    return match (true) {
        $type === null => null,
        $type instanceof Node\Name => $type->toCodeString(),
        $type instanceof Node\Identifier => $type->toString(),
        $type instanceof Node\NullableType => '?'.extensionType($type->type),
        $type instanceof Node\IntersectionType => implode('&', array_map(extensionType(...), $type->types)),
        $type instanceof Node\UnionType => implode('|', array_map(
            static fn (Node $part): ?string => $part instanceof Node\IntersectionType
                ? '('.extensionType($part).')'
                : extensionType($part),
            $type->types,
        )),
        default => throw new RuntimeException('Unexpected signature type '.$type->getType().'.'),
    };
}

/** @return array{kind:string, name:string, line:int, visibility:string, classification:string, type?:?string} */
function extensionMember(string $kind, string $name, Node $node, bool $protected, bool $internal): array
{
    $member = ['kind' => $kind, 'name' => $name, 'line' => $node->getStartLine(),
        'visibility' => $protected ? 'protected' : 'public',
        'classification' => $internal || extensionInternal($node) ? 'internal' : 'unclassified'];
    if ($node instanceof Node\Stmt\Property || $node instanceof Node\Stmt\ClassConst || $node instanceof Node\Param) {
        $member['type'] = extensionType($node->type);
    }

    return $member;
}

/**
 * @return list<array{kind:string, name:string, line:int, visibility:string, classification:string,
 *     type?:?string, parameters?:list<string>, parameter_types?:array<string, ?string>, return_type?:?string,
 *     abstract?:bool, final?:bool, static?:bool, returns_by_reference?:bool, defaulted_parameters?:list<string>,
 *     reference_parameters?:list<string>, variadic_parameter?:?string}>
 */
function extensionMethodMembers(Node\Stmt\ClassMethod $method, bool $internal): array
{
    $parameterTypes = [];
    $defaulted = [];
    $references = [];
    $variadic = null;
    $members = [];
    foreach ($method->params as $param) {
        if ($param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
            $name = $param->var->name;
            $parameterTypes[$name] = extensionType($param->type);
            if ($param->default !== null) {
                $defaulted[] = $name;
            }
            if ($param->byRef) {
                $references[] = $name;
            }
            if ($param->variadic) {
                $variadic = $name;
            }
            if ($param->isPromoted() && ! $param->isPrivate()) {
                $members[] = extensionMember('property', $name, $param, $param->isProtected(), $internal);
            }
        }
    }

    if (! $method->isPrivate()) {
        array_unshift($members, extensionMember('method', $method->name->toString(), $method, $method->isProtected(), $internal)
            + [
                'parameters' => array_keys($parameterTypes),
                'parameter_types' => $parameterTypes,
                'return_type' => extensionType($method->returnType),
                'abstract' => $method->stmts === null, // Includes interface methods.
                'final' => $method->isFinal(),
                'static' => $method->isStatic(),
                'returns_by_reference' => $method->byRef,
                'defaulted_parameters' => $defaulted,
                'reference_parameters' => $references,
                'variadic_parameter' => $variadic,
            ]);
    }

    return $members;
}

/** @param list<string> $keys */
function extensionConfigKeys(Node\Expr\Array_ $array, string $prefix, array &$keys): void
{
    foreach ($array->items as $item) {
        if (! $item->key instanceof Node\Scalar\String_) {
            continue;
        }

        $key = $prefix.'.'.$item->key->value;
        $keys[] = $key;
        if ($item->value instanceof Node\Expr\Array_) {
            extensionConfigKeys($item->value, $key, $keys);
        }
    }
}
