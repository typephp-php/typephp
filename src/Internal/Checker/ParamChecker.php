<?php

declare(strict_types=1);

namespace TypePHP\Internal\Checker;

use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Ast\Elimination\Evaluator\GeneratorEvaluator;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Diagnostic\TypeFormatter;
use TypePHP\Internal\Docblock\BoundedAliasTypeNode;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\GenericTypeAlias;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Generics\TemplateSubstitutor;
use TypePHP\Internal\Resolver\HierarchyResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\RuntimeTypeChecker;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\StubManager;
use TypePHP\Internal\Validator\TypeValidatorRegistry;
use TypePHP\Internal\Wrapper\CallableWrapper;

/**
 * Evaluates function and method parameter contracts, generic template inference, and dynamic
 * `@method` calls routed through `__call` / `__callStatic`.
 *
 * Performance & Mechanical Sympathy Architecture:
 * Executed on parameter-validated calls that do not hit `RuntimeTypeChecker`'s compiled
 * monomorphic fast-path plans. To maximize throughput on generic and polymorphic workloads:
 *
 * - Inline scalar/collection `match` fast path inside `validateSimpleParams()` bypasses
 *   `TypeValidatorRegistry` dispatch for common primitive and refinement identifiers.
 * - Bitmask-gated pre-inference (`$preInferMaskCache`) skips closure, array, shape, and generic
 *   object inference passes when the function signature cannot benefit from them, and
 *   single-pass array inference self-verifies plain `array<...>`/`iterable<...>` arguments
 *   (`$selfVerifiedParams`) to avoid scanning elements twice.
 * - Primitive bitmask bound plans (`$templateBoundPlanCache`) and multi-dimensional caches
 *   (`$noParamContractCache`, `$effectiveFunctionCache`, `$baseTypeCache`,
 *   `$substitutedParamCache`, `$callableNodesCache`, `$traversablePlanCache`, `$functionKindCache`)
 *   avoid repeated reflection, AST substitution, and string key allocations.
 *
 * Contributor note: Keep the inline primitive `match` in `validateSimpleParams()` and bitmask
 * guards intact when adding new parameter features.
 *
 * @phpstan-import-type FunctionContract from DocblockParser
 *
 * @internal
 */
final class ParamChecker
{
    /**
     * O(1) lookup table for iterable collection container types.
     */
    private const ITERABLE_TYPES = [
        'array' => true,
        'list' => true,
        'iterable' => true,
        'traversable' => true,
    ];

    /**
     * O(1) lookup table for iterable/generator object container types.
     */
    private const TRAVERSABLE_OBJECT_TYPES = [
        'iterable' => true,
        'traversable' => true,
        'generator' => true,
        'iterator' => true,
    ];

    /**
     * O(1) lookup table for all collection and slice container types.
     */
    private const COLLECTION_TYPES = [
        'array' => true,
        'list' => true,
        'iterable' => true,
        'traversable' => true,
        'non-empty-array' => true,
        'non-empty-list' => true,
    ];

    public const KIND_NORMAL = 0;

    public const KIND_CONSTRUCT = 1;

    public const KIND_MAGIC_CALL = 2;

    public const KIND_MAGIC_GET = 4;

    /**
     * In-memory cache for method kind flags: [$effectiveFunction] => int (KIND_*).
     *
     * @var array<string, int>
     */
    public static array $functionKindCache = [];

    /**
     * 2D Cache for effective functions: [$function][$actualClassName] => effectiveFunction.
     *
     * @var array<string, array<string, string>>
     */
    private static array $effectiveFunctionCache = [];

    /**
     * O(1) Fast-path cache for methods determined to have no parameter contracts.
     *
     * @var array<string, true>
     */
    public static array $noParamContractCache = [];

    /**
     * 2D Cache for resolved parameter base types: [$effectiveFunction][$paramName] => TypeNode.
     *
     * @var array<string, array<string, TypeNode>>
     */
    private static array $baseTypeCache = [];

    /**
     * Cache for declared class template names by class FQCN.
     *
     * @var array<string, list<string>>
     */
    private static array $classDeclaredTemplateNamesCache = [];

    /**
     * Memoized reflection context for generic-object FQCN resolution. Null means "no reflectable context".
     *
     * @var array<string, \ReflectionClass<object>|\ReflectionFunction|null>
     */
    private static array $genericObjectContextCache = [];

    /**
     * 2D cache for resolved generic-object target FQCNs: [$contextKey][$typeName] => FQCN.
     *
     * @var array<string, array<string, string>>
     */
    private static array $genericObjectTargetCache = [];

    /**
     * Per-class traversable contract plan: alias-substituted key/value nodes, the class templates
     * they are expressed in, and the reflection context they resolve against. All class-derived;
     * only the instance bindings are applied per call.
     *
     * @var array<string, array{
     *     key: ?TypeNode,
     *     value: ?TypeNode,
     *     templates: array<string, TemplateTagValueNode>,
     *     context: \ReflectionClass<object>|\ReflectionMethod,
     *     keyUsesTemplates: bool,
     *     valUsesTemplates: bool,
     *     keyIsDynamic: bool,
     *     valIsDynamic: bool
     * }|null>
     */
    private static array $traversablePlanCache = [];

    /**
     * Per-Generator-instance resolved [keyType, valueType, funcKey, genFunc] cache: avoids repeating
     * ReflectionGenerator as a Generator flows across multiple collection/store constructor and wrapper layers.
     *
     * @var \WeakMap<\Generator<mixed, mixed>, array{0: ?TypeNode, 1: ?TypeNode, 2: ?string, 3: ?\ReflectionFunctionAbstract}>|null
     */
    private static ?\WeakMap $generatorItemTypesCache = null;

    /**
     * Per-Traversable-instance resolved [keyType, valueType] cache keyed on raw instance bindings identity.
     *
     * @var \WeakMap<object, array{rawBindings: ?array<string, TypeNode>, types: array{0: ?TypeNode, 1: ?TypeNode}}>|null
     */
    private static ?\WeakMap $traversableItemTypesCache = null;

    /**
     * Per-generator-function static contract plan cache:
     * [$planKey] => ?array{
     *     key: ?TypeNode,
     *     value: ?TypeNode,
     *     templates: array<string, TemplateTagValueNode>,
     *     keyUsesTemplates: bool,
     *     valUsesTemplates: bool,
     *     keyIsDynamic: bool,
     *     valIsDynamic: bool,
     *     keyHasConditional: bool,
     *     valHasConditional: bool,
     *     functionName: string,
     *     context: \ReflectionFunctionAbstract|null
     * }
     *
     * @var array<string, ?array{
     *     key: ?TypeNode,
     *     value: ?TypeNode,
     *     templates: array<string, TemplateTagValueNode>,
     *     keyUsesTemplates: bool,
     *     valUsesTemplates: bool,
     *     keyIsDynamic: bool,
     *     valIsDynamic: bool,
     *     keyHasConditional: bool,
     *     valHasConditional: bool,
     *     functionName: string,
     *     context: \ReflectionFunctionAbstract|null
     * }>
     */
    private static array $generatorContractPlanCache = [];

    /**
     * Cache for resolved non-dynamic template upper bounds:
     * [$effectiveFunction][$templateName] => ?TypeNode (null = dynamic, must resolve per $thisObj)
     *
     * @var array<string, array<string, ?TypeNode>>
     */
    private static array $resolvedTemplateBoundCache = [];

    /**
     * Memoized covariant bound satisfaction results for IdentifierTypeNode candidates:
     * [$effectiveFunction][$templateName][$inferredTypeName] => bool
     *
     * @var array<string, array<string, array<string, bool>>>
     */
    private static array $boundSatisfiedCache = [];

    /**
     * In-memory cache for callable parameter nodes per function.
     *
     * @var array<string, array<string, CallableTypeNode>>
     */
    private static array $callableNodesCache = [];

    /**
     * 2D cache for whether a parameter's declared type is instance-dependent (static/$this).
     *
     * @var array<string, array<string, bool>>
     */
    private static array $paramDynamicCache = [];

    /**
     * Pre-resolved bound plans for template initial bindings:
     * [$function][$templateName] => array{hasTemplateRef: bool, isDynamic: bool, hasConst: bool, resolvedBound: TypeNode, mask: int}
     *
     * @var array<string, array<string, array{hasTemplateRef: bool, isDynamic: bool, hasConst: bool, resolvedBound: TypeNode, mask: int}>>
     */
    private static array $templateBoundPlanCache = [];

    /**
     * In-memory 3D cache for substituted non-conditional parameter types:
     * [$cacheKey][$sig] => TypeNode
     *
     * @var array<string, array<string, TypeNode>>
     */
    private static array $substitutedParamCache = [];

    /**
     * @var array<string, array<string, array{0: int, 1: array<int, true>}>>
     */
    private static array $substitutedParamFallbackCache = [];

    private static ?IdentifierTypeNode $arrayKeyNode = null;

    private static ?UnionTypeNode $intOrStringUnionNode = null;

    /**
     * Bitmask of which pre-inference passes a function's parameter signature actually needs:
     * 1 = closures, 2 = arrays/iterables, 4 = shapes, 8 = generic objects.
     *
     * @var array<string, int>
     */
    private static array $preInferMaskCache = [];

    /**
     * Resets internal caches. Useful for test isolation.
     */
    public static function reset(): void
    {
        self::$preInferMaskCache = [];
        self::$substitutedParamCache = [];
        self::$substitutedParamFallbackCache = [];
        self::$effectiveFunctionCache = [];
        self::$noParamContractCache = [];
        self::$functionKindCache = [];
        self::$classDeclaredTemplateNamesCache = [];
        ClassNameValidator::reset();
        self::$baseTypeCache = [];
        self::$genericObjectContextCache = [];
        self::$genericObjectTargetCache = [];
        self::$traversablePlanCache = [];
        self::$traversableItemTypesCache = null;
        self::$generatorItemTypesCache = null;
        self::$generatorContractPlanCache = [];
        self::$resolvedTemplateBoundCache = [];
        self::$boundSatisfiedCache = [];
        self::$callableNodesCache = [];
        self::$paramDynamicCache = [];
        self::$templateBoundPlanCache = [];
    }

    /**
     * Checks if all parameters of a function are unconstrained (mixed or array).
     * Uses the pre-computed flag from DocblockParser contract when available.
     */
    public static function areAllParamsUnconstrained(string $effectiveFunction): bool
    {
        if ((self::$functionKindCache[$effectiveFunction] ??= self::detectFunctionKind($effectiveFunction)) >= self::KIND_MAGIC_CALL) {
            return false;
        }

        $contract = DocblockParser::parse($effectiveFunction);

        return $contract['allParamsUnconstrained'] ?? false;
    }

    /**
     * Checks if a TypeNode represents an unconstrained type (mixed).
     */
    private static function isUnconstrained(TypeNode $typeNode): bool
    {
        return $typeNode instanceof IdentifierTypeNode && strtolower($typeNode->name) === 'mixed';
    }

