<?php

declare(strict_types=1);

namespace TypePHP\Internal\Checker;

use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Ast\ScopeCleaner;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\TypeFormatter;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\GenericTypeAlias;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Generics\TemplateSubstitutor;
use TypePHP\Internal\Resolver\HierarchyResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Validator\GenericValidator;
use TypePHP\Internal\Validator\TypeValidatorRegistry;
use WeakMap;

/**
 * Evaluates generator `yield` (TKey/TValue), `$gen->send()` (TSend), and `return` (TReturn)
 * type validations at runtime.
 *
 * Performance & Mechanical Sympathy Architecture:
 * `checkYield()` executes on every yielded element in a generator loop. To keep per-yield
 * overhead near-native:
 *
 * - Local `private const` opcodes and primitive bitmasks (`OP_*`, `BIT_*`) are intentionally
 *   kept class-local and matched inline inside `checkYield()` so PHP compiles an O(1)
 *   `ZEND_MATCH` jump table and bypasses `TypeValidatorRegistry` dispatch for common types.
 * - Compiled yield/send/return tuples are cached directly on the active `ScopeCleaner::$resolvedYieldTypes`
 *   handle (zero-lookup on subsequent yields in the same generator), backed by static,
 *   template-signature, and `WeakMap` per-instance caches (`$noContractCache`,
 *   `$generatorPlanCache`, `$staticYieldTypeCache`, `$genericYieldTypeCache`, `$instanceYieldCache`).
 *
 * Contributor note: Do not replace local `private const` opcodes with cross-class constants or
 * extract the inline `match` dispatch into a helper without benchmarking tight generator loops.
 *
 * @internal
 */
final class GeneratorChecker
{
    private const OP_NONE = 0;

    private const OP_INT = 1;

    private const OP_STRING = 2;

    private const OP_BOOL = 3;

    private const OP_FLOAT = 4;

    private const OP_POSITIVE_INT = 5;

    private const OP_NON_EMPTY_STRING = 6;

    private const OP_ARRAY_KEY = 7;

    private const OP_ARRAY = 8;

    private const OP_OBJECT = 9;

    private const OP_CLASS = 10;

    private const OP_MASK = 11;

    private const OP_FALLBACK = 12;

    private const OP_GENERIC_1 = 13;

    private const OP_GENERIC_2 = 14;

    private const OP_NON_NEGATIVE_INT = 15;

    private const BIT_INT = 1;

    private const BIT_STRING = 2;

    private const BIT_BOOL = 4;

    private const BIT_FLOAT = 8;

    private const BIT_OBJECT = 16;

    private const BIT_NULL = 32;

    private const BIT_ARRAY = 64;

    /**
     * O(1) Fast-path cache for generators determined to have no return contracts.
     *
     * @var array<string, true>
     */
    private static array $noContractCache = [];

    /**
     * Per-function static plan cache avoiding repeated DocblockParser/ConditionalChecker calls.
     *
     * @var array<string, array{
     *     returnType: TypeNode,
     *     allTemplates: array<string, TemplateTagValueNode>,
     *     aliases: array<string, TypeNode|GenericTypeAlias>,
     *     hasGenerics: bool,
     *     hasMethodTemplates: bool,
     *     hasAliases: bool,
     *     hasConditionals: bool,
     *     isDynamic: bool
     * }>
     */
    private static array $generatorPlanCache = [];

    /**
     * Cache for resolved yield & send types of non-generic generators:
     * [$effectiveFunction] => compiled tuple.
     *
     * @var array<string, array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode, 3: ?TypeNode, 4: int, 5: string|int|array<int, string>|null, 6: int, 7: string|int|array<int, string>|null}>
     */
    public static array $staticYieldTypeCache = [];

    /**
     * 2D Cache for resolved yield & send types of generic generators:
     * [$effectiveFunction][$templateSignature] => compiled tuple.
     *
     * @var array<string, array<string, array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode, 3: ?TypeNode, 4: int, 5: string|int|array<int, string>|null, 6: int, 7: string|int|array<int, string>|null}>>
     */
    private static array $genericYieldTypeCache = [];

    /**
     * Per-instance yield contract cache keyed by object identity and raw instance bindings.
     *
     * @var WeakMap<object, array<string, array{
     *     rawBindings: ?array<string, TypeNode>,
     *     types: array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode, 3: ?TypeNode, 4: int, 5: string|int|array<int, string>|null, 6: int, 7: string|int|array<int, string>|null}
     * }>>|null
     */
    private static ?WeakMap $instanceYieldCache = null;

    /**
     * Fast packed per-instance yield contract cache for direct fast-path in RuntimeTypeChecker::checkYield():
     * [$obj][$rawFunction] => array{0: int, 1: string|int|array<int, string>|null, 2: int, 3: string|int|array<int, string>|null}
     * Invalidated by TemplateManager whenever $instanceTemplateBindings[$obj] is modified.
     *
     * @var WeakMap<object, array<string, array{0: int, 1: string|int|array<int, string>|null, 2: int, 3: string|int|array<int, string>|null}>>|null
     */
    public static ?WeakMap $fastObjectYieldCache = null;

    /**
     * Memoized constructor-to-expected-generic argument mapping for trusted `yield new FinalClass(...)` proofs:
     * ["$ctorFqcn->$expectedClass"] => ?array{paramCount: int, argMap: list<array{0: int, 1: ?TypeNode}>}.
     *
     * @var array<string, ?array{paramCount: int, argMap: list<array{0: int, 1: ?TypeNode}>}>
     */
    private static array $trustedCtorYieldMapCache = [];

    public static function reset(): void
    {
        self::$noContractCache = [];
        self::$generatorPlanCache = [];
        self::$staticYieldTypeCache = [];
        self::$genericYieldTypeCache = [];
        self::$instanceYieldCache = null;
        self::$fastObjectYieldCache = null;
        self::$trustedCtorYieldMapCache = [];
    }

