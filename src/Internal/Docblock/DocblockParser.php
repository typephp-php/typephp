<?php

declare(strict_types=1);

namespace TypePHP\Internal\Docblock;

use PHPStan\PhpDocParser\Ast\PhpDoc\MethodTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeUnsealedTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\OffsetAccessTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Checker\ConditionalChecker;
use TypePHP\Internal\Checker\InlineChecker;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Generics\TemplateSubstitutor;
use TypePHP\Internal\Resolver\HierarchyResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\FileFilter;
use TypePHP\Internal\Util\StubManager;
use TypePHP\Internal\Validator\TypeValidatorRegistry;

/**
 * @phpstan-type FunctionContract array{
 *     types: array<string, TypeNode>,
 *     constrainedTypes?: array<string, TypeNode>,
 *     paramConditionals?: array<string, true>,
 *     paramOuts: array<string, TypeNode>,
 *     byRefInvariantParams?: array<string, true>,
 *     selfOut: ?TypeNode,
 *     templates: array<string, TemplateTagValueNode>,
 *     classTemplates: array<string, TemplateTagValueNode>,
 *     allTemplates?: array<string, TemplateTagValueNode>,
 *     return: ?TypeNode,
 *     aliases: array<string, TypeNode|GenericTypeAlias>,
 *     sensitiveParams: array<string, bool>,
 *     hasParamContract: bool,
 *     hasParamOutContract: bool,
 *     hasSelfOutContract: bool,
 *     hasReturnContract: bool,
 *     paramsUseGenerics: bool,
 *     paramsAreDynamic: bool,
 *     returnUsesGenerics: bool,
 *     returnUsesMethodTemplates: bool,
 *     returnIsThis: bool,
 *     returnIsDynamic: bool,
 *     allParamsUnconstrained: bool,
 *     returnUnconstrained: bool,
 *     returnHasConditional?: bool,
 *     returnAllowsNull?: bool,
 *     paramsAreSimple?: bool,
 *     hasCrossReferencedBounds?: bool,
 *     paramsNeedPreInference?: bool,
 *     isSimple: bool
 * }
 *
 * @internal Main orchestrator parsing and caching PHPDoc contracts (@param, @param-out, @return, @template, @phpstan-type, @var, stubs).
 */
final class DocblockParser
{
    /**
     * Cache for resolved contract metadata.
     *
     * @var array<string, FunctionContract>
     */
    private static array $cache = [];

    /**
     * 2D Cache for resolved class property types: [$className][$propertyName] => ?TypeNode.
     *
     * @var array<string, array<string, ?TypeNode>>
     */
    private static array $propertyCache = [];

    /**
     * 2D Cache for resolved magic method contracts: [$className][$methodName] => ?array{...}.
     *
     * @var array<string, array<string, ?array{return: ?TypeNode, parameters: array<int, array{name: string, type: ?TypeNode, isVariadic: bool, isOptional: bool}>, aliases: array<string, TypeNode|GenericTypeAlias>, templates: array<string, TemplateTagValueNode>}>>
     */
    private static array $magicMethodCache = [];

    /**
     * In-memory cache for class-level templates and aliases per class name.
     *
     * @var array<string, array{templates: array<string, TemplateTagValueNode>, aliases: array<string, TypeNode|GenericTypeAlias>}>
     */
    private static array $classLevelDocCache = [];

    /**
     * In-memory metadata for registered closure/arrow-function contracts.
     *
     * @var array<string, array{file: string, line: int, namespace: string, enclosingClass: ?string}>
     */
    private static array $closureMeta = [];

    private const MAX_GENERIC_ALIAS_EXPANSION_DEPTH = 12;

    /**
     * Fast O(1) lookup matrix for scalar refinements compatible with PHP native built-in types.
     *
     * @var array<string, array<string, bool>>
     */
    private const BUILTIN_REFINEMENTS = [
        'int' => [
            'positive-int' => true,
            'negative-int' => true,
            'non-positive-int' => true,
            'non-negative-int' => true,
            'non-zero-int' => true,
            'unsigned-int' => true,
        ],
        'integer' => [
            'positive-int' => true,
            'negative-int' => true,
            'non-positive-int' => true,
            'non-negative-int' => true,
            'non-zero-int' => true,
            'unsigned-int' => true,
        ],
        'string' => [
            'non-empty-string' => true,
            'numeric-string' => true,
            'lowercase-string' => true,
            'non-empty-lowercase-string' => true,
            'uppercase-string' => true,
            'non-empty-uppercase-string' => true,
            'class-string' => true,
            'interface-string' => true,
            'trait-string' => true,
            'enum-string' => true,
            'callable-string' => true,
            'literal-string' => true,
            'truthy-string' => true,
            'non-falsy-string' => true,
        ],
        'float' => [
            'positive-float' => true,
            'negative-float' => true,
            'non-positive-float' => true,
            'non-negative-float' => true,
            'non-zero-float' => true,
            'finite-float' => true,
            'double' => true,
        ],
        'double' => [
            'positive-float' => true,
            'negative-float' => true,
            'non-positive-float' => true,
            'non-negative-float' => true,
            'non-zero-float' => true,
            'finite-float' => true,
            'double' => true,
        ],
        'bool' => [
            'true' => true,
            'false' => true,
            'boolean' => true,
        ],
        'boolean' => [
            'true' => true,
            'false' => true,
            'boolean' => true,
        ],
    ];

    /**
     * 2D Cache for resolved magic property contracts: [$className][$propertyName] => ?array.
     *
     * @var array<string, array<string, ?array{readable: bool, writable: bool, readType: ?TypeNode, writeType: ?TypeNode}>>
     */
    private static array $magicPropertyContractCache = [];

    /**
     * Resets the contract, property, and class-level docblock caches.
     */
    public static function reset(): void
    {
        self::$cache = [];
        self::$propertyCache = [];
        self::$magicMethodCache = [];
        self::$classLevelDocCache = [];
        self::$magicPropertyContractCache = [];
        self::$closureMeta = [];
        InlineChecker::reset();
        DocblockExtractor::reset();
        FileFilter::reset();
        TypeValidatorRegistry::reset();
        StubManager::reset();
        SpecialTypeResolver::reset();
    }