    /**
     * @param array<string, mixed> $vars
     * @param FunctionContract|null $contract Pre-resolved contract to avoid re-parsing
     * @param array{typeArgsString: string, file: string, namespace: string, caller: ?string, callerThis: ?object, target?: ?string}|null $pendingBind
     */
    public static function checkParams(
        string $function,
        array $vars,
        object|string|null $thisOrClass,
        TypeValidatorRegistry $registry,
        string $effectiveFunction = '',
        ?array $contract = null,
        ?string &$pushedFrameKey = null,
        bool $suppressErrors = false,
        ?array $pendingBind = null
    ): ?ErrorMessage {
        if (! Config::isParamsEnabled()) {
            return null;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;

        if ($effectiveFunction === '') {
            $effectiveFunction = self::resolveEffectiveFunction($function, $thisOrClass, $thisObj);
        }

        $functionKind = self::$functionKindCache[$effectiveFunction] ??= self::detectFunctionKind($effectiveFunction);
        $isMagicCall = ($functionKind === self::KIND_MAGIC_CALL);
        $isMagicGet = ($functionKind === self::KIND_MAGIC_GET);

        if (! $isMagicCall && ! $isMagicGet && $pendingBind === null && isset(self::$noParamContractCache[$effectiveFunction])) {
            return null;
        }

        if ($isMagicCall) {
            return self::handleMagicCall($effectiveFunction, $vars, $thisObj, $registry, $pushedFrameKey);
        }

        if ($isMagicGet) {
            return null;
        }

        $contract ??= DocblockParser::parse($effectiveFunction);

        $allTemplatesForDefaults = $contract['allTemplates'] ?? (
            ($contract['classTemplates'] ?? []) === []
                ? $contract['templates']
                : ($contract['templates'] === [] ? $contract['classTemplates'] : [...$contract['classTemplates'], ...$contract['templates']])
        );

        if ($allTemplatesForDefaults !== []) {
            $defaultErr = TemplateManager::validateTemplateDefaults($allTemplatesForDefaults, $effectiveFunction);
            if ($defaultErr !== null && ! $suppressErrors) {
                return $defaultErr;
            }
        }

        if ($vars === [] && $pendingBind === null) {
            return null;
        }

        if (! $contract['hasParamContract'] && $pendingBind === null) {
            self::$noParamContractCache[$effectiveFunction] = true;

            return null;
        }

        $paramsUseGenerics = (bool) ($contract['paramsUseGenerics'] ?? true);
        $paramsAreDynamic = (bool) ($contract['paramsAreDynamic'] ?? false);
        $methodTemplates = $contract['templates'];
        $classTemplates = $contract['classTemplates'] ?? [];
        $aliases = $contract['aliases'];
        $hasMethodTemplates = (\count($methodTemplates) > 0);
        $sensitiveParams = $contract['sensitiveParams'] ?? [];

        if ($pendingBind === null && ! $paramsUseGenerics && ! $hasMethodTemplates && \count($aliases) === 0 && ! $paramsAreDynamic) {
            if ($suppressErrors) {
                return null;
            }

            return self::validateSimpleParams(
                $contract['constrainedTypes'] ?? $contract['types'],
                $vars,
                $effectiveFunction,
                $registry,
                $sensitiveParams,
                $contract['paramConditionals'] ?? null,
                ! isset($contract['constrainedTypes']),
                $contract['byRefInvariantParams'] ?? []
            );
        }

        if ($thisObj === null && $classTemplates === []) {
            if ($hasMethodTemplates) {
                TemplateManager::pushCallFrame($effectiveFunction, null);
                $pushedFrameKey = $effectiveFunction;
            }
        } else {
            self::prepareGenericBindings($effectiveFunction, $methodTemplates, $thisObj, $classTemplates, $thisOrClass, $pushedFrameKey);
        }

        /** @var array<string, TemplateTagValueNode> $allTemplates */
        $allTemplates = $classTemplates === []
            ? $methodTemplates
            : ($methodTemplates === [] ? $classTemplates : [...$classTemplates, ...$methodTemplates]);

        if ($pendingBind !== null) {
            $targetTemplates = $methodTemplates !== []
                ? $methodTemplates
                : ($thisObj === null ? $classTemplates : []);

            if ($targetTemplates !== []) {
                $bindErr = self::applyExplicitTemplateBinds(
                    $pendingBind,
                    $effectiveFunction,
                    $thisObj,
                    $targetTemplates,
                    $allTemplates
                );
                if ($bindErr !== null && ! $suppressErrors) {
                    return $bindErr;
                }
            }
        }

        $selfVerifiedParams = [];

        if ($allTemplates !== [] && $paramsUseGenerics && ($contract['paramsNeedPreInference'] ?? true)) {
            $preInferErr = self::preInferGenericTemplates($contract['types'], $vars, $effectiveFunction, $thisObj, $allTemplates, $classTemplates, $selfVerifiedParams, $suppressErrors);
            if ($preInferErr !== null && ! $suppressErrors) {
                return $preInferErr;
            }
        }

        $boundTemplates = [];
        if ($allTemplates !== []) {
            $boundTemplates = ($thisObj !== null && ! $hasMethodTemplates)
                ? TemplateManager::getInstanceBindingsFast($thisObj)
                : ($classTemplates === []
                    ? (TemplateManager::$topCallFrame[$effectiveFunction] ?? [])
                    : TemplateManager::getBoundTemplates($effectiveFunction, $thisOrClass, $allTemplates));
        }
        $declaredTemplates = $allTemplates;

        $ignoredTemplates = $allTemplates !== [] ? array_fill_keys(array_keys($allTemplates), true) : [];
        $baseTypes = self::resolveBaseTypes($contract['types'], $effectiveFunction, $thisObj, $aliases, $paramsAreDynamic, $ignoredTemplates);

        return self::validateAllParameters(
            $contract['types'],
            $baseTypes,
            $vars,
            $effectiveFunction,
            $thisObj,
            $allTemplates,
            $aliases,
            $boundTemplates,
            $declaredTemplates,
            $registry,
            $classTemplates,
            $thisOrClass,
            $sensitiveParams,
            $hasMethodTemplates,
            $functionKind === self::KIND_CONSTRUCT,
            $contract['hasCrossReferencedBounds'] ?? true,
            $selfVerifiedParams,
            $contract['byRefInvariantParams'] ?? [],
            $suppressErrors
        );
    }

    /**
     * Binds and locks call-site `@template-bind` type arguments into the active call frame
     * and enforces declared template upper bounds.
     *
     * @param array{typeArgsString: string, file: string, namespace: string, caller: ?string, callerThis: ?object, target?: ?string} $pendingBind
     * @param array<string, TemplateTagValueNode> $targetTemplates
     * @param array<string, TemplateTagValueNode> $allTemplates
     */
    private static function applyExplicitTemplateBinds(
        array $pendingBind,
        string $effectiveFunction,
        ?object $thisObj,
        array $targetTemplates,
        array $allTemplates
    ): ?ErrorMessage {
        $explicitArgs = TemplateManager::resolvePendingTemplateBindArgs($pendingBind);
        if ($explicitArgs === []) {
            return null;
        }

        $templateList = array_values($targetTemplates);
        /** @var array<string, TypeNode> $appliedBindings */
        $appliedBindings = [];
        /** @var list<array{0: TemplateTagValueNode, 1: TypeNode}> $toCheckBounds */
        $toCheckBounds = [];

        foreach ($templateList as $idx => $templateTag) {
            if (\array_key_exists($idx, $explicitArgs)) {
                $argNode = $explicitArgs[$idx];
                if ($argNode === null) {
                    continue; // Explicit wildcard `*` — allow normal inference
                }
            } elseif ($templateTag->default !== null && ! TemplateManager::isUnspecializedDefault($templateTag)) {
                $argNode = $templateTag->default;
                if ($appliedBindings !== []) {
                    $argNode = TemplateSubstitutor::substitute($argNode, $appliedBindings);
                }
                $argNode = SpecialTypeResolver::resolve($argNode, $effectiveFunction, $thisObj);
            } else {
                continue;
            }

            $boundViolation = DocblockParser::findBoundViolation($argNode);
            if ($boundViolation !== null) {
                return $boundViolation->createError($effectiveFunction . '():');
            }

            $tName = $templateTag->name;
            TemplateManager::bindTemplate($effectiveFunction, null, $tName, $argNode);
            TemplateManager::lockCallTemplate($effectiveFunction, $tName);
            $appliedBindings[$tName] = $argNode;

            if ($templateTag->bound !== null) {
                $toCheckBounds[] = [$templateTag, $argNode];
            }
        }

        if ($toCheckBounds !== []) {
            $currentBindings = TemplateManager::getBoundTemplates($effectiveFunction, $thisObj, $allTemplates);

            foreach ($toCheckBounds as [$templateTag, $argNode]) {
                $boundNode = $templateTag->bound;
                if ($boundNode === null) {
                    continue;
                }

                if (
                    TemplateManager::isFBounded($templateTag, $effectiveFunction)
                    || DocblockParser::typeReferencesTemplate($boundNode, $allTemplates)
                ) {
                    $unboundTemplates = array_diff_key($allTemplates, $currentBindings);
                    if ($unboundTemplates !== [] && DocblockParser::typeReferencesTemplate($boundNode, $unboundTemplates)) {
                        continue;
                    }

                    $boundNode = TemplateSubstitutor::substitute($boundNode, $currentBindings);
                }

                $resolvedBound = SpecialTypeResolver::resolve($boundNode, $effectiveFunction, $thisObj);

                if (! TemplateManager::checkVariance($argNode, $resolvedBound, GenericTypeNode::VARIANCE_COVARIANT)) {
                    return ErrorFactory::createError(
                        $effectiveFunction . "(): Generic type argument {$argNode} does not satisfy upper bound {$resolvedBound} of template {$templateTag->name}"
                    );
                }
            }
        }

        return null;
    }

    private static function refineInferredTypeFromBound(mixed $val, TypeNode $bound, TypeNode $defaultInferred): TypeNode
    {
        if ($bound instanceof NullableTypeNode) {
            if ($val === null) {
                return new IdentifierTypeNode('null');
            }

            return self::refineInferredTypeFromBound($val, $bound->type, $defaultInferred);
        }

        if ($bound instanceof IdentifierTypeNode && strtolower($bound->name) === 'class-string') {
            if (\is_string($val) && ClassNameValidator::isValidClassString($val)) {
                return new \PHPStan\PhpDocParser\Ast\Type\ConstTypeNode(
                    new \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode(
                        ltrim($val, '\\'),
                        \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode::SINGLE_QUOTED
                    )
                );
            }

            return $defaultInferred;
        }

        if ($bound instanceof GenericTypeNode) {
            $base = strtolower((string) $bound->type);
            if ($base === 'class-string') {
                if (\is_string($val) && ClassNameValidator::isValidClassString($val)) {
                    return new \PHPStan\PhpDocParser\Ast\Type\ConstTypeNode(
                        new \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode(
                            ltrim($val, '\\'),
                            \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode::SINGLE_QUOTED
                        )
                    );
                }

                return $defaultInferred;
            }

            if ($base === 'key-of' || $base === 'value-of') {
                $expanded = TemplateManager::expandKeyOrValueOf($bound);
                if ($expanded !== null) {
                    return self::refineInferredTypeFromBound($val, $expanded, $defaultInferred);
                }
            }
        }

        if ($bound instanceof \PHPStan\PhpDocParser\Ast\Type\ConstTypeNode) {
            $expectedVal = match (true) {
                $bound->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode => $bound->constExpr->value,
                $bound->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode => (int) $bound->constExpr->value,
                $bound->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode => (float) $bound->constExpr->value,
                $bound->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode => true,
                $bound->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFalseNode => false,
                $bound->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode => null,
                $bound->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode
                    && $bound->constExpr->className !== ''
                    && strtolower($bound->constExpr->name) === 'class' => ltrim($bound->constExpr->className, '\\'),
                default => null,
            };

            if (
                ($bound->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode && $val === null)
                || ($expectedVal !== null && $val === $expectedVal)
            ) {
                return $bound;
            }
        }

        if ($bound instanceof UnionTypeNode) {
            foreach ($bound->types as $member) {
                $refined = self::refineInferredTypeFromBound($val, $member, $defaultInferred);
                if ($refined !== $defaultInferred) {
                    return $refined;
                }
            }
        }

        return $defaultInferred;
    }

    /**
     * Validates simple parameters when no generics/aliases are involved.
     *
     * @param array<string, TypeNode> $types
     * @param array<string, mixed> $vars
     * @param array<string, bool> $sensitiveParams
     * @param array<string, true>|null $paramConditionals
     * @param array<string, true> $byRefInvariantParams
     */
    public static function validateSimpleParams(
        array $types,
        array $vars,
        string $effectiveFunction,
        TypeValidatorRegistry $registry,
        array $sensitiveParams = [],
        ?array $paramConditionals = null,
        bool $filterUnconstrained = false,
        array $byRefInvariantParams = []
    ): ?ErrorMessage {
        $hasSensitive = $sensitiveParams !== [];
        $hasConditionals = $paramConditionals !== null && $paramConditionals !== [];

        foreach ($types as $paramName => $typeNode) {
            if (isset($vars[$paramName])) {
                $val = $vars[$paramName];
            } elseif (\array_key_exists($paramName, $vars)) {
                $val = null;
            } else {
                continue;
            }

            if ($hasConditionals && isset($paramConditionals[$paramName])) {
                $typeNode = ConditionalChecker::resolve($typeNode, $vars, [], $registry, $effectiveFunction);
                if (self::isUnconstrained($typeNode)) {
                    continue;
                }
            } elseif ($paramConditionals === null) {
                if (! ($typeNode instanceof IdentifierTypeNode) && ConditionalChecker::containsConditional($typeNode)) {
                    $typeNode = ConditionalChecker::resolve($typeNode, $vars, [], $registry, $effectiveFunction);
                    if (self::isUnconstrained($typeNode)) {
                        continue;
                    }
                } elseif ($filterUnconstrained && self::isUnconstrained($typeNode)) {
                    continue;
                }
            }

            // Inline fast-path for common scalar identifiers to bypass TypeValidatorRegistry dispatch and Improve performance
            if ($typeNode instanceof IdentifierTypeNode) {
                $ok = match ($typeNode->name) {
                    'int', 'integer' => \is_int($val),
                    'string' => \is_string($val),
                    'positive-int' => \is_int($val) && $val > 0,
                    'non-empty-string' => \is_string($val) && $val !== '',
                    'bool', 'boolean' => \is_bool($val),
                    'float', 'double' => \is_float($val) || \is_int($val),
                    'array-key' => \is_int($val) || \is_string($val),
                    'array' => \is_array($val),
                    'list' => \is_array($val) && ($val === [] || array_is_list($val)),
                    'non-empty-array' => \is_array($val) && \count($val) > 0,
                    'non-empty-list' => \is_array($val) && \count($val) > 0 && array_is_list($val),
                    'non-negative-int', 'unsigned-int' => \is_int($val) && $val >= 0,
                    'negative-int' => \is_int($val) && $val < 0,
                    'non-positive-int' => \is_int($val) && $val <= 0,
                    'non-zero-int' => \is_int($val) && $val !== 0,
                    'mixed' => true,
                    'null' => $val === null,
                    'true' => $val === true,
                    'false' => $val === false,
                    'scalar' => \is_scalar($val),
                    default => false,
                };

                if ($ok) {
                    continue;
                }
            }

            $isSensitive = $hasSensitive && ($sensitiveParams[$paramName] ?? false);
            if (isset($byRefInvariantParams[$paramName])) {
                $prevInvariant = TemplateManager::$forceInvariantBinding;
                TemplateManager::$forceInvariantBinding = true;

                try {
                    $err = $registry->validate($val, $typeNode, '', $isSensitive);
                } finally {
                    TemplateManager::$forceInvariantBinding = $prevInvariant;
                }
            } else {
                $err = $registry->validate($val, $typeNode, '', $isSensitive);
            }
            if ($err !== null) {
                return ErrorFactory::createError($effectiveFunction . '(): Argument $' . $paramName . $err->getMessage());
            }
        }

        return null;
    }

    /**
     * Prepares generic bindings: clears call bindings and resolves inherited templates.
     *
     * @param array<string, TemplateTagValueNode> $methodTemplates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function prepareGenericBindings(
        string $effectiveFunction,
        array $methodTemplates,
        ?object $thisObj,
        array $classTemplates,
        object|string|null $thisOrClass = null,
        ?string &$pushedFrameKey = null
    ): void {
        $hasTemplatesToClear = \count($methodTemplates) > 0 || ($thisObj === null && \count($classTemplates) > 0);

        if ($hasTemplatesToClear) {
            TemplateManager::clearCallBindings($effectiveFunction, [...$classTemplates, ...$methodTemplates], $thisObj);
            $pushedFrameKey = $effectiveFunction;
        }

        if (\count($classTemplates) > 0 && str_contains($effectiveFunction, '::')) {
            $declaringClass = explode('::', $effectiveFunction, 2)[0];
            if ($thisObj !== null && ! TemplateManager::hasInstanceBindings($thisObj)) {
                TemplateManager::resolveInheritedTemplates($thisObj, $declaringClass);
            } elseif ($thisObj === null) {
                $targetClass = \is_string($thisOrClass) && $thisOrClass !== '' ? $thisOrClass : $declaringClass;
                TemplateManager::getClassInheritedBindings($targetClass);
            }

            if ($thisObj !== null && ! str_ends_with(strtolower($effectiveFunction), '::__construct')) {
                TemplateManager::applyClassTemplateDefaults($thisObj, $classTemplates);
            }
        }
    }

    /**
     * Pre‑resolves and caches base types for each parameter using zero-allocation 2D lookup.
     *
     * @param array<string, TypeNode> $types
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     *
     * @return array<string, TypeNode>
     */
    /**
     * @param array<string, TypeNode> $types
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, true> $ignoredTemplates
     *
     * @return array<string, TypeNode>
     */
    private static function resolveBaseTypes(
        array $types,
        string $effectiveFunction,
        ?object $thisObj,
        array $aliases,
        bool $paramsAreDynamic = false,
        array $ignoredTemplates = []
    ): array {
        if (! $paramsAreDynamic && isset(self::$baseTypeCache[$effectiveFunction]) && \count(self::$baseTypeCache[$effectiveFunction]) === \count($types)) {
            return self::$baseTypeCache[$effectiveFunction];
        }

        $baseTypes = [];
        foreach ($types as $paramName => $typeNode) {
            if ($paramsAreDynamic && ! isset(self::$paramDynamicCache[$effectiveFunction][$paramName])) {
                $typeString = (string) $typeNode;
                self::$paramDynamicCache[$effectiveFunction][$paramName] =
                    str_contains($typeString, 'static') || str_contains($typeString, '$this');
            }

            $isParamDynamic = $paramsAreDynamic && (self::$paramDynamicCache[$effectiveFunction][$paramName] ?? false);

            if (! $isParamDynamic && isset(self::$baseTypeCache[$effectiveFunction][$paramName])) {
                $baseTypes[$paramName] = self::$baseTypeCache[$effectiveFunction][$paramName];

                continue;
            }

            if ($typeNode instanceof IdentifierTypeNode && isset($aliases[$typeNode->name])) {
                $aliasEntry = $aliases[$typeNode->name];
                $typeNode = $aliasEntry instanceof GenericTypeAlias
                    ? DocblockParser::substituteAliases($typeNode, $aliases)
                    : $aliasEntry;
            }

            $resolved = SpecialTypeResolver::resolve($typeNode, $effectiveFunction, $thisObj, $ignoredTemplates);

            if (! $isParamDynamic) {
                self::$baseTypeCache[$effectiveFunction][$paramName] = $resolved;
            }

            $baseTypes[$paramName] = $resolved;
        }

        return $baseTypes;
    }

    /**
     * Validates all parameters against their resolved base types.
     *
     * @param array<string, TypeNode> $contractTypes
     * @param array<string, TypeNode> $baseTypes
     * @param array<string, mixed> $vars
     * @param array<string, TemplateTagValueNode> $allTemplates
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, TemplateTagValueNode> $classTemplates
     * @param array<string, bool> $sensitiveParams
     * @param array<string, true> $selfVerifiedParams
     * @param array<string, true> $byRefInvariantParams
     */
    private static function validateAllParameters(
        array $contractTypes,
        array $baseTypes,
        array $vars,
        string $effectiveFunction,
        ?object $thisObj,
        array $allTemplates,
        array $aliases,
        array $boundTemplates,
        array $declaredTemplates,
        TypeValidatorRegistry $registry,
        array $classTemplates,
        object|string|null $thisOrClass = null,
        array $sensitiveParams = [],
        bool $hasMethodTemplates = false,
        bool $isConstructor = false,
        bool $hasCrossReferencedBounds = true,
        array $selfVerifiedParams = [],
        array $byRefInvariantParams = [],
        bool $suppressErrors = false
    ): ?ErrorMessage {
        $templateCount = \count($allTemplates);
        $hasClassTemplates = \count($classTemplates) > 0;
        $isFirstParam = true;

        foreach ($contractTypes as $paramName => $_) {
            if (! isset($vars[$paramName]) && ! \array_key_exists($paramName, $vars)) {
                continue;
            }

            if (isset($selfVerifiedParams[$paramName])) {
                continue;
            }

            if ($suppressErrors) {
                $baseType = $baseTypes[$paramName];
                $val = $vars[$paramName];
                if (
                    ! DocblockParser::typeReferencesTemplate($baseType, $allTemplates)
                    && ! (\is_object($val) && $baseType instanceof GenericTypeNode)
                ) {
                    continue;
                }
            }

            if ($isFirstParam) {
                $currentBoundTemplates = $boundTemplates;
                $isFirstParam = false;
            } elseif ($templateCount > 0) {
                if ($thisObj !== null && ! $hasMethodTemplates && ! $isConstructor) {
                    $currentBoundTemplates = TemplateManager::getInstanceBindingsFast($thisObj);
                } elseif ($thisObj !== null && ! $hasClassTemplates) {
                    $currentBoundTemplates = TemplateManager::$topCallFrame[$effectiveFunction] ?? [];
                } else {
                    $currentBoundTemplates = TemplateManager::getBoundTemplates($effectiveFunction, $thisOrClass, $allTemplates);
                }
            } else {
                $currentBoundTemplates = $boundTemplates;
            }

            $isSensitive = $sensitiveParams[$paramName] ?? false;

            $err = self::validateSingleParam(
                $paramName,
                $baseTypes[$paramName],
                $vars[$paramName],
                $effectiveFunction,
                $thisObj,
                $allTemplates,
                $aliases,
                $currentBoundTemplates,
                $declaredTemplates,
                $registry,
                $classTemplates,
                $vars,
                $thisOrClass,
                $isSensitive,
                isset($byRefInvariantParams[$paramName])
            );

            if ($err !== null && ! $suppressErrors) {
                return $err;
            }
        }

        if (! $suppressErrors && $hasCrossReferencedBounds && $templateCount > 0) {
            return self::validateCrossReferencedTemplateBounds(
                $contractTypes,
                $baseTypes,
                $vars,
                $effectiveFunction,
                $thisObj,
                $allTemplates,
                $registry,
                $thisOrClass,
                $sensitiveParams
            );
        }

        return null;
    }

    /**
     * Resolves the actual runtime class name vs trait name with O(1) 2D memoization.
     */
    public static function resolveEffectiveFunction(string $function, object|string|null $thisOrClass, ?object $thisObj = null): string
    {
        if ($thisOrClass === null) {
            return $function;
        }

        $actualClassName = \is_object($thisOrClass) ? $thisOrClass::class : $thisOrClass;

        if ($actualClassName === '') {
            return $function;
        }

        if (isset(self::$effectiveFunctionCache[$actualClassName][$function])) {
            return self::$effectiveFunctionCache[$actualClassName][$function];
        }

        if (! str_contains($function, '::')) {
            return self::$effectiveFunctionCache[$actualClassName][$function] = $function;
        }

        $traitAliases = HierarchyResolver::getTraitAliases($actualClassName);

        if ($traitAliases === [] && str_starts_with($function, $actualClassName . '::')) {
            return self::$effectiveFunctionCache[$actualClassName][$function] = $function;
        }

        [$classOrTrait, $methodName] = explode('::', $function, 2);

        $effectiveFunction = ($actualClassName !== $classOrTrait)
            ? $actualClassName . '::' . $methodName
            : $function;

        if ($traitAliases !== []) {
            $normalizedFunction = ltrim($function, '\\');
            $isTargetOfAlias = false;

            foreach ($traitAliases as $originalTarget) {
                if (strcasecmp(ltrim($originalTarget, '\\'), $normalizedFunction) === 0) {
                    $isTargetOfAlias = true;

                    break;
                }
            }

            if ($isTargetOfAlias) {
                $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8);
                for ($i = 1, $count = \count($trace); $i < $count; $i++) {
                    $frame = $trace[$i];
                    $frameClass = $frame['class'] ?? '';
                    if ($frameClass !== '' && str_starts_with($frameClass, 'TypePHP\\Internal\\')) {
                        continue;
                    }

                    $frameFunc = $frame['function'];
                    if (
                        $frameClass !== ''
                        && (
                            $frameClass === $actualClassName
                            || $frameClass === $classOrTrait
                            || is_a($actualClassName, $frameClass, true)
                        )
                        && isset($traitAliases[$frameFunc])
                        && strcasecmp(ltrim($traitAliases[$frameFunc], '\\'), $normalizedFunction) === 0
                    ) {
                        return $actualClassName . '::' . $frameFunc;
                    }

                    break;
                }

                return $effectiveFunction;
            }
        }

        return self::$effectiveFunctionCache[$actualClassName][$function] = $effectiveFunction;
    }