    /**
     * Validates a value sent into a generator via $gen->send() against TSend.
     */
    public static function checkSend(
        string $function,
        mixed $sendValue,
        TypeValidatorRegistry $registry,
        object|string|null $thisOrClass = null,
        ?ScopeCleaner $scopeCleaner = null,
        string $effectiveFunction = ''
    ): mixed {
        if ($sendValue === null) {
            return null;
        }

        $targetFunction = $effectiveFunction !== '' ? $effectiveFunction : $function;
        $types = ($scopeCleaner !== null && $scopeCleaner->resolvedYieldTypes !== null)
            ? $scopeCleaner->resolvedYieldTypes
            : self::resolveYieldAndSendTypes($targetFunction, $thisOrClass, $registry, $scopeCleaner, $function);
        if ($types === null) {
            return $sendValue;
        }

        $sendTypeNode = $types[2];
        if ($sendTypeNode === null) {
            return $sendValue;
        }

        $err = $registry->validate($sendValue, $sendTypeNode, "$targetFunction(): Generator sent value (TSend)");

        return $err ?? $sendValue;
    }

    /**
     * Validates yielded keys and values from a generator function against TKey and TValue with zero-allocation caching.
     */
    public static function checkYield(
        string $function,
        mixed $key,
        mixed $value,
        TypeValidatorRegistry $registry,
        object|string|null $thisOrClass = null,
        ?ScopeCleaner $scopeCleaner = null,
        string $effectiveFunction = ''
    ): mixed {
        $targetFunction = $effectiveFunction !== '' ? $effectiveFunction : $function;
        $types = ($scopeCleaner !== null && $scopeCleaner->resolvedYieldTypes !== null)
            ? $scopeCleaner->resolvedYieldTypes
            : self::resolveYieldAndSendTypes($targetFunction, $thisOrClass, $registry, $scopeCleaner, $function);
        if ($types === null) {
            return $value;
        }

        if ($types[0] instanceof TemplateDeclarationTypeNode) {
            $err = GenericValidator::validateDependentSingleEntry(
                $key,
                $value,
                $types[0],
                $types[1],
                "$targetFunction(): Return iterator key",
                "$targetFunction(): Return iterator value",
                $registry
            );

            return $err ?? $value;
        }

        $keyOp = $types[4];
        if ($keyOp !== self::OP_NONE) {
            $keyExtra = $types[5];
            $keyOk = match ($keyOp) {
                self::OP_INT => \is_int($key),
                self::OP_STRING => \is_string($key),
                self::OP_ARRAY_KEY => \is_int($key) || \is_string($key),
                self::OP_NON_NEGATIVE_INT => \is_int($key) && $key >= 0,
                self::OP_POSITIVE_INT => \is_int($key) && $key > 0,
                self::OP_NON_EMPTY_STRING => \is_string($key) && $key !== '',
                self::OP_BOOL => \is_bool($key),
                self::OP_FLOAT => \is_float($key) || \is_int($key),
                self::OP_OBJECT => \is_object($key),
                self::OP_CLASS => \is_object($key) && \is_string($keyExtra) && ($key instanceof $keyExtra),
                self::OP_MASK => \is_int($keyExtra) && (
                    (\is_string($key) && ($keyExtra & self::BIT_STRING) !== 0)
                    || (\is_int($key) && ($keyExtra & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                    || (\is_object($key) && ($keyExtra & self::BIT_OBJECT) !== 0)
                    || (\is_bool($key) && ($keyExtra & self::BIT_BOOL) !== 0)
                    || (\is_float($key) && ($keyExtra & self::BIT_FLOAT) !== 0)
                    || ($key === null && ($keyExtra & self::BIT_NULL) !== 0)
                    || (\is_array($key) && ($keyExtra & self::BIT_ARRAY) !== 0)
                ),
                self::OP_GENERIC_1 => \is_object($key)
                    && \is_array($keyExtra)
                    && ($key instanceof $keyExtra[0])
                    && TemplateManager::$instanceTemplateBindings !== null
                    && ($b = TemplateManager::$instanceTemplateBindings[$key] ?? null) !== null
                    && ($b0 = $b[$keyExtra[1]] ?? null) instanceof IdentifierTypeNode
                    && $b0->name === $keyExtra[2]
                    && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$key])),
                self::OP_GENERIC_2 => \is_object($key)
                    && \is_array($keyExtra)
                    && ($key instanceof $keyExtra[0])
                    && TemplateManager::$instanceTemplateBindings !== null
                    && ($b = TemplateManager::$instanceTemplateBindings[$key] ?? null) !== null
                    && ($b0 = $b[$keyExtra[1]] ?? null) instanceof IdentifierTypeNode
                    && $b0->name === $keyExtra[2]
                    && ($b1 = $b[$keyExtra[3]] ?? null) instanceof IdentifierTypeNode
                    && $b1->name === $keyExtra[4]
                    && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$key])),
                default => false,
            };

            if (! $keyOk && $types[0] !== null) {
                $err = $registry->validate($key, $types[0], "$targetFunction(): Return iterator key");
                if ($err !== null) {
                    return $err;
                }
            }
        }

        $valOp = $types[6];
        if ($valOp !== self::OP_NONE) {
            $valExtra = $types[7];
            $valOk = match ($valOp) {
                self::OP_STRING => \is_string($value),
                self::OP_INT => \is_int($value),
                self::OP_BOOL => \is_bool($value),
                self::OP_FLOAT => \is_float($value) || \is_int($value),
                self::OP_NON_NEGATIVE_INT => \is_int($value) && $value >= 0,
                self::OP_POSITIVE_INT => \is_int($value) && $value > 0,
                self::OP_NON_EMPTY_STRING => \is_string($value) && $value !== '',
                self::OP_ARRAY_KEY => \is_int($value) || \is_string($value),
                self::OP_ARRAY => \is_array($value),
                self::OP_OBJECT => \is_object($value),
                self::OP_CLASS => \is_object($value) && \is_string($valExtra) && ($value instanceof $valExtra),
                self::OP_MASK => \is_int($valExtra) && (
                    (\is_string($value) && ($valExtra & self::BIT_STRING) !== 0)
                    || (\is_int($value) && ($valExtra & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                    || (\is_object($value) && ($valExtra & self::BIT_OBJECT) !== 0)
                    || (\is_bool($value) && ($valExtra & self::BIT_BOOL) !== 0)
                    || (\is_float($value) && ($valExtra & self::BIT_FLOAT) !== 0)
                    || ($value === null && ($valExtra & self::BIT_NULL) !== 0)
                    || (\is_array($value) && ($valExtra & self::BIT_ARRAY) !== 0)
                ),
                self::OP_GENERIC_1 => \is_object($value)
                    && \is_array($valExtra)
                    && ($value instanceof $valExtra[0])
                    && TemplateManager::$instanceTemplateBindings !== null
                    && ($b = TemplateManager::$instanceTemplateBindings[$value] ?? null) !== null
                    && ($b0 = $b[$valExtra[1]] ?? null) instanceof IdentifierTypeNode
                    && $b0->name === $valExtra[2]
                    && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$value])),
                self::OP_GENERIC_2 => \is_object($value)
                    && \is_array($valExtra)
                    && ($value instanceof $valExtra[0])
                    && TemplateManager::$instanceTemplateBindings !== null
                    && ($b = TemplateManager::$instanceTemplateBindings[$value] ?? null) !== null
                    && ($b0 = $b[$valExtra[1]] ?? null) instanceof IdentifierTypeNode
                    && $b0->name === $valExtra[2]
                    && ($b1 = $b[$valExtra[3]] ?? null) instanceof IdentifierTypeNode
                    && $b1->name === $valExtra[4]
                    && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$value])),
                default => false,
            };

            if (! $valOk && $types[1] !== null) {
                $err = $registry->validate($value, $types[1], "$targetFunction(): Return iterator value");
                if ($err !== null) {
                    return $err;
                }
            }
        }

        return $value;
    }

    /**
     * Validates a value returned from a generator via `return $value;` against TReturn.
     */
    public static function checkReturn(
        string $function,
        mixed $value,
        TypeValidatorRegistry $registry,
        object|string|null $thisOrClass = null,
        ?ScopeCleaner $scopeCleaner = null,
        string $effectiveFunction = ''
    ): mixed {
        $targetFunction = $effectiveFunction !== '' ? $effectiveFunction : $function;
        $types = ($scopeCleaner !== null && $scopeCleaner->resolvedYieldTypes !== null)
            ? $scopeCleaner->resolvedYieldTypes
            : self::resolveYieldAndSendTypes($targetFunction, $thisOrClass, $registry, $scopeCleaner, $function);
        if ($types === null) {
            return $value;
        }

        $returnTypeNode = $types[3];
        if ($returnTypeNode === null) {
            return $value;
        }

        if ($returnTypeNode instanceof IdentifierTypeNode && strtolower($returnTypeNode->name) === 'void') {
            if ($value !== null) {
                return ErrorFactory::createError("$targetFunction(): Generator return value must be of type void, " . TypeFormatter::formatGivenValue($value) . ' returned');
            }

            return null;
        }

        $err = $registry->validate($value, $returnTypeNode, "$targetFunction(): Generator return value (TReturn)");

        return $err ?? $value;
    }

    /**
     * Resolves and caches the generator's yielded key, value, sent, and return types in memory.
     *
     * @return array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode, 3: ?TypeNode, 4: int, 5: string|int|array<int, string>|null, 6: int, 7: string|int|array<int, string>|null}|null
     */
    private static function resolveYieldAndSendTypes(
        string $function,
        object|string|null $thisOrClass,
        ?TypeValidatorRegistry $registry = null,
        ?ScopeCleaner $scopeCleaner = null,
        string $rawFunction = ''
    ): ?array {
        if (isset(self::$noContractCache[$function])) {
            if ($scopeCleaner !== null) {
                $scopeCleaner->resolvedYieldTypes = [null, null, null, null, self::OP_NONE, null, self::OP_NONE, null];
            }

            return null;
        }

        if (isset(self::$staticYieldTypeCache[$function])) {
            $types = self::$staticYieldTypeCache[$function];
            if ($scopeCleaner !== null) {
                $scopeCleaner->resolvedYieldTypes = $types;
            }

            return $types;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;

        if (! isset(self::$generatorPlanCache[$function])) {
            $contract = DocblockParser::parse($function);
            $returnTypeNode = $contract['return'] ?? null;

            if ($returnTypeNode === null) {
                self::$noContractCache[$function] = true;
                if ($scopeCleaner !== null) {
                    $scopeCleaner->resolvedYieldTypes = [null, null, null, null, self::OP_NONE, null, self::OP_NONE, null];
                }

                return null;
            }

            $allTemplates = [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];
            $aliases = $contract['aliases'] ?? [];
            $hasGenerics = $allTemplates !== [];
            $hasMethodTemplates = ($contract['templates'] ?? []) !== [];
            $hasAliases = $aliases !== [];
            $hasConditionals = $contract['returnHasConditional'] ?? ConditionalChecker::containsConditional($returnTypeNode);
            $isDynamic = $contract['returnIsDynamic'] ?? (str_contains((string) $returnTypeNode, 'static') || str_contains((string) $returnTypeNode, '$this'));

            if (! $hasGenerics && ! $hasAliases && ! $hasConditionals && ! $isDynamic) {
                $resolvedNode = SpecialTypeResolver::resolve($returnTypeNode, $function, null);
                $types = self::$staticYieldTypeCache[$function] = self::compileYieldTypes($resolvedNode);
                if ($scopeCleaner !== null) {
                    $scopeCleaner->resolvedYieldTypes = $types;
                }

                return $types;
            }

            self::$generatorPlanCache[$function] = [
                'returnType' => $returnTypeNode,
                'allTemplates' => $allTemplates,
                'aliases' => $aliases,
                'hasGenerics' => $hasGenerics,
                'hasMethodTemplates' => $hasMethodTemplates,
                'hasAliases' => $hasAliases,
                'hasConditionals' => $hasConditionals,
                'isDynamic' => $isDynamic,
            ];
        }

        $plan = self::$generatorPlanCache[$function];
        $returnTypeNode = $plan['returnType'];
        $allTemplates = $plan['allTemplates'];
        $aliases = $plan['aliases'];

        $canUseInstanceCache = $thisObj !== null
            && $scopeCleaner === null
            && ! $plan['hasMethodTemplates']
            && ! $plan['hasAliases']
            && ! $plan['hasConditionals']
            && ! $plan['isDynamic'];

        if ($canUseInstanceCache) {
            self::$instanceYieldCache ??= new WeakMap();
            $cachedEntry = self::$instanceYieldCache[$thisObj][$function] ?? null;
            $rawBindings = TemplateManager::$instanceTemplateBindings !== null
                ? (TemplateManager::$instanceTemplateBindings[$thisObj] ?? null)
                : null;
            if ($cachedEntry !== null && $cachedEntry['rawBindings'] === $rawBindings) {
                $types = $cachedEntry['types'];
                if (
                    $rawFunction !== ''
                    && ! ($types[0] instanceof TemplateDeclarationTypeNode)
                    && HierarchyResolver::getTraitAliases($thisObj::class) === []
                ) {
                    self::$fastObjectYieldCache ??= new WeakMap();
                    $fastYield = self::$fastObjectYieldCache[$thisObj] ?? [];
                    $fastYield[$rawFunction] = [$types[4], $types[5], $types[6], $types[7]];
                    self::$fastObjectYieldCache[$thisObj] = $fastYield;
                }

                return $types;
            }
        }

        $boundTemplates = [];
        if ($scopeCleaner !== null && $scopeCleaner->boundTemplates !== []) {
            $boundTemplates = $scopeCleaner->boundTemplates;
        } elseif ($plan['hasGenerics']) {
            $boundTemplates = ($thisObj !== null && ! $plan['hasMethodTemplates'])
                ? TemplateManager::getInstanceBindingsFast($thisObj)
                : TemplateManager::getBoundTemplates($function, $thisOrClass, $allTemplates);
        }

        $sig = null;
        if (! $plan['hasAliases'] && ! $plan['hasConditionals'] && ! $plan['isDynamic'] && $scopeCleaner === null) {
            if ($boundTemplates === []) {
                $sig = '';
            } elseif (\count($boundTemplates) === 1) {
                $firstKey = (string) array_key_first($boundTemplates);
                $first = $boundTemplates[$firstKey];
                $sig = $firstKey . '=' . ($first instanceof IdentifierTypeNode ? $first->name : (string) $first);
            } elseif (\count($boundTemplates) <= 3) {
                $sig = '';
                foreach ($boundTemplates as $k => $v) {
                    $sig .= $k . '=' . ($v instanceof IdentifierTypeNode ? $v->name : (string) $v) . '|';
                }
            }

            if ($sig !== null && isset(self::$genericYieldTypeCache[$function][$sig])) {
                $types = self::$genericYieldTypeCache[$function][$sig];
                if ($canUseInstanceCache) {
                    $rawBindings = TemplateManager::$instanceTemplateBindings !== null
                        ? (TemplateManager::$instanceTemplateBindings[$thisObj] ?? null)
                        : null;
                    /** @var array<string, array{rawBindings: ?array<string, TypeNode>, types: array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode, 3: ?TypeNode, 4: int, 5: string|int|array<int, string>|null, 6: int, 7: string|int|array<int, string>|null}}> $mapEntry */
                    $mapEntry = self::$instanceYieldCache[$thisObj] ?? [];
                    $mapEntry[$function] = ['rawBindings' => $rawBindings, 'types' => $types];
                    self::$instanceYieldCache[$thisObj] = $mapEntry;

                    if (
                        $rawFunction !== ''
                        && ! ($types[0] instanceof TemplateDeclarationTypeNode)
                        && HierarchyResolver::getTraitAliases($thisObj::class) === []
                    ) {
                        self::$fastObjectYieldCache ??= new WeakMap();
                        $fastYield = self::$fastObjectYieldCache[$thisObj] ?? [];
                        $fastYield[$rawFunction] = [$types[4], $types[5], $types[6], $types[7]];
                        self::$fastObjectYieldCache[$thisObj] = $fastYield;
                    }
                }

                return $types;
            }
        }

        if ($returnTypeNode instanceof IdentifierTypeNode && isset($aliases[$returnTypeNode->name])) {
            $aliasEntry = $aliases[$returnTypeNode->name];
            $returnTypeNode = $aliasEntry instanceof GenericTypeAlias
                ? DocblockParser::substituteAliases($returnTypeNode, $aliases)
                : $aliasEntry;
        }

        if ($plan['hasConditionals'] && $registry !== null) {
            $returnTypeNode = ConditionalChecker::resolve($returnTypeNode, [], $boundTemplates, $registry, $function);
        }

        if ($boundTemplates !== [] || $allTemplates !== []) {
            $returnTypeNode = TemplateSubstitutor::substitute($returnTypeNode, $boundTemplates, $allTemplates);
            $returnTypeNode = SpecialTypeResolver::resolve($returnTypeNode, $function, $thisObj);
        } elseif ($plan['isDynamic']) {
            $returnTypeNode = SpecialTypeResolver::resolve($returnTypeNode, $function, $thisObj);
        }

        if (ConditionalChecker::containsConditional($returnTypeNode) && $registry !== null) {
            $returnTypeNode = ConditionalChecker::resolve($returnTypeNode, [], $boundTemplates, $registry, $function);
        }

        $types = self::compileYieldTypes($returnTypeNode);

        if ($sig !== null) {
            self::$genericYieldTypeCache[$function][$sig] = $types;
        }

        if ($canUseInstanceCache) {
            $rawBindings = TemplateManager::$instanceTemplateBindings !== null
                ? (TemplateManager::$instanceTemplateBindings[$thisObj] ?? null)
                : null;
            /** @var array<string, array{rawBindings: ?array<string, TypeNode>, types: array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode, 3: ?TypeNode, 4: int, 5: string|int|array<int, string>|null, 6: int, 7: string|int|array<int, string>|null}}> $mapEntry */
            $mapEntry = self::$instanceYieldCache[$thisObj] ?? [];
            $mapEntry[$function] = ['rawBindings' => $rawBindings, 'types' => $types];
            self::$instanceYieldCache[$thisObj] = $mapEntry;

            if (
                $rawFunction !== ''
                && ! ($types[0] instanceof TemplateDeclarationTypeNode)
                && HierarchyResolver::getTraitAliases($thisObj::class) === []
            ) {
                self::$fastObjectYieldCache ??= new WeakMap();
                $fastYield = self::$fastObjectYieldCache[$thisObj] ?? [];
                $fastYield[$rawFunction] = [$types[4], $types[5], $types[6], $types[7]];
                self::$fastObjectYieldCache[$thisObj] = $fastYield;
            }
        }

        if ($scopeCleaner !== null) {
            $scopeCleaner->resolvedYieldTypes = $types;
        }

        return $types;
    }

    /**
     * Extracts and precompiles yielded key, item, sent (TSend), and return (TReturn) contracts.
     *
     * @return array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode, 3: ?TypeNode, 4: int, 5: string|int|array<int, string>|null, 6: int, 7: string|int|array<int, string>|null}
     */
    private static function compileYieldTypes(TypeNode $returnTypeNode): array
    {
        $itemTypeNode = null;
        $keyTypeNode = null;
        $sendTypeNode = null;
        $generatorReturnTypeNode = null;

        if ($returnTypeNode instanceof GenericTypeNode) {
            $typesCount = \count($returnTypeNode->genericTypes);
            if ($typesCount === 1) {
                $itemTypeNode = $returnTypeNode->genericTypes[0];
            } elseif ($typesCount === 2) {
                $keyTypeNode = $returnTypeNode->genericTypes[0];
                $itemTypeNode = $returnTypeNode->genericTypes[1];
            } elseif ($typesCount === 3) {
                $keyTypeNode = $returnTypeNode->genericTypes[0];
                $itemTypeNode = $returnTypeNode->genericTypes[1];
                $sendTypeNode = $returnTypeNode->genericTypes[2];
            } elseif ($typesCount >= 4) {
                $keyTypeNode = $returnTypeNode->genericTypes[0];
                $itemTypeNode = $returnTypeNode->genericTypes[1];
                $sendTypeNode = $returnTypeNode->genericTypes[2];
                $generatorReturnTypeNode = $returnTypeNode->genericTypes[3];
            }
        } elseif ($returnTypeNode instanceof ArrayTypeNode) {
            $itemTypeNode = $returnTypeNode->type;
        }

        if ($keyTypeNode instanceof IdentifierTypeNode && strtolower($keyTypeNode->name) === 'mixed') {
            $keyTypeNode = null;
        }

        if ($itemTypeNode instanceof IdentifierTypeNode && strtolower($itemTypeNode->name) === 'mixed') {
            $itemTypeNode = null;
        }

        [$keyOp, $keyExtra] = self::compileCheckOp($keyTypeNode);
        [$valOp, $valExtra] = self::compileCheckOp($itemTypeNode);

        return [$keyTypeNode, $itemTypeNode, $sendTypeNode, $generatorReturnTypeNode, $keyOp, $keyExtra, $valOp, $valExtra];
    }

    /**
     * @return array{0: int, 1: string|int|array<int, string>|null}
     */
    private static function compileCheckOp(?TypeNode $typeNode): array
    {
        if ($typeNode === null) {
            return [self::OP_NONE, null];
        }

        if ($typeNode instanceof NullableTypeNode) {
            $inner = $typeNode->type;
            if ($inner instanceof IdentifierTypeNode) {
                $bit = match (strtolower($inner->name)) {
                    'int', 'integer' => self::BIT_INT,
                    'string' => self::BIT_STRING,
                    'bool', 'boolean' => self::BIT_BOOL,
                    'float', 'double' => self::BIT_FLOAT,
                    'object' => self::BIT_OBJECT,
                    'array' => self::BIT_ARRAY,
                    'array-key' => self::BIT_INT | self::BIT_STRING,
                    default => 0,
                };

                if ($bit !== 0) {
                    return [self::OP_MASK, $bit | self::BIT_NULL];
                }
            }

            return [self::OP_FALLBACK, null];
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            $name = $typeNode->name;
            $lower = strtolower($name);

            return match ($lower) {
                'mixed' => [self::OP_NONE, null],
                'int', 'integer' => [self::OP_INT, null],
                'string' => [self::OP_STRING, null],
                'bool', 'boolean' => [self::OP_BOOL, null],
                'float', 'double' => [self::OP_FLOAT, null],
                'non-negative-int', 'unsigned-int' => [self::OP_NON_NEGATIVE_INT, null],
                'positive-int' => [self::OP_POSITIVE_INT, null],
                'non-empty-string' => [self::OP_NON_EMPTY_STRING, null],
                'array-key' => [self::OP_ARRAY_KEY, null],
                'array' => [self::OP_ARRAY, null],
                'object' => [self::OP_OBJECT, null],
                default => ($typeNode->getAttribute('typephp_recursive_alias') === null && ! SpecialTypeResolver::isBuiltInTypeKeyword($name) && ClassNameValidator::isValid($name))
                    ? [self::OP_CLASS, $name]
                    : [self::OP_FALLBACK, null],
            };
        }

        if ($typeNode instanceof UnionTypeNode) {
            $mask = 0;
            foreach ($typeNode->types as $member) {
                if (! ($member instanceof IdentifierTypeNode)) {
                    return [self::OP_FALLBACK, null];
                }

                $bit = match (strtolower($member->name)) {
                    'int', 'integer' => self::BIT_INT,
                    'string' => self::BIT_STRING,
                    'bool', 'boolean' => self::BIT_BOOL,
                    'float', 'double' => self::BIT_FLOAT,
                    'object' => self::BIT_OBJECT,
                    'null' => self::BIT_NULL,
                    'array' => self::BIT_ARRAY,
                    'array-key' => self::BIT_INT | self::BIT_STRING,
                    default => 0,
                };

                if ($bit === 0) {
                    return [self::OP_FALLBACK, null];
                }

                $mask |= $bit;
            }

            return $mask !== 0 ? [self::OP_MASK, $mask] : [self::OP_FALLBACK, null];
        }

        if ($typeNode instanceof GenericTypeNode) {
            $spec = TemplateManager::getFastGenericSpec($typeNode);
            if ($spec !== null) {
                return [\count($spec) === 3 ? self::OP_GENERIC_1 : self::OP_GENERIC_2, $spec];
            }
        }

        return [self::OP_FALLBACK, null];
    }

    /**
     * Resolves a compact hoisted inline yield-check descriptor once upon generator entry.
     *
     * Encoding:
     * - 0: Unconditional pass (no yield contract or mixed/mixed)
     * - int > 0: ($valBits << 3) | $keyBits (keyBits: 0..5, valBits: 0..13)
     * - string: FQCN for instanceof check when keyBits <= 1
     * - list<int|string|TypeNode>:
     *     [0, $keyBits, $fqcn]
     *     [1, $keyBits, $gClass, $k0, $e0Node]
     *     [2, $keyBits, $gClass, $k0, $e0Node, $k1, $e1Node]
     * - null: complex contract, defer to RuntimeTypeChecker::checkYield()
     *
     * @param ?array{0: ?string, 1: ?string, 2: ?string, 3: ?string} $yieldTrustHint
     *
     * @return int|string|list<int|string|TypeNode|array<string, IdentifierTypeNode>|WeakMap<object, array<string, TypeNode>>|null>|null
     */
    public static function resolveFastYieldOp(
        string $function,
        object|string|null $thisOrClass,
        TypeValidatorRegistry $registry,
        ?ScopeCleaner $scopeCleaner = null,
        string $effectiveFunction = '',
        ?array $yieldTrustHint = null,
        bool $requireUnconstrainedSend = false
    ): int|string|array|null {
        if (\is_object($thisOrClass) && InlineChecker::classHasSelfOut($thisOrClass::class)) {
            return null;
        }

        $targetFunction = $effectiveFunction !== '' ? $effectiveFunction : $function;
        $types = ($scopeCleaner !== null && $scopeCleaner->resolvedYieldTypes !== null)
            ? $scopeCleaner->resolvedYieldTypes
            : self::resolveYieldAndSendTypes($targetFunction, $thisOrClass, $registry, $scopeCleaner, $function);

        if ($types === null) {
            return 0;
        }

        if ($types[0] instanceof TemplateDeclarationTypeNode) {
            return null;
        }

        $keyOp = $types[4];
        $keyExtra = $types[5];
        $valOp = $types[6];
        $valExtra = $types[7];

        if ($yieldTrustHint !== null && \is_object($thisOrClass) && ($keyOp !== self::OP_NONE || $valOp !== self::OP_NONE)) {
            self::applyYieldTrustHint($thisOrClass, $types[0], $types[1], $keyOp, $keyExtra, $valOp, $valExtra, $yieldTrustHint);
        }

        if (
            $requireUnconstrainedSend
            && $keyOp === self::OP_NONE
            && $valOp === self::OP_NONE
            && $types[2] !== null
            && ! ($types[2] instanceof IdentifierTypeNode && strtolower($types[2]->name) === 'mixed')
        ) {
            return null;
        }

        return self::packFastYieldOp($keyOp, $keyExtra, $valOp, $valExtra);
    }

    /**
     * Narrows hoisted generator yield key/value ops when all yields come directly from
     * validated non-public/readonly array properties or trusted iterable-backed constructor calls on `$this`.
     *
     * @param string|int|array<int, string>|null $keyExtra
     * @param string|int|array<int, string>|null $valExtra
     * @param array{0: ?string, 1: ?string, 2: ?string, 3: ?string} $yieldTrustHint
     */
    private static function applyYieldTrustHint(
        object $thisObj,
        ?TypeNode $yieldKeyType,
        ?TypeNode $yieldValType,
        int &$keyOp,
        string|int|array|null &$keyExtra,
        int &$valOp,
        string|int|array|null &$valExtra,
        array $yieldTrustHint
    ): void {
        [$keyProp, $keyPart, $valProp, $valPart] = $yieldTrustHint;

        /** @var array<string, ?array{0: ?TypeNode, 1: ?TypeNode}> $propCache */
        $propCache = [];

        if ($keyOp !== self::OP_NONE && $yieldKeyType !== null && $keyPart !== null) {
            $srcKeyType = null;
            if ($keyPart === 'non-neg-int') {
                $srcKeyType = TemplateManager::getSingletonIdentifierNode('non-negative-int');
            } elseif ($keyProp !== null) {
                if (! \array_key_exists($keyProp, $propCache)) {
                    $propCache[$keyProp] = MemberAssignChecker::resolveTrustedArrayPropertyTypes($thisObj, $keyProp);
                }
                $propTypes = $propCache[$keyProp];
                if ($propTypes !== null) {
                    $srcKeyType = $keyPart === 'key' ? $propTypes[0] : $propTypes[1];
                }
            }

            if (
                $srcKeyType !== null
                && (
                    $srcKeyType === $yieldKeyType
                    || ($srcKeyType instanceof IdentifierTypeNode && $yieldKeyType instanceof IdentifierTypeNode && $srcKeyType->name === $yieldKeyType->name)
                    || TemplateManager::checkVariance($srcKeyType, $yieldKeyType, GenericTypeNode::VARIANCE_COVARIANT)
                )
            ) {
                $keyOp = self::OP_NONE;
                $keyExtra = null;
            }
        }

        if ($valOp !== self::OP_NONE && $yieldValType !== null && $valProp !== null && $valPart !== null) {
            if (str_starts_with($valPart, 'new:')) {
                if (self::isTrustedCtorYieldSatisfied($thisObj, $valProp, substr($valPart, 4), $yieldValType)) {
                    $valOp = self::OP_NONE;
                    $valExtra = null;
                }

                return;
            }

            if (! \array_key_exists($valProp, $propCache)) {
                $propCache[$valProp] = MemberAssignChecker::resolveTrustedArrayPropertyTypes($thisObj, $valProp);
            }
            $propTypes = $propCache[$valProp];
            $srcValType = $propTypes !== null ? ($valPart === 'key' ? $propTypes[0] : $propTypes[1]) : null;

            if (
                $srcValType !== null
                && (
                    $srcValType === $yieldValType
                    || ($srcValType instanceof IdentifierTypeNode && $yieldValType instanceof IdentifierTypeNode && $srcValType->name === $yieldValType->name)
                    || TemplateManager::checkVariance($srcValType, $yieldValType, GenericTypeNode::VARIANCE_COVARIANT)
                )
            ) {
                $valOp = self::OP_NONE;
                $valExtra = null;
            }
        }
    }

    /**
     * Checks whether `yield new FinalClass($arg0, ...)` backed by `$this->$iterProp`
     * is guaranteed to satisfy `$yieldValType` (e.g. `MapEntry<K, V>` from `new SimpleMapEntry($k, $v)`).
     */
    private static function isTrustedCtorYieldSatisfied(
        object $thisObj,
        string $iterProp,
        string $ctorSpec,
        TypeNode $yieldValType
    ): bool {
        if (! ($yieldValType instanceof GenericTypeNode) || ! ($yieldValType->type instanceof IdentifierTypeNode)) {
            return false;
        }

        $sepPos = strrpos($ctorSpec, ':');
        if ($sepPos === false || $sepPos === 0) {
            return false;
        }

        $ctorFqcn = substr($ctorSpec, 0, $sepPos);
        $argListStr = substr($ctorSpec, $sepPos + 1);
        if ($argListStr === '') {
            return false;
        }

        $argParts = explode(',', $argListStr);
        $expectedClass = $yieldValType->type->name;

        $mapping = self::resolveTrustedCtorYieldMapping($ctorFqcn, $expectedClass);
        if ($mapping === null || \count($argParts) !== $mapping['paramCount']) {
            return false;
        }

        $expectedArgs = $yieldValType->genericTypes;
        if (\count($expectedArgs) !== \count($mapping['argMap'])) {
            return false;
        }

        $propTypes = \TypePHP\Internal\Wrapper\IterableWrapper::resolveTrustedIterablePropTypes($thisObj, $iterProp);
        if ($propTypes === null) {
            return false;
        }

        foreach ($mapping['argMap'] as $j => [$paramIdx, $bound]) {
            if (! isset($expectedArgs[$j], $argParts[$paramIdx])) {
                return false;
            }

            $part = $argParts[$paramIdx];
            $srcType = $part === 'key' ? $propTypes[0] : ($part === 'val' ? $propTypes[1] : null);
            if ($srcType === null) {
                return false;
            }

            $expType = $expectedArgs[$j];
            if (
                $srcType !== $expType
                && (string) $srcType !== (string) $expType
                && ! TemplateManager::checkVariance($srcType, $expType, GenericTypeNode::VARIANCE_COVARIANT)
            ) {
                return false;
            }

            if (
                $bound !== null
                && $srcType !== $bound
                && (string) $srcType !== (string) $bound
                && ! TemplateManager::checkVariance($srcType, $bound, GenericTypeNode::VARIANCE_COVARIANT)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolves and memoizes how a final instrumented class's constructor parameters map
     * onto an expected generic class/interface's template arguments.
     *
     * @return ?array{paramCount: int, argMap: list<array{0: int, 1: ?TypeNode}>}
     */
    private static function resolveTrustedCtorYieldMapping(string $ctorFqcn, string $expectedClass): ?array
    {
        $cacheKey = $ctorFqcn . '->' . $expectedClass;
        if (\array_key_exists($cacheKey, self::$trustedCtorYieldMapCache)) {
            return self::$trustedCtorYieldMapCache[$cacheKey];
        }

        if (! class_exists($ctorFqcn)) {
            return self::$trustedCtorYieldMapCache[$cacheKey] = null;
        }

        if ($ctorFqcn !== $expectedClass && ! is_subclass_of($ctorFqcn, $expectedClass)) {
            return self::$trustedCtorYieldMapCache[$cacheKey] = null;
        }

        try {
            $ref = new \ReflectionClass($ctorFqcn);
            if (! $ref->isFinal()) {
                return self::$trustedCtorYieldMapCache[$cacheKey] = null;
            }

            $ctor = $ref->getConstructor();
            if ($ctor === null) {
                return self::$trustedCtorYieldMapCache[$cacheKey] = null;
            }

            $classFile = $ref->getFileName();
            if (
                $classFile === false
                || \TypePHP\Internal\Util\FileFilter::isFileExcluded($classFile)
                || \TypePHP\Internal\Util\IgnoreManager::isFileIgnored($classFile)
                || \TypePHP\Internal\Util\IgnoreManager::hasIgnoreDocTag($ref->getDocComment())
                || \TypePHP\Internal\Util\IgnoreManager::hasIgnoreDocTag($ctor->getDocComment())
            ) {
                return self::$trustedCtorYieldMapCache[$cacheKey] = null;
            }

            if (TemplateManager::getClassInheritedBindings($ctorFqcn) !== []) {
                return self::$trustedCtorYieldMapCache[$cacheKey] = null;
            }

            $ctorContract = DocblockParser::parse($ctorFqcn . '::__construct');
            if (
                $ctorContract['classTemplates'] === []
                || $ctorContract['templates'] !== []
                || $ctorContract['paramsAreDynamic']
                || ($ctorContract['paramConditionals'] ?? []) !== []
            ) {
                return self::$trustedCtorYieldMapCache[$cacheKey] = null;
            }

            $refParams = $ctor->getParameters();
            /** @var array<string, int> $templateToParamIdx */
            $templateToParamIdx = [];
            foreach ($refParams as $idx => $refParam) {
                if ($refParam->isVariadic() || $refParam->isPassedByReference()) {
                    return self::$trustedCtorYieldMapCache[$cacheKey] = null;
                }
                $pName = $refParam->getName();
                $pType = $ctorContract['types'][$pName] ?? null;
                if (
                    $pType instanceof IdentifierTypeNode
                    && isset($ctorContract['classTemplates'][$pType->name])
                    && ! isset($templateToParamIdx[$pType->name])
                ) {
                    $templateToParamIdx[$pType->name] = $idx;
                }
            }

            /** @var list<array{0: int, 1: ?TypeNode}> $argMap */
            $argMap = [];
            if ($ctorFqcn === $expectedClass) {
                foreach ($ctorContract['classTemplates'] as $tName => $tTag) {
                    if (! isset($templateToParamIdx[$tName])) {
                        return self::$trustedCtorYieldMapCache[$cacheKey] = null;
                    }
                    $bound = $tTag->bound !== null ? SpecialTypeResolver::resolve($tTag->bound, $ref) : null;
                    $argMap[] = [$templateToParamIdx[$tName], $bound];
                }
            } else {
                $doc = $ref->getDocComment();
                if ($doc === false) {
                    return self::$trustedCtorYieldMapCache[$cacheKey] = null;
                }

                $phpDoc = \TypePHP\Internal\Docblock\DocblockExtractor::parseDocString($doc);
                $matched = false;
                foreach (\TypePHP\Internal\Docblock\DocblockExtractor::getInheritedTags($phpDoc) as $tag) {
                    $tagType = $tag->type;
                    if (! ($tagType instanceof GenericTypeNode) || ! ($tagType->type instanceof IdentifierTypeNode)) {
                        continue;
                    }
                    if (SpecialTypeResolver::resolveFqcn($tagType->type->name, $ref) !== $expectedClass) {
                        continue;
                    }

                    $argMap = [];
                    $allMapped = true;
                    foreach ($tagType->genericTypes as $gArg) {
                        if (
                            ! ($gArg instanceof IdentifierTypeNode)
                            || ! isset($templateToParamIdx[$gArg->name], $ctorContract['classTemplates'][$gArg->name])
                        ) {
                            $allMapped = false;

                            break;
                        }
                        $tTag = $ctorContract['classTemplates'][$gArg->name];
                        $bound = $tTag->bound !== null ? SpecialTypeResolver::resolve($tTag->bound, $ref) : null;
                        $argMap[] = [$templateToParamIdx[$gArg->name], $bound];
                    }

                    if ($allMapped && $argMap !== []) {
                        $matched = true;

                        break;
                    }
                }

                if (! $matched) {
                    return self::$trustedCtorYieldMapCache[$cacheKey] = null;
                }
            }

            if ($argMap === []) {
                return self::$trustedCtorYieldMapCache[$cacheKey] = null;
            }

            return self::$trustedCtorYieldMapCache[$cacheKey] = [
                'paramCount' => \count($refParams),
                'argMap' => $argMap,
            ];
        } catch (\Throwable) {
            return self::$trustedCtorYieldMapCache[$cacheKey] = null;
        }
    }

    /**
     * @param string|int|array<int, string>|null $keyExtra
     * @param string|int|array<int, string>|null $valExtra
     *
     * @return int|string|list<int|string|TypeNode|array<string, IdentifierTypeNode>|WeakMap<object, array<string, TypeNode>>|null>|null
     */
    private static function packFastYieldOp(
        int $keyOp,
        string|int|array|null $keyExtra,
        int $valOp,
        string|int|array|null $valExtra
    ): int|string|array|null {
        if ($keyOp === self::OP_NONE && $valOp === self::OP_NONE) {
            return 0;
        }

        $keyBits = match ($keyOp) {
            self::OP_NONE => 0,
            self::OP_ARRAY_KEY => 1,
            self::OP_INT => 2,
            self::OP_STRING => 3,
            self::OP_NON_NEGATIVE_INT => 4,
            self::OP_MASK => ($keyExtra === (self::BIT_INT | self::BIT_STRING | self::BIT_BOOL | self::BIT_FLOAT | self::BIT_OBJECT)) ? 5 : null,
            default => null,
        };

        if ($keyBits === null) {
            return null;
        }

        if ($valOp === self::OP_CLASS && \is_string($valExtra)) {
            return $keyBits <= 1 ? $valExtra : [0, $keyBits, $valExtra];
        }

        if ($valOp === self::OP_GENERIC_1 && \is_array($valExtra) && isset($valExtra[0], $valExtra[1], $valExtra[2])) {
            $e0Node = TemplateManager::getSingletonIdentifierNode($valExtra[2]);
            $bindingsMap = TemplateManager::$instanceTemplateBindings ??= new WeakMap();

            return [
                1,
                $keyBits,
                $valExtra[0],
                $valExtra[1],
                $e0Node,
                null,
                null,
                null,
                $bindingsMap,
            ];
        }

        if ($valOp === self::OP_GENERIC_2 && \is_array($valExtra) && isset($valExtra[0], $valExtra[1], $valExtra[2], $valExtra[3], $valExtra[4])) {
            $e0Node = TemplateManager::getSingletonIdentifierNode($valExtra[2]);
            $e1Node = TemplateManager::getSingletonIdentifierNode($valExtra[4]);
            $expectedPair = TemplateManager::getPooledBindings2($valExtra[1], $e0Node, $valExtra[3], $e1Node);
            $bindingsMap = TemplateManager::$instanceTemplateBindings ??= new WeakMap();

            return [
                2,
                $keyBits,
                $valExtra[0],
                $valExtra[1],
                $e0Node,
                $valExtra[3],
                $e1Node,
                $expectedPair,
                $bindingsMap,
            ];
        }

        $valBits = match ($valOp) {
            self::OP_NONE => 0,
            self::OP_INT => 1,
            self::OP_STRING => 2,
            self::OP_BOOL => 3,
            self::OP_FLOAT => 4,
            self::OP_OBJECT => 5,
            self::OP_ARRAY => 6,
            self::OP_ARRAY_KEY => 7,
            self::OP_MASK => match ($valExtra) {
                self::BIT_INT | self::BIT_STRING | self::BIT_BOOL | self::BIT_FLOAT | self::BIT_OBJECT => 8,
                self::BIT_INT | self::BIT_NULL => 9,
                self::BIT_STRING | self::BIT_NULL => 10,
                default => null,
            },
            self::OP_POSITIVE_INT => 11,
            self::OP_NON_NEGATIVE_INT => 12,
            self::OP_NON_EMPTY_STRING => 13,
            default => null,
        };

        if ($valBits === null) {
            return null;
        }

        return ($valBits << 3) | $keyBits;
    }
}
