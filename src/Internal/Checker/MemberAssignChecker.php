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
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Generics\TemplateSubstitutor;
use TypePHP\Internal\Resolver\CallerBoundaryResolver;
use TypePHP\Internal\Resolver\HierarchyResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\RuntimeTypeChecker;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\StructureMutator;
use TypePHP\Internal\Util\StubManager;
use TypePHP\Internal\Validator\GenericValidator;
use TypePHP\Internal\Validator\TypeValidatorRegistry;
use TypePHP\Internal\Wrapper\IterableWrapper;
use WeakMap;

/**
 * Evaluates array dimension, collection element, and object shape property member assignments
 * and `unset()` mutations atomically before writing.
 *
 * Performance & Mechanical Sympathy Architecture:
 * Collection and property-dimension writes (`$this->items[] = $v`, `$this->map[$k] = $v`) are
 * among the hottest mutation paths in collection-heavy workloads. This class avoids copy-on-write
 * full-array validation (`StructureMutator::mutateCopy()`) whenever possible via:
 *
 * - Packed per-instance fast contracts (`$fastObjectContractCache` WeakMap) shared directly with
 *   `RuntimeTypeChecker::checkPropertyDimAssign()` and `checkPropertyMemberAssign()` for O(1)
 *   1-level writes without array allocation.
 * - Inline `match` blocks over integer opcodes and primitive bitmasks (`OP_*`, `BIT_*`), compiled
 *   by PHP into O(1) `ZEND_MATCH` jump tables and compile-time folded bitmasks across both
 *   1-level and 2-level nested property-dimension writes.
 * - Multi-tier memoization (`$propertyMutationPlanCache`, `$substitutedElementContractCache`,
 *   `$instanceContractCache`, `$innerElementContractCache`, `$arrayAccessPlanCache`,
 *   `$refPropertyCache`) so reflection and template substitution run once per class/binding shape.
 *
 * Contributor note: `OP_*` and `BIT_*` values are mirrored as local `private const`s in
 * `RuntimeTypeChecker::PROP_OP_*` / `PROP_BIT_*` to preserve compile-time `ZEND_MATCH` jump
 * tables across both files — keep them strictly synchronized if modified.
 *
 * @internal
 */
final class MemberAssignChecker
{
    public const OP_NONE = 0;
    public const OP_INT = 1;
    public const OP_STRING = 2;
    public const OP_BOOL = 3;
    public const OP_FLOAT = 4;
    public const OP_POSITIVE_INT = 5;
    public const OP_NON_EMPTY_STRING = 6;
    public const OP_ARRAY_KEY = 7;
    public const OP_ARRAY = 8;
    public const OP_OBJECT = 9;
    public const OP_CLASS = 10;
    public const OP_MASK = 11;
    public const OP_FALLBACK = 12;
    public const OP_LIST = 13;

    public const BIT_INT = 1;
    public const BIT_STRING = 2;
    public const BIT_BOOL = 4;
    public const BIT_FLOAT = 8;
    public const BIT_OBJECT = 16;
    public const BIT_NULL = 32;
    public const BIT_ARRAY = 64;

    /**
     * In-memory 2D cache for ReflectionProperty instances:
     * [$className][$propName] => ?ReflectionProperty (null = non-declared/dynamic property)
     *
     * @var array<string, array<string, ?ReflectionProperty>>
     */
    private static array $refPropertyCache = [];

    /**
     * 3D cache mapping [$runtimeClass][$scopeClass][$propName] => effective property owner class.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private static array $scopedOwnerClassCache = [];

    /**
     * Per-property raw contract cache:
     * [$className][$propName] => ?array{
     *     rawType: TypeNode,
     *     classTemplates: array<string, TemplateTagValueNode>,
     *     usesTemplates: bool,
     *     isNativeNonNullArray: bool,
     *     isMagicOrMissing: bool,
     *     hasHooks: bool,
     *     singleDimUnsetSafe: bool
     * }
     *
     * @var array<string, array<string, ?array{
     *     rawType: TypeNode,
     *     classTemplates: array<string, TemplateTagValueNode>,
     *     usesTemplates: bool,
     *     isNativeNonNullArray: bool,
     *     isMagicOrMissing: bool,
     *     hasHooks: bool,
     *     singleDimUnsetSafe: bool
     * }>>
     */
    private static array $propertyMutationPlanCache = [];

    /**
     * Substituted element contract cache keyed by template binding signature:
     * [$className][$propName][$sig] => ?array{...}
     *
     * @var array<string, array<string, array<string, ?array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * }>>>
     */
    private static array $substitutedElementContractCache = [];

    /**
     * Per-instance contract cache keyed by object identity and raw instance bindings.
     *
     * @var WeakMap<object, array{
     *     rawBindings: ?array<string, TypeNode>,
     *     contracts: array<string, ?array{
     *         isList: bool,
     *         quoteKey: bool,
     *         keyType: ?TypeNode,
     *         valueType: ?TypeNode,
     *         keyOp: int,
     *         keyExtra: string|int|null,
     *         valOp: int,
     *         valExtra: string|int|null
     *     }>
     * }>|null
     */
    private static ?WeakMap $instanceContractCache = null;

    /**
     * Fast packed per-instance contract cache for direct property-dim mutation fast-path in RuntimeTypeChecker:
     * [$obj] => array<string, array{0: int, 1: string|int|null, 2: int, 3: string|int|null, 4?: ?TypeNode}>
     * Invalidated by TemplateManager whenever $instanceTemplateBindings[$obj] is modified.
     *
     * @var WeakMap<object, array<string, array{0: int, 1: string|int|null, 2: int, 3: string|int|null, 4?: ?TypeNode}>>|null
     */
    public static ?WeakMap $fastObjectContractCache = null;

    /**
     * @var WeakMap<TypeNode, array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * }|false>|null
     */
    private static ?WeakMap $innerElementContractCache = null;

    /**
     * Memoized ArrayAccess <K, V> resolution plan per concrete/generic ArrayAccess subclass:
     * [$className] => ?array{classTemplates: array<string, TemplateTagValueNode>, keyType: ?TypeNode, valueType: ?TypeNode}
     *
     * @var array<string, ?array{classTemplates: array<string, TemplateTagValueNode>, keyType: ?TypeNode, valueType: ?TypeNode}>
     */
    private static array $arrayAccessPlanCache = [];

    /**
     * Memoized native PHP return key-op for static methods (`Class::method` => OP_INT|OP_STRING|OP_ARRAY_KEY|OP_FALLBACK).
     *
     * @var array<string, int>
     */
    private static array $nativeReturnOpCache = [];

    /**
     * Memoized non-by-reference parameter checks for static methods (`Class::method:index` => bool).
     *
     * @var array<string, bool>
     */
    private static array $nonByRefParamCache = [];

    /**
     * Memoized safety checks for non-public/readonly native array properties whose writes are validated (`Class::$prop` => bool).
     *
     * @var array<string, bool>
     */
    private static array $trustedArrayPropSafeCache = [];

    /**
     * Resets the cached reflection property and element contract registries.
     */
    public static function reset(): void
    {
        self::$innerElementContractCache = null;
        self::$arrayAccessPlanCache = [];
        self::$refPropertyCache = [];
        self::$scopedOwnerClassCache = [];
        self::$propertyMutationPlanCache = [];
        self::$substitutedElementContractCache = [];
        self::$instanceContractCache = null;
        self::$fastObjectContractCache = null;
        self::$nativeReturnOpCache = [];
        self::$nonByRefParamCache = [];
        self::$trustedArrayPropSafeCache = [];
    }