    /**
     * Intercepts and delegates dynamic @method calls routed via __call and __callStatic.
     *
     * @param array<string, mixed> $vars
     */
    private static function handleMagicCall(
        string $effectiveFunction,
        array $vars,
        ?object $thisObj,
        TypeValidatorRegistry $registry,
        ?string &$pushedFrameKey = null
    ): ?ErrorMessage {
        if (! Config::isMagicMethodsEnabled()) {
            return null;
        }

        if (! str_ends_with($effectiveFunction, '::__call') && ! str_ends_with($effectiveFunction, '::__callStatic')) {
            return null;
        }

        $magicMethodName = array_values($vars)[0] ?? null;
        $magicArgs = array_values($vars)[1] ?? [];

        if (! \is_string($magicMethodName) || ! \is_array($magicArgs)) {
            return null;
        }

        $className = explode('::', $effectiveFunction, 2)[0];
        $magicContract = DocblockParser::parseMagicMethod($className, $magicMethodName);

        if ($magicContract === null) {
            return null;
        }

        $magicFunction = $className . '::' . $magicMethodName;

        if ($thisObj === null && $magicContract['templates'] !== []) {
            TemplateManager::pushCallFrame($magicFunction, null);
            $pushedFrameKey = $magicFunction;
        }

        return self::validateMagicArguments($magicContract, $magicArgs, $magicFunction, $thisObj, $registry);
    }

    /**
     * Pre-infers generic template parameters from closure typehints, array arguments, shapes, and generic object arguments.
     *
     * @param array<string, TypeNode> $types
     * @param array<string, mixed> $vars
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     * @param array<string, true> $selfVerifiedParams
     */
    private static function preInferGenericTemplates(
        array $types,
        array $vars,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = [],
        array &$selfVerifiedParams = [],
        bool $suppressErrors = false
    ): ?ErrorMessage {
        if ($types === []) {
            return null;
        }

        $mask = self::$preInferMaskCache[$effectiveFunction] ??= self::computePreInferMask($types);

        if (($mask & 1) !== 0) {
            foreach ($vars as $v) {
                if ($v instanceof \Closure) {
                    $err = self::inferTemplatesFromClosures($types, $vars, $effectiveFunction, $thisObj, $templates, $classTemplates);
                    if ($err !== null && ! $suppressErrors) {
                        return $err;
                    }

                    break;
                }
            }
        }

        if (($mask & 2) !== 0) {
            self::inferTemplatesFromArrays($types, $vars, $effectiveFunction, $thisObj, $templates, $classTemplates, $selfVerifiedParams);
        }

        if (($mask & 4) !== 0) {
            self::inferTemplatesFromShapes($types, $vars, $effectiveFunction, $thisObj, $templates, $classTemplates);
        }

        if (($mask & 8) !== 0) {
            self::inferTemplatesFromGenericObjects($types, $vars, $effectiveFunction, $thisObj, $templates, $classTemplates);
        }

        return null;
    }

    /**
     * @param array<string, TypeNode> $types
     */
    private static function computePreInferMask(array $types): int
    {
        $mask = 0;

        foreach ($types as $tNode) {
            $mask |= self::computeTypePreInferMask($tNode);
            if ($mask === 15) {
                break;
            }
        }

        return $mask;
    }

    private static function computeTypePreInferMask(TypeNode $node): int
    {
        while ($node instanceof NullableTypeNode || $node instanceof BoundedAliasTypeNode) {
            $node = $node instanceof BoundedAliasTypeNode ? $node->inner : $node->type;
        }

        if ($node instanceof CallableTypeNode) {
            return 1;
        }

        if ($node instanceof ArrayShapeNode || $node instanceof ObjectShapeNode) {
            return 4;
        }

        if ($node instanceof ArrayTypeNode) {
            $inner = $node->type;
            if ($inner instanceof ArrayShapeNode || $inner instanceof ObjectShapeNode) {
                return 2 | 4;
            }

            return $inner instanceof IdentifierTypeNode ? 0 : 8;
        }

        if ($node instanceof GenericTypeNode) {
            $base = strtolower((string) $node->type);
            if (isset(self::COLLECTION_TYPES[$base])) {
                $m = isset(self::TRAVERSABLE_OBJECT_TYPES[$base]) ? (2 | 8) : 2;
                foreach ($node->genericTypes as $gt) {
                    if ($gt instanceof ArrayShapeNode || $gt instanceof ObjectShapeNode) {
                        $m |= 4;
                    } elseif (! ($gt instanceof IdentifierTypeNode)) {
                        $m |= 8;
                    }
                }

                return $m;
            }

            return 8;
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            $m = 0;
            foreach ($node->types as $sub) {
                $m |= self::computeTypePreInferMask($sub);
            }

            return $m;
        }

        return 0;
    }

    /**
     * Infers generic template parameters from closure parameter typehints and return types.
     *
     * @param array<string, TypeNode> $types
     * @param array<string, mixed> $vars
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferTemplatesFromClosures(
        array $types,
        array $vars,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): ?ErrorMessage {
        $callableNodes = self::callableNodesFor($effectiveFunction, $types);
        if (\count($callableNodes) === 0) {
            return null;
        }

        foreach ($callableNodes as $cParamName => $cTypeNode) {
            if (! isset($vars[$cParamName]) || ! ($vars[$cParamName] instanceof \Closure)) {
                continue;
            }

            try {
                $closureObj = $vars[$cParamName];
                $wrappedCallableNode = CallableWrapper::getWrappedCallableTypeNode($closureObj);
                $refClosure = new \ReflectionFunction($closureObj);
                $closureParams = $refClosure->getParameters();

                foreach ($cTypeNode->parameters as $idx => $pNode) {
                    if ($pNode->type instanceof IdentifierTypeNode && isset($templates[(string) $pNode->type]) && isset($closureParams[$idx])) {
                        $tName = (string) $pNode->type;
                        $isClassLevel = ! TemplateManager::isMethodTemplate($effectiveFunction, $tName) && isset($classTemplates[$tName]);
                        $targetObj = $isClassLevel ? $thisObj : null;

                        $inferredCandidate = self::extractTypeFromClosureParameter($closureParams[$idx]);

                        if ($inferredCandidate !== null) {
                            if ($targetObj !== null) {
                                $existingType = TemplateManager::getInstanceBoundTypeFast($targetObj, $tName);
                                if ($existingType !== null) {
                                    $canRefine = TemplateManager::isFallbackBound($targetObj, $tName)
                                        || TemplateManager::isUnspecializedType($existingType);

                                    if ($canRefine) {
                                        if (
                                            TemplateManager::checkVariance($existingType, $inferredCandidate, GenericTypeNode::VARIANCE_COVARIANT)
                                            || ! TemplateManager::checkVariance($inferredCandidate, $existingType, GenericTypeNode::VARIANCE_COVARIANT)
                                        ) {
                                            continue;
                                        }
                                    } else {
                                        if (! TemplateManager::checkVariance($existingType, $inferredCandidate, GenericTypeNode::VARIANCE_COVARIANT)) {
                                            $cParamLabel = $closureParams[$idx]->getName();

                                            return ErrorFactory::createError(
                                                $effectiveFunction . '(): Argument $' . $cParamName . ' callback parameter $' . $cParamLabel . ' must be ' . $existingType . ' (or supertype), ' . $inferredCandidate . ' given'
                                            );
                                        }

                                        continue;
                                    }
                                }
                            } elseif (TemplateManager::isBound($effectiveFunction, null, $tName)) {
                                continue;
                            }

                            $templateTag = $templates[$tName];
                            $satisfiesBound = true;

                            if ($templateTag->bound !== null) {
                                $resolvedBound = SpecialTypeResolver::resolve($templateTag->bound, $effectiveFunction, $thisObj);
                                $satisfiesBound = TemplateManager::checkVariance($inferredCandidate, $resolvedBound, GenericTypeNode::VARIANCE_COVARIANT);
                            }

                            if ($satisfiesBound) {
                                TemplateManager::bindTemplate($effectiveFunction, $targetObj, $tName, $inferredCandidate);
                            }
                        }
                    }
                }

                self::inferClosureReturnTemplate(
                    $cTypeNode->returnType,
                    $refClosure,
                    $effectiveFunction,
                    $thisObj,
                    $templates,
                    $classTemplates,
                    $wrappedCallableNode
                );
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
                // Silently ignore reflection errors
            }
        }

        return null;
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferClosureReturnTemplate(
        TypeNode $returnTypeNode,
        \ReflectionFunction $refClosure,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates,
        ?CallableTypeNode $wrappedCallableNode = null
    ): void {
        $templateName = null;
        $unwrapNullable = false;
        $unwrapIterableElement = false;

        if ($returnTypeNode instanceof IdentifierTypeNode && isset($templates[$returnTypeNode->name])) {
            $templateName = $returnTypeNode->name;
        } elseif ($returnTypeNode instanceof NullableTypeNode && $returnTypeNode->type instanceof IdentifierTypeNode && isset($templates[$returnTypeNode->type->name])) {
            $templateName = $returnTypeNode->type->name;
            $unwrapNullable = true;
        } elseif ($returnTypeNode instanceof UnionTypeNode) {
            $foundTemplate = null;
            $hasNull = false;
            foreach ($returnTypeNode->types as $member) {
                if ($member instanceof IdentifierTypeNode) {
                    if (strtolower($member->name) === 'null') {
                        $hasNull = true;
                    } elseif (isset($templates[$member->name])) {
                        $foundTemplate = $member->name;
                    }
                }
            }
            if ($foundTemplate !== null && $hasNull && \count($returnTypeNode->types) === 2) {
                $templateName = $foundTemplate;
                $unwrapNullable = true;
            }
        } elseif ($returnTypeNode instanceof ArrayTypeNode && $returnTypeNode->type instanceof IdentifierTypeNode && isset($templates[$returnTypeNode->type->name])) {
            $templateName = $returnTypeNode->type->name;
            $unwrapIterableElement = true;
        } elseif ($returnTypeNode instanceof GenericTypeNode) {
            $base = strtolower(ltrim((string) $returnTypeNode->type, '\\'));
            if (isset(self::COLLECTION_TYPES[$base]) || isset(self::TRAVERSABLE_OBJECT_TYPES[$base])) {
                $elemNode = $returnTypeNode->genericTypes[1] ?? $returnTypeNode->genericTypes[0] ?? null;
                if ($elemNode instanceof IdentifierTypeNode && isset($templates[$elemNode->name])) {
                    $templateName = $elemNode->name;
                    $unwrapIterableElement = true;
                }
            }
        }

        if ($templateName === null) {
            return;
        }

        $isClassLevel = ! TemplateManager::isMethodTemplate($effectiveFunction, $templateName) && isset($classTemplates[$templateName]);
        $targetObj = $isClassLevel ? $thisObj : null;

        if (TemplateManager::isBound($effectiveFunction, $targetObj, $templateName)) {
            return;
        }

        $templateTag = $templates[$templateName];
        $inferred = null;

        if ($wrappedCallableNode !== null) {
            $wrappedRet = $wrappedCallableNode->returnType;
            if (! ($wrappedRet instanceof IdentifierTypeNode && \in_array(strtolower($wrappedRet->name), ['mixed', 'void', 'never'], true))) {
                $inferred = $wrappedRet;
            }
        }

        if ($inferred === null) {
            $closureDoc = $refClosure->getDocComment();
            if ($closureDoc !== false && str_contains($closureDoc, '@return')) {
                $returnTag = DocblockExtractor::getReturnTag(DocblockExtractor::parseDocString($closureDoc));
                if ($returnTag !== null) {
                    $cFile = $refClosure->getFileName();
                    $inferred = ($cFile !== false && $cFile !== '')
                        ? SpecialTypeResolver::resolveForFile($returnTag->type, $cFile)
                        : $returnTag->type;
                }
            }
        }

        if ($inferred === null && $refClosure->hasReturnType()) {
            $inferred = self::extractTypeFromReflectionType($refClosure->getReturnType());
        }

        if ($inferred !== null && $unwrapIterableElement) {
            $inferred = self::extractIterableElementTypeNode($inferred);
        }

        if ($inferred === null) {
            if ($templateTag->default !== null) {
                $fallback = $templateTag->bound !== null
                    ? SpecialTypeResolver::resolve($templateTag->bound, $effectiveFunction, $thisObj)
                    : new IdentifierTypeNode('mixed');
                TemplateManager::bindTemplate($effectiveFunction, $targetObj, $templateName, $fallback);
            }

            return;
        }

        if ($unwrapNullable && $inferred instanceof NullableTypeNode) {
            $inferred = $inferred->type;
        }

        $satisfiesBound = true;

        if ($templateTag->bound !== null) {
            $resolvedBound = SpecialTypeResolver::resolve($templateTag->bound, $effectiveFunction, $thisObj);
            $satisfiesBound = TemplateManager::checkVariance($inferred, $resolvedBound, GenericTypeNode::VARIANCE_COVARIANT);
        }

        if ($satisfiesBound) {
            TemplateManager::bindTemplate($effectiveFunction, $targetObj, $templateName, $inferred);
        }
    }

    private static function extractIterableElementTypeNode(TypeNode $node): ?TypeNode
    {
        while ($node instanceof NullableTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof ArrayTypeNode) {
            return $node->type;
        }

        if ($node instanceof GenericTypeNode) {
            $base = strtolower(ltrim((string) $node->type, '\\'));
            if (isset(self::COLLECTION_TYPES[$base]) || isset(self::TRAVERSABLE_OBJECT_TYPES[$base])) {
                return $node->genericTypes[1] ?? $node->genericTypes[0] ?? null;
            }
        }

        return null;
    }

    /**
     * Extracts an inferred TypeNode from a ReflectionType object, ignoring unconstrained types.
     */
    private static function extractTypeFromReflectionType(?\ReflectionType $type): ?TypeNode
    {
        if ($type === null) {
            return null;
        }

        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            if ($name === 'mixed' || $name === 'void' || $name === 'never') {
                return null;
            }

            if (SpecialTypeResolver::isBuiltInTypeKeyword($name) || class_exists($name) || interface_exists($name)) {
                $node = new IdentifierTypeNode($name);

                return $type->allowsNull() && $name !== 'null' ? new NullableTypeNode($node) : $node;
            }
        } elseif ($type instanceof \ReflectionUnionType) {
            $members = [];
            foreach ($type->getTypes() as $subType) {
                $extracted = self::extractTypeFromReflectionType($subType);
                if ($extracted !== null) {
                    $members[] = $extracted;
                }
            }
            if ($members !== []) {
                return \count($members) === 1 ? $members[0] : new UnionTypeNode($members);
            }
        } elseif ($type instanceof \ReflectionIntersectionType) {
            $members = [];
            foreach ($type->getTypes() as $subType) {
                $extracted = self::extractTypeFromReflectionType($subType);
                if ($extracted !== null) {
                    $members[] = $extracted;
                }
            }
            if ($members !== []) {
                return \count($members) === 1 ? $members[0] : new IntersectionTypeNode($members);
            }
        }

