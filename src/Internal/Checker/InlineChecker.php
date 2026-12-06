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
use TypePHP\Internal\Docblock\DocblockNormalizer;
use TypePHP\Internal\Docblock\DocblockParser;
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
     * Resets internal type node and function caches. Useful for test isolation.
     */
    public static function reset(): void
    {
        self::$resolvedFileTypeCache = [];
        self::$parsedTypeNodeCache = [];
        self::$resolvedClassContextCache = [];
        self::$nullPropertyCache = [];
        self::$propertyUsesTemplatesCache = [];
        self::$classHasSelfOutCache = [];
        self::$resolvedStaticPropertyTypeCache = [];
        self::$instancePropertyTypeCache = null;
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
        bool $allowEmptyShape = true
    ): mixed {
        if (! Config::hasActiveInlineChecks()) {
            return $value;
        }

        try {
            $normalized = DocblockNormalizer::normalize($typeString);
            [$typeNode, $needsContext] = self::parseTypeString($normalized);

            if ($file !== '') {
                $callerNamespace = self::extractNamespaceFromCaller($caller);
                $nsKey = $callerNamespace ?? "\0";
                $typeNode = self::$resolvedFileTypeCache[$file][$nsKey][$normalized]
                    ??= SpecialTypeResolver::resolveForFile($typeNode, $file, $callerNamespace);
            }

            $fallbackMeta = [0, []];
            if ($needsContext && $caller !== null) {
                [$typeNode, $fallbackMeta] = self::resolveCallerContextWithFallback($typeNode, $caller, $thisOrClass);
            }

            if (! self::shouldValidateType($typeNode)) {
                return $value;
            }

            if ($allowEmptyShape && $value === [] && $varName !== 'return' && self::isArrayShapeType($typeNode)) {
                return $value;
            }

            $context = ($varName === 'return') ? 'Return value' : "Variable \$$varName";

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

            $preExistingBindings = null;
            if ($isObjectGeneric && ($fallbackMeta[0] === -1 || $fallbackMeta[1] !== []) && \is_object($value) && $typeNode instanceof GenericTypeNode) {
                $preExistingBindings = TemplateManager::getConcreteInstanceBindings($value);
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

            if ($preExistingBindings !== null && \is_object($value) && $typeNode instanceof GenericTypeNode) {
                TemplateManager::markFallbackReturnBindings($value, $typeNode, $fallbackMeta[1], $fallbackMeta[0], $preExistingBindings);
            }

            if (Config::isInlineCallablesEnabled()) {
                if ($typeNode instanceof CallableTypeNode || ($typeNode instanceof IdentifierTypeNode && strtolower($typeNode->name) === 'callable')) {
                    $cbPrefix = ($varName === 'return') ? 'Return value: Callback' : "Variable \$$varName: Callback";

                    return CallableWrapper::wrapTypeNode($typeNode, $value, $cbPrefix, $registry);
                }

                if ($typeNode instanceof ArrayShapeNode && \is_array($value)) {
                    $value = self::wrapShapeCallables($typeNode, $value, $context, $registry);
                } elseif (\is_array($value)) {
                    $value = self::wrapCollectionCallables($typeNode, $value, $context, $registry);
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore unexpected execution exceptions
        }

        return $value;
    }

    /**
     * Directly validates a mutated collection element in O(1) for hybrid validation mode.
     *
     * Returns ErrorMessage on violation, true when directly validated OK,
     * or false when the resolved type (e.g. ArrayShapeNode, UnionTypeNode) must fall back
     * to prospective whole-structure validation.
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $path
     */
    public static function validateCollectionElementMutation(
        mixed $value,
        array $path,
        string $typeString,
        string $varName,
        string $file,
        TypeValidatorRegistry $registry,
        ?string $caller = null,
        mixed $thisOrClass = null
    ): ErrorMessage|bool {
        if (\count($path) !== 1 || $path[0][0] !== 'dim') {
            return false;
        }

        try {
            $normalized = DocblockNormalizer::normalize($typeString);
            [$typeNode, $needsContext] = self::parseTypeString($normalized);

            if ($file !== '') {
                $callerNamespace = self::extractNamespaceFromCaller($caller);
                $nsKey = $callerNamespace ?? "\0";
                $typeNode = self::$resolvedFileTypeCache[$file][$nsKey][$normalized]
                    ??= SpecialTypeResolver::resolveForFile($typeNode, $file, $callerNamespace);
            }

            if ($needsContext && $caller !== null) {
                $typeNode = self::resolveCallerContext($typeNode, $caller, $thisOrClass);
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

                    return $registry->validate($value, $aaContract['valueType'], $context) ?? true;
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
                    if ($key !== null && ! \is_int($key)) {
                        return ErrorFactory::createError("Variable \${$varName} must be a list, non-integer key '{$keyStr}' given");
                    }

                    $valueType = $typeNode->genericTypes[0] ?? null;
                    if ($valueType !== null) {
                        $context = "Variable \${$varName}" . ($key !== null ? "[{$key}]" : '[]');

                        return $registry->validate($value, $valueType, $context) ?? true;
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

                        return $registry->validate($value, $valueType, $context) ?? true;
                    }

                    return true;
                }

                return false;
            }

            if ($typeNode instanceof ArrayTypeNode) {
                $context = "Variable \${$varName}" . ($key !== null ? "[{$keyStr}]" : '[]');

                return $registry->validate($value, $typeNode->type, $context) ?? true;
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
     * Recursively wraps callable items nested inside array shapes.
     *
     * @param array<int|string, mixed> $value
     *
     * @return array<int|string, mixed>
     */
    private static function wrapShapeCallables(ArrayShapeNode $shapeNode, array $value, string $context, TypeValidatorRegistry $registry): array
    {
        foreach ($shapeNode->items as $item) {
            $key = null;
            if ($item->keyName instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode) {
                $key = $item->keyName->value;
            } elseif ($item->keyName instanceof IdentifierTypeNode) {
                $key = $item->keyName->name;
            } elseif ($item->keyName instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode) {
                $key = (int) $item->keyName->value;
            } elseif ($item->keyName !== null) {
                $key = (string) $item->keyName;
            }

            if ($key !== null && \array_key_exists($key, $value)) {
                if ($item->valueType instanceof CallableTypeNode) {
                    $cbPrefix = $context . "['" . $key . "']: Callback";
                    $value[$key] = CallableWrapper::wrapTypeNode($item->valueType, $value[$key], $cbPrefix, $registry);
                } elseif ($item->valueType instanceof ArrayShapeNode && \is_array($value[$key])) {
                    $value[$key] = self::wrapShapeCallables($item->valueType, $value[$key], $context . "['" . $key . "']", $registry);
                }
            }
        }

        return $value;
    }

    /**
     * Wraps callable elements in generic lists or typed arrays (e.g. list<callable(int): string>).
     *
     * @param array<int|string, mixed> $value
     *
     * @return array<int|string, mixed>
     */
    private static function wrapCollectionCallables(TypeNode $typeNode, array $value, string $context, TypeValidatorRegistry $registry): array
    {
        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        $innerCallable = null;
        if ($typeNode instanceof GenericTypeNode && isset(self::ARRAY_TYPES[strtolower((string) $typeNode->type)])) {
            $innerCallable = $typeNode->genericTypes[1] ?? $typeNode->genericTypes[0] ?? null;
        } elseif ($typeNode instanceof ArrayTypeNode) {
            $innerCallable = $typeNode->type;
        }

        if ($innerCallable instanceof CallableTypeNode) {
            foreach ($value as $k => $item) {
                if (CallableWrapper::isCallable($item)) {
                    $cbPrefix = $context . "[$k]: Callback";
                    $value[$k] = CallableWrapper::wrapTypeNode($innerCallable, $item, $cbPrefix, $registry);
                }
            }
        }

        return $value;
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
    public static function checkProperty(mixed $value, mixed $objectOrClass, string $propName, string $file, TypeValidatorRegistry $registry): mixed
    {
        if (! \is_object($objectOrClass) && ! \is_string($objectOrClass)) {
            return $value;
        }

        $className = \is_string($objectOrClass) ? $objectOrClass : $objectOrClass::class;

        if (isset(self::$nullPropertyCache[$className][$propName])) {
            return $value;
        }

        if (! Config::isInlinePropertiesEnabled()) {
            return $value;
        }

        // 1. Enforce magic property access permissions only for non-physical dynamic properties
        $rawTypeNode = null;
        if (! property_exists($className, $propName) && Config::isMagicPropertiesEnabled()) {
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

        $preExistingBindings = null;
        if (($fallbackMeta[0] === -1 || $fallbackMeta[1] !== []) && \is_object($value) && $typeNode instanceof GenericTypeNode) {
            $preExistingBindings = TemplateManager::getConcreteInstanceBindings($value);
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

            if ($preExistingBindings !== null && \is_object($value) && $typeNode instanceof GenericTypeNode) {
                TemplateManager::markFallbackReturnBindings($value, $typeNode, $fallbackMeta[1], $fallbackMeta[0], $preExistingBindings);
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
    private static function classHasSelfOut(string $className): bool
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
    private static function resolveCallerContext(TypeNode $typeNode, ?string $caller = null, mixed $thisOrClass = null): TypeNode
    {
        return self::resolveCallerContextWithFallback($typeNode, $caller, $thisOrClass)[0];
    }

    /**
     * @return array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     */
    private static function resolveCallerContextWithFallback(TypeNode $typeNode, ?string $caller = null, mixed $thisOrClass = null): array
    {
        if ($caller !== null) {
            if ($caller === '') {
                return [$typeNode, [0, []]];
            }

            if (str_contains($caller, '::')) {
                [$className, $methodName] = explode('::', $caller, 2);
                $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;

                return self::resolveClassContextWithFallback(
                    $typeNode,
                    $className,
                    $methodName,
                    $thisObj
                );
            }

            return self::resolveFunctionContextWithFallback($typeNode, $caller);
        }

        return [$typeNode, [0, []]];
    }

    /**
     * Resolves templates and aliases within standalone functions.
     *
     * @return array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     */
    private static function resolveFunctionContextWithFallback(TypeNode $typeNode, string $functionName): array
    {
        if (! \function_exists($functionName)) {
            return [$typeNode, [0, []]];
        }

        $fallbackMeta = [0, []];

        try {
            $refFunc = new \ReflectionFunction($functionName);

            $contract = DocblockParser::parse($functionName);
            $declaredTemplates = $contract['templates'] ?? [];
            $aliases = $contract['aliases'] ?? [];

            if ($aliases !== []) {
                $typeNode = DocblockParser::substituteAliases($typeNode, $aliases, [], $refFunc);
            }

            $typeNode = SpecialTypeResolver::resolve($typeNode, $refFunc);
            $boundTemplates = TemplateManager::getBoundTemplates($functionName, null, $declaredTemplates);

            if (\count($boundTemplates) > 0 || \count($declaredTemplates) > 0) {
                $fallbackMeta = TemplateManager::collectUnboundGenericArgIndices($typeNode, $boundTemplates, $declaredTemplates);
                $typeNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $declaredTemplates);
                $typeNode = SpecialTypeResolver::resolve($typeNode, $refFunc);
            }
        } catch (\ReflectionException $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently continue if reflection fails
        }

        return [$typeNode, $fallbackMeta];
    }

    /**
     * Resolves templates, aliases, and class context within class methods using zero-allocation nested caching.
     *
     * @return array{0: TypeNode, 1: array{0: int, 1: array<int, true>}}
     */
    private static function resolveClassContextWithFallback(
        TypeNode $typeNode,
        string $className,
        ?string $methodName,
        ?object $thisObj
    ): array {
        if (
            ! class_exists($className, false)
            && ! interface_exists($className, false)
            && ! trait_exists($className, false)
            && ! class_exists($className)
            && ! interface_exists($className)
            && ! trait_exists($className)
        ) {
            return [$typeNode, [0, []]];
        }

        $targetFunc = ($methodName !== '{closure}' && $methodName !== null && ! str_starts_with($methodName, '{closure'))
            ? $className . '::' . $methodName
            : $className . '::__construct';

        $contract = DocblockParser::parse($targetFunc);
        $hasMethodTemplates = ($contract['templates'] ?? []) !== [];

        $methodKey = $methodName ?? '';
        $typeString = null;
        $canCache = ($thisObj === null && ! $hasMethodTemplates);

        if ($canCache) {
            $typeString = (string) $typeNode;
            if (isset(self::$resolvedClassContextCache[$className][$methodKey][$typeString])) {
                return self::$resolvedClassContextCache[$className][$methodKey][$typeString];
            }
        }

        $fallbackMeta = [0, []];

        try {
            /** @var class-string<object> $className */
            $refClass = new \ReflectionClass($className);
            $classAliases = DocblockParser::parseClassAliases($className);
            $allTemplates = $contract['allTemplates'] ?? [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];
            $declaredTemplates = $allTemplates;

            if ($classAliases !== []) {
                $typeNode = DocblockParser::substituteAliases($typeNode, $classAliases, [], $refClass);
            }

            $typeNode = SpecialTypeResolver::resolve($typeNode, $refClass);

            if ($declaredTemplates === []) {
                $result = [$typeNode, [0, []]];
                if ($canCache && $typeString !== null) {
                    return self::$resolvedClassContextCache[$className][$methodKey][$typeString] = $result;
                }

                return $result;
            }

            $boundTemplates = TemplateManager::getBoundTemplates($targetFunc, $thisObj, $declaredTemplates);
            $thisFallbackKeys = $thisObj !== null ? TemplateManager::getFallbackBoundTemplates($thisObj) : [];
            $concreteBindings = $thisFallbackKeys !== []
                ? array_diff_key($boundTemplates, $thisFallbackKeys)
                : $boundTemplates;
            $fallbackMeta = TemplateManager::collectUnboundGenericArgIndices($typeNode, $concreteBindings, $declaredTemplates);
            $typeNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $declaredTemplates);
            $typeNode = SpecialTypeResolver::resolve($typeNode, $refClass);
        } catch (\ReflectionException $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently continue if reflection fails
        }

        $result = [$typeNode, $fallbackMeta];
        if ($canCache && $typeString !== null) {
            return self::$resolvedClassContextCache[$className][$methodKey][$typeString] = $result;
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

        if ($propName !== '') {
            self::$instancePropertyTypeCache ??= new \WeakMap();
            $entry = self::$instancePropertyTypeCache[$object] ?? null;
            if ($entry !== null && $entry['bindings'] === $boundTemplates && $entry['fallbackKeys'] === $fallbackKeys && isset($entry['props'][$propName])) {
                return [$entry['props'][$propName], $entry['fallbacks'][$propName] ?? [0, []]];
            }
        }

        $allTemplates = DocblockParser::parseClassTemplates($className);

        if ($allTemplates === []) {
            $constructorTarget = $className . '::__construct';
            $contract = DocblockParser::parse($constructorTarget);
            $allTemplates = [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];
        }

        $fallbackMeta = [0, []];
        if ($boundTemplates !== [] || $allTemplates !== []) {
            $concreteBindings = $fallbackKeys !== []
                ? array_diff_key($boundTemplates, $fallbackKeys)
                : $boundTemplates;
            $fallbackMeta = TemplateManager::collectUnboundGenericArgIndices($typeNode, $concreteBindings, $allTemplates);
            $subNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $allTemplates);

            if ($subNode !== $typeNode && (class_exists($className, false) || interface_exists($className, false) || trait_exists($className, false) || class_exists($className))) {
                try {
                    /** @var class-string<object> $className */
                    $refClass = new \ReflectionClass($className);
                    $typeNode = SpecialTypeResolver::resolve($subNode, $refClass);
                } catch (\ReflectionException $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                    $typeNode = $subNode;
                }
            } else {
                $typeNode = $subNode;
            }
        }

        if ($propName !== '') {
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

        return [$typeNode, $fallbackMeta];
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