    /**
     * Evaluates member mutation assignment against the declared type contract.
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    public static function check(
        mixed $root,
        array $chain,
        mixed $value,
        string $typeString,
        string $varName,
        string $file,
        TypeValidatorRegistry $registry,
        ?string $caller = null,
        mixed $thisOrClass = null
    ): mixed {
        $isObjectDimAccess = \is_object($root) && ($chain[0][0] ?? null) === 'dim';

        if (
            (RuntimeTypeChecker::$arrayValidationHybrid || $isObjectDimAccess)
            && ! str_contains($typeString, '{')
            && \count($chain) === 1
            && $chain[0][0] === 'dim'
        ) {
            $directRes = InlineChecker::validateCollectionElementMutation(
                $value,
                $chain,
                $typeString,
                $varName,
                $file,
                $registry,
                $caller,
                $thisOrClass,
                \is_array($root) ? \count($root) : null
            );

            if ($directRes instanceof ErrorMessage) {
                return $directRes;
            }

            if ($directRes === true) {
                return $value;
            }
        }

        if ($isObjectDimAccess) {
            return $value;
        }

        $copy = StructureMutator::mutateCopy($root, $chain, $value);

        $res = InlineChecker::checkVariable(
            $copy,
            $typeString,
            $varName,
            $file,
            $registry,
            $caller,
            $thisOrClass,
            wrapCallables: false
        );

        if ($res instanceof ErrorMessage) {
            return $res;
        }

        if (Config::isInlineCallablesEnabled()) {
            return InlineChecker::wrapMutatedVariableLeaf(
                $value,
                $chain,
                $copy,
                $typeString,
                $varName,
                $file,
                $registry,
                $caller,
                $thisOrClass
            );
        }

        return $value;
    }

    /**
     * Evaluates member unset mutations against the root variable's type contract before unsetting.
     *
     * @param list<list<array{0: 'dim'|'prop', 1: mixed}>> $chains
     */
    public static function checkUnset(
        mixed $root,
        array $chains,
        string $typeString,
        string $varName,
        string $file,
        TypeValidatorRegistry $registry,
        ?string $caller = null,
        mixed $thisOrClass = null
    ): ?ErrorMessage {
        if ($chains === []) {
            return null;
        }

        if (\is_object($root) && ($chains[0][0][0] ?? null) === 'dim') {
            return null;
        }

        $copy = StructureMutator::unsetCopy($root, $chains);

        $res = InlineChecker::checkVariable(
            $copy,
            $typeString,
            $varName,
            $file,
            $registry,
            $caller,
            $thisOrClass,
            allowEmptyShape: false
        );

        return $res instanceof ErrorMessage ? $res : null;
    }

    /**
     * Evaluates member unset mutations on an object or static property.
     *
     * @param list<list<array{0: 'dim'|'prop', 1: mixed}>> $chains
     */
    public static function checkPropertyUnset(
        mixed $objectOrClass,
        string $propName,
        array $chains,
        string $file,
        ?TypeValidatorRegistry $registry = null,
        ?string $scopeClass = null
    ): ?ErrorMessage {
        if ($chains === [] || (! \is_object($objectOrClass) && ! \is_string($objectOrClass))) {
            return null;
        }

        $runtimeClass = \is_string($objectOrClass) ? $objectOrClass : $objectOrClass::class;
        $className = self::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass);

        if (isset(InlineChecker::$nullPropertyCache[$className][$propName]) || ! RuntimeTypeChecker::$inlinePropertiesEnabled) {
            return null;
        }

        if (RuntimeTypeChecker::$eliminateStaticallyProvenChecks) {
            $propPlan = (isset(self::$propertyMutationPlanCache[$className]) && \array_key_exists($propName, self::$propertyMutationPlanCache[$className]))
                ? self::$propertyMutationPlanCache[$className][$propName]
                : self::buildPropertyMutationPlan($className, $propName);

            if ($propPlan === null) {
                return null;
            }

            $allSafe = true;
            foreach ($chains as $chain) {
                if (\count($chain) === 1 && $chain[0][0] === 'dim') {
                    if (! $propPlan['singleDimUnsetSafe']) {
                        $allSafe = false;

                        break;
                    }
                } elseif (! StaticTypeEvaluator::isUnsetSafe($propPlan['rawType'], $chain, true)) {
                    $allSafe = false;

                    break;
                }
            }

            if ($allSafe) {
                return null;
            }
        }

        $currentVal = self::readPropertyValue($objectOrClass, $className, $propName);

        if (\is_object($currentVal) && ($chains[0][0][0] ?? null) === 'dim') {
            return null;
        }

        $copy = StructureMutator::unsetCopy($currentVal, $chains);

        $res = InlineChecker::checkProperty(
            $copy,
            $objectOrClass,
            $propName,
            $file,
            $registry ?? RuntimeTypeChecker::getRegistry(),
            scopeClass: $scopeClass
        );