        return null;
    }

    /**
     * Returns the callable parameter nodes of a contract, memoized per function.
     *
     * @param array<string, TypeNode> $types
     *
     * @return array<string, CallableTypeNode>
     */
    private static function callableNodesFor(string $effectiveFunction, array $types): array
    {
        return self::$callableNodesCache[$effectiveFunction] ??= self::extractCallableNodes($types);
    }

    /**
     * @param array<string, TypeNode> $types
     *
     * @return array<string, CallableTypeNode>
     */
    private static function extractCallableNodes(array $types): array
    {
        $callableNodes = [];
        foreach ($types as $paramName => $tNode) {
            while ($tNode instanceof NullableTypeNode || $tNode instanceof BoundedAliasTypeNode) {
                $tNode = $tNode instanceof BoundedAliasTypeNode ? $tNode->inner : $tNode->type;
            }

            if ($tNode instanceof CallableTypeNode) {
                $callableNodes[$paramName] = $tNode;
            } elseif ($tNode instanceof UnionTypeNode) {
                foreach ($tNode->types as $subT) {
                    if ($subT instanceof CallableTypeNode) {
                        $callableNodes[$paramName] = $subT;

                        break;
                    }
                }
            }
        }

        return $callableNodes;
    }

    /**
     * Re-validates template upper bounds that reference templates (F-bounds and cross-template bounds) once all parameters have been bound.
     *
     * @param array<string, TypeNode> $contractTypes
     * @param array<string, TypeNode> $baseTypes
     * @param array<string, mixed> $vars
     * @param array<string, TemplateTagValueNode> $allTemplates
     * @param array<string, bool> $sensitiveParams
     */
    private static function validateCrossReferencedTemplateBounds(
        array $contractTypes,
        array $baseTypes,
        array $vars,
        string $effectiveFunction,
        ?object $thisObj,
        array $allTemplates,
        TypeValidatorRegistry $registry,
        object|string|null $thisOrClass = null,
        array $sensitiveParams = []
    ): ?ErrorMessage {
        $finalBoundTemplates = TemplateManager::getBoundTemplates($effectiveFunction, $thisOrClass, $allTemplates);
        if (\count($finalBoundTemplates) === 0) {
            return null;
        }

        foreach ($allTemplates as $tName => $templateNode) {
            if ($templateNode->bound === null || ! isset($finalBoundTemplates[$tName])) {
                continue;
            }

            if (! DocblockParser::typeReferencesTemplate($templateNode->bound, $allTemplates)) {
                continue;
            }

            $substitutedBound = TemplateSubstitutor::substitute($templateNode->bound, $finalBoundTemplates);
            $resolvedBound = SpecialTypeResolver::resolve($substitutedBound, $effectiveFunction, $thisObj);

            foreach ($contractTypes as $paramName => $_) {
                if (! isset($vars[$paramName]) && ! \array_key_exists($paramName, $vars)) {
                    continue;
                }

                $baseType = $baseTypes[$paramName];
                $val = $vars[$paramName];
                $isSensitive = $sensitiveParams[$paramName] ?? false;

                if ($baseType instanceof GenericTypeNode && self::isClassStringTemplate($baseType, [$tName => $templateNode])) {
                    if (\is_string($val) && ! self::checkClassStringSatisfiesBound($val, $resolvedBound)) {
                        $redact = $isSensitive || Config::isRedactValuesEnabled();
                        $boundDisplay = (string) $resolvedBound;
                        $displayVal = $redact ? 'string given' : "'" . $val . "' given";

                        return ErrorFactory::createError($effectiveFunction . '(): Argument $' . $paramName . ' (class-string<' . $tName . '>) must be a class-string of ' . $boundDisplay . ', ' . $displayVal);
                    }
                } elseif (self::getTemplateName($baseType, [$tName => $templateNode]) === $tName) {
                    $sampleVal = ($baseType instanceof ArrayTypeNode && \is_array($val)) ? ($val[0] ?? null) : $val;
                    if ($sampleVal !== null) {
                        $err = $registry->validate($sampleVal, $resolvedBound, $effectiveFunction . '(): Argument $' . $paramName . ' (template ' . $tName . ')', $isSensitive);
                        if ($err !== null) {
                            return $err;
                        }
                    }
                }
            }

            if (! TemplateManager::checkVariance($finalBoundTemplates[$tName], $resolvedBound, GenericTypeNode::VARIANCE_COVARIANT)) {
                return ErrorFactory::createError(
                    $effectiveFunction . "(): Generic type argument {$finalBoundTemplates[$tName]} does not satisfy upper bound {$resolvedBound} of template {$tName}"
                );
            }
        }

        return null;
    }

    /**
     * Extracts an inferred TypeNode from a closure parameter, ignoring `mixed`.
     */
    private static function extractTypeFromClosureParameter(\ReflectionParameter $closureParam): ?TypeNode
    {
        if (! $closureParam->hasType()) {
            return null;
        }

        $cType = $closureParam->getType();
        if ($cType instanceof \ReflectionNamedType) {
            $cTypeName = $cType->getName();
            if ($cTypeName !== 'mixed' && (SpecialTypeResolver::isBuiltInTypeKeyword($cTypeName) || class_exists($cTypeName) || interface_exists($cTypeName))) {
                $node = new IdentifierTypeNode($cTypeName);

                return $cType->allowsNull() && $cTypeName !== 'null' ? new NullableTypeNode($node) : $node;
            }
        } elseif ($cType instanceof \ReflectionUnionType) {
            $unionSubTypes = [];
            foreach ($cType->getTypes() as $subNamedType) {
                if ($subNamedType instanceof \ReflectionNamedType) {
                    $subName = $subNamedType->getName();
                    if ($subName !== 'mixed' && (SpecialTypeResolver::isBuiltInTypeKeyword($subName) || class_exists($subName) || interface_exists($subName))) {
                        $unionSubTypes[] = new IdentifierTypeNode($subName);
                    }
                }
            }
            if (\count($unionSubTypes) > 0) {
                return \count($unionSubTypes) === 1 ? $unionSubTypes[0] : new UnionTypeNode($unionSubTypes);
            }
        }

        return null;
    }

    /**
     * Infers generic template parameters from array arguments.
     *
     * @param array<string, TypeNode> $types
     * @param array<string, mixed> $vars
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     * @param array<string, true> $selfVerifiedParams
     */
    private static function inferTemplatesFromArrays(
        array $types,
        array $vars,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = [],
        array &$selfVerifiedParams = []
    ): void {
        foreach ($types as $paramName => $typeNode) {
            if (! isset($vars[$paramName]) || ! \is_array($vars[$paramName]) || \count($vars[$paramName]) === 0) {
                continue;
            }

            if (self::inferArrayTemplatesFromAllElements($typeNode, $vars[$paramName], $effectiveFunction, $thisObj, $templates, $classTemplates, true)) {
                $selfVerifiedParams[$paramName] = true;
            }
        }
    }

    /**
     * Infers generic template parameters from array and object shapes.
     *
     * @param array<string, TypeNode> $types
     * @param array<string, mixed> $vars
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferTemplatesFromShapes(
        array $types,
        array $vars,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): void {
        foreach ($types as $paramName => $typeNode) {
            if (isset($vars[$paramName]) && (\is_array($vars[$paramName]) || \is_object($vars[$paramName]))) {
                self::inferShapeNodeTemplates($typeNode, $vars[$paramName], $effectiveFunction, $thisObj, $templates, $classTemplates);
            }
        }
    }

    public static function detectFunctionKind(string $effectiveFunction): int
    {
        if (! str_contains($effectiveFunction, '::__')) {
            return self::KIND_NORMAL;
        }

        if (str_ends_with($effectiveFunction, '::__construct')) {
            return self::KIND_CONSTRUCT;
        }

        if (str_ends_with($effectiveFunction, '::__call') || str_ends_with($effectiveFunction, '::__callStatic')) {
            return self::KIND_MAGIC_CALL;
        }

        if (str_ends_with($effectiveFunction, '::__get')) {
            return self::KIND_MAGIC_GET;
        }

        return self::KIND_NORMAL;
    }

    /**
     * Traverses shape nodes (including within intersections/unions) and inspects properties or keys.
     *
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferShapeNodeTemplates(
        TypeNode $typeNode,
        mixed $value,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): void {
        while ($typeNode instanceof NullableTypeNode || $typeNode instanceof BoundedAliasTypeNode) {
            $typeNode = $typeNode instanceof BoundedAliasTypeNode ? $typeNode->inner : $typeNode->type;
        }

        if ($typeNode instanceof IntersectionTypeNode || $typeNode instanceof UnionTypeNode) {
            foreach ($typeNode->types as $subType) {
                self::inferShapeNodeTemplates($subType, $value, $effectiveFunction, $thisObj, $templates, $classTemplates);
            }

            return;
        }

        if ($typeNode instanceof ObjectShapeNode && \is_object($value)) {
            foreach ($typeNode->items as $item) {
                $prop = $item->keyName instanceof IdentifierTypeNode ? $item->keyName->name : (string) $item->keyName;

                // @phpstan-ignore property.dynamicName
                if (isset($value->$prop) || property_exists($value, $prop)) {
                    // @phpstan-ignore property.dynamicName
                    $propVal = $value->$prop;
                    self::inferTemplateFromTypeAndValue($item->valueType, $propVal, $effectiveFunction, $thisObj, $templates, $classTemplates);
                }
            }

            return;
        }

        if ($typeNode instanceof ArrayShapeNode && \is_array($value)) {
            $nextIdx = 0;
            foreach ($typeNode->items as $item) {
                $key = match (true) {
                    $item->keyName instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode => $item->keyName->value,
                    $item->keyName instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode => (int) $item->keyName->value,
                    $item->keyName instanceof IdentifierTypeNode => $item->keyName->name,
                    $item->keyName !== null => (string) $item->keyName,
                    default => $nextIdx,
                };

                if (\is_int($key)) {
                    $nextIdx = max($nextIdx, $key + 1);
                }

                if (\array_key_exists($key, $value)) {
                    self::inferTemplateFromTypeAndValue($item->valueType, $value[$key], $effectiveFunction, $thisObj, $templates, $classTemplates);
                }
            }

            if ($typeNode->unsealedType !== null) {
                $unsealed = $typeNode->unsealedType;
                foreach ($value as $k => $v) {
                    self::inferTemplateFromTypeAndValue($unsealed->valueType, $v, $effectiveFunction, $thisObj, $templates, $classTemplates);
                    if ($unsealed->keyType !== null) {
                        self::inferTemplateFromTypeAndValue($unsealed->keyType, $k, $effectiveFunction, $thisObj, $templates, $classTemplates);
                    }
                }
            }
        }
    }

    /**
     * Unified type-value dispatcher: resolves any field type (bare template, generic collection, object, nested shape).
     *
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferTemplateFromTypeAndValue(
        TypeNode $typeNode,
        mixed $value,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): void {
        while ($typeNode instanceof NullableTypeNode || $typeNode instanceof BoundedAliasTypeNode) {
            $typeNode = $typeNode instanceof BoundedAliasTypeNode ? $typeNode->inner : $typeNode->type;
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            if (isset($templates[$typeNode->name])) {
                $inferred = TemplateManager::inferTypeFromValue($value);
                self::bindTemplateIfUnbound($typeNode->name, $inferred, $effectiveFunction, $thisObj, $templates);
            }

            return;
        }

        if ($typeNode instanceof ArrayShapeNode || $typeNode instanceof ObjectShapeNode || $typeNode instanceof IntersectionTypeNode) {
            self::inferShapeNodeTemplates($typeNode, $value, $effectiveFunction, $thisObj, $templates, $classTemplates);

            return;
        }

        if ($typeNode instanceof GenericTypeNode) {
            $baseType = strtolower((string) $typeNode->type);
            if (isset(self::ITERABLE_TYPES[$baseType]) && \is_array($value)) {
                self::inferArrayTemplatesFromAllElements($typeNode, $value, $effectiveFunction, $thisObj, $templates);
            } elseif (\is_object($value)) {
                self::inferGenericObjectNode($typeNode, $value, $effectiveFunction, $thisObj, $templates, $classTemplates);
            }

            return;
        }

        if ($typeNode instanceof ArrayTypeNode && \is_array($value)) {
            self::inferArrayTemplatesFromAllElements($typeNode, $value, $effectiveFunction, $thisObj, $templates);
        }
    }

    /**
     * Extracts and unifies template parameters across all elements of an array argument.
     * Uses Beartype O(1) hybrid random sampling on arrays > 128 items when hybrid mode is active.
     * Returns true when a top-level array<...>/iterable<...> parameter was fully self-verified during inference.
     *
     * @param array<mixed> $arrVal
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferArrayTemplatesFromAllElements(
        TypeNode $typeNode,
        array $arrVal,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = [],
        bool $canSelfVerify = false
    ): bool {
        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof BoundedAliasTypeNode) {
            return self::inferArrayTemplatesFromAllElements($typeNode->inner, $arrVal, $effectiveFunction, $thisObj, $templates, $classTemplates, false);
        }

        if ($typeNode instanceof UnionTypeNode || $typeNode instanceof IntersectionTypeNode) {
            foreach ($typeNode->types as $subType) {
                self::inferArrayTemplatesFromAllElements($subType, $arrVal, $effectiveFunction, $thisObj, $templates, $classTemplates, false);
            }

            return false;
        }

        if ($typeNode instanceof ArrayTypeNode && ($typeNode->type instanceof ArrayShapeNode || $typeNode->type instanceof ObjectShapeNode)) {
            $sampleItems = self::getSampleArraySlice($arrVal);
            self::inferShapeTemplatesFromArraySamples($typeNode->type, $sampleItems, $effectiveFunction, $thisObj, $templates, $classTemplates);

            return false;
        }

        if ($typeNode instanceof GenericTypeNode) {
            $baseType = strtolower((string) $typeNode->type);
            if (! isset(self::ITERABLE_TYPES[$baseType])) {
                return false;
            }

            $genericCount = \count($typeNode->genericTypes);
            $isPlainArrayOrIterable = $canSelfVerify && ($baseType === 'array' || $baseType === 'iterable');

            if ($genericCount === 1 && $typeNode->genericTypes[0] instanceof IdentifierTypeNode) {
                $tName = $typeNode->genericTypes[0]->name;
                if (! isset($templates[$tName])) {
                    return false;
                }

                $targetObj = ($thisObj !== null && isset($classTemplates[$tName]) && ! TemplateManager::isMethodTemplate($effectiveFunction, $tName))
                    ? $thisObj
                    : null;
                if (TemplateManager::isBound($effectiveFunction, $targetObj, $tName)) {
                    return false;
                }

                $sampleItems = self::getSampleArraySlice($arrVal);
                $bound = self::inferSingleTemplateFromArraySamples($tName, $sampleItems, $effectiveFunction, $thisObj, $templates, $classTemplates);

                return $isPlainArrayOrIterable && $bound;
            }

            if ($genericCount === 1 && ($typeNode->genericTypes[0] instanceof ArrayShapeNode || $typeNode->genericTypes[0] instanceof ObjectShapeNode)) {
                $sampleItems = self::getSampleArraySlice($arrVal);
                self::inferShapeTemplatesFromArraySamples($typeNode->genericTypes[0], $sampleItems, $effectiveFunction, $thisObj, $templates, $classTemplates);

                return false;
            }

            if ($genericCount >= 2) {
                $keyTypeNode = $typeNode->genericTypes[0];
                $keyTName = null;
                $keyTargetObj = null;
                $keyIsUnconstrained = false;
                $shadowedKeyTemplate = $keyTypeNode instanceof TemplateDeclarationTypeNode ? $keyTypeNode->name : null;

                if ($keyTypeNode instanceof IdentifierTypeNode) {
                    $candidateKey = $keyTypeNode->name;
                    if (isset($templates[$candidateKey])) {
                        $keyTargetObj = ($thisObj !== null && isset($classTemplates[$candidateKey]) && ! TemplateManager::isMethodTemplate($effectiveFunction, $candidateKey))
                            ? $thisObj
                            : null;
                        if (! TemplateManager::isBound($effectiveFunction, $keyTargetObj, $candidateKey)) {
                            $keyTName = $candidateKey;
                        }
                    } elseif (\in_array(strtolower($candidateKey), ['array-key', 'mixed'], true)) {
                        $keyIsUnconstrained = true;
                    }
                }

                $valTypeNode = $typeNode->genericTypes[1];
                $valTName = null;
                $valTargetObj = null;
                if ($valTypeNode instanceof IdentifierTypeNode) {
                    $candidateVal = $valTypeNode->name;
                    if ($candidateVal !== $shadowedKeyTemplate && isset($templates[$candidateVal])) {
                        $valTargetObj = ($thisObj !== null && isset($classTemplates[$candidateVal]) && ! TemplateManager::isMethodTemplate($effectiveFunction, $candidateVal))
                            ? $thisObj
                            : null;
                        if (! TemplateManager::isBound($effectiveFunction, $valTargetObj, $candidateVal)) {
                            $valTName = $candidateVal;
                        }
                    }
                }

                $valIsShape = ($valTypeNode instanceof ArrayShapeNode || $valTypeNode instanceof ObjectShapeNode);
                if ($keyTName === null && $valTName === null && ! $valIsShape) {
                    return false;
                }

                $sampleItems = self::getSampleArraySlice($arrVal);
                $keyMask = 0;
                $valMask = 0;
                /** @var array<string, TypeNode> $valTypes */
                $valTypes = [];
                $keyBoundOk = false;
                $valBoundOk = false;

                if ($keyTName !== null || $valTName !== null) {
                    foreach ($sampleItems as $key => $item) {
                        if ($keyTName !== null) {
                            $keyMask |= \is_int($key) ? 1 : 2;
                        }
                        if ($valTName !== null) {
                            if (\is_string($item)) {
                                $valMask |= 2;
                            } elseif (\is_int($item)) {
                                $valMask |= 1;
                            } elseif (\is_bool($item)) {
                                $valMask |= 4;
                            } elseif (\is_float($item)) {
                                $valMask |= 8;
                            } elseif ($item === null) {
                                $valMask |= 16;
                            } elseif (\is_object($item)) {
                                if (TemplateManager::$instanceTemplateBindings !== null && isset(TemplateManager::$instanceTemplateBindings[$item])) {
                                    $objType = TemplateManager::inferTypeFromValue($item);
                                    $valTypes[(string) $objType] = $objType;
                                } else {
                                    $cls = $item::class;
                                    if (! isset($valTypes[$cls])) {
                                        $valTypes[$cls] = TemplateManager::$classNodeCache[$cls] ??= new IdentifierTypeNode($cls);
                                    }
                                }
                            } else {
                                $itemType = TemplateManager::inferTypeFromValue($item);
                                $valTypes[(string) $itemType] = $itemType;
                            }
                        }
                    }

                    if ($keyTName !== null && $keyMask !== 0) {
                        $keyTag = $templates[$keyTName];
                        if ($keyMask === 1) {
                            $inferredKeyType = TemplateManager::$intNode ??= new IdentifierTypeNode('int');
                        } elseif ($keyMask === 2) {
                            $inferredKeyType = TemplateManager::$stringNode ??= new IdentifierTypeNode('string');
                        } elseif ($keyTag->bound === null || ($keyTag->bound instanceof IdentifierTypeNode && strtolower($keyTag->bound->name) === 'array-key')) {
                            $inferredKeyType = self::$arrayKeyNode ??= new IdentifierTypeNode('array-key');
                        } else {
                            $inferredKeyType = self::$intOrStringUnionNode ??= new UnionTypeNode([
                                TemplateManager::$intNode ??= new IdentifierTypeNode('int'),
                                TemplateManager::$stringNode ??= new IdentifierTypeNode('string'),
                            ]);
                        }

                        $boundOk = ($keyTag->bound === null)
                            || ($keyTag->bound instanceof IdentifierTypeNode && strtolower($keyTag->bound->name) === 'array-key')
                            || self::doesInferredTypeSatisfyBound($keyTName, $inferredKeyType, $effectiveFunction, $thisObj, $templates);

                        if ($boundOk) {
                            TemplateManager::bindTemplate($effectiveFunction, $keyTargetObj, $keyTName, $inferredKeyType);
                            $keyBoundOk = true;
                        }
                    }

                    if ($valTName !== null && ($valMask !== 0 || $valTypes !== []) && (! $keyBoundOk || $valTName !== $keyTName)) {
                        $inferredValType = self::buildInferredValueTypeNode($valMask, $valTypes);
                        if (
                            $templates[$valTName]->bound === null
                            || self::doesInferredTypeSatisfyBound($valTName, $inferredValType, $effectiveFunction, $thisObj, $templates)
                        ) {
                            TemplateManager::bindTemplate($effectiveFunction, $valTargetObj, $valTName, $inferredValType);
                            $valBoundOk = true;
                        }
                    }
                }

                if ($valTypeNode instanceof ArrayShapeNode || $valTypeNode instanceof ObjectShapeNode) {
                    $valTemplates = $shadowedKeyTemplate !== null
                        ? array_diff_key($templates, [$shadowedKeyTemplate => true])
                        : $templates;
                    self::inferShapeTemplatesFromArraySamples($valTypeNode, $sampleItems, $effectiveFunction, $thisObj, $valTemplates, $classTemplates);
                }

                return $isPlainArrayOrIterable
                    && $valBoundOk
                    && ($keyBoundOk || $keyIsUnconstrained)
                    && $keyTName !== $valTName;
            }
        }

        return false;
    }

    /**
     * @param array<string, TypeNode> $valTypes
     */
    private static function buildInferredValueTypeNode(int $valMask, array $valTypes): TypeNode
    {
        if ($valTypes === []) {
            if ($valMask === 2) {
                return TemplateManager::$stringNode ??= new IdentifierTypeNode('string');
            }
            if ($valMask === 1) {
                return TemplateManager::$intNode ??= new IdentifierTypeNode('int');
            }
            if ($valMask === 4) {
                return TemplateManager::$boolNode ??= new IdentifierTypeNode('bool');
            }
            if ($valMask === 8) {
                return TemplateManager::$floatNode ??= new IdentifierTypeNode('float');
            }
        }

        if (($valMask & 1) !== 0 && ! isset($valTypes['int'])) {
            $valTypes['int'] = TemplateManager::$intNode ??= new IdentifierTypeNode('int');
        }
        if (($valMask & 2) !== 0 && ! isset($valTypes['string'])) {
            $valTypes['string'] = TemplateManager::$stringNode ??= new IdentifierTypeNode('string');
        }
        if (($valMask & 4) !== 0 && ! isset($valTypes['bool'])) {
            $valTypes['bool'] = TemplateManager::$boolNode ??= new IdentifierTypeNode('bool');
        }
        if (($valMask & 8) !== 0 && ! isset($valTypes['float'])) {
            $valTypes['float'] = TemplateManager::$floatNode ??= new IdentifierTypeNode('float');
        }
        if (($valMask & 16) !== 0 && ! isset($valTypes['null'])) {
            $valTypes['null'] = new IdentifierTypeNode('null');
        }

        $values = array_values($valTypes);

        return \count($values) === 1 ? $values[0] : new UnionTypeNode($values);
    }

    /**
     * Collects and unifies shape template types across multiple elements of a collection/array.
     * Within each individual shape element, the first occurrence of a template determines that element's type;
     * across separate elements of the collection, those types are unified if they satisfy the template's bound.
     *
     * @param array<mixed> $sampleItems
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferShapeTemplatesFromArraySamples(
        TypeNode $shapeTypeNode,
        array $sampleItems,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): void {
        /** @var array<string, TypeNode> $unifiedAcrossSamples */
        $unifiedAcrossSamples = [];

        foreach ($sampleItems as $sample) {
            /** @var array<string, TypeNode> $sampleBindings */
            $sampleBindings = [];
            self::collectSingleShapeElementTemplates($shapeTypeNode, $sample, $templates, $sampleBindings);

            foreach ($sampleBindings as $tName => $inferredType) {
                if (self::doesInferredTypeSatisfyBound($tName, $inferredType, $effectiveFunction, $thisObj, $templates)) {
                    $unifiedAcrossSamples[$tName] = isset($unifiedAcrossSamples[$tName])
                        ? self::unifyTypes($unifiedAcrossSamples[$tName], $inferredType)
                        : $inferredType;
                }
            }
        }

        foreach ($unifiedAcrossSamples as $tName => $unifiedType) {
            self::bindTemplateIfUnbound($tName, $unifiedType, $effectiveFunction, $thisObj, $templates, $classTemplates);
        }
    }

    /**
     * Extracts template types from a single shape element into $sampleBindings (locking the first seen per template within that element).
     *
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TypeNode> $sampleBindings
     */
    private static function collectSingleShapeElementTemplates(
        TypeNode $typeNode,
        mixed $value,
        array $templates,
        array &$sampleBindings
    ): void {
        while ($typeNode instanceof NullableTypeNode || $typeNode instanceof BoundedAliasTypeNode) {
            $typeNode = $typeNode instanceof BoundedAliasTypeNode ? $typeNode->inner : $typeNode->type;
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            if (isset($templates[$typeNode->name]) && ! isset($sampleBindings[$typeNode->name])) {
                $sampleBindings[$typeNode->name] = TemplateManager::inferTypeFromValue($value);
            }

            return;
        }

        if ($typeNode instanceof IntersectionTypeNode || $typeNode instanceof UnionTypeNode) {
            foreach ($typeNode->types as $subType) {
                self::collectSingleShapeElementTemplates($subType, $value, $templates, $sampleBindings);
            }

            return;
        }

        if ($typeNode instanceof ObjectShapeNode && \is_object($value)) {
            foreach ($typeNode->items as $item) {
                $prop = $item->keyName instanceof IdentifierTypeNode ? $item->keyName->name : (string) $item->keyName;

                // @phpstan-ignore property.dynamicName
                if (isset($value->$prop) || property_exists($value, $prop)) {
                    // @phpstan-ignore property.dynamicName
                    $propVal = $value->$prop;
                    self::collectSingleShapeElementTemplates($item->valueType, $propVal, $templates, $sampleBindings);
                }
            }

            return;
        }

        if ($typeNode instanceof ArrayShapeNode && \is_array($value)) {
            $nextIdx = 0;
            foreach ($typeNode->items as $item) {
                $key = match (true) {
                    $item->keyName instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode => $item->keyName->value,
                    $item->keyName instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode => (int) $item->keyName->value,
                    $item->keyName instanceof IdentifierTypeNode => $item->keyName->name,
                    $item->keyName !== null => (string) $item->keyName,
                    default => $nextIdx,
                };

                if (\is_int($key)) {
                    $nextIdx = max($nextIdx, $key + 1);
                }

                if (\array_key_exists($key, $value)) {
                    self::collectSingleShapeElementTemplates($item->valueType, $value[$key], $templates, $sampleBindings);
                }
            }

            if ($typeNode->unsealedType !== null) {
                $unsealed = $typeNode->unsealedType;
                foreach ($value as $k => $v) {
                    self::collectSingleShapeElementTemplates($unsealed->valueType, $v, $templates, $sampleBindings);
                    if ($unsealed->keyType !== null) {
                        self::collectSingleShapeElementTemplates($unsealed->keyType, $k, $templates, $sampleBindings);
                    }
                }
            }
        }
    }

    /**
     * Checks whether a candidate inferred TypeNode satisfies the declared upper bound of a template.
     *
     * @param array<string, TemplateTagValueNode> $templates
     */
    private static function doesInferredTypeSatisfyBound(
        string $templateName,
        TypeNode $inferredType,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates
    ): bool {
        if (! isset($templates[$templateName])) {
            return false;
        }

        $templateTag = $templates[$templateName];
        if ($templateTag->bound === null) {
            return true;
        }

        $identName = $inferredType instanceof IdentifierTypeNode ? $inferredType->name : null;

        if (! isset(self::$resolvedTemplateBoundCache[$effectiveFunction]) || ! \array_key_exists($templateName, self::$resolvedTemplateBoundCache[$effectiveFunction])) {
            $boundStr = (string) $templateTag->bound;
            $isDynamic = str_contains($boundStr, 'static') || str_contains($boundStr, '$this');
            self::$resolvedTemplateBoundCache[$effectiveFunction][$templateName] = $isDynamic
                ? null
                : SpecialTypeResolver::resolve($templateTag->bound, $effectiveFunction, null);
        }

        $cachedBound = self::$resolvedTemplateBoundCache[$effectiveFunction][$templateName];
        if ($cachedBound !== null) {
            if ($identName !== null && isset(self::$boundSatisfiedCache[$effectiveFunction][$templateName][$identName])) {
                return self::$boundSatisfiedCache[$effectiveFunction][$templateName][$identName];
            }

            $ok = TemplateManager::checkVariance($inferredType, $cachedBound, GenericTypeNode::VARIANCE_COVARIANT);
            if ($identName !== null) {
                self::$boundSatisfiedCache[$effectiveFunction][$templateName][$identName] = $ok;
            }

            return $ok;
        }

        $resolvedBound = SpecialTypeResolver::resolve($templateTag->bound, $effectiveFunction, $thisObj);

        return TemplateManager::checkVariance($inferredType, $resolvedBound, GenericTypeNode::VARIANCE_COVARIANT);
    }

    /**
     * @param array<mixed> $sampleItems
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferSingleTemplateFromArraySamples(
        string $templateName,
        array $sampleItems,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): bool {
        $valMask = 0;
        /** @var array<string, TypeNode> $valTypes */
        $valTypes = [];
        $hasEmptyArray = false;

        foreach ($sampleItems as $item) {
            if ($item === []) {
                $hasEmptyArray = true;

                continue;
            }

            if (\is_string($item)) {
                $valMask |= 2;
            } elseif (\is_int($item)) {
                $valMask |= 1;
            } elseif (\is_bool($item)) {
                $valMask |= 4;
            } elseif (\is_float($item)) {
                $valMask |= 8;
            } elseif ($item === null) {
                $valMask |= 16;
            } elseif (\is_object($item)) {
                if (TemplateManager::$instanceTemplateBindings !== null && isset(TemplateManager::$instanceTemplateBindings[$item])) {
                    $objType = TemplateManager::inferTypeFromValue($item);
                    $valTypes[(string) $objType] = $objType;
                } else {
                    $cls = $item::class;
                    if (! isset($valTypes[$cls])) {
                        $valTypes[$cls] = TemplateManager::$classNodeCache[$cls] ??= new IdentifierTypeNode($cls);
                    }
                }
            } else {
                $itemType = TemplateManager::inferTypeFromValue($item);
                $valTypes[(string) $itemType] = $itemType;
            }
        }

        $inferredType = ($valMask !== 0 || $valTypes !== [])
            ? self::buildInferredValueTypeNode($valMask, $valTypes)
            : null;

        if ($hasEmptyArray) {
            $emptyListNode = TemplateManager::inferTypeFromValue([]);
            if ($inferredType === null) {
                $inferredType = $emptyListNode;
            } elseif (! self::isCollectionTypeNode($inferredType)) {
                $inferredType = self::unifyTypes($inferredType, $emptyListNode);
            }
        }

        if ($inferredType !== null) {
            $isClassLevel = ($thisObj !== null && isset($classTemplates[$templateName]) && ! TemplateManager::isMethodTemplate($effectiveFunction, $templateName));
            $targetObj = $isClassLevel ? $thisObj : null;

            if (
                $templates[$templateName]->bound === null
                || self::doesInferredTypeSatisfyBound($templateName, $inferredType, $effectiveFunction, $thisObj, $templates)
            ) {
                TemplateManager::bindTemplate($effectiveFunction, $targetObj, $templateName, $inferredType);

                return true;
            }
        }

        return false;
    }

    private static function isCollectionTypeNode(TypeNode $node): bool
    {
        if ($node instanceof IdentifierTypeNode) {
            return isset(self::COLLECTION_TYPES[strtolower($node->name)]);
        }

        if ($node instanceof GenericTypeNode) {
            return isset(self::COLLECTION_TYPES[strtolower((string) $node->type)]);
        }

        if ($node instanceof ArrayTypeNode) {
            return true;
        }

        if ($node instanceof UnionTypeNode) {
            foreach ($node->types as $member) {
                if (self::isCollectionTypeNode($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Extracts items for template inference, using hybrid sampling for arrays > 128 items.
     *
     * @param array<mixed> $arrVal
     *
     * @return array<mixed>
     */
    private static function getSampleArraySlice(array $arrVal): array
    {
        $count = \count($arrVal);
        if ($count <= Config::HYBRID_SAMPLE_THRESHOLD || ! RuntimeTypeChecker::$arrayValidationHybrid) {
            return $arrVal;
        }

        if (array_is_list($arrVal)) {
            $lastIdx = $count - 1;
            $samples = [
                0 => $arrVal[0],
                $lastIdx => $arrVal[$lastIdx],
            ];
            for ($i = 0; $i < 3; $i++) {
                $idx = mt_rand(1, $count - 2);
                $samples[$idx] = $arrVal[$idx];
            }

            return $samples;
        }

        $samples = [];
        $seen = 0;
        foreach ($arrVal as $k => $v) {
            $samples[$k] = $v;
            if (++$seen >= 4) {
                break;
            }
        }
        $lastKey = array_key_last($arrVal);
        if ($lastKey !== null) {
            $samples[$lastKey] = $arrVal[$lastKey];
        }

        return $samples;
    }

    /**
     * Binds a template parameter if it is not already bound in the current scope,
     * ensuring it satisfies declared upper bounds.
     *
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function bindTemplateIfUnbound(
        string $templateName,
        TypeNode $inferredType,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): void {
        if (! isset($templates[$templateName])) {
            return;
        }

        if ($classTemplates === [] && $thisObj !== null && str_contains($effectiveFunction, '::')) {
            $contract = DocblockParser::parse($effectiveFunction);
            $classTemplates = $contract['classTemplates'] ?? [];
        }

        $isClassLevelTemplate = $thisObj !== null
            && isset($classTemplates[$templateName])
            && ! TemplateManager::isMethodTemplate($effectiveFunction, $templateName);
        $targetObj = $isClassLevelTemplate ? $thisObj : null;

        if (! TemplateManager::isBound($effectiveFunction, $targetObj, $templateName)) {
            if (self::doesInferredTypeSatisfyBound($templateName, $inferredType, $effectiveFunction, $thisObj, $templates)) {
                TemplateManager::bindTemplate($effectiveFunction, $targetObj, $templateName, $inferredType);
            }
        }
    }

    /**
     * Pre-infers generic template parameters from generic object arguments (e.g. PBox<T> or array<K, PBox<T>>).
     *
     * @param array<string, TypeNode> $types
     * @param array<string, mixed> $vars
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferTemplatesFromGenericObjects(
        array $types,
        array $vars,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): void {
        foreach ($types as $paramName => $typeNode) {
            if (! isset($vars[$paramName])) {
                continue;
            }
            $v = $vars[$paramName];
            if (($v instanceof \Closure) || (! \is_object($v) && ! \is_array($v))) {
                continue;
            }
            if (\is_array($v)) {
                if ($typeNode instanceof GenericTypeNode) {
                    $base = strtolower((string) $typeNode->type);
                    if (isset(self::COLLECTION_TYPES[$base])) {
                        $inner = $typeNode->genericTypes[1] ?? $typeNode->genericTypes[0] ?? null;
                        if ($inner === null || $inner instanceof IdentifierTypeNode) {
                            continue;
                        }
                    }
                } elseif ($typeNode instanceof ArrayTypeNode && $typeNode->type instanceof IdentifierTypeNode) {
                    continue;
                }
            }
            self::inferGenericObjectNode($typeNode, $v, $effectiveFunction, $thisObj, $templates, $classTemplates);
        }
    }

    /**
     * Resolves the reflection context of a function or method once, memoizing hits and misses alike.
     *
     * @return \ReflectionClass<object>|\ReflectionFunction|null
     */
    private static function genericObjectContext(string $effectiveFunction): \ReflectionClass|\ReflectionFunction|null
    {
        if (\array_key_exists($effectiveFunction, self::$genericObjectContextCache)) {
            return self::$genericObjectContextCache[$effectiveFunction];
        }

        $context = null;

        if (str_contains($effectiveFunction, '::')) {
            $declaringClass = explode('::', $effectiveFunction, 2)[0];
            if (class_exists($declaringClass, false) || class_exists($declaringClass) || interface_exists($declaringClass) || trait_exists($declaringClass)) {
                $context = new \ReflectionClass($declaringClass);
            }
        } elseif (\function_exists($effectiveFunction)) {
            $context = new \ReflectionFunction($effectiveFunction);
        }

        return self::$genericObjectContextCache[$effectiveFunction] = $context;
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferGenericObjectNode(
        TypeNode $typeNode,
        mixed $value,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): void {
        while ($typeNode instanceof NullableTypeNode || $typeNode instanceof BoundedAliasTypeNode) {
            $typeNode = $typeNode instanceof BoundedAliasTypeNode ? $typeNode->inner : $typeNode->type;
        }

        if ($typeNode instanceof UnionTypeNode || $typeNode instanceof IntersectionTypeNode) {
            $isObj = \is_object($value);
            foreach ($typeNode->types as $subType) {
                if ($subType instanceof GenericTypeNode) {
                    if ($isObj) {
                        self::inferGenericObjectNode($subType, $value, $effectiveFunction, $thisObj, $templates, $classTemplates);
                    } elseif (isset(self::COLLECTION_TYPES[strtolower((string) $subType->type)])) {
                        $inner = $subType->genericTypes[1] ?? $subType->genericTypes[0] ?? null;
                        if ($inner !== null && ! ($inner instanceof IdentifierTypeNode)) {
                            self::inferGenericObjectNode($subType, $value, $effectiveFunction, $thisObj, $templates, $classTemplates);
                        }
                    }
                } elseif ($subType instanceof ArrayTypeNode) {
                    if (! $isObj && ! ($subType->type instanceof IdentifierTypeNode)) {
                        self::inferGenericObjectNode($subType, $value, $effectiveFunction, $thisObj, $templates, $classTemplates);
                    }
                } elseif ($subType instanceof NullableTypeNode || $subType instanceof UnionTypeNode || $subType instanceof IntersectionTypeNode) {
                    self::inferGenericObjectNode($subType, $value, $effectiveFunction, $thisObj, $templates, $classTemplates);
                }
            }

            return;
        }

        if ($typeNode instanceof GenericTypeNode && \is_object($value)) {
            $baseName = strtolower((string) $typeNode->type);

            if ($value instanceof \Traversable && isset(self::TRAVERSABLE_OBJECT_TYPES[$baseName])) {
                self::inferTemplatesFromIterableObject($typeNode, $value, $effectiveFunction, $thisObj, $templates, $classTemplates);

                return;
            }

            if (isset(self::COLLECTION_TYPES[$baseName])) {
                return;
            }

            $typeName = (string) $typeNode->type;
            $targetClassFqcn = null;

            if ($typeNode->type instanceof IdentifierTypeNode && isset($templates[$typeName])) {
                $isFClassLevel = ! TemplateManager::isMethodTemplate($effectiveFunction, $typeName) && isset($classTemplates[$typeName]);
                $fTargetObj = $isFClassLevel ? $thisObj : null;

                if (! TemplateManager::isBound($effectiveFunction, $fTargetObj, $typeName)) {
                    $inferredF = TemplateManager::$classNodeCache[$value::class] ??= new IdentifierTypeNode($value::class);
                    if (self::doesInferredTypeSatisfyBound($typeName, $inferredF, $effectiveFunction, $thisObj, $templates)) {
                        TemplateManager::bindTemplate($effectiveFunction, $fTargetObj, $typeName, $inferredF);
                        $targetClassFqcn = $value::class;
                    } else {
                        return;
                    }
                } else {
                    $boundF = TemplateManager::getBoundType($effectiveFunction, $fTargetObj, $typeName);
                    $targetClassFqcn = $boundF instanceof IdentifierTypeNode ? $boundF->name : null;
                }
            }

            if ($targetClassFqcn === null) {
                $contextRef = self::genericObjectContext($effectiveFunction);
                $contextKey = $contextRef !== null ? $effectiveFunction : '@' . $value::class;

                $targetClassFqcn = self::$genericObjectTargetCache[$contextKey][$typeName] ?? null;
                if ($targetClassFqcn === null) {
                    $targetClassFqcn = SpecialTypeResolver::resolveFqcn($typeName, $contextRef ?? new \ReflectionClass($value));
                    self::$genericObjectTargetCache[$contextKey][$typeName] = $targetClassFqcn;
                }
            }

            if (! is_a($value, $targetClassFqcn)) {
                return;
            }

            $boundOnInstance = TemplateManager::getBoundTemplatesForInstance($value);
            if ($boundOnInstance === []) {
                return;
            }

            if (TemplateManager::isGeneratorInferred($value)) {
                TemplateManager::markGeneratorInferred($thisObj, $effectiveFunction);
            }

            $targetTemplateNames = self::$classDeclaredTemplateNamesCache[$targetClassFqcn] ?? null;

            if ($targetTemplateNames === null) {
                $targetTemplateNames = [];
                if (class_exists($targetClassFqcn, false) || class_exists($targetClassFqcn) || interface_exists($targetClassFqcn) || trait_exists($targetClassFqcn)) {
                    try {
                        $targetRef = new \ReflectionClass($targetClassFqcn);
                        $targetDoc = StubManager::getClassDoc($targetClassFqcn) ?? $targetRef->getDocComment();
                        if ($targetDoc !== false) {
                            $targetPhpDocNode = DocblockExtractor::parseDocString($targetDoc);
                            $targetTemplateNames = array_keys(DocblockExtractor::extractTemplates($targetPhpDocNode));
                        }
                    } catch (\Throwable $e) {
                        DebugLog::swallowed($e); // @codeCoverageIgnore
                    }
                }
                self::$classDeclaredTemplateNamesCache[$targetClassFqcn] = $targetTemplateNames;
            }

            $instanceBoundTypes = array_values($boundOnInstance);

            foreach ($typeNode->genericTypes as $idx => $gtNode) {
                if ($gtNode instanceof IdentifierTypeNode && isset($templates[$gtNode->name])) {
                    $tName = $gtNode->name;
                    $isClassLevel = ! TemplateManager::isMethodTemplate($effectiveFunction, $tName) && isset($classTemplates[$tName]);
                    $targetObj = $isClassLevel ? $thisObj : null;

                    if (! TemplateManager::isBound($effectiveFunction, $targetObj, $tName)) {
                        $targetTemplateName = $targetTemplateNames[$idx] ?? null;
                        $inferredCandidate = null;
                        $sourceTemplateName = null;

                        if ($targetTemplateName !== null && isset($boundOnInstance[$targetTemplateName])) {
                            $inferredCandidate = $boundOnInstance[$targetTemplateName];
                            $sourceTemplateName = $targetTemplateName;
                        } elseif (isset($instanceBoundTypes[$idx])) {
                            $inferredCandidate = $instanceBoundTypes[$idx];
                            $boundKeys = array_keys($boundOnInstance);
                            $sourceTemplateName = $boundKeys[$idx] ?? null;
                        }

                        if ($inferredCandidate !== null) {
                            $templateTag = $templates[$tName];
                            $satisfiesBound = true;

                            if ($templateTag->bound !== null) {
                                $resolvedBound = SpecialTypeResolver::resolve($templateTag->bound, $effectiveFunction, $thisObj);
                                $satisfiesBound = TemplateManager::checkVariance($inferredCandidate, $resolvedBound, GenericTypeNode::VARIANCE_COVARIANT);
                            }

                            if ($satisfiesBound) {
                                TemplateManager::bindTemplate($effectiveFunction, $targetObj, $tName, $inferredCandidate);
                                if ($targetObj !== null && $sourceTemplateName !== null && TemplateManager::isFallbackBound($value, $sourceTemplateName)) {
                                    TemplateManager::markFallbackBound($targetObj, $tName);
                                }
                            }
                        }
                    }
                }
            }
        } elseif (\is_array($value)) {
            $innerType = null;
            $valTemplates = $templates;
            if ($typeNode instanceof ArrayTypeNode) {
                $innerType = $typeNode->type;
            } elseif ($typeNode instanceof GenericTypeNode) {
                $baseName = strtolower((string) $typeNode->type);
                if (isset(self::COLLECTION_TYPES[$baseName])) {
                    $innerType = $typeNode->genericTypes[1] ?? $typeNode->genericTypes[0] ?? null;
                    if (isset($typeNode->genericTypes[0]) && $typeNode->genericTypes[0] instanceof TemplateDeclarationTypeNode) {
                        $valTemplates = array_diff_key($templates, [$typeNode->genericTypes[0]->name => true]);
                    }
                }
            }

            if ($innerType !== null && ! ($innerType instanceof IdentifierTypeNode)) {
                foreach ($value as $item) {
                    if (\is_object($item)) {
                        self::inferGenericObjectNode($innerType, $item, $effectiveFunction, $thisObj, $valTemplates, $classTemplates);
                    }
                }
            }
        }
    }

    /**
     * Infers key and value template parameters when an object (Generator or Traversable)
     * is passed to an iterable<K, V> or iterable<T> parameter.
     *
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function inferTemplatesFromIterableObject(
        GenericTypeNode $typeNode,
        object $value,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $classTemplates = []
    ): void {
        $inferredKey = null;
        $inferredVal = null;

        if ($value instanceof \Generator) {
            TemplateManager::markGeneratorInferred($thisObj, $effectiveFunction);
            [$inferredKey, $inferredVal] = self::resolveGeneratorItemTypes($value);
        } elseif ($value instanceof \Traversable) {
            [$inferredKey, $inferredVal] = self::resolveTraversableItemTypes($value);
        }

        $genericCount = \count($typeNode->genericTypes);

        if ($genericCount === 1) {
            $valTarget = $typeNode->genericTypes[0];
            if ($valTarget instanceof IdentifierTypeNode && isset($templates[$valTarget->name]) && $inferredVal !== null) {
                self::bindTemplateIfUnbound($valTarget->name, $inferredVal, $effectiveFunction, $thisObj, $templates, $classTemplates);
            }
        } elseif ($genericCount >= 2) {
            $keyTarget = $typeNode->genericTypes[0];
            $valTarget = $typeNode->genericTypes[1];

            if ($keyTarget instanceof IdentifierTypeNode && isset($templates[$keyTarget->name]) && $inferredKey !== null) {
                self::bindTemplateIfUnbound($keyTarget->name, $inferredKey, $effectiveFunction, $thisObj, $templates, $classTemplates);
            }

            if ($valTarget instanceof IdentifierTypeNode && isset($templates[$valTarget->name]) && $inferredVal !== null) {
                self::bindTemplateIfUnbound($valTarget->name, $inferredVal, $effectiveFunction, $thisObj, $templates, $classTemplates);
            }
        }
    }

    /**
     * Resolves and caches [keyType, valueType, funcKey, genFunc] for a Generator instance via per-instance
     * WeakMap + per-function plan cache so ReflectionGenerator is constructed at most once per Generator.
     *
     * @param \Generator<mixed, mixed> $generator
     *
     * @return array{0: ?TypeNode, 1: ?TypeNode, 2: ?string, 3: ?\ReflectionFunctionAbstract}
     */
    public static function resolveGeneratorInfo(\Generator $generator): array
    {
        self::$generatorItemTypesCache ??= new \WeakMap();
        if (isset(self::$generatorItemTypesCache[$generator])) {
            return self::$generatorItemTypesCache[$generator];
        }

        $inferredKey = null;
        $inferredVal = null;
        $funcKey = null;
        $genFunc = null;

        try {
            $refGen = new \ReflectionGenerator($generator);
            $genFunc = $refGen->getFunction();
            $genDoc = $genFunc->getDocComment();

            if ($genFunc instanceof \ReflectionMethod) {
                $funcKey = $genFunc->getDeclaringClass()->getName() . '::' . $genFunc->getName();
            } elseif (! str_contains($genFunc->getName(), '{closure')) {
                $funcKey = $genFunc->getName();
            }

            if ($genDoc !== false) {
                if ($funcKey !== null) {
                    $planKey = $funcKey;
                } else {
                    $genFile = $genFunc->getFileName();
                    $genLine = $genFunc->getStartLine();
                    $planKey = ($genFile !== false && $genLine !== false)
                        ? $genFile . ':' . $genLine . ':' . hash('xxh128', $genDoc)
                        : null;
                }

                if ($planKey !== null && \array_key_exists($planKey, self::$generatorContractPlanCache)) {
                    $plan = self::$generatorContractPlanCache[$planKey];
                } else {
                    $plan = self::buildGeneratorContractPlan($genFunc, $genDoc);
                    if ($planKey !== null) {
                        self::$generatorContractPlanCache[$planKey] = $plan;
                    }
                }

                if ($plan !== null) {
                    $inferredKey = $plan['key'];
                    $inferredVal = $plan['value'];

                    $needsInstance = $plan['keyUsesTemplates'] || $plan['valUsesTemplates']
                        || $plan['keyIsDynamic'] || $plan['valIsDynamic']
                        || $plan['keyHasConditional'] || $plan['valHasConditional'];

                    if ($needsInstance) {
                        $genThis = $refGen->getThis();
                        $boundOnGenThis = $genThis !== null
                            ? TemplateManager::getInstanceBindingsFast($genThis)
                            : [];
                        $allGenTemplates = $plan['templates'];
                        $genContext = $plan['context'];

                        if ($inferredKey !== null) {
                            if ($plan['keyUsesTemplates']) {
                                $inferredKey = TemplateSubstitutor::substitute($inferredKey, $boundOnGenThis, $allGenTemplates);
                            }
                            if ($plan['keyIsDynamic'] && ($genContext instanceof \ReflectionMethod || $genContext instanceof \ReflectionFunction)) {
                                $inferredKey = SpecialTypeResolver::resolve($inferredKey, $genContext, $genThis);
                            }
                            if ($plan['keyHasConditional'] || (! ($inferredKey instanceof IdentifierTypeNode) && ConditionalChecker::containsConditional($inferredKey))) {
                                $inferredKey = ConditionalChecker::resolve($inferredKey, [], $boundOnGenThis, RuntimeTypeChecker::getRegistry(), $plan['functionName']);
                                if ($genContext instanceof \ReflectionMethod || $genContext instanceof \ReflectionFunction) {
                                    $inferredKey = SpecialTypeResolver::resolve($inferredKey, $genContext, $genThis);
                                }
                            }
                        }

                        if ($inferredVal !== null) {
                            if ($plan['valUsesTemplates']) {
                                $inferredVal = TemplateSubstitutor::substitute($inferredVal, $boundOnGenThis, $allGenTemplates);
                            }
                            if ($plan['valIsDynamic'] && ($genContext instanceof \ReflectionMethod || $genContext instanceof \ReflectionFunction)) {
                                $inferredVal = SpecialTypeResolver::resolve($inferredVal, $genContext, $genThis);
                            }
                            if ($plan['valHasConditional'] || (! ($inferredVal instanceof IdentifierTypeNode) && ConditionalChecker::containsConditional($inferredVal))) {
                                $inferredVal = ConditionalChecker::resolve($inferredVal, [], $boundOnGenThis, RuntimeTypeChecker::getRegistry(), $plan['functionName']);
                                if ($genContext instanceof \ReflectionMethod || $genContext instanceof \ReflectionFunction) {
                                    $inferredVal = SpecialTypeResolver::resolve($inferredVal, $genContext, $genThis);
                                }
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return self::$generatorItemTypesCache[$generator] = [$inferredKey, $inferredVal, $funcKey, $genFunc];
    }

    /**
     * Resolves and caches [keyType, valueType] for a Generator instance via per-instance WeakMap + per-function plan cache.
     *
     * @param \Generator<mixed, mixed> $generator
     *
     * @return array{0: ?TypeNode, 1: ?TypeNode}
     */
    public static function resolveGeneratorItemTypes(\Generator $generator): array
    {
        $info = self::resolveGeneratorInfo($generator);

        return [$info[0], $info[1]];
    }

    /**
     * @return ?array{
     *     key: ?TypeNode,
     *     value: ?TypeNode,
     *     templates: array<string, TemplateTagValueNode>,
     *     keyUsesTemplates: bool,
     *     valUsesTemplates: bool,
     *     keyIsDynamic: bool,
     *     valIsDynamic: bool,
     *     keyHasConditional: bool,
     *     valHasConditional: bool,
     *     functionName: string,
     *     context: \ReflectionFunctionAbstract|null
     * }
     */
    private static function buildGeneratorContractPlan(\ReflectionFunctionAbstract $genFunc, string $genDoc): ?array
    {
        $phpDocNode = DocblockExtractor::parseDocString($genDoc);
        $returnTag = DocblockExtractor::getReturnTag($phpDocNode);
        if ($returnTag === null) {
            return null;
        }

        $genContract = GeneratorEvaluator::extractContract($returnTag->type);
        if ($genContract === null) {
            return null;
        }

        $inferredKey = $genContract['key'];
        $inferredVal = $genContract['value'];
        $genMethodTemplates = DocblockExtractor::extractTemplates($phpDocNode);
        $genClassTemplates = [];
        $genAliases = [];
        $genContext = null;

        if ($genFunc instanceof \ReflectionMethod) {
            $genContext = $genFunc;
            $declaringClassName = $genFunc->getDeclaringClass()->getName();
            $genClassTemplates = DocblockParser::parseClassTemplates($declaringClassName);
            $genAliases = DocblockParser::parseClassAliases($declaringClassName);
            DocblockExtractor::extractAliases($phpDocNode, $genAliases, $genFunc);
            $genFunctionName = $declaringClassName . '::' . $genFunc->getName();
        } elseif ($genFunc instanceof \ReflectionFunction) {
            $genContext = $genFunc;
            DocblockExtractor::extractAliases($phpDocNode, $genAliases, $genFunc);
            $genFunctionName = $genFunc->getName();
        } else {
            $genFunctionName = $genFunc->getName();
        }

        $allGenTemplates = [...$genClassTemplates, ...$genMethodTemplates];
        /** @var array<string, true> $ignoredTemplates */
        $ignoredTemplates = $allGenTemplates !== [] ? array_fill_keys(array_keys($allGenTemplates), true) : [];

        if ($inferredKey !== null) {
            if ($genAliases !== []) {
                $inferredKey = DocblockParser::substituteAliases($inferredKey, $genAliases);
            }
            if ($genContext !== null) {
                $inferredKey = SpecialTypeResolver::resolve($inferredKey, $genContext, null, $ignoredTemplates);
            }
        }

        if ($inferredVal !== null) {
            if ($genAliases !== []) {
                $inferredVal = DocblockParser::substituteAliases($inferredVal, $genAliases);
            }
            if ($genContext !== null) {
                $inferredVal = SpecialTypeResolver::resolve($inferredVal, $genContext, null, $ignoredTemplates);
            }
        }

        $keyStr = $inferredKey !== null ? (string) $inferredKey : '';
        $valStr = $inferredVal !== null ? (string) $inferredVal : '';

        return [
            'key' => $inferredKey,
            'value' => $inferredVal,
            'templates' => $allGenTemplates,
            'keyUsesTemplates' => $inferredKey !== null && $allGenTemplates !== [] && DocblockParser::typeReferencesTemplate($inferredKey, $allGenTemplates),
            'valUsesTemplates' => $inferredVal !== null && $allGenTemplates !== [] && DocblockParser::typeReferencesTemplate($inferredVal, $allGenTemplates),
            'keyIsDynamic' => $keyStr !== '' && (str_contains($keyStr, 'static') || str_contains($keyStr, '$this')),
            'valIsDynamic' => $valStr !== '' && (str_contains($valStr, 'static') || str_contains($valStr, '$this')),
            'keyHasConditional' => $inferredKey !== null && ConditionalChecker::containsConditional($inferredKey),
            'valHasConditional' => $inferredVal !== null && ConditionalChecker::containsConditional($inferredVal),
            'functionName' => $genFunctionName,
            'context' => $genContext,
        ];
    }

    /**
     * Resolves the yielded key and value TypeNodes of a Traversable object.
     *
     * @return array{0: ?TypeNode, 1: ?TypeNode} [keyType, valueType]
     */
    public static function resolveTraversableItemTypes(object $value): array
    {
        $rawBindings = TemplateManager::$instanceTemplateBindings !== null
            ? (TemplateManager::$instanceTemplateBindings[$value] ?? null)
            : null;

        if (self::$traversableItemTypesCache !== null) {
            $cached = self::$traversableItemTypesCache[$value] ?? null;
            if ($cached !== null && $cached['rawBindings'] === $rawBindings) {
                return $cached['types'];
            }
        }

        $plan = self::traversablePlan($value);
        $boundOnInstance = TemplateManager::getInstanceBindingsFast($value);
        $resolvedRawBindings = TemplateManager::$instanceTemplateBindings !== null
            ? (TemplateManager::$instanceTemplateBindings[$value] ?? null)
            : null;

        if ($plan !== null) {
            $key = $plan['key'];
            $val = $plan['value'];

            if ($key !== null) {
                if ($plan['keyUsesTemplates']) {
                    $key = TemplateSubstitutor::substitute($key, $boundOnInstance, $plan['templates']);
                }
                if ($plan['keyIsDynamic']) {
                    $key = SpecialTypeResolver::resolve($key, $plan['context'], $value);
                }
            }

            if ($val !== null) {
                if ($plan['valUsesTemplates']) {
                    $val = TemplateSubstitutor::substitute($val, $boundOnInstance, $plan['templates']);
                }
                if ($plan['valIsDynamic']) {
                    $val = SpecialTypeResolver::resolve($val, $plan['context'], $value);
                }
            }

            $result = [$key, $val];
        } elseif (\count($boundOnInstance) === 1) {
            $result = [null, reset($boundOnInstance)];
        } else {
            $result = [null, null];
        }

        self::$traversableItemTypesCache ??= new \WeakMap();
        self::$traversableItemTypesCache[$value] = [
            'rawBindings' => $resolvedRawBindings,
            'types' => $result,
        ];

        return $result;
    }

    /**
     * Builds and memoizes everything about a Traversable's iteration contract that does not
     * depend on the instance's bound templates.
     *
     * @return array{
     *     key: ?TypeNode,
     *     value: ?TypeNode,
     *     templates: array<string, TemplateTagValueNode>,
     *     context: \ReflectionClass<object>|\ReflectionMethod,
     *     keyUsesTemplates: bool,
     *     valUsesTemplates: bool,
     *     keyIsDynamic: bool,
     *     valIsDynamic: bool
     * }|null
     */
    private static function traversablePlan(object $value): ?array
    {
        $className = $value::class;

        if (\array_key_exists($className, self::$traversablePlanCache)) {
            return self::$traversablePlanCache[$className];
        }

        $plan = null;

        if ($value instanceof \IteratorAggregate) {
            try {
                $refClass = new \ReflectionClass($className);
                $refMethod = $refClass->hasMethod('getIterator') ? $refClass->getMethod('getIterator') : null;

                if ($refMethod !== null) {
                    $doc = $refMethod->getDocComment();
                    $returnTypeNode = null;
                    $fromDocblockParser = false;

                    if ($doc !== false) {
                        $phpDocNode = DocblockExtractor::parseDocString($doc);
                        $returnTag = DocblockExtractor::getReturnTag($phpDocNode);
                        if ($returnTag !== null) {
                            $returnTypeNode = $returnTag->type;
                        }
                    }

                    if ($returnTypeNode === null) {
                        $methodContract = DocblockParser::parse($className . '::getIterator');
                        if ($methodContract['return'] !== null) {
                            $returnTypeNode = $methodContract['return'];
                            $fromDocblockParser = true;
                        }
                    }

                    $contract = $returnTypeNode !== null ? GeneratorEvaluator::extractContract($returnTypeNode) : null;

                    if ($contract !== null) {
                        $key = $contract['key'];
                        $val = $contract['value'];

                        if (! $fromDocblockParser) {
                            $aliases = DocblockParser::parseClassAliases($refClass->getName());
                            if ($aliases !== []) {
                                $key = $key !== null ? DocblockParser::substituteAliases($key, $aliases) : null;
                                $val = $val !== null ? DocblockParser::substituteAliases($val, $aliases) : null;
                            }
                        }

                        $plan = [
                            'key' => $key,
                            'value' => $val,
                            'templates' => [
                                ...DocblockParser::parseClassTemplates($refMethod->getDeclaringClass()->getName()),
                                ...DocblockParser::parseClassTemplates($refClass->getName()),
                            ],
                            'context' => $refMethod,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        if ($plan === null) {
            try {
                $refClass = new \ReflectionClass($className);

                foreach (HierarchyResolver::getClassHierarchy($refClass) as $hierClass) {
                    $classDoc = StubManager::getClassDoc($hierClass->getName()) ?? $hierClass->getDocComment();
                    if ($classDoc === false || $classDoc === null) {
                        continue;
                    }

                    $phpDocNode = DocblockExtractor::parseDocString($classDoc);

                    foreach (DocblockExtractor::getInheritedTags($phpDocNode) as $inheritedTag) {
                        $genericNode = $inheritedTag->type;
                        if (! $genericNode instanceof GenericTypeNode) {
                            continue;
                        }

                        $base = strtolower(ltrim((string) $genericNode->type, '\\'));
                        if (! \in_array($base, [
                            'iteratoraggregate',
                            'iterator',
                            'traversable',
                            'seekableiterator',
                            'recursiveiterator',
                            'outeriterator',
                            'arrayiterator',
                            'arrayobject',
                            'spldoublylinkedlist',
                            'splstack',
                            'splqueue',
                            'splfixedarray',
                        ], true)) {
                            continue;
                        }

                        $count = \count($genericNode->genericTypes);
                        $key = $count >= 2 ? $genericNode->genericTypes[0] : null;
                        $val = $count >= 2 ? $genericNode->genericTypes[1] : ($genericNode->genericTypes[0] ?? null);

                        $aliases = DocblockParser::parseClassAliases($hierClass->getName());
                        if ($aliases !== []) {
                            $key = $key !== null ? DocblockParser::substituteAliases($key, $aliases) : null;
                            $val = $val !== null ? DocblockParser::substituteAliases($val, $aliases) : null;
                        }

                        $plan = [
                            'key' => $key,
                            'value' => $val,
                            'templates' => DocblockParser::parseClassTemplates($hierClass->getName()),
                            'context' => $hierClass,
                        ];

                        break 2;
                    }
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        if ($plan === null && $value instanceof \Iterator) {
            try {
                $refClass = new \ReflectionClass($className);
                $currentContract = DocblockParser::parse($className . '::current');
                $keyContract = DocblockParser::parse($className . '::key');
                $valNode = $currentContract['return'];
                $keyNode = $keyContract['return'];

                if ($valNode !== null || $keyNode !== null) {
                    $plan = [
                        'key' => $keyNode,
                        'value' => $valNode,
                        'templates' => [
                            ...($currentContract['classTemplates'] ?? []),
                            ...($keyContract['classTemplates'] ?? []),
                            ...DocblockParser::parseClassTemplates($className),
                        ],
                        'context' => $refClass,
                    ];
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        if ($plan !== null) {
            $templates = $plan['templates'];
            /** @var array<string, true> $ignored */
            $ignored = $templates !== [] ? array_fill_keys(array_keys($templates), true) : [];
            $key = $plan['key'] !== null ? SpecialTypeResolver::resolve($plan['key'], $plan['context'], null, $ignored) : null;
            $val = $plan['value'] !== null ? SpecialTypeResolver::resolve($plan['value'], $plan['context'], null, $ignored) : null;
            $keyStr = $key !== null ? (string) $key : '';
            $valStr = $val !== null ? (string) $val : '';

            $plan = [
                'key' => $key,
                'value' => $val,
                'templates' => $templates,
                'context' => $plan['context'],
                'keyUsesTemplates' => $key !== null && $templates !== [] && DocblockParser::typeReferencesTemplate($key, $templates),
                'valUsesTemplates' => $val !== null && $templates !== [] && DocblockParser::typeReferencesTemplate($val, $templates),
                'keyIsDynamic' => $keyStr !== '' && (str_contains($keyStr, 'static') || str_contains($keyStr, '$this')),
                'valIsDynamic' => $valStr !== '' && (str_contains($valStr, 'static') || str_contains($valStr, '$this')),
            ];
        }

        return self::$traversablePlanCache[$className] = $plan;
    }

    /**
     * Unified single-parameter validation pipeline.
     *
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, TemplateTagValueNode> $classTemplates
     * @param array<int|string, mixed> $vars
     */
    private static function validateSingleParam(
        string $paramName,
        TypeNode $typeNode,
        mixed $val,
        string $effectiveFunction,
        ?object $thisObj,
        array $templates,
        array $aliases,
        array $boundTemplates,
        array $declaredTemplates,
        TypeValidatorRegistry $registry,
        array $classTemplates = [],
        array $vars = [],
        object|string|null $thisOrClass = null,
        bool $isSensitive = false,
        bool $isByRefInvariant = false
    ): ?ErrorMessage {
        if ($typeNode instanceof IdentifierTypeNode && isset($templates[$typeNode->name])) {
            return self::resolveTemplateParam($typeNode, $val, $paramName, $effectiveFunction, $thisObj, $templates, $registry, $classTemplates, $thisOrClass);
        }

        if ($typeNode instanceof BoundedAliasTypeNode && self::getTemplateName($typeNode->inner, $templates) !== null) {
            $bindErr = self::resolveTemplateParam($typeNode->inner, $val, $paramName, $effectiveFunction, $thisObj, $templates, $registry, $classTemplates, $thisOrClass);
            if ($bindErr !== null) {
                return $bindErr;
            }
            $boundTemplates = TemplateManager::getBoundTemplates($effectiveFunction, $thisOrClass, $templates);
        }

        $hadConditional = false;
        if (ConditionalChecker::containsConditional($typeNode)) {
            $hadConditional = true;
            $typeNode = ConditionalChecker::resolve($typeNode, $vars, $boundTemplates, $registry, $effectiveFunction);
        }

        if (self::isUnconstrained($typeNode)) {
            return null;
        }

        $isClassStringT = $typeNode instanceof GenericTypeNode
            && $typeNode->type instanceof IdentifierTypeNode
            && ($typeNode->type->name === 'class-string' || strtolower($typeNode->type->name) === 'class-string')
            && isset($typeNode->genericTypes[0])
            && $typeNode->genericTypes[0] instanceof IdentifierTypeNode
            && isset($templates[$typeNode->genericTypes[0]->name]);
        $isBareTemplate = self::getTemplateName($typeNode, $templates) !== null;
        $shouldSkipTemplateSub = $isBareTemplate || $isClassStringT;

        $thisFallbackKeys = $thisObj !== null ? TemplateManager::getFallbackBoundTemplates($thisObj) : [];

        $fallbackMeta = [0, []];
        if (! $shouldSkipTemplateSub && (\count($boundTemplates) > 0 || \count($declaredTemplates) > 0)) {
            $boundCount = \count($boundTemplates);
            $sig = null;
            $cacheKey = null;

            if (! $hadConditional && $boundCount <= 5 && ! ($typeNode instanceof IdentifierTypeNode)) {
                $cacheKey = $effectiveFunction . '::' . $paramName . ($thisObj !== null ? '@' . $thisObj::class : '');
                if ($boundCount === 0) {
                    $sig = '';
                } elseif ($boundCount === 1) {
                    $firstKey = (string) array_key_first($boundTemplates);
                    $first = $boundTemplates[$firstKey];
                    $sig = $firstKey . '=' . ($first instanceof IdentifierTypeNode ? $first->name : (string) $first);
                } else {
                    $sig = '';
                    foreach ($boundTemplates as $k => $v) {
                        $sig .= $k . '=' . ($v instanceof IdentifierTypeNode ? $v->name : (string) $v) . '|';
                    }
                }

                if (str_contains($sig, 'static') || str_contains($sig, '$this')) {
                    $sig = null;
                } elseif ($thisFallbackKeys !== []) {
                    $sig .= '!fb:' . implode(',', array_keys($thisFallbackKeys));
                }
            }

            if ($sig !== null && isset(self::$substitutedParamCache[$cacheKey][$sig])) {
                $typeNode = self::$substitutedParamCache[$cacheKey][$sig];
                $fallbackMeta = self::$substitutedParamFallbackCache[$cacheKey][$sig] ?? [0, []];
            } else {
                $concreteBound = $thisFallbackKeys !== []
                    ? array_diff_key($boundTemplates, $thisFallbackKeys)
                    : $boundTemplates;
                $fallbackMeta = TemplateManager::collectUnboundGenericArgIndices($typeNode, $concreteBound, $declaredTemplates);
                $subType = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $declaredTemplates);
                if ($subType !== $typeNode) {
                    $typeNode = SpecialTypeResolver::resolve($subType, $effectiveFunction, $thisObj);
                }

                if ($sig !== null && $cacheKey !== null) {
                    self::$substitutedParamCache[$cacheKey][$sig] = $typeNode;
                    self::$substitutedParamFallbackCache[$cacheKey][$sig] = $fallbackMeta;
                }
            }
        }

        if (ConditionalChecker::containsConditional($typeNode)) {
            $typeNode = ConditionalChecker::resolve($typeNode, $vars, $boundTemplates, $registry, $effectiveFunction);
        }

        if (
            $typeNode instanceof GenericTypeNode
            && $typeNode->type instanceof IdentifierTypeNode
            && ($typeNode->type->name === 'class-string' || strtolower($typeNode->type->name) === 'class-string')
            && isset($typeNode->genericTypes[0])
            && $typeNode->genericTypes[0] instanceof IdentifierTypeNode
            && isset($templates[$typeNode->genericTypes[0]->name])
        ) {
            return self::resolveClassStringTemplate($typeNode, $val, $paramName, $effectiveFunction, $thisObj, $templates, $classTemplates, $isSensitive);
        }

        if (self::getTemplateName($typeNode, $templates) !== null) {
            return self::resolveTemplateParam($typeNode, $val, $paramName, $effectiveFunction, $thisObj, $templates, $registry, $classTemplates, $thisOrClass);
        }

        $needsFallbackMark = false;
        $preRawBindings = null;
        $preFallbacks = null;
        $preExistingBindings = [];
        if (($fallbackMeta[0] === -1 || $fallbackMeta[1] !== []) && \is_object($val) && $typeNode instanceof GenericTypeNode) {
            $needsFallbackMark = true;
            $preRawBindings = TemplateManager::$instanceTemplateBindings !== null
                ? (TemplateManager::$instanceTemplateBindings[$val] ?? null)
                : null;
            if ($preRawBindings !== null) {
                $preFallbacks = TemplateManager::$fallbackBoundTemplates !== null
                    ? (TemplateManager::$fallbackBoundTemplates[$val] ?? null)
                    : null;
                $preExistingBindings = $preFallbacks !== null
                    ? array_diff_key($preRawBindings, $preFallbacks)
                    : $preRawBindings;
            }
        }

        if ($isByRefInvariant) {
            $prevInvariant = TemplateManager::$forceInvariantBinding;
            TemplateManager::$forceInvariantBinding = true;

            try {
                $err = $registry->validate($val, $typeNode, $effectiveFunction . '(): Argument $' . $paramName, $isSensitive);
            } finally {
                TemplateManager::$forceInvariantBinding = $prevInvariant;
            }
        } else {
            $err = $registry->validate($val, $typeNode, $effectiveFunction . '(): Argument $' . $paramName, $isSensitive);
        }
        if ($err !== null) {
            return $err;
        }

        if ($needsFallbackMark && \is_object($val) && $typeNode instanceof GenericTypeNode) {
            $postRawBindings = TemplateManager::$instanceTemplateBindings !== null
                ? (TemplateManager::$instanceTemplateBindings[$val] ?? null)
                : null;
            if ($preFallbacks !== null || $postRawBindings !== $preRawBindings) {
                TemplateManager::markFallbackReturnBindings($val, $typeNode, $fallbackMeta[1], $fallbackMeta[0], $preExistingBindings);
            }
        }

        return null;
    }

    /**
     * @param array{return: ?TypeNode, parameters: array<int, array{name: string, type: ?TypeNode, isVariadic: bool, isOptional: bool}>, aliases: array<string, TypeNode|GenericTypeAlias>, templates: array<string, TemplateTagValueNode>} $magicContract
     * @param array<int|string, mixed> $args
     */
    private static function validateMagicArguments(
        array $magicContract,
        array $args,
        string $function,
        ?object $thisObj,
        TypeValidatorRegistry $registry
    ): ?ErrorMessage {
        $templates = $magicContract['templates'];
        $aliases = $magicContract['aliases'];
        $parameters = $magicContract['parameters'];
        $argValues = array_values($args);
        $argKeys = array_keys($args);

        $boundTemplates = TemplateManager::getBoundTemplates($function, $thisObj, $templates);
        $declaredTemplates = $templates;

        foreach ($parameters as $index => $p) {
            $paramName = $p['name'];
            $typeNode = $p['type'];
            $isVariadic = $p['isVariadic'];

            if ($typeNode === null) {
                continue;
            }

            [$val, $hasVal] = self::extractMagicArgumentValue($paramName, $index, $isVariadic, $args, $argValues, $argKeys);
            if (! $hasVal) {
                continue;
            }

            if ($isVariadic) {
                $typeNode = new ArrayTypeNode($typeNode);
            }

            if ($index > 0 && $templates !== []) {
                $boundTemplates = TemplateManager::getBoundTemplates($function, $thisObj, $templates);
            }

            $err = self::validateSingleParam(
                $paramName,
                $typeNode,
                $val,
                $function,
                $thisObj,
                $templates,
                $aliases,
                $boundTemplates,
                $declaredTemplates,
                $registry,
                $templates,
                $args,
                $thisObj
            );

            if ($err !== null) {
                return $err;
            }
        }

        return null;
    }

    /**
     * @param array<int|string, mixed> $args
     * @param array<int, mixed> $argValues
     * @param array<int, int|string> $argKeys
     *
     * @return array{0: mixed, 1: bool}
     */
    private static function extractMagicArgumentValue(
        string $paramName,
        int $index,
        bool $isVariadic,
        array $args,
        array $argValues,
        array $argKeys
    ): array {
        if ($isVariadic) {
            if (\array_key_exists($paramName, $args)) {
                return [[$args[$paramName]], true];
            }

            $val = [];
            $hasVal = false;
            $count = \count($argValues);
            for ($i = $index; $i < $count; $i++) {
                if (\is_int($argKeys[$i])) {
                    $val[] = $argValues[$i];
                    $hasVal = true;
                }
            }

            return [$val, $hasVal];
        }

        if (\array_key_exists($paramName, $args)) {
            return [$args[$paramName], true];
        }

        if (\array_key_exists($index, $argValues)) {
            return [$argValues[$index], true];
        }

        return [null, false];
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     */
    private static function isClassStringTemplate(GenericTypeNode $typeNode, array $templates): bool
    {
        $baseNode = $typeNode->type;
        $baseName = $baseNode instanceof IdentifierTypeNode ? $baseNode->name : (string) $baseNode;
        if ($baseName !== 'class-string' && strtolower($baseName) !== 'class-string') {
            return false;
        }

        return isset($typeNode->genericTypes[0])
            && $typeNode->genericTypes[0] instanceof IdentifierTypeNode
            && isset($templates[$typeNode->genericTypes[0]->name]);
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function resolveClassStringTemplate(
        GenericTypeNode $typeNode,
        mixed $val,
        string $paramName,
        string $function,
        ?object $thisObj,
        array $templates,
        array $classTemplates = [],
        bool $isSensitive = false
    ): ?ErrorMessage {
        /** @var IdentifierTypeNode $innerType */
        $innerType = $typeNode->genericTypes[0];
        $templateName = $innerType->name;
        $templateNode = $templates[$templateName];
        $isClassLevelTemplate = ! TemplateManager::isMethodTemplate($function, $templateName) && isset($classTemplates[$templateName]);
        $targetObj = $isClassLevelTemplate ? $thisObj : null;

        if (! TemplateManager::isBound($function, $targetObj, $templateName)) {
            if (! \is_string($val) || ! ClassNameValidator::isValidClassString($val)) {
                $redact = $isSensitive || Config::isRedactValuesEnabled();

                return ErrorFactory::createError($function . '(): Argument $' . $paramName . ' must be a valid class-string, ' . TypeFormatter::formatGivenValue($val, $redact) . ' given');
            }

            if ($templateNode->bound !== null) {
                $boundLower = $templateNode->bound instanceof IdentifierTypeNode ? strtolower($templateNode->bound->name) : '';
                if ($boundLower !== 'object' && $boundLower !== 'mixed') {
                    $boundNode = $templateNode->bound;
                    $classNode = TemplateManager::$classNodeCache[$val] ??= new IdentifierTypeNode($val);
                    $currentBindings = TemplateManager::getBoundTemplates($function, $thisObj, $templates);
                    $allBindings = [...$currentBindings, $templateName => $classNode];

                    if (
                        TemplateManager::isFBounded($templateNode, $function)
                        || DocblockParser::typeReferencesTemplate($boundNode, $templates)
                    ) {
                        $boundNode = TemplateSubstitutor::substitute($boundNode, $allBindings);
                    }

                    $resolvedBound = SpecialTypeResolver::resolve($boundNode, $function, $thisObj);
                    if (! self::checkClassStringSatisfiesBound($val, $resolvedBound)) {
                        $redact = $isSensitive || Config::isRedactValuesEnabled();
                        $boundDisplay = (string) $resolvedBound;
                        $displayVal = $redact ? 'string given' : "'" . $val . "' given";

                        return ErrorFactory::createError($function . '(): Argument $' . $paramName . ' (class-string<' . $templateName . '>) must be a class-string of ' . $boundDisplay . ', ' . $displayVal);
                    }
                }
            }

            $classNode = TemplateManager::$classNodeCache[$val] ??= new IdentifierTypeNode($val);
            TemplateManager::bindTemplate($function, $targetObj, $templateName, $classNode);
        } else {
            $expectedTypeNode = TemplateManager::getBoundType($function, $targetObj, $templateName);
            if ($expectedTypeNode !== null) {
                if (! \is_string($val) || ! self::checkClassStringSatisfiesBound($val, $expectedTypeNode)) {
                    $redact = $isSensitive || Config::isRedactValuesEnabled();
                    $valStr = TypeFormatter::formatGivenValue($val, $redact);
                    $targetDisplay = (string) $expectedTypeNode;

                    return ErrorFactory::createError($function . '(): Argument $' . $paramName . ' must be a class-string of ' . $targetDisplay . ', ' . $valStr . ' given');
                }
            }
        }

        return null;
    }

    private static function checkClassStringSatisfiesBound(string $val, TypeNode $boundNode): bool
    {
        if ($boundNode instanceof IdentifierTypeNode) {
            $boundName = $boundNode->name;
            $lowerBound = strtolower($boundName);
            if ($lowerBound === 'object' || $lowerBound === 'mixed') {
                return true;
            }

            return is_a($val, $boundName, allow_string: true);
        }

        if ($boundNode instanceof GenericTypeNode) {
            return TemplateManager::checkVariance(new IdentifierTypeNode($val), $boundNode, GenericTypeNode::VARIANCE_COVARIANT);
        }

        if ($boundNode instanceof UnionTypeNode) {
            foreach ($boundNode->types as $unionType) {
                if (self::checkClassStringSatisfiesBound($val, $unionType)) {
                    return true;
                }
            }

            return false;
        }

        if ($boundNode instanceof IntersectionTypeNode) {
            foreach ($boundNode->types as $intersectionType) {
                if (! self::checkClassStringSatisfiesBound($val, $intersectionType)) {
                    return false;
                }
            }

            return true;
        }

        return true;
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     */
    private static function getTemplateName(TypeNode $typeNode, array $templates): ?string
    {
        if ($typeNode instanceof IdentifierTypeNode && isset($templates[$typeNode->name])) {
            return $typeNode->name;
        }

        if ($typeNode instanceof NullableTypeNode && $typeNode->type instanceof IdentifierTypeNode && isset($templates[(string) $typeNode->type])) {
            return (string) $typeNode->type;
        }

        if ($typeNode instanceof ArrayTypeNode && $typeNode->type instanceof IdentifierTypeNode && isset($templates[(string) $typeNode->type])) {
            return (string) $typeNode->type;
        }

        if ($typeNode instanceof UnionTypeNode && \count($typeNode->types) === 2) {
            $t0 = $typeNode->types[0];
            $t1 = $typeNode->types[1];

            if ($t0 instanceof IdentifierTypeNode && isset($templates[$t0->name]) && $t1 instanceof IdentifierTypeNode && strtolower($t1->name) === 'null') {
                return $t0->name;
            }
            if ($t1 instanceof IdentifierTypeNode && isset($templates[$t1->name]) && $t0 instanceof IdentifierTypeNode && strtolower($t0->name) === 'null') {
                return $t1->name;
            }
        }

        return null;
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function resolveTemplateParam(
        TypeNode $typeNode,
        mixed $val,
        string $paramName,
        string $function,
        ?object $thisObj,
        array $templates,
        TypeValidatorRegistry $registry,
        array $classTemplates = [],
        object|string|null $thisOrClass = null
    ): ?ErrorMessage {
        $templateName = self::getTemplateName($typeNode, $templates);
        if ($templateName === null || ! isset($templates[$templateName])) {
            return null;
        }

        $templateNode = $templates[$templateName];
        $isVariadic = $typeNode instanceof ArrayTypeNode;
        $isNullable = ($typeNode instanceof NullableTypeNode) || ($typeNode instanceof UnionTypeNode && self::typeContainsNull($typeNode));
        $isClassLevelTemplate = ! TemplateManager::isMethodTemplate($function, $templateName) && isset($classTemplates[$templateName]);
        $targetObjOrClass = $isClassLevelTemplate ? ($thisObj ?? $thisOrClass) : null;
        $allowsNullInBound = ($templateNode->bound !== null && self::typeContainsNull($templateNode->bound));

        if ($isNullable && $val === null) {
            if ($allowsNullInBound && ! TemplateManager::isBound($function, $targetObjOrClass, $templateName)) {
                TemplateManager::bindTemplate($function, $thisObj, $templateName, new IdentifierTypeNode('null'));
            }

            return null;
        }

        $expectedTypeNode = TemplateManager::getBoundType($function, $targetObjOrClass, $templateName);
        if ($expectedTypeNode === null) {
            return self::bindInitialTemplate(
                $val,
                $paramName,
                $function,
                $thisObj,
                $thisObj,
                $templateName,
                $templateNode,
                $isVariadic,
                $isClassLevelTemplate,
                $registry,
                $templates
            );
        }

        return self::validateBoundTemplate(
            $val,
            $paramName,
            $function,
            $thisObj,
            $targetObjOrClass,
            $templateName,
            $templateNode,
            $isVariadic,
            $isClassLevelTemplate,
            $registry,
            $expectedTypeNode
        );
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     */
    private static function bindInitialTemplate(
        mixed $val,
        string $paramName,
        string $function,
        ?object $thisObj,
        ?object $targetObj,
        string $templateName,
        TemplateTagValueNode $templateNode,
        bool $isVariadic,
        bool $isClassLevelTemplate,
        TypeValidatorRegistry $registry,
        array $templates = []
    ): ?ErrorMessage {
        $sampleVal = ($isVariadic && \is_array($val)) ? ($val[0] ?? null) : $val;
        $inferredType = TemplateManager::inferTypeFromValue($sampleVal);

        if ($templateNode->bound !== null) {
            $bPlan = self::$templateBoundPlanCache[$function][$templateName] ?? null;
            if ($bPlan === null) {
                $rawBound = $templateNode->bound;
                $hasTemplateRef = TemplateManager::isFBounded($templateNode, $function)
                    || DocblockParser::typeReferencesTemplate($rawBound, $templates);
                $boundStr = (string) $rawBound;
                $isDynamic = str_contains($boundStr, 'static') || str_contains($boundStr, '$this');
                $resolvedBound = (! $hasTemplateRef && ! $isDynamic)
                    ? SpecialTypeResolver::resolve($rawBound, $function, null)
                    : $rawBound;

                $bPlan = self::$templateBoundPlanCache[$function][$templateName] = [
                    'hasTemplateRef' => $hasTemplateRef,
                    'isDynamic' => $isDynamic,
                    'hasConst' => self::typeContainsConst($resolvedBound),
                    'resolvedBound' => $resolvedBound,
                    'mask' => (! $hasTemplateRef && ! $isDynamic) ? self::compilePrimitiveBoundMask($resolvedBound) : 0,
                ];
            }

            if (! $bPlan['hasTemplateRef'] && ! $bPlan['isDynamic']) {
                $resolvedBound = $bPlan['resolvedBound'];
                if ($bPlan['hasConst']) {
                    $inferredType = self::refineInferredTypeFromBound($sampleVal, $resolvedBound, $inferredType);
                }

                $mask = $bPlan['mask'];
                $fastOk = $mask !== 0 && (
                    (\is_string($sampleVal) && ($mask & 2) !== 0)
                    || (\is_int($sampleVal) && ($mask & 9) !== 0)
                    || (\is_object($sampleVal) && ($mask & 16) !== 0)
                    || (\is_bool($sampleVal) && ($mask & 4) !== 0)
                    || (\is_float($sampleVal) && ($mask & 8) !== 0)
                    || ($sampleVal === null && ($mask & 32) !== 0)
                    || (\is_array($sampleVal) && ($mask & 64) !== 0)
                );

                if (! $fastOk) {
                    $err = $registry->validate($sampleVal, $resolvedBound, $function . '(): Argument $' . $paramName . ' (template ' . $templateName . ')');
                    if ($err !== null) {
                        return $err;
                    }
                }
            } else {
                $boundNode = $templateNode->bound;
                $currentBindings = TemplateManager::getBoundTemplates($function, $thisObj, $templates);
                $allBindings = [...$currentBindings, $templateName => $inferredType];

                if ($bPlan['hasTemplateRef']) {
                    $boundNode = TemplateSubstitutor::substitute($boundNode, $allBindings);
                }

                $resolvedBound = SpecialTypeResolver::resolve($boundNode, $function, $thisObj);
                $inferredType = self::refineInferredTypeFromBound($sampleVal, $resolvedBound, $inferredType);

                $err = $registry->validate($sampleVal, $resolvedBound, $function . '(): Argument $' . $paramName . ' (template ' . $templateName . ')');
                if ($err !== null) {
                    return $err;
                }
            }
        }

        TemplateManager::bindTemplate($function, $targetObj, $templateName, $inferredType);

        if ($isVariadic && \is_array($val)) {
            return self::validateVariadicList(
                $val,
                $paramName,
                $function,
                $thisObj,
                $targetObj,
                $templateName,
                $templateNode,
                $inferredType,
                $isClassLevelTemplate,
                $registry
            );
        }

        return null;
    }

    private static function typeContainsConst(TypeNode $node): bool
    {
        if ($node instanceof NullableTypeNode) {
            return self::typeContainsConst($node->type);
        }

        if ($node instanceof \PHPStan\PhpDocParser\Ast\Type\ConstTypeNode) {
            return true;
        }

        if ($node instanceof IdentifierTypeNode) {
            return strtolower($node->name) === 'class-string';
        }

        if ($node instanceof GenericTypeNode) {
            $base = strtolower((string) $node->type);
            if ($base === 'key-of' || $base === 'value-of' || $base === 'class-string') {
                return true;
            }
        }

        if ($node instanceof UnionTypeNode) {
            foreach ($node->types as $member) {
                if (self::typeContainsConst($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function compilePrimitiveBoundMask(TypeNode $node): int
    {
        if ($node instanceof IdentifierTypeNode) {
            return match (strtolower($node->name)) {
                'int', 'integer' => 1,
                'string' => 2,
                'bool', 'boolean' => 4,
                'float', 'double' => 8,
                'object' => 16,
                'null' => 32,
                'array' => 64,
                'array-key' => 3,
                default => 0,
            };
        }

        if ($node instanceof UnionTypeNode) {
            $mask = 0;
            foreach ($node->types as $member) {
                if (! ($member instanceof IdentifierTypeNode)) {
                    return 0;
                }
                $bit = self::compilePrimitiveBoundMask($member);
                if ($bit === 0) {
                    return 0;
                }
                $mask |= $bit;
            }

            return $mask;
        }

        return 0;
    }

    private static function validateBoundTemplate(
        mixed $val,
        string $paramName,
        string $function,
        ?object $thisObj,
        object|string|null $targetObj,
        string $templateName,
        TemplateTagValueNode $templateNode,
        bool $isVariadic,
        bool $isClassLevelTemplate,
        TypeValidatorRegistry $registry,
        ?TypeNode $expectedTypeNode = null
    ): ?ErrorMessage {
        $expectedTypeNode ??= TemplateManager::getBoundType($function, $targetObj, $templateName);
        if ($expectedTypeNode === null) {
            return null;
        }

        $targetObjOnly = \is_object($targetObj) ? $targetObj : null;

        if ($expectedTypeNode instanceof IdentifierTypeNode) {
            $eName = $expectedTypeNode->name;
            if ($eName === $templateName) {
                $inferredType = TemplateManager::inferTypeFromValue($val);
                TemplateManager::bindTemplate($function, $targetObjOnly, $templateName, $inferredType);

                return null;
            }

            if (! $isVariadic) {
                $fastOk = match ($eName) {
                    'int', 'integer' => \is_int($val),
                    'string' => \is_string($val),
                    'bool', 'boolean' => \is_bool($val),
                    'float', 'double' => \is_float($val) || \is_int($val),
                    'array' => \is_array($val),
                    'object' => \is_object($val),
                    'mixed' => true,
                    'null' => $val === null,
                    'array-key' => \is_int($val) || \is_string($val),
                    default => \is_object($val) && ($val instanceof $eName) && $expectedTypeNode->getAttribute('typephp_recursive_alias') === null,
                };
                if ($fastOk) {
                    return null;
                }
            }
        }

        if ($isVariadic && \is_array($val)) {
            return self::validateVariadicList(
                $val,
                $paramName,
                $function,
                $thisObj,
                $targetObjOnly,
                $templateName,
                $templateNode,
                $expectedTypeNode,
                $isClassLevelTemplate,
                $registry
            );
        }

        $context = $function . '(): Argument $' . $paramName;
        $err = $registry->validate($val, $expectedTypeNode, $context . ' (template ' . $templateName . ' = ' . $expectedTypeNode . ')');

        if ($err !== null) {
            return self::tryWidenTemplate(
                $val,
                $expectedTypeNode,
                $templateNode,
                $isClassLevelTemplate,
                $function,
                $thisObj,
                $targetObjOnly,
                $templateName,
                $context,
                $err,
                $registry
            );
        }

        return null;
    }

    /**
     * @param array<mixed> $items
     */
    private static function validateVariadicList(
        array $items,
        string $paramName,
        string $function,
        ?object $thisObj,
        ?object $targetObj,
        string $templateName,
        TemplateTagValueNode $templateNode,
        TypeNode &$currentType,
        bool $isClassLevelTemplate,
        TypeValidatorRegistry $registry
    ): ?ErrorMessage {
        foreach ($items as $idx => $item) {
            $context = $function . '(): Argument $' . $paramName . '[' . $idx . ']';
            $err = $registry->validate($item, $currentType, $context . ' (template ' . $templateName . ' = ' . $currentType . ')');

            if ($err !== null) {
                $widenErr = self::tryWidenTemplate(
                    $item,
                    $currentType,
                    $templateNode,
                    $isClassLevelTemplate,
                    $function,
                    $thisObj,
                    $targetObj,
                    $templateName,
                    $context,
                    $err,
                    $registry
                );
                if ($widenErr !== null) {
                    return $widenErr;
                }
                $currentType = TemplateManager::getBoundType($function, $targetObj, $templateName) ?? $currentType;
            }
        }

        return null;
    }

    private static function tryWidenTemplate(
        mixed $val,
        TypeNode $currentType,
        TemplateTagValueNode $templateNode,
        bool $isClassLevelTemplate,
        string $function,
        ?object $thisObj,
        ?object $targetObj,
        string $templateName,
        string $context,
        ErrorMessage $originalError,
        TypeValidatorRegistry $registry
    ): ?ErrorMessage {
        if (
            $isClassLevelTemplate
            || $templateNode->bound === null
            || TemplateManager::isFBounded($templateNode, $function)
            || TemplateManager::isCallTemplateLocked($function, $templateName)
        ) {
            return $originalError;
        }

        $resolvedBound = SpecialTypeResolver::resolve($templateNode->bound, $function, $thisObj);
        $boundErr = $registry->validate($val, $resolvedBound, $context . ' (template ' . $templateName . ')');

        if ($boundErr === null) {
            $newInferred = self::refineInferredTypeFromBound(
                $val,
                $resolvedBound,
                TemplateManager::inferTypeFromValue($val)
            );
            $unifiedType = self::unifyTypes($currentType, $newInferred);
            TemplateManager::bindTemplate($function, $targetObj, $templateName, $unifiedType);

            return null;
        }

        return $originalError;
    }

    /**
     * Unifies two types into a combined UnionTypeNode, deduplicating identical member types.
     */
    private static function unifyTypes(TypeNode $type1, TypeNode $type2): TypeNode
    {
        if ($type1 === $type2) {
            return $type1;
        }

        if ($type1 instanceof IdentifierTypeNode && $type2 instanceof IdentifierTypeNode && $type1->name === $type2->name) {
            return $type1;
        }

        if ($type1 instanceof UnionTypeNode && $type2 instanceof IdentifierTypeNode) {
            $t2Name = $type2->name;
            foreach ($type1->types as $member) {
                if ($member instanceof IdentifierTypeNode && $member->name === $t2Name) {
                    return $type1;
                }
            }
        }

        if ((string) $type1 === (string) $type2) {
            return $type1;
        }

        $types = [];
        if ($type1 instanceof UnionTypeNode) {
            $types = $type1->types;
        } else {
            $types[] = $type1;
        }

        if ($type2 instanceof UnionTypeNode) {
            foreach ($type2->types as $t) {
                $types[] = $t;
            }
        } else {
            $types[] = $type2;
        }

        $unique = [];
        $deduped = [];
        foreach ($types as $t) {
            $str = (string) $t;
            if (! isset($unique[$str])) {
                $unique[$str] = true;
                $deduped[] = $t;
            }
        }

        return \count($deduped) === 1 ? $deduped[0] : new UnionTypeNode($deduped);
    }

    private static function typeContainsNull(TypeNode $node): bool
    {
        if ($node instanceof NullableTypeNode) {
            return true;
        }

        if ($node instanceof IdentifierTypeNode && strtolower($node->name) === 'null') {
            return true;
        }

        if ($node instanceof UnionTypeNode) {
            foreach ($node->types as $t) {
                if (self::typeContainsNull($t)) {
                    return true;
                }
            }
        }

        return false;
    }
}
