<?php

declare(strict_types=1);

namespace TypePHP\Internal\Checker;

use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\OffsetAccessTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ThisTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Docblock\BoundedAliasTypeNode;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockNormalizer;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\InvalidGenericAliasBoundTypeNode;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Generics\TemplateSubstitutor;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Validator\GenericValidator;
use TypePHP\Internal\Validator\TypeValidatorRegistry;
use TypePHP\Internal\Wrapper\CallableWrapper;

/**
 * Evaluates inline variable (`@var`), class property, and single-element collection mutation
 * validation contracts at runtime.
 *
 * Performance & Mechanical Sympathy Architecture:
 * Inline property and local variable checks can fire inside tight loops. Overhead is minimized via:
 *
 * - Shared O(1) negative property cache (`$nullPropertyCache`) checked directly by
 *   `RuntimeTypeChecker` and `MemberAssignChecker` so unannotated properties bail out on a single
 *   `isset()` before entering `InlineChecker`.
 * - Pre-classified AST parse cache (`$parsedTypeNodeCache` storing `[$typeNode, $needsContext]`),
 *   3D file/class context caches (`$resolvedFileTypeCache`, `$resolvedClassContextCache`),
 *   static/instance generic property caches (`$resolvedStaticPropertyTypeCache`,
 *   `$instancePropertyTypeCache` WeakMap), and O(1) lookup tables (`SCALAR_TYPES`, `ARRAY_TYPES`)
 *   to skip context resolution and reflection when types are self-contained.
 * - O(1) leaf element validation (`validateCollectionElementMutation()`) in hybrid mode to avoid
 *   full-collection copies on single-element writes.
 *
 * @internal
 */
final class InlineChecker
{
    /**
     * In-memory cache for tokenized and parsed TypeNode ASTs and their context necessity flag.
     *
     * @var array<string, array{0: TypeNode, 1: bool}>
     */
    private static array $parsedTypeNodeCache = [];

    /**
     * In-memory 3D cache for resolved class contexts with static bounds: [$className][$methodName][$typeString] => array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}.
     *
     * @var array<string, array<string, array<string, array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}>>>
     */
    private static array $resolvedClassContextCache = [];

    /**
     * In-memory 2D cache for properties known to have no DocBlock annotations: [$className][$propName] => true.
     *
     * @var array<string, array<string, true>>
     */
    public static array $nullPropertyCache = [];

    /**
     * Cache for whether a class property's type references generic templates:
     * [$className][$propName] => bool.
     *
     * @var array<string, array<string, bool>>
     */
    private static array $propertyUsesTemplatesCache = [];

    /**
     * Cache for whether a class has any methods declaring @self-out or @this-out:
     * [$className] => bool.
     *
     * @var array<string, bool>
     */
    private static array $classHasSelfOutCache = [];

    /**
     * In-memory cache for resolved static property generic types: [$className][$propName] => TypeNode.
     *
     * @var array<string, array<string, TypeNode>>
     */
    private static array $resolvedStaticPropertyTypeCache = [];

    /**
     * In-memory cache for resolved instance property generic types per object instance.
     *
     * @var \WeakMap<object, array{bindings: array<string, TypeNode>, fallbackKeys: array<string, true>, props: array<string, TypeNode>, fallbacks?: array<string, array{0: int, 1: array<int, true>}>}>|null
     */
    private static ?\WeakMap $instancePropertyTypeCache = null;

    /**
     * In-memory 3D cache for file-resolved TypeNode ASTs: [$file][$namespace][$normalized] => TypeNode.
     *
     * @var array<string, array<string, array<string, TypeNode>>>
     */
    private static array $resolvedFileTypeCache = [];

    /**
     * Memoized check for whether a TypeNode contains any CallableTypeNode signature.
     *
     * @var \WeakMap<TypeNode, bool>|null
     */
    private static ?\WeakMap $containsCallableSignatureCache = null;

    /**
     * @var array<class-string<object>, \ReflectionClass<object>>
     */
    private static array $refClassCache = [];

    /**
     * Pre-substitution resolved base AST cache for class/method contexts:
     * [$className][$methodKey][$file][$typeString] => array{
     *     baseNode: TypeNode,
     *     declaredTemplates: array<string, \PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode>,
     *     targetFunc: string,
     *     hasMethodTemplates: bool,
     *     hasClassTemplates: bool,
     *     isDynamic: bool
     * }
     *
     * @var array<string, array<string, array<string, array<string, array{
     *     baseNode: TypeNode,
     *     declaredTemplates: array<string, \PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode>,
     *     targetFunc: string,
     *     hasMethodTemplates: bool,
     *     hasClassTemplates: bool,
     *     isDynamic: bool
     * }>>>>
     */
    private static array $resolvedBaseClassContextCache = [];

    /**
     * Substituted generic variable AST cache keyed by template binding signature:
     * [$cacheKey][$sig] => array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     *
     * @var array<string, array<string, array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}>>
     */
    private static array $substitutedClassContextCache = [];

    /**
     * Per-property template metadata cache:
     * [$className][$propName] => array{
     *     allTemplates: array<string, \PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode>,
     *     isDynamic: bool,
     *     context: string
     * }
     *
     * @var array<string, array<string, array{
     *     allTemplates: array<string, \PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode>,
     *     isDynamic: bool,
     *     context: string
     * }>>
     */
    private static array $propertyTemplateMetaCache = [];

    /**
     * Cache for PHP 8.4 set-hook metadata per property:
     * [$className][$propName] => ?array{paramType: ?TypeNode, isWidenedNative: bool}
     *
     * @var array<string, array<string, ?array{paramType: ?TypeNode, isWidenedNative: bool}>>
     */
    private static array $propertySetHookMetaCache = [];

    /**
     * Cross-instance substituted property generic type cache:
     * [$className][$propName][$sig] => array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     *
     * @var array<string, array<string, array<string, array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}>>>
     */
    private static array $substitutedPropertyTypeCache = [];

    /**
     * Resets internal type node and function caches. Useful for test isolation.
     */
    public static function reset(): void
    {
        self::$resolvedFileTypeCache = [];
        self::$parsedTypeNodeCache = [];
        self::$resolvedClassContextCache = [];
        self::$refClassCache = [];
        self::$resolvedBaseClassContextCache = [];
        self::$substitutedClassContextCache = [];
        self::$propertyTemplateMetaCache = [];
        self::$propertySetHookMetaCache = [];
        self::$substitutedPropertyTypeCache = [];
        self::$nullPropertyCache = [];
        self::$propertyUsesTemplatesCache = [];
        self::$classHasSelfOutCache = [];
        self::$resolvedStaticPropertyTypeCache = [];
        self::$instancePropertyTypeCache = null;
        self::$containsCallableSignatureCache = null;
    }

    /**
     * Fast lookup set for scalar refinement types.
     */
    private const SCALAR_TYPES = [
        'int' => true,
        'integer' => true,
        'string' => true,
        'bool' => true,
        'boolean' => true,
        'float' => true,
        'double' => true,
        'null' => true,
        'true' => true,
        'false' => true,
        'scalar' => true,
        'numeric' => true,
        'number' => true,
        'positive-int' => true,
        'negative-int' => true,
        'non-positive-int' => true,
        'non-negative-int' => true,
        'non-zero-int' => true,
        'unsigned-int' => true,
        'positive-float' => true,
        'negative-float' => true,
        'non-positive-float' => true,
        'non-negative-float' => true,
        'non-zero-float' => true,
        'finite-float' => true,
        'non-empty-string' => true,
        'numeric-string' => true,
        'lowercase-string' => true,
        'non-empty-lowercase-string' => true,
        'uppercase-string' => true,
        'non-empty-uppercase-string' => true,
        'literal-string' => true,
        'truthy-string' => true,
        'non-falsy-string' => true,
        'class-string' => true,
        'interface-string' => true,
        'trait-string' => true,
        'enum-string' => true,
        'callable-string' => true,
        'truthy' => true,
        'falsy' => true,
        'falsey' => true,
        'array-key' => true,
    ];

    /**
     * Fast lookup set for built-in generic types representing scalar refinements rather than generic objects.
     */
    private const SCALAR_GENERIC_TYPES = [
        'int' => true,
        'integer' => true,
        'float' => true,
        'double' => true,
        'int-mask' => true,
        'int-mask-of' => true,
        'class-string' => true,
        'key-of' => true,
        'value-of' => true,
    ];

    /**
     * Fast lookup set for iterable and collection array types.
     */
    private const ARRAY_TYPES = [
        'array' => true,
        'list' => true,
        'iterable' => true,
        'non-empty-array' => true,
        'non-empty-list' => true,
        'non-empty-array-list' => true,
        'class-string-map' => true,
    ];