        return $res instanceof ErrorMessage ? $res : null;
    }

    /**
     * Evaluates dimension/member mutation assignment on an object or static property.
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    public static function checkProperty(
        mixed $objectOrClass,
        string $propName,
        array $chain,
        mixed $value,
        string $file,
        ?TypeValidatorRegistry $registry = null,
        ?string $scopeClass = null
    ): mixed {
        if (! \is_object($objectOrClass) && ! \is_string($objectOrClass)) {
            return $value;
        }

        $runtimeClass = \is_string($objectOrClass) ? $objectOrClass : $objectOrClass::class;
        $className = self::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass);
        $cachePropKey = ($className !== $runtimeClass) ? ($className . '::$' . $propName) : $propName;

        if (isset(InlineChecker::$nullPropertyCache[$className][$propName]) || ! RuntimeTypeChecker::$inlinePropertiesEnabled) {
            return $value;
        }

        if (
            \count($chain) === 2
            && $chain[0][0] === 'dim'
            && $chain[1][0] === 'dim'
            && RuntimeTypeChecker::$arrayValidationHybrid
            && \is_object($objectOrClass)
        ) {
            $propPlan = (isset(self::$propertyMutationPlanCache[$className]) && \array_key_exists($propName, self::$propertyMutationPlanCache[$className]))
                ? self::$propertyMutationPlanCache[$className][$propName]
                : self::buildPropertyMutationPlan($className, $propName);

            if ($propPlan === null) {
                return $value;
            }

            if (! $propPlan['isMagicOrMissing'] && $propPlan['isNativeNonNullArray']) {
                $outerContract = self::resolveElementContractFromPlan($objectOrClass, $className, $propName, $propPlan, cachePropKey: $cachePropKey);
                if ($outerContract !== null && $outerContract['valueType'] !== null && (! $outerContract['isList'] || $chain[0][1] === null)) {
                    $outerValType = $outerContract['valueType'];
                    self::$innerElementContractCache ??= new WeakMap();
                    $innerContract = self::$innerElementContractCache[$outerValType]
                        ??= (self::buildElementContract($outerValType) ?? false);

                    if ($innerContract !== false && (! $innerContract['isList'] || $chain[1][1] === null)) {
                        $outerKey = $chain[0][1];
                        $outerKeyOk = true;
                        if (! $outerContract['isList'] && $outerKey !== null && $outerContract['keyOp'] !== self::OP_NONE) {
                            $outerKeyOk = match ($outerContract['keyOp']) {
                                self::OP_STRING => \is_string($outerKey),
                                self::OP_INT => \is_int($outerKey),
                                self::OP_ARRAY_KEY => \is_int($outerKey) || \is_string($outerKey),
                                self::OP_NON_EMPTY_STRING => \is_string($outerKey) && $outerKey !== '',
                                self::OP_POSITIVE_INT => \is_int($outerKey) && $outerKey > 0,
                                default => $outerContract['keyType'] === null
                                    || ($registry ??= RuntimeTypeChecker::getRegistry())->validate($outerKey, $outerContract['keyType'], "Property {$className}::\${$propName} key") === null,
                            };
                        }

                        if ($outerKeyOk) {
                            $innerKey = $chain[1][1];
                            $innerKeyOk = true;
                            if (! $innerContract['isList'] && $innerKey !== null && $innerContract['keyOp'] !== self::OP_NONE) {
                                $innerKeyOk = match ($innerContract['keyOp']) {
                                    self::OP_STRING => \is_string($innerKey),
                                    self::OP_INT => \is_int($innerKey),
                                    self::OP_ARRAY_KEY => \is_int($innerKey) || \is_string($innerKey),
                                    default => false,
                                };
                            }

                            $innerValOk = true;
                            if ($innerKeyOk && $innerContract['valOp'] !== self::OP_NONE) {
                                $ivExtra = $innerContract['valExtra'];
                                $innerValOk = match ($innerContract['valOp']) {
                                    self::OP_STRING => \is_string($value),
                                    self::OP_INT => \is_int($value),
                                    self::OP_BOOL => \is_bool($value),
                                    self::OP_FLOAT => \is_float($value) || \is_int($value),
                                    self::OP_POSITIVE_INT => \is_int($value) && $value > 0,
                                    self::OP_NON_EMPTY_STRING => \is_string($value) && $value !== '',
                                    self::OP_ARRAY => \is_array($value),
                                    self::OP_OBJECT => \is_object($value),
                                    self::OP_CLASS => \is_object($value) && \is_string($ivExtra) && ($value instanceof $ivExtra),
                                    default => false,
                                };
                            }

                            if ($innerKeyOk && $innerValOk) {
                                return $value;
                            }

                            $innerErr = self::validatePropertyElementMutationWithContract(
                                $className,
                                $propName,
                                $innerKey,
                                $value,
                                $innerContract,
                                $registry
                            );

                            if ($innerErr === null) {
                                return self::wrapPropertyElementCallableIfNeeded($className, $propName, $innerKey, $value, $innerContract, $registry);
                            }
                        }
                    }
                }
            }
        }

        if (\count($chain) === 1 && $chain[0][0] === 'dim') {
            $propPlan = (isset(self::$propertyMutationPlanCache[$className]) && \array_key_exists($propName, self::$propertyMutationPlanCache[$className]))
                ? self::$propertyMutationPlanCache[$className][$propName]
                : self::buildPropertyMutationPlan($className, $propName);

            if ($propPlan === null) {
                return $value;
            }

            if (
                RuntimeTypeChecker::$arrayValidationHybrid
                && ! $propPlan['isMagicOrMissing']
                && $propPlan['isNativeNonNullArray']
                && \is_object($objectOrClass)
            ) {
                $contract = null;
                $rawBindings = TemplateManager::$instanceTemplateBindings !== null
                    ? (TemplateManager::$instanceTemplateBindings[$objectOrClass] ?? null)
                    : null;

                if ($propPlan['usesTemplates']) {
                    self::$instanceContractCache ??= new WeakMap();
                    $entry = self::$instanceContractCache[$objectOrClass] ?? null;

                    if (
                        $entry !== null
                        && $entry['rawBindings'] === $rawBindings
                        && \array_key_exists($cachePropKey, $entry['contracts'])
                    ) {
                        $contract = $entry['contracts'][$cachePropKey];
                    } else {
                        $contract = self::resolveElementContractFromPlan($objectOrClass, $className, $propName, $propPlan, cachePropKey: $cachePropKey);
                        $rawBindings = TemplateManager::$instanceTemplateBindings !== null
                            ? (TemplateManager::$instanceTemplateBindings[$objectOrClass] ?? null)
                            : null;
                    }
                } elseif (isset(self::$substitutedElementContractCache[$className][$propName]) && \array_key_exists('', self::$substitutedElementContractCache[$className][$propName])) {
                    $contract = self::$substitutedElementContractCache[$className][$propName][''];
                } else {
                    $contract = self::resolveElementContractFromPlan($objectOrClass, $className, $propName, $propPlan, cachePropKey: $cachePropKey);
                }

                if ($contract === null && $chain[0][1] !== null) {
                    $dependentErr = self::validateDependentPropertyDimMutation(
                        $objectOrClass,
                        $className,
                        $propName,
                        $propPlan,
                        $chain[0][1],
                        $value,
                        $registry
                    );
                    if ($dependentErr instanceof ErrorMessage) {
                        return $dependentErr;
                    }
                    if ($dependentErr === true) {
                        return $value;
                    }
                }

                if ($contract !== null) {
                    self::$fastObjectContractCache ??= new WeakMap();
                    $fastEntry = self::$fastObjectContractCache[$objectOrClass] ?? [];
                    $packedKeyOp = $contract['isList'] ? self::OP_LIST : $contract['keyOp'];
                    $fastEntry[$cachePropKey] = [$packedKeyOp, $contract['keyExtra'], $contract['valOp'], $contract['valExtra'], $contract['valueType']];
                    self::$fastObjectContractCache[$objectOrClass] = $fastEntry;
                }

                $key = $chain[0][1];
                if ($contract !== null && (! $contract['isList'] || $key === null)) {
                    $keyOk = true;
                    if (! $contract['isList'] && $key !== null && $contract['keyOp'] !== self::OP_NONE) {
                        $keyExtra = $contract['keyExtra'];
                        $keyOk = match ($contract['keyOp']) {
                            self::OP_INT => \is_int($key),
                            self::OP_STRING => \is_string($key),
                            self::OP_ARRAY_KEY => \is_int($key) || \is_string($key),
                            self::OP_NON_EMPTY_STRING => \is_string($key) && $key !== '',
                            self::OP_POSITIVE_INT => \is_int($key) && $key > 0,
                            self::OP_MASK => \is_int($keyExtra) && (
                                (\is_string($key) && ($keyExtra & self::BIT_STRING) !== 0)
                                || (\is_int($key) && ($keyExtra & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                                || (\is_object($key) && ($keyExtra & self::BIT_OBJECT) !== 0)
                                || (\is_bool($key) && ($keyExtra & self::BIT_BOOL) !== 0)
                                || (\is_float($key) && ($keyExtra & self::BIT_FLOAT) !== 0)
                                || (\is_array($key) && ($keyExtra & self::BIT_ARRAY) !== 0)
                            ),
                            self::OP_OBJECT => \is_object($key),
                            self::OP_CLASS => \is_object($key) && \is_string($keyExtra) && ($key instanceof $keyExtra),
                            default => false,
                        };
                    }

                    $valOk = true;
                    if ($keyOk && $contract['valOp'] !== self::OP_NONE) {
                        $valExtra = $contract['valExtra'];
                        $valOk = match ($contract['valOp']) {
                            self::OP_INT => \is_int($value),
                            self::OP_STRING => \is_string($value),
                            self::OP_BOOL => \is_bool($value),
                            self::OP_FLOAT => \is_float($value) || \is_int($value),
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
                            default => false,
                        };
                    }

                    if ($keyOk && $valOk) {
                        return $value;
                    }

                    $directErr = self::validatePropertyElementMutationWithContract(
                        $className,
                        $propName,
                        $key,
                        $value,
                        $contract,
                        $registry
                    );

                    if ($directErr === null) {
                        return self::wrapPropertyElementCallableIfNeeded($className, $propName, $key, $value, $contract, $registry);
                    }
                }
            }
        }

        $currentVal = self::readPropertyValue($objectOrClass, $className, $propName);
        $isObjectDimAccess = \is_object($currentVal) && ($chain[0][0] ?? null) === 'dim';

        if (
            (
                (RuntimeTypeChecker::$arrayValidationHybrid && \is_array($currentVal) && \count($currentVal) > Config::HYBRID_SAMPLE_THRESHOLD)
                || $isObjectDimAccess
            )
            && \count($chain) === 1
            && $chain[0][0] === 'dim'
        ) {
            $contract = self::resolveElementContract($objectOrClass, $className, $propName, $cachePropKey);
            if ($contract !== null) {
                $directErr = self::validatePropertyElementMutationWithContract(
                    $className,
                    $propName,
                    $chain[0][1],
                    $value,
                    $contract,
                    $registry,
                    \is_array($currentVal) ? \count($currentVal) : null
                );

                if ($directErr instanceof ErrorMessage) {
                    return $directErr;
                }

                return self::wrapPropertyElementCallableIfNeeded($className, $propName, $chain[0][1], $value, $contract, $registry);
            }

            if ($isObjectDimAccess) {
                return $value;
            }
        }

        if ($isObjectDimAccess) {
            return $value;
        }

        $copy = StructureMutator::mutateCopy($currentVal, $chain, $value);
        $reg = $registry ?? RuntimeTypeChecker::getRegistry();

        $res = InlineChecker::checkProperty(
            $copy,
            $objectOrClass,
            $propName,
            $file,
            $reg,
            wrapCallables: false,
            scopeClass: $scopeClass
        );

        if ($res instanceof ErrorMessage) {
            return $res;
        }

        if (Config::isInlineCallablesEnabled()) {
            return InlineChecker::wrapMutatedPropertyLeaf(
                $value,
                $chain,
                $copy,
                $objectOrClass,
                $propName,
                $reg,
                scopeClass: $scopeClass
            );
        }

        return $value;
    }

    /**
     * Directly validates a single element appended/assigned to a property array or generic ArrayAccess object in O(1).
     *
     * @param array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * } $contract
     */
    private static function validatePropertyElementMutationWithContract(
        string $className,
        string $propName,
        mixed $key,
        mixed $value,
        array $contract,
        ?TypeValidatorRegistry $registry,
        ?int $currentCount = null
    ): ?ErrorMessage {
        try {
            if ($contract['isList']) {
                if ($key !== null) {
                    if (! \is_int($key)) {
                        $keyStr = \is_string($key) ? $key : '';

                        return ErrorFactory::createError("Property {$className}::\${$propName} must be a list, non-integer key '{$keyStr}' given");
                    }

                    if ($currentCount !== null && ($key < 0 || $key > $currentCount)) {
                        return ErrorFactory::createError("Property {$className}::\${$propName} must be a list, non-sequential array (index {$key}) given");
                    }
                }
            } elseif ($key !== null && $contract['keyOp'] !== self::OP_NONE) {
                $keyOp = $contract['keyOp'];
                $keyExtra = $contract['keyExtra'];
                $keyOk = match ($keyOp) {
                    self::OP_INT => \is_int($key),
                    self::OP_STRING => \is_string($key),
                    self::OP_ARRAY_KEY => \is_int($key) || \is_string($key),
                    self::OP_NON_EMPTY_STRING => \is_string($key) && $key !== '',
                    self::OP_POSITIVE_INT => \is_int($key) && $key > 0,
                    self::OP_MASK => \is_int($keyExtra) && (
                        (\is_string($key) && ($keyExtra & self::BIT_STRING) !== 0)
                        || (\is_int($key) && ($keyExtra & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                        || (\is_object($key) && ($keyExtra & self::BIT_OBJECT) !== 0)
                        || (\is_bool($key) && ($keyExtra & self::BIT_BOOL) !== 0)
                        || (\is_float($key) && ($keyExtra & self::BIT_FLOAT) !== 0)
                        || (\is_array($key) && ($keyExtra & self::BIT_ARRAY) !== 0)
                    ),
                    self::OP_OBJECT => \is_object($key),
                    self::OP_CLASS => \is_object($key) && \is_string($keyExtra) && ($key instanceof $keyExtra),
                    default => false,
                };

                if (! $keyOk && $contract['keyType'] !== null) {
                    $registry ??= RuntimeTypeChecker::getRegistry();
                    $keyErr = $registry->validate($key, $contract['keyType'], "Property {$className}::\${$propName} key");
                    if ($keyErr !== null) {
                        return $keyErr;
                    }
                }
            }

            $valOp = $contract['valOp'];
            if ($valOp !== self::OP_NONE) {
                $valExtra = $contract['valExtra'];
                $valOk = match ($valOp) {
                    self::OP_INT => \is_int($value),
                    self::OP_STRING => \is_string($value),
                    self::OP_BOOL => \is_bool($value),
                    self::OP_FLOAT => \is_float($value) || \is_int($value),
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
                    default => false,
                };

                if (! $valOk && $contract['valueType'] !== null) {
                    $keyStr = \is_string($key) ? $key : (\is_int($key) ? (string) $key : '');
                    $formattedKey = $key !== null ? ($contract['quoteKey'] ? "['{$keyStr}']" : "[{$keyStr}]") : '[]';
                    $context = "Property {$className}::\${$propName}" . $formattedKey;
                    $registry ??= RuntimeTypeChecker::getRegistry();

                    return $registry->validate($value, $contract['valueType'], $context);
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return null;
    }

    /**
     * @return ?array{
     *     rawType: TypeNode,
     *     classTemplates: array<string, TemplateTagValueNode>,
     *     usesTemplates: bool,
     *     isNativeNonNullArray: bool,
     *     isMagicOrMissing: bool,
     *     hasHooks: bool,
     *     singleDimUnsetSafe: bool
     * }
     */
    private static function buildPropertyMutationPlan(string $className, string $propName): ?array
    {
        $rawTypeNode = DocblockParser::parseProperty($className, $propName);
        if ($rawTypeNode === null) {
            InlineChecker::$nullPropertyCache[$className][$propName] = true;

            return self::$propertyMutationPlanCache[$className][$propName] = null;
        }

        $classTemplates = DocblockParser::parseClassTemplates($className);
        $usesTemplates = $classTemplates !== [] && DocblockParser::typeReferencesTemplate($rawTypeNode, $classTemplates);

        $refProp = self::getReflectionProperty($className, $propName);
        $isMagicOrMissing = ($refProp === null);
        $isNativeNonNullArray = false;
        $hasHooks = false;
        if ($refProp !== null && ! $refProp->isStatic()) {
            $hasHooks = \PHP_VERSION_ID >= 80400 && $refProp->hasHooks();
            if (! $hasHooks) {
                $refType = $refProp->getType();
                $isNativeNonNullArray = $refType instanceof ReflectionNamedType
                    && $refType->getName() === 'array'
                    && ! $refType->allowsNull();
            }
        }

        return self::$propertyMutationPlanCache[$className][$propName] = [
            'rawType' => $rawTypeNode,
            'classTemplates' => $classTemplates,
            'usesTemplates' => $usesTemplates,
            'isNativeNonNullArray' => $isNativeNonNullArray,
            'isMagicOrMissing' => $isMagicOrMissing,
            'hasHooks' => $hasHooks,
            'singleDimUnsetSafe' => StaticTypeEvaluator::isUnsetSafe($rawTypeNode, [['dim', null]], true),
        ];
    }

    /**
     * Resolves and memoizes the substituted key/value element contract for a property mutation.
     *
     * @return ?array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * }
     */
    private static function resolveElementContract(mixed $objectOrClass, string $className, string $propName, string $cachePropKey = ''): ?array
    {
        $propPlan = (isset(self::$propertyMutationPlanCache[$className]) && \array_key_exists($propName, self::$propertyMutationPlanCache[$className]))
            ? self::$propertyMutationPlanCache[$className][$propName]
            : self::buildPropertyMutationPlan($className, $propName);

        if ($propPlan === null) {
            return null;
        }

        return self::resolveElementContractFromPlan($objectOrClass, $className, $propName, $propPlan, cachePropKey: $cachePropKey);
    }

    /**
     * @param array{
     *     rawType: TypeNode,
     *     classTemplates: array<string, TemplateTagValueNode>,
     *     usesTemplates: bool,
     *     isNativeNonNullArray: bool,
     *     isMagicOrMissing: bool,
     *     hasHooks: bool,
     *     singleDimUnsetSafe: bool
     * } $propPlan
     * @param array<string, TypeNode>|null $preFetchedBindings
     *
     * @return ?array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * }
     */
    private static function resolveElementContractFromPlan(
        mixed $objectOrClass,
        string $className,
        string $propName,
        array $propPlan,
        ?array $preFetchedBindings = null,
        string $cachePropKey = ''
    ): ?array {
        $cacheKey = $cachePropKey !== '' ? $cachePropKey : $propName;
        $boundTemplates = [];
        $useInstanceCache = $propPlan['usesTemplates'] && \is_object($objectOrClass);
        $rawBindings = null;

        if ($useInstanceCache) {
            self::$instanceContractCache ??= new WeakMap();
            $entry = self::$instanceContractCache[$objectOrClass] ?? null;
            $rawBindings = TemplateManager::$instanceTemplateBindings !== null
                ? (TemplateManager::$instanceTemplateBindings[$objectOrClass] ?? null)
                : null;

            if (
                $entry !== null
                && $entry['rawBindings'] === $rawBindings
                && \array_key_exists($cacheKey, $entry['contracts'])
            ) {
                return $entry['contracts'][$cacheKey];
            }

            $boundTemplates = $preFetchedBindings ?? TemplateManager::getInstanceBindingsFast($objectOrClass);
            $rawBindings = TemplateManager::$instanceTemplateBindings !== null
                ? (TemplateManager::$instanceTemplateBindings[$objectOrClass] ?? null)
                : null;
        }

        $sig = '';
        $bCount = \count($boundTemplates);
        if ($bCount === 1) {
            $firstKey = (string) array_key_first($boundTemplates);
            $firstVal = $boundTemplates[$firstKey];
            $sig = $firstKey . '=' . ($firstVal instanceof IdentifierTypeNode ? $firstVal->name : (string) $firstVal);
        } elseif ($bCount > 1) {
            foreach ($boundTemplates as $k => $v) {
                $sig .= $k . '=' . ($v instanceof IdentifierTypeNode ? $v->name : (string) $v) . '|';
            }
        }

        if (isset(self::$substitutedElementContractCache[$className][$propName]) && \array_key_exists($sig, self::$substitutedElementContractCache[$className][$propName])) {
            $contract = self::$substitutedElementContractCache[$className][$propName][$sig];
        } else {
            $typeNode = $propPlan['rawType'];
            if ($propPlan['usesTemplates']) {
                $typeNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $propPlan['classTemplates']);
            }

            $contract = self::buildElementContract($typeNode);
            self::$substitutedElementContractCache[$className][$propName][$sig] = $contract;
        }

        if ($useInstanceCache) {
            $entry = self::$instanceContractCache[$objectOrClass] ?? null;
            if ($entry === null || $entry['rawBindings'] !== $rawBindings) {
                self::$instanceContractCache[$objectOrClass] = [
                    'rawBindings' => $rawBindings,
                    'contracts' => [$cacheKey => $contract],
                ];
            } else {
                $entry['contracts'][$cacheKey] = $contract;
                self::$instanceContractCache[$objectOrClass] = $entry;
            }
        }

        return $contract;
    }

    /**
     * @return ?array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * }
     */
    /**
     * Resolves an element contract for any collection, ArrayObject, or ArrayAccess subclass TypeNode.
     *
     * @return ?array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * }
     */
    public static function resolveArrayAccessElementContract(TypeNode $typeNode): ?array
    {
        return self::buildElementContract($typeNode);
    }

    /**
     * @return ?array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * }
     */
    private static function buildElementContract(TypeNode $typeNode): ?array
    {
        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof GenericTypeNode) {
            $rawType = (string) $typeNode->type;
            $base = strtolower($rawType);

            if ($base === 'class-string-map' || (isset($typeNode->genericTypes[0]) && $typeNode->genericTypes[0] instanceof TemplateDeclarationTypeNode)) {
                return null;
            }

            if ($base === 'list' || $base === 'non-empty-list') {
                $valueType = $typeNode->genericTypes[0] ?? null;
                [$valOp, $valExtra] = self::compileCheckOp($valueType);

                return [
                    'isList' => true,
                    'quoteKey' => false,
                    'keyType' => null,
                    'valueType' => $valueType,
                    'keyOp' => self::OP_NONE,
                    'keyExtra' => null,
                    'valOp' => $valOp,
                    'valExtra' => $valExtra,
                ];
            }

            if (
                ! \in_array($base, ['array', 'non-empty-array', 'iterable', 'traversable', 'generator', 'iterator', 'arrayaccess', 'arrayobject', 'arrayiterator', 'weakmap', 'splobjectstorage'], true)
                && ClassNameValidator::isValid($rawType)
                && (class_exists($rawType, false) || class_exists($rawType) || interface_exists($rawType, false) || interface_exists($rawType))
                && is_a($rawType, \ArrayAccess::class, true)
            ) {
                $aaPlan = self::resolveArrayAccessPlan($rawType);
                if ($aaPlan !== null) {
                    $keyType = $aaPlan['keyType'];
                    $valueType = $aaPlan['valueType'];

                    if ($aaPlan['classTemplates'] !== []) {
                        $templateList = array_values($aaPlan['classTemplates']);
                        $normalizedArgs = TemplateManager::normalizeGenericArguments($typeNode->genericTypes, $templateList);
                        $bindings = [];
                        foreach ($templateList as $idx => $tTag) {
                            if (isset($normalizedArgs[$idx])) {
                                $bindings[$tTag->name] = $normalizedArgs[$idx];
                            }
                        }

                        if ($bindings !== []) {
                            if ($keyType !== null) {
                                $keyType = TemplateSubstitutor::substitute($keyType, $bindings, $aaPlan['classTemplates']);
                            }
                            if ($valueType !== null) {
                                $valueType = TemplateSubstitutor::substitute($valueType, $bindings, $aaPlan['classTemplates']);
                            }
                        }
                    }

                    [$keyOp, $keyExtra] = self::compileCheckOp($keyType);
                    [$valOp, $valExtra] = self::compileCheckOp($valueType);

                    return [
                        'isList' => false,
                        'quoteKey' => true,
                        'keyType' => $keyType,
                        'valueType' => $valueType,
                        'keyOp' => $keyOp,
                        'keyExtra' => $keyExtra,
                        'valOp' => $valOp,
                        'valExtra' => $valExtra,
                    ];
                }
            }

            $genericCount = \count($typeNode->genericTypes);
            $keyType = $genericCount >= 2 ? $typeNode->genericTypes[0] : null;
            $valueType = $genericCount >= 2
                ? $typeNode->genericTypes[1]
                : ($typeNode->genericTypes[0] ?? null);

            [$keyOp, $keyExtra] = self::compileCheckOp($keyType);
            [$valOp, $valExtra] = self::compileCheckOp($valueType);

            return [
                'isList' => false,
                'quoteKey' => true,
                'keyType' => $keyType,
                'valueType' => $valueType,
                'keyOp' => $keyOp,
                'keyExtra' => $keyExtra,
                'valOp' => $valOp,
                'valExtra' => $valExtra,
            ];
        }

        if ($typeNode instanceof ArrayTypeNode) {
            $valueType = $typeNode->type;
            [$valOp, $valExtra] = self::compileCheckOp($valueType);

            return [
                'isList' => false,
                'quoteKey' => false,
                'keyType' => null,
                'valueType' => $valueType,
                'keyOp' => self::OP_NONE,
                'keyExtra' => null,
                'valOp' => $valOp,
                'valExtra' => $valExtra,
            ];
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            $lowerIdent = strtolower($typeNode->name);
            if ($lowerIdent === 'array' || $lowerIdent === 'non-empty-array' || $lowerIdent === 'iterable') {
                return [
                    'isList' => false,
                    'quoteKey' => true,
                    'keyType' => null,
                    'valueType' => null,
                    'keyOp' => self::OP_NONE,
                    'keyExtra' => null,
                    'valOp' => self::OP_NONE,
                    'valExtra' => null,
                ];
            }

            if ($lowerIdent === 'list' || $lowerIdent === 'non-empty-list') {
                return [
                    'isList' => true,
                    'quoteKey' => false,
                    'keyType' => null,
                    'valueType' => null,
                    'keyOp' => self::OP_NONE,
                    'keyExtra' => null,
                    'valOp' => self::OP_NONE,
                    'valExtra' => null,
                ];
            }
        }

        if (
            $typeNode instanceof IdentifierTypeNode
            && ClassNameValidator::isValid($typeNode->name)
            && (class_exists($typeNode->name, false) || class_exists($typeNode->name) || interface_exists($typeNode->name, false) || interface_exists($typeNode->name))
            && is_a($typeNode->name, \ArrayAccess::class, true)
        ) {
            $aaPlan = self::resolveArrayAccessPlan($typeNode->name);
            if ($aaPlan !== null) {
                $keyType = $aaPlan['keyType'];
                $valueType = $aaPlan['valueType'];

                if ($aaPlan['classTemplates'] !== []) {
                    $fallbackBindings = [];
                    foreach ($aaPlan['classTemplates'] as $tName => $tTag) {
                        $fallbackBindings[$tName] = $tTag->default ?? $tTag->bound ?? new IdentifierTypeNode('mixed');
                    }
                    if ($keyType !== null) {
                        $keyType = TemplateSubstitutor::substitute($keyType, $fallbackBindings, $aaPlan['classTemplates']);
                    }
                    if ($valueType !== null) {
                        $valueType = TemplateSubstitutor::substitute($valueType, $fallbackBindings, $aaPlan['classTemplates']);
                    }
                }

                [$keyOp, $keyExtra] = self::compileCheckOp($keyType);
                [$valOp, $valExtra] = self::compileCheckOp($valueType);

                return [
                    'isList' => false,
                    'quoteKey' => true,
                    'keyType' => $keyType,
                    'valueType' => $valueType,
                    'keyOp' => $keyOp,
                    'keyExtra' => $keyExtra,
                    'valOp' => $valOp,
                    'valExtra' => $valExtra,
                ];
            }
        }

        return null;
    }

    /**
     * Walks @extends/@implements/@use hierarchy to extract ArrayAccess <K, V> contracts,
     * including SPL targets (ArrayObject, ArrayIterator, SplFixedArray, ArrayAccess, etc.).
     *
     * @return ?array{classTemplates: array<string, TemplateTagValueNode>, keyType: ?TypeNode, valueType: ?TypeNode}
     */
    private static function resolveArrayAccessPlan(string $className): ?array
    {
        if (\array_key_exists($className, self::$arrayAccessPlanCache)) {
            return self::$arrayAccessPlanCache[$className];
        }

        try {
            /** @var class-string<object> $className */
            $refClass = new ReflectionClass($className);
            $hierarchy = HierarchyResolver::getClassHierarchy($refClass);
            $rootTemplates = DocblockParser::parseClassTemplates($className);

            /** @var array<string, array<string, TypeNode>> $pendingBindings */
            $pendingBindings = [];

            foreach ($hierarchy as $hierClass) {
                $hierName = $hierClass->getName();
                $activeBindings = $pendingBindings[$hierName] ?? [];
                $aliases = DocblockParser::parseClassAliases($hierName);

                $docs = [];
                $classDoc = StubManager::getClassDoc($hierName) ?? $hierClass->getDocComment();
                if ($classDoc !== false && $classDoc !== null) {
                    $docs[] = $classDoc;
                }
                foreach (SpecialTypeResolver::getClassTraitUseDocs($hierName) as $tDoc) {
                    $docs[] = $tDoc;
                }

                foreach ($docs as $rawDoc) {
                    $phpDocNode = DocblockExtractor::parseDocString($rawDoc);
                    foreach (DocblockExtractor::getInheritedTags($phpDocNode) as $inheritedTag) {
                        if (! ($inheritedTag->type instanceof GenericTypeNode)) {
                            continue;
                        }

                        $genericNode = $inheritedTag->type;
                        $targetFqcn = SpecialTypeResolver::resolveFqcn((string) $genericNode->type, $hierClass);
                        $lowerTarget = strtolower(ltrim($targetFqcn, '\\'));

                        $resolvedArgs = [];
                        foreach ($genericNode->genericTypes as $gt) {
                            $arg = $aliases !== [] ? DocblockParser::substituteAliases($gt, $aliases) : $gt;
                            if ($activeBindings !== []) {
                                $arg = TemplateSubstitutor::substitute($arg, $activeBindings);
                            }
                            $resolvedArgs[] = SpecialTypeResolver::resolve($arg, $hierClass);
                        }

                        if (\in_array($lowerTarget, ['arrayaccess', 'arrayobject', 'arrayiterator', 'splfixedarray', 'splobjectstorage', 'weakmap'], true)) {
                            $count = \count($resolvedArgs);
                            if ($lowerTarget === 'splfixedarray') {
                                $keyType = new IdentifierTypeNode('int');
                                $valueType = $resolvedArgs[0] ?? null;
                            } elseif ($count === 1) {
                                $keyType = null;
                                $valueType = $resolvedArgs[0];
                            } elseif ($count >= 2) {
                                $keyType = $resolvedArgs[0];
                                $valueType = $resolvedArgs[1];
                            } else {
                                continue;
                            }

                            return self::$arrayAccessPlanCache[$className] = [
                                'classTemplates' => $rootTemplates,
                                'keyType' => $keyType,
                                'valueType' => $valueType,
                            ];
                        }

                        if (
                            ClassNameValidator::isValid($targetFqcn)
                            && (class_exists($targetFqcn, false) || class_exists($targetFqcn) || interface_exists($targetFqcn, false) || interface_exists($targetFqcn) || trait_exists($targetFqcn, false) || trait_exists($targetFqcn))
                            && is_a($targetFqcn, \ArrayAccess::class, true)
                        ) {
                            $targetTemplates = DocblockParser::parseClassTemplates($targetFqcn);
                            $templateList = array_values($targetTemplates);
                            $normalizedArgs = TemplateManager::normalizeGenericArguments($resolvedArgs, $templateList);
                            foreach ($templateList as $idx => $tTag) {
                                if (isset($normalizedArgs[$idx])) {
                                    $pendingBindings[$targetFqcn][$tTag->name] = $normalizedArgs[$idx];
                                }
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return self::$arrayAccessPlanCache[$className] = null;
    }

    /**
     * @return array{0: int, 1: string|int|null}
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

            if ($mask === (self::BIT_INT | self::BIT_STRING)) {
                return [self::OP_ARRAY_KEY, null];
            }

            return $mask !== 0 ? [self::OP_MASK, $mask] : [self::OP_FALLBACK, null];
        }

        return [self::OP_FALLBACK, null];
    }

    /**
     * Safely reads the current value of an instance or static property across all visibilities.
     */
    private static function readPropertyValue(mixed $objectOrClass, string $className, string $propName): mixed
    {
        try {
            $refProp = self::getReflectionProperty($className, $propName);

            if ($refProp !== null) {
                if ($refProp->isStatic()) {
                    return $refProp->isInitialized() ? $refProp->getValue() : [];
                }

                if (\is_object($objectOrClass)) {
                    if (\PHP_VERSION_ID >= 80400 && $refProp->isVirtual()) {
                        return $refProp->hasHook(\PropertyHookType::Get) ? $refProp->getValue($objectOrClass) : [];
                    }

                    return $refProp->isInitialized($objectOrClass) ? $refProp->getValue($objectOrClass) : [];
                }
            } elseif (\is_object($objectOrClass)) {
                // @phpstan-ignore property.dynamicName
                return $objectOrClass->$propName ?? [];
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return [];
    }

    /**
     * @param array{
     *     rawType: TypeNode,
     *     classTemplates: array<string, TemplateTagValueNode>,
     *     usesTemplates: bool,
     *     isNativeNonNullArray: bool,
     *     isMagicOrMissing: bool,
     *     hasHooks: bool,
     *     singleDimUnsetSafe: bool
     * } $propPlan
     */
    private static function validateDependentPropertyDimMutation(
        object $object,
        string $className,
        string $propName,
        array $propPlan,
        mixed $key,
        mixed $value,
        ?TypeValidatorRegistry $registry
    ): ErrorMessage|bool {
        $typeNode = $propPlan['rawType'];
        if ($propPlan['usesTemplates']) {
            $boundTemplates = TemplateManager::getInstanceBindingsFast($object);
            $typeNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $propPlan['classTemplates']);
        }

        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if (! ($typeNode instanceof GenericTypeNode)) {
            return false;
        }

        $base = strtolower((string) $typeNode->type);
        $keyStr = \is_string($key) ? $key : (\is_int($key) ? (string) $key : '');
        $keyContext = "Property {$className}::\${$propName} key";
        $valueContext = "Property {$className}::\${$propName}['{$keyStr}']";

        if ($base === 'class-string-map') {
            return GenericValidator::validateClassStringMapSingleEntry(
                $key,
                $value,
                $typeNode,
                $keyContext,
                $valueContext,
                $registry ?? RuntimeTypeChecker::getRegistry()
            ) ?? true;
        }

        if (
            \in_array($base, ['array', 'non-empty-array', 'iterable'], true)
            && \count($typeNode->genericTypes) >= 2
            && $typeNode->genericTypes[0] instanceof TemplateDeclarationTypeNode
        ) {
            return GenericValidator::validateDependentSingleEntry(
                $key,
                $value,
                $typeNode->genericTypes[0],
                $typeNode->genericTypes[1],
                $keyContext,
                $valueContext,
                $registry ?? RuntimeTypeChecker::getRegistry()
            ) ?? true;
        }

        return false;
    }

    /**
     * @param array{
     *     isList: bool,
     *     quoteKey: bool,
     *     keyType: ?TypeNode,
     *     valueType: ?TypeNode,
     *     keyOp: int,
     *     keyExtra: string|int|null,
     *     valOp: int,
     *     valExtra: string|int|null
     * } $contract
     */
    private static function wrapPropertyElementCallableIfNeeded(
        string $className,
        string $propName,
        mixed $key,
        mixed $value,
        array $contract,
        ?TypeValidatorRegistry $registry
    ): mixed {
        if ($contract['valOp'] !== self::OP_FALLBACK || $contract['valueType'] === null || ! Config::isInlineCallablesEnabled()) {
            return $value;
        }

        $keyStr = \is_string($key) ? $key : (\is_int($key) ? (string) $key : '');
        $formattedKey = $key !== null ? ($contract['quoteKey'] ? "['{$keyStr}']" : "[{$keyStr}]") : '[]';

        return InlineChecker::wrapValueCallables(
            $contract['valueType'],
            $value,
            "Property {$className}::\${$propName}{$formattedKey}",
            $registry ?? RuntimeTypeChecker::getRegistry()
        );
    }

    /**
     * Resolves the effective class that owns $propName when accessed from lexical $scopeClass.
     * Matches PHP visibility semantics: if $scopeClass declares a private property $propName
     * and $runtimeClass is a subclass of $scopeClass, PHP binds the access to $scopeClass::$propName.
     */
    public static function resolvePropertyOwnerClass(string $runtimeClass, string $propName, ?string $scopeClass = null): string
    {
        if ($scopeClass === null || $scopeClass === '' || $scopeClass === $runtimeClass) {
            return $runtimeClass;
        }

        if (isset(self::$scopedOwnerClassCache[$runtimeClass][$scopeClass][$propName])) {
            return self::$scopedOwnerClassCache[$runtimeClass][$scopeClass][$propName];
        }

        if (is_a($runtimeClass, $scopeClass, true) && property_exists($scopeClass, $propName)) {
            $refProp = self::getReflectionProperty($scopeClass, $propName);
            if ($refProp !== null && $refProp->isPrivate() && $refProp->getDeclaringClass()->getName() === $scopeClass) {
                return self::$scopedOwnerClassCache[$runtimeClass][$scopeClass][$propName] = $scopeClass;
            }
        }

        return self::$scopedOwnerClassCache[$runtimeClass][$scopeClass][$propName] = $runtimeClass;
    }

    /**
     * Resolves and memoizes ReflectionProperty descriptors, walking parent classes for
     * inherited private properties and caching both declared properties and dynamic misses.
     */
    public static function getReflectionProperty(string $className, string $propName): ?ReflectionProperty
    {
        if (isset(self::$refPropertyCache[$className]) && \array_key_exists($propName, self::$refPropertyCache[$className])) {
            return self::$refPropertyCache[$className][$propName];
        }

        if (property_exists($className, $propName)) {
            /** @var class-string<object> $className */
            return self::$refPropertyCache[$className][$propName] = new ReflectionProperty($className, $propName);
        }

        if (class_exists($className, false) || class_exists($className)) {
            /** @var class-string<object> $className */
            $refClass = new ReflectionClass($className);
            $parent = $refClass->getParentClass();
            while ($parent !== false) {
                if ($parent->hasProperty($propName)) {
                    return self::$refPropertyCache[$className][$propName] = $parent->getProperty($propName);
                }
                $parent = $parent->getParentClass();
            }
        }

        return self::$refPropertyCache[$className][$propName] = null;
    }

    /**
     * Resolves a compact loop-hoisted inline check opcode for a 1-level property-dim write ($obj->prop[$k] = $v or $obj->prop[] = $v).
     *
     * Encoding:
     * - 0: Unconditional pass (unannotated physical property or unconstrained array)
     * - int > 0 (append): value mode (1..10)
     * - int > 0 (keyed): ($valMode << 4) | $keyMode (keyMode: 0=any, 1=array-key, 2=int, 3=string)
     * - string: FQCN for instanceof check (append or array-key keyed)
     * - null: unsupported/complex contract, defer to checkPropertyDimAssign()
     *
     * @param ?array{0: string, 1: object|string|null, 2: ?string, 3: mixed, 4: ?string, 5: list<array{0: string, 1: string, 2: int}>, 6: array{0: string, 1: string}|string|null} $trustHint
     */
    public static function resolveFastPropDimOp(
        object $object,
        string $className,
        string $propName,
        bool $isAppend,
        ?array $trustHint = null,
        ?string $scopeClass = null
    ): int|string|null {
        $runtimeClass = $object::class;
        $ownerClass = self::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass);
        $cachePropKey = ($ownerClass !== $runtimeClass) ? ($ownerClass . '::$' . $propName) : $propName;

        if (RuntimeTypeChecker::$arrayValidationHybrid && self::$fastObjectContractCache !== null) {
            $entry = self::$fastObjectContractCache[$object] ?? null;
            if (isset($entry[$cachePropKey])) {
                $c = $entry[$cachePropKey];
                $effKeyOp = $c[0];
                $effValOp = $c[2];
                $effValExtra = $c[3];

                if ($trustHint !== null) {
                    self::applyLoopTrustHint($effKeyOp, $effValOp, $effValExtra, $c[4] ?? null, $isAppend, $trustHint);
                }

                return self::packFastPropDimOp($effKeyOp, $effValOp, $effValExtra, $isAppend);
            }
        }

        $propPlan = (isset(self::$propertyMutationPlanCache[$ownerClass]) && \array_key_exists($propName, self::$propertyMutationPlanCache[$ownerClass]))
            ? self::$propertyMutationPlanCache[$ownerClass][$propName]
            : self::buildPropertyMutationPlan($ownerClass, $propName);

        if ($propPlan === null) {
            return self::getReflectionProperty($ownerClass, $propName) !== null ? 0 : null;
        }

        if ($propPlan['isMagicOrMissing'] || ! $propPlan['isNativeNonNullArray'] || $propPlan['hasHooks']) {
            return null;
        }

        $contract = self::resolveElementContractFromPlan($object, $ownerClass, $propName, $propPlan, cachePropKey: $cachePropKey);
        if ($contract === null) {
            return null;
        }

        $packedKeyOp = $contract['isList'] ? self::OP_LIST : $contract['keyOp'];
        $effKeyOp = $packedKeyOp;
        $effValOp = $contract['valOp'];
        $effValExtra = $contract['valExtra'];

        if ($trustHint !== null) {
            self::applyLoopTrustHint($effKeyOp, $effValOp, $effValExtra, $contract['valueType'], $isAppend, $trustHint);
        }

        $op = self::packFastPropDimOp($effKeyOp, $effValOp, $effValExtra, $isAppend);
        if ($op === null) {
            return null;
        }

        if (! RuntimeTypeChecker::$arrayValidationHybrid) {
            $refProp = self::getReflectionProperty($ownerClass, $propName);
            if ($refProp === null) {
                return null;
            }

            if (\PHP_VERSION_ID >= 80400 && $refProp->isLazy($object)) {
                return null;
            }

            if (! $refProp->isInitialized($object)) {
                return null;
            }

            $currentVal = $refProp->getValue($object);
            if (! \is_array($currentVal)) {
                return null;
            }

            if ($currentVal !== []) {
                if ($contract['isList'] && ! array_is_list($currentVal)) {
                    return null;
                }

                $existingErr = InlineChecker::checkProperty(
                    $currentVal,
                    $object,
                    $propName,
                    '',
                    RuntimeTypeChecker::getRegistry(),
                    wrapCallables: false,
                    scopeClass: $scopeClass
                );
                if ($existingErr instanceof ErrorMessage) {
                    return null;
                }
            }
        } else {
            self::$fastObjectContractCache ??= new WeakMap();
            $fastEntry = self::$fastObjectContractCache[$object] ?? [];
            $fastEntry[$cachePropKey] = [$packedKeyOp, $contract['keyExtra'], $contract['valOp'], $contract['valExtra'], $contract['valueType']];
            self::$fastObjectContractCache[$object] = $fastEntry;
        }

        return $op;
    }

    /**
     * Resolves the validated [keyType, valueType] of a non-public (or readonly) native non-null
     * array property on an instrumented instance, returning null if the property cannot be trusted.
     *
     * @return ?array{0: ?TypeNode, 1: ?TypeNode}
     */
    public static function resolveTrustedArrayPropertyTypes(object $object, string $propName): ?array
    {
        if (! RuntimeTypeChecker::$inlinePropertiesEnabled || ! RuntimeTypeChecker::$onViolationThrow) {
            return null;
        }

        $className = $object::class;
        if (
            isset(TemplateManager::$fallbackBoundClasses[$className])
            && TemplateManager::$fallbackBoundTemplates !== null
            && isset(TemplateManager::$fallbackBoundTemplates[$object])
        ) {
            return null;
        }

        $propPlan = (isset(self::$propertyMutationPlanCache[$className]) && \array_key_exists($propName, self::$propertyMutationPlanCache[$className]))
            ? self::$propertyMutationPlanCache[$className][$propName]
            : self::buildPropertyMutationPlan($className, $propName);

        if ($propPlan === null || $propPlan['isMagicOrMissing'] || ! $propPlan['isNativeNonNullArray'] || $propPlan['hasHooks']) {
            return null;
        }

        $safeKey = $className . '::$' . $propName;
        if (! isset(self::$trustedArrayPropSafeCache[$safeKey])) {
            $safe = false;
            $refProp = self::getReflectionProperty($className, $propName);
            if ($refProp !== null && (! $refProp->isPublic() || $refProp->isReadOnly())) {
                $declaringClass = $refProp->getDeclaringClass();
                $declFile = $declaringClass->getFileName();
                $defaultOk = ! $refProp->hasDefaultValue() || $refProp->getDefaultValue() === [];
                if (
                    $defaultOk
                    && $declFile !== false
                    && ! \TypePHP\Internal\Util\FileFilter::isFileExcluded($declFile)
                    && ! \TypePHP\Internal\Util\IgnoreManager::isFileIgnored($declFile)
                    && ! \TypePHP\Internal\Util\IgnoreManager::hasIgnoreDocTag($declaringClass->getDocComment())
                    && ! \TypePHP\Internal\Util\IgnoreManager::hasIgnoreDocTag($refProp->getDocComment())
                ) {
                    $safe = true;
                    if (! $refProp->isPrivate() && $declaringClass->getName() !== $className) {
                        $rc = new ReflectionClass($className);
                        $declName = $declaringClass->getName();
                        while ($rc !== false && $rc->getName() !== $declName) {
                            $rcFile = $rc->getFileName();
                            if (
                                $rcFile === false
                                || \TypePHP\Internal\Util\FileFilter::isFileExcluded($rcFile)
                                || \TypePHP\Internal\Util\IgnoreManager::isFileIgnored($rcFile)
                                || \TypePHP\Internal\Util\IgnoreManager::hasIgnoreDocTag($rc->getDocComment())
                            ) {
                                $safe = false;

                                break;
                            }
                            $rc = $rc->getParentClass();
                        }
                    }
                }
            }
            self::$trustedArrayPropSafeCache[$safeKey] = $safe;
        }

        if (! self::$trustedArrayPropSafeCache[$safeKey]) {
            return null;
        }

        $contract = self::resolveElementContractFromPlan($object, $className, $propName, $propPlan);
        if ($contract === null) {
            return null;
        }

        $keyType = $contract['isList']
            ? TemplateManager::getSingletonIdentifierNode('non-negative-int')
            : $contract['keyType'];

        return [$keyType, $contract['valueType']];
    }

    /**
     * Narrows hoisted key/value check ops using once-per-loop proofs:
     * 1. Native PHP return type of a static call used as the array key (e.g. `int|string`).
     * 2. Foreach source parameter element subsumption when iterating an already-validated/wrapped iterable param.
     *
     * @param string|int|null $effValExtra
     * @param array{0: string, 1: object|string|null, 2: ?string, 3: mixed, 4: ?string, 5: list<array{0: string, 1: string, 2: int}>, 6: array{0: string, 1: string}|string|null} $trustHint
     */
    private static function applyLoopTrustHint(
        int &$effKeyOp,
        int &$effValOp,
        string|int|null &$effValExtra,
        ?TypeNode $propValType,
        bool $isAppend,
        array $trustHint
    ): void {
        $dimSource = $trustHint[6];
        if (! $isAppend && $effKeyOp !== self::OP_NONE && \is_array($dimSource)) {
            $nativeKeyOp = self::$nativeReturnOpCache[$dimSource[0] . '::' . $dimSource[1]]
                ?? self::getNativeStaticReturnOp($dimSource[0], $dimSource[1]);
            if (
                ($nativeKeyOp === self::OP_INT && ($effKeyOp === self::OP_INT || $effKeyOp === self::OP_ARRAY_KEY))
                || ($nativeKeyOp === self::OP_STRING && ($effKeyOp === self::OP_STRING || $effKeyOp === self::OP_ARRAY_KEY))
                || ($nativeKeyOp === self::OP_ARRAY_KEY && $effKeyOp === self::OP_ARRAY_KEY)
            ) {
                $effKeyOp = self::OP_NONE;
            }
        }

        $sourceParamName = $trustHint[2];
        $sourceVal = $trustHint[3];
        $valMode = $trustHint[4];

        if (
            $sourceParamName === null
            || ! is_iterable($sourceVal)
            || ! RuntimeTypeChecker::$paramsEnabled
            || ! RuntimeTypeChecker::$onViolationThrow
        ) {
            return;
        }

        $needsValCheck = ($valMode !== null && $effValOp !== self::OP_NONE && $propValType !== null);
        $needsKeySubsumption = (! $isAppend && $dimSource === 'key' && $effKeyOp === self::OP_ARRAY_KEY && \is_array($sourceVal));

        if (! $needsValCheck && ! $needsKeySubsumption) {
            return;
        }

        $guards = $trustHint[5];
        if ($guards !== []) {
            $guardsOk = \count($guards) === 1
                ? (self::$nonByRefParamCache[$guards[0][0] . '::' . $guards[0][1] . ':' . $guards[0][2]] ?? self::areStaticCallArgsNonByRef($guards))
                : self::areStaticCallArgsNonByRef($guards);
            if (! $guardsOk) {
                return;
            }
        }

        if ($needsKeySubsumption) {
            $effKeyOp = self::OP_NONE;
        }

        if (! $needsValCheck) {
            return;
        }

        $rawFunc = $trustHint[0];
        $thisOrClass = $trustHint[1];
        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $ownerClass = $thisObj !== null ? $thisObj::class : (\is_string($thisOrClass) ? $thisOrClass : null);

        if ($ownerClass !== null && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$rawFunc]) && str_starts_with($rawFunc, $ownerClass . '::')) {
            $effectiveFunction = $rawFunc;
        } else {
            $effectiveFunction = ParamChecker::resolveEffectiveFunction($rawFunc, $thisOrClass, $thisObj);
            if (! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])) {
                return;
            }
        }

        $keyAndItem = IterableWrapper::resolveKeyAndItemTypes(
            $effectiveFunction,
            $sourceParamName,
            $thisObj,
            RuntimeTypeChecker::getRegistry()
        );
        if ($keyAndItem === null) {
            return;
        }

        $srcType = ($valMode === 'key') ? $keyAndItem[0] : $keyAndItem[1];
        if ($srcType !== null) {
            if (
                $srcType === $propValType
                || ($srcType instanceof IdentifierTypeNode && $propValType instanceof IdentifierTypeNode && $srcType->name === $propValType->name)
                || TemplateManager::checkVariance($srcType, $propValType, GenericTypeNode::VARIANCE_COVARIANT)
            ) {
                $effValOp = self::OP_NONE;
                $effValExtra = null;
            }

            return;
        }

        if (
            $valMode === 'key'
            && \is_array($sourceVal)
            && (
                $effValOp === self::OP_ARRAY_KEY
                || ($effValOp === self::OP_MASK && \is_int($effValExtra) && ($effValExtra & (self::BIT_INT | self::BIT_STRING)) === (self::BIT_INT | self::BIT_STRING))
            )
        ) {
            $effValOp = self::OP_NONE;
            $effValExtra = null;
        }
    }

    private static function getNativeStaticReturnOp(string $className, string $methodName): int
    {
        $cacheKey = $className . '::' . $methodName;
        if (isset(self::$nativeReturnOpCache[$cacheKey])) {
            return self::$nativeReturnOpCache[$cacheKey];
        }

        try {
            if (! class_exists($className)) {
                return self::$nativeReturnOpCache[$cacheKey] = self::OP_FALLBACK;
            }

            $ref = new ReflectionMethod($className, $methodName);
            $retType = $ref->getReturnType();

            if ($retType instanceof ReflectionNamedType && ! $retType->allowsNull()) {
                $name = $retType->getName();
                if ($name === 'int') {
                    return self::$nativeReturnOpCache[$cacheKey] = self::OP_INT;
                }
                if ($name === 'string') {
                    return self::$nativeReturnOpCache[$cacheKey] = self::OP_STRING;
                }
            } elseif ($retType instanceof ReflectionUnionType) {
                $hasInt = false;
                $hasString = false;
                $onlyArrayKey = true;
                foreach ($retType->getTypes() as $member) {
                    if (! ($member instanceof ReflectionNamedType)) {
                        $onlyArrayKey = false;

                        break;
                    }
                    $mName = $member->getName();
                    if ($mName === 'int') {
                        $hasInt = true;
                    } elseif ($mName === 'string') {
                        $hasString = true;
                    } else {
                        $onlyArrayKey = false;

                        break;
                    }
                }
                if ($onlyArrayKey && ($hasInt || $hasString)) {
                    return self::$nativeReturnOpCache[$cacheKey] = ($hasInt && $hasString)
                        ? self::OP_ARRAY_KEY
                        : ($hasInt ? self::OP_INT : self::OP_STRING);
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return self::$nativeReturnOpCache[$cacheKey] = self::OP_FALLBACK;
    }

    /**
     * @param list<array{0: string, 1: string, 2: int}> $guards
     */
    private static function areStaticCallArgsNonByRef(array $guards): bool
    {
        foreach ($guards as [$className, $methodName, $argIdx]) {
            $cacheKey = $className . '::' . $methodName . ':' . $argIdx;
            if (! isset(self::$nonByRefParamCache[$cacheKey])) {
                $safe = false;

                try {
                    if (class_exists($className)) {
                        $ref = new ReflectionMethod($className, $methodName);
                        $params = $ref->getParameters();
                        $targetParam = $params[$argIdx] ?? null;
                        if ($targetParam === null && $params !== []) {
                            $lastParam = $params[\count($params) - 1];
                            if ($lastParam->isVariadic()) {
                                $targetParam = $lastParam;
                            }
                        }
                        if ($targetParam !== null) {
                            $safe = ! $targetParam->isPassedByReference();
                        }
                    }
                } catch (\Throwable $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                }

                self::$nonByRefParamCache[$cacheKey] = $safe;
            }

            if (! self::$nonByRefParamCache[$cacheKey]) {
                return false;
            }
        }

        return true;
    }

    private static function packFastPropDimOp(
        int $keyOp,
        int $valOp,
        string|int|null $valExtra,
        bool $isAppend
    ): int|string|null {
        if ($isAppend) {
            if ($keyOp !== self::OP_NONE && $keyOp !== self::OP_ARRAY_KEY && $keyOp !== self::OP_INT && $keyOp !== self::OP_LIST) {
                return null;
            }

            if ($valOp === self::OP_CLASS) {
                return \is_string($valExtra) ? $valExtra : null;
            }

            return match ($valOp) {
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
                default => null,
            };
        }

        $keyBits = match ($keyOp) {
            self::OP_NONE => 0,
            self::OP_ARRAY_KEY => 1,
            self::OP_INT => 2,
            self::OP_STRING => 3,
            default => null,
        };

        if ($keyBits === null) {
            return null;
        }

        if ($valOp === self::OP_CLASS) {
            return ($keyBits <= 1 && \is_string($valExtra)) ? $valExtra : null;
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
            default => null,
        };

        if ($valBits === null) {
            return null;
        }

        return ($valBits << 4) | $keyBits;
    }
}