    /**
     * Recursively locates any proven InvalidGenericAliasBoundTypeNode inside a PHPDoc AST node.
     */
    public static function findBoundViolation(\PHPStan\PhpDocParser\Ast\Node $node): ?InvalidGenericAliasBoundTypeNode
    {
        if ($node instanceof IdentifierTypeNode || $node instanceof \PHPStan\PhpDocParser\Ast\Type\ConstTypeNode) {
            return null;
        }

        if ($node instanceof InvalidGenericAliasBoundTypeNode) {
            return $node;
        }

        if ($node instanceof BoundedAliasTypeNode) {
            return self::findBoundViolation($node->inner);
        }

        if ($node instanceof NullableTypeNode || $node instanceof ArrayTypeNode) {
            return self::findBoundViolation($node->type);
        }

        if ($node instanceof TemplateDeclarationTypeNode) {
            return self::findBoundViolation($node->bound);
        }

        if ($node instanceof GenericTypeNode) {
            foreach ($node->genericTypes as $gt) {
                $found = self::findBoundViolation($gt);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $member) {
                $found = self::findBoundViolation($member);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        }

        if ($node instanceof ArrayShapeNode) {
            foreach ($node->items as $item) {
                $found = self::findBoundViolation($item->valueType);
                if ($found !== null) {
                    return $found;
                }
            }

            if ($node->unsealedType !== null) {
                if ($node->unsealedType->keyType !== null) {
                    $found = self::findBoundViolation($node->unsealedType->keyType);
                    if ($found !== null) {
                        return $found;
                    }
                }

                return self::findBoundViolation($node->unsealedType->valueType);
            }

            return null;
        }

        if ($node instanceof ObjectShapeNode) {
            foreach ($node->items as $item) {
                $found = self::findBoundViolation($item->valueType);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        }

        if ($node instanceof OffsetAccessTypeNode) {
            return self::findBoundViolation($node->type) ?? self::findBoundViolation($node->offset);
        }

        return null;
    }

    /**
     * Checks recursively whether an AST TypeNode references any declared generic templates.
     *
     * @param array<string, mixed> $templateNames
     */
    public static function typeReferencesTemplate(?TypeNode $node, array $templateNames): bool
    {
        if ($node === null || $templateNames === []) {
            return false;
        }

        while ($node instanceof ArrayTypeNode || $node instanceof NullableTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof BoundedAliasTypeNode) {
            if (self::typeReferencesTemplate($node->inner, $templateNames)) {
                return true;
            }
            foreach ($node->constraints as $constraint) {
                if (
                    self::typeReferencesTemplate($constraint['arg'], $templateNames)
                    || self::typeReferencesTemplate($constraint['bound'], $templateNames)
                ) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof IdentifierTypeNode) {
            return isset($templateNames[$node->name]);
        }

        if ($node instanceof TemplateDeclarationTypeNode) {
            return self::typeReferencesTemplate($node->bound, $templateNames);
        }

        if ($node instanceof GenericTypeNode) {
            if (isset($templateNames[(string) $node->type])) {
                return true;
            }

            $isClassStringMap = $node->type instanceof IdentifierTypeNode
                && strtolower($node->type->name) === 'class-string-map';
            $argTemplates = $templateNames;

            foreach ($node->genericTypes as $idx => $gt) {
                if ($idx === 0 && $gt instanceof TemplateDeclarationTypeNode) {
                    if (self::typeReferencesTemplate($gt->bound, $templateNames)) {
                        return true;
                    }
                    unset($argTemplates[$gt->name]);

                    continue;
                }

                if ($idx === 0 && $isClassStringMap && $gt instanceof IdentifierTypeNode) {
                    unset($argTemplates[$gt->name]);

                    continue;
                }

                if (self::typeReferencesTemplate($gt, $argTemplates)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof ConditionalTypeNode) {
            return self::typeReferencesTemplate($node->subjectType, $templateNames)
                || self::typeReferencesTemplate($node->targetType, $templateNames)
                || self::typeReferencesTemplate($node->if, $templateNames)
                || self::typeReferencesTemplate($node->else, $templateNames);
        }

        if ($node instanceof ConditionalTypeForParameterNode) {
            return self::typeReferencesTemplate($node->targetType, $templateNames)
                || self::typeReferencesTemplate($node->if, $templateNames)
                || self::typeReferencesTemplate($node->else, $templateNames);
        }

        if ($node instanceof OffsetAccessTypeNode) {
            return self::typeReferencesTemplate($node->type, $templateNames)
                || self::typeReferencesTemplate($node->offset, $templateNames);
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $t) {
                if (self::typeReferencesTemplate($t, $templateNames)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof ArrayShapeNode) {
            foreach ($node->items as $item) {
                if (self::typeReferencesTemplate($item->valueType, $templateNames)) {
                    return true;
                }
            }

            if ($node->unsealedType !== null) {
                $valTemplates = $templateNames;
                if ($node->unsealedType->keyType !== null) {
                    if (self::typeReferencesTemplate($node->unsealedType->keyType, $templateNames)) {
                        return true;
                    }
                    if ($node->unsealedType->keyType instanceof TemplateDeclarationTypeNode) {
                        unset($valTemplates[$node->unsealedType->keyType->name]);
                    }
                }

                return self::typeReferencesTemplate($node->unsealedType->valueType, $valTemplates);
            }

            return false;
        }

        if ($node instanceof ObjectShapeNode) {
            foreach ($node->items as $item) {
                if (self::typeReferencesTemplate($item->valueType, $templateNames)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof CallableTypeNode) {
            foreach ($node->parameters as $p) {
                if (self::typeReferencesTemplate($p->type, $templateNames)) {
                    return true;
                }
            }

            return self::typeReferencesTemplate($node->returnType, $templateNames);
        }

        return false;
    }

    /**
     * Checks if a native PHP reflection type is a non-nullable `array`.
     */
    private static function isNativeNonNullArrayType(?\ReflectionType $type): bool
    {
        return $type instanceof \ReflectionNamedType
            && strtolower($type->getName()) === 'array'
            && ! $type->allowsNull();
    }

    /**
     * Checks if a TypeNode represents an unconstrained type (mixed, or bare array when natively guaranteed).
     */
    private static function isUnconstrainedType(TypeNode $typeNode, bool $isNativelyNonNullArray = false): bool
    {
        if (! ($typeNode instanceof IdentifierTypeNode)) {
            return false;
        }
        $lower = strtolower($typeNode->name);

        return $lower === 'mixed' || ($isNativelyNonNullArray && $lower === 'array');
    }

    /**
     * @param array<string, TypeNode> $types
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, TemplateTagValueNode> $methodTemplates
     * @param array<string, TemplateTagValueNode> $allTemplates
     * @param array<string, true> $nativeArrayParams
     *
     * @return array{
     *     constrainedTypes: array<string, TypeNode>,
     *     paramConditionals: array<string, true>,
     *     allParamsUnconstrained: bool,
     *     returnUnconstrained: bool,
     *     returnHasConditional: bool,
     *     returnAllowsNull: bool,
     *     isSimple: bool,
     *     paramsAreSimple: bool,
     *     hasCrossReferencedBounds: bool,
     *     paramsNeedPreInference: bool
     * }
     */
    private static function computeContractFlags(
        array $types,
        ?TypeNode $returnType,
        bool $paramsUseGenerics,
        bool $returnUsesGenerics,
        array $aliases,
        array $methodTemplates,
        bool $paramsAreDynamic = false,
        array $allTemplates = [],
        bool $returnIsThis = false,
        array $nativeArrayParams = [],
        bool $isNativeArrayReturn = false
    ): array {
        $constrainedTypes = [];
        $paramConditionals = [];
        $paramsNeedPreInference = false;

        foreach ($types as $paramName => $tNode) {
            if (! ($tNode instanceof IdentifierTypeNode) && ConditionalChecker::containsConditional($tNode)) {
                $paramConditionals[$paramName] = true;
                $constrainedTypes[$paramName] = $tNode;
            } elseif (! self::isUnconstrainedType($tNode, isset($nativeArrayParams[$paramName]))) {
                $constrainedTypes[$paramName] = $tNode;
            }

            if (! $paramsNeedPreInference) {
                $inner = $tNode;
                while ($inner instanceof NullableTypeNode) {
                    $inner = $inner->type;
                }
                if (! ($inner instanceof IdentifierTypeNode)) {
                    if ($inner instanceof GenericTypeNode) {
                        $base = strtolower((string) $inner->type);
                        if (! \in_array($base, ['class-string', 'int', 'integer', 'float', 'double', 'int-mask', 'int-mask-of', 'key-of', 'value-of', 'new'], true)) {
                            $paramsNeedPreInference = true;
                        }
                    } else {
                        $paramsNeedPreInference = true;
                    }
                }
            }
        }

        $allParamsUnconstrained = ($constrainedTypes === []);

        $returnUnconstrained = false;
        $returnHasConditional = false;
        if ($returnType instanceof IdentifierTypeNode) {
            $returnUnconstrained = self::isUnconstrainedType($returnType, $isNativeArrayReturn);
        } elseif ($returnType !== null) {
            $returnHasConditional = ConditionalChecker::containsConditional($returnType);
        }

        $returnAllowsNull = $returnType !== null
            && ! $returnIsThis
            && ! $returnHasConditional
            && self::typeContainsNull($returnType);

        $paramsAreSimple = ! $paramsUseGenerics
            && ! $paramsAreDynamic
            && \count($aliases) === 0
            && \count($methodTemplates) === 0;

        $isSimple = $paramsAreSimple && ! $returnUsesGenerics;

        $hasCrossReferencedBounds = false;
        if ($allTemplates !== []) {
            foreach ($allTemplates as $templateNode) {
                if ($templateNode->bound !== null && self::typeReferencesTemplate($templateNode->bound, $allTemplates)) {
                    $hasCrossReferencedBounds = true;

                    break;
                }
            }
        }

        return [
            'constrainedTypes' => $constrainedTypes,
            'paramConditionals' => $paramConditionals,
            'allParamsUnconstrained' => $allParamsUnconstrained,
            'returnUnconstrained' => $returnUnconstrained,
            'returnHasConditional' => $returnHasConditional,
            'returnAllowsNull' => $returnAllowsNull,
            'isSimple' => $isSimple,
            'paramsAreSimple' => $paramsAreSimple,
            'hasCrossReferencedBounds' => $hasCrossReferencedBounds,
            'paramsNeedPreInference' => $paramsNeedPreInference,
        ];
    }

    /**
     * Parses PHPDoc contracts for a function or class method.
     *
     * @return FunctionContract
     */
    public static function parse(string $function): array
    {
        if (isset(self::$cache[$function])) {
            return self::$cache[$function];
        }

        try {
            if (str_contains($function, '::')) {
                [$className, $methodName] = explode('::', $function, 2);

                if (class_exists($className, false) || class_exists($className) || interface_exists($className) || trait_exists($className) || enum_exists($className)) {
                    /** @var class-string<object> $className */
                    $refClass = new \ReflectionClass($className);
                    if ($refClass->hasMethod($methodName)) {
                        $ref = $refClass->getMethod($methodName);
                        $contract = self::parseMethod($ref, $refClass);
                    } else {
                        $classTemplates = [];
                        $aliases = [];
                        self::parseClassLevelDocs($refClass, $classTemplates, $aliases);
                        $contract = [
                            'types' => [],
                            'constrainedTypes' => [],
                            'paramConditionals' => [],
                            'paramOuts' => [],
                            'byRefInvariantParams' => [],
                            'selfOut' => null,
                            'templates' => [],
                            'classTemplates' => $classTemplates,
                            'return' => null,
                            'aliases' => $aliases,
                            'sensitiveParams' => [],
                            'hasParamContract' => false,
                            'hasParamOutContract' => false,
                            'hasSelfOutContract' => false,
                            'hasReturnContract' => false,
                            'paramsUseGenerics' => false,
                            'paramsAreDynamic' => false,
                            'returnUsesGenerics' => false,
                            'returnUsesMethodTemplates' => false,
                            'returnIsThis' => false,
                            'returnIsDynamic' => false,
                            'allParamsUnconstrained' => true,
                            'returnUnconstrained' => false,
                            'returnHasConditional' => false,
                            'isSimple' => true,
                        ];
                    }
                } else {
                    $contract = [
                        'types' => [],
                        'constrainedTypes' => [],
                        'paramConditionals' => [],
                        'paramOuts' => [],
                        'byRefInvariantParams' => [],
                        'selfOut' => null,
                        'templates' => [],
                        'classTemplates' => [],
                        'return' => null,
                        'aliases' => [],
                        'sensitiveParams' => [],
                        'hasParamContract' => false,
                        'hasParamOutContract' => false,
                        'hasSelfOutContract' => false,
                        'hasReturnContract' => false,
                        'paramsUseGenerics' => false,
                        'paramsAreDynamic' => false,
                        'returnUsesGenerics' => false,
                        'returnUsesMethodTemplates' => false,
                        'returnIsThis' => false,
                        'returnIsDynamic' => false,
                        'allParamsUnconstrained' => true,
                        'returnUnconstrained' => false,
                        'returnHasConditional' => false,
                        'isSimple' => true,
                    ];
                }
            } else {
                $ref = new \ReflectionFunction($function);
                $contract = self::parseFunction($ref);
            }
        } catch (\ReflectionException $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            $contract = [
                'types' => [],
                'constrainedTypes' => [],
                'paramConditionals' => [],
                'paramOuts' => [],
                'byRefInvariantParams' => [],
                'selfOut' => null,
                'templates' => [],
                'classTemplates' => [],
                'return' => null,
                'aliases' => [],
                'sensitiveParams' => [],
                'hasParamContract' => false,
                'hasParamOutContract' => false,
                'hasSelfOutContract' => false,
                'hasReturnContract' => false,
                'paramsUseGenerics' => false,
                'paramsAreDynamic' => false,
                'returnUsesGenerics' => false,
                'returnUsesMethodTemplates' => false,
                'returnIsThis' => false,
                'returnIsDynamic' => false,
                'allParamsUnconstrained' => true,
                'returnUnconstrained' => false,
                'returnHasConditional' => false,
                'isSimple' => true,
            ];
        }

        return self::$cache[$function] = $contract;
    }

    /**
     * Extracts and returns all class-level templates for a given class.
     *
     * @return array<string, TemplateTagValueNode>
     */
    public static function parseClassTemplates(string $className): array
    {
        if (isset(self::$classLevelDocCache[$className])) {
            return self::$classLevelDocCache[$className]['templates'];
        }

        if (! class_exists($className, false) && ! class_exists($className) && ! interface_exists($className, false) && ! interface_exists($className) && ! trait_exists($className, false) && ! trait_exists($className) && ! enum_exists($className, false) && ! enum_exists($className)) {
            return [];
        }

        try {
            /** @var class-string<object> $className */
            $refClass = new \ReflectionClass($className);
            $aliases = [];
            $classTemplates = [];
            self::parseClassLevelDocs($refClass, $classTemplates, $aliases);

            return $classTemplates;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return [];
        }
    }

    /**
     * Parses and resolves the @var or @property docblock for a given class property with zero-allocation 2D caching.
     */
    public static function parseProperty(string $className, string $propertyName): ?TypeNode
    {
        if (isset(self::$propertyCache[$className][$propertyName]) || \array_key_exists($propertyName, self::$propertyCache[$className] ?? [])) {
            return self::$propertyCache[$className][$propertyName];
        }

        if (! class_exists($className, false) && ! class_exists($className) && ! trait_exists($className, false) && ! trait_exists($className) && ! interface_exists($className, false) && ! interface_exists($className) && ! enum_exists($className, false) && ! enum_exists($className)) {
            return self::$propertyCache[$className][$propertyName] = null;
        }

        try {
            /** @var class-string<object> $className */
            $refClass = new \ReflectionClass($className);

            $resolved = self::findDeclaredPropertyDoc($refClass, $propertyName);
            $doc = $resolved['doc'] ?? false;
            $declaringClass = $resolved['declaringClass'] ?? null;
            $typeNode = null;
            $isMagicProperty = false;

            if ($doc === false && Config::isMagicPropertiesEnabled()) {
                $magicResolved = self::findMagicPropertyDoc($refClass, $propertyName);
                if ($magicResolved !== null) {
                    $doc = $magicResolved['doc'];
                    $declaringClass = $magicResolved['declaringClass'];
                    $typeNode = $magicResolved['typeNode'];
                    $isMagicProperty = true;
                }
            }

            if ($doc === false && $typeNode === null && $refClass->hasProperty($propertyName)) {
                $refProp = $refClass->getProperty($propertyName);
                if ($refProp->isPromoted() && $refClass->hasMethod('__construct')) {
                    $ctorTarget = $refClass->getName() . '::__construct';
                    $ctorContract = self::parse($ctorTarget);
                    if (isset($ctorContract['types'][$propertyName])) {
                        return self::$propertyCache[$className][$propertyName] = $ctorContract['types'][$propertyName];
                    }
                }
            }

            if ($doc === false || $declaringClass === null || self::shouldIgnoreDoc($doc)) {
                return self::$propertyCache[$className][$propertyName] = null;
            }

            if (! $isMagicProperty) {
                $phpDocNode = DocblockExtractor::parseDocString($doc);
                $varTags = DocblockExtractor::getVarTags($phpDocNode);

                if (\count($varTags) === 0) {
                    return self::$propertyCache[$className][$propertyName] = null;
                }

                $typeNode = $varTags[0]->type;
            }

            if ($typeNode === null) {
                return self::$propertyCache[$className][$propertyName] = null;
            }

            $aliases = [];
            $classTemplates = [];
            self::parseClassLevelDocs($refClass, $classTemplates, $aliases);
            if ($declaringClass->getName() !== $refClass->getName()) {
                self::parseClassLevelDocs($declaringClass, $classTemplates, $aliases);
            }

            if (! $isMagicProperty) {
                $phpDocNode = DocblockExtractor::parseDocString($doc);
                DocblockExtractor::extractAliases($phpDocNode, $aliases, $declaringClass);
            }

            $typeNode = self::substituteAliases($typeNode, $aliases, [], $declaringClass);
            /** @var array<string, true> $ignoredTemplateNames */
            $ignoredTemplateNames = $classTemplates !== [] ? array_fill_keys(array_keys($classTemplates), true) : [];
            $resolvedNode = SpecialTypeResolver::resolve($typeNode, $declaringClass, null, $ignoredTemplateNames);

            return self::$propertyCache[$className][$propertyName] = $resolvedNode;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return self::$propertyCache[$className][$propertyName] = null;
        }
    }

    /**
     * Resolves access permissions and types for magic @property annotations with zero-allocation 2D caching.
     *
     * @return array{readable: bool, writable: bool, readType: ?TypeNode, writeType: ?TypeNode}|null
     */
    public static function parseMagicPropertyContract(string $className, string $propertyName): ?array
    {
        if (isset(self::$magicPropertyContractCache[$className][$propertyName]) || \array_key_exists($propertyName, self::$magicPropertyContractCache[$className] ?? [])) {
            return self::$magicPropertyContractCache[$className][$propertyName];
        }

        if (! class_exists($className, false) && ! class_exists($className) && ! trait_exists($className) && ! interface_exists($className)) {
            return self::$magicPropertyContractCache[$className][$propertyName] = null;
        }

        try {
            /** @var class-string<object> $className */
            $refClass = new \ReflectionClass($className);
            $classHierarchy = HierarchyResolver::getClassHierarchy($refClass);

            foreach ($classHierarchy as $hierClass) {
                $hierClassName = $hierClass->getName();
                $fileName = $hierClass->getFileName();
                $stubDoc = StubManager::getClassDoc($hierClassName);

                if ($stubDoc === null && $hierClass !== $refClass && FileFilter::isFileExcluded($fileName !== false ? $fileName : null)) {
                    continue;
                }

                $classDoc = $stubDoc ?? $hierClass->getDocComment();
                if ($classDoc !== false && $classDoc !== null) {
                    $contract = DocblockExtractor::extractMagicPropertyContract($classDoc, $propertyName);
                    if ($contract !== null) {
                        $aliases = [];
                        $classTemplates = [];
                        self::parseClassLevelDocs($hierClass, $classTemplates, $aliases);
                        /** @var array<string, true> $ignoredTemplateNames */
                        $ignoredTemplateNames = $classTemplates !== [] ? array_fill_keys(array_keys($classTemplates), true) : [];

                        if ($contract['readType'] !== null) {
                            $contract['readType'] = SpecialTypeResolver::resolve(
                                self::substituteAliases($contract['readType'], $aliases, [], $hierClass),
                                $hierClass,
                                null,
                                $ignoredTemplateNames
                            );
                        }

                        if ($contract['writeType'] !== null) {
                            $contract['writeType'] = SpecialTypeResolver::resolve(
                                self::substituteAliases($contract['writeType'], $aliases, [], $hierClass),
                                $hierClass,
                                null,
                                $ignoredTemplateNames
                            );
                        }

                        return self::$magicPropertyContractCache[$className][$propertyName] = $contract;
                    }
                }
            }

            return self::$magicPropertyContractCache[$className][$propertyName] = null;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return self::$magicPropertyContractCache[$className][$propertyName] = null;
        }
    }

    /**
     * @param \ReflectionClass<object> $refClass
     *
     * @return array{doc: string, declaringClass: \ReflectionClass<object>}|null
     */
    public static function findDeclaredPropertyDoc(\ReflectionClass $refClass, string $propertyName): ?array
    {
        $current = $refClass;
        while ($current !== false) {
            $className = $current->getName();
            $stubDoc = StubManager::getPropertyDoc($className, $propertyName);
            if ($stubDoc !== null) {
                return ['doc' => $stubDoc, 'declaringClass' => $current];
            }

            foreach (self::getTraitsRecursive($current) as $trait) {
                if ($trait->hasProperty($propertyName)) {
                    $traitProp = $trait->getProperty($propertyName);
                    $declaringClass = $traitProp->getDeclaringClass();
                    $doc = $traitProp->getDocComment();
                    if ($doc === false && $declaringClass->getName() !== $trait->getName() && $declaringClass->hasProperty($propertyName)) {
                        $doc = $declaringClass->getProperty($propertyName)->getDocComment();
                    }
                    if ($doc !== false) {
                        return ['doc' => $doc, 'declaringClass' => $declaringClass];
                    }
                }
            }

            if ($current->hasProperty($propertyName)) {
                $refProp = $current->getProperty($propertyName);
                if ($refProp->getDeclaringClass()->getName() === $current->getName()) {
                    $doc = $refProp->getDocComment();
                    if ($doc !== false) {
                        return ['doc' => $doc, 'declaringClass' => $refProp->getDeclaringClass()];
                    }
                }
            }
            $parent = $current->getParentClass();
            $current = $parent !== false ? $parent : false;
        }

        foreach ($refClass->getInterfaces() as $interface) {
            $interfaceName = $interface->getName();
            $stubDoc = StubManager::getPropertyDoc($interfaceName, $propertyName);
            if ($stubDoc !== null) {
                return ['doc' => $stubDoc, 'declaringClass' => $interface];
            }

            if ($interface->hasProperty($propertyName)) {
                $interfaceProp = $interface->getProperty($propertyName);
                $doc = $interfaceProp->getDocComment();
                if ($doc !== false) {
                    return ['doc' => $doc, 'declaringClass' => $interfaceProp->getDeclaringClass()];
                }
            }
        }

        return null;
    }

    /**
     * Recursively collects all traits used by a class or trait, deepest (innermost) first.
     *
     * @param \ReflectionClass<object> $class
     * @param array<string, bool> $visited
     *
     * @return array<string, \ReflectionClass<object>>
     */
    private static function getTraitsRecursive(\ReflectionClass $class, array &$visited = []): array
    {
        $traits = [];
        foreach ($class->getTraits() as $trait) {
            $name = $trait->getName();
            if (isset($visited[$name])) {
                continue;
            }
            $visited[$name] = true;

            foreach (self::getTraitsRecursive($trait, $visited) as $nestedName => $nestedTrait) {
                if (! isset($traits[$nestedName])) {
                    $traits[$nestedName] = $nestedTrait;
                }
            }

            if (! isset($traits[$name])) {
                $traits[$name] = $trait;
            }
        }

        return $traits;
    }

    /**
     * @param \ReflectionClass<object> $refClass
     *
     * @return array{doc: string, declaringClass: \ReflectionClass<object>, typeNode: TypeNode}|null
     */
    private static function findMagicPropertyDoc(\ReflectionClass $refClass, string $propertyName): ?array
    {
        $className = $refClass->getName();
        $contract = self::parseMagicPropertyContract($className, $propertyName);
        if ($contract !== null) {
            $typeNode = $contract['writeType'] ?? $contract['readType'];
            if ($typeNode !== null) {
                return [
                    'doc' => '',
                    'declaringClass' => $refClass,
                    'typeNode' => $typeNode,
                ];
            }
        }

        return null;
    }

    /**
     * Parses and resolves a class-level @method docblock for __call / __callStatic with zero-allocation 2D caching.
     *
     * @return array{return: ?TypeNode, parameters: array<int, array{name: string, type: ?TypeNode, isVariadic: bool, isOptional: bool}>, aliases: array<string, TypeNode|GenericTypeAlias>, templates: array<string, TemplateTagValueNode>}|null
     */
    public static function parseMagicMethod(string $className, string $methodName): ?array
    {
        if (isset(self::$magicMethodCache[$className][$methodName]) || \array_key_exists($methodName, self::$magicMethodCache[$className] ?? [])) {
            return self::$magicMethodCache[$className][$methodName];
        }

        if (! class_exists($className, false) && ! class_exists($className) && ! trait_exists($className, false) && ! trait_exists($className) && ! interface_exists($className, false) && ! interface_exists($className) && ! enum_exists($className, false) && ! enum_exists($className)) {
            return self::$magicMethodCache[$className][$methodName] = null;
        }

        try {
            /** @var class-string<object> $className */
            $refClass = new \ReflectionClass($className);

            $resolved = self::findMagicMethodDoc($refClass, $methodName);
            if ($resolved === null) {
                return self::$magicMethodCache[$className][$methodName] = null;
            }

            $doc = $resolved['doc'];
            $declaringClass = $resolved['declaringClass'];
            $methodTag = $resolved['methodTag'];

            if (self::shouldIgnoreDoc($doc)) {
                return self::$magicMethodCache[$className][$methodName] = null;
            }

            $aliases = [];
            $classTemplates = [];
            self::parseClassLevelDocs($declaringClass, $classTemplates, $aliases);
            /** @var array<string, true> $ignoredTemplateNames */
            $ignoredTemplateNames = $classTemplates !== [] ? array_fill_keys(array_keys($classTemplates), true) : [];

            $phpDocNode = DocblockExtractor::parseDocString($doc);
            DocblockExtractor::extractAliases($phpDocNode, $aliases, $declaringClass);

            $resolvedReturn = null;
            if ($methodTag->returnType !== null) {
                $subReturn = self::substituteAliases($methodTag->returnType, $aliases, [], $declaringClass);
                $resolvedReturn = SpecialTypeResolver::resolve($subReturn, $declaringClass, null, $ignoredTemplateNames);
            }

            $resolvedParams = self::resolveMagicParameters($methodTag, $declaringClass, $aliases, $ignoredTemplateNames);

            return self::$magicMethodCache[$className][$methodName] = [
                'return' => $resolvedReturn,
                'parameters' => $resolvedParams,
                'aliases' => $aliases,
                'templates' => $classTemplates,
            ];
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return self::$magicMethodCache[$className][$methodName] = null;
        }
    }

    /**
     * @param \ReflectionClass<object> $refClass
     *
     * @return array{doc: string, declaringClass: \ReflectionClass<object>, methodTag: MethodTagValueNode}|null
     */
    private static function findMagicMethodDoc(\ReflectionClass $refClass, string $methodName): ?array
    {
        $classHierarchy = HierarchyResolver::getClassHierarchy($refClass);

        foreach ($classHierarchy as $hierClass) {
            $className = $hierClass->getName();
            $fileName = $hierClass->getFileName();
            $stubDoc = StubManager::getClassDoc($className);

            if ($stubDoc === null && $hierClass !== $refClass && FileFilter::isFileExcluded($fileName !== false ? $fileName : null)) {
                continue;
            }

            $classDoc = $stubDoc ?? $hierClass->getDocComment();
            if ($classDoc !== false && $classDoc !== null) {
                $tag = DocblockExtractor::extractMagicMethodContract($classDoc, $methodName);
                if ($tag !== null) {
                    return [
                        'doc' => $classDoc,
                        'declaringClass' => $hierClass,
                        'methodTag' => $tag,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param \ReflectionClass<object> $declaringClass
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, true> $ignoredTemplateNames
     *
     * @return array<int, array{name: string, type: ?TypeNode, isVariadic: bool, isOptional: bool}>
     */
    private static function resolveMagicParameters(
        MethodTagValueNode $methodTag,
        \ReflectionClass $declaringClass,
        array $aliases,
        array $ignoredTemplateNames = []
    ): array {
        $resolvedParams = [];

        foreach ($methodTag->parameters as $p) {
            $pType = $p->type ?? null;
            if ($pType !== null) {
                $subType = self::substituteAliases($pType, $aliases, [], $declaringClass);
                $pType = SpecialTypeResolver::resolve($subType, $declaringClass, null, $ignoredTemplateNames);
            }

            $pName = self::extractRawParamName($p);
            $pVars = get_object_vars($p);
            $isOptional = (isset($pVars['isOptional']) && (bool) $pVars['isOptional']) || (($p->defaultValue ?? null) !== null);

            $resolvedParams[] = [
                'name' => $pName,
                'type' => $pType,
                'isVariadic' => $p->isVariadic,
                'isOptional' => $isOptional,
            ];
        }

        return $resolvedParams;
    }

    private static function extractRawParamName(object $paramNode): string
    {
        $rawParamName = '';
        $pVars = get_object_vars($paramNode);

        foreach ($pVars as $key => $val) {
            if (\is_string($val) && str_starts_with($val, '$')) {
                $rawParamName = $val;

                break;
            }
        }

        if ($rawParamName === '') {
            foreach (['parameterName', 'name', 'paramName', 'varName'] as $key) {
                if (isset($pVars[$key]) && \is_string($pVars[$key])) {
                    $rawParamName = $pVars[$key];

                    break;
                }
            }
        }

        return ltrim($rawParamName, '$');
    }

    private static function shouldIgnoreDoc(string $doc): bool
    {
        return Config::isRespectIgnoreTagsEnabled() && \TypePHP\Internal\Util\IgnoreManager::hasIgnoreDocTag($doc);
    }

    private static function hasSensitiveAttribute(\ReflectionParameter $param): bool
    {
        foreach ($param->getAttributes() as $attr) {
            $name = ltrim($attr->getName(), '\\');
            if ($name === 'SensitiveParameter' || str_ends_with($name, '\\SensitiveParameter')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extracts and returns all class-level type aliases for a given class.
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    public static function parseClassAliases(string $className): array
    {
        if (isset(self::$classLevelDocCache[$className])) {
            return self::$classLevelDocCache[$className]['aliases'];
        }

        if (! class_exists($className, false) && ! class_exists($className) && ! interface_exists($className, false) && ! interface_exists($className) && ! trait_exists($className, false) && ! trait_exists($className) && ! enum_exists($className, false) && ! enum_exists($className)) {
            return [];
        }

        try {
            /** @var class-string<object> $className */
            $refClass = new \ReflectionClass($className);
            $aliases = [];
            $classTemplates = [];
            self::parseClassLevelDocs($refClass, $classTemplates, $aliases);

            return $aliases;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return [];
        }
    }

    /**
     * Orchestrates parsing for class methods across the inheritance hierarchy.
     *
     * @param \ReflectionClass<object>|null $targetClass
     *
     * @return FunctionContract
     */
    private static function parseMethod(\ReflectionMethod $ref, ?\ReflectionClass $targetClass = null): array
    {
        /** @var array<string, TypeNode> $types */
        $types = [];
        /** @var array<string, TypeNode> $paramOuts */
        $paramOuts = [];
        /** @var array<string, true> $byRefInvariantParams */
        $byRefInvariantParams = [];
        /** @var array<string, TemplateTagValueNode> $methodTemplates */
        $methodTemplates = [];
        /** @var array<string, TemplateTagValueNode> $classTemplates */
        $classTemplates = [];
        $returnType = null;
        $selfOut = null;
        /** @var array<string, TypeNode|GenericTypeAlias> $aliases */
        $aliases = [];
        /** @var array<string, bool> $sensitiveParams */
        $sensitiveParams = [];

        $targetClass ??= (class_exists($ref->class, false) || class_exists($ref->class) || interface_exists($ref->class) || enum_exists($ref->class) || trait_exists($ref->class))
            ? new \ReflectionClass($ref->class)
            : $ref->getDeclaringClass();

        self::parseClassLevelDocs($targetClass, $classTemplates, $aliases);
        if ($targetClass->getName() !== $ref->getDeclaringClass()->getName()) {
            self::parseClassLevelDocs($ref->getDeclaringClass(), $classTemplates, $aliases);
        }

        self::parseMethodHierarchyDocs($ref, $types, $methodTemplates, $returnType, $aliases, $paramOuts, $selfOut, $classTemplates, $sensitiveParams, $targetClass->getName(), $byRefInvariantParams);

        if ($ref->getName() === '__construct') {
            self::applyConstructorPromotionFallback($ref, $types, $classTemplates, $aliases);
        }

        $allTemplates = [...$classTemplates, ...$methodTemplates];
        $paramsUseGenerics = false;
        if (\count($allTemplates) > 0) {
            foreach ($types as $tNode) {
                if (self::typeReferencesTemplate($tNode, $allTemplates)) {
                    $paramsUseGenerics = true;

                    break;
                }
            }
            if (! $paramsUseGenerics) {
                foreach ($paramOuts as $tNode) {
                    if (self::typeReferencesTemplate($tNode, $allTemplates)) {
                        $paramsUseGenerics = true;

                        break;
                    }
                }
            }
            if (! $paramsUseGenerics && $selfOut !== null) {
                if (self::typeReferencesTemplate($selfOut, $allTemplates)) {
                    $paramsUseGenerics = true;
                }
            }
        }

        $paramsAreDynamic = false;
        foreach ($types as $tNode) {
            $tStr = (string) $tNode;
            if (
                str_contains($tStr, 'static')
                || str_contains($tStr, '$this')
                || ($tNode instanceof BoundedAliasTypeNode && $tNode->hasDynamicConstraint())
            ) {
                $paramsAreDynamic = true;

                break;
            }
        }
        if (! $paramsAreDynamic) {
            foreach ($paramOuts as $tNode) {
                $tStr = (string) $tNode;
                if (
                    str_contains($tStr, 'static')
                    || str_contains($tStr, '$this')
                    || ($tNode instanceof BoundedAliasTypeNode && $tNode->hasDynamicConstraint())
                ) {
                    $paramsAreDynamic = true;

                    break;
                }
            }
        }

        $returnUsesMethodTemplates = false;
        if ($returnType !== null && \count($methodTemplates) > 0) {
            $returnUsesMethodTemplates = self::typeReferencesTemplate($returnType, $methodTemplates);
        }

        $returnUsesGenerics = $returnUsesMethodTemplates;
        if (! $returnUsesGenerics && $returnType !== null && \count($classTemplates) > 0) {
            $returnUsesGenerics = self::typeReferencesTemplate($returnType, $classTemplates);
        }

        $returnIsThis = false;
        $returnIsDynamic = false;
        if ($returnType !== null) {
            $retStr = (string) $returnType;
            $returnIsThis = ($returnType instanceof \PHPStan\PhpDocParser\Ast\Type\ThisTypeNode)
                || ($returnType instanceof IdentifierTypeNode && strtolower($returnType->name) === '$this');
            $returnIsDynamic = $returnIsThis
                || str_contains($retStr, 'static')
                || str_contains($retStr, '$this')
                || ($returnType instanceof BoundedAliasTypeNode && $returnType->hasDynamicConstraint());
        }

        /** @var array<string, true> $nativeArrayParams */
        $nativeArrayParams = [];
        foreach ($ref->getParameters() as $p) {
            if (! $p->isVariadic() && self::isNativeNonNullArrayType($p->getType())) {
                $nativeArrayParams[$p->getName()] = true;
            }
        }
        $isNativeArrayReturn = self::isNativeNonNullArrayType($ref->getReturnType());

        $flags = self::computeContractFlags(
            $types,
            $returnType,
            $paramsUseGenerics,
            $returnUsesGenerics,
            $aliases,
            $methodTemplates,
            $paramsAreDynamic,
            $allTemplates,
            $returnIsThis,
            $nativeArrayParams,
            $isNativeArrayReturn
        );

        return [
            'types' => $types,
            'constrainedTypes' => $flags['constrainedTypes'],
            'paramConditionals' => $flags['paramConditionals'],
            'paramOuts' => $paramOuts,
            'byRefInvariantParams' => $byRefInvariantParams,
            'selfOut' => $selfOut,
            'templates' => $methodTemplates,
            'classTemplates' => $classTemplates,
            'allTemplates' => $allTemplates,
            'return' => $returnType,
            'aliases' => $aliases,
            'sensitiveParams' => $sensitiveParams,
            'hasParamContract' => \count($types) > 0,
            'hasParamOutContract' => \count($paramOuts) > 0,
            'hasSelfOutContract' => $selfOut !== null,
            'hasReturnContract' => $returnType !== null,
            'paramsUseGenerics' => $paramsUseGenerics,
            'paramsAreDynamic' => $paramsAreDynamic,
            'returnUsesGenerics' => $returnUsesGenerics,
            'returnUsesMethodTemplates' => $returnUsesMethodTemplates,
            'returnIsThis' => $returnIsThis,
            'returnIsDynamic' => $returnIsDynamic,
            'allParamsUnconstrained' => $flags['allParamsUnconstrained'],
            'returnUnconstrained' => $flags['returnUnconstrained'],
            'returnHasConditional' => $flags['returnHasConditional'],
            'returnAllowsNull' => $flags['returnAllowsNull'],
            'paramsAreSimple' => $flags['paramsAreSimple'],
            'hasCrossReferencedBounds' => $flags['hasCrossReferencedBounds'],
            'paramsNeedPreInference' => $flags['paramsNeedPreInference'],
            'isSimple' => $flags['isSimple'],
        ];
    }

    /**
     * Orchestrates parsing for standalone global or namespaced functions.
     *
     * @return FunctionContract
     */
    private static function parseFunction(\ReflectionFunction $ref): array
    {
        $types = [];
        $paramOuts = [];
        $templates = [];
        $returnType = null;
        $aliases = [];
        $sensitiveParams = [];

        $funcName = $ref->getName();
        $stubDoc = StubManager::getFunctionDoc($funcName);
        $doc = $stubDoc ?? $ref->getDocComment();

        $baseParams = $ref->getParameters();
        $baseParamNames = [];
        $baseParamVariadic = [];
        $baseParamByRef = [];
        $baseParamObjects = [];
        /** @var array<string, true> $nativeArrayParams */
        $nativeArrayParams = [];
        foreach ($baseParams as $idx => $p) {
            $pName = $p->getName();
            $baseParamNames[$idx] = $pName;
            $baseParamVariadic[$pName] = $p->isVariadic();
            $baseParamByRef[$pName] = $p->isPassedByReference();
            $baseParamObjects[$pName] = $p;
            if (! $p->isVariadic() && self::isNativeNonNullArrayType($p->getType())) {
                $nativeArrayParams[$pName] = true;
            }
            if (self::hasSensitiveAttribute($p)) {
                $sensitiveParams[$pName] = true;
            }
        }
        $isNativeArrayReturn = self::isNativeNonNullArrayType($ref->getReturnType());

        if ($doc === false || self::shouldIgnoreDoc($doc)) {
            return [
                'types' => [],
                'constrainedTypes' => [],
                'paramConditionals' => [],
                'paramOuts' => [],
                'byRefInvariantParams' => [],
                'selfOut' => null,
                'templates' => [],
                'classTemplates' => [],
                'allTemplates' => $templates,
                'return' => null,
                'aliases' => [],
                'sensitiveParams' => $sensitiveParams,
                'hasParamContract' => false,
                'hasParamOutContract' => false,
                'hasSelfOutContract' => false,
                'hasReturnContract' => false,
                'paramsUseGenerics' => false,
                'paramsAreDynamic' => false,
                'returnUsesGenerics' => false,
                'returnUsesMethodTemplates' => false,
                'returnIsThis' => false,
                'returnIsDynamic' => false,
                'allParamsUnconstrained' => true,
                'returnUnconstrained' => false,
                'returnHasConditional' => false,
                'returnAllowsNull' => false,
                'paramsAreSimple' => true,
                'hasCrossReferencedBounds' => false,
                'paramsNeedPreInference' => false,
                'isSimple' => true,
            ];
        }

        $phpDocNode = DocblockExtractor::parseDocString($doc);

        $extractedTemplates = DocblockExtractor::extractTemplates($phpDocNode);
        /** @var array<string, true> $ignoredTemplateNames */
        $ignoredTemplateNames = $extractedTemplates !== [] ? array_fill_keys(array_keys($extractedTemplates), true) : [];

        DocblockExtractor::extractAliases($phpDocNode, $aliases, $ref, $ignoredTemplateNames);

        foreach ($extractedTemplates as $name => $tag) {
            if ($tag->bound !== null || $tag->default !== null) {
                $bound = $tag->bound !== null ? SpecialTypeResolver::resolve(self::substituteAliases($tag->bound, $aliases, [], $ref), $ref, null, $ignoredTemplateNames) : null;
                $default = $tag->default !== null ? SpecialTypeResolver::resolve(self::substituteAliases($tag->default, $aliases, [], $ref), $ref, null, $ignoredTemplateNames) : null;
                $tag = new TemplateTagValueNode($tag->name, $bound, $tag->description, $default);
            }
            $templates[$name] = $tag;
        }

        $stubParamNames = $stubDoc !== null ? StubManager::getFunctionParamNames($funcName) : [];
        $stubNameToIndex = $stubParamNames !== [] ? array_flip($stubParamNames) : [];

        $paramIndex = 0;
        foreach (DocblockExtractor::getParamTags($phpDocNode) as $paramName => $paramTag) {
            if ($paramName === '' && isset($baseParamNames[$paramIndex])) {
                $paramName = $baseParamNames[$paramIndex];
            } elseif ($stubDoc !== null && ! isset($baseParamObjects[$paramName])) {
                if (isset($stubNameToIndex[$paramName], $baseParamNames[$stubNameToIndex[$paramName]])) {
                    $paramName = $baseParamNames[$stubNameToIndex[$paramName]];
                } elseif (isset($baseParamNames[$paramIndex])) {
                    $paramName = $baseParamNames[$paramIndex];
                }
            }
            $paramIndex++;

            $type = $paramTag->type;
            $pObj = $baseParamObjects[$paramName] ?? null;

            $type = self::wrapVariadicParameterType($type, $paramTag->isVariadic, $baseParamVariadic[$paramName] ?? false, $pObj);

            if (
                Config::isRespectNativeNullabilityEnabled()
                && $pObj !== null
                && self::parameterExplicitlyAllowsNull($pObj)
                && ! self::typeContainsNull($type)
            ) {
                $type = new NullableTypeNode($type);
            }

            $substitutedType = self::substituteAliases($type, $aliases, [], $ref);
            $resolvedType = SpecialTypeResolver::resolve($substitutedType, $ref, null, $ignoredTemplateNames);

            if ($resolvedType instanceof IdentifierTypeNode && strtolower($resolvedType->name) === 'mixed') {
                continue;
            }

            $types[$paramName] = $resolvedType;
        }

        foreach (DocblockExtractor::getParamOutTags($phpDocNode) as $paramName => $paramOutTag) {
            $type = $paramOutTag->type;
            $substitutedType = self::substituteAliases($type, $aliases, [], $ref);
            $resolvedType = SpecialTypeResolver::resolve($substitutedType, $ref, null, $ignoredTemplateNames);
            $paramOuts[$paramName] = $resolvedType;
        }

        /** @var array<string, true> $byRefInvariantParams */
        $byRefInvariantParams = [];
        foreach ($baseParamByRef as $pName => $isByRef) {
            if ($isByRef && ! isset($paramOuts[$pName]) && isset($types[$pName])) {
                $paramOuts[$pName] = $types[$pName];
                $byRefInvariantParams[$pName] = true;
            }
        }

        $returnTag = DocblockExtractor::getReturnTag($phpDocNode);
        if ($returnTag !== null) {
            $substitutedReturn = self::substituteAliases($returnTag->type, $aliases, [], $ref);
            $returnType = SpecialTypeResolver::resolve($substitutedReturn, $ref, null, $ignoredTemplateNames);

            if (
                Config::isRespectNativeNullabilityEnabled()
                && self::returnTypeExplicitlyAllowsNull($ref)
                && ! self::typeContainsNull($returnType)
            ) {
                $returnType = new NullableTypeNode($returnType);
            }
        }

        $paramsUseGenerics = false;
        if (\count($templates) > 0) {
            foreach ($types as $tNode) {
                if (self::typeReferencesTemplate($tNode, $templates)) {
                    $paramsUseGenerics = true;

                    break;
                }
            }
            if (! $paramsUseGenerics) {
                foreach ($paramOuts as $tNode) {
                    if (self::typeReferencesTemplate($tNode, $templates)) {
                        $paramsUseGenerics = true;

                        break;
                    }
                }
            }
        }

        $returnUsesMethodTemplates = false;
        if ($returnType !== null && \count($templates) > 0) {
            $returnUsesMethodTemplates = self::typeReferencesTemplate($returnType, $templates);
        }

        $returnIsThis = false;
        $returnIsDynamic = false;
        if ($returnType !== null) {
            $retStr = (string) $returnType;
            $returnIsThis = ($returnType instanceof \PHPStan\PhpDocParser\Ast\Type\ThisTypeNode)
                || ($returnType instanceof IdentifierTypeNode && strtolower($returnType->name) === '$this');
            $returnIsDynamic = $returnIsThis || str_contains($retStr, 'static') || str_contains($retStr, '$this');
        }

        $flags = self::computeContractFlags(
            $types,
            $returnType,
            $paramsUseGenerics,
            $returnUsesMethodTemplates,
            $aliases,
            $templates,
            false,
            $templates,
            $returnIsThis,
            $nativeArrayParams,
            $isNativeArrayReturn
        );

        return [
            'types' => $types,
            'constrainedTypes' => $flags['constrainedTypes'],
            'paramConditionals' => $flags['paramConditionals'],
            'paramOuts' => $paramOuts,
            'byRefInvariantParams' => $byRefInvariantParams,
            'selfOut' => null,
            'templates' => $templates,
            'classTemplates' => [],
            'allTemplates' => $templates,
            'return' => $returnType,
            'aliases' => $aliases,
            'sensitiveParams' => $sensitiveParams,
            'hasParamContract' => \count($types) > 0,
            'hasParamOutContract' => \count($paramOuts) > 0,
            'hasSelfOutContract' => false,
            'hasReturnContract' => $returnType !== null,
            'paramsUseGenerics' => $paramsUseGenerics,
            'paramsAreDynamic' => false,
            'returnUsesGenerics' => $returnUsesMethodTemplates,
            'returnUsesMethodTemplates' => $returnUsesMethodTemplates,
            'returnIsThis' => $returnIsThis,
            'returnIsDynamic' => $returnIsDynamic,
            'allParamsUnconstrained' => $flags['allParamsUnconstrained'],
            'returnUnconstrained' => $flags['returnUnconstrained'],
            'returnHasConditional' => $flags['returnHasConditional'],
            'returnAllowsNull' => $flags['returnAllowsNull'],
            'paramsAreSimple' => $flags['paramsAreSimple'],
            'hasCrossReferencedBounds' => $flags['hasCrossReferencedBounds'],
            'paramsNeedPreInference' => $flags['paramsNeedPreInference'],
            'isSimple' => $flags['isSimple'],
        ];
    }

    /**
     * Resolves class-level docblocks (templates and aliases) up the class inheritance chain.
     *
     * @param \ReflectionClass<object> $declaringClass
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     */
    private static function parseClassLevelDocs(\ReflectionClass $declaringClass, array &$templates, array &$aliases): void
    {
        $className = $declaringClass->getName();
        if (isset(self::$classLevelDocCache[$className])) {
            $cached = self::$classLevelDocCache[$className];
            foreach ($cached['templates'] as $name => $tag) {
                if (! isset($templates[$name])) {
                    $templates[$name] = $tag;
                }
            }
            foreach ($cached['aliases'] as $name => $alias) {
                if (! isset($aliases[$name])) {
                    $aliases[$name] = $alias;
                }
            }

            return;
        }

        $classHierarchy = HierarchyResolver::getClassHierarchy($declaringClass);
        /** @var array<string, TemplateTagValueNode> $localTemplates */
        $localTemplates = [];
        /** @var array<string, TypeNode|GenericTypeAlias> $localAliases */
        $localAliases = [];

        foreach ($classHierarchy as $hierClass) {
            $hierClassName = $hierClass->getName();
            $stubDoc = StubManager::getClassDoc($hierClassName);
            $classDoc = $stubDoc ?? $hierClass->getDocComment();

            if ($classDoc !== false && $classDoc !== null) {
                $classPhpDocNode = DocblockExtractor::parseDocString($classDoc);

                foreach (DocblockExtractor::extractTemplates($classPhpDocNode) as $name => $tag) {
                    if (! isset($localTemplates[$name])) {
                        if ($tag->bound !== null || $tag->default !== null) {
                            $tag = new TemplateTagValueNode(
                                $tag->name,
                                $tag->bound !== null ? SpecialTypeResolver::resolve($tag->bound, $hierClass) : null,
                                $tag->description,
                                $tag->default !== null ? SpecialTypeResolver::resolve($tag->default, $hierClass) : null
                            );
                        }
                        $localTemplates[$name] = $tag;
                    }
                }
                DocblockExtractor::extractAliases($classPhpDocNode, $localAliases, $hierClass);
            }
        }

        if ($declaringClass->isAnonymous()) {
            $anonFile = $declaringClass->getFileName();
            $anonLine = $declaringClass->getStartLine();
            if ($anonFile !== false && $anonLine !== false) {
                $enclosingCallable = SpecialTypeResolver::findEnclosingCallableForLine($anonFile, $anonLine);
                if ($enclosingCallable !== null) {
                    $enclosingContract = self::parse($enclosingCallable);
                    foreach ($enclosingContract['aliases'] as $aName => $aEntry) {
                        if (! isset($localAliases[$aName])) {
                            $localAliases[$aName] = $aEntry;
                        }
                    }
                }
            }
        }

        self::$classLevelDocCache[$className] = [
            'templates' => $localTemplates,
            'aliases' => $localAliases,
        ];

        foreach ($localTemplates as $name => $tag) {
            if (! isset($templates[$name])) {
                $templates[$name] = $tag;
            }
        }
        foreach ($localAliases as $name => $alias) {
            if (! isset($aliases[$name])) {
                $aliases[$name] = $alias;
            }
        }
    }

    /**
     * Resolves method-level docblocks (@param, @param-out, @return, @template, aliases) up the method hierarchy.
     *
     * @param \ReflectionMethod $ref
     * @param array<string, TypeNode> $types
     * @param array<string, TemplateTagValueNode> $templates
     * @param TypeNode|null $returnType
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, TypeNode> $paramOuts
     * @param TypeNode|null $selfOut
     * @param array<string, TemplateTagValueNode> $classTemplates
     * @param array<string, bool> $sensitiveParams
     * @param array<string, true> $byRefInvariantParams
     */
    private static function parseMethodHierarchyDocs(
        \ReflectionMethod $ref,
        array &$types,
        array &$templates,
        ?TypeNode &$returnType,
        array &$aliases,
        array &$paramOuts = [],
        ?TypeNode &$selfOut = null,
        array &$classTemplates = [],
        array &$sensitiveParams = [],
        ?string $targetClassName = null,
        array &$byRefInvariantParams = []
    ): void {
        $hierarchy = HierarchyResolver::getMethodHierarchy($ref, $targetClassName);
        $baseParams = $ref->getParameters();
        $baseParamNames = [];
        $baseParamSet = [];
        $baseParamVariadic = [];
        $baseParamByRef = [];
        $baseParamObjects = [];
        $isConstructor = ($ref->getName() === '__construct');
        /** @var array<string, TypeNode|GenericTypeAlias> $methodAliases */
        $methodAliases = [];

        foreach ($baseParams as $idx => $p) {
            $baseParamNames[$idx] = $p->getName();
            $baseParamSet[$p->getName()] = $idx;
            $baseParamVariadic[$p->getName()] = $p->isVariadic();
            $baseParamByRef[$p->getName()] = $p->isPassedByReference();
            $baseParamObjects[$p->getName()] = $p;
            if (self::hasSensitiveAttribute($p)) {
                $sensitiveParams[$p->getName()] = true;
            }
        }

        foreach ($hierarchy as $hierRef) {
            $hierDeclaringClass = $hierRef->getDeclaringClass();
            self::parseClassLevelDocs($hierDeclaringClass, $classTemplates, $aliases);

            $isOriginal = ($hierRef === $ref);
            $declaringClass = $hierDeclaringClass->getName();
            $methodName = $hierRef->getName();
            $stubDoc = ($isOriginal && $targetClassName !== null && $targetClassName !== $declaringClass)
                ? (StubManager::getMethodDoc($targetClassName, $methodName) ?? StubManager::getMethodDoc($declaringClass, $methodName))
                : StubManager::getMethodDoc($declaringClass, $methodName);
            $stubOwnerClass = ($isOriginal && $targetClassName !== null && StubManager::hasMethodStub($targetClassName, $methodName))
                ? $targetClassName
                : $declaringClass;

            $fileName = $hierRef->getFileName();
            if ($stubDoc === null && ! $isOriginal && FileFilter::isFileExcluded($fileName !== false ? $fileName : null)) {
                continue;
            }

            $hierParams = $hierRef->getParameters();
            $hierNameToIndex = [];
            foreach ($hierParams as $idx => $p) {
                $hierNameToIndex[$p->getName()] = $idx;
                if (self::hasSensitiveAttribute($p)) {
                    $targetName = self::resolveTargetParamName(
                        $p->getName(),
                        $baseParamSet,
                        $baseParamNames,
                        $hierNameToIndex,
                        $isConstructor
                    );
                    $sensitiveParams[$targetName ?? $p->getName()] = true;
                }
            }

            if ($stubDoc !== null) {
                foreach (StubManager::getMethodParamNames($stubOwnerClass, $methodName) as $idx => $sParamName) {
                    $hierNameToIndex[$sParamName] ??= $idx;
                }
            }

            $doc = $stubDoc ?? $hierRef->getDocComment();
            if ($doc === false || $doc === null || self::shouldIgnoreDoc($doc)) {
                continue;
            }

            $phpDocNode = DocblockExtractor::parseDocString($doc);

            $extractedTemplates = DocblockExtractor::extractTemplates($phpDocNode);
            /** @var array<string, true> $ignoredTemplateNames */
            $ignoredTemplateNames = [];
            foreach (array_keys($classTemplates) as $tName) {
                $ignoredTemplateNames[$tName] = true;
            }
            foreach (array_keys($templates) as $tName) {
                $ignoredTemplateNames[$tName] = true;
            }
            foreach (array_keys($extractedTemplates) as $tName) {
                $ignoredTemplateNames[$tName] = true;
            }

            /** @var array<string, TypeNode|GenericTypeAlias> $currentMethodAliases */
            $currentMethodAliases = $aliases;
            DocblockExtractor::extractAliases($phpDocNode, $currentMethodAliases, $hierRef, $ignoredTemplateNames, true);
            foreach ($currentMethodAliases as $aName => $aEntry) {
                $isFromMethod = ! isset($aliases[$aName]) || $aliases[$aName] !== $aEntry;
                if ($isFromMethod && ! isset($methodAliases[$aName])) {
                    $methodAliases[$aName] = $aEntry;
                }
            }

            $effectiveAliases = $methodAliases !== [] ? [...$aliases, ...$methodAliases] : $aliases;

            foreach ($extractedTemplates as $name => $tag) {
                if (! isset($templates[$name])) {
                    if ($tag->bound !== null || $tag->default !== null) {
                        $bound = $tag->bound !== null ? SpecialTypeResolver::resolve(self::substituteAliases($tag->bound, $effectiveAliases, [], $hierRef), $hierRef, null, $ignoredTemplateNames) : null;
                        $default = $tag->default !== null ? SpecialTypeResolver::resolve(self::substituteAliases($tag->default, $effectiveAliases, [], $hierRef), $hierRef, null, $ignoredTemplateNames) : null;
                        $tag = new TemplateTagValueNode($tag->name, $bound, $tag->description, $default);
                    }
                    $templates[$name] = $tag;
                }
            }

            $paramTags = DocblockExtractor::getParamTags($phpDocNode);

            $paramIndex = 0;
            foreach ($paramTags as $paramName => $paramTag) {
                $targetParamName = self::resolveTargetParamName(
                    $paramName,
                    $baseParamSet,
                    $baseParamNames,
                    $hierNameToIndex,
                    $isConstructor
                );

                if ($targetParamName === null && $paramName === '' && isset($baseParamNames[$paramIndex])) {
                    $targetParamName = $baseParamNames[$paramIndex];
                }

                if ($targetParamName === null && $stubDoc !== null && isset($baseParamNames[$paramIndex])) {
                    $targetParamName = $baseParamNames[$paramIndex];
                }
                $paramIndex++;

                if ($targetParamName !== null && ! isset($types[$targetParamName])) {
                    $type = $paramTag->type;
                    $pObj = $baseParamObjects[$targetParamName] ?? null;

                    $type = self::wrapVariadicParameterType($type, $paramTag->isVariadic, $baseParamVariadic[$targetParamName] ?? false, $pObj);

                    if (
                        Config::isRespectNativeNullabilityEnabled()
                        && $pObj !== null
                        && self::parameterExplicitlyAllowsNull($pObj)
                        && ! self::typeContainsNull($type)
                    ) {
                        $type = new NullableTypeNode($type);
                    }

                    $substitutedType = self::substituteAliases($type, $effectiveAliases, [], $hierRef);
                    $resolvedType = SpecialTypeResolver::resolve($substitutedType, $hierRef, null, $ignoredTemplateNames);

                    if ($resolvedType instanceof IdentifierTypeNode && strtolower($resolvedType->name) === 'mixed') {
                        continue;
                    }

                    $types[$targetParamName] = $resolvedType;
                }
            }

            $paramOutTags = DocblockExtractor::getParamOutTags($phpDocNode);
            $paramOutIndex = 0;
            foreach ($paramOutTags as $paramName => $paramOutTag) {
                $targetParamName = self::resolveTargetParamName(
                    $paramName,
                    $baseParamSet,
                    $baseParamNames,
                    $hierNameToIndex,
                    $isConstructor
                );

                if ($targetParamName === null && $paramName === '' && isset($baseParamNames[$paramOutIndex])) {
                    $targetParamName = $baseParamNames[$paramOutIndex];
                }
                $paramOutIndex++;

                if ($targetParamName !== null && ! isset($paramOuts[$targetParamName])) {
                    $type = $paramOutTag->type;
                    $substitutedType = self::substituteAliases($type, $effectiveAliases, [], $hierRef);
                    $resolvedType = SpecialTypeResolver::resolve($substitutedType, $hierRef, null, $ignoredTemplateNames);
                    $paramOuts[$targetParamName] = $resolvedType;
                }
            }

            $selfOutType = DocblockExtractor::getSelfOutTag($phpDocNode);
            if ($selfOutType !== null && $selfOut === null) {
                $substituted = self::substituteAliases($selfOutType, $effectiveAliases, [], $hierRef);
                $selfOut = SpecialTypeResolver::resolve($substituted, $hierRef, null, $ignoredTemplateNames);
            }

            if ($returnType === null) {
                $returnTag = DocblockExtractor::getReturnTag($phpDocNode);
                if ($returnTag !== null) {
                    $substitutedReturn = self::substituteAliases($returnTag->type, $effectiveAliases, [], $hierRef);
                    $returnType = SpecialTypeResolver::resolve($substitutedReturn, $hierRef, null, $ignoredTemplateNames);

                    if (
                        Config::isRespectNativeNullabilityEnabled()
                        && self::returnTypeExplicitlyAllowsNull($ref)
                        && ! self::typeContainsNull($returnType)
                    ) {
                        $returnType = new NullableTypeNode($returnType);
                    }
                }
            }
        }

        foreach ($baseParamByRef as $pName => $isByRef) {
            if ($isByRef && ! isset($paramOuts[$pName]) && isset($types[$pName])) {
                $paramOuts[$pName] = $types[$pName];
                $byRefInvariantParams[$pName] = true;
            }
        }

        if ($methodAliases !== []) {
            $aliases = [...$aliases, ...$methodAliases];
            DocblockExtractor::wireGenericAliasScopes($aliases);
            foreach ($aliases as $aName => $aEntry) {
                if ($aEntry instanceof TypeNode) {
                    $aliases[$aName] = self::bindRecursiveAliases($aEntry, $aliases);
                }
            }
        }
    }

    /**
     * Disambiguates parameter name vs index position during inheritance.
     *
     * @param array<string, int> $baseParamSet
     * @param array<int, string> $baseParamNames
     * @param array<string, int> $hierNameToIndex
     */
    private static function resolveTargetParamName(
        string $paramName,
        array $baseParamSet,
        array $baseParamNames,
        array $hierNameToIndex,
        bool $isConstructor = false
    ): ?string {
        if (isset($baseParamSet[$paramName])) {
            return $paramName;
        }

        if ($isConstructor) {
            return null;
        }

        $paramIndex = $hierNameToIndex[$paramName] ?? null;
        if ($paramIndex === null || ! isset($baseParamNames[$paramIndex])) {
            return null;
        }

        $candidateName = $baseParamNames[$paramIndex];

        return ! isset($hierNameToIndex[$candidateName]) ? $candidateName : null;
    }

    /**
     * Falls back to property @var docblocks for constructor parameters if un-annotated,
     * ensuring scalar constructor parameters are never overridden by conflicting object property types.
     *
     * @param \ReflectionMethod $ref
     * @param array<string, TypeNode> $types
     * @param array<string, TemplateTagValueNode> $classTemplates
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     */
    private static function applyConstructorPromotionFallback(
        \ReflectionMethod $ref,
        array &$types,
        array $classTemplates = [],
        array $aliases = []
    ): void {
        $declaringClass = $ref->getDeclaringClass();

        foreach ($ref->getParameters() as $p) {
            $paramName = $p->getName();

            if (! isset($types[$paramName]) && $declaringClass->hasProperty($paramName)) {
                $propertyRef = $declaringClass->getProperty($paramName);

                if (! self::areConstructorParamAndPropertyCompatible($p, $propertyRef)) {
                    continue;
                }

                $className = $declaringClass->getName();
                $stubDoc = StubManager::getPropertyDoc($className, $paramName);
                $propDoc = $stubDoc ?? $propertyRef->getDocComment();

                if ($propDoc !== false) {
                    $propType = DocblockExtractor::extractTypeFromPropertyDoc($propDoc, $paramName);
                    if ($propType !== null) {
                        $substitutedProp = self::substituteAliases($propType, $aliases, [], $ref);
                        /** @var array<string, true> $ignoredTemplateNames */
                        $ignoredTemplateNames = $classTemplates !== [] ? array_fill_keys(array_keys($classTemplates), true) : [];
                        $resolvedProp = SpecialTypeResolver::resolve($substitutedProp, $ref, null, $ignoredTemplateNames);

                        if ($p->hasType()) {
                            $nativeType = $p->getType();
                            if ($nativeType instanceof \ReflectionNamedType) {
                                $nativeName = strtolower($nativeType->getName());
                                $propTypeStr = strtolower((string) $resolvedProp);

                                if (
                                    $nativeType->isBuiltin()
                                    && ! \in_array($nativeName, ['array', 'iterable', 'mixed'], true)
                                    && ! \in_array($propTypeStr, [$nativeName, 'mixed'], true)
                                    && ! self::isRefinementOfBuiltin($propTypeStr, $nativeName)
                                ) {
                                    continue;
                                }
                            }
                        }

                        $resolvedProp = self::wrapVariadicParameterType($resolvedProp, false, $p->isVariadic(), $p);

                        if (
                            Config::isRespectNativeNullabilityEnabled()
                            && self::parameterExplicitlyAllowsNull($p)
                            && ! self::typeContainsNull($resolvedProp)
                        ) {
                            $resolvedProp = new NullableTypeNode($resolvedProp);
                        }

                        if ($resolvedProp instanceof IdentifierTypeNode && strtolower($resolvedProp->name) === 'mixed') {
                            continue;
                        }

                        $types[$paramName] = $resolvedProp;
                    }
                }
            }
        }
    }

    /**
     * Checks whether an un-promoted constructor parameter is compatible with a class property.
     */
    private static function areConstructorParamAndPropertyCompatible(
        \ReflectionParameter $p,
        \ReflectionProperty $propertyRef
    ): bool {
        if ($p->isPromoted()) {
            return true;
        }

        if ($p->hasType() && $propertyRef->hasType()) {
            $pType = (string) $p->getType();
            $propType = (string) $propertyRef->getType();

            $normP = strtolower(ltrim($pType, '?'));
            $normProp = strtolower(ltrim($propType, '?'));

            if ($normP !== $normProp) {
                return false;
            }
        }

        return true;
    }

    /**
     * Wraps a variadic parameter type into an ArrayTypeNode, accounting for variadic arrays/iterables.
     */
    private static function wrapVariadicParameterType(
        TypeNode $type,
        bool $tagIsVariadic,
        bool $nativeIsVariadic,
        ?\ReflectionParameter $reflectionParam = null
    ): TypeNode {
        if (! $tagIsVariadic && ! $nativeIsVariadic) {
            return $type;
        }

        $isNativeArrayOrIterable = false;
        if ($reflectionParam !== null && $reflectionParam->hasType()) {
            $nativeType = $reflectionParam->getType();
            if ($nativeType instanceof \ReflectionNamedType) {
                $nativeName = strtolower($nativeType->getName());
                $isNativeArrayOrIterable = \in_array($nativeName, ['array', 'iterable'], true);
            }
        }

        if ($isNativeArrayOrIterable) {
            return new ArrayTypeNode($type);
        }

        if (
            ! ($type instanceof ArrayTypeNode)
            && ! ($type instanceof GenericTypeNode && \in_array(strtolower((string) $type->type), ['array', 'list', 'iterable', 'traversable', 'non-empty-array', 'non-empty-list'], true))
        ) {
            return new ArrayTypeNode($type);
        }

        return $type;
    }

    /**
     * Checks if a scalar refinement type is compatible with a native PHP builtin type.
     */
    private static function isRefinementOfBuiltin(string $refinement, string $builtin): bool
    {
        if (isset(self::BUILTIN_REFINEMENTS[$builtin][$refinement])) {
            return true;
        }

        if (($builtin === 'int' || $builtin === 'integer') && str_starts_with($refinement, 'int<')) {
            return true;
        }

        if (($builtin === 'float' || $builtin === 'double') && (str_starts_with($refinement, 'float<') || str_starts_with($refinement, 'double<'))) {
            return true;
        }

        if ($builtin === 'string' && str_starts_with($refinement, 'class-string<')) {
            return true;
        }

        return false;
    }

    /**
     * Checks if a reflection parameter explicitly declares a nullable native typehint or default null value (excluding mixed).
     */
    private static function parameterExplicitlyAllowsNull(\ReflectionParameter $p): bool
    {
        if (! $p->hasType()) {
            return $p->isDefaultValueAvailable() && $p->getDefaultValue() === null;
        }

        $type = $p->getType();
        if ($type instanceof \ReflectionNamedType) {
            $name = strtolower($type->getName());
            if ($name === 'mixed') {
                return false;
            }

            return $type->allowsNull();
        }

        if ($type instanceof \ReflectionUnionType) {
            return $type->allowsNull();
        }

        return false;
    }

    /**
     * Checks if a reflection function or method explicitly declares a nullable native return type (excluding void, mixed, and never).
     */
    private static function returnTypeExplicitlyAllowsNull(\ReflectionFunctionAbstract $ref): bool
    {
        if (! $ref->hasReturnType()) {
            return false;
        }

        $type = $ref->getReturnType();
        if ($type instanceof \ReflectionNamedType) {
            $name = strtolower($type->getName());
            if ($name === 'mixed' || $name === 'void' || $name === 'never') {
                return false;
            }

            return $type->allowsNull();
        }

        if ($type instanceof \ReflectionUnionType) {
            return $type->allowsNull();
        }

        return false;
    }

    /**
     * Checks if a TypeNode already represents or contains null.
     */
    private static function typeContainsNull(TypeNode $node): bool
    {
        if (self::findBoundViolation($node) !== null || $node instanceof BoundedAliasTypeNode) {
            return false;
        }

        if ($node instanceof NullableTypeNode) {
            return ! ($node->type instanceof BoundedAliasTypeNode) && self::findBoundViolation($node->type) === null;
        }

        if ($node instanceof IdentifierTypeNode && (\in_array(strtolower($node->name), ['null', 'mixed'], true))) {
            return true;
        }

        if ($node instanceof UnionTypeNode) {
            foreach ($node->types as $t) {
                if ($t instanceof BoundedAliasTypeNode) {
                    return false;
                }
            }
            foreach ($node->types as $t) {
                if (self::typeContainsNull($t)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Recursively substitutes all type aliases (plain and generic) inside a TypeNode AST
     * and simplifies unions/intersections containing `mixed`.
     * Threads $visited across recursive calls to break self-referential and mutually recursive cycles.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, true> $visited
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|null $resolverContext
     */
    public static function substituteAliases(
        TypeNode $node,
        array $aliases,
        array $visited = [],
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|null $resolverContext = null
    ): TypeNode {
        if ($aliases === []) {
            return $node;
        }

        $hasRecursivePlaceholder = false;
        $result = self::substituteAliasesInternal($node, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext);

        if ($hasRecursivePlaceholder && $visited === []) {
            return self::bindRecursiveAliases($result, $aliases);
        }

        return $result;
    }

    /**
     * Links any recursive alias placeholders (`typephp_recursive_alias_name`) inside an AST
     * to their resolved target TypeNodes from `$aliases`.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     */
    public static function bindRecursiveAliases(TypeNode $node, array $aliases): TypeNode
    {
        if ($aliases === []) {
            return $node;
        }

        if ($node instanceof BoundedAliasTypeNode) {
            self::bindRecursiveAliases($node->inner, $aliases);
            foreach ($node->constraints as $constraint) {
                self::bindRecursiveAliases($constraint['arg'], $aliases);
                self::bindRecursiveAliases($constraint['bound'], $aliases);
            }

            return $node;
        }

        if ($node instanceof IdentifierTypeNode) {
            $aliasName = $node->getAttribute('typephp_recursive_alias_name');
            if (\is_string($aliasName) && isset($aliases[$aliasName])) {
                $target = $aliases[$aliasName];
                if ($target instanceof TypeNode && $target !== $node) {
                    $node->setAttribute('typephp_recursive_alias', $target);
                }
            }

            return $node;
        }

        if ($node instanceof CallableTypeNode) {
            foreach ($node->parameters as $param) {
                self::bindRecursiveAliases($param->type, $aliases);
            }
            self::bindRecursiveAliases($node->returnType, $aliases);

            return $node;
        }

        if ($node instanceof OffsetAccessTypeNode) {
            self::bindRecursiveAliases($node->type, $aliases);
            self::bindRecursiveAliases($node->offset, $aliases);

            return $node;
        }

        if ($node instanceof ArrayTypeNode || $node instanceof NullableTypeNode) {
            self::bindRecursiveAliases($node->type, $aliases);

            return $node;
        }

        if ($node instanceof TemplateDeclarationTypeNode) {
            self::bindRecursiveAliases($node->bound, $aliases);

            return $node;
        }

        if ($node instanceof GenericTypeNode) {
            self::bindRecursiveAliases($node->type, $aliases);
            foreach ($node->genericTypes as $gt) {
                self::bindRecursiveAliases($gt, $aliases);
            }

            return $node;
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $t) {
                self::bindRecursiveAliases($t, $aliases);
            }

            return $node;
        }

        if ($node instanceof ArrayShapeNode) {
            foreach ($node->items as $item) {
                self::bindRecursiveAliases($item->valueType, $aliases);
            }
            if ($node->unsealedType !== null) {
                if ($node->unsealedType->keyType !== null) {
                    self::bindRecursiveAliases($node->unsealedType->keyType, $aliases);
                }
                self::bindRecursiveAliases($node->unsealedType->valueType, $aliases);
            }

            return $node;
        }

        if ($node instanceof ObjectShapeNode) {
            foreach ($node->items as $item) {
                self::bindRecursiveAliases($item->valueType, $aliases);
            }

            return $node;
        }

        if ($node instanceof ConditionalTypeNode) {
            self::bindRecursiveAliases($node->subjectType, $aliases);
            self::bindRecursiveAliases($node->targetType, $aliases);
            self::bindRecursiveAliases($node->if, $aliases);
            self::bindRecursiveAliases($node->else, $aliases);

            return $node;
        }

        if ($node instanceof ConditionalTypeForParameterNode) {
            self::bindRecursiveAliases($node->targetType, $aliases);
            self::bindRecursiveAliases($node->if, $aliases);
            self::bindRecursiveAliases($node->else, $aliases);

            return $node;
        }

        return $node;
    }

    /**
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, true> $visited
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|null $resolverContext
     * @param array<string, int> $genericDepth
     */
    private static function substituteAliasesInternal(
        TypeNode $node,
        array $aliases,
        array $visited,
        bool &$hasRecursivePlaceholder,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|null $resolverContext = null,
        array $genericDepth = []
    ): TypeNode {
        if ($node instanceof BoundedAliasTypeNode) {
            $subInner = self::substituteAliasesInternal($node->inner, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);
            $subConstraints = [];
            foreach ($node->constraints as $constraint) {
                $subConstraints[] = [
                    'alias' => $constraint['alias'],
                    'template' => $constraint['template'],
                    'arg' => self::substituteAliasesInternal($constraint['arg'], $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                    'bound' => self::substituteAliasesInternal($constraint['bound'], $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                ];
            }

            $rebuilt = new BoundedAliasTypeNode($subInner, $subConstraints);

            return $resolverContext !== null ? $rebuilt->evaluateConstraints() : $rebuilt;
        }

        if ($node instanceof IdentifierTypeNode) {
            if (! isset($aliases[$node->name])) {
                return $node;
            }

            $firstTarget = $aliases[$node->name];
            if ($firstTarget instanceof GenericTypeAlias) {
                return self::expandGenericAlias(
                    $node->name,
                    $firstTarget,
                    [],
                    $aliases,
                    $visited,
                    $hasRecursivePlaceholder,
                    $resolverContext,
                    $genericDepth
                );
            }

            if (isset($visited[$node->name])) {
                if ($node->getAttribute('typephp_recursive_alias') instanceof TypeNode) {
                    return $node;
                }

                $hasRecursivePlaceholder = true;

                return self::createRecursiveAliasPlaceholder($node->name);
            }

            $currentVisited = $visited;
            $current = $node;

            while (isset($aliases[$current->name])) {
                if (isset($currentVisited[$current->name])) {
                    if ($current->getAttribute('typephp_recursive_alias') instanceof TypeNode) {
                        return $current;
                    }

                    $hasRecursivePlaceholder = true;

                    return self::createRecursiveAliasPlaceholder($current->name);
                }

                $target = $aliases[$current->name];
                if ($target instanceof GenericTypeAlias) {
                    return self::expandGenericAlias(
                        $current->name,
                        $target,
                        [],
                        $aliases,
                        $currentVisited,
                        $hasRecursivePlaceholder,
                        $resolverContext,
                        $genericDepth
                    );
                }

                $currentVisited[$current->name] = true;

                if ($target instanceof IdentifierTypeNode) {
                    $current = $target;
                } else {
                    return self::substituteAliasesInternal($target, $aliases, $currentVisited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);
                }
            }

            return $current;
        }

        if ($node instanceof CallableTypeNode) {
            $parameters = [];
            foreach ($node->parameters as $param) {
                $parameters[] = new CallableTypeParameterNode(
                    self::substituteAliasesInternal($param->type, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                    $param->isReference,
                    $param->isVariadic,
                    $param->parameterName,
                    $param->isOptional
                );
            }

            $returnType = self::substituteAliasesInternal($node->returnType, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);

            return new CallableTypeNode(
                $node->identifier,
                $parameters,
                $returnType,
                $node->templateTypes
            );
        }

        if ($node instanceof OffsetAccessTypeNode) {
            return new OffsetAccessTypeNode(
                self::substituteAliasesInternal($node->type, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                self::substituteAliasesInternal($node->offset, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth)
            );
        }

        if ($node instanceof ArrayTypeNode) {
            return new ArrayTypeNode(self::substituteAliasesInternal($node->type, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth));
        }

        if ($node instanceof TemplateDeclarationTypeNode) {
            $bound = self::substituteAliasesInternal($node->bound, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);

            return $bound === $node->bound ? $node : new TemplateDeclarationTypeNode($node->name, $bound);
        }

        if ($node instanceof GenericTypeNode) {
            $isGenericAliasCall = $node->type instanceof IdentifierTypeNode
                && isset($aliases[$node->type->name])
                && $aliases[$node->type->name] instanceof GenericTypeAlias;

            if ($isGenericAliasCall) {
                /** @var IdentifierTypeNode $aliasIdent */
                $aliasIdent = $node->type;
                /** @var GenericTypeAlias $entry */
                $entry = $aliases[$aliasIdent->name];
                $genericTypes = [];
                foreach ($node->genericTypes as $gt) {
                    $genericTypes[] = self::substituteAliasesInternal($gt, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);
                }

                return self::expandGenericAlias(
                    $aliasIdent->name,
                    $entry,
                    $genericTypes,
                    $aliases,
                    $visited,
                    $hasRecursivePlaceholder,
                    $resolverContext,
                    $genericDepth
                );
            }

            $isClassStringMap = $node->type instanceof IdentifierTypeNode
                && strtolower($node->type->name) === 'class-string-map';
            $argAliases = $aliases;
            $genericTypes = [];

            foreach ($node->genericTypes as $idx => $gt) {
                if ($idx === 0 && $gt instanceof TemplateDeclarationTypeNode) {
                    $genericTypes[] = self::substituteAliasesInternal($gt, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);
                    unset($argAliases[$gt->name]);
                } elseif ($idx === 0 && $isClassStringMap && $gt instanceof IdentifierTypeNode) {
                    $genericTypes[] = $gt;
                    unset($argAliases[$gt->name]);
                } else {
                    $genericTypes[] = self::substituteAliasesInternal($gt, $argAliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);
                }
            }

            $genericType = self::substituteAliasesInternal($node->type, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);

            return new GenericTypeNode(
                $genericType instanceof IdentifierTypeNode ? $genericType : $node->type,
                $genericTypes,
                $node->variances
            );
        }

        if ($node instanceof NullableTypeNode) {
            return new NullableTypeNode(self::substituteAliasesInternal($node->type, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth));
        }

        if ($node instanceof UnionTypeNode) {
            $types = [];
            foreach ($node->types as $t) {
                $types[] = self::substituteAliasesInternal($t, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);
            }

            foreach ($types as $t) {
                if ($t instanceof IdentifierTypeNode && strtolower($t->name) === 'mixed') {
                    return new IdentifierTypeNode('mixed');
                }
            }

            return new UnionTypeNode($types);
        }

        if ($node instanceof IntersectionTypeNode) {
            $types = [];
            foreach ($node->types as $t) {
                $types[] = self::substituteAliasesInternal($t, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);
            }

            $filtered = array_values(array_filter($types, function ($t) {
                return ! ($t instanceof IdentifierTypeNode && strtolower($t->name) === 'mixed');
            }));

            if (\count($filtered) === 0) {
                return new IdentifierTypeNode('mixed');
            }

            if (\count($filtered) === 1) {
                return $filtered[0];
            }

            return new IntersectionTypeNode($filtered);
        }

        if ($node instanceof ArrayShapeNode) {
            $newItems = [];
            foreach ($node->items as $item) {
                $newItems[] = new ArrayShapeItemNode(
                    $item->keyName,
                    $item->optional,
                    self::substituteAliasesInternal($item->valueType, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth)
                );
            }

            $newUnsealed = null;
            if ($node->unsealedType !== null) {
                $valAliases = $aliases;
                $unsealedKey = $node->unsealedType->keyType !== null
                    ? self::substituteAliasesInternal($node->unsealedType->keyType, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth)
                    : null;
                if ($node->unsealedType->keyType instanceof TemplateDeclarationTypeNode) {
                    unset($valAliases[$node->unsealedType->keyType->name]);
                }
                $unsealedVal = self::substituteAliasesInternal($node->unsealedType->valueType, $valAliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth);
                $newUnsealed = new ArrayShapeUnsealedTypeNode($unsealedVal, $unsealedKey);
            }

            if ($node->sealed) {
                return ArrayShapeNode::createSealed($newItems, $node->kind);
            }

            return ArrayShapeNode::createUnsealed($newItems, $newUnsealed, $node->kind);
        }

        if ($node instanceof ObjectShapeNode) {
            $newItems = [];
            foreach ($node->items as $item) {
                $newItems[] = new ObjectShapeItemNode(
                    $item->keyName,
                    $item->optional,
                    self::substituteAliasesInternal($item->valueType, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth)
                );
            }

            return new ObjectShapeNode($newItems);
        }

        if ($node instanceof ConditionalTypeNode) {
            return new ConditionalTypeNode(
                self::substituteAliasesInternal($node->subjectType, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                self::substituteAliasesInternal($node->targetType, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                self::substituteAliasesInternal($node->if, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                self::substituteAliasesInternal($node->else, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                $node->negated
            );
        }

        if ($node instanceof ConditionalTypeForParameterNode) {
            return new ConditionalTypeForParameterNode(
                $node->parameterName,
                self::substituteAliasesInternal($node->targetType, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                self::substituteAliasesInternal($node->if, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                self::substituteAliasesInternal($node->else, $aliases, $visited, $hasRecursivePlaceholder, $resolverContext, $genericDepth),
                $node->negated
            );
        }

        return $node;
    }

    /**
     * @param list<TypeNode> $args
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, true> $visited
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|null $resolverContext
     * @param array<string, int> $genericDepth
     */
    private static function expandGenericAlias(
        string $aliasName,
        GenericTypeAlias $alias,
        array $args,
        array $aliases,
        array $visited,
        bool &$hasRecursivePlaceholder,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|null $resolverContext,
        array $genericDepth
    ): TypeNode {
        $canonicalName = $alias->originalName ?? $aliasName;

        /** @var array<string, TypeNode> $bindings */
        $bindings = [];
        /** @var list<array{alias: string, template: string, arg: TypeNode, bound: TypeNode}> $deferredConstraints */
        $deferredConstraints = [];
        $boundViolation = null;

        foreach ($alias->templateTypes as $idx => $templateTag) {
            $tName = $templateTag->name;
            $hasExplicitArg = isset($args[$idx]);

            if ($hasExplicitArg) {
                $argNode = $args[$idx];
            } else {
                $fallback = $templateTag->default ?? $templateTag->bound ?? new IdentifierTypeNode('mixed');
                $argNode = $bindings !== []
                    ? TemplateSubstitutor::substitute($fallback, $bindings)
                    : $fallback;
            }

            if ($templateTag->bound !== null && $boundViolation === null && ($hasExplicitArg || $templateTag->default !== null)) {
                $boundCheck = self::checkGenericAliasBound(
                    $canonicalName,
                    $tName,
                    $argNode,
                    $templateTag->bound,
                    $bindings,
                    $resolverContext
                );
                if ($boundCheck instanceof InvalidGenericAliasBoundTypeNode) {
                    $boundViolation = $boundCheck;
                } elseif ($boundCheck !== null) {
                    $deferredConstraints[] = $boundCheck;
                }
            }

            $bindings[$tName] = $argNode;
        }

        if ($boundViolation !== null) {
            return $boundViolation;
        }

        $argKeyParts = [];
        foreach ($alias->templateTypes as $templateTag) {
            $argKeyParts[] = (string) $bindings[$templateTag->name];
        }
        $instantiationKey = $canonicalName . '<' . implode(', ', $argKeyParts) . '>';

        if (isset($visited[$instantiationKey])) {
            $hasRecursivePlaceholder = true;

            return self::createRecursiveAliasPlaceholder($instantiationKey);
        }

        $currentDepth = $genericDepth[$canonicalName] ?? 0;
        if ($currentDepth >= self::MAX_GENERIC_ALIAS_EXPANSION_DEPTH) {
            return new IdentifierTypeNode('mixed');
        }

        $nextVisited = $visited;
        $nextVisited[$instantiationKey] = true;

        $nextDepth = $genericDepth;
        $nextDepth[$canonicalName] = $currentDepth + 1;

        $instantiatedBody = TemplateSubstitutor::substitute($alias->type, $bindings);

        $expansionAliases = $aliases;
        if ($alias->scopeAliases !== []) {
            $expansionAliases = [...$alias->scopeAliases, ...$expansionAliases];
        }
        if (! isset($expansionAliases[$canonicalName])) {
            $expansionAliases[$canonicalName] = $alias;
        }

        $localRecursivePlaceholder = false;
        $expanded = self::substituteAliasesInternal(
            $instantiatedBody,
            $expansionAliases,
            $nextVisited,
            $localRecursivePlaceholder,
            $resolverContext,
            $nextDepth
        );

        if ($localRecursivePlaceholder) {
            if (
                $expanded instanceof IdentifierTypeNode
                && $expanded->getAttribute('typephp_recursive_alias_name') === $instantiationKey
            ) {
                return new IdentifierTypeNode('mixed');
            }

            self::bindRecursiveAliases($expanded, [$instantiationKey => $expanded]);
            $hasRecursivePlaceholder = true;
        }

        if ($deferredConstraints !== []) {
            if ($expanded instanceof BoundedAliasTypeNode) {
                return new BoundedAliasTypeNode($expanded->inner, [...$deferredConstraints, ...$expanded->constraints]);
            }

            return new BoundedAliasTypeNode($expanded, $deferredConstraints);
        }

        return $expanded;
    }

    /**
     * Checks an upper bound (`of`) on a generic type alias argument.
     * Returns null when satisfied, InvalidGenericAliasBoundTypeNode when violated by concrete types,
     * or a deferred constraint array when either side is not yet concrete (e.g. outer @template or AST time).
     *
     * @param array<string, TypeNode> $bindings
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|null $resolverContext
     *
     * @return InvalidGenericAliasBoundTypeNode|array{alias: string, template: string, arg: TypeNode, bound: TypeNode}|null
     */
    private static function checkGenericAliasBound(
        string $aliasName,
        string $templateName,
        TypeNode $argNode,
        TypeNode $rawBound,
        array $bindings,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|null $resolverContext
    ): InvalidGenericAliasBoundTypeNode|array|null {
        $bound = $bindings !== []
            ? TemplateSubstitutor::substitute($rawBound, $bindings)
            : $rawBound;

        if ($bound instanceof IdentifierTypeNode && strtolower($bound->name) === 'mixed') {
            return null;
        }

        if ($resolverContext !== null) {
            $bound = SpecialTypeResolver::resolve($bound, $resolverContext);
            $checkArg = SpecialTypeResolver::resolve($argNode, $resolverContext);
        } else {
            $checkArg = $argNode;
        }

        if (! self::isConcreteTypeForBoundCheck($checkArg) || ! self::isConcreteTypeForBoundCheck($bound)) {
            return [
                'alias' => $aliasName,
                'template' => $templateName,
                'arg' => $checkArg,
                'bound' => $bound,
            ];
        }

        if (TemplateManager::checkVariance($checkArg, $bound, GenericTypeNode::VARIANCE_COVARIANT)) {
            return null;
        }

        return new InvalidGenericAliasBoundTypeNode($aliasName, $templateName, $checkArg, $bound);
    }

    public static function isConcreteTypeForBoundCheck(TypeNode $node): bool
    {
        if ($node instanceof IdentifierTypeNode) {
            $lower = strtolower($node->name);
            if ($lower === 'self' || $lower === 'static' || $lower === 'parent' || $lower === '$this') {
                return false;
            }

            if (SpecialTypeResolver::isBuiltInTypeKeyword($node->name)) {
                return true;
            }

            if (! ClassNameValidator::isValid($node->name)) {
                return false;
            }

            return class_exists($node->name, false)
                || interface_exists($node->name, false)
                || enum_exists($node->name, false)
                || ($node->getAttribute('typephp_resolved') === true && (class_exists($node->name) || interface_exists($node->name) || enum_exists($node->name)));
        }

        if ($node instanceof \PHPStan\PhpDocParser\Ast\Type\ConstTypeNode || $node instanceof ArrayShapeNode || $node instanceof ObjectShapeNode || $node instanceof CallableTypeNode) {
            return true;
        }

        if ($node instanceof ArrayTypeNode || $node instanceof NullableTypeNode) {
            return self::isConcreteTypeForBoundCheck($node->type);
        }

        if ($node instanceof TemplateDeclarationTypeNode) {
            return self::isConcreteTypeForBoundCheck($node->bound);
        }

        if ($node instanceof GenericTypeNode) {
            if (! self::isConcreteTypeForBoundCheck($node->type)) {
                return false;
            }
            foreach ($node->genericTypes as $gt) {
                if (! self::isConcreteTypeForBoundCheck($gt)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $member) {
                if (! self::isConcreteTypeForBoundCheck($member)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    private static function createRecursiveAliasPlaceholder(string $name): IdentifierTypeNode
    {
        $placeholder = new IdentifierTypeNode($name);
        $placeholder->setAttribute('typephp_recursive_alias_name', $name);
        $placeholder->setAttribute('typephp_resolved', true);

        return $placeholder;
    }

    /**
     * Checks whether a function key denotes an instrumented Closure or ArrowFunction.
     */
    public static function isClosureKey(string $function): bool
    {
        return str_starts_with($function, '{closure#');
    }

    /**
     * Checks whether a contract is already cached for the given key.
     */
    public static function hasContract(string $function): bool
    {
        return isset(self::$cache[$function]);
    }

    /**
     * Returns source metadata for a registered closure contract, if available.
     *
     * @return array{file: string, line: int, namespace: string, enclosingClass: ?string}|null
     */
    public static function getClosureMetadata(string $closureKey): ?array
    {
        return self::$closureMeta[$closureKey] ?? null;
    }

    /**
     * Parses and caches a FunctionContract for an instrumented Closure or ArrowFunction.
     *
     * @param list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}> $paramsMeta
     */
    public static function registerClosureContract(
        string $closureKey,
        string $docText,
        string $file,
        int $line,
        string $namespace,
        ?string $enclosingClass,
        array $paramsMeta,
        bool $returnAllowsNull,
        bool $isNativeArrayReturn,
        ?string $enclosingCallable = null
    ): void {
        if (isset(self::$cache[$closureKey])) {
            return;
        }

        $normalizedClass = ($enclosingClass !== null && $enclosingClass !== '') ? $enclosingClass : null;
        self::$closureMeta[$closureKey] = [
            'file' => $file,
            'line' => $line,
            'namespace' => $namespace,
            'enclosingClass' => $normalizedClass,
        ];
        SpecialTypeResolver::registerClosureContext($closureKey, $file, $namespace, $normalizedClass);

        /** @var array<string, TypeNode> $types */
        $types = [];
        /** @var array<string, TypeNode> $paramOuts */
        $paramOuts = [];
        /** @var array<string, true> $byRefInvariantParams */
        $byRefInvariantParams = [];
        /** @var array<string, TemplateTagValueNode> $templates */
        $templates = [];
        /** @var array<string, TemplateTagValueNode> $classTemplates */
        $classTemplates = [];
        /** @var array<string, TypeNode|GenericTypeAlias> $aliases */
        $aliases = [];
        /** @var array<string, bool> $sensitiveParams */
        $sensitiveParams = [];
        /** @var array<string, true> $nativeArrayParams */
        $nativeArrayParams = [];
        $baseParamNames = [];
        $baseParamVariadic = [];
        $baseParamByRef = [];
        $baseParamAllowsNull = [];
        $baseParamNativeArrayOrIterable = [];
        $returnType = null;

        foreach ($paramsMeta as $idx => $meta) {
            [$pName, $isVariadic, $allowsNull, $isSensitive, $isNativeArray, $isNativeArrayOrIterable] = $meta;
            $baseParamNames[$idx] = $pName;
            $baseParamVariadic[$pName] = $isVariadic;
            $baseParamByRef[$pName] = $meta[6] ?? false;
            $baseParamAllowsNull[$pName] = $allowsNull;
            $baseParamNativeArrayOrIterable[$pName] = $isNativeArrayOrIterable;
            if ($isNativeArray) {
                $nativeArrayParams[$pName] = true;
            }
            if ($isSensitive) {
                $sensitiveParams[$pName] = true;
            }
        }

        $refClass = null;
        if (
            $normalizedClass !== null
            && (
                class_exists($normalizedClass, false)
                || interface_exists($normalizedClass, false)
                || trait_exists($normalizedClass, false)
                || enum_exists($normalizedClass, false)
                || class_exists($normalizedClass)
                || interface_exists($normalizedClass)
                || trait_exists($normalizedClass)
                || enum_exists($normalizedClass)
            )
        ) {
            try {
                /** @var class-string<object> $normalizedClass */
                $refClass = new \ReflectionClass($normalizedClass);
                self::parseClassLevelDocs($refClass, $classTemplates, $aliases);
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        if ($enclosingCallable !== null && $enclosingCallable !== '' && $enclosingCallable !== $closureKey) {
            $enclosingContract = self::parse($enclosingCallable);
            foreach ($enclosingContract['aliases'] as $aName => $aEntry) {
                $aliases[$aName] = $aEntry;
            }
            foreach ($enclosingContract['classTemplates'] as $tName => $tTag) {
                if (! isset($classTemplates[$tName])) {
                    $classTemplates[$tName] = $tTag;
                }
            }
        }

        if (! self::shouldIgnoreDoc($docText)) {
            try {
                $phpDocNode = DocblockExtractor::parseDocString($docText);
                $extractedTemplates = DocblockExtractor::extractTemplates($phpDocNode);

                /** @var array<string, true> $ignoredTemplateNames */
                $ignoredTemplateNames = [];
                foreach (array_keys($classTemplates) as $tName) {
                    $ignoredTemplateNames[$tName] = true;
                }
                foreach (array_keys($extractedTemplates) as $tName) {
                    $ignoredTemplateNames[$tName] = true;
                }

                if ($refClass !== null) {
                    DocblockExtractor::extractAliases($phpDocNode, $aliases, $refClass, $ignoredTemplateNames, true);
                } elseif (str_contains($docText, '-type') || str_contains($docText, 'import-type')) {
                    self::extractFileScopedClosureAliases($phpDocNode, $aliases, $file, $namespace, true);
                }

                foreach ($extractedTemplates as $name => $tag) {
                    if ($tag->bound !== null || $tag->default !== null) {
                        $bound = $tag->bound !== null
                            ? SpecialTypeResolver::resolve(self::substituteAliases($tag->bound, $aliases, [], $refClass), $closureKey, null, $ignoredTemplateNames)
                            : null;
                        $default = $tag->default !== null
                            ? SpecialTypeResolver::resolve(self::substituteAliases($tag->default, $aliases, [], $refClass), $closureKey, null, $ignoredTemplateNames)
                            : null;
                        $tag = new TemplateTagValueNode($tag->name, $bound, $tag->description, $default);
                    }
                    $templates[$name] = $tag;
                }

                $paramIndex = 0;
                foreach (DocblockExtractor::getParamTags($phpDocNode) as $paramName => $paramTag) {
                    if ($paramName === '' && isset($baseParamNames[$paramIndex])) {
                        $paramName = $baseParamNames[$paramIndex];
                    }
                    $paramIndex++;

                    $type = $paramTag->type;
                    if ($paramTag->isVariadic || ($baseParamVariadic[$paramName] ?? false)) {
                        if ($baseParamNativeArrayOrIterable[$paramName] ?? false) {
                            $type = new ArrayTypeNode($type);
                        } elseif (
                            ! ($type instanceof ArrayTypeNode)
                            && ! ($type instanceof GenericTypeNode && \in_array(strtolower((string) $type->type), ['array', 'list', 'iterable', 'traversable', 'non-empty-array', 'non-empty-list'], true))
                        ) {
                            $type = new ArrayTypeNode($type);
                        }
                    }

                    if (
                        Config::isRespectNativeNullabilityEnabled()
                        && ($baseParamAllowsNull[$paramName] ?? false)
                        && ! self::typeContainsNull($type)
                    ) {
                        $type = new NullableTypeNode($type);
                    }

                    $substitutedType = self::substituteAliases($type, $aliases, [], $refClass);
                    $resolvedType = SpecialTypeResolver::resolve($substitutedType, $closureKey, null, $ignoredTemplateNames);

                    if ($resolvedType instanceof IdentifierTypeNode && strtolower($resolvedType->name) === 'mixed') {
                        continue;
                    }

                    $types[$paramName] = $resolvedType;
                }

                foreach (DocblockExtractor::getParamOutTags($phpDocNode) as $paramName => $paramOutTag) {
                    $substitutedType = self::substituteAliases($paramOutTag->type, $aliases, [], $refClass);
                    $paramOuts[$paramName] = SpecialTypeResolver::resolve($substitutedType, $closureKey, null, $ignoredTemplateNames);
                }

                foreach ($baseParamByRef as $pName => $isByRef) {
                    if ($isByRef && ! isset($paramOuts[$pName]) && isset($types[$pName])) {
                        $paramOuts[$pName] = $types[$pName];
                        $byRefInvariantParams[$pName] = true;
                    }
                }

                $returnTag = DocblockExtractor::getReturnTag($phpDocNode);
                if ($returnTag !== null) {
                    $substitutedReturn = self::substituteAliases($returnTag->type, $aliases, [], $refClass);
                    $returnType = SpecialTypeResolver::resolve($substitutedReturn, $closureKey, null, $ignoredTemplateNames);

                    if (
                        Config::isRespectNativeNullabilityEnabled()
                        && $returnAllowsNull
                        && ! self::typeContainsNull($returnType)
                    ) {
                        $returnType = new NullableTypeNode($returnType);
                    }
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        $allTemplates = [...$classTemplates, ...$templates];
        $paramsUseGenerics = false;
        if ($allTemplates !== []) {
            foreach ($types as $tNode) {
                if (self::typeReferencesTemplate($tNode, $allTemplates)) {
                    $paramsUseGenerics = true;

                    break;
                }
            }
            if (! $paramsUseGenerics) {
                foreach ($paramOuts as $tNode) {
                    if (self::typeReferencesTemplate($tNode, $allTemplates)) {
                        $paramsUseGenerics = true;

                        break;
                    }
                }
            }
        }

        $paramsAreDynamic = false;
        foreach ($types as $tNode) {
            $tStr = (string) $tNode;
            if (
                str_contains($tStr, 'static')
                || str_contains($tStr, '$this')
                || ($tNode instanceof BoundedAliasTypeNode && $tNode->hasDynamicConstraint())
            ) {
                $paramsAreDynamic = true;

                break;
            }
        }
        if (! $paramsAreDynamic) {
            foreach ($paramOuts as $tNode) {
                $tStr = (string) $tNode;
                if (
                    str_contains($tStr, 'static')
                    || str_contains($tStr, '$this')
                    || ($tNode instanceof BoundedAliasTypeNode && $tNode->hasDynamicConstraint())
                ) {
                    $paramsAreDynamic = true;

                    break;
                }
            }
        }

        $returnUsesMethodTemplates = $returnType !== null && $templates !== [] && self::typeReferencesTemplate($returnType, $templates);
        $returnUsesGenerics = $returnUsesMethodTemplates || ($returnType !== null && $classTemplates !== [] && self::typeReferencesTemplate($returnType, $classTemplates));

        $returnIsThis = false;
        $returnIsDynamic = false;
        if ($returnType !== null) {
            $retStr = (string) $returnType;
            $returnIsThis = ($returnType instanceof \PHPStan\PhpDocParser\Ast\Type\ThisTypeNode)
                || ($returnType instanceof IdentifierTypeNode && strtolower($returnType->name) === '$this');
            $returnIsDynamic = $returnIsThis
                || str_contains($retStr, 'static')
                || str_contains($retStr, '$this')
                || ($returnType instanceof BoundedAliasTypeNode && $returnType->hasDynamicConstraint());
        }

        $flags = self::computeContractFlags(
            $types,
            $returnType,
            $paramsUseGenerics,
            $returnUsesGenerics,
            $aliases,
            $templates,
            $paramsAreDynamic,
            $allTemplates,
            $returnIsThis,
            $nativeArrayParams,
            $isNativeArrayReturn
        );

        self::$cache[$closureKey] = [
            'types' => $types,
            'constrainedTypes' => $flags['constrainedTypes'],
            'paramConditionals' => $flags['paramConditionals'],
            'paramOuts' => $paramOuts,
            'byRefInvariantParams' => $byRefInvariantParams,
            'selfOut' => null,
            'templates' => $templates,
            'classTemplates' => $classTemplates,
            'allTemplates' => $allTemplates,
            'return' => $returnType,
            'aliases' => $aliases,
            'sensitiveParams' => $sensitiveParams,
            'hasParamContract' => \count($types) > 0,
            'hasParamOutContract' => \count($paramOuts) > 0,
            'hasSelfOutContract' => false,
            'hasReturnContract' => $returnType !== null,
            'paramsUseGenerics' => $paramsUseGenerics,
            'paramsAreDynamic' => $paramsAreDynamic,
            'returnUsesGenerics' => $returnUsesGenerics,
            'returnUsesMethodTemplates' => $returnUsesMethodTemplates,
            'returnIsThis' => $returnIsThis,
            'returnIsDynamic' => $returnIsDynamic,
            'allParamsUnconstrained' => $flags['allParamsUnconstrained'],
            'returnUnconstrained' => $flags['returnUnconstrained'],
            'returnHasConditional' => $flags['returnHasConditional'],
            'returnAllowsNull' => $flags['returnAllowsNull'],
            'paramsAreSimple' => $flags['paramsAreSimple'],
            'hasCrossReferencedBounds' => $flags['hasCrossReferencedBounds'],
            'paramsNeedPreInference' => $flags['paramsNeedPreInference'],
            'isSimple' => $flags['isSimple'],
        ];
    }

    /**
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     */
    private static function extractFileScopedClosureAliases(
        \PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode $phpDocNode,
        array &$aliases,
        string $file,
        string $namespace,
        bool $overrideExisting = false
    ): void {
        $localDefined = [];
        foreach ($phpDocNode->getTagsByName('@psalm-type') as $tag) {
            if ($tag->value instanceof \PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasTagValueNode && ! ($tag->value->type instanceof \PHPStan\PhpDocParser\Ast\Type\InvalidTypeNode)) {
                $aliases[$tag->value->alias] = DocblockExtractor::buildAliasEntry($tag->value);
                $localDefined[$tag->value->alias] = true;
            }
        }

        foreach ($phpDocNode->getTagsByName('@phpstan-type') as $tag) {
            if ($tag->value instanceof \PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasTagValueNode && ! ($tag->value->type instanceof \PHPStan\PhpDocParser\Ast\Type\InvalidTypeNode)) {
                $aliases[$tag->value->alias] = DocblockExtractor::buildAliasEntry($tag->value);
                $localDefined[$tag->value->alias] = true;
            }
        }

        $importTags = [
            ...$phpDocNode->getTagsByName('@psalm-import-type'),
            ...$phpDocNode->getTagsByName('@phpstan-import-type'),
        ];

        foreach ($importTags as $tag) {
            if ($tag->value instanceof \PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasImportTagValueNode) {
                $importTag = $tag->value;
                $localName = $importTag->importedAs ?? $importTag->importedAlias;
                if (($overrideExisting || ! isset($aliases[$localName])) && ! isset($localDefined[$localName])) {
                    $rawFrom = (string) $importTag->importedFrom;
                    if (str_starts_with($rawFrom, DocblockNormalizer::FUNCTION_IMPORT_PREFIX)) {
                        $fnTarget = substr($rawFrom, \strlen(DocblockNormalizer::FUNCTION_IMPORT_PREFIX));
                        $resolvedFn = SpecialTypeResolver::resolveFunctionNameForFile($fnTarget, $file, $namespace);
                        $resolvedType = DocblockExtractor::resolveImportedFunctionTypeAlias($resolvedFn, $importTag->importedAlias);
                    } elseif (str_contains($rawFrom, DocblockNormalizer::METHOD_IMPORT_SEPARATOR)) {
                        [$classPart, $methodName] = explode(DocblockNormalizer::METHOD_IMPORT_SEPARATOR, $rawFrom, 2);
                        $fqcnSource = SpecialTypeResolver::resolveFqcnForFile($classPart, $file, true, $namespace);
                        $resolvedType = DocblockExtractor::resolveImportedMethodTypeAlias($fqcnSource, $methodName, $importTag->importedAlias);
                    } else {
                        $fqcnSource = SpecialTypeResolver::resolveFqcnForFile($rawFrom, $file, true, $namespace);
                        $resolvedType = DocblockExtractor::resolveImportedTypeAlias($fqcnSource, $importTag->importedAlias);
                    }
                    if ($resolvedType !== null) {
                        $aliases[$localName] = $resolvedType;
                    }
                }
            }
        }

        /** @var array<string, true> $allAliasNames */
        $allAliasNames = array_fill_keys(array_keys($aliases), true);
        /** @var array<string, TypeNode> $plainScopeAliases */
        $plainScopeAliases = [];
        foreach ($aliases as $aKey => $aVal) {
            if ($aVal instanceof TypeNode) {
                $plainScopeAliases[$aKey] = $aVal;
            }
        }

        foreach ($aliases as $name => $entry) {
            if (! ($entry instanceof GenericTypeAlias)) {
                continue;
            }

            /** @var array<string, true> $localTemplateNames */
            $localTemplateNames = [];
            foreach ($entry->templateTypes as $tTag) {
                $localTemplateNames[$tTag->name] = true;
            }

            $ignoredForBody = [...$allAliasNames, ...$localTemplateNames];
            $scopedPlain = array_diff_key($plainScopeAliases, $localTemplateNames);
            $resolvedTemplateTypes = [];
            /** @var array<string, true> $declaredSoFar */
            $declaredSoFar = [];

            foreach ($entry->templateTypes as $tTag) {
                $ignoredForParam = [...$allAliasNames, ...$declaredSoFar, $tTag->name => true];
                $paramPlainScope = array_diff_key($plainScopeAliases, $declaredSoFar, [$tTag->name => true]);

                $bound = $tTag->bound;
                if ($bound !== null) {
                    if ($paramPlainScope !== []) {
                        $bound = self::substituteAliases($bound, $paramPlainScope);
                    }
                    if ($file !== '') {
                        $bound = SpecialTypeResolver::resolveForFile($bound, $file, $namespace, true, $ignoredForParam);
                    }
                }

                $default = $tTag->default;
                if ($default !== null) {
                    if ($paramPlainScope !== []) {
                        $default = self::substituteAliases($default, $paramPlainScope);
                    }
                    if ($file !== '') {
                        $default = SpecialTypeResolver::resolveForFile($default, $file, $namespace, true, $ignoredForParam);
                    }
                }

                $lowerBound = $tTag->lowerBound;
                if ($lowerBound !== null) {
                    if ($paramPlainScope !== []) {
                        $lowerBound = self::substituteAliases($lowerBound, $paramPlainScope);
                    }
                    if ($file !== '') {
                        $lowerBound = SpecialTypeResolver::resolveForFile($lowerBound, $file, $namespace, true, $ignoredForParam);
                    }
                }

                $declaredSoFar[$tTag->name] = true;
                $resolvedTemplateTypes[] = new TemplateTagValueNode($tTag->name, $bound, $tTag->description, $default, $lowerBound);
            }

            $body = $scopedPlain !== []
                ? self::substituteAliases($entry->type, $scopedPlain, [$name => true])
                : $entry->type;
            if ($file !== '') {
                $body = SpecialTypeResolver::resolveForFile($body, $file, $namespace, true, $ignoredForBody);
            }

            $aliases[$name] = new GenericTypeAlias($body, $resolvedTemplateTypes, $entry->originalName ?? $name);
        }

        DocblockExtractor::wireGenericAliasScopes($aliases);

        foreach ($aliases as $name => $entry) {
            if ($entry instanceof TypeNode) {
                $substituted = self::substituteAliases($entry, $aliases, [$name => true]);
                $aliases[$name] = $file !== ''
                    ? SpecialTypeResolver::resolveForFile($substituted, $file, $namespace)
                    : $substituted;
            }
        }

        foreach ($aliases as $name => $entry) {
            if ($entry instanceof TypeNode) {
                $aliases[$name] = self::bindRecursiveAliases($entry, $aliases);
            }
        }
    }
}