    /**
     * Evaluates inline variable validation dynamically based on configuration.
     */
    public static function checkVariable(
        mixed $value,
        string $typeString,
        string $varName,
        string $file,
        TypeValidatorRegistry $registry,
        ?string $caller = null,
        mixed $thisOrClass = null,
        bool $allowEmptyShape = true,
        bool $wrapCallables = true
    ): mixed {
        if (! Config::hasActiveInlineChecks()) {
            return $value;
        }

        try {
            $normalized = DocblockNormalizer::normalize($typeString);
            [$typeNode, $needsContext] = self::parseTypeString($normalized);

            $fallbackMeta = [0, []];
            if ($needsContext && $caller !== null && $caller !== '') {
                [$typeNode, $fallbackMeta] = self::resolveCallerContextWithFallback($typeNode, $caller, $thisOrClass, $file, $normalized);
            } elseif ($file !== '') {
                $callerNamespace = self::extractNamespaceFromCaller($caller);
                $nsKey = $callerNamespace ?? "\0";
                $typeNode = self::$resolvedFileTypeCache[$file][$nsKey][$normalized]
                    ??= SpecialTypeResolver::resolveForFile($typeNode, $file, $callerNamespace);
            }

            if (! self::shouldValidateType($typeNode)) {
                return $value;
            }

            if ($allowEmptyShape && $value === [] && $varName !== 'return' && self::isArrayShapeType($typeNode)) {
                return $value;
            }

            $context = match ($varName) {
                'return' => 'Return value',
                '@new' => 'Object instantiation',
                default => "Variable \$$varName",
            };

            $isObjectGeneric = false;
            if ($typeNode instanceof GenericTypeNode) {
                $baseName = strtolower((string) $typeNode->type);
                $isObjectGeneric = ! isset(self::ARRAY_TYPES[$baseName])
                    && ! isset(self::SCALAR_GENERIC_TYPES[$baseName])
                    && $baseName !== 'new';

                if ($isObjectGeneric) {
                    if (! Config::isInlineGenericsEnabled() && Config::isInlineObjectsEnabled()) {
                        $typeNode = $typeNode->type;
                        $isObjectGeneric = false;
                    } elseif (! Config::isInlineGenericsEnabled() && ! Config::isInlineObjectsEnabled()) {
                        return $value;
                    }
                }
            }

            $needsFallbackMark = false;
            $preRawBindings = null;
            $preFallbacks = null;
            $preExistingBindings = [];
            if ($isObjectGeneric && ($fallbackMeta[0] === -1 || $fallbackMeta[1] !== []) && \is_object($value) && $typeNode instanceof GenericTypeNode) {
                $needsFallbackMark = true;
                $preRawBindings = TemplateManager::$instanceTemplateBindings !== null
                    ? (TemplateManager::$instanceTemplateBindings[$value] ?? null)
                    : null;
                if ($preRawBindings !== null) {
                    $preFallbacks = TemplateManager::$fallbackBoundTemplates !== null
                        ? (TemplateManager::$fallbackBoundTemplates[$value] ?? null)
                        : null;
                    $preExistingBindings = $preFallbacks !== null
                        ? array_diff_key($preRawBindings, $preFallbacks)
                        : $preRawBindings;
                }
            }

            if ($isObjectGeneric && Config::isInlineGenericsEnabled() && \is_object($value) && $typeNode instanceof GenericTypeNode) {
                $err = TemplateManager::bindInstanceFromNode($value, $typeNode, $context);
                if ($err !== null) {
                    return $err;
                }
            }

            $err = $registry->validate($value, $typeNode, $context);
            if ($err !== null) {
                return $err;
            }

            if ($needsFallbackMark && \is_object($value) && $typeNode instanceof GenericTypeNode) {
                $postRawBindings = TemplateManager::$instanceTemplateBindings !== null
                    ? (TemplateManager::$instanceTemplateBindings[$value] ?? null)
                    : null;
                if ($preFallbacks !== null || $postRawBindings !== $preRawBindings) {
                    TemplateManager::markFallbackReturnBindings($value, $typeNode, $fallbackMeta[1], $fallbackMeta[0], $preExistingBindings);
                }
            }

            if ($wrapCallables && Config::isInlineCallablesEnabled()) {
                $value = self::wrapValueCallables($typeNode, $value, $context, $registry);
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore unexpected execution exceptions
        }

        return $value;
    }

    /**
     * Directly validates a mutated collection element in O(1) for hybrid validation mode,
     * wrapping the leaf value when its contract contains a callable signature.
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $path
     */
    public static function validateCollectionElementMutation(
        mixed &$value,
        array $path,
        string $typeString,
        string $varName,
        string $file,
        TypeValidatorRegistry $registry,
        ?string $caller = null,
        mixed $thisOrClass = null,
        ?int $currentCount = null
    ): ErrorMessage|bool {
        if (\count($path) !== 1 || $path[0][0] !== 'dim') {
            return false;
        }

        try {
            $normalized = DocblockNormalizer::normalize($typeString);
            [$typeNode, $needsContext] = self::parseTypeString($normalized);

            if ($needsContext && $caller !== null && $caller !== '') {
                $typeNode = self::resolveCallerContext($typeNode, $caller, $thisOrClass, $file, $normalized);
            } elseif ($file !== '') {
                $callerNamespace = self::extractNamespaceFromCaller($caller);
                $nsKey = $callerNamespace ?? "\0";
                $typeNode = self::$resolvedFileTypeCache[$file][$nsKey][$normalized]
                    ??= SpecialTypeResolver::resolveForFile($typeNode, $file, $callerNamespace);
            }

            $key = $path[0][1];
            $keyStr = \is_string($key) ? $key : (\is_int($key) ? (string) $key : '');

            $aaContract = null;
            if (
                ($typeNode instanceof IdentifierTypeNode && ! SpecialTypeResolver::isBuiltInTypeKeyword($typeNode->name) && is_a($typeNode->name, \ArrayAccess::class, true))
                || ($typeNode instanceof GenericTypeNode && ! \in_array(strtolower((string) $typeNode->type), ['list', 'non-empty-list', 'array', 'non-empty-array', 'iterable'], true) && is_a((string) $typeNode->type, \ArrayAccess::class, true))
            ) {
                $aaContract = MemberAssignChecker::resolveArrayAccessElementContract($typeNode);
            }

            if ($aaContract !== null) {
                if ($key !== null && $aaContract['keyType'] !== null) {
                    $keyErr = $registry->validate($key, $aaContract['keyType'], "Variable \${$varName} key");
                    if ($keyErr !== null) {
                        return $keyErr;
                    }
                }

                if ($aaContract['valueType'] !== null) {
                    $context = "Variable \${$varName}" . ($key !== null ? "['{$keyStr}']" : '[]');
                    $valErr = $registry->validate($value, $aaContract['valueType'], $context);
                    if ($valErr !== null) {
                        return $valErr;
                    }

                    if (Config::isInlineCallablesEnabled()) {
                        $value = self::wrapValueCallables($aaContract['valueType'], $value, $context, $registry);
                    }

                    return true;
                }

                return true;
            }

            if ($typeNode instanceof GenericTypeNode) {
                $base = strtolower((string) $typeNode->type);

                if ($base === 'class-string-map') {
                    if ($key === null) {
                        return false;
                    }

                    return GenericValidator::validateClassStringMapSingleEntry(
                        $key,
                        $value,
                        $typeNode,
                        "Variable \${$varName} key",
                        "Variable \${$varName}['{$keyStr}']",
                        $registry
                    ) ?? true;
                }

                if ($base === 'list' || $base === 'non-empty-list') {
                    if ($key !== null) {
                        if (! \is_int($key)) {
                            return ErrorFactory::createError("Variable \${$varName} must be a list, non-integer key '{$keyStr}' given");
                        }

                        if ($currentCount !== null && ($key < 0 || $key > $currentCount)) {
                            return ErrorFactory::createError("Variable \${$varName} must be a list, non-sequential array (index {$key}) given");
                        }
                    }

                    $valueType = $typeNode->genericTypes[0] ?? null;
                    if ($valueType !== null) {
                        $context = "Variable \${$varName}" . ($key !== null ? "[{$key}]" : '[]');
                        $valErr = $registry->validate($value, $valueType, $context);
                        if ($valErr !== null) {
                            return $valErr;
                        }

                        if (Config::isInlineCallablesEnabled()) {
                            $value = self::wrapValueCallables($valueType, $value, $context, $registry);
                        }

                        return true;
                    }

                    return true;
                }

                if (isset(self::ARRAY_TYPES[$base])) {
                    $genericCount = \count($typeNode->genericTypes);

                    if ($genericCount >= 2 && $typeNode->genericTypes[0] instanceof TemplateDeclarationTypeNode) {
                        if ($key === null) {
                            return false;
                        }

                        return GenericValidator::validateDependentSingleEntry(
                            $key,
                            $value,
                            $typeNode->genericTypes[0],
                            $typeNode->genericTypes[1],
                            "Variable \${$varName} key",
                            "Variable \${$varName}['{$keyStr}']",
                            $registry
                        ) ?? true;
                    }

                    if ($genericCount >= 2 && $key !== null) {
                        $keyType = $typeNode->genericTypes[0];
                        $keyErr = $registry->validate($key, $keyType, "Variable \${$varName} key");
                        if ($keyErr !== null) {
                            return $keyErr;
                        }
                    }

                    $valueType = $genericCount >= 2
                        ? $typeNode->genericTypes[1]
                        : ($typeNode->genericTypes[0] ?? null);

                    if ($valueType !== null) {
                        $context = "Variable \${$varName}" . ($key !== null ? "['{$keyStr}']" : '[]');
                        $valErr = $registry->validate($value, $valueType, $context);
                        if ($valErr !== null) {
                            return $valErr;
                        }

                        if (Config::isInlineCallablesEnabled()) {
                            $value = self::wrapValueCallables($valueType, $value, $context, $registry);
                        }

                        return true;
                    }

                    return true;
                }

                return false;
            }

            if ($typeNode instanceof ArrayTypeNode) {
                $context = "Variable \${$varName}" . ($key !== null ? "[{$keyStr}]" : '[]');
                $valErr = $registry->validate($value, $typeNode->type, $context);
                if ($valErr !== null) {
                    return $valErr;
                }

                if (Config::isInlineCallablesEnabled()) {
                    $value = self::wrapValueCallables($typeNode->type, $value, $context, $registry);
                }

                return true;
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently fall back to prospective whole-structure validation
        }

        return false;
    }

    private static function extractNamespaceFromCaller(?string $caller): ?string
    {
        if ($caller === null || $caller === '') {
            return null;
        }

        $symbol = str_contains($caller, '::') ? explode('::', $caller, 2)[0] : $caller;
        if (str_contains($symbol, '@anonymous')) {
            return null;
        }

        $pos = strrpos($symbol, '\\');

        return $pos !== false ? substr($symbol, 0, $pos) : '';
    }

    /**
     * Checks whether a TypeNode contains any CallableTypeNode signature (memoized in O(1)).
     */
    public static function typeContainsCallableSignature(TypeNode $node): bool
    {
        if ($node instanceof CallableTypeNode) {
            return true;
        }

        if ($node instanceof IdentifierTypeNode || $node instanceof ConstTypeNode) {
            return false;
        }

        self::$containsCallableSignatureCache ??= new \WeakMap();
        if (isset(self::$containsCallableSignatureCache[$node])) {
            return self::$containsCallableSignatureCache[$node];
        }

        return self::$containsCallableSignatureCache[$node] = self::computeTypeContainsCallableSignature($node);
    }

    private static function computeTypeContainsCallableSignature(TypeNode $node): bool
    {
        while ($node instanceof NullableTypeNode || $node instanceof ArrayTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof CallableTypeNode) {
            return true;
        }

        if ($node instanceof GenericTypeNode) {
            foreach ($node->genericTypes as $gt) {
                if (self::typeContainsCallableSignature($gt)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $member) {
                if (self::typeContainsCallableSignature($member)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof ArrayShapeNode) {
            foreach ($node->items as $item) {
                if (self::typeContainsCallableSignature($item->valueType)) {
                    return true;
                }
            }

            return $node->unsealedType !== null && self::typeContainsCallableSignature($node->unsealedType->valueType);
        }

        if ($node instanceof ObjectShapeNode) {
            foreach ($node->items as $item) {
                if (self::typeContainsCallableSignature($item->valueType)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    /**
     * Recursively wraps callables inside a value matching any CallableTypeNode in $typeNode.
     */
    public static function wrapValueCallables(
        TypeNode $typeNode,
        mixed $value,
        string $context,
        TypeValidatorRegistry $registry
    ): mixed {
        if (! Config::isInlineCallablesEnabled() || $value === null) {
            return $value;
        }

        if (! self::typeContainsCallableSignature($typeNode)) {
            return $value;
        }

        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof CallableTypeNode) {
            if (CallableWrapper::isCallable($value)) {
                return CallableWrapper::wrapTypeNode($typeNode, $value, $context . ': Callback', $registry);
            }

            return $value;
        }

        if ($typeNode instanceof UnionTypeNode) {
            $callableBranches = [];
            foreach ($typeNode->types as $member) {
                if (self::typeContainsCallableSignature($member)) {
                    $callableBranches[] = $member;
                }
            }

            if (\count($callableBranches) === 1) {
                return self::wrapValueCallables($callableBranches[0], $value, $context, $registry);
            }

            $matchingBranches = [];
            foreach ($callableBranches as $branch) {
                if ($registry->validate($value, $branch, '') === null) {
                    $matchingBranches[] = $branch;
                }
            }

            if (\count($matchingBranches) === 1) {
                return self::wrapValueCallables($matchingBranches[0], $value, $context, $registry);
            }

            return $value;
        }

        if ($typeNode instanceof IntersectionTypeNode) {
            foreach ($typeNode->types as $member) {
                if (self::typeContainsCallableSignature($member)) {
                    $value = self::wrapValueCallables($member, $value, $context, $registry);
                }
            }

            return $value;
        }

        if ($typeNode instanceof ArrayShapeNode && \is_array($value)) {
            $knownKeys = [];
            $nextAutoIndex = 0;

            foreach ($typeNode->items as $item) {
                $key = self::extractArrayShapeItemKey($item->keyName, $nextAutoIndex);
                $knownKeys[$key] = true;

                if (\array_key_exists($key, $value) && self::typeContainsCallableSignature($item->valueType)) {
                    $keySuffix = \is_int($key) ? "[{$key}]" : "['{$key}']";
                    $value[$key] = self::wrapValueCallables($item->valueType, $value[$key], $context . $keySuffix, $registry);
                }
            }

            if ($typeNode->unsealedType !== null && self::typeContainsCallableSignature($typeNode->unsealedType->valueType)) {
                foreach ($value as $k => $v) {
                    if (isset($knownKeys[$k])) {
                        continue;
                    }
                    $keySuffix = \is_int($k) ? "[{$k}]" : "['{$k}']";
                    $value[$k] = self::wrapValueCallables($typeNode->unsealedType->valueType, $v, $context . $keySuffix, $registry);
                }
            }

            return $value;
        }

        if ($typeNode instanceof ObjectShapeNode && $value instanceof \stdClass) {
            foreach ($typeNode->items as $item) {
                if (! self::typeContainsCallableSignature($item->valueType)) {
                    continue;
                }

                $prop = $item->keyName instanceof IdentifierTypeNode
                    ? $item->keyName->name
                    : (string) $item->keyName;

                if (property_exists($value, $prop)) {
                    $value->$prop = self::wrapValueCallables($item->valueType, $value->$prop, $context . '->' . $prop, $registry);
                }
            }

            return $value;
        }

        if ($typeNode instanceof ArrayTypeNode && \is_array($value)) {
            if (self::typeContainsCallableSignature($typeNode->type)) {
                foreach ($value as $k => $item) {
                    $keySuffix = \is_int($k) ? "[{$k}]" : "['{$k}']";
                    $value[$k] = self::wrapValueCallables($typeNode->type, $item, $context . $keySuffix, $registry);
                }
            }

            return $value;
        }

        if ($typeNode instanceof GenericTypeNode && \is_array($value)) {
            $base = strtolower((string) $typeNode->type);
            if (isset(self::ARRAY_TYPES[$base]) && $base !== 'class-string-map') {
                $innerType = self::extractGenericArrayValueType($typeNode, $base);
                if ($innerType !== null && self::typeContainsCallableSignature($innerType)) {
                    foreach ($value as $k => $item) {
                        $keySuffix = \is_int($k) ? "[{$k}]" : "['{$k}']";
                        $value[$k] = self::wrapValueCallables($innerType, $item, $context . $keySuffix, $registry);
                    }
                }
            }

            return $value;
        }

        return $value;
    }

    /**
     * Wraps only the mutated leaf value for a local @var member mutation ($arr[$k] = $v, $obj->prop = $v).
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    public static function wrapMutatedVariableLeaf(
        mixed $value,
        array $chain,
        mixed $mutatedRoot,
        string $typeString,
        string $varName,
        string $file,
        TypeValidatorRegistry $registry,
        ?string $caller = null,
        mixed $thisOrClass = null
    ): mixed {
        if (! Config::isInlineCallablesEnabled() || $value === null) {
            return $value;
        }

        try {
            $normalized = DocblockNormalizer::normalize($typeString);
            [$typeNode, $needsContext] = self::parseTypeString($normalized);

            if ($needsContext && $caller !== null && $caller !== '') {
                $typeNode = self::resolveCallerContext($typeNode, $caller, $thisOrClass, $file, $normalized);
            } elseif ($file !== '') {
                $callerNamespace = self::extractNamespaceFromCaller($caller);
                $nsKey = $callerNamespace ?? "\0";
                $typeNode = self::$resolvedFileTypeCache[$file][$nsKey][$normalized]
                    ??= SpecialTypeResolver::resolveForFile($typeNode, $file, $callerNamespace);
            }

            if (! self::typeContainsCallableSignature($typeNode)) {
                return $value;
            }

            $leafType = self::resolveLeafTypeForChain($typeNode, $chain, $mutatedRoot, $registry);
            if ($leafType === null) {
                return $value;
            }

            $leafContext = self::formatChainContext("Variable \${$varName}", $chain);

            return self::wrapValueCallables($leafType, $value, $leafContext, $registry);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return $value;
        }
    }

    /**
     * Resolves PHP 8.4 set-hook metadata (explicit @param type and native widening) for a property.
     *
     * @return array{paramType: ?TypeNode, isWidenedNative: bool}|null
     */
    private static function resolveSetHookMeta(string $className, string $propName): ?array
    {
        if (isset(self::$propertySetHookMetaCache[$className]) && \array_key_exists($propName, self::$propertySetHookMetaCache[$className])) {
            return self::$propertySetHookMetaCache[$className][$propName];
        }

        if (\PHP_VERSION_ID < 80400) {
            return self::$propertySetHookMetaCache[$className][$propName] = null;
        }

        $refProp = MemberAssignChecker::getReflectionProperty($className, $propName);
        if ($refProp === null || $refProp->isStatic() || ! $refProp->hasHook(\PropertyHookType::Set)) {
            return self::$propertySetHookMetaCache[$className][$propName] = null;
        }

        $setHook = $refProp->getHook(\PropertyHookType::Set);
        if ($setHook === null) {
            return self::$propertySetHookMetaCache[$className][$propName] = null;
        }

        $hookParams = $setHook->getParameters();
        $paramName = $hookParams !== [] ? $hookParams[0]->getName() : 'value';
        $isWidenedNative = $hookParams !== []
            && $hookParams[0]->getType() !== null
            && $refProp->getType() !== null
            && self::normalizeReflectionType($hookParams[0]->getType()) !== self::normalizeReflectionType($refProp->getType());

        $paramTypeNode = null;
        $doc = $setHook->getDocComment();
        if ($doc !== false && str_contains($doc, '@param')) {
            try {
                $phpDocNode = DocblockExtractor::parseDocString($doc);
                $paramTags = DocblockExtractor::getParamTags($phpDocNode);
                $tag = $paramTags[$paramName] ?? ($paramTags[''] ?? null);
                if ($tag !== null) {
                    $declaringClass = $refProp->getDeclaringClass();
                    $aliases = DocblockParser::parseClassAliases($declaringClass->getName());
                    $tNode = $tag->type;
                    if ($aliases !== []) {
                        $tNode = DocblockParser::substituteAliases($tNode, $aliases, [], $declaringClass);
                    }
                    $paramTypeNode = SpecialTypeResolver::resolve($tNode, $declaringClass);
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e);
            }
        }

        if ($paramTypeNode === null && ! $isWidenedNative) {
            return self::$propertySetHookMetaCache[$className][$propName] = null;
        }

        return self::$propertySetHookMetaCache[$className][$propName] = [
            'paramType' => $paramTypeNode,
            'isWidenedNative' => $isWidenedNative,
        ];
    }

    private static function normalizeReflectionType(?\ReflectionType $type): string
    {
        if ($type === null) {
            return '';
        }

        if ($type instanceof \ReflectionNamedType) {
            $name = strtolower(ltrim($type->getName(), '\\'));
            if ($type->allowsNull() && $name !== 'null' && $name !== 'mixed') {
                $parts = [$name, 'null'];
                sort($parts);

                return implode('|', $parts);
            }

            return $name;
        }

        if ($type instanceof \ReflectionUnionType) {
            $flat = [];
            foreach ($type->getTypes() as $t) {
                foreach (explode('|', self::normalizeReflectionType($t)) as $sub) {
                    if ($sub !== '') {
                        $flat[$sub] = true;
                    }
                }
            }
            $keys = array_keys($flat);
            sort($keys);

            return implode('|', $keys);
        }

        if ($type instanceof \ReflectionIntersectionType) {
            $parts = array_map(
                static fn (\ReflectionType $t): string => self::normalizeReflectionType($t),
                $type->getTypes()
            );
            sort($parts);

            return implode('&', $parts);
        }

        return '';
    }

    /**
     * Wraps only the mutated leaf value for an object or static property member mutation ($obj->prop[$k] = $v).
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    public static function wrapMutatedPropertyLeaf(
        mixed $value,
        array $chain,
        mixed $mutatedRoot,
        mixed $objectOrClass,
        string $propName,
        TypeValidatorRegistry $registry,
        ?string $scopeClass = null
    ): mixed {
        if (! Config::isInlineCallablesEnabled() || $value === null || (! \is_object($objectOrClass) && ! \is_string($objectOrClass))) {
            return $value;
        }

        $runtimeClass = \is_string($objectOrClass) ? $objectOrClass : $objectOrClass::class;
        $className = MemberAssignChecker::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass);

        try {
            $rawTypeNode = DocblockParser::parseProperty($className, $propName);
            if ($rawTypeNode === null || ! self::typeContainsCallableSignature($rawTypeNode)) {
                return $value;
            }

            $typeNode = $rawTypeNode;
            if (\is_object($objectOrClass) && self::propertyUsesTemplates($rawTypeNode, $className, $propName)) {
                $typeNode = self::substitutePropertyGenerics($rawTypeNode, $objectOrClass, $className, $propName);
            } elseif (\is_string($objectOrClass) && self::propertyUsesTemplates($rawTypeNode, $className, $propName)) {
                $typeNode = self::substituteStaticPropertyGenerics($rawTypeNode, $className, $propName);
            }

            $leafType = self::resolveLeafTypeForChain($typeNode, $chain, $mutatedRoot, $registry);
            if ($leafType === null) {
                return $value;
            }

            $leafContext = self::formatChainContext("Property {$className}::\${$propName}", $chain);

            return self::wrapValueCallables($leafType, $value, $leafContext, $registry);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return $value;
        }
    }

    /**
     * Walks a TypeNode along an accessor chain to resolve the TypeNode of the mutated leaf.
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    private static function resolveLeafTypeForChain(
        TypeNode $typeNode,
        array $chain,
        mixed $currentVal,
        TypeValidatorRegistry $registry
    ): ?TypeNode {
        $current = $typeNode;
        $val = $currentVal;

        foreach ($chain as $step) {
            [$kind, $key] = $step;
            $current = self::stepTypeNode($current, $kind, $key, $val, $registry);
            if ($current === null) {
                return null;
            }

            if ($kind === 'dim' && \is_array($val)) {
                if ($key === null) {
                    $lastKey = array_key_last($val);
                    $val = $lastKey !== null ? $val[$lastKey] : null;
                } elseif ((\is_int($key) || \is_string($key)) && \array_key_exists($key, $val)) {
                    $val = $val[$key];
                } else {
                    $val = null;
                }
            } elseif ($kind === 'prop' && $val instanceof \stdClass && \is_string($key) && property_exists($val, $key)) {
                $val = $val->$key;
            } else {
                $val = null;
            }
        }

        return $current;
    }

    /**
     * @param 'dim'|'prop' $kind
     */
    private static function stepTypeNode(
        TypeNode $node,
        string $kind,
        mixed $key,
        mixed $currentVal,
        TypeValidatorRegistry $registry
    ): ?TypeNode {
        while ($node instanceof NullableTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof UnionTypeNode) {
            $candidates = [];
            $matchingValidated = [];

            foreach ($node->types as $member) {
                $stepped = self::stepTypeNode($member, $kind, $key, $currentVal, $registry);
                if ($stepped !== null && self::typeContainsCallableSignature($stepped)) {
                    $candidates[] = $stepped;
                    if ($currentVal !== null && $registry->validate($currentVal, $member, '') === null) {
                        $matchingValidated[] = $stepped;
                    }
                }
            }

            if (\count($matchingValidated) === 1) {
                return $matchingValidated[0];
            }

            if (\count($candidates) === 1) {
                return $candidates[0];
            }

            return $candidates !== [] ? new UnionTypeNode($candidates) : null;
        }

        if ($node instanceof IntersectionTypeNode) {
            $matches = [];
            foreach ($node->types as $member) {
                $stepped = self::stepTypeNode($member, $kind, $key, $currentVal, $registry);
                if ($stepped !== null) {
                    $matches[] = $stepped;
                }
            }

            if ($matches === []) {
                return null;
            }

            return \count($matches) === 1 ? $matches[0] : new IntersectionTypeNode($matches);
        }

        if ($kind === 'dim') {
            if ($node instanceof ArrayShapeNode) {
                $nextAutoIndex = 0;
                foreach ($node->items as $item) {
                    $itemKey = self::extractArrayShapeItemKey($item->keyName, $nextAutoIndex);
                    if ($key !== null && $itemKey === $key) {
                        return $item->valueType;
                    }
                }

                return $node->unsealedType?->valueType;
            }

            if ($node instanceof ArrayTypeNode) {
                return $node->type;
            }

            if ($node instanceof GenericTypeNode) {
                $base = strtolower((string) $node->type);
                if (isset(self::ARRAY_TYPES[$base]) && $base !== 'class-string-map') {
                    return self::extractGenericArrayValueType($node, $base);
                }

                $aaContract = MemberAssignChecker::resolveArrayAccessElementContract($node);

                return $aaContract['valueType'] ?? null;
            }

            return null;
        }

        if ($node instanceof ObjectShapeNode) {
            $targetProp = \is_string($key) ? $key : (\is_int($key) ? (string) $key : '');
            foreach ($node->items as $item) {
                $prop = $item->keyName instanceof IdentifierTypeNode
                    ? $item->keyName->name
                    : (string) $item->keyName;
                if ($prop === $targetProp) {
                    return $item->valueType;
                }
            }
        }

        return null;
    }

    private static function extractGenericArrayValueType(GenericTypeNode $node, string $lowerBase): ?TypeNode
    {
        if ($lowerBase === 'list' || $lowerBase === 'non-empty-list' || $lowerBase === 'non-empty-array-list') {
            return $node->genericTypes[0] ?? null;
        }

        $count = \count($node->genericTypes);
        if ($count >= 2) {
            return $node->genericTypes[1];
        }

        return $node->genericTypes[0] ?? null;
    }

    private static function extractArrayShapeItemKey(?\PHPStan\PhpDocParser\Ast\Node $keyName, int &$nextAutoIndex): string|int
    {
        if ($keyName instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode) {
            return $keyName->value;
        }

        if ($keyName instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode) {
            $key = (int) $keyName->value;
            $nextAutoIndex = max($nextAutoIndex, $key + 1);

            return $key;
        }

        if ($keyName instanceof IdentifierTypeNode) {
            return $keyName->name;
        }

        if ($keyName !== null) {
            return (string) $keyName;
        }

        $key = $nextAutoIndex;
        $nextAutoIndex++;

        return $key;
    }

    /**
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    private static function formatChainContext(string $base, array $chain): string
    {
        $ctx = $base;
        foreach ($chain as [$kind, $key]) {
            if ($kind === 'dim') {
                if ($key === null) {
                    $ctx .= '[]';
                } elseif (\is_int($key)) {
                    $ctx .= "[{$key}]";
                } else {
                    $keyStr = \is_string($key) ? $key : '';
                    $ctx .= "['{$keyStr}']";
                }
            } else {
                $propStr = \is_string($key) ? $key : (\is_int($key) ? (string) $key : '');
                $ctx .= '->' . $propStr;
            }
        }

        return $ctx;
    }

    /**
     * Checks if a TypeNode is or contains an ArrayShapeNode.
     */
    private static function isArrayShapeType(TypeNode $node): bool
    {
        while ($node instanceof NullableTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof ArrayShapeNode) {
            return true;
        }

        if ($node instanceof UnionTypeNode) {
            foreach ($node->types as $subType) {
                if (self::isArrayShapeType($subType)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Evaluates class property validation dynamically based on configuration with zero-allocation 2D caching.
     */
    public static function checkProperty(
        mixed $value,
        mixed $objectOrClass,
        string $propName,
        string $file,
        TypeValidatorRegistry $registry,
        bool $wrapCallables = true,
        ?string $scopeClass = null,
        bool $isBackingStore = false
    ): mixed {
        if (! \is_object($objectOrClass) && ! \is_string($objectOrClass)) {
            return $value;
        }

        $runtimeClass = \is_string($objectOrClass) ? $objectOrClass : $objectOrClass::class;
        $className = MemberAssignChecker::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass);

        if (isset(self::$nullPropertyCache[$className][$propName])) {
            return $value;
        }

        if (! Config::isInlinePropertiesEnabled()) {
            return $value;
        }

        // 1. Enforce magic property access permissions only for non-physical dynamic properties
        $rawTypeNode = null;
        if (
            ! property_exists($className, $propName)
            && MemberAssignChecker::getReflectionProperty($className, $propName) === null
            && Config::isMagicPropertiesEnabled()
        ) {
            $magicContract = DocblockParser::parseMagicPropertyContract($className, $propName);
            if ($magicContract !== null) {
                if (! Config::isMagicPropertyWritesEnabled()) {
                    return $value;
                }

                if (! $magicContract['writable']) {
                    return ErrorFactory::createError("Cannot write to read-only property {$className}::\${$propName}");
                }

                $rawTypeNode = $magicContract['writeType'];
            }
        }

        // 2. Fall back to standard declared class property if not intercepted by a magic contract
        if ($rawTypeNode === null) {
            $rawTypeNode = DocblockParser::parseProperty($className, $propName);
        }

        if ($rawTypeNode === null) {
            self::$nullPropertyCache[$className][$propName] = true;

            return $value;
        }

        if (! $isBackingStore && \PHP_VERSION_ID >= 80400 && \is_object($objectOrClass)) {
            $setHookMeta = self::resolveSetHookMeta($className, $propName);
            if ($setHookMeta !== null) {
                if ($setHookMeta['paramType'] !== null) {
                    if (! self::shouldValidateType($setHookMeta['paramType'])) {
                        return $value;
                    }

                    try {
                        $err = $registry->validate($value, $setHookMeta['paramType'], 'Property ' . $className . '::$' . $propName);
                        if ($err !== null) {
                            return $err;
                        }

                        if ($wrapCallables && Config::isInlineCallablesEnabled()) {
                            $value = self::wrapValueCallables($setHookMeta['paramType'], $value, 'Property ' . $className . '::$' . $propName, $registry);
                        }
                    } catch (\Throwable $e) {
                        DebugLog::swallowed($e);
                    }

                    return $value;
                }

                if ($setHookMeta['isWidenedNative']) {
                    return $value;
                }
            }
        }

        if (! self::shouldValidateType($rawTypeNode)) {
            return $value;
        }

        $propertyUsesTemplates = false;
        $typeNode = $rawTypeNode;
        $fallbackMeta = [0, []];

        if (\is_object($objectOrClass)) {
            $propertyUsesTemplates = self::propertyUsesTemplates($rawTypeNode, $className, $propName);
            if ($propertyUsesTemplates) {
                [$typeNode, $fallbackMeta] = self::substitutePropertyGenericsWithFallback($rawTypeNode, $objectOrClass, $className, $propName);
            }
        } elseif (\is_string($objectOrClass)) {
            $propertyUsesTemplates = self::propertyUsesTemplates($rawTypeNode, $className, $propName);
            if ($propertyUsesTemplates) {
                $typeNode = self::substituteStaticPropertyGenerics($rawTypeNode, $className, $propName);
            }
        }

        $needsFallbackMark = false;
        $preRawBindings = null;
        $preFallbacks = null;
        $preExistingBindings = [];
        if (($fallbackMeta[0] === -1 || $fallbackMeta[1] !== []) && \is_object($value) && $typeNode instanceof GenericTypeNode) {
            $needsFallbackMark = true;
            $preRawBindings = TemplateManager::$instanceTemplateBindings !== null
                ? (TemplateManager::$instanceTemplateBindings[$value] ?? null)
                : null;
            if ($preRawBindings !== null) {
                $preFallbacks = TemplateManager::$fallbackBoundTemplates !== null
                    ? (TemplateManager::$fallbackBoundTemplates[$value] ?? null)
                    : null;
                $preExistingBindings = $preFallbacks !== null
                    ? array_diff_key($preRawBindings, $preFallbacks)
                    : $preRawBindings;
            }
        }

        try {
            $err = $registry->validate($value, $typeNode, 'Property ' . $className . '::$' . $propName);
            if ($err !== null) {
                if (
                    $propertyUsesTemplates &&
                    \is_object($objectOrClass) &&
                    self::classHasSelfOut($className) &&
                    self::trySelfOutTransition($value, $objectOrClass, $propName, $registry)
                ) {
                    return $value;
                }

                return $err;
            }

            if ($needsFallbackMark && \is_object($value) && $typeNode instanceof GenericTypeNode) {
                $postRawBindings = TemplateManager::$instanceTemplateBindings !== null
                    ? (TemplateManager::$instanceTemplateBindings[$value] ?? null)
                    : null;
                if ($preFallbacks !== null || $postRawBindings !== $preRawBindings) {
                    TemplateManager::markFallbackReturnBindings($value, $typeNode, $fallbackMeta[1], $fallbackMeta[0], $preExistingBindings);
                }
            }

            if ($wrapCallables && Config::isInlineCallablesEnabled()) {
                $value = self::wrapValueCallables($typeNode, $value, 'Property ' . $className . '::$' . $propName, $registry);
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore unexpected execution exceptions
        }

        return $value;
    }

    /**
     * Checks if a property's declared type references class generic templates with memoization.
     */
    private static function propertyUsesTemplates(TypeNode $rawTypeNode, string $className, string $propName): bool
    {
        if (isset(self::$propertyUsesTemplatesCache[$className][$propName])) {
            return self::$propertyUsesTemplatesCache[$className][$propName];
        }

        $allTemplates = DocblockParser::parseClassTemplates($className);

        if ($allTemplates === []) {
            $constructorTarget = $className . '::__construct';
            $contract = DocblockParser::parse($constructorTarget);
            $allTemplates = [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];
        }

        if ($allTemplates === []) {
            return self::$propertyUsesTemplatesCache[$className][$propName] = false;
        }

        return self::$propertyUsesTemplatesCache[$className][$propName] = DocblockParser::typeReferencesTemplate($rawTypeNode, $allTemplates);
    }

    /**
     * Checks if a class declares any methods containing @self-out or @this-out annotations with memoization.
     */
    public static function classHasSelfOut(string $className): bool
    {
        if (isset(self::$classHasSelfOutCache[$className])) {
            return self::$classHasSelfOutCache[$className];
        }

        if (! class_exists($className) && ! trait_exists($className) && ! interface_exists($className)) {
            return self::$classHasSelfOutCache[$className] = false;
        }

        try {
            /** @var class-string<object> $className */
            $ref = new \ReflectionClass($className);
            foreach ($ref->getMethods() as $method) {
                $doc = $method->getDocComment();
                if ($doc !== false && (str_contains($doc, 'self-out') || str_contains($doc, 'this-out'))) {
                    return self::$classHasSelfOutCache[$className] = true;
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore reflection errors
        }

        return self::$classHasSelfOutCache[$className] = false;
    }

    /**
     * Attempts a typestate transition when a property assignment to $this fails against current bindings.
     */
    private static function trySelfOutTransition(mixed $value, object $object, string $propName, TypeValidatorRegistry $registry): bool
    {
        if (! Config::isSelfOutEnabled()) {
            return false;
        }

        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 7);
        $callerFrame = null;
        $callerFunction = null;
        $contract = null;

        foreach ($trace as $frame) {
            if (isset($frame['object'], $frame['class']) && $frame['object'] === $object) {
                if ($frame['class'] === 'TypePHP\Internal\RuntimeTypeChecker' || str_starts_with($frame['class'], 'TypePHP\\Internal\\')) {
                    continue;
                }

                $candidateFunction = $frame['class'] . '::' . $frame['function'];
                $candidateContract = DocblockParser::parse($candidateFunction);

                if (($candidateContract['hasSelfOutContract'] ?? false) && $candidateContract['selfOut'] !== null) {
                    $callerFrame = $frame;
                    $callerFunction = $candidateFunction;
                    $contract = $candidateContract;

                    break;
                }
            }
        }

        if ($callerFrame === null || $callerFunction === null || $contract === null) {
            return false;
        }

        $selfOutNode = $contract['selfOut'];
        $allTemplates = [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];
        $boundTemplates = (\count($allTemplates) > 0)
            ? TemplateManager::getBoundTemplates($callerFunction, $object, $allTemplates)
            : [];

        if (\count($boundTemplates) > 0 || \count($allTemplates) > 0) {
            $selfOutNode = TemplateSubstitutor::substitute($selfOutNode, $boundTemplates, $allTemplates);
            $selfOutNode = SpecialTypeResolver::resolve($selfOutNode, $callerFunction, $object);
        }

        $vars = $callerFrame['args'] ?? [];
        if (
            $selfOutNode instanceof ConditionalTypeForParameterNode ||
            $selfOutNode instanceof ConditionalTypeNode
        ) {
            $selfOutNode = ConditionalChecker::resolve($selfOutNode, $vars, $boundTemplates, $registry, $callerFunction);
        }

        if (! ($selfOutNode instanceof GenericTypeNode)) {
            return false;
        }

        $previousBindings = TemplateManager::getBoundTemplatesForInstance($object);

        TemplateManager::bindInstanceFromNode($object, $selfOutNode, forceBind: true);

        $className = $object::class;
        $propTypeNode = DocblockParser::parseProperty($className, $propName);
        if ($propTypeNode !== null) {
            $propTypeNode = self::substitutePropertyGenerics($propTypeNode, $object, $className);
        }

        $testErr = $propTypeNode !== null
            ? $registry->validate($value, $propTypeNode, 'Property ' . $className . '::$' . $propName)
            : null;

        if ($testErr === null) {
            return true;
        }

        TemplateManager::restoreInstanceBindings($object, $previousBindings);

        return false;
    }

    /**
     * Resolves caller class or function context and applies templates & type aliases to the AST.
     */
    private static function resolveCallerContext(
        TypeNode $typeNode,
        ?string $caller = null,
        mixed $thisOrClass = null,
        string $file = '',
        string $normalized = ''
    ): TypeNode {
        return self::resolveCallerContextWithFallback($typeNode, $caller, $thisOrClass, $file, $normalized)[0];
    }

    /**
     * @return array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     */
    private static function resolveCallerContextWithFallback(
        TypeNode $typeNode,
        ?string $caller = null,
        mixed $thisOrClass = null,
        string $file = '',
        string $normalized = ''
    ): array {
        if ($caller !== null && $caller !== '') {
            if (str_contains($caller, '::')) {
                [$className, $methodName] = explode('::', $caller, 2);
                $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;

                return self::resolveClassContextWithFallback(
                    $typeNode,
                    $className,
                    $methodName,
                    $thisObj,
                    $file,
                    $normalized
                );
            }

            return self::resolveFunctionContextWithFallback($typeNode, $caller, $file);
        }

        if ($file !== '') {
            $typeNode = SpecialTypeResolver::resolveForFile($typeNode, $file);
        }

        return [$typeNode, [0, []]];
    }

    /**
     * Resolves templates and aliases within standalone functions.
     *
     * @return array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     */
    private static function resolveFunctionContextWithFallback(TypeNode $typeNode, string $functionName, string $file = ''): array
    {
        if (! \function_exists($functionName)) {
            if ($file !== '') {
                $typeNode = SpecialTypeResolver::resolveForFile($typeNode, $file, self::extractNamespaceFromCaller($functionName));
            }

            return [$typeNode, [0, []]];
        }

        $fallbackMeta = [0, []];

        try {
            $refFunc = new \ReflectionFunction($functionName);

            $contract = DocblockParser::parse($functionName);
            $declaredTemplates = $contract['templates'] ?? [];
            $aliases = $contract['aliases'] ?? [];
            /** @var array<string, true> $ignoredTemplates */
            $ignoredTemplates = $declaredTemplates !== [] ? array_fill_keys(array_keys($declaredTemplates), true) : [];

            if ($aliases !== []) {
                $typeNode = DocblockParser::substituteAliases($typeNode, $aliases, [], $refFunc);
            }

            $typeNode = SpecialTypeResolver::resolve($typeNode, $refFunc, null, $ignoredTemplates);

            if ($file !== '') {
                $refFile = $refFunc->getFileName();
                if ($refFile === false || str_replace('\\', '/', $refFile) !== str_replace('\\', '/', $file)) {
                    $typeNode = SpecialTypeResolver::resolveForFile($typeNode, $file, self::extractNamespaceFromCaller($functionName), true, $ignoredTemplates);
                }
            }

            $boundTemplates = TemplateManager::getBoundTemplates($functionName, null, $declaredTemplates);

            if (\count($boundTemplates) > 0 || \count($declaredTemplates) > 0) {
                $fallbackMeta = TemplateManager::collectUnboundGenericArgIndices($typeNode, $boundTemplates, $declaredTemplates);
                $subNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $declaredTemplates);
                $typeNode = ($subNode instanceof OffsetAccessTypeNode)
                    ? SpecialTypeResolver::resolve($subNode, $refFunc)
                    : $subNode;
            }
        } catch (\ReflectionException $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return [$typeNode, $fallbackMeta];
    }

    /**
     * Resolves templates, aliases, and class context within class methods using multi-tier memoization.
     *
     * @return array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     */
    private static function resolveClassContextWithFallback(
        TypeNode $typeNode,
        string $className,
        ?string $methodName,
        ?object $thisObj,
        string $file = '',
        string $normalized = ''
    ): array {
        $methodKey = $methodName ?? '';
        $typeKey = $normalized !== '' ? $normalized : (string) $typeNode;
        $basePlan = self::$resolvedBaseClassContextCache[$className][$methodKey][$file][$typeKey] ?? null;

        if ($basePlan === null) {
            if (
                ! class_exists($className, false)
                && ! interface_exists($className, false)
                && ! trait_exists($className, false)
                && ! class_exists($className)
                && ! interface_exists($className)
                && ! trait_exists($className)
            ) {
                if ($file !== '') {
                    $callerNamespace = self::extractNamespaceFromCaller($className . '::' . $methodKey);
                    $typeNode = SpecialTypeResolver::resolveForFile($typeNode, $file, $callerNamespace);
                }

                return [$typeNode, [0, []]];
            }

            $targetFunc = ($methodName !== '{closure}' && $methodName !== null && ! str_starts_with($methodName, '{closure'))
                ? $className . '::' . $methodName
                : $className . '::__construct';

            $contract = DocblockParser::parse($targetFunc);
            $hasMethodTemplates = ($contract['templates'] ?? []) !== [];
            $hasClassTemplates = ($contract['classTemplates'] ?? []) !== [];
            $declaredTemplates = $contract['allTemplates'] ?? [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];

            try {
                /** @var class-string<object> $className */
                $refClass = self::$refClassCache[$className] ??= new \ReflectionClass($className);
                $classAliases = ($contract['aliases'] ?? []) !== []
                    ? $contract['aliases']
                    : DocblockParser::parseClassAliases($className);

                $baseNode = $typeNode;
                if ($classAliases !== []) {
                    $baseNode = DocblockParser::substituteAliases($baseNode, $classAliases, [], $refClass);
                }

                /** @var array<string, true> $ignoredTemplates */
                $ignoredTemplates = $declaredTemplates !== [] ? array_fill_keys(array_keys($declaredTemplates), true) : [];
                $baseStr = (string) $baseNode;
                $isDynamic = str_contains($baseStr, 'static') || str_contains($baseStr, '$this');

                $baseNode = SpecialTypeResolver::resolve($baseNode, $refClass, null, $ignoredTemplates);

                if ($file !== '') {
                    $refFile = $refClass->getFileName();
                    if ($refFile === false || str_replace('\\', '/', $refFile) !== str_replace('\\', '/', $file)) {
                        $callerNamespace = self::extractNamespaceFromCaller($className . '::' . $methodKey);
                        $baseNode = SpecialTypeResolver::resolveForFile($baseNode, $file, $callerNamespace, true, $ignoredTemplates);
                    }
                }

                $basePlan = self::$resolvedBaseClassContextCache[$className][$methodKey][$file][$typeKey] = [
                    'baseNode' => $baseNode,
                    'declaredTemplates' => $declaredTemplates,
                    'targetFunc' => $targetFunc,
                    'hasMethodTemplates' => $hasMethodTemplates,
                    'hasClassTemplates' => $hasClassTemplates,
                    'isDynamic' => $isDynamic,
                ];
            } catch (\ReflectionException $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore

                return [$typeNode, [0, []]];
            }
        }

        $baseNode = $basePlan['baseNode'];
        $declaredTemplates = $basePlan['declaredTemplates'];

        if ($declaredTemplates === []) {
            if ($basePlan['isDynamic'] && $thisObj !== null) {
                /** @var class-string<object> $className */
                $refClass = self::$refClassCache[$className] ??= new \ReflectionClass($className);
                $baseNode = SpecialTypeResolver::resolve($baseNode, $refClass, $thisObj);
            }

            return [$baseNode, [0, []]];
        }

        $targetFunc = $basePlan['targetFunc'];
        if ($thisObj !== null && ! $basePlan['hasMethodTemplates']) {
            $boundTemplates = TemplateManager::getInstanceBindingsFast($thisObj);
        } elseif ($thisObj === null && ! $basePlan['hasClassTemplates']) {
            $boundTemplates = TemplateManager::$topCallFrame[$targetFunc] ?? [];
        } else {
            $boundTemplates = TemplateManager::getBoundTemplates($targetFunc, $thisObj, $declaredTemplates);
        }

        $thisFallbackKeys = $thisObj !== null ? TemplateManager::getFallbackBoundTemplates($thisObj) : [];
        $boundCount = \count($boundTemplates);
        $sig = null;
        $subCacheKey = null;

        if (! $basePlan['isDynamic'] && $boundCount <= 4) {
            $subCacheKey = $className . '::' . $methodKey . '@' . $file . '@' . $typeKey;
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

            if ($sig !== null && isset(self::$substitutedClassContextCache[$subCacheKey][$sig])) {
                return self::$substitutedClassContextCache[$subCacheKey][$sig];
            }
        }

        $concreteBindings = $thisFallbackKeys !== []
            ? array_diff_key($boundTemplates, $thisFallbackKeys)
            : $boundTemplates;
        $fallbackMeta = TemplateManager::collectUnboundGenericArgIndices($baseNode, $concreteBindings, $declaredTemplates);
        $resolvedNode = TemplateSubstitutor::substitute($baseNode, $boundTemplates, $declaredTemplates);

        if ($basePlan['isDynamic'] || $resolvedNode instanceof OffsetAccessTypeNode) {
            /** @var class-string<object> $className */
            $refClass = self::$refClassCache[$className] ??= new \ReflectionClass($className);
            $resolvedNode = SpecialTypeResolver::resolve($resolvedNode, $refClass, $thisObj);
        }

        $result = [$resolvedNode, $fallbackMeta];

        if ($sig !== null && $subCacheKey !== null) {
            self::$substitutedClassContextCache[$subCacheKey][$sig] = $result;
        }

        return $result;
    }

    /**
     * Substitutes generic template types declared on class properties.
     */
    private static function substitutePropertyGenerics(TypeNode $typeNode, object $object, string $className, string $propName = ''): TypeNode
    {
        return self::substitutePropertyGenericsWithFallback($typeNode, $object, $className, $propName)[0];
    }

    /**
     * @return array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     */
    private static function substitutePropertyGenericsWithFallback(TypeNode $typeNode, object $object, string $className, string $propName = ''): array
    {
        $boundTemplates = TemplateManager::getInstanceBindingsFast($object);
        $fallbackKeys = TemplateManager::getFallbackBoundTemplates($object);
        $cachePropKey = ($propName !== '' && $className !== $object::class) ? ($className . '::$' . $propName) : $propName;

        if ($propName !== '') {
            self::$instancePropertyTypeCache ??= new \WeakMap();
            $entry = self::$instancePropertyTypeCache[$object] ?? null;
            if ($entry !== null && $entry['bindings'] === $boundTemplates && $entry['fallbackKeys'] === $fallbackKeys && isset($entry['props'][$cachePropKey])) {
                return [$entry['props'][$cachePropKey], $entry['fallbacks'][$cachePropKey] ?? [0, []]];
            }
        }

        $meta = $propName !== '' ? (self::$propertyTemplateMetaCache[$className][$propName] ?? null) : null;
        if ($meta === null) {
            $allTemplates = DocblockParser::parseClassTemplates($className);
            if ($allTemplates === []) {
                $contract = DocblockParser::parse($className . '::__construct');
                $allTemplates = $contract['allTemplates'] ?? [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];
            }

            $rawStr = (string) $typeNode;
            $meta = [
                'allTemplates' => $allTemplates,
                'isDynamic' => str_contains($rawStr, 'static') || str_contains($rawStr, '$this'),
                'context' => 'Property ' . $className . '::$' . $propName,
            ];

            if ($propName !== '') {
                self::$propertyTemplateMetaCache[$className][$propName] = $meta;
            }
        }

        $allTemplates = $meta['allTemplates'];
        $isDynamic = $meta['isDynamic'];

        $sig = null;
        if ($propName !== '' && ! $isDynamic && \count($boundTemplates) <= 4) {
            $boundCount = \count($boundTemplates);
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
            } elseif ($fallbackKeys !== []) {
                $sig .= '!fb:' . implode(',', array_keys($fallbackKeys));
            }

            if ($sig !== null && isset(self::$substitutedPropertyTypeCache[$className][$propName][$sig])) {
                [$resolvedType, $fallbackMeta] = self::$substitutedPropertyTypeCache[$className][$propName][$sig];
                self::storeInstancePropertyCache($object, $boundTemplates, $fallbackKeys, $cachePropKey, $resolvedType, $fallbackMeta);

                return [$resolvedType, $fallbackMeta];
            }
        }

        $fallbackMeta = [0, []];
        if ($boundTemplates !== [] || $allTemplates !== []) {
            $concreteBindings = $fallbackKeys !== []
                ? array_diff_key($boundTemplates, $fallbackKeys)
                : $boundTemplates;
            $fallbackMeta = TemplateManager::collectUnboundGenericArgIndices($typeNode, $concreteBindings, $allTemplates);
            $subNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $allTemplates);

            if (($isDynamic || $subNode instanceof OffsetAccessTypeNode) && (class_exists($className, false) || interface_exists($className, false) || trait_exists($className, false) || class_exists($className))) {
                try {
                    /** @var class-string<object> $className */
                    $refClass = self::$refClassCache[$className] ??= new \ReflectionClass($className);
                    $typeNode = SpecialTypeResolver::resolve($subNode, $refClass, $object);
                } catch (\ReflectionException $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                    $typeNode = $subNode;
                }
            } else {
                $typeNode = $subNode;
            }
        }

        if ($sig !== null && $propName !== '') {
            self::$substitutedPropertyTypeCache[$className][$propName][$sig] = [$typeNode, $fallbackMeta];
        }

        if ($propName !== '') {
            self::storeInstancePropertyCache($object, $boundTemplates, $fallbackKeys, $cachePropKey, $typeNode, $fallbackMeta);
        }

        return [$typeNode, $fallbackMeta];
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, true> $fallbackKeys
     * @param array{0: int, 1: array<int, true>} $fallbackMeta
     */
    private static function storeInstancePropertyCache(
        object $object,
        array $boundTemplates,
        array $fallbackKeys,
        string $propName,
        TypeNode $typeNode,
        array $fallbackMeta
    ): void {
        self::$instancePropertyTypeCache ??= new \WeakMap();
        $entry = self::$instancePropertyTypeCache[$object] ?? null;
        if ($entry === null || $entry['bindings'] !== $boundTemplates || $entry['fallbackKeys'] !== $fallbackKeys) {
            self::$instancePropertyTypeCache[$object] = [
                'bindings' => $boundTemplates,
                'fallbackKeys' => $fallbackKeys,
                'props' => [$propName => $typeNode],
                'fallbacks' => [$propName => $fallbackMeta],
            ];
        } else {
            $entry['props'][$propName] = $typeNode;
            $entry['fallbacks'][$propName] = $fallbackMeta;
            self::$instancePropertyTypeCache[$object] = $entry;
        }
    }

    /**
     * Substitutes generic template types declared on static class properties with zero-allocation memoization.
     */
    private static function substituteStaticPropertyGenerics(TypeNode $typeNode, string $className, string $propName): TypeNode
    {
        if (isset(self::$resolvedStaticPropertyTypeCache[$className][$propName])) {
            return self::$resolvedStaticPropertyTypeCache[$className][$propName];
        }

        $allTemplates = DocblockParser::parseClassTemplates($className);

        if ($allTemplates === []) {
            $constructorTarget = $className . '::__construct';
            $contract = DocblockParser::parse($constructorTarget);
            $allTemplates = [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];
        }

        $classBindings = TemplateManager::getClassInheritedBindings($className);
        $classAliases = DocblockParser::parseClassAliases($className);

        $refClass = null;
        if (class_exists($className, false) || class_exists($className) || interface_exists($className) || trait_exists($className)) {
            /** @var class-string<object> $className */
            $refClass = new \ReflectionClass($className);
        }

        if ($classAliases !== []) {
            $typeNode = DocblockParser::substituteAliases($typeNode, $classAliases, [], $refClass);
        }

        if (\count($classBindings) > 0 || \count($allTemplates) > 0) {
            $typeNode = TemplateSubstitutor::substitute($typeNode, $classBindings, $allTemplates);
        }

        if ($refClass !== null) {
            $typeNode = SpecialTypeResolver::resolve($typeNode, $refClass);
        }

        return self::$resolvedStaticPropertyTypeCache[$className][$propName] = $typeNode;
    }

    /**
     * Inspects a TypeNode to check if it requires caller context resolution (templates, aliases, self/static/$this).
     */
    private static function needsContextResolution(TypeNode $node): bool
    {
        while ($node instanceof NullableTypeNode || $node instanceof ArrayTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof BoundedAliasTypeNode) {
            return true;
        }

        if ($node instanceof ThisTypeNode || $node instanceof OffsetAccessTypeNode || $node instanceof ConditionalTypeNode || $node instanceof ConditionalTypeForParameterNode || $node instanceof TemplateDeclarationTypeNode) {
            return true;
        }

        if ($node instanceof IdentifierTypeNode) {
            $lower = strtolower($node->name);
            if (\in_array($lower, ['self', 'static', 'parent', '$this'], true)) {
                return true;
            }

            return ! SpecialTypeResolver::isBuiltInTypeKeyword($lower);
        }

        if ($node instanceof GenericTypeNode) {
            return true;
        }

        if ($node instanceof ConstTypeNode) {
            $constExpr = $node->constExpr;
            if ($constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode && $constExpr->className !== '') {
                return true;
            }

            return false;
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $subType) {
                if (self::needsContextResolution($subType)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof ArrayShapeNode) {
            foreach ($node->items as $item) {
                if (self::needsContextResolution($item->valueType)) {
                    return true;
                }
            }

            if ($node->unsealedType !== null) {
                if ($node->unsealedType->keyType !== null && self::needsContextResolution($node->unsealedType->keyType)) {
                    return true;
                }

                return self::needsContextResolution($node->unsealedType->valueType);
            }

            return false;
        }

        if ($node instanceof ObjectShapeNode) {
            foreach ($node->items as $item) {
                if (self::needsContextResolution($item->valueType)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof CallableTypeNode) {
            foreach ($node->parameters as $p) {
                if (self::needsContextResolution($p->type)) {
                    return true;
                }
            }

            return self::needsContextResolution($node->returnType);
        }

        return false;
    }

    /**
     * Parses and caches a type string into a TypeNode AST along with its context requirement flag.
     *
     * @return array{0: TypeNode, 1: bool}
     */
    private static function parseTypeString(string $typeString): array
    {
        if (isset(self::$parsedTypeNodeCache[$typeString])) {
            return self::$parsedTypeNodeCache[$typeString];
        }

        [$typeParser, $lexer] = self::getTypeParserComponents();
        $tokens = new TokenIterator($lexer->tokenize($typeString));
        $typeNode = $typeParser->parse($tokens);
        $needsContext = self::needsContextResolution($typeNode);

        return self::$parsedTypeNodeCache[$typeString] = [$typeNode, $needsContext];
    }

    /**
     * @return array{TypeParser, Lexer}
     */
    private static function getTypeParserComponents(): array
    {
        /** @var TypeParser|null $typeParser */
        static $typeParser = null;
        /** @var Lexer|null $lexer */
        static $lexer = null;

        if ($typeParser === null || $lexer === null) {
            $configParser = new ParserConfig(usedAttributes: []);
            $lexer = new Lexer($configParser);
            $constExprParser = new ConstExprParser($configParser);
            $typeParser = new TypeParser($configParser, $constExprParser);
        }

        return [$typeParser, $lexer];
    }

    private static function shouldValidateType(TypeNode $node): bool
    {
        while ($node instanceof NullableTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof InvalidGenericAliasBoundTypeNode || $node instanceof BoundedAliasTypeNode) {
            return true;
        }

        $checkArrays = Config::isInlineArraysEnabled();

        if ($node instanceof CallableTypeNode) {
            return Config::isInlineCallablesEnabled();
        }

        if ($node instanceof ObjectShapeNode || $node instanceof ArrayShapeNode || $node instanceof ArrayTypeNode) {
            return $checkArrays;
        }

        if ($node instanceof IdentifierTypeNode) {
            $lower = strtolower($node->name);

            if ($lower === 'mixed') {
                return false;
            }

            if ($lower === 'callable' || $lower === 'pure-callable' || $lower === 'static-closure' || $lower === 'static-pure-closure') {
                return Config::isInlineCallablesEnabled();
            }

            if (isset(self::ARRAY_TYPES[$lower])) {
                return $checkArrays;
            }

            if (isset(self::SCALAR_TYPES[$lower])) {
                return Config::isInlineScalarsEnabled();
            }

            return Config::isInlineObjectsEnabled();
        }

        if ($node instanceof GenericTypeNode) {
            $lower = strtolower((string) $node->type);
            if (isset(self::ARRAY_TYPES[$lower])) {
                return $checkArrays;
            }

            if (isset(self::SCALAR_GENERIC_TYPES[$lower])) {
                return Config::isInlineScalarsEnabled();
            }

            if ($lower === 'new') {
                return Config::isInlineObjectsEnabled();
            }

            if (Config::isInlineGenericsEnabled()) {
                return true;
            }

            return Config::isInlineObjectsEnabled();
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $t) {
                if (self::shouldValidateType($t)) {
                    return true;
                }
            }

            return false;
        }

        return Config::isInlineScalarsEnabled();
    }
}
