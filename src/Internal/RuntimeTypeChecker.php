<?php

declare(strict_types=1);

namespace TypePHP\Internal;

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use Traversable;
use TypePHP\Internal\Ast\ScopeCleaner;
use TypePHP\Internal\Checker\GeneratorChecker;
use TypePHP\Internal\Checker\InlineChecker;
use TypePHP\Internal\Checker\MemberAssignChecker;
use TypePHP\Internal\Checker\ParamChecker;
use TypePHP\Internal\Checker\ParamOutChecker;
use TypePHP\Internal\Checker\ReturnChecker;
use TypePHP\Internal\Checker\SelfOutChecker;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockNormalizer;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Generics\PendingGenericScope;
use TypePHP\Internal\Generics\PendingTemplateBindScope;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Resolver\CallerBoundaryResolver;
use TypePHP\Internal\Resolver\HierarchyResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\IgnoreManager;
use TypePHP\Internal\Util\StubManager;
use TypePHP\Internal\Validator\TypeValidatorRegistry;
use TypePHP\Internal\Wrapper\CallableWrapper;
use TypePHP\Internal\Wrapper\IterableWrapper;
use TypePHP\Internal\Wrapper\IteratorProxy;

/**
 * Core runtime type checking engine facade for parameter validation, return type enforcement,
 * property mutation checks, and generic scope tracking.
 *
 * Performance & Mechanical Sympathy Architecture:
 * This class is the primary hot path executed on every instrumented function entry, return,
 * generator yield/send, and property/collection write. Readability and strict DRY abstractions
 * are intentionally traded for Zend Engine / OPcache mechanical sympathy and maximum throughput:
 *
 * - Inline hot paths: Common primitive, class, nullable, identity-return, and 1-level property
 *   dimension checks are intentionally inlined inside entry points (`setupScope()`, `checkReturn()`,
 *   `checkPropertyDimAssign()`, `checkPropertyMemberAssign()`) to avoid per-check PHP call-frame
 *   overhead (`DO_FCALL`) and temporary wrapper array allocations.
 * - Local `private const` opcodes & bitmasks (`PARAM_CHECK_*`, `PROP_OP_*`, `PROP_BIT_*`):
 *   Opcodes are intentionally mirrored as local class constants rather than referenced across
 *   classes. PHP resolves local `private const` values to literal `IS_LONG` constants at compile
 *   time, enabling O(1) `ZEND_MATCH` jump tables and compile-time bitmask folding instead of
 *   O(n) runtime `FETCH_CLASS_CONSTANT` + `IS_IDENTICAL` chains.
 * - Pre-compiled monomorphic execution plans: Cold reflection, PHPDoc parsing, and template
 *   resolution run once and compile into flat lookup caches (`$simpleScopePlanCache`,
 *   `$simpleReturnPlanCache`, `$simpleCtorTemplatePlanCache`, `$simpleClassStringTemplatePlanCache`,
 *   `$simpleGenericIterablePlanCache`, `$genericReturnPlanCache`, `$identitySelfReturnCache`,
 *   `$nullableReturnCache`, and trait-dispatched variants).
 * - Static boolean fast-exit flags (`$isEnabled`, `$paramsEnabled`, `$returnsEnabled`, etc.):
 *   Synced by `Config` to allow single-opcode bailout without method calls or superglobal lookups.
 *
 * Contributor note: Do not extract these hot-path `match` blocks into shared helper methods or
 * replace local `private const` opcodes with cross-class constants without profiling against
 * CPU-bound, generic-heavy workloads.
 *
 * @internal
 */
final class RuntimeTypeChecker
{
    private const PARAM_CHECK_FALLBACK = 0;

    private const PARAM_CHECK_INT = 1;

    private const PARAM_CHECK_STRING = 2;

    private const PARAM_CHECK_POSITIVE_INT = 3;

    private const PARAM_CHECK_NON_EMPTY_STRING = 4;

    private const PARAM_CHECK_BOOL = 5;

    private const PARAM_CHECK_FLOAT = 6;

    private const PARAM_CHECK_ARRAY_KEY = 7;

    private const PARAM_CHECK_ARRAY = 8;

    private const PARAM_CHECK_LIST = 9;

    private const PARAM_CHECK_NON_NEGATIVE_INT = 10;

    private const PARAM_CHECK_NEGATIVE_INT = 11;

    private const PARAM_CHECK_NON_POSITIVE_INT = 12;

    private const PARAM_CHECK_NON_ZERO_INT = 13;

    private const PARAM_CHECK_MIXED = 14;

    private const PARAM_CHECK_NULL = 15;

    private const PARAM_CHECK_TRUE = 16;

    private const PARAM_CHECK_FALSE = 17;

    private const PARAM_CHECK_SCALAR = 18;

    private const PARAM_CHECK_OBJECT = 19;

    private const PARAM_CHECK_CLASS = 20;

    private const PARAM_CHECK_NULL_OR_INT = 21;

    private const PARAM_CHECK_NULL_OR_STRING = 22;

    private const PARAM_CHECK_NULL_OR_BOOL = 23;

    private const PARAM_CHECK_REQUIRE_NULL = 24;

    private const PARAM_CHECK_BIND_TEMPLATE = 25;

    private const PARAM_CHECK_INT_OR_FLOAT = 26;

    private const PROP_OP_NONE = 0;

    private const PROP_OP_INT = 1;

    private const PROP_OP_STRING = 2;

    private const PROP_OP_BOOL = 3;

    private const PROP_OP_FLOAT = 4;

    private const PROP_OP_POSITIVE_INT = 5;

    private const PROP_OP_NON_EMPTY_STRING = 6;

    private const PROP_OP_ARRAY_KEY = 7;

    private const PROP_OP_ARRAY = 8;

    private const PROP_OP_OBJECT = 9;

    private const PROP_OP_CLASS = 10;

    private const PROP_OP_MASK = 11;

    private const PROP_OP_LIST = 13;

    private const YIELD_OP_NONE = 0;

    private const YIELD_OP_INT = 1;

    private const YIELD_OP_STRING = 2;

    private const YIELD_OP_BOOL = 3;

    private const YIELD_OP_FLOAT = 4;

    private const YIELD_OP_POSITIVE_INT = 5;

    private const YIELD_OP_NON_EMPTY_STRING = 6;

    private const YIELD_OP_ARRAY_KEY = 7;

    private const YIELD_OP_ARRAY = 8;

    private const YIELD_OP_OBJECT = 9;

    private const YIELD_OP_CLASS = 10;

    private const YIELD_OP_MASK = 11;

    private const YIELD_OP_GENERIC_1 = 13;

    private const YIELD_OP_GENERIC_2 = 14;

    private const YIELD_OP_NON_NEGATIVE_INT = 15;

    private const PROP_BIT_INT = 1;

    private const PROP_BIT_STRING = 2;

    private const PROP_BIT_BOOL = 4;

    private const PROP_BIT_FLOAT = 8;

    private const PROP_BIT_OBJECT = 16;

    private const PROP_BIT_NULL = 32;

    private const PROP_BIT_ARRAY = 64;

    public static bool $isEnabled = true;

    public static bool $paramsEnabled = true;

    public static bool $returnsEnabled = true;

    public static bool $paramsOutEnabled = true;

    public static bool $selfOutEnabled = true;

    public static bool $inlinePropertiesEnabled = true;

    public static bool $vendorBoundaryOnly = true;

    public static bool $arrayValidationHybrid = false;

    public static bool $fastPropertyDimHybrid = false;

    public static bool $eliminateStaticallyProvenChecks = true;

    public static bool $strictReturnGenericInvariance = true;

    public static bool $onViolationThrow = true;

    /**
     * @var array<string, true>
     */
    private static array $identitySelfReturnCheckedCache = [];

    private static ?TypeValidatorRegistry $registry = null;

    /**
     * @var array<string, array{class: ?string, requireObject: bool, function: string, items: list<array{0: string, 1: int, 2: TypeNode, 3: bool, 4: ?string, 5: bool, 6: bool}>}>
     */
    private static array $simpleScopePlanCache = [];

    /**
     * @var array<string, array{class: string, items: list<array{0: string, 1: string, 2: int}>}|false>
     */
    private static array $simpleCtorTemplatePlanCache = [];

    /**
     * @var array<string, array{class: ?string, type: TypeNode|false, op: int, extra: ?string}>
     */
    private static array $simpleReturnPlanCache = [];

    /**
     * @var array<string, bool>
     */
    public static array $hasMethodTemplatesCache = [];

    /**
     * Cached reflection parameter specs for internal stubbed functions and methods:
     * [$callableKey] => list<array{name: string, variadic: bool, hasDefault: bool, default: mixed}>
     *
     * @var array<string, list<array{name: string, variadic: bool, hasDefault: bool, default: mixed}>>
     */
    private static array $internalStubParamSpecsCache = [];

    /**
     * 2D Cache storing the last validated non-object value snapshot per static property:
     * [$className][$propName] => mixed
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $checkedStaticProperties = [];

    /**
     * 2D Cache for ReflectionProperty descriptors of static properties: [$className][$propName] => ReflectionProperty.
     *
     * @var array<string, array<string, \ReflectionProperty>>
     */
    private static array $staticRefPropertyCache = [];

    /**
     * Compiled fast-path for non-constructor methods with bare class-template params (e.g. get(K), put(K,V), add(E)).
     *
     * @var array<string, array{class: string, items: list<array{0: string, 1: int, 2: ?string, 3: bool, 4: ?string}>}|false>
     */
    private static array $classTemplateScopePlanCache = [];

    /**
     * @var array<string, array<string, array{items: list<array{0: string, 1: int, 2: ?string, 3: bool, 4: ?string}>}|false>>
     */
    private static array $traitClassTemplateScopePlanCache = [];

    /**
     * @var array<string, true>
     */
    private static array $staticReturnCache = [];

    /**
     * @var array<string, array<string, true>>
     */
    private static array $traitStaticReturnCache = [];

    /**
     * Updated shape for generic return plan caches (bare E, E|null, and ($flag is true ? E : E|null)).
     *
     * @var array<string, array{class: string, templateName: string, nullable: bool, condParam: ?string}>
     */
    private static array $genericReturnPlanCache = [];

    /**
     * @var array<string, array<string, array{templateName: string, nullable: bool, condParam: ?string}>>
     */
    private static array $traitGenericReturnPlanCache = [];

    /**
     * Compiled fast-path for returning a bound generic object (e.g. ImmutableMap<K,V>, ImmutableList<E>).
     *
     * @var array<string, array{class: string, targetClass: string, mappings: list<array{0: string, 1: string, 2: bool}>}>
     */
    private static array $genericObjectReturnPlanCache = [];

    /**
     * @var array<string, array<string, array{targetClass: string, mappings: list<array{0: string, 1: string, 2: bool}>}>>
     */
    private static array $traitGenericObjectReturnPlanCache = [];

    /**
     * @var array<string, true>
     */
    private static array $genericReturnCheckedCache = [];

    /**
     * @var array<string, array<string, array{class: ?string, requireObject: bool, function: string, items: list<array{0: string, 1: int, 2: TypeNode, 3: bool, 4: ?string, 5: bool, 6: bool}>}>>
     */
    private static array $traitScopePlanCache = [];

    /**
     * @var array<string, array<string, array{function: string, type: TypeNode|false, op: int, extra: ?string}>>
     */
    private static array $traitReturnPlanCache = [];

    /**
     * @var array<string, true>
     */
    private static array $nullableReturnCache = [];

    /**
     * @var array<string, array<string, true>>
     */
    private static array $traitNullableReturnCache = [];

    /**
     * Compiled fast-path for methods with a single class-string<T> method template (bound null or object)
     * and optional simple scalar/bool parameters (e.g. HasAttributes::getAttribute/getAttributes).
     *
     * @var array<string, array<string, array{effective: string, paramName: string, templateName: string, otherParams: list<array{0: string, 1: int, 2: TypeNode, 3: bool}>}|false>>
     */
    private static array $simpleClassStringTemplatePlanCache = [];

    /**
     * @var array<string, list<string>>
     */
    private static array $identitySelfReturnCache = [];

    /**
     * @var array<string, array<string, list<string>>>
     */
    private static array $traitIdentitySelfReturnCache = [];

    /**
     * Compiled fast-path for standalone generic collection functions & methods
     * (e.g. Arr\to_array, ImmutableHashMap::of, collectionOf).
     *
     * @var array<string, array<string, array{
     *     effective: string,
     *     primaryParam: string,
     *     keyTName: ?string,
     *     valTName: ?string,
     *     needsKey: bool,
     *     needsVal: bool,
     *     keyBoundIsArrayKey: bool,
     *     otherParams: list<array{0: string, 1: int, 2: ?string}>
     * }|false>>
     */
    private static array $simpleGenericIterablePlanCache = [];

    /**
     * Compiled fast-path for 1-param generic iterable constructors (e.g. ImmutableArrayList::__construct, HashElementStore::__construct).
     *
     * @var array<string, array{
     *     class: string,
     *     paramName: string,
     *     keyTName: ?string,
     *     valTName: ?string,
     *     keyBoundIsArrayKey: bool
     * }|false>
     */
    private static array $simpleCtorIterablePlanCache = [];

    /**
     * Compiled fast-path for standalone functions / methods returning a generic object parameterized by method templates
     * (e.g. listOf<E>(): ImmutableList<E>, mapOf<K,V>(): ImmutableMap<K,V>, HashKeyValueStore::fromAssoc<NK,NV>(): self<NK,NV>).
     *
     * @var array<string, array<string, array{
     *     effective: string,
     *     targetClass: string,
     *     mappings: list<array{0: string, 1: string, 2: bool}>
     * }|false>>
     */
    private static array $methodGenericObjectReturnPlanCache = [];

    /**
     * Compiled fast-path for instance methods returning list<E> or array<int|string, E> (e.g. toArray(), keys(), values()).
     *
     * @var array<string, array<string, array{
     *     templateName: string,
     *     isList: bool
     * }|false>>
     */
    private static array $genericCollectionReturnPlanCache = [];

    /**
     * COW-shared bindings pool for 1- and 2-template constructors to avoid per-instance array allocations.
     *
     * @var array<string, array<int, array<string, TypeNode>>>
     */
    private static array $ctorBindingsPool = [];

    /**
     * Pre-validated 4-slot scalar binding pool for inlined 2-parameter final class constructors:
     * [$function] => array{0: ?array<string, IdentifierTypeNode>, 1: ?array<string, IdentifierTypeNode>, 2: ?array<string, IdentifierTypeNode>, 3: ?array<string, IdentifierTypeNode>}.
     *
     * @var array<string, array{0: ?array<string, IdentifierTypeNode>, 1: ?array<string, IdentifierTypeNode>, 2: ?array<string, IdentifierTypeNode>, 3: ?array<string, IdentifierTypeNode>}>
     */
    public static array $ctor2FastPool = [];

    /**
     * COW-shared single-template bindings pool for iterable constructors: [$templateName][$typeKey] => array<string, TypeNode>.
     *
     * @var array<string, array<string, array<string, TypeNode>>>
     */
    private static array $singleTemplatePool = [];

    /**
     * @var array<string, array{0: string, 1: string}>
     */
    private static array $ctor2ParamNamesCache = [];

    private static ?IdentifierTypeNode $arrayKeyNode = null;

    private static ?UnionTypeNode $intOrStringUnionNode = null;

    /**
     * Resets runtime caches.
     */
    public static function reset(): void
    {
        self::$traitScopePlanCache = [];
        self::$traitReturnPlanCache = [];
        self::$nullableReturnCache = [];
        self::$traitNullableReturnCache = [];
        self::$simpleClassStringTemplatePlanCache = [];
        self::$identitySelfReturnCache = [];
        self::$identitySelfReturnCheckedCache = [];
        self::$traitIdentitySelfReturnCache = [];
        self::$simpleGenericIterablePlanCache = [];
        self::$simpleCtorIterablePlanCache = [];
        self::$methodGenericObjectReturnPlanCache = [];
        self::$genericCollectionReturnPlanCache = [];
        self::$simpleScopePlanCache = [];
        self::$classTemplateScopePlanCache = [];
        self::$traitClassTemplateScopePlanCache = [];
        self::$simpleCtorTemplatePlanCache = [];
        self::$ctorBindingsPool = [];
        self::$ctor2FastPool = [];
        self::$singleTemplatePool = [];
        self::$ctor2ParamNamesCache = [];
        self::$simpleReturnPlanCache = [];
        self::$staticReturnCache = [];
        self::$traitStaticReturnCache = [];
        self::$genericReturnPlanCache = [];
        self::$traitGenericReturnPlanCache = [];
        self::$genericObjectReturnPlanCache = [];
        self::$traitGenericObjectReturnPlanCache = [];
        self::$genericReturnCheckedCache = [];
        self::$hasMethodTemplatesCache = [];
        self::$checkedStaticProperties = [];
        self::$staticRefPropertyCache = [];
        self::$internalStubParamSpecsCache = [];
        IgnoreManager::reset();
        CallerBoundaryResolver::reset();
        ParamOutChecker::reset();
        SelfOutChecker::reset();
        GeneratorChecker::reset();
        ViolationCollector::reset();
        CallableWrapper::reset();
        IterableWrapper::reset();
    }

    /**
     * Returns whether TypePHP is globally enabled in configuration.
     */
    public static function isEnabled(): bool
    {
        return Config::isEnabled();
    }

    /**
     * Validates non-public (protected/private) class constants via reflection without triggering visibility errors.
     *
     * @param class-string $className
     */
    public static function checkClassConstant(
        string $className,
        string $constName,
        string $typeString,
        string $file = '',
        ?int $line = null
    ): mixed {
        if (! self::$isEnabled || ! class_exists($className, false)) {
            return null;
        }

        try {
            $refConst = new \ReflectionClassConstant($className, $constName);
            $value = $refConst->getValue();
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return null;
        }

        return self::checkConstant($className . '::' . $constName, $value, $typeString, $file, $line);
    }

    /**
     * Validates class-level and global constants against declared @var contracts upon declaration/load.
     */
    public static function checkConstant(
        string $constantName,
        mixed $value,
        string $typeString,
        string $file = '',
        ?int $line = null
    ): mixed {
        if (! self::$isEnabled) {
            return $value;
        }

        try {
            $typeNode = self::resolveConstantTypeNode($typeString, $constantName, $file);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return $value;
        }

        $context = "Constant {$constantName}";

        $err = self::getRegistry()->validate($value, $typeNode, $context);
        if ($err !== null) {
            if (IgnoreManager::isCallerIgnored()) {
                return $value;
            }

            $target = str_contains($constantName, '::')
                ? explode('::', $constantName, 2)[1]
                : $constantName;
            $declaredIn = ($file !== '' && $line !== null) ? "{$file}:{$line}" : null;

            return ViolationCollector::handle($err, 'constant', $value, $file, $line, $constantName, $target, $declaredIn);
        }

        return $value;
    }

    /**
     * Validates an argument passed into a constant closure against its parameter contract.
     */
    public static function checkConstantClosureParam(
        string $caller,
        string $paramName,
        mixed $value,
        string $typeString,
        string $file = '',
        ?int $line = null
    ): mixed {
        if (! self::$isEnabled || ! self::$paramsEnabled) {
            return $value;
        }

        try {
            $typeNode = self::resolveConstantTypeNode($typeString, $caller, $file);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return $value;
        }

        $context = "{$caller}(): Argument \${$paramName}";

        $err = self::getRegistry()->validate($value, $typeNode, $context);
        if ($err !== null) {
            if (IgnoreManager::isCallerIgnored()) {
                return $value;
            }

            $declaredIn = ($file !== '' && $line !== null) ? "{$file}:{$line}" : null;

            return ViolationCollector::handle($err, 'parameter', $value, null, null, $caller, '$' . $paramName, $declaredIn);
        }

        return $value;
    }

    /**
     * Validates a return value from a constant closure against its return type contract.
     */
    public static function checkConstantClosureReturn(
        string $caller,
        mixed $value,
        string $typeString,
        string $file = '',
        ?int $line = null
    ): mixed {
        if (! self::$isEnabled || ! self::$returnsEnabled) {
            return $value;
        }

        try {
            $typeNode = self::resolveConstantTypeNode($typeString, $caller, $file);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return $value;
        }

        $context = "{$caller}(): Return value";

        $err = self::getRegistry()->validate($value, $typeNode, $context);
        if ($err !== null) {
            if (IgnoreManager::isCallerIgnored()) {
                return $value;
            }

            $declaredIn = ($file !== '' && $line !== null) ? "{$file}:{$line}" : null;

            return ViolationCollector::handle($err, 'return', $value, $file, $line, $caller, 'return', $declaredIn);
        }

        return $value;
    }

    /**
     * Parses a constant's type string, expanding class-level aliases and resolving self/static/parent
     * when the target denotes a class constant, or falling back to file imports for global constants.
     */
    private static function resolveConstantTypeNode(string $typeString, string $targetName, string $file): TypeNode
    {
        $normalized = DocblockNormalizer::normalize($typeString);
        [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
        $tokens = new TokenIterator($lexer->tokenize($normalized));
        $typeNode = $typeParser->parse($tokens);

        if (str_contains($targetName, '::')) {
            $declaringClass = explode('::', $targetName, 2)[0];
            if (
                $declaringClass !== ''
                && ClassNameValidator::isValid($declaringClass)
                && (
                    class_exists($declaringClass, false)
                    || interface_exists($declaringClass, false)
                    || trait_exists($declaringClass, false)
                    || enum_exists($declaringClass, false)
                    || class_exists($declaringClass)
                    || interface_exists($declaringClass)
                    || trait_exists($declaringClass)
                    || enum_exists($declaringClass)
                )
            ) {
                $aliases = DocblockParser::parseClassAliases($declaringClass);
                if ($aliases !== []) {
                    $typeNode = DocblockParser::substituteAliases($typeNode, $aliases);
                }

                return SpecialTypeResolver::resolve($typeNode, $declaringClass);
            }
        }

        if ($file !== '') {
            $typeNode = SpecialTypeResolver::resolveForFile($typeNode, $file);
        }

        return $typeNode;
    }

    /**
     * Evaluates member/dimension mutation assignments on an object or static property
     * ($obj->prop[$key] = $val or Class::$prop[$key] = $val) atomically before writing.
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    public static function checkPropertyMemberAssign(
        mixed $objectOrClass,
        string $propName,
        array $chain,
        mixed $value,
        string $file,
        ?string $scopeClass = null
    ): mixed {
        if (! self::$isEnabled || ! self::$inlinePropertiesEnabled) {
            return $value;
        }

        if (
            self::$fastPropertyDimHybrid
            && \is_object($objectOrClass)
            && ($scopeClass === null || $scopeClass === $objectOrClass::class)
            && MemberAssignChecker::$fastObjectContractCache !== null
            && isset($chain[0]) && ! isset($chain[1]) && $chain[0][0] === 'dim'
        ) {
            $entry = MemberAssignChecker::$fastObjectContractCache[$objectOrClass] ?? null;
            if (isset($entry[$propName])) {
                $c = $entry[$propName]; // [0 => keyOp, 1 => keyExtra, 2 => valOp, 3 => valExtra]
                $key = $chain[0][1];
                $kExtra = $c[1];
                $keyOk = match ($c[0]) {
                    self::PROP_OP_ARRAY_KEY => \is_int($key) || \is_string($key) || $key === null,
                    self::PROP_OP_NONE => true,
                    self::PROP_OP_LIST => $key === null,
                    self::PROP_OP_INT => \is_int($key) || $key === null,
                    self::PROP_OP_STRING => \is_string($key) || $key === null,
                    self::PROP_OP_NON_EMPTY_STRING => ($key === null) || (\is_string($key) && $key !== ''),
                    self::PROP_OP_POSITIVE_INT => ($key === null) || (\is_int($key) && $key > 0),
                    self::PROP_OP_MASK => ($key === null) || (\is_int($kExtra) && (
                        (\is_string($key) && ($kExtra & self::PROP_BIT_STRING) !== 0)
                        || (\is_int($key) && ($kExtra & (self::PROP_BIT_INT | self::PROP_BIT_FLOAT)) !== 0)
                        || (\is_object($key) && ($kExtra & self::PROP_BIT_OBJECT) !== 0)
                        || (\is_bool($key) && ($kExtra & self::PROP_BIT_BOOL) !== 0)
                        || (\is_float($key) && ($kExtra & self::PROP_BIT_FLOAT) !== 0)
                        || (\is_array($key) && ($kExtra & self::PROP_BIT_ARRAY) !== 0)
                    )),
                    self::PROP_OP_OBJECT => $key === null || \is_object($key),
                    self::PROP_OP_CLASS => $key === null || (\is_object($key) && \is_string($kExtra) && ($key instanceof $kExtra)),
                    default => false,
                };

                if ($keyOk) {
                    $vExtra = $c[3];
                    $valOk = match ($c[2]) {
                        self::PROP_OP_STRING => \is_string($value),
                        self::PROP_OP_INT => \is_int($value),
                        self::PROP_OP_NONE => true,
                        self::PROP_OP_BOOL => \is_bool($value),
                        self::PROP_OP_FLOAT => \is_float($value) || \is_int($value),
                        self::PROP_OP_POSITIVE_INT => \is_int($value) && $value > 0,
                        self::PROP_OP_NON_EMPTY_STRING => \is_string($value) && $value !== '',
                        self::PROP_OP_ARRAY_KEY => \is_int($value) || \is_string($value),
                        self::PROP_OP_ARRAY => \is_array($value),
                        self::PROP_OP_OBJECT => \is_object($value),
                        self::PROP_OP_CLASS => \is_object($value) && \is_string($vExtra) && ($value instanceof $vExtra),
                        self::PROP_OP_MASK => \is_int($vExtra) && (
                            (\is_string($value) && ($vExtra & self::PROP_BIT_STRING) !== 0)
                            || (\is_int($value) && ($vExtra & (self::PROP_BIT_INT | self::PROP_BIT_FLOAT)) !== 0)
                            || (\is_object($value) && ($vExtra & self::PROP_BIT_OBJECT) !== 0)
                            || (\is_bool($value) && ($vExtra & self::PROP_BIT_BOOL) !== 0)
                            || (\is_float($value) && ($vExtra & self::PROP_BIT_FLOAT) !== 0)
                            || ($value === null && ($vExtra & self::PROP_BIT_NULL) !== 0)
                            || (\is_array($value) && ($vExtra & self::PROP_BIT_ARRAY) !== 0)
                        ),
                        default => false,
                    };

                    if ($valOk) {
                        return $value;
                    }
                }
            }
        }

        $runtimeClass = \is_object($objectOrClass) ? $objectOrClass::class : (\is_string($objectOrClass) ? $objectOrClass : '');
        $ownerClass = ($runtimeClass !== '' && $scopeClass !== null)
            ? MemberAssignChecker::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass)
            : $runtimeClass;
        $className = $ownerClass;
        if (\is_string($objectOrClass) && isset(self::$checkedStaticProperties[$ownerClass][$propName])) {
            unset(self::$checkedStaticProperties[$ownerClass][$propName]);
        }
        if ($className !== '' && isset(InlineChecker::$nullPropertyCache[$className][$propName])) {
            return $value;
        }

        $res = MemberAssignChecker::checkProperty(
            $objectOrClass,
            $propName,
            $chain,
            $value,
            $file,
            self::$registry,
            scopeClass: $scopeClass
        );

        if ($res instanceof ErrorMessage) {
            if (
                IgnoreManager::isCallerIgnored()
                || (self::$vendorBoundaryOnly && CallerBoundaryResolver::isVendorFile($file))
                || CallerBoundaryResolver::shouldBypass($className . '::$' . $propName)
            ) {
                return $value;
            }

            return ViolationCollector::handle($res, 'property', $value, $file, null, $className . '::$' . $propName, '$' . $propName);
        }

        return $res;
    }

    /**
     * Evaluates member mutation assignments ($arr[$key] = $val or $obj->prop = $val)
     * against the root variable's type contract atomically before writing.
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    public static function checkMemberAssign(
        mixed $root,
        array $chain,
        mixed $value,
        string $typeString,
        string $varName,
        string $file,
        ?string $caller = null,
        mixed $thisOrClass = null
    ): mixed {
        if (! self::$isEnabled) {
            return $value;
        }

        $res = MemberAssignChecker::check(
            $root,
            $chain,
            $value,
            $typeString,
            $varName,
            $file,
            self::getRegistry(),
            $caller,
            $thisOrClass
        );

        if ($res instanceof ErrorMessage) {
            if (
                IgnoreManager::isCallerIgnored()
                || (self::$vendorBoundaryOnly && CallerBoundaryResolver::isVendorFile($file))
                || CallerBoundaryResolver::shouldBypass($caller ?? '')
            ) {
                return $value;
            }

            return ViolationCollector::handle($res, 'variable', $value, $file, null, $caller, '$' . $varName);
        }

        return $res;
    }

    /**
     * Evaluates member unset mutations (unset($arr[$key]) or unset($obj->prop))
     * against the root variable's type contract atomically before unsetting.
     *
     * @param list<list<array{0: 'dim'|'prop', 1: mixed}>> $chains
     */
    public static function checkMemberUnset(
        mixed $root,
        array $chains,
        string $typeString,
        string $varName,
        string $file,
        int $line = -1,
        ?string $caller = null,
        mixed $thisOrClass = null
    ): ?ErrorMessage {
        if (! self::$isEnabled) {
            return null;
        }

        $res = MemberAssignChecker::checkUnset(
            $root,
            $chains,
            $typeString,
            $varName,
            $file,
            self::getRegistry(),
            $caller,
            $thisOrClass
        );

        if ($res instanceof ErrorMessage) {
            if (
                IgnoreManager::isCallerIgnored()
                || (self::$vendorBoundaryOnly && CallerBoundaryResolver::isVendorFile($file))
                || CallerBoundaryResolver::shouldBypass($caller ?? '')
            ) {
                return null;
            }

            /** @var ErrorMessage|null $handled */
            $handled = ViolationCollector::handle($res, 'variable', null, $file, $line > 0 ? $line : null, $caller, '$' . $varName);

            return $handled;
        }

        return null;
    }

    /**
     * Evaluates member unset mutations on an object or static property
     * (unset($obj->prop[$key]) or unset(Class::$prop[$key])) atomically before unsetting.
     *
     * @param list<list<array{0: 'dim'|'prop', 1: mixed}>> $chains
     */
    public static function checkPropertyMemberUnset(
        mixed $objectOrClass,
        string $propName,
        array $chains,
        string $file,
        int $line = -1,
        ?string $scopeClass = null
    ): ?ErrorMessage {
        if (! self::$isEnabled || ! self::$inlinePropertiesEnabled) {
            return null;
        }

        $runtimeClass = \is_object($objectOrClass) ? $objectOrClass::class : (\is_string($objectOrClass) ? $objectOrClass : '');
        $ownerClass = ($runtimeClass !== '' && $scopeClass !== null)
            ? MemberAssignChecker::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass)
            : $runtimeClass;
        $className = $ownerClass;
        if (\is_string($objectOrClass) && isset(self::$checkedStaticProperties[$ownerClass][$propName])) {
            unset(self::$checkedStaticProperties[$ownerClass][$propName]);
        }
        if ($className !== '' && isset(InlineChecker::$nullPropertyCache[$className][$propName])) {
            return null;
        }

        $res = MemberAssignChecker::checkPropertyUnset(
            $objectOrClass,
            $propName,
            $chains,
            $file,
            self::$registry,
            scopeClass: $scopeClass
        );

        if ($res instanceof ErrorMessage) {
            if (
                IgnoreManager::isCallerIgnored()
                || (self::$vendorBoundaryOnly && CallerBoundaryResolver::isVendorFile($file))
                || CallerBoundaryResolver::shouldBypass($className . '::$' . $propName)
            ) {
                return null;
            }

            /** @var ErrorMessage|null $handled */
            $handled = ViolationCollector::handle($res, 'property', null, $file, $line > 0 ? $line : null, $className . '::$' . $propName, '$' . $propName);

            return $handled;
        }

        return null;
    }

    /**
     * Fast-path for 1-level property dimension assignments ($obj->prop[$key] = $val or $obj->prop[] = $val),
     * avoiding per-write [['dim', $key]] array allocations.
     */
    public static function checkPropertyDimAssign(
        mixed $objectOrClass,
        string $propName,
        mixed $key,
        mixed $value,
        string $file,
        ?string $scopeClass = null
    ): mixed {
        if (
            self::$fastPropertyDimHybrid
            && \is_object($objectOrClass)
            && ($scopeClass === null || $scopeClass === $objectOrClass::class)
            && MemberAssignChecker::$fastObjectContractCache !== null
        ) {
            $entry = MemberAssignChecker::$fastObjectContractCache[$objectOrClass] ?? null;
            if (isset($entry[$propName])) {
                $c = $entry[$propName]; // [0 => keyOp, 1 => keyExtra, 2 => valOp, 3 => valExtra]
                $kExtra = $c[1];
                $keyOk = match ($c[0]) {
                    self::PROP_OP_ARRAY_KEY => \is_int($key) || \is_string($key) || $key === null,
                    self::PROP_OP_NONE => true,
                    self::PROP_OP_LIST => $key === null,
                    self::PROP_OP_INT => \is_int($key) || $key === null,
                    self::PROP_OP_STRING => \is_string($key) || $key === null,
                    self::PROP_OP_NON_EMPTY_STRING => ($key === null) || (\is_string($key) && $key !== ''),
                    self::PROP_OP_POSITIVE_INT => ($key === null) || (\is_int($key) && $key > 0),
                    self::PROP_OP_MASK => ($key === null) || (\is_int($kExtra) && (
                        (\is_string($key) && ($kExtra & self::PROP_BIT_STRING) !== 0)
                        || (\is_int($key) && ($kExtra & (self::PROP_BIT_INT | self::PROP_BIT_FLOAT)) !== 0)
                        || (\is_object($key) && ($kExtra & self::PROP_BIT_OBJECT) !== 0)
                        || (\is_bool($key) && ($kExtra & self::PROP_BIT_BOOL) !== 0)
                        || (\is_float($key) && ($kExtra & self::PROP_BIT_FLOAT) !== 0)
                        || (\is_array($key) && ($kExtra & self::PROP_BIT_ARRAY) !== 0)
                    )),
                    self::PROP_OP_OBJECT => $key === null || \is_object($key),
                    self::PROP_OP_CLASS => $key === null || (\is_object($key) && \is_string($kExtra) && ($key instanceof $kExtra)),
                    default => false,
                };

                if ($keyOk) {
                    $vExtra = $c[3];
                    $valOk = match ($c[2]) {
                        self::PROP_OP_STRING => \is_string($value),
                        self::PROP_OP_INT => \is_int($value),
                        self::PROP_OP_NONE => true,
                        self::PROP_OP_BOOL => \is_bool($value),
                        self::PROP_OP_FLOAT => \is_float($value) || \is_int($value),
                        self::PROP_OP_POSITIVE_INT => \is_int($value) && $value > 0,
                        self::PROP_OP_NON_EMPTY_STRING => \is_string($value) && $value !== '',
                        self::PROP_OP_ARRAY_KEY => \is_int($value) || \is_string($value),
                        self::PROP_OP_ARRAY => \is_array($value),
                        self::PROP_OP_OBJECT => \is_object($value),
                        self::PROP_OP_CLASS => \is_object($value) && \is_string($vExtra) && ($value instanceof $vExtra),
                        self::PROP_OP_MASK => \is_int($vExtra) && (
                            (\is_string($value) && ($vExtra & self::PROP_BIT_STRING) !== 0)
                            || (\is_int($value) && ($vExtra & (self::PROP_BIT_INT | self::PROP_BIT_FLOAT)) !== 0)
                            || (\is_object($value) && ($vExtra & self::PROP_BIT_OBJECT) !== 0)
                            || (\is_bool($value) && ($vExtra & self::PROP_BIT_BOOL) !== 0)
                            || (\is_float($value) && ($vExtra & self::PROP_BIT_FLOAT) !== 0)
                            || ($value === null && ($vExtra & self::PROP_BIT_NULL) !== 0)
                            || (\is_array($value) && ($vExtra & self::PROP_BIT_ARRAY) !== 0)
                        ),
                        default => false,
                    };

                    if ($valOk) {
                        return $value;
                    }
                }
            }
        }

        if (! self::$isEnabled || ! self::$inlinePropertiesEnabled) {
            return $value;
        }

        $runtimeClass = \is_object($objectOrClass) ? $objectOrClass::class : (\is_string($objectOrClass) ? $objectOrClass : '');
        $ownerClass = ($runtimeClass !== '' && $scopeClass !== null)
            ? MemberAssignChecker::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass)
            : $runtimeClass;
        $className = $ownerClass;
        if ($className !== '' && isset(InlineChecker::$nullPropertyCache[$className][$propName])) {
            return $value;
        }

        return self::checkPropertyMemberAssign($objectOrClass, $propName, [['dim', $key]], $value, $file, scopeClass: $scopeClass);
    }

    /**
     * Resolves a loop-hoisted inline property-dim check opcode once before a loop executes.
     *
     * @param ?array{0: string, 1: object|string|null, 2: ?string, 3: mixed, 4: ?string, 5: list<array{0: string, 1: string, 2: int}>, 6: array{0: string, 1: string}|string|null} $trustHint
     */
    public static function getFastPropDimOp(
        mixed $objectOrClass,
        string $propName,
        bool $isAppend = false,
        ?array $trustHint = null,
        ?string $scopeClass = null
    ): int|string|null {
        if (! self::$isEnabled || ! self::$inlinePropertiesEnabled) {
            return 0;
        }

        if (! \is_object($objectOrClass)) {
            return null;
        }

        $runtimeClass = $objectOrClass::class;
        $ownerClass = ($scopeClass !== null)
            ? MemberAssignChecker::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass)
            : $runtimeClass;
        $className = $ownerClass;
        if (isset(InlineChecker::$nullPropertyCache[$className][$propName])) {
            return MemberAssignChecker::getReflectionProperty($className, $propName) !== null ? 0 : null;
        }

        return MemberAssignChecker::resolveFastPropDimOp($objectOrClass, $className, $propName, $isAppend, $trustHint, scopeClass: $scopeClass);
    }

    /**
     * Pre-binds generic template state on a class before its constructor executes.
     *
     * @param \Closure(mixed ...$args): mixed $__typephpFactory
     */
    public static function withPendingGeneric(
        string $__typephpTypeString,
        \Closure $__typephpFactory,
        string $__typephpFile = '',
        mixed ...$__typephpArgs
    ): mixed {
        if (! self::$isEnabled || ! Config::isInlineGenericsEnabled()) {
            return $__typephpFactory(...$__typephpArgs);
        }

        TemplateManager::pushPendingInstantiation($__typephpTypeString, $__typephpFile);

        try {
            $result = $__typephpFactory(...$__typephpArgs);
            if (\is_object($result)) {
                TemplateManager::applyPendingInstantiationIfUnconsumed($result);
                if (
                    self::$paramsEnabled
                    && StubManager::hasInternalClassOrMethodStub($result::class, '__construct')
                ) {
                    $ctorTarget = $result::class . '::__construct';
                    $vars = self::mapInternalStubArgs($ctorTarget, $__typephpArgs);
                    $scope = self::setupScope($ctorTarget, $vars, $result);
                    if ($scope instanceof ErrorMessage) {
                        throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
                    }
                }
            }

            return $result;
        } finally {
            TemplateManager::popPendingInstantiation();
        }
    }

    /**
     * Pushes a pending generic instantiation and returns an RAII scope guard that pops it on exit or unwind.
     */
    public static function beginPendingGeneric(string $typeString, string $file = ''): ?PendingGenericScope
    {
        if (! self::$isEnabled || ! Config::isInlineGenericsEnabled()) {
            return null;
        }

        TemplateManager::pushPendingInstantiation($typeString, $file);

        return new PendingGenericScope();
    }

    /**
     * Applies any unconsumed pending generic binding to a freshly constructed object and releases the scope guard.
     */
    public static function finishPendingGeneric(?PendingGenericScope $scope, mixed $result): mixed
    {
        if ($scope === null) {
            return $result;
        }

        try {
            if (\is_object($result)) {
                TemplateManager::applyPendingInstantiationIfUnconsumed($result);
            }

            return $result;
        } finally {
            $scope->release();
        }
    }

    /**
     * Pushes a pending call-site `@template-bind` specification and returns an RAII guard.
     */
    public static function beginPendingTemplateBind(
        string $typeArgsString,
        string $file = '',
        string $namespace = '',
        ?string $caller = null,
        mixed $callerThis = null,
        ?string $target = null
    ): ?PendingTemplateBindScope {
        if (! self::$isEnabled) {
            return null;
        }

        TemplateManager::pushPendingTemplateBind(
            $typeArgsString,
            $file,
            $namespace,
            ($caller !== null && $caller !== '') ? $caller : null,
            \is_object($callerThis) ? $callerThis : null,
            $target
        );

        return new PendingTemplateBindScope();
    }

    /**
     * Releases a pending call-site `@template-bind` RAII guard.
     * If the callee never consumed the bind (e.g. a function preloaded before TypePHP booted),
     * enforces upper bounds and binds/validates the callee's `@return` type directly at the call site.
     */
    public static function finishPendingTemplateBind(?PendingTemplateBindScope $scope, mixed $result): mixed
    {
        if ($scope === null) {
            return $result;
        }

        $unconsumed = $scope->releaseAndTakeUnconsumed();
        if ($unconsumed !== null && $unconsumed['target'] !== null && self::$isEnabled) {
            return self::applyUninstrumentedTemplateBindReturn($unconsumed, $result);
        }

        return $result;
    }

    /**
     * Enforces `@template-bind` upper bounds and `@return` generic reification when the called
     * function or method was not AST-instrumented (such as preloaded Composer `autoload.files`).
     *
     * @param array{typeArgsString: string, file: string, namespace: string, caller: ?string, callerThis: ?object, target: ?string} $pending
     */
    private static function applyUninstrumentedTemplateBindReturn(array $pending, mixed $result): mixed
    {
        $target = $pending['target'];
        if ($target === null || $target === '') {
            return $result;
        }

        if (! str_contains($target, '::') && ! \function_exists($target)) {
            $slashPos = strrpos($target, '\\');
            if ($slashPos !== false) {
                $globalFallback = substr($target, $slashPos + 1);
                if (\function_exists($globalFallback)) {
                    $target = $globalFallback;
                }
            }
        }

        $contract = DocblockParser::parse($target);
        $methodTemplates = $contract['templates'];
        $classTemplates = $contract['classTemplates'];
        $isStaticOrFunction = ! str_contains($target, '::') || self::isStaticCallableTarget($target);
        $targetTemplates = $methodTemplates !== []
            ? $methodTemplates
            : ($isStaticOrFunction ? $classTemplates : []);

        if ($targetTemplates === []) {
            return $result;
        }

        $explicitArgs = TemplateManager::resolvePendingTemplateBindArgs($pending);
        if ($explicitArgs === []) {
            return $result;
        }

        $allTemplates = $contract['allTemplates'] ?? [...$classTemplates, ...$methodTemplates];
        $templateList = array_values($targetTemplates);
        /** @var array<string, TypeNode> $boundTemplates */
        $boundTemplates = [];
        /** @var list<array{0: TemplateTagValueNode, 1: TypeNode}> $toCheckBounds */
        $toCheckBounds = [];

        foreach ($templateList as $idx => $templateTag) {
            if (\array_key_exists($idx, $explicitArgs)) {
                $argNode = $explicitArgs[$idx];
                if ($argNode === null) {
                    continue;
                }
            } elseif ($templateTag->default !== null && ! TemplateManager::isUnspecializedDefault($templateTag)) {
                $argNode = $templateTag->default;
                if ($boundTemplates !== []) {
                    $argNode = Generics\TemplateSubstitutor::substitute($argNode, $boundTemplates);
                }
                $argNode = SpecialTypeResolver::resolve($argNode, $target, null);
            } else {
                continue;
            }

            $boundViolation = DocblockParser::findBoundViolation($argNode);
            if ($boundViolation !== null) {
                return self::handleUninstrumentedTemplateBindError($boundViolation->createError($target . '():'), $target, $result, 'parameter');
            }

            $boundTemplates[$templateTag->name] = $argNode;
            if ($templateTag->bound !== null) {
                $toCheckBounds[] = [$templateTag, $argNode];
            }
        }

        if ($boundTemplates === []) {
            return $result;
        }

        foreach ($toCheckBounds as [$templateTag, $argNode]) {
            $boundNode = $templateTag->bound;
            if ($boundNode === null) {
                continue;
            }

            if (
                TemplateManager::isFBounded($templateTag, $target)
                || DocblockParser::typeReferencesTemplate($boundNode, $allTemplates)
            ) {
                $unbound = array_diff_key($allTemplates, $boundTemplates);
                if ($unbound !== [] && DocblockParser::typeReferencesTemplate($boundNode, $unbound)) {
                    continue;
                }
                $boundNode = Generics\TemplateSubstitutor::substitute($boundNode, $boundTemplates);
            }

            $resolvedBound = SpecialTypeResolver::resolve($boundNode, $target, null);
            if (! TemplateManager::checkVariance($argNode, $resolvedBound, GenericTypeNode::VARIANCE_COVARIANT)) {
                $err = ErrorFactory::createError(
                    $target . "(): Generic type argument {$argNode} does not satisfy upper bound {$resolvedBound} of template {$templateTag->name}"
                );

                return self::handleUninstrumentedTemplateBindError($err, $target, $result, 'parameter');
            }
        }

        $returnTypeNode = $contract['return'];
        if ($returnTypeNode === null || ! self::$returnsEnabled) {
            return $result;
        }

        $registry = self::$registry ??= new TypeValidatorRegistry();
        $resolvedReturn = Generics\TemplateSubstitutor::substitute($returnTypeNode, $boundTemplates, $allTemplates);
        $resolvedReturn = SpecialTypeResolver::resolve($resolvedReturn, $target, null);

        if (! ($resolvedReturn instanceof IdentifierTypeNode) && Checker\ConditionalChecker::containsConditional($resolvedReturn)) {
            $resolvedReturn = Checker\ConditionalChecker::resolve($resolvedReturn, [], $boundTemplates, $registry, $target);
        }

        $err = $registry->validate($result, $resolvedReturn, 'Return value');
        if ($err !== null) {
            $formattedErr = ErrorFactory::createError($target . '(): ' . $err->getMessage());

            return self::handleUninstrumentedTemplateBindError($formattedErr, $target, $result, 'return');
        }

        if ($resolvedReturn instanceof CallableTypeNode && CallableWrapper::isCallable($result)) {
            return CallableWrapper::wrapTypeNode($resolvedReturn, $result, $target . '(): Return value', $registry);
        }

        if ($result instanceof Traversable && IterableWrapper::containsTraversableIterable($resolvedReturn)) {
            return IterableWrapper::wrapTypeNode($resolvedReturn, $result, $target . '(): Return iterator', $registry, $target);
        }

        return $result;
    }

    /**
     * @param 'parameter'|'return' $kind
     */
    private static function handleUninstrumentedTemplateBindError(
        ErrorMessage $error,
        string $target,
        mixed $passThroughValue,
        string $kind
    ): mixed {
        if (IgnoreManager::isCallerIgnored() || CallerBoundaryResolver::shouldBypass($target)) {
            return $passThroughValue;
        }

        $handled = ViolationCollector::handle($error, $kind, $passThroughValue, function: $target, target: $kind === 'return' ? 'return' : null);
        if ($handled instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($handled->getMessage()));
        }

        return $handled;
    }

    private static function isStaticCallableTarget(string $target): bool
    {
        if (! str_contains($target, '::')) {
            return true;
        }

        [$class, $method] = explode('::', $target, 2);

        try {
            if (class_exists($class, false) || interface_exists($class, false)) {
                /** @var class-string<object> $class */
                $ref = new \ReflectionClass($class);
                if ($ref->hasMethod($method)) {
                    return $ref->getMethod($method)->isStatic();
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return false;
    }

    /**
     * Executes a constructor on a built-in internal PHP class that has a registered stub,
     * validating `@param` contracts and inferring generic templates into `\WeakMap`.
     *
     * @param \Closure(mixed ...$args): object $__typephpFactory
     */
    public static function constructInternalStub(
        string $__typephpClass,
        \Closure $__typephpFactory,
        mixed ...$__typephpArgs
    ): object {
        $instance = $__typephpFactory(...$__typephpArgs);
        if (! self::$isEnabled || ! self::$paramsEnabled) {
            return $instance;
        }

        $target = $instance::class . '::__construct';
        if (! StubManager::hasInternalClassOrMethodStub($instance::class, '__construct')) {
            return $instance;
        }

        $vars = self::mapInternalStubArgs($target, $__typephpArgs);
        $scope = self::setupScope($target, $vars, $instance);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        return $instance;
    }

    /**
     * Executes a built-in internal PHP function (e.g. `array_map`) against its registered stub contract.
     *
     * @param \Closure(mixed ...$args): mixed $__typephpInvoker
     */
    public static function callInternalStubFunction(
        string $__typephpFunction,
        \Closure $__typephpInvoker,
        mixed ...$__typephpArgs
    ): mixed {
        if (! self::$isEnabled) {
            return $__typephpInvoker(...$__typephpArgs);
        }

        $vars = self::mapInternalStubArgs($__typephpFunction, $__typephpArgs);
        $scope = self::setupScope($__typephpFunction, $vars, null);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        $wrappedArgs = self::wrapInternalStubCallArgs($__typephpFunction, null, $__typephpArgs);
        $result = $__typephpInvoker(...$wrappedArgs);

        $checked = self::checkReturn($__typephpFunction, $result, null, $vars);
        if ($checked instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($checked->getMessage()));
        }

        return $checked;
    }

    /**
     * Executes an instance method on a built-in internal PHP class (e.g. `SplStack::push`, `SplStack::pop`)
     * against its registered stub contract and `\WeakMap` bindings.
     *
     * @param \Closure(object $obj, mixed ...$args): mixed $__typephpInvoker
     */
    public static function callInternalStubMethod(
        mixed $__typephpObject,
        string $__typephpMethod,
        \Closure $__typephpInvoker,
        mixed ...$__typephpArgs
    ): mixed {
        if (! \is_object($__typephpObject)) {
            /** @phpstan-ignore argument.type */
            return $__typephpInvoker($__typephpObject, ...$__typephpArgs);
        }

        if (! self::$isEnabled || ! StubManager::hasInternalClassOrMethodStub($__typephpObject::class, $__typephpMethod)) {
            return $__typephpInvoker($__typephpObject, ...$__typephpArgs);
        }

        $target = $__typephpObject::class . '::' . $__typephpMethod;
        $vars = self::mapInternalStubArgs($target, $__typephpArgs);

        $scope = self::setupScope($target, $vars, $__typephpObject);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        $wrappedArgs = self::wrapInternalStubCallArgs($target, $__typephpObject, $__typephpArgs);
        $result = $__typephpInvoker($__typephpObject, ...$wrappedArgs);

        self::checkSelfOut($target, $__typephpObject, $vars);

        $checked = self::checkReturn($target, $result, $__typephpObject, $vars);
        if ($checked instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($checked->getMessage()));
        }

        return $checked;
    }

    /**
     * Executes a static method on a built-in internal PHP class (e.g. `SplFixedArray::fromArray`)
     * against its registered stub contract.
     *
     * @param \Closure(mixed ...$args): mixed $__typephpInvoker
     */
    public static function callInternalStubStaticMethod(
        string $__typephpClass,
        string $__typephpMethod,
        \Closure $__typephpInvoker,
        mixed ...$__typephpArgs
    ): mixed {
        if (! self::$isEnabled || ! StubManager::hasInternalClassOrMethodStub($__typephpClass, $__typephpMethod)) {
            return $__typephpInvoker(...$__typephpArgs);
        }

        $target = $__typephpClass . '::' . $__typephpMethod;
        $vars = self::mapInternalStubArgs($target, $__typephpArgs);

        $scope = self::setupScope($target, $vars, $__typephpClass);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        $wrappedArgs = self::wrapInternalStubCallArgs($target, $__typephpClass, $__typephpArgs);
        $result = $__typephpInvoker(...$wrappedArgs);

        $checked = self::checkReturn($target, $result, $__typephpClass, $vars);
        if ($checked instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($checked->getMessage()));
        }

        return $checked;
    }

    /**
     * Maps positional and named arguments to parameter names for an internal stubbed callable.
     *
     * @param array<int|string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private static function mapInternalStubArgs(string $target, array $args): array
    {
        $specs = self::$internalStubParamSpecsCache[$target] ??= self::resolveInternalStubParamSpecs($target);
        if ($specs === []) {
            return [];
        }

        $vars = [];
        $variadicName = null;
        $variadicIdx = null;

        foreach ($specs as $idx => $spec) {
            if ($spec['variadic']) {
                $variadicName = $spec['name'];
                $variadicIdx = $idx;
                $vars[$variadicName] = [];

                break;
            }

            $pName = $spec['name'];
            if (\array_key_exists($pName, $args)) {
                $vars[$pName] = $args[$pName];
            } elseif (\array_key_exists($idx, $args)) {
                $vars[$pName] = $args[$idx];
            } elseif ($spec['hasDefault']) {
                $vars[$pName] = $spec['default'];
            }
        }

        if ($variadicName !== null && $variadicIdx !== null) {
            $varList = [];
            foreach ($args as $k => $v) {
                if (\is_int($k) && $k >= $variadicIdx) {
                    $varList[] = $v;
                } elseif ($k === $variadicName) {
                    $varList[] = $v;
                }
            }
            $vars[$variadicName] = $varList;
        }

        return $vars;
    }

    /**
     * @return list<array{name: string, variadic: bool, hasDefault: bool, default: mixed}>
     */
    private static function resolveInternalStubParamSpecs(string $target): array
    {
        $specs = [];

        try {
            $ref = str_contains($target, '::')
                ? new \ReflectionMethod(...explode('::', $target, 2))
                : new \ReflectionFunction($target);

            foreach ($ref->getParameters() as $p) {
                $hasDefault = $p->isDefaultValueAvailable();
                $specs[] = [
                    'name' => $p->getName(),
                    'variadic' => $p->isVariadic(),
                    'hasDefault' => $hasDefault,
                    'default' => $hasDefault ? $p->getDefaultValue() : null,
                ];
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return $specs;
    }

    /**
     * Wraps callable and Traversable arguments passed to an internal stubbed function or method.
     *
     * @param array<int|string, mixed> $args
     *
     * @return array<int|string, mixed>
     */
    private static function wrapInternalStubCallArgs(
        string $target,
        object|string|null $thisOrClass,
        array $args
    ): array {
        if ($args === []) {
            return $args;
        }

        $contract = DocblockParser::parse($target);
        if ($contract['types'] === []) {
            return $args;
        }

        $specs = self::$internalStubParamSpecsCache[$target] ??= self::resolveInternalStubParamSpecs($target);
        $claimedKeys = [];

        foreach ($specs as $idx => $spec) {
            $pName = $spec['name'];
            $pType = $contract['types'][$pName] ?? null;

            if ($spec['variadic']) {
                if ($pType === null) {
                    break;
                }

                $elemType = self::resolveInternalStubVariadicElementType(
                    $target,
                    $thisOrClass,
                    $contract['classTemplates'],
                    $contract['templates'],
                    $contract['allTemplates'] ?? null,
                    $pType
                );
                foreach ($args as $k => $val) {
                    if (isset($claimedKeys[$k]) || (\is_int($k) && $k < $idx) || $val === null) {
                        continue;
                    }

                    $args[$k] = self::wrapInternalStubVariadicValue(
                        $target,
                        $pName,
                        $k,
                        $idx,
                        $val,
                        $elemType,
                        $contract['aliases']
                    );
                }

                break;
            }

            if (\array_key_exists($pName, $args)) {
                $argKey = $pName;
            } elseif (\array_key_exists($idx, $args)) {
                $argKey = $idx;
            } else {
                continue;
            }

            $claimedKeys[$argKey] = true;
            if ($pType === null || $args[$argKey] === null) {
                continue;
            }

            if (CallableWrapper::isCallable($args[$argKey]) || \is_array($args[$argKey])) {
                $args[$argKey] = self::wrapCallable($target, $pName, $args[$argKey], $thisOrClass);
            } elseif ($args[$argKey] instanceof Traversable && IterableWrapper::containsTraversableIterable($pType)) {
                $args[$argKey] = self::wrapIterable($target, $pName, $args[$argKey], $thisOrClass);
            }
        }

        return $args;
    }

    /**
     * @param array<string, TemplateTagValueNode> $classTemplates
     * @param array<string, TemplateTagValueNode> $methodTemplates
     * @param ?array<string, TemplateTagValueNode> $allTemplates
     */
    private static function resolveInternalStubVariadicElementType(
        string $target,
        object|string|null $thisOrClass,
        array $classTemplates,
        array $methodTemplates,
        ?array $allTemplates,
        TypeNode $pType
    ): TypeNode {
        $elemType = $pType instanceof ArrayTypeNode ? $pType->type : $pType;
        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $effectiveFunction = $thisOrClass === null
            ? $target
            : ParamChecker::resolveEffectiveFunction($target, $thisOrClass, $thisObj);

        $resolvedTemplates = $allTemplates ?? [...$classTemplates, ...$methodTemplates];
        if ($resolvedTemplates !== []) {
            $bound = TemplateManager::getBoundTemplates($effectiveFunction, $thisObj, $resolvedTemplates);
            $elemType = Generics\TemplateSubstitutor::substitute($elemType, $bound, $resolvedTemplates);
        }

        return SpecialTypeResolver::resolve($elemType, $effectiveFunction, $thisObj);
    }

    /**
     * @param array<string, TypeNode|Docblock\GenericTypeAlias> $aliases
     */
    private static function wrapInternalStubVariadicValue(
        string $target,
        string $paramName,
        int|string $argKey,
        int $variadicIdx,
        mixed $val,
        TypeNode $elemType,
        array $aliases
    ): mixed {
        $registry = self::$registry ??= new TypeValidatorRegistry();
        $suffix = \is_int($argKey) ? '[' . ($argKey - $variadicIdx) . ']' : "['" . $argKey . "']";

        if (CallableWrapper::isCallable($val)) {
            return CallableWrapper::wrapTypeNode(
                $elemType,
                $val,
                "{$target}(): Callback \${$paramName}{$suffix}",
                $registry,
                $target,
                $paramName
            );
        }

        if ($val instanceof Traversable && IterableWrapper::containsTraversableIterable($elemType)) {
            return IterableWrapper::wrapTypeNode(
                $elemType,
                $val,
                "{$target}(): Iterator \${$paramName}{$suffix}",
                $registry,
                $target,
                $aliases
            );
        }

        return $val;
    }

    /**
     * Normalizes an unpacked iterable (`...$args`) into an array once so it can be inspected
     * before execution and unpacked into the native internal call without exhausting Generators.
     *
     * @return array<int|string, mixed>
     */
    public static function normalizeUnpackedArgs(mixed $iterable): array
    {
        if (\is_array($iterable)) {
            return $iterable;
        }

        if ($iterable instanceof Traversable) {
            return iterator_to_array($iterable);
        }

        throw new \TypeError('Only arrays and Traversables can be unpacked');
    }

    /**
     * Wraps callable and Traversable elements inside an unpacked trailing argument list for a by-reference internal stub call.
     *
     * @param array<int|string, mixed> $unpacked
     *
     * @return array<int|string, mixed>
     */
    public static function wrapInternalStubByRefUnpackedArgs(
        string $function,
        int $startIndex,
        array $unpacked,
        object|string|null $thisOrClass = null
    ): array {
        if (! self::$isEnabled || $unpacked === []) {
            return $unpacked;
        }

        $numericOffset = 0;
        foreach ($unpacked as $k => $val) {
            if (\is_int($k)) {
                $unpacked[$k] = self::wrapInternalStubSingleArg($function, $thisOrClass, $startIndex + $numericOffset, $val);
                $numericOffset++;
            } else {
                $unpacked[$k] = self::wrapInternalStubSingleArg($function, $thisOrClass, $k, $val);
            }
        }

        return $unpacked;
    }

    private static function wrapInternalStubSingleArg(
        string $target,
        object|string|null $thisOrClass,
        int|string $argKey,
        mixed $argValue
    ): mixed {
        if (! self::$isEnabled || $argValue === null) {
            return $argValue;
        }

        $specs = self::$internalStubParamSpecsCache[$target] ??= self::resolveInternalStubParamSpecs($target);
        if ($specs === []) {
            return $argValue;
        }

        $matchedSpec = null;
        $variadicSpec = null;
        $variadicIdx = 0;

        foreach ($specs as $idx => $spec) {
            if ($spec['variadic']) {
                $variadicSpec = $spec;
                $variadicIdx = $idx;

                break;
            }
            if (\is_string($argKey) ? ($spec['name'] === $argKey) : ($idx === $argKey)) {
                $matchedSpec = $spec;

                break;
            }
        }

        $contract = DocblockParser::parse($target);

        if ($matchedSpec !== null) {
            $pName = $matchedSpec['name'];
            $pType = $contract['types'][$pName] ?? null;
            if ($pType === null) {
                return $argValue;
            }

            if (CallableWrapper::isCallable($argValue) || \is_array($argValue)) {
                return self::wrapCallable($target, $pName, $argValue, $thisOrClass);
            }

            if ($argValue instanceof Traversable && IterableWrapper::containsTraversableIterable($pType)) {
                return self::wrapIterable($target, $pName, $argValue, $thisOrClass);
            }

            return $argValue;
        }

        if ($variadicSpec !== null && (\is_string($argKey) || $argKey >= $variadicIdx)) {
            $pName = $variadicSpec['name'];
            $pType = $contract['types'][$pName] ?? null;
            if ($pType === null) {
                return $argValue;
            }

            $elemType = self::resolveInternalStubVariadicElementType(
                $target,
                $thisOrClass,
                $contract['classTemplates'],
                $contract['templates'],
                $contract['allTemplates'] ?? null,
                $pType
            );

            return self::wrapInternalStubVariadicValue(
                $target,
                $pName,
                $argKey,
                $variadicIdx,
                $argValue,
                $elemType,
                $contract['aliases']
            );
        }

        return $argValue;
    }

    /**
     * Validates pre-conditions and sets up generic call-frame state for a by-reference
     * internal stubbed function (such as `usort` or `array_push`) before native execution.
     *
     * @param array<int|string, mixed> $args
     *
     * @return array{0: string, 1: array<string, mixed>, 2: ?ScopeCleaner}|null
     */
    public static function beginInternalStubByRefFunction(string $function, array $args): ?array
    {
        if (! self::$isEnabled) {
            return null;
        }

        $vars = self::mapInternalStubArgs($function, $args);
        $scope = self::setupScope($function, $vars, null);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        return [$function, $vars, $scope];
    }

    /**
     * Wraps a non-by-reference callback or Traversable argument for an active by-reference
     * internal stubbed function call while its generic call frame is active.
     */
    public static function wrapInternalStubByRefArg(string $function, int|string $argIndex, mixed $argValue): mixed
    {
        return self::wrapInternalStubSingleArg($function, null, $argIndex, $argValue);
    }

    /**
     * Validates by-reference `@param-out` post-conditions and `@return` contract after
     * a by-reference internal stubbed function finishes executing.
     *
     * @param array{0: string, 1: array<string, mixed>, 2: ?ScopeCleaner}|null $state
     * @param array<int, mixed> $mutatedByRefArgs
     */
    public static function finishInternalStubByRefFunction(?array $state, mixed $result, array $mutatedByRefArgs = []): mixed
    {
        if ($state === null || ! self::$isEnabled) {
            return $result;
        }

        [$function, $vars] = $state;
        $specs = self::$internalStubParamSpecsCache[$function] ??= self::resolveInternalStubParamSpecs($function);

        foreach ($mutatedByRefArgs as $idx => $mutatedValue) {
            if (! isset($specs[$idx])) {
                continue;
            }
            $pName = $specs[$idx]['name'];
            $vars[$pName] = $mutatedValue;
            $outErr = self::checkParamOut($function, $pName, $mutatedValue, null, $vars);
            if ($outErr instanceof ErrorMessage) {
                throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($outErr->getMessage()));
            }
        }

        $checked = self::checkReturn($function, $result, null, $vars);
        if ($checked instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($checked->getMessage()));
        }

        return $checked;
    }

    /**
     * Validates pre-conditions and sets up generic call-frame state for a by-reference
     * internal stubbed instance method (such as `SplFileObject::flock`) before native execution.
     *
     * @param array<int|string, mixed> $args
     *
     * @return array{0: string, 1: object|string, 2: array<string, mixed>, 3: ?ScopeCleaner}|null
     */
    public static function beginInternalStubByRefMethod(mixed $object, string $method, array $args): ?array
    {
        if (! \is_object($object) || ! self::$isEnabled || ! StubManager::hasInternalClassOrMethodStub($object::class, $method)) {
            return null;
        }

        $target = $object::class . '::' . $method;
        $vars = self::mapInternalStubArgs($target, $args);
        $scope = self::setupScope($target, $vars, $object);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        return [$target, $object, $vars, $scope];
    }

    /**
     * Validates pre-conditions and sets up generic call-frame state for a by-reference
     * internal stubbed static method before native execution.
     *
     * @param array<int|string, mixed> $args
     *
     * @return array{0: string, 1: object|string, 2: array<string, mixed>, 3: ?ScopeCleaner}|null
     */
    public static function beginInternalStubByRefStaticMethod(string $class, string $method, array $args): ?array
    {
        if (! self::$isEnabled || ! StubManager::hasInternalClassOrMethodStub($class, $method)) {
            return null;
        }

        $target = $class . '::' . $method;
        $vars = self::mapInternalStubArgs($target, $args);
        $scope = self::setupScope($target, $vars, $class);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        return [$target, $class, $vars, $scope];
    }

    /**
     * Wraps a non-by-reference callback or Traversable argument for an active by-reference
     * internal stubbed instance or static method call.
     */
    public static function wrapInternalStubByRefMethodArg(
        mixed $objectOrClass,
        string $method,
        int|string $argKey,
        mixed $argValue
    ): mixed {
        if (! self::$isEnabled || $argValue === null || (! \is_object($objectOrClass) && ! \is_string($objectOrClass))) {
            return $argValue;
        }

        $className = \is_object($objectOrClass) ? $objectOrClass::class : $objectOrClass;
        if (! StubManager::hasInternalClassOrMethodStub($className, $method)) {
            return $argValue;
        }

        return self::wrapInternalStubSingleArg($className . '::' . $method, $objectOrClass, $argKey, $argValue);
    }

    /**
     * Validates by-reference `@param-out`, `@phpstan-self-out`, and `@return` post-conditions
     * after a by-reference internal stubbed instance or static method finishes executing.
     *
     * @param array{0: string, 1: object|string, 2: array<string, mixed>, 3: ?ScopeCleaner}|null $state
     * @param array<int, mixed> $mutatedByRefArgs
     */
    public static function finishInternalStubByRefMethod(?array $state, mixed $result, array $mutatedByRefArgs = []): mixed
    {
        if ($state === null || ! self::$isEnabled) {
            return $result;
        }

        [$target, $thisOrClass, $vars] = $state;
        $byRefMap = StubManager::getCallableByRefMap($target);
        $specs = self::$internalStubParamSpecsCache[$target] ??= self::resolveInternalStubParamSpecs($target);

        foreach ($mutatedByRefArgs as $idx => $mutatedValue) {
            if (! isset($byRefMap[$idx]) || ! isset($specs[$idx])) {
                continue;
            }
            $pName = $specs[$idx]['name'];
            $vars[$pName] = $mutatedValue;
            $outErr = self::checkParamOut($target, $pName, $mutatedValue, $thisOrClass, $vars);
            if ($outErr instanceof ErrorMessage) {
                throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($outErr->getMessage()));
            }
        }

        if (\is_object($thisOrClass)) {
            self::checkSelfOut($target, $thisOrClass, $vars);
        }

        $checked = self::checkReturn($target, $result, $thisOrClass, $vars);
        if ($checked instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($checked->getMessage()));
        }

        return $checked;
    }

    /**
     * Checks at runtime whether a callee's parameter slot (positional index or named argument)
     * is passed by reference, reusing StubManager's reflection metadata cache.
     */
    public static function isCallArgByRef(mixed $callee, int|string $argKey): bool
    {
        if (! self::$isEnabled) {
            return false;
        }

        if ($callee instanceof \Closure) {
            try {
                return self::isReflectionParamByRef(new \ReflectionFunction($callee), $argKey);
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore

                return false;
            }
        }

        if (\is_array($callee) && \count($callee) === 2) {
            $target = $callee[0] ?? null;
            $method = $callee[1] ?? null;
            if (! \is_string($method) || (! \is_object($target) && ! \is_string($target))) {
                return false;
            }

            $className = \is_object($target) ? $target::class : ltrim($target, '\\');
            if (! method_exists($className, $method)) {
                return false;
            }

            $callableKey = $className . '::' . $method;

            return self::isMetaArgByRef(StubManager::getCallableParamMeta($callableKey), $argKey, $callableKey);
        }

        if (\is_object($callee)) {
            if (! method_exists($callee, '__invoke')) {
                return false;
            }

            $callableKey = $callee::class . '::__invoke';

            return self::isMetaArgByRef(StubManager::getCallableParamMeta($callableKey), $argKey, $callableKey);
        }

        if (\is_string($callee) && $callee !== '') {
            $normalized = ltrim($callee, '\\');
            if (str_contains($normalized, '::')) {
                [$className, $method] = explode('::', $normalized, 2);
                if (! method_exists($className, $method)) {
                    return false;
                }

                $callableKey = $className . '::' . $method;

                return self::isMetaArgByRef(StubManager::getCallableParamMeta($callableKey), $argKey, $callableKey);
            }

            if (! \function_exists($normalized)) {
                return false;
            }

            return self::isMetaArgByRef(StubManager::getCallableParamMeta($normalized), $argKey, $normalized);
        }

        return false;
    }

    /**
     * @param array{byRef: array<int, bool>, nameToIndex: array<string, int>, variadicIndex: ?int} $meta
     */
    private static function isMetaArgByRef(array $meta, int|string $argKey, string $callableKey = ''): bool
    {
        if ($meta['byRef'] === []) {
            return false;
        }

        $paramIdx = \is_string($argKey)
            ? ($meta['nameToIndex'][$argKey] ?? $meta['variadicIndex'])
            : (($meta['variadicIndex'] !== null && $argKey >= $meta['variadicIndex']) ? $meta['variadicIndex'] : $argKey);

        if ($paramIdx === null || ! ($meta['byRef'][$paramIdx] ?? false)) {
            return false;
        }

        if ($callableKey !== '') {
            $contract = DocblockParser::parse($callableKey);
            if ($contract['hasParamOutContract'] ?? false) {
                $paramName = array_search($paramIdx, $meta['nameToIndex'], true);
                if (
                    \is_string($paramName)
                    && isset($contract['paramOuts'][$paramName])
                    && ! isset($contract['byRefInvariantParams'][$paramName])
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isReflectionParamByRef(\ReflectionFunction $ref, int|string $argKey): bool
    {
        foreach ($ref->getParameters() as $idx => $param) {
            $matches = $param->isVariadic()
                ? (\is_string($argKey) || $argKey >= $idx)
                : (\is_string($argKey) ? $param->getName() === $argKey : $idx === $argKey);

            if ($matches) {
                if (! $param->isPassedByReference()) {
                    return false;
                }

                return ! self::reflectionHasExplicitParamOut($ref, $param->getName());
            }

            if ($param->isVariadic()) {
                return false;
            }
        }

        return false;
    }

    private static function reflectionHasExplicitParamOut(\ReflectionFunction $ref, string $paramName): bool
    {
        $doc = $ref->getDocComment();
        if ($doc === false || ! str_contains($doc, 'param-out')) {
            return false;
        }

        try {
            $phpDocNode = DocblockExtractor::parseDocString($doc);
            $paramOuts = DocblockExtractor::getParamOutTags($phpDocNode);

            return isset($paramOuts[$paramName]) || isset($paramOuts['']);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return false;
        }
    }

    /**
     * Wraps a first-class callable for an internal stubbed function (e.g. `abs(...)`).
     */
    public static function createInternalStubFunctionCallable(string $function, \Closure $nativeCallable): \Closure
    {
        if (! self::$isEnabled) {
            return $nativeCallable;
        }

        return static fn (mixed ...$__typephpArgs): mixed => self::callInternalStubFunction(
            $function,
            $nativeCallable,
            ...$__typephpArgs
        );
    }

    /**
     * Wraps a first-class callable for an internal stubbed instance method (e.g. `$stack->push(...)`),
     * eagerly evaluating the native Closure creation on the receiver.
     *
     * @param \Closure(mixed): \Closure $callableFactory
     */
    public static function createInternalStubMethodCallable(
        mixed $object,
        string $method,
        \Closure $callableFactory
    ): \Closure {
        $nativeCallable = $callableFactory($object);
        if (! self::$isEnabled || ! \is_object($object) || ! StubManager::hasInternalClassOrMethodStub($object::class, $method)) {
            return $nativeCallable;
        }

        return static fn (mixed ...$__typephpArgs): mixed => self::callInternalStubMethod(
            $object,
            $method,
            static fn (object $_, mixed ...$_args): mixed => $nativeCallable(...$_args),
            ...$__typephpArgs
        );
    }

    /**
     * Wraps a first-class callable for an internal stubbed static method (e.g. `SplFixedArray::fromArray(...)`).
     */
    public static function createInternalStubStaticCallable(
        string $class,
        string $method,
        \Closure $nativeCallable
    ): \Closure {
        if (! self::$isEnabled || ! StubManager::hasInternalClassOrMethodStub($class, $method)) {
            return $nativeCallable;
        }

        return static fn (mixed ...$__typephpArgs): mixed => self::callInternalStubStaticMethod(
            $class,
            $method,
            $nativeCallable,
            ...$__typephpArgs
        );
    }

    /**
     * Validates `ArrayAccess::offsetSet` `@param` contracts on a reified internal object for `$obj[$key] = $value` and `$obj[] = $value`.
     */
    public static function checkInternalStubOffsetSet(mixed $target, mixed $key, mixed $value): mixed
    {
        if (
            ! \is_object($target)
            || ! self::$isEnabled
            || ! StubManager::hasInternalClassOrMethodStub($target::class, 'offsetSet')
        ) {
            return $value;
        }

        $methodTarget = $target::class . '::offsetSet';
        $vars = self::mapInternalStubArgs($methodTarget, [$key, $value]);
        $scope = self::setupScope($methodTarget, $vars, $target);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        return $value;
    }

    /**
     * Validates `ArrayAccess::offsetGet` `@param` and `@return` contracts on a reified internal object for `$obj[$key]`.
     *
     * @param \Closure(mixed, mixed): mixed $__typephpReader
     */
    public static function readInternalStubOffsetGet(
        mixed $__typephpTarget,
        mixed $__typephpKey,
        \Closure $__typephpReader
    ): mixed {
        if (
            ! \is_object($__typephpTarget)
            || ! self::$isEnabled
            || ! StubManager::hasInternalClassOrMethodStub($__typephpTarget::class, 'offsetGet')
        ) {
            return $__typephpReader($__typephpTarget, $__typephpKey);
        }

        $methodTarget = $__typephpTarget::class . '::offsetGet';
        $vars = self::mapInternalStubArgs($methodTarget, [$__typephpKey]);
        $scope = self::setupScope($methodTarget, $vars, $__typephpTarget);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }

        $result = $__typephpReader($__typephpTarget, $__typephpKey);

        $checked = self::checkReturn($methodTarget, $result, $__typephpTarget, $vars);
        if ($checked instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($checked->getMessage()));
        }

        return $checked;
    }

    /**
     * Validates `ArrayAccess::offsetUnset` `@param` contracts on a reified internal object for `unset($obj[$key])`.
     */
    public static function checkInternalStubOffsetUnset(mixed $target, mixed $key): void
    {
        if (
            ! \is_object($target)
            || ! self::$isEnabled
            || ! StubManager::hasInternalClassOrMethodStub($target::class, 'offsetUnset')
        ) {
            return;
        }

        $methodTarget = $target::class . '::offsetUnset';
        $vars = self::mapInternalStubArgs($methodTarget, [$key]);
        $scope = self::setupScope($methodTarget, $vars, $target);
        if ($scope instanceof ErrorMessage) {
            throw ErrorFactory::prepareException(new \TypePHP\Exception\TypeError($scope->getMessage()));
        }
    }

    /**
     * Wraps a reified internal `Traversable` (e.g. `ArrayIterator`, `ArrayObject`, `SplStack`)
     * in an `IterableWrapper` proxy during `foreach` iteration so yielded keys and values are validated.
     */
    public static function wrapInternalStubForeach(mixed $iterable): mixed
    {
        if (
            \is_array($iterable)
            || ! ($iterable instanceof Traversable)
            || ! self::$isEnabled
            || $iterable instanceof IteratorProxy
        ) {
            return $iterable;
        }

        if (! StubManager::hasInternalTraversableClassStub($iterable::class)) {
            return $iterable;
        }

        [$keyType, $valType] = ParamChecker::resolveTraversableItemTypes($iterable);
        if ($keyType === null && $valType === null) {
            return $iterable;
        }

        $traversableNode = new GenericTypeNode(
            new IdentifierTypeNode('Traversable'),
            [
                $keyType ?? new IdentifierTypeNode('mixed'),
                $valType ?? new IdentifierTypeNode('mixed'),
            ]
        );
        $registry = self::$registry ??= new TypeValidatorRegistry();

        return IterableWrapper::wrapTypeNode(
            $traversableNode,
            $iterable,
            $iterable::class . ' foreach iterator',
            $registry,
            $iterable::class
        );
    }

    /**
     * Evaluates static property read validation dynamically with O(1) value-snapshot 2D caching.
     */
    public static function checkStaticProperty(
        mixed $objectOrClass,
        string $propName,
        mixed $value,
        string $file = '',
        ?int $line = null
    ): mixed {
        if (! self::$isEnabled || ! self::$inlinePropertiesEnabled) {
            return $value;
        }

        $className = \is_object($objectOrClass) ? $objectOrClass::class : (\is_string($objectOrClass) ? $objectOrClass : '');

        if ($className !== '') {
            if (isset(InlineChecker::$nullPropertyCache[$className][$propName])) {
                return $value;
            }

            if (
                ! \is_object($value)
                && isset(self::$checkedStaticProperties[$className])
                && \array_key_exists($propName, self::$checkedStaticProperties[$className])
                && self::$checkedStaticProperties[$className][$propName] === $value
            ) {
                return $value;
            }
        }

        $res = InlineChecker::checkProperty($value, $objectOrClass, $propName, $file, self::getRegistry());

        if ($res instanceof ErrorMessage) {
            if (
                IgnoreManager::isCallerIgnored()
                || (self::$vendorBoundaryOnly && CallerBoundaryResolver::isVendorFile($file))
                || CallerBoundaryResolver::shouldBypass($className . '::$' . $propName)
            ) {
                return $value;
            }

            $handled = ViolationCollector::handle($res, 'property', $value, $file, $line, $className . '::$' . $propName, '$' . $propName);
            if ($handled instanceof ErrorMessage) {
                $typeError = new \TypePHP\Exception\TypeError($handled->getMessage());

                throw ErrorFactory::prepareException($typeError, $line, $file !== '' ? $file : null);
            }

            return $handled;
        }

        if ($className !== '' && ! \is_object($value) && $res === $value && ! (\is_float($value) && is_nan($value))) {
            self::$checkedStaticProperties[$className][$propName] = $value;
        } elseif ($className !== '') {
            unset(self::$checkedStaticProperties[$className][$propName]);
        }

        return $res;
    }

    /**
     * Validates static property reads in CallLike argument positions while preserving
     * full PHP by-reference pass-through and skipping uninitialized out-parameters.
     */
    public static function &checkStaticPropertyByRef(
        mixed $objectOrClass,
        string $propName,
        mixed &$value,
        string $file = '',
        ?int $line = null
    ): mixed {
        if (! self::$isEnabled || ! self::$inlinePropertiesEnabled) {
            return $value;
        }

        $className = \is_object($objectOrClass) ? $objectOrClass::class : (\is_string($objectOrClass) ? $objectOrClass : '');

        if ($className !== '' && isset(InlineChecker::$nullPropertyCache[$className][$propName])) {
            return $value;
        }

        if ($className !== '' && ! self::isStaticPropertyInitialized($className, $propName)) {
            return $value;
        }

        if ($className !== '') {
            unset(self::$checkedStaticProperties[$className][$propName]);
        }

        $res = InlineChecker::checkProperty($value, $objectOrClass, $propName, $file, self::getRegistry());
        if ($res instanceof ErrorMessage) {
            if (
                IgnoreManager::isCallerIgnored()
                || (self::$vendorBoundaryOnly && CallerBoundaryResolver::isVendorFile($file))
                || CallerBoundaryResolver::shouldBypass($className . '::$' . $propName)
            ) {
                return $value;
            }

            $handled = ViolationCollector::handle($res, 'property', $value, $file, $line, $className . '::$' . $propName, '$' . $propName);
            if ($handled instanceof ErrorMessage) {
                $typeError = new \TypePHP\Exception\TypeError($handled->getMessage());

                throw ErrorFactory::prepareException($typeError, $line, $file !== '' ? $file : null);
            }

            return $value;
        }

        if ($res !== $value && ! (\is_float($value) && \is_float($res) && is_nan($value) && is_nan($res))) {
            $wrapped = $res;

            return $wrapped;
        }

        return $value;
    }

    /**
     * Validates a PHP 8.4 by-reference &get property hook return value while preserving
     * the underlying variable/property reference for indirect modifications (e.g. $obj->arr[0] = $v, unset($obj->arr[0])).
     */
    public static function &checkPropertyHookGetByRef(
        mixed &$value,
        mixed $objectOrClass,
        string $propName,
        string $file = '',
        ?int $line = null
    ): mixed {
        if (! self::$isEnabled || ! self::$inlinePropertiesEnabled) {
            return $value;
        }

        $res = self::checkProperty($value, $objectOrClass, $propName, $file);
        if ($res instanceof ErrorMessage) {
            $typeError = new \TypePHP\Exception\TypeError($res->getMessage());

            throw ErrorFactory::prepareException($typeError, $line, $file !== '' ? $file : null);
        }

        return $value;
    }

    private static function isStaticPropertyInitialized(string $className, string $propName): bool
    {
        if ($className === '' || ! property_exists($className, $propName)) {
            return true;
        }

        try {
            /** @var class-string<object> $className */
            $refProp = self::$staticRefPropertyCache[$className][$propName] ??= new \ReflectionProperty($className, $propName);

            return ! $refProp->isStatic() || $refProp->isInitialized();
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return true;
        }
    }

    /**
     * Delegates generic template binding for class instances.
     */
    public static function bindInstanceFromNode(object $instance, GenericTypeNode $typeNode, string $context = '', bool $forceBind = false): ?ErrorMessage
    {
        if (! self::$isEnabled) {
            return null;
        }

        $err = TemplateManager::bindInstanceFromNode($instance, $typeNode, $context, $forceBind);

        if ($err !== null) {
            if (IgnoreManager::isCallerIgnored() || CallerBoundaryResolver::shouldBypass($context)) {
                return null;
            }

            $kind = 'parameter';
            if (str_contains($context, 'Return value')) {
                $kind = 'return';
            } elseif (str_contains($context, 'Property ')) {
                $kind = 'property';
            } elseif (str_contains($context, 'Variable ')) {
                $kind = 'variable';
            }

            /** @var ErrorMessage|null $handled */
            $handled = ViolationCollector::handle($err, $kind, null, function: $context);

            return $handled;
        }

        return null;
    }

    /**
     * Evaluates inline variable validation dynamically based on configuration.
     */
    public static function checkVariable(
        mixed $value,
        string $typeString,
        string $varName,
        string $file,
        ?string $caller = null,
        mixed $thisOrClass = null
    ): mixed {
        if (! self::$isEnabled) {
            return $value;
        }

        $res = InlineChecker::checkVariable(
            $value,
            $typeString,
            $varName,
            $file,
            self::getRegistry(),
            $caller,
            $thisOrClass
        );

        if ($res instanceof ErrorMessage) {
            if (
                IgnoreManager::isCallerIgnored()
                || (self::$vendorBoundaryOnly && CallerBoundaryResolver::isVendorFile($file))
                || CallerBoundaryResolver::shouldBypass($caller !== null ? $caller : '')
            ) {
                return $value;
            }

            return ViolationCollector::handle(
                $res,
                'variable',
                $value,
                $file,
                null,
                $caller,
                $varName === '@new' ? 'new' : '$' . $varName
            );
        }

        return $res;
    }

    /**
     * Evaluates class property validation dynamically based on configuration.
     */
    public static function checkProperty(mixed $value, mixed $objectOrClass, string $propName, string $file, ?string $scopeClass = null, bool $isBackingStore = false): mixed
    {
        $runtimeClass = \is_object($objectOrClass) ? $objectOrClass::class : (\is_string($objectOrClass) ? $objectOrClass : '');
        $ownerClass = ($runtimeClass !== '' && $scopeClass !== null)
            ? MemberAssignChecker::resolvePropertyOwnerClass($runtimeClass, $propName, $scopeClass)
            : $runtimeClass;
        $className = $ownerClass;
        if (\is_string($objectOrClass) && isset(self::$checkedStaticProperties[$ownerClass][$propName])) {
            unset(self::$checkedStaticProperties[$ownerClass][$propName]);
        }
        if ($className !== '' && isset(InlineChecker::$nullPropertyCache[$className][$propName])) {
            return $value;
        }

        if (! self::$isEnabled) {
            return $value;
        }

        $res = InlineChecker::checkProperty($value, $objectOrClass, $propName, $file, self::getRegistry(), scopeClass: $scopeClass, isBackingStore: $isBackingStore);

        if ($res instanceof ErrorMessage) {
            if (
                IgnoreManager::isCallerIgnored()
                || (self::$vendorBoundaryOnly && CallerBoundaryResolver::isVendorFile($file))
                || CallerBoundaryResolver::shouldBypass($className . '::$' . $propName)
            ) {
                return $value;
            }

            return ViolationCollector::handle($res, 'property', $value, $file, null, $className . '::$' . $propName, '$' . $propName);
        }

        return $res;
    }

    /**
     * Initialises generic call frames and returns a ScopeCleaner that pops the call frame on destruction.
     *
     * @param array<string, mixed> $vars
     */
    public static function setupScope(string $function, array $vars, object|string|null $thisOrClass = null): ErrorMessage|ScopeCleaner|null
    {
        if (! self::$isEnabled || ! self::$paramsEnabled) {
            return null;
        }

        $pendingBind = null;
        if (TemplateManager::$hasPendingTemplateBinds) {
            $thisObjForBind = \is_object($thisOrClass) ? $thisOrClass : null;
            $effForBind = $thisOrClass === null
                ? $function
                : ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObjForBind);
            $pendingBind = TemplateManager::consumePendingTemplateBindForTarget($effForBind, $function);
        }

        if ($pendingBind === null) {
            $ctorPlan = self::$simpleCtorTemplatePlanCache[$function] ?? null;
            if (
                $ctorPlan !== null
                && $ctorPlan !== false
                && \is_object($thisOrClass)
                && $thisOrClass::class === $ctorPlan['class']
                && ! TemplateManager::$hasPendingInstantiations
                && (TemplateManager::$instanceTemplateBindings === null || ! isset(TemplateManager::$instanceTemplateBindings[$thisOrClass]))
            ) {
                $items = $ctorPlan['items'];
                $itemCount = \count($items);

                if ($itemCount === 2) {
                    $i0 = $items[0];
                    $i1 = $items[1];
                    $p0 = $i0[0];
                    $p1 = $i1[0];
                    if ((isset($vars[$p0]) || \array_key_exists($p0, $vars)) && (isset($vars[$p1]) || \array_key_exists($p1, $vars))) {
                        $v0 = $vars[$p0];
                        $v1 = $vars[$p1];
                        $m0 = $i0[2];
                        $m1 = $i1[2];
                        $ok0 = $m0 === 0
                            || (\is_string($v0) && ($m0 & 2) !== 0)
                            || (\is_int($v0) && ($m0 & 9) !== 0)
                            || (\is_object($v0) && ($m0 & 16) !== 0)
                            || (\is_bool($v0) && ($m0 & 4) !== 0)
                            || (\is_float($v0) && ($m0 & 8) !== 0)
                            || ($v0 === null && ($m0 & 32) !== 0)
                            || (\is_array($v0) && ($m0 & 64) !== 0);
                        $ok1 = $ok0 && (
                            $m1 === 0
                            || (\is_string($v1) && ($m1 & 2) !== 0)
                            || (\is_int($v1) && ($m1 & 9) !== 0)
                            || (\is_object($v1) && ($m1 & 16) !== 0)
                            || (\is_bool($v1) && ($m1 & 4) !== 0)
                            || (\is_float($v1) && ($m1 & 8) !== 0)
                            || ($v1 === null && ($m1 & 32) !== 0)
                            || (\is_array($v1) && ($m1 & 64) !== 0)
                        );

                        if ($ok1) {
                            $k0Bit = \is_int($v0) ? 0 : (\is_string($v0) ? 1 : -1);
                            $k1Bit = \is_string($v1) ? 0 : (\is_int($v1) ? 2 : -1);

                            if ($k0Bit >= 0 && $k1Bit >= 0) {
                                $pairKey = $k0Bit | $k1Bit;
                                $bindings = self::$ctorBindingsPool[$function][$pairKey] ??= [
                                    $i0[1] => $k0Bit === 0
                                        ? (TemplateManager::$intNode ??= new IdentifierTypeNode('int'))
                                        : (TemplateManager::$stringNode ??= new IdentifierTypeNode('string')),
                                    $i1[1] => $k1Bit === 0
                                        ? (TemplateManager::$stringNode ??= new IdentifierTypeNode('string'))
                                        : (TemplateManager::$intNode ??= new IdentifierTypeNode('int')),
                                ];
                            } else {
                                $bindings = [
                                    $i0[1] => \is_string($v0) ? (TemplateManager::$stringNode ??= new IdentifierTypeNode('string'))
                                        : (\is_int($v0) ? (TemplateManager::$intNode ??= new IdentifierTypeNode('int')) : TemplateManager::inferTypeFromValue($v0)),
                                    $i1[1] => \is_string($v1) ? (TemplateManager::$stringNode ??= new IdentifierTypeNode('string'))
                                        : (\is_int($v1) ? (TemplateManager::$intNode ??= new IdentifierTypeNode('int')) : TemplateManager::inferTypeFromValue($v1)),
                                ];
                            }

                            TemplateManager::$instanceTemplateBindings ??= new \WeakMap();
                            TemplateManager::$instanceTemplateBindings[$thisOrClass] = $bindings;

                            return null;
                        }
                    }
                } else {
                    $bindings = [];
                    $fastValid = true;

                    foreach ($items as $item) {
                        $paramName = $item[0];
                        if (isset($vars[$paramName])) {
                            $val = $vars[$paramName];
                        } elseif (\array_key_exists($paramName, $vars)) {
                            $val = null;
                        } else {
                            $fastValid = false;

                            break;
                        }

                        $mask = $item[2];
                        if ($mask !== 0) {
                            $ok = (
                                (\is_string($val) && ($mask & 2) !== 0)
                                || (\is_int($val) && ($mask & 9) !== 0)
                                || (\is_object($val) && ($mask & 16) !== 0)
                                || (\is_bool($val) && ($mask & 4) !== 0)
                                || (\is_float($val) && ($mask & 8) !== 0)
                                || ($val === null && ($mask & 32) !== 0)
                                || (\is_array($val) && ($mask & 64) !== 0)
                            );
                            if (! $ok) {
                                $fastValid = false;

                                break;
                            }
                        }

                        $tName = $item[1];
                        if (\is_string($val)) {
                            $bindings[$tName] = TemplateManager::$stringNode ??= new IdentifierTypeNode('string');
                        } elseif (\is_int($val)) {
                            $bindings[$tName] = TemplateManager::$intNode ??= new IdentifierTypeNode('int');
                        } else {
                            $bindings[$tName] = TemplateManager::inferTypeFromValue($val);
                        }
                    }

                    if ($fastValid) {
                        TemplateManager::$instanceTemplateBindings ??= new \WeakMap();
                        TemplateManager::$instanceTemplateBindings[$thisOrClass] = $bindings;

                        return null;
                    }
                }
            }

            $ctorIterPlan = self::$simpleCtorIterablePlanCache[$function] ?? null;
            if (
                $ctorIterPlan !== null
                && $ctorIterPlan !== false
                && \is_object($thisOrClass)
                && $thisOrClass::class === $ctorIterPlan['class']
                && ! TemplateManager::$hasPendingInstantiations
                && (TemplateManager::$instanceTemplateBindings === null || ! isset(TemplateManager::$instanceTemplateBindings[$thisOrClass]))
            ) {
                $pName = $ctorIterPlan['paramName'];
                if (isset($vars[$pName]) && \is_array($vars[$pName]) && $vars[$pName] !== []) {
                    $arr = $vars[$pName];
                    $count = \count($arr);
                    $needK = $ctorIterPlan['keyTName'] !== null;
                    $needV = $ctorIterPlan['valTName'] !== null;
                    $keyMask = 0;
                    $valMask = 0;
                    /** @var array<string, TypeNode> $valTypes */
                    $valTypes = [];

                    if ($count > Config::HYBRID_SAMPLE_THRESHOLD && self::$arrayValidationHybrid) {
                        if (array_is_list($arr)) {
                            $sampleKeys = [0, $count - 1, mt_rand(1, $count - 2), mt_rand(1, $count - 2), mt_rand(1, $count - 2)];
                        } else {
                            $sampleKeys = [];
                            $seen = 0;
                            foreach ($arr as $sk => $_) {
                                $sampleKeys[] = $sk;
                                if (++$seen >= 4) {
                                    break;
                                }
                            }
                            $lastK = array_key_last($arr);
                            if ($lastK !== null) {
                                $sampleKeys[] = $lastK;
                            }
                        }

                        foreach ($sampleKeys as $k) {
                            if ($needK) {
                                $keyMask |= \is_int($k) ? 1 : 2;
                            }
                            if ($needV) {
                                self::accumulateInferredSample($arr[$k], $valMask, $valTypes);
                            }
                        }
                    } else {
                        foreach ($arr as $k => $v) {
                            if ($needK) {
                                $keyMask |= \is_int($k) ? 1 : 2;
                                if (! $needV && $keyMask === 3) {
                                    break;
                                }
                            }
                            if ($needV) {
                                self::accumulateInferredSample($v, $valMask, $valTypes);
                            }
                        }
                    }

                    $bindings = [];
                    if ($needK && $keyMask !== 0 && $ctorIterPlan['keyTName'] !== null) {
                        $bindings[$ctorIterPlan['keyTName']] = match ($keyMask) {
                            1 => TemplateManager::$intNode ??= new IdentifierTypeNode('int'),
                            2 => TemplateManager::$stringNode ??= new IdentifierTypeNode('string'),
                            default => $ctorIterPlan['keyBoundIsArrayKey']
                                ? (self::$arrayKeyNode ??= new IdentifierTypeNode('array-key'))
                                : (self::$intOrStringUnionNode ??= new UnionTypeNode([
                                    TemplateManager::$intNode ??= new IdentifierTypeNode('int'),
                                    TemplateManager::$stringNode ??= new IdentifierTypeNode('string'),
                                ])),
                        };
                    }

                    if ($needV && ($valMask !== 0 || $valTypes !== []) && $ctorIterPlan['valTName'] !== null) {
                        $vt = $ctorIterPlan['valTName'];
                        if (! $needK && $valTypes === [] && ($valMask === 1 || $valMask === 2 || $valMask === 4 || $valMask === 8)) {
                            $tKey = match ($valMask) {
                                1 => 'int',
                                2 => 'string',
                                4 => 'bool',
                                default => 'float',
                            };
                            $bindings = self::$singleTemplatePool[$vt][$tKey] ??= [
                                $vt => TemplateManager::getSingletonIdentifierNode($tKey),
                            ];
                        } else {
                            $bindings[$vt] = self::buildFastValueTypeNode($valMask, $valTypes);
                        }
                    }

                    if ($bindings !== []) {
                        TemplateManager::$instanceTemplateBindings ??= new \WeakMap();
                        TemplateManager::$instanceTemplateBindings[$thisOrClass] = $bindings;

                        return null;
                    }
                }
            }

            $classKey = \is_object($thisOrClass) ? $thisOrClass::class : (\is_string($thisOrClass) ? $thisOrClass : '');
            $csPlan = self::$simpleClassStringTemplatePlanCache[$function][$classKey] ?? null;
            if ($csPlan !== null && $csPlan !== false) {
                $pName = $csPlan['paramName'];
                if (isset($vars[$pName])) {
                    $valStr = $vars[$pName];
                    if (
                        \is_string($valStr)
                        && (ClassNameValidator::$validClassStringCache[$valStr]
                            ?? ClassNameValidator::isValidClassString($valStr))
                    ) {
                        $othersOk = true;
                        foreach ($csPlan['otherParams'] as $op) {
                            $opName = $op[0];
                            if (isset($vars[$opName])) {
                                $ov = $vars[$opName];
                                $ok = match ($op[1]) {
                                    self::PARAM_CHECK_BOOL => \is_bool($ov),
                                    self::PARAM_CHECK_INT => \is_int($ov),
                                    self::PARAM_CHECK_STRING => \is_string($ov),
                                    self::PARAM_CHECK_FLOAT => \is_float($ov) || \is_int($ov),
                                    self::PARAM_CHECK_ARRAY => \is_array($ov),
                                    self::PARAM_CHECK_POSITIVE_INT => \is_int($ov) && $ov > 0,
                                    self::PARAM_CHECK_NON_EMPTY_STRING => \is_string($ov) && $ov !== '',
                                    default => false,
                                };
                                if (! $ok) {
                                    $othersOk = false;

                                    break;
                                }
                            } elseif (\array_key_exists($opName, $vars)) {
                                $othersOk = false;

                                break;
                            }
                        }

                        if ($othersOk) {
                            $classNode = TemplateManager::$classNodeCache[$valStr] ??= new IdentifierTypeNode($valStr);
                            $eff = $csPlan['effective'];
                            $tName = $csPlan['templateName'];
                            $thisObjVal = \is_object($thisOrClass) ? $thisOrClass : null;

                            if (isset(TemplateManager::$topCallFrame[$eff])) {
                                TemplateManager::pushSingleTemplateFrame($eff, $tName, $classNode, $thisObjVal);
                            } else {
                                TemplateManager::$topCallFrame[$eff] = [$tName => $classNode];
                                TemplateManager::$topCallThis[$eff] = $thisObjVal;
                                TemplateManager::$activeCallOrder[] = $eff;
                            }

                            $cleaner = new ScopeCleaner($eff);
                            $cleaner->boundTemplates = [$tName => $classNode];

                            return $cleaner;
                        }
                    }
                }
            }

            $gaPlan = self::$simpleGenericIterablePlanCache[$function][$classKey] ?? null;
            if ($gaPlan !== null && $gaPlan !== false) {
                $pName = $gaPlan['primaryParam'];

                if (isset($vars[$pName]) && \is_array($vars[$pName])) {
                    $boundTemplates = [];
                    $otherOk = true;

                    foreach ($gaPlan['otherParams'] as $op) {
                        $opName = $op[0];
                        if (isset($vars[$opName])) {
                            $ov = $vars[$opName];
                        } elseif (\array_key_exists($opName, $vars)) {
                            $ov = null;
                        } else {
                            continue;
                        }

                        $opKind = $op[1];
                        if ($opKind === self::PARAM_CHECK_BIND_TEMPLATE) {
                            /** @var string $btName */
                            $btName = $op[2];
                            $boundTemplates[$btName] = self::fastInferType($ov);

                            continue;
                        }

                        $ok = match ($opKind) {
                            self::PARAM_CHECK_BOOL => \is_bool($ov),
                            self::PARAM_CHECK_INT => \is_int($ov),
                            self::PARAM_CHECK_STRING => \is_string($ov),
                            self::PARAM_CHECK_FLOAT => \is_float($ov) || \is_int($ov),
                            self::PARAM_CHECK_INT_OR_FLOAT => \is_int($ov) || \is_float($ov),
                            self::PARAM_CHECK_NULL_OR_INT => $ov === null || \is_int($ov),
                            self::PARAM_CHECK_NULL_OR_STRING => $ov === null || \is_string($ov),
                            self::PARAM_CHECK_NULL_OR_BOOL => $ov === null || \is_bool($ov),
                            self::PARAM_CHECK_REQUIRE_NULL => $ov === null,
                            self::PARAM_CHECK_ARRAY_KEY => \is_int($ov) || \is_string($ov),
                            self::PARAM_CHECK_ARRAY => \is_array($ov),
                            self::PARAM_CHECK_MIXED => true,
                            default => false,
                        };

                        if (! $ok) {
                            $otherOk = false;

                            break;
                        }
                    }

                    if ($otherOk) {
                        $arr = $vars[$pName];
                        $count = \count($arr);

                        if ($count > 0 && ($gaPlan['needsKey'] || $gaPlan['needsVal'])) {
                            $needK = $gaPlan['needsKey'];
                            $needV = $gaPlan['needsVal'];
                            $keyMask = 0;
                            $valMask = 0;
                            /** @var array<string, TypeNode> $valTypes */
                            $valTypes = [];

                            if ($count > Config::HYBRID_SAMPLE_THRESHOLD && self::$arrayValidationHybrid) {
                                if (array_is_list($arr)) {
                                    $sampleKeys = [0, $count - 1, mt_rand(1, $count - 2), mt_rand(1, $count - 2), mt_rand(1, $count - 2)];
                                } else {
                                    $sampleKeys = [];
                                    $seen = 0;
                                    foreach ($arr as $sk => $_) {
                                        $sampleKeys[] = $sk;
                                        if (++$seen >= 4) {
                                            break;
                                        }
                                    }
                                    $lastK = array_key_last($arr);
                                    if ($lastK !== null) {
                                        $sampleKeys[] = $lastK;
                                    }
                                }

                                foreach ($sampleKeys as $k) {
                                    if ($needK) {
                                        $keyMask |= \is_int($k) ? 1 : 2;
                                    }
                                    if ($needV) {
                                        self::accumulateInferredSample($arr[$k], $valMask, $valTypes);
                                    }
                                }
                            } else {
                                foreach ($arr as $k => $v) {
                                    if ($needK) {
                                        $keyMask |= \is_int($k) ? 1 : 2;
                                        if (! $needV && $keyMask === 3) {
                                            break;
                                        }
                                    }
                                    if ($needV) {
                                        self::accumulateInferredSample($v, $valMask, $valTypes);
                                    }
                                }
                            }

                            if ($needK && $keyMask !== 0 && $gaPlan['keyTName'] !== null) {
                                $boundTemplates[$gaPlan['keyTName']] = match ($keyMask) {
                                    1 => TemplateManager::$intNode ??= new IdentifierTypeNode('int'),
                                    2 => TemplateManager::$stringNode ??= new IdentifierTypeNode('string'),
                                    default => $gaPlan['keyBoundIsArrayKey']
                                        ? (self::$arrayKeyNode ??= new IdentifierTypeNode('array-key'))
                                        : (self::$intOrStringUnionNode ??= new UnionTypeNode([
                                            TemplateManager::$intNode ??= new IdentifierTypeNode('int'),
                                            TemplateManager::$stringNode ??= new IdentifierTypeNode('string'),
                                        ])),
                                };
                            }

                            if ($needV && ($valMask !== 0 || $valTypes !== []) && $gaPlan['valTName'] !== null) {
                                $boundTemplates[$gaPlan['valTName']] = self::buildFastValueTypeNode($valMask, $valTypes);
                            }
                        }

                        $eff = $gaPlan['effective'];
                        $thisObjVal = \is_object($thisOrClass) ? $thisOrClass : null;
                        if (isset(TemplateManager::$topCallFrame[$eff])) {
                            TemplateManager::pushCallFrame($eff, $thisObjVal);
                            TemplateManager::$topCallFrame[$eff] = $boundTemplates;
                        } else {
                            TemplateManager::$topCallFrame[$eff] = $boundTemplates;
                            TemplateManager::$topCallThis[$eff] = $thisObjVal;
                            TemplateManager::$activeCallOrder[] = $eff;
                        }

                        $cleaner = new ScopeCleaner($eff);
                        $cleaner->boundTemplates = $boundTemplates;

                        return $cleaner;
                    }
                }
            }

            $plan = self::$simpleScopePlanCache[$function] ?? null;

            if (
                $plan !== null
                && ($plan['class'] === null
                    ? $thisOrClass === null
                    : (\is_object($thisOrClass)
                        ? $thisOrClass::class === $plan['class']
                        : (! $plan['requireObject'] && $thisOrClass === $plan['class'])))
            ) {
                return self::executeSimpleScopePlan($plan, $vars);
            }

            if (\is_object($thisOrClass) && isset(self::$traitScopePlanCache[$function][$thisOrClass::class])) {
                return self::executeSimpleScopePlan(self::$traitScopePlanCache[$function][$thisOrClass::class], $vars);
            }

            if (\is_object($thisOrClass) && $vars !== []) {
                $ctPlan = self::$classTemplateScopePlanCache[$function] ?? null;
                $ctItems = ($ctPlan !== null && $ctPlan !== false && $thisOrClass::class === $ctPlan['class'])
                    ? $ctPlan['items']
                    : null;
                if ($ctItems === null) {
                    $tCtPlan = self::$traitClassTemplateScopePlanCache[$function][$thisOrClass::class] ?? null;
                    if ($tCtPlan !== null && $tCtPlan !== false) {
                        $ctItems = $tCtPlan['items'];
                    }
                }
                if ($ctItems !== null && TemplateManager::$instanceTemplateBindings !== null) {
                    $instBindings = TemplateManager::$instanceTemplateBindings[$thisOrClass] ?? null;
                    if ($instBindings !== null) {
                        $allOk = true;
                        foreach ($ctItems as $item) {
                            $pName = $item[0];
                            if (isset($vars[$pName])) {
                                $val = $vars[$pName];
                            } elseif (\array_key_exists($pName, $vars)) {
                                if ($item[3]) {
                                    continue;
                                }
                                $val = null;
                            } else {
                                continue;
                            }
                            $tName = $item[2];
                            if ($tName !== null) {
                                $bound = $instBindings[$tName] ?? null;
                                if (! ($bound instanceof IdentifierTypeNode) || $bound->name === $tName) {
                                    $allOk = false;

                                    break;
                                }
                                $bName = $bound->name;
                                $ok = match ($bName) {
                                    'int', 'integer' => \is_int($val),
                                    'string' => \is_string($val),
                                    'bool', 'boolean' => \is_bool($val),
                                    'float', 'double' => \is_float($val) || \is_int($val),
                                    'array' => \is_array($val),
                                    'object' => \is_object($val),
                                    'mixed' => true,
                                    'null' => $val === null,
                                    'array-key' => \is_int($val) || \is_string($val),
                                    default => \is_object($val) && ($val instanceof $bName) && $bound->getAttribute('typephp_recursive_alias') === null,
                                };
                                if (! $ok) {
                                    $allOk = false;

                                    break;
                                }
                            } else {
                                $ok = match ($item[1]) {
                                    self::PARAM_CHECK_INT => \is_int($val),
                                    self::PARAM_CHECK_STRING => \is_string($val),
                                    self::PARAM_CHECK_BOOL => \is_bool($val),
                                    self::PARAM_CHECK_FLOAT => \is_float($val) || \is_int($val),
                                    self::PARAM_CHECK_POSITIVE_INT => \is_int($val) && $val > 0,
                                    self::PARAM_CHECK_NON_EMPTY_STRING => \is_string($val) && $val !== '',
                                    self::PARAM_CHECK_NON_NEGATIVE_INT => \is_int($val) && $val >= 0,
                                    self::PARAM_CHECK_ARRAY_KEY => \is_int($val) || \is_string($val),
                                    self::PARAM_CHECK_ARRAY => \is_array($val),
                                    self::PARAM_CHECK_OBJECT => \is_object($val),
                                    self::PARAM_CHECK_CLASS => \is_object($val) && $item[4] !== null && ($val instanceof $item[4]),
                                    self::PARAM_CHECK_MIXED => true,
                                    default => false,
                                };
                                if (! $ok) {
                                    $allOk = false;

                                    break;
                                }
                            }
                        }
                        if ($allOk) {
                            return null;
                        }
                    }
                }
            }

        }

        $classKey = \is_object($thisOrClass) ? $thisOrClass::class : (\is_string($thisOrClass) ? $thisOrClass : '');

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $effectiveFunction = $thisOrClass === null
            ? $function
            : ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);

        if ($pendingBind === null && $effectiveFunction !== $function && isset(self::$simpleScopePlanCache[$effectiveFunction])) {
            $effectivePlan = self::$simpleScopePlanCache[$effectiveFunction];
            if (! $effectivePlan['requireObject'] || $thisObj !== null) {
                return self::executeSimpleScopePlan($effectivePlan, $vars);
            }
        }

        $bypassViolations = ! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
            && CallerBoundaryResolver::shouldBypass($effectiveFunction);

        $functionKind = ParamChecker::$functionKindCache[$effectiveFunction] ??= ParamChecker::detectFunctionKind($effectiveFunction);

        if ($thisObj !== null && $functionKind === ParamChecker::KIND_CONSTRUCT) {
            TemplateManager::applyPendingInstantiation($thisObj);
        }

        if ($functionKind === ParamChecker::KIND_MAGIC_GET) {
            return null;
        }

        if ($bypassViolations) {
            if ($functionKind === ParamChecker::KIND_MAGIC_CALL) {
                return null;
            }

            if (
                $pendingBind === null
                && isset(ParamChecker::$noParamContractCache[$effectiveFunction])
                && ! (self::$hasMethodTemplatesCache[$effectiveFunction] ?? false)
            ) {
                return null;
            }

            $contract = DocblockParser::parse($effectiveFunction);
            $needsGenericReification = ($thisObj !== null && $functionKind === ParamChecker::KIND_CONSTRUCT && $contract['classTemplates'] !== [])
                || ($contract['returnUsesGenerics'] && ($contract['templates'] !== [] || ($thisObj === null && $contract['classTemplates'] !== [])))
                || ($thisObj !== null && $contract['hasSelfOutContract'] && $contract['templates'] !== [])
                || ($thisObj !== null && $contract['classTemplates'] !== [] && $contract['paramsUseGenerics'] && ! TemplateManager::hasInstanceBindings($thisObj))
                || ($pendingBind !== null && ($contract['templates'] !== [] || ($thisObj === null && $contract['classTemplates'] !== [])));

            if (! $needsGenericReification) {
                return null;
            }

            $registry = self::$registry ??= new TypeValidatorRegistry();
            $pushedFrameKey = null;

            try {
                ParamChecker::checkParams(
                    $function,
                    $vars,
                    $thisOrClass,
                    $registry,
                    $effectiveFunction,
                    $contract,
                    $pushedFrameKey,
                    suppressErrors: true,
                    pendingBind: $pendingBind
                );
            } catch (\Throwable $e) {
                if ($pushedFrameKey !== null) {
                    TemplateManager::popCallFrame($pushedFrameKey);
                }

                throw $e;
            }

            if (! isset(self::$hasMethodTemplatesCache[$effectiveFunction])) {
                $isStaticCall = ($thisObj === null);
                self::$hasMethodTemplatesCache[$effectiveFunction] = (
                    ($contract['templates'] !== [])
                    || $contract['returnUsesMethodTemplates']
                    || ($isStaticCall && $contract['classTemplates'] !== [])
                );
            }

            if ($pushedFrameKey !== null) {
                $cleaner = new ScopeCleaner($pushedFrameKey);
                if ($thisObj !== null && $contract['classTemplates'] === []) {
                    $cleaner->boundTemplates = TemplateManager::$topCallFrame[$pushedFrameKey] ?? [];
                } else {
                    $allTemplates = [...$contract['classTemplates'], ...$contract['templates']];
                    $cleaner->boundTemplates = TemplateManager::getBoundTemplates($pushedFrameKey, $thisObj, $allTemplates);
                }

                return $cleaner;
            }

            return null;
        }

        $isMagicCall = ($functionKind === ParamChecker::KIND_MAGIC_CALL);

        if (
            ! $isMagicCall
            && $pendingBind === null
            && isset(ParamChecker::$noParamContractCache[$effectiveFunction])
            && ! (self::$hasMethodTemplatesCache[$effectiveFunction] ?? false)
        ) {
            return null;
        }

        $contract = DocblockParser::parse($effectiveFunction);

        $hasInvalidTemplateDefault = false;
        $allTemplatesForDefaults = $contract['allTemplates'] ?? [...$contract['classTemplates'], ...$contract['templates']];
        if ($allTemplatesForDefaults !== []) {
            $defaultErr = TemplateManager::validateTemplateDefaults($allTemplatesForDefaults, $effectiveFunction);
            if ($defaultErr !== null) {
                $hasInvalidTemplateDefault = true;
                if (IgnoreManager::isCallerIgnored()) {
                    return null;
                }

                $handled = ViolationCollector::handle($defaultErr, 'parameter', null, function: $effectiveFunction);
                if ($handled instanceof ErrorMessage) {
                    return $handled;
                }
            }
        }

        $hasCalleeTemplates = $contract['templates'] !== [] || ($thisObj === null && $contract['classTemplates'] !== []);

        if ($hasCalleeTemplates && ! $isMagicCall) {
            self::$hasMethodTemplatesCache[$effectiveFunction] = true;
        }

        if (! $isMagicCall && ($contract['allParamsUnconstrained'] ?? false)) {
            if (! $hasCalleeTemplates && ! $hasInvalidTemplateDefault) {
                ParamChecker::$noParamContractCache[$effectiveFunction] = true;
            }

            if (! $hasCalleeTemplates || $pendingBind === null) {
                return null;
            }
        }

        $registry = self::$registry ??= new TypeValidatorRegistry();

        if (
            ! isset(self::$simpleCtorTemplatePlanCache[$effectiveFunction])
            && $functionKind === ParamChecker::KIND_CONSTRUCT
            && $thisObj !== null
            && $effectiveFunction === $function
            && ! TemplateManager::$hasPendingInstantiations
            && $contract['templates'] === []
            && $contract['classTemplates'] !== []
            && $contract['aliases'] === []
            && ! $contract['paramsAreDynamic']
            && ($contract['paramConditionals'] ?? []) === []
            && ! ($contract['hasCrossReferencedBounds'] ?? false)
            && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
            && TemplateManager::getClassInheritedBindings($thisObj::class) === []
        ) {
            $ctorPlanItems = self::compileSimpleCtorTemplatePlanItems(
                $contract['types'],
                $contract['classTemplates'],
                $effectiveFunction
            );
            self::$simpleCtorTemplatePlanCache[$effectiveFunction] = $ctorPlanItems !== null
                ? ['class' => $thisObj::class, 'items' => $ctorPlanItems]
                : false;

            if ($ctorPlanItems !== null && \count($ctorPlanItems) === 2) {
                $refCtorClass = new \ReflectionClass($thisObj::class);
                $refCtor = $refCtorClass->isFinal() ? $refCtorClass->getConstructor() : null;
                if ($refCtor !== null && $refCtor->getNumberOfParameters() === 2) {
                    $pNames = self::$ctor2ParamNamesCache[$effectiveFunction] ??= self::resolveCtor2ParamNames($effectiveFunction);
                    $i0 = null;
                    $i1 = null;
                    foreach ($ctorPlanItems as $item) {
                        if ($item[0] === $pNames[0]) {
                            $i0 = $item;
                        } elseif ($item[0] === $pNames[1]) {
                            $i1 = $item;
                        }
                    }
                    if ($i0 !== null && $i1 !== null) {
                        $m0 = $i0[2];
                        $m1 = $i1[2];
                        $v0Int = ($m0 === 0 || ($m0 & 9) !== 0);
                        $v0Str = ($m0 === 0 || ($m0 & 2) !== 0);
                        $v1Str = ($m1 === 0 || ($m1 & 2) !== 0);
                        $v1Int = ($m1 === 0 || ($m1 & 9) !== 0);
                        if (($v0Int || $v0Str) && ($v1Str || $v1Int)) {
                            $intNode = TemplateManager::getSingletonIdentifierNode('int');
                            $strNode = TemplateManager::getSingletonIdentifierNode('string');
                            self::$ctor2FastPool[$effectiveFunction] = [
                                0 => ($v0Int && $v1Str) ? TemplateManager::getPooledBindings2($i0[1], $intNode, $i1[1], $strNode) : null,
                                1 => ($v0Str && $v1Str) ? TemplateManager::getPooledBindings2($i0[1], $strNode, $i1[1], $strNode) : null,
                                2 => ($v0Int && $v1Int) ? TemplateManager::getPooledBindings2($i0[1], $intNode, $i1[1], $intNode) : null,
                                3 => ($v0Str && $v1Int) ? TemplateManager::getPooledBindings2($i0[1], $strNode, $i1[1], $intNode) : null,
                            ];
                        }
                    }
                }
            }

            if ($ctorPlanItems === null) {
                $ctorIterCompiled = self::compileSimpleCtorIterablePlan(
                    $thisObj::class,
                    $contract['types'],
                    $contract['classTemplates']
                );
                self::$simpleCtorIterablePlanCache[$effectiveFunction] = $ctorIterCompiled ?? false;
            }
        }

        $paramsAreSimple = $contract['paramsAreSimple'] ?? $contract['isSimple'];
        if (
            ! $isMagicCall
            && $pendingBind === null
            && $paramsAreSimple
            && ($thisObj !== null || $contract['classTemplates'] === [])
        ) {
            $hasNoConditionals = ($contract['paramConditionals'] ?? null) === null || $contract['paramConditionals'] === [];

            if ($hasNoConditionals && $functionKind !== ParamChecker::KIND_CONSTRUCT && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])) {
                $typesToValidate = $contract['constrainedTypes'] ?? $contract['types'];
                $compiledItems = self::compileSimpleScopePlanItems($typesToValidate, $contract['sensitiveParams'], $contract['byRefInvariantParams'] ?? []);
                $declaringClass = str_contains($effectiveFunction, '::')
                    ? explode('::', $effectiveFunction, 2)[0]
                    : (DocblockParser::isClosureKey($effectiveFunction)
                        ? (\is_object($thisOrClass) ? $thisOrClass::class : (\is_string($thisOrClass) ? $thisOrClass : null))
                        : null);

                $compiledPlan = [
                    'class' => $declaringClass,
                    'requireObject' => $contract['classTemplates'] !== [],
                    'function' => $effectiveFunction,
                    'items' => $compiledItems,
                ];

                self::$simpleScopePlanCache[$effectiveFunction] = $compiledPlan;
                if ($function === $effectiveFunction) {
                    self::$simpleScopePlanCache[$function] = $compiledPlan;
                } elseif ($thisObj !== null && HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                    self::$traitScopePlanCache[$function][$thisObj::class] = $compiledPlan;
                }
            }

            if ($vars !== []) {
                $err = ParamChecker::validateSimpleParams(
                    $contract['constrainedTypes'] ?? $contract['types'],
                    $vars,
                    $effectiveFunction,
                    $registry,
                    $contract['sensitiveParams'],
                    $contract['paramConditionals'] ?? null,
                    ! isset($contract['constrainedTypes']),
                    $contract['byRefInvariantParams'] ?? []
                );

                if ($err !== null) {
                    if (IgnoreManager::isCallerIgnored()) {
                        return null;
                    }

                    $handled = ViolationCollector::handle($err, 'parameter', null, function: $effectiveFunction);
                    if ($handled instanceof ErrorMessage) {
                        return $handled;
                    }
                }
            }

            return null;
        }

        if (
            ! isset(self::$simpleClassStringTemplatePlanCache[$function][$classKey])
            && ! $isMagicCall
            && $functionKind !== ParamChecker::KIND_CONSTRUCT
            && \count($contract['templates']) === 1
            && $contract['classTemplates'] === []
            && $contract['aliases'] === []
            && ! $contract['paramsAreDynamic']
            && ($contract['paramConditionals'] ?? []) === []
            && ! ($contract['hasCrossReferencedBounds'] ?? false)
            && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
            && ($thisObj === null || HierarchyResolver::getTraitAliases($thisObj::class) === [])
        ) {
            $csPlan = self::compileSimpleClassStringTemplatePlan(
                $effectiveFunction,
                $contract['types'],
                $contract['templates'],
                $contract['sensitiveParams']
            );
            self::$simpleClassStringTemplatePlanCache[$function][$classKey] = $csPlan ?? false;
            if ($csPlan !== null) {
                self::$hasMethodTemplatesCache[$effectiveFunction] = true;
            }
        }

        if (
            ! $isMagicCall
            && $functionKind !== ParamChecker::KIND_CONSTRUCT
            && $contract['templates'] !== []
            && $contract['aliases'] === []
            && ! $contract['paramsAreDynamic']
            && ! $contract['hasParamOutContract']
            && ($contract['paramConditionals'] ?? []) === []
            && ! ($contract['hasCrossReferencedBounds'] ?? true)
            && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
            && ($thisObj === null || HierarchyResolver::getTraitAliases($thisObj::class) === [])
            && ! isset(self::$simpleGenericIterablePlanCache[$function][$classKey])
        ) {
            $gaCompiled = self::compileSimpleGenericIterablePlan($effectiveFunction, $contract);
            self::$simpleGenericIterablePlanCache[$function][$classKey] = $gaCompiled ?? false;
            if ($gaCompiled !== null) {
                self::$hasMethodTemplatesCache[$effectiveFunction] = true;
            }
        }

        if (
            $thisObj !== null
            && ! $isMagicCall
            && ! $hasInvalidTemplateDefault
            && $functionKind !== ParamChecker::KIND_CONSTRUCT
            && $contract['templates'] === []
            && $contract['classTemplates'] !== []
            && $contract['aliases'] === []
            && ! $contract['paramsAreDynamic']
            && ($contract['paramConditionals'] ?? []) === []
            && ! ($contract['hasCrossReferencedBounds'] ?? false)
            && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
            && ($function === $effectiveFunction
                ? ! isset(self::$classTemplateScopePlanCache[$function])
                : (! isset(self::$traitClassTemplateScopePlanCache[$function][$thisObj::class]) && HierarchyResolver::getTraitAliases($thisObj::class) === []))
        ) {
            $ctCompiled = self::compileClassTemplateScopePlanItems(
                $contract['constrainedTypes'] ?? $contract['types'],
                $contract['classTemplates']
            );
            if ($function === $effectiveFunction) {
                self::$classTemplateScopePlanCache[$function] = $ctCompiled !== null
                    ? ['class' => $thisObj::class, 'items' => $ctCompiled]
                    : false;
            } else {
                self::$traitClassTemplateScopePlanCache[$function][$thisObj::class] = $ctCompiled !== null
                    ? ['items' => $ctCompiled]
                    : false;
            }
        }

        $pushedFrameKey = null;

        try {
            $err = ParamChecker::checkParams(
                $function,
                $vars,
                $thisOrClass,
                $registry,
                $effectiveFunction,
                $contract,
                $pushedFrameKey,
                false,
                $pendingBind
            );

            if ($err !== null) {
                if (IgnoreManager::isCallerIgnored()) {
                    if ($pushedFrameKey !== null) {
                        TemplateManager::popCallFrame($pushedFrameKey);
                    }

                    return null;
                }

                $handled = ViolationCollector::handle($err, 'parameter', null, function: $effectiveFunction);
                if ($handled instanceof ErrorMessage) {
                    if ($pushedFrameKey !== null) {
                        TemplateManager::popCallFrame($pushedFrameKey);
                    }

                    return $handled;
                }
            }
        } catch (\Throwable $e) {
            if ($pushedFrameKey !== null) {
                TemplateManager::popCallFrame($pushedFrameKey);
            }

            throw $e;
        }

        if (! $isMagicCall && ! isset(self::$hasMethodTemplatesCache[$effectiveFunction])) {
            $isStaticCall = ($thisObj === null);
            self::$hasMethodTemplatesCache[$effectiveFunction] = (
                ($contract['templates'] !== [])
                || $contract['returnUsesMethodTemplates']
                || ($isStaticCall && $contract['classTemplates'] !== [])
            );
        }

        if ($pushedFrameKey !== null) {
            $cleaner = new ScopeCleaner($pushedFrameKey);
            if ($isMagicCall || ($thisObj !== null && $contract['classTemplates'] === [])) {
                $cleaner->boundTemplates = TemplateManager::$topCallFrame[$pushedFrameKey] ?? [];
            } else {
                $allTemplates = [...$contract['classTemplates'], ...$contract['templates']];
                $cleaner->boundTemplates = TemplateManager::getBoundTemplates($pushedFrameKey, $thisObj, $allTemplates);
            }

            return $cleaner;
        }

        return null;
    }

    private static function fastInferType(mixed $val): TypeNode
    {
        if (\is_string($val)) {
            return TemplateManager::$stringNode ??= new IdentifierTypeNode('string');
        }
        if (\is_int($val)) {
            return TemplateManager::$intNode ??= new IdentifierTypeNode('int');
        }
        if ($val === null) {
            return new IdentifierTypeNode('null');
        }
        if (\is_bool($val)) {
            return TemplateManager::$boolNode ??= new IdentifierTypeNode('bool');
        }
        if (\is_float($val)) {
            return TemplateManager::$floatNode ??= new IdentifierTypeNode('float');
        }
        if (\is_object($val) && (TemplateManager::$instanceTemplateBindings === null || ! isset(TemplateManager::$instanceTemplateBindings[$val]))) {
            $cls = $val::class;

            return TemplateManager::$classNodeCache[$cls] ??= new IdentifierTypeNode($cls);
        }

        return TemplateManager::inferTypeFromValue($val);
    }

    /**
     * @param array<string, TypeNode> $valTypes
     */
    private static function accumulateInferredSample(mixed $item, int &$valMask, array &$valTypes): void
    {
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

    /**
     * @param array<string, TypeNode> $valTypes
     */
    private static function buildFastValueTypeNode(int $valMask, array $valTypes): TypeNode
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
     * Zero-allocation fast-path entry for 2-parameter final class constructors (e.g. SimpleMapEntry::__construct).
     */
    public static function setupCtor2(string $function, mixed $v0, mixed $v1, object $thisObj): ErrorMessage|ScopeCleaner|null
    {
        if (! self::$isEnabled || ! self::$paramsEnabled) {
            return null;
        }

        $ctorPlan = self::$simpleCtorTemplatePlanCache[$function] ?? null;
        if (
            $ctorPlan !== null
            && $ctorPlan !== false
            && \count($ctorPlan['items']) === 2
            && $thisObj::class === $ctorPlan['class']
            && ! TemplateManager::$hasPendingInstantiations
            && (TemplateManager::$instanceTemplateBindings === null || ! isset(TemplateManager::$instanceTemplateBindings[$thisObj]))
        ) {
            $i0 = $ctorPlan['items'][0];
            $i1 = $ctorPlan['items'][1];
            $m0 = $i0[2];
            $m1 = $i1[2];

            $ok0 = $m0 === 0
                || (\is_string($v0) && ($m0 & 2) !== 0)
                || (\is_int($v0) && ($m0 & 9) !== 0)
                || (\is_object($v0) && ($m0 & 16) !== 0)
                || (\is_bool($v0) && ($m0 & 4) !== 0)
                || (\is_float($v0) && ($m0 & 8) !== 0)
                || ($v0 === null && ($m0 & 32) !== 0)
                || (\is_array($v0) && ($m0 & 64) !== 0);

            if ($ok0 && (
                $m1 === 0
                || (\is_string($v1) && ($m1 & 2) !== 0)
                || (\is_int($v1) && ($m1 & 9) !== 0)
                || (\is_object($v1) && ($m1 & 16) !== 0)
                || (\is_bool($v1) && ($m1 & 4) !== 0)
                || (\is_float($v1) && ($m1 & 8) !== 0)
                || ($v1 === null && ($m1 & 32) !== 0)
                || (\is_array($v1) && ($m1 & 64) !== 0)
            )) {
                $k0Bit = \is_int($v0) ? 0 : (\is_string($v0) ? 1 : -1);
                $k1Bit = \is_string($v1) ? 0 : (\is_int($v1) ? 2 : -1);

                if ($k0Bit >= 0 && $k1Bit >= 0) {
                    $pairKey = $k0Bit | $k1Bit;
                    $bindings = self::$ctorBindingsPool[$function][$pairKey] ??= TemplateManager::getPooledBindings2(
                        $i0[1],
                        $k0Bit === 0
                            ? (TemplateManager::$intNode ??= new IdentifierTypeNode('int'))
                            : (TemplateManager::$stringNode ??= new IdentifierTypeNode('string')),
                        $i1[1],
                        $k1Bit === 0
                            ? (TemplateManager::$stringNode ??= new IdentifierTypeNode('string'))
                            : (TemplateManager::$intNode ??= new IdentifierTypeNode('int'))
                    );
                } else {
                    $bindings = [
                        $i0[1] => \is_string($v0) ? (TemplateManager::$stringNode ??= new IdentifierTypeNode('string'))
                            : (\is_int($v0) ? (TemplateManager::$intNode ??= new IdentifierTypeNode('int')) : TemplateManager::inferTypeFromValue($v0)),
                        $i1[1] => \is_string($v1) ? (TemplateManager::$stringNode ??= new IdentifierTypeNode('string'))
                            : (\is_int($v1) ? (TemplateManager::$intNode ??= new IdentifierTypeNode('int')) : TemplateManager::inferTypeFromValue($v1)),
                    ];
                }

                TemplateManager::$instanceTemplateBindings ??= new \WeakMap();
                TemplateManager::$instanceTemplateBindings[$thisObj] = $bindings;

                return null;
            }
        }

        $pNames = self::$ctor2ParamNamesCache[$function] ??= self::resolveCtor2ParamNames($function);

        return self::setupScope($function, [$pNames[0] => $v0, $pNames[1] => $v1], $thisObj);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function resolveCtor2ParamNames(string $function): array
    {
        [$class, $method] = explode('::', $function, 2);
        $params = (new \ReflectionMethod($class, $method))->getParameters();

        return [$params[0]->getName(), $params[1]->getName()];
    }

    /**
     * @param array{
     *     types: array<string, TypeNode>,
     *     templates: array<string, TemplateTagValueNode>,
     *     classTemplates?: array<string, TemplateTagValueNode>,
     *     return: ?TypeNode
     * } $contract
     *
     * @return ?array{
     *     effective: string,
     *     primaryParam: string,
     *     keyTName: ?string,
     *     valTName: ?string,
     *     needsKey: bool,
     *     needsVal: bool,
     *     keyBoundIsArrayKey: bool,
     *     otherParams: list<array{0: string, 1: int, 2: ?string}>
     * }
     */
    private static function compileSimpleGenericIterablePlan(string $effectiveFunction, array $contract): ?array
    {
        $templates = $contract['templates'];
        $classTemplates = $contract['classTemplates'] ?? [];
        $unshadowedClassTemplates = array_diff_key($classTemplates, $templates);
        if ($unshadowedClassTemplates !== []) {
            foreach ($contract['types'] as $tNode) {
                if (DocblockParser::typeReferencesTemplate($tNode, $unshadowedClassTemplates)) {
                    return null;
                }
            }
        }

        foreach ($templates as $tTag) {
            if ($tTag->default !== null) {
                return null;
            }
            if ($tTag->bound !== null && ! self::boundAcceptsAllArrayKeys($tTag->bound)) {
                return null;
            }
        }

        $primaryParam = null;
        $keyTName = null;
        $valTName = null;

        foreach ($contract['types'] as $pName => $tNode) {
            $foundGeneric = null;
            if ($tNode instanceof GenericTypeNode) {
                $base = strtolower((string) $tNode->type);
                if ($base === 'array' || $base === 'iterable') {
                    $foundGeneric = $tNode;
                } else {
                    return null;
                }
            } elseif ($tNode instanceof UnionTypeNode) {
                foreach ($tNode->types as $member) {
                    if ($member instanceof ArrayShapeNode || $member instanceof ObjectShapeNode || $member instanceof ArrayTypeNode) {
                        return null;
                    }
                    if ($member instanceof CallableTypeNode) {
                        continue;
                    }
                    if ($member instanceof GenericTypeNode) {
                        $mBase = strtolower((string) $member->type);
                        if ($mBase === 'array' || $mBase === 'iterable') {
                            $foundGeneric ??= $member;
                        } else {
                            return null;
                        }
                    }
                }
            }

            if ($foundGeneric !== null) {
                if ($primaryParam !== null) {
                    return null;
                }

                $gtCount = \count($foundGeneric->genericTypes);
                if ($gtCount === 1) {
                    $gt0 = $foundGeneric->genericTypes[0];
                    if (! ($gt0 instanceof IdentifierTypeNode) || ! isset($templates[$gt0->name])) {
                        return null;
                    }
                    $valTName = $gt0->name;
                } elseif ($gtCount === 2) {
                    $gt0 = $foundGeneric->genericTypes[0];
                    $gt1 = $foundGeneric->genericTypes[1];

                    if ($gt0 instanceof IdentifierTypeNode && isset($templates[$gt0->name])) {
                        $keyTName = $gt0->name;
                    } elseif (! ($gt0 instanceof IdentifierTypeNode) || ! \in_array(strtolower($gt0->name), ['array-key', 'mixed'], true)) {
                        return null;
                    }

                    if (! ($gt1 instanceof IdentifierTypeNode) || ! isset($templates[$gt1->name])) {
                        return null;
                    }
                    $valTName = $gt1->name;
                } else {
                    return null;
                }

                $primaryParam = $pName;
            }
        }

        if ($primaryParam === null) {
            return null;
        }

        $otherParams = [];
        $usedElsewhere = [];
        if ($contract['return'] !== null) {
            foreach ($templates as $tName => $_) {
                if (DocblockParser::typeReferencesTemplate($contract['return'], [$tName => true])) {
                    $usedElsewhere[$tName] = true;
                }
            }
        } else {
            foreach ($templates as $tName => $_) {
                $usedElsewhere[$tName] = true;
            }
        }

        foreach ($contract['types'] as $pName => $tNode) {
            if ($pName === $primaryParam) {
                continue;
            }

            if ($tNode instanceof IdentifierTypeNode && isset($templates[$tNode->name])) {
                $btName = $tNode->name;
                if ($btName === $keyTName || $btName === $valTName || $templates[$btName]->bound !== null) {
                    return null;
                }
                $otherParams[] = [$pName, self::PARAM_CHECK_BIND_TEMPLATE, $btName];

                continue;
            }

            if ($tNode instanceof CallableTypeNode) {
                return null;
            }

            if ($tNode instanceof NullableTypeNode) {
                if ($tNode->type instanceof CallableTypeNode) {
                    $otherParams[] = [$pName, self::PARAM_CHECK_REQUIRE_NULL, null];

                    continue;
                }
                if ($tNode->type instanceof IdentifierTypeNode) {
                    $op = match (strtolower($tNode->type->name)) {
                        'int', 'integer' => self::PARAM_CHECK_NULL_OR_INT,
                        'string' => self::PARAM_CHECK_NULL_OR_STRING,
                        'bool', 'boolean' => self::PARAM_CHECK_NULL_OR_BOOL,
                        'closure' => self::PARAM_CHECK_REQUIRE_NULL,
                        default => null,
                    };
                    if ($op === null) {
                        return null;
                    }
                    $otherParams[] = [$pName, $op, null];

                    continue;
                }

                return null;
            }

            if ($tNode instanceof UnionTypeNode) {
                if (\count($tNode->types) === 2) {
                    $t0 = $tNode->types[0];
                    $t1 = $tNode->types[1];
                    if ($t0 instanceof IdentifierTypeNode && $t1 instanceof IdentifierTypeNode) {
                        $n0 = strtolower($t0->name);
                        $n1 = strtolower($t1->name);
                        if (($n0 === 'int' && $n1 === 'float') || ($n0 === 'float' && $n1 === 'int')) {
                            $otherParams[] = [$pName, self::PARAM_CHECK_INT_OR_FLOAT, null];

                            continue;
                        }
                        if ($n1 === 'null' || $n0 === 'null') {
                            $otherName = $n1 === 'null' ? $n0 : $n1;
                            $op = match ($otherName) {
                                'int', 'integer' => self::PARAM_CHECK_NULL_OR_INT,
                                'string' => self::PARAM_CHECK_NULL_OR_STRING,
                                'bool', 'boolean' => self::PARAM_CHECK_NULL_OR_BOOL,
                                'closure' => self::PARAM_CHECK_REQUIRE_NULL,
                                default => null,
                            };
                            if ($op !== null) {
                                $otherParams[] = [$pName, $op, null];

                                continue;
                            }
                        }
                    }
                    if (($t0 instanceof CallableTypeNode && $t1 instanceof IdentifierTypeNode && strtolower($t1->name) === 'null')
                        || ($t1 instanceof CallableTypeNode && $t0 instanceof IdentifierTypeNode && strtolower($t0->name) === 'null')) {
                        $otherParams[] = [$pName, self::PARAM_CHECK_REQUIRE_NULL, null];

                        continue;
                    }
                }

                return null;
            }

            if ($tNode instanceof IdentifierTypeNode) {
                $op = match (strtolower($tNode->name)) {
                    'int', 'integer' => self::PARAM_CHECK_INT,
                    'string' => self::PARAM_CHECK_STRING,
                    'bool', 'boolean' => self::PARAM_CHECK_BOOL,
                    'float', 'double' => self::PARAM_CHECK_FLOAT,
                    'array-key' => self::PARAM_CHECK_ARRAY_KEY,
                    'array' => self::PARAM_CHECK_ARRAY,
                    'mixed' => self::PARAM_CHECK_MIXED,
                    default => null,
                };
                if ($op === null) {
                    return null;
                }
                $otherParams[] = [$pName, $op, null];

                continue;
            }

            return null;
        }

        $keyTag = $keyTName !== null ? $templates[$keyTName] : null;
        $keyBoundIsArrayKey = $keyTag === null
            || $keyTag->bound === null
            || ($keyTag->bound instanceof IdentifierTypeNode && strtolower($keyTag->bound->name) === 'array-key');

        return [
            'effective' => $effectiveFunction,
            'primaryParam' => $primaryParam,
            'keyTName' => $keyTName,
            'valTName' => $valTName,
            'needsKey' => $keyTName !== null && isset($usedElsewhere[$keyTName]),
            'needsVal' => $valTName !== null && isset($usedElsewhere[$valTName]),
            'keyBoundIsArrayKey' => $keyBoundIsArrayKey,
            'otherParams' => $otherParams,
        ];
    }

    /**
     * @param array<string, TypeNode> $types
     * @param array<string, TemplateTagValueNode> $classTemplates
     *
     * @return array{class: string, paramName: string, keyTName: ?string, valTName: ?string, keyBoundIsArrayKey: bool}|null
     */
    private static function compileSimpleCtorIterablePlan(string $className, array $types, array $classTemplates): ?array
    {
        if (\count($types) !== 1) {
            return null;
        }

        foreach ($classTemplates as $tTag) {
            if ($tTag->default !== null && ! TemplateManager::isUnspecializedDefault($tTag)) {
                return null;
            }
            if ($tTag->bound !== null && ! self::boundAcceptsAllArrayKeys($tTag->bound)) {
                return null;
            }
        }

        $paramName = (string) array_key_first($types);
        $tNode = $types[$paramName];

        $foundGeneric = null;
        if ($tNode instanceof GenericTypeNode) {
            $base = strtolower((string) $tNode->type);
            if ($base === 'array' || $base === 'iterable') {
                $foundGeneric = $tNode;
            }
        } elseif ($tNode instanceof UnionTypeNode) {
            foreach ($tNode->types as $member) {
                if ($member instanceof ArrayShapeNode || $member instanceof ObjectShapeNode || $member instanceof ArrayTypeNode) {
                    return null;
                }
                if ($member instanceof CallableTypeNode) {
                    continue;
                }
                if ($member instanceof GenericTypeNode) {
                    $mBase = strtolower((string) $member->type);
                    if ($mBase === 'array' || $mBase === 'iterable') {
                        $foundGeneric ??= $member;
                    } else {
                        return null;
                    }
                }
            }
        }

        if ($foundGeneric === null) {
            return null;
        }

        $keyTName = null;
        $valTName = null;
        $gtCount = \count($foundGeneric->genericTypes);

        if ($gtCount === 1) {
            $gt0 = $foundGeneric->genericTypes[0];
            if (! ($gt0 instanceof IdentifierTypeNode) || ! isset($classTemplates[$gt0->name])) {
                return null;
            }
            $valTName = $gt0->name;
        } elseif ($gtCount === 2) {
            $gt0 = $foundGeneric->genericTypes[0];
            $gt1 = $foundGeneric->genericTypes[1];

            if ($gt0 instanceof IdentifierTypeNode && isset($classTemplates[$gt0->name])) {
                $keyTName = $gt0->name;
            } elseif (! ($gt0 instanceof IdentifierTypeNode) || ! \in_array(strtolower($gt0->name), ['array-key', 'mixed'], true)) {
                return null;
            }

            if (! ($gt1 instanceof IdentifierTypeNode) || ! isset($classTemplates[$gt1->name])) {
                return null;
            }
            $valTName = $gt1->name;
        } else {
            return null;
        }

        if ($keyTName !== null && $keyTName === $valTName) {
            return null;
        }

        $keyTag = $keyTName !== null ? $classTemplates[$keyTName] : null;
        $keyBoundIsArrayKey = $keyTag === null
            || $keyTag->bound === null
            || ($keyTag->bound instanceof IdentifierTypeNode && strtolower($keyTag->bound->name) === 'array-key');

        return [
            'class' => $className,
            'paramName' => $paramName,
            'keyTName' => $keyTName,
            'valTName' => $valTName,
            'keyBoundIsArrayKey' => $keyBoundIsArrayKey,
        ];
    }

    private static function boundAcceptsAllArrayKeys(TypeNode $bound): bool
    {
        if ($bound instanceof IdentifierTypeNode) {
            $lower = strtolower($bound->name);

            return $lower === 'array-key' || $lower === 'mixed' || $lower === 'scalar';
        }

        if ($bound instanceof UnionTypeNode) {
            $hasInt = false;
            $hasString = false;
            foreach ($bound->types as $member) {
                if ($member instanceof IdentifierTypeNode) {
                    $lower = strtolower($member->name);
                    if ($lower === 'int' || $lower === 'integer') {
                        $hasInt = true;
                    } elseif ($lower === 'string') {
                        $hasString = true;
                    } elseif ($lower === 'array-key' || $lower === 'mixed' || $lower === 'scalar') {
                        return true;
                    }
                }
            }

            return $hasInt && $hasString;
        }

        return false;
    }

    /**
     * @param array<string, TypeNode> $types
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, bool> $sensitiveParams
     *
     * @return array{effective: string, paramName: string, templateName: string, otherParams: list<array{0: string, 1: int, 2: TypeNode, 3: bool}>}|null
     */
    private static function compileSimpleClassStringTemplatePlan(
        string $effectiveFunction,
        array $types,
        array $templates,
        array $sensitiveParams
    ): ?array {
        if (\count($templates) !== 1 || $types === []) {
            return null;
        }

        $tName = (string) array_key_first($templates);
        $tTag = $templates[$tName];
        if ($tTag->default !== null && ! TemplateManager::isUnspecializedDefault($tTag)) {
            return null;
        }
        if ($tTag->bound !== null) {
            if (! ($tTag->bound instanceof IdentifierTypeNode)) {
                return null;
            }
            $boundLower = strtolower($tTag->bound->name);
            if ($boundLower !== 'object' && $boundLower !== 'mixed') {
                return null;
            }
        }

        $classStringParamName = null;
        $otherParams = [];

        foreach ($types as $paramName => $typeNode) {
            if (
                $typeNode instanceof GenericTypeNode
                && strtolower((string) $typeNode->type) === 'class-string'
                && \count($typeNode->genericTypes) === 1
                && $typeNode->genericTypes[0] instanceof IdentifierTypeNode
                && $typeNode->genericTypes[0]->name === $tName
            ) {
                if ($classStringParamName !== null) {
                    return null;
                }
                $classStringParamName = $paramName;

                continue;
            }

            if (DocblockParser::typeReferencesTemplate($typeNode, $templates)) {
                return null;
            }

            if (! ($typeNode instanceof IdentifierTypeNode)) {
                return null;
            }

            $checkKind = match (strtolower($typeNode->name)) {
                'bool', 'boolean' => self::PARAM_CHECK_BOOL,
                'int', 'integer' => self::PARAM_CHECK_INT,
                'string' => self::PARAM_CHECK_STRING,
                'float', 'double' => self::PARAM_CHECK_FLOAT,
                'array' => self::PARAM_CHECK_ARRAY,
                'positive-int' => self::PARAM_CHECK_POSITIVE_INT,
                'non-empty-string' => self::PARAM_CHECK_NON_EMPTY_STRING,
                'mixed' => self::PARAM_CHECK_MIXED,
                default => null,
            };

            if ($checkKind === null) {
                return null;
            }

            if ($checkKind !== self::PARAM_CHECK_MIXED) {
                $otherParams[] = [$paramName, $checkKind, $typeNode, $sensitiveParams[$paramName] ?? false];
            }
        }

        if ($classStringParamName === null) {
            return null;
        }

        return [
            'effective' => $effectiveFunction,
            'paramName' => $classStringParamName,
            'templateName' => $tName,
            'otherParams' => $otherParams,
        ];
    }

    /**
     * Compiles a simple constructor parameter-to-template plan when all parameters are distinct bare class templates
     * with no defaults or complex/const bounds. Returns null if the constructor is not eligible.
     *
     * @param array<string, TypeNode> $types
     * @param array<string, TemplateTagValueNode> $classTemplates
     *
     * @return list<array{0: string, 1: string, 2: int}>|null
     */
    private static function compileSimpleCtorTemplatePlanItems(array $types, array $classTemplates, string $effectiveFunction): ?array
    {
        if ($types === []) {
            return null;
        }

        foreach ($classTemplates as $tTag) {
            if ($tTag->default !== null && ! TemplateManager::isUnspecializedDefault($tTag)) {
                return null;
            }
        }

        $seenTemplates = [];
        $items = [];

        foreach ($types as $paramName => $typeNode) {
            if (! ($typeNode instanceof IdentifierTypeNode) || ! isset($classTemplates[$typeNode->name])) {
                return null;
            }

            $tName = $typeNode->name;
            if (isset($seenTemplates[$tName])) {
                return null;
            }
            $seenTemplates[$tName] = true;

            $tTag = $classTemplates[$tName];
            $mask = 0;
            if ($tTag->bound !== null) {
                $boundStr = (string) $tTag->bound;
                if (str_contains($boundStr, 'static') || str_contains($boundStr, '$this')) {
                    return null;
                }
                if (DocblockParser::typeReferencesTemplate($tTag->bound, $classTemplates)) {
                    return null;
                }

                $resolvedBound = SpecialTypeResolver::resolve($tTag->bound, $effectiveFunction, null);
                if (self::typeNodeContainsConst($resolvedBound)) {
                    return null;
                }

                $mask = self::compilePrimitiveBoundMask($resolvedBound);
                if ($mask === 0) {
                    return null;
                }
            }

            $items[] = [$paramName, $tName, $mask];
        }

        return $items;
    }

    private static function typeNodeContainsConst(TypeNode $node): bool
    {
        if ($node instanceof ConstTypeNode) {
            return true;
        }

        if ($node instanceof UnionTypeNode) {
            foreach ($node->types as $member) {
                if (self::typeNodeContainsConst($member)) {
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

    /**
     * @param array{class: ?string, requireObject: bool, function: string, items: list<array{0: string, 1: int, 2: TypeNode, 3: bool, 4: ?string, 5: bool, 6: bool}>} $plan
     * @param array<string, mixed> $vars
     */
    private static function executeSimpleScopePlan(array $plan, array $vars): ?ErrorMessage
    {
        if ($vars === []) {
            return null;
        }

        $effectiveFunc = $plan['function'];

        foreach ($plan['items'] as $item) {
            $paramName = $item[0];

            if (isset($vars[$paramName])) {
                $val = $vars[$paramName];
            } elseif (\array_key_exists($paramName, $vars)) {
                if ($item[5]) {
                    continue;
                }
                $val = null;
            } else {
                continue;
            }

            $ok = match ($item[1]) {
                self::PARAM_CHECK_POSITIVE_INT => \is_int($val) && $val > 0,
                self::PARAM_CHECK_NON_EMPTY_STRING => \is_string($val) && $val !== '',
                self::PARAM_CHECK_INT => \is_int($val),
                self::PARAM_CHECK_STRING => \is_string($val),
                self::PARAM_CHECK_BOOL => \is_bool($val),
                self::PARAM_CHECK_FLOAT => \is_float($val) || \is_int($val),
                self::PARAM_CHECK_OBJECT => \is_object($val),
                self::PARAM_CHECK_CLASS => \is_object($val) && $item[4] !== null && ($val instanceof $item[4]),
                self::PARAM_CHECK_ARRAY_KEY => \is_int($val) || \is_string($val),
                self::PARAM_CHECK_ARRAY => \is_array($val),
                self::PARAM_CHECK_LIST => \is_array($val) && ($val === [] || array_is_list($val)),
                self::PARAM_CHECK_NON_NEGATIVE_INT => \is_int($val) && $val >= 0,
                self::PARAM_CHECK_NEGATIVE_INT => \is_int($val) && $val < 0,
                self::PARAM_CHECK_NON_POSITIVE_INT => \is_int($val) && $val <= 0,
                self::PARAM_CHECK_NON_ZERO_INT => \is_int($val) && $val !== 0,
                self::PARAM_CHECK_MIXED => true,
                self::PARAM_CHECK_NULL => $val === null,
                self::PARAM_CHECK_TRUE => $val === true,
                self::PARAM_CHECK_FALSE => $val === false,
                self::PARAM_CHECK_SCALAR => \is_scalar($val),
                default => false,
            };

            if ($ok) {
                continue;
            }

            $registry = self::$registry ??= new TypeValidatorRegistry();
            if ($item[6]) {
                $prevInvariant = TemplateManager::$forceInvariantBinding;
                TemplateManager::$forceInvariantBinding = true;

                try {
                    $err = $registry->validate($val, $item[2], '', $item[3]);
                } finally {
                    TemplateManager::$forceInvariantBinding = $prevInvariant;
                }
            } else {
                $err = $registry->validate($val, $item[2], '', $item[3]);
            }
            if ($err !== null) {
                $formattedErr = ErrorFactory::createError($effectiveFunc . '(): Argument $' . $paramName . $err->getMessage());

                if (IgnoreManager::isCallerIgnored()) {
                    return null;
                }

                $handled = ViolationCollector::handle($formattedErr, 'parameter', null, function: $effectiveFunc);
                if ($handled instanceof ErrorMessage) {
                    return $handled;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, TypeNode> $types
     * @param array<string, bool> $sensitiveParams
     * @param array<string, true> $byRefInvariantParams
     *
     * @return list<array{0: string, 1: int, 2: TypeNode, 3: bool, 4: ?string, 5: bool, 6: bool}>
     */
    private static function compileSimpleScopePlanItems(array $types, array $sensitiveParams, array $byRefInvariantParams = []): array
    {
        $items = [];
        foreach ($types as $paramName => $typeNode) {
            $isSensitive = $sensitiveParams[$paramName] ?? false;
            if (DocblockParser::findBoundViolation($typeNode) !== null) {
                $items[] = [$paramName, self::PARAM_CHECK_FALLBACK, $typeNode, $isSensitive, null, false, isset($byRefInvariantParams[$paramName])];

                continue;
            }
            $checkKind = self::PARAM_CHECK_FALLBACK;
            $extra = null;
            $allowsNull = false;
            $inner = $typeNode;

            while ($inner instanceof NullableTypeNode) {
                $allowsNull = true;
                $inner = $inner->type;
            }

            if ($inner instanceof UnionTypeNode) {
                $nonNullTypes = [];
                foreach ($inner->types as $member) {
                    if (self::isNullTypeNode($member)) {
                        $allowsNull = true;
                    } elseif ($member instanceof NullableTypeNode) {
                        $allowsNull = true;
                        $nonNullTypes[] = $member->type;
                    } else {
                        $nonNullTypes[] = $member;
                    }
                }

                if ($allowsNull && \count($nonNullTypes) === 1) {
                    $inner = $nonNullTypes[0];
                    while ($inner instanceof NullableTypeNode) {
                        $inner = $inner->type;
                    }
                }
            }

            if ($inner instanceof IdentifierTypeNode) {
                $name = $inner->name;
                $checkKind = match (strtolower($name)) {
                    'int', 'integer' => self::PARAM_CHECK_INT,
                    'string' => self::PARAM_CHECK_STRING,
                    'positive-int' => self::PARAM_CHECK_POSITIVE_INT,
                    'non-empty-string' => self::PARAM_CHECK_NON_EMPTY_STRING,
                    'bool', 'boolean' => self::PARAM_CHECK_BOOL,
                    'float', 'double' => self::PARAM_CHECK_FLOAT,
                    'object' => self::PARAM_CHECK_OBJECT,
                    'array-key' => self::PARAM_CHECK_ARRAY_KEY,
                    'array' => self::PARAM_CHECK_ARRAY,
                    'list' => self::PARAM_CHECK_LIST,
                    'non-negative-int', 'unsigned-int' => self::PARAM_CHECK_NON_NEGATIVE_INT,
                    'negative-int' => self::PARAM_CHECK_NEGATIVE_INT,
                    'non-positive-int' => self::PARAM_CHECK_NON_POSITIVE_INT,
                    'non-zero-int' => self::PARAM_CHECK_NON_ZERO_INT,
                    'mixed' => self::PARAM_CHECK_MIXED,
                    'null' => self::PARAM_CHECK_NULL,
                    'true' => self::PARAM_CHECK_TRUE,
                    'false' => self::PARAM_CHECK_FALSE,
                    'scalar' => self::PARAM_CHECK_SCALAR,
                    default => self::PARAM_CHECK_FALLBACK,
                };

                if ($checkKind === self::PARAM_CHECK_NULL || $checkKind === self::PARAM_CHECK_MIXED) {
                    $allowsNull = true;
                } elseif (
                    $checkKind === self::PARAM_CHECK_FALLBACK
                    && $inner->getAttribute('typephp_recursive_alias') === null
                    && ! SpecialTypeResolver::isBuiltInTypeKeyword($name)
                    && ClassNameValidator::isValid($name)
                ) {
                    $checkKind = self::PARAM_CHECK_CLASS;
                    $extra = $name;
                }
            }

            $items[] = [$paramName, $checkKind, $typeNode, $isSensitive, $extra, $allowsNull, isset($byRefInvariantParams[$paramName])];
        }

        return $items;
    }

    /**
     * @param array<string, TypeNode> $types
     * @param array<string, TemplateTagValueNode> $classTemplates
     *
     * @return list<array{0: string, 1: int, 2: ?string, 3: bool, 4: ?string}>|null
     */
    private static function compileClassTemplateScopePlanItems(array $types, array $classTemplates): ?array
    {
        if ($types === []) {
            return null;
        }

        $items = [];
        foreach ($types as $paramName => $typeNode) {
            $allowsNull = false;
            $inner = $typeNode;
            while ($inner instanceof NullableTypeNode) {
                $allowsNull = true;
                $inner = $inner->type;
            }
            if ($inner instanceof UnionTypeNode && \count($inner->types) === 2) {
                $t0 = $inner->types[0];
                $t1 = $inner->types[1];
                if (self::isNullTypeNode($t0)) {
                    $allowsNull = true;
                    $inner = $t1;
                } elseif (self::isNullTypeNode($t1)) {
                    $allowsNull = true;
                    $inner = $t0;
                }
            }
            if (! ($inner instanceof IdentifierTypeNode)) {
                return null;
            }
            if (isset($classTemplates[$inner->name])) {
                $items[] = [$paramName, self::PARAM_CHECK_FALLBACK, $inner->name, $allowsNull, null];

                continue;
            }
            $name = $inner->name;
            $checkKind = match (strtolower($name)) {
                'int', 'integer' => self::PARAM_CHECK_INT,
                'string' => self::PARAM_CHECK_STRING,
                'bool', 'boolean' => self::PARAM_CHECK_BOOL,
                'float', 'double' => self::PARAM_CHECK_FLOAT,
                'positive-int' => self::PARAM_CHECK_POSITIVE_INT,
                'non-empty-string' => self::PARAM_CHECK_NON_EMPTY_STRING,
                'non-negative-int', 'unsigned-int' => self::PARAM_CHECK_NON_NEGATIVE_INT,
                'array-key' => self::PARAM_CHECK_ARRAY_KEY,
                'array' => self::PARAM_CHECK_ARRAY,
                'object' => self::PARAM_CHECK_OBJECT,
                'mixed' => self::PARAM_CHECK_MIXED,
                default => self::PARAM_CHECK_FALLBACK,
            };
            $extra = null;
            if ($checkKind === self::PARAM_CHECK_FALLBACK) {
                if (
                    $inner->getAttribute('typephp_recursive_alias') === null
                    && ! SpecialTypeResolver::isBuiltInTypeKeyword($name)
                    && ClassNameValidator::isValid($name)
                ) {
                    $checkKind = self::PARAM_CHECK_CLASS;
                    $extra = $name;
                } else {
                    return null;
                }
            } elseif ($checkKind === self::PARAM_CHECK_MIXED) {
                $allowsNull = true;
            }
            $items[] = [$paramName, $checkKind, null, $allowsNull, $extra];
        }

        return $items;
    }

    /**
     * Validates all incoming parameters against the function or method's declared contract.
     *
     * @param array<string, mixed> $vars
     */
    public static function checkParams(string $function, array $vars, object|string|null $thisOrClass = null): ?ErrorMessage
    {
        if (! self::$isEnabled) {
            return null;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);

        if (CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
            return null;
        }

        $err = ParamChecker::checkParams($function, $vars, $thisOrClass, self::getRegistry());

        if ($err !== null) {
            if (IgnoreManager::isCallerIgnored()) {
                return null;
            }

            /** @var ErrorMessage|null $handled */
            $handled = ViolationCollector::handle($err, 'parameter', null, function: $effectiveFunction);

            return $handled;
        }

        return null;
    }

    /**
     * Validates a by-reference parameter's post-condition (@param-out) upon exit.
     *
     * @param array<string, mixed>|null $vars
     */
    public static function checkParamOut(
        string $function,
        string $paramName,
        mixed $value,
        object|string|null $thisOrClass = null,
        ?array $vars = []
    ): ?ErrorMessage {
        if (! self::$isEnabled || ! self::$paramsOutEnabled) {
            return null;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);

        if (CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
            return null;
        }

        $vars = $vars !== null ? $vars : [];

        $res = ParamOutChecker::checkParamOut($function, $paramName, $value, $thisOrClass, self::getRegistry(), $effectiveFunction, $vars);

        if ($res instanceof ErrorMessage) {
            if (IgnoreManager::isCallerIgnored()) {
                return null;
            }

            /** @var ErrorMessage|null $handled */
            $handled = ViolationCollector::handle($res, 'param-out', null, function: $effectiveFunction, target: '$' . $paramName);

            return $handled;
        }

        return null;
    }

    /**
     * Re-types generic template state on $this upon method exit (@self-out, @phpstan-self-out, @psalm-self-out).
     *
     * @param array<int|string, mixed>|null $vars
     */
    public static function checkSelfOut(string $function, object $thisObj, ?array $vars = []): void
    {
        if (! self::$isEnabled || ! self::$selfOutEnabled) {
            return;
        }

        if (isset(SelfOutChecker::$noSelfOutContractCache[$function])) {
            return;
        }

        $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisObj, $thisObj);

        if (isset(SelfOutChecker::$noSelfOutContractCache[$effectiveFunction])) {
            return;
        }

        SelfOutChecker::checkSelfOut($function, $thisObj, $vars ?? [], self::getRegistry(), $effectiveFunction);
    }

    /**
     * Validates a function or method's return value against its declared contract and returns value or ErrorMessage.
     *
     * @param array<string, mixed>|null $vars
     */
    public static function checkReturn(string $function, mixed $value, object|string|null $thisOrClass = null, ?array $vars = []): mixed
    {
        if (! self::$isEnabled || ! self::$returnsEnabled) {
            return $value;
        }

        if (
            \is_object($thisOrClass)
            && $value === $thisOrClass
            && TemplateManager::$instanceTemplateBindings !== null
            && isset(TemplateManager::$instanceTemplateBindings[$thisOrClass])
        ) {
            $reqTemplates = self::$identitySelfReturnCache[$function]
                ?? self::$traitIdentitySelfReturnCache[$function][$thisOrClass::class]
                ?? null;

            if ($reqTemplates !== null) {
                $instBindings = TemplateManager::$instanceTemplateBindings[$thisOrClass];
                $allBound = true;
                foreach ($reqTemplates as $rtName) {
                    if (! isset($instBindings[$rtName])) {
                        $allBound = false;

                        break;
                    }
                }
                if ($allBound) {
                    return $value;
                }
            }
        }

        if (\is_object($thisOrClass) && ($value instanceof $thisOrClass)) {
            if (isset(self::$staticReturnCache[$function]) || isset(self::$traitStaticReturnCache[$function][$thisOrClass::class])) {
                return $value;
            }
        }

        if ($value === null) {
            if (isset(self::$nullableReturnCache[$function])) {
                return null;
            }
            if (\is_object($thisOrClass) && isset(self::$traitNullableReturnCache[$function][$thisOrClass::class])) {
                return null;
            }
        }

        if (\is_object($thisOrClass) && isset(self::$traitReturnPlanCache[$function][$thisOrClass::class])) {
            $tPlan = self::$traitReturnPlanCache[$function][$thisOrClass::class];

            return self::executeSimpleReturnPlan($tPlan['function'], $tPlan['type'], $value, $tPlan['op'], $tPlan['extra']);
        }

        $retPlan = self::$simpleReturnPlanCache[$function] ?? null;
        if (
            $retPlan !== null
            && ($retPlan['class'] === null
                ? $thisOrClass === null
                : (\is_object($thisOrClass) ? $thisOrClass::class === $retPlan['class'] : $thisOrClass === $retPlan['class']))
        ) {
            return self::executeSimpleReturnPlan($function, $retPlan['type'], $value, $retPlan['op'], $retPlan['extra']);
        }

        if (\is_object($thisOrClass)) {
            $genPlan = self::$genericReturnPlanCache[$function] ?? null;
            $gEntry = ($genPlan !== null && $thisOrClass::class === $genPlan['class'])
                ? $genPlan
                : (self::$traitGenericReturnPlanCache[$function][$thisOrClass::class] ?? null);
            if ($gEntry !== null) {
                if ($value === null) {
                    if ($gEntry['nullable']) {
                        return null;
                    }
                    if ($gEntry['condParam'] !== null && isset($vars[$gEntry['condParam']]) && $vars[$gEntry['condParam']] === false) {
                        return null;
                    }
                } else {
                    $boundType = TemplateManager::getInstanceBoundTypeFast($thisOrClass, $gEntry['templateName']);
                    if ($boundType instanceof IdentifierTypeNode) {
                        $tName = $boundType->name;
                        if (
                            ($tName === 'int' && \is_int($value))
                            || ($tName === 'string' && \is_string($value))
                            || ($tName === 'bool' && \is_bool($value))
                            || ($tName === 'float' && (\is_float($value) || \is_int($value)))
                            || ($tName === 'array' && \is_array($value))
                            || (\is_object($value) && ($value instanceof $tName) && ! ($value instanceof Traversable))
                            || $tName === 'mixed'
                        ) {
                            return $value;
                        }
                    }
                }
            }

            if (\is_object($value) && TemplateManager::$instanceTemplateBindings !== null) {
                $goPlan = self::$genericObjectReturnPlanCache[$function] ?? null;
                $goEntry = ($goPlan !== null && $thisOrClass::class === $goPlan['class'])
                    ? $goPlan
                    : (self::$traitGenericObjectReturnPlanCache[$function][$thisOrClass::class] ?? null);
                if (
                    $goEntry !== null
                    && ($value instanceof $goEntry['targetClass'])
                    && ($thisB = TemplateManager::$instanceTemplateBindings[$thisOrClass] ?? null) !== null
                    && ($valB = TemplateManager::$instanceTemplateBindings[$value] ?? null) !== null
                    && (TemplateManager::$fallbackBoundTemplates === null || (! isset(TemplateManager::$fallbackBoundTemplates[$value]) && ! isset(TemplateManager::$fallbackBoundTemplates[$thisOrClass])))
                ) {
                    $allMatched = true;
                    foreach ($goEntry['mappings'] as [$targetT, $sourceOrConcrete, $isTemplate]) {
                        $vb = $valB[$targetT] ?? null;
                        if ($vb === null) {
                            $allMatched = false;

                            break;
                        }
                        if ($isTemplate) {
                            $tb = $thisB[$sourceOrConcrete] ?? null;
                            if ($tb === null) {
                                $allMatched = false;

                                break;
                            }
                            if ($vb !== $tb && ! ($vb instanceof IdentifierTypeNode && $tb instanceof IdentifierTypeNode && $vb->name === $tb->name)) {
                                $allMatched = false;

                                break;
                            }
                        } elseif (! ($vb instanceof IdentifierTypeNode) || $vb->name !== $sourceOrConcrete) {
                            $allMatched = false;

                            break;
                        }
                    }
                    if ($allMatched) {
                        TemplateManager::ensurePropagatedFast($value, $valB);

                        return $value;
                    }
                }
            }
        }

        $retClassKey = \is_object($thisOrClass) ? $thisOrClass::class : (\is_string($thisOrClass) ? $thisOrClass : '');

        if (\is_object($value) && TemplateManager::$instanceTemplateBindings !== null) {
            $mgoPlan = self::$methodGenericObjectReturnPlanCache[$function][$retClassKey] ?? null;
            if (
                $mgoPlan !== null
                && $mgoPlan !== false
                && ($value instanceof $mgoPlan['targetClass'])
                && ($valB = TemplateManager::$instanceTemplateBindings[$value] ?? null) !== null
                && ($frame = TemplateManager::$topCallFrame[$mgoPlan['effective']] ?? null) !== null
                && (! isset(TemplateManager::$fallbackBoundClasses[$value::class]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$value]))
            ) {
                $allMatched = true;
                foreach ($mgoPlan['mappings'] as [$targetT, $sourceOrConcrete, $isTemplate]) {
                    $vb = $valB[$targetT] ?? null;
                    if ($vb === null) {
                        $allMatched = false;

                        break;
                    }
                    if ($isTemplate) {
                        $fb = $frame[$sourceOrConcrete] ?? null;
                        if ($fb === null) {
                            $allMatched = false;

                            break;
                        }
                        if ($vb !== $fb && ! ($vb instanceof IdentifierTypeNode && $fb instanceof IdentifierTypeNode && $vb->name === $fb->name)) {
                            $allMatched = false;

                            break;
                        }
                    } elseif (! ($vb instanceof IdentifierTypeNode) || $vb->name !== $sourceOrConcrete) {
                        $allMatched = false;

                        break;
                    }
                }
                if ($allMatched) {
                    TemplateManager::ensurePropagatedFast($value, $valB);

                    return $value;
                }
            }
        }

        if (\is_object($thisOrClass) && \is_array($value)) {
            $gcPlan = self::$genericCollectionReturnPlanCache[$function][$thisOrClass::class] ?? null;
            if ($gcPlan !== null && $gcPlan !== false) {
                if ($value === []) {
                    return $value;
                }
                if (! $gcPlan['isList'] || array_is_list($value)) {
                    $boundType = TemplateManager::getInstanceBoundTypeFast($thisOrClass, $gcPlan['templateName']);
                    if ($boundType instanceof IdentifierTypeNode && self::fastCheckArrayOfIdentifier($value, $boundType)) {
                        return $value;
                    }
                }
            }
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $effectiveFunction = $thisOrClass === null
            ? $function
            : ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);

        if (
            $thisObj !== null
            && $value === $thisObj
            && TemplateManager::$instanceTemplateBindings !== null
            && isset(TemplateManager::$instanceTemplateBindings[$thisObj])
            && isset(self::$identitySelfReturnCache[$effectiveFunction])
        ) {
            $instBindings = TemplateManager::$instanceTemplateBindings[$thisObj];
            $allBound = true;
            foreach (self::$identitySelfReturnCache[$effectiveFunction] as $rtName) {
                if (! isset($instBindings[$rtName])) {
                    $allBound = false;

                    break;
                }
            }
            if ($allBound) {
                return $value;
            }
        }

        if ($value === null && isset(self::$nullableReturnCache[$effectiveFunction])) {
            return null;
        }

        if (isset(self::$simpleReturnPlanCache[$effectiveFunction])) {
            $effPlan = self::$simpleReturnPlanCache[$effectiveFunction];

            return self::executeSimpleReturnPlan($effectiveFunction, $effPlan['type'], $value, $effPlan['op'], $effPlan['extra']);
        }

        if (! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
            if (! \is_object($value) || DocblockParser::parseClassTemplates($value::class) === []) {
                return $value;
            }

            $contract = DocblockParser::parse($effectiveFunction);
            if ($contract['return'] === null) {
                return $value;
            }

            ReturnChecker::checkReturn(
                $function,
                $value,
                $thisOrClass,
                $vars ?? [],
                self::$registry ??= new TypeValidatorRegistry(),
                static fn (string $f, string $p, mixed $v): mixed => $v,
                $effectiveFunction,
                $contract
            );

            return $value;
        }

        $functionKind = ParamChecker::$functionKindCache[$effectiveFunction] ??= ParamChecker::detectFunctionKind($effectiveFunction);
        $isDynamicDispatch = ($functionKind >= ParamChecker::KIND_MAGIC_CALL);

        if (! $isDynamicDispatch && isset(ReturnChecker::$noReturnContractCache[$effectiveFunction])) {
            return $value;
        }

        $contract = DocblockParser::parse($effectiveFunction);
        $declaringClass = str_contains($effectiveFunction, '::')
            ? explode('::', $effectiveFunction, 2)[0]
            : (DocblockParser::isClosureKey($effectiveFunction)
                ? (\is_object($thisOrClass) ? $thisOrClass::class : (\is_string($thisOrClass) ? $thisOrClass : null))
                : null);
        $returnTypeNode = $contract['return'];

        if (! $isDynamicDispatch && $returnTypeNode === null) {
            ReturnChecker::$noReturnContractCache[$effectiveFunction] = true;

            return $value;
        }

        if (! $isDynamicDispatch && ($contract['returnAllowsNull'] ?? false) && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])) {
            self::$nullableReturnCache[$effectiveFunction] = true;
            if ($function === $effectiveFunction) {
                self::$nullableReturnCache[$function] = true;
            } elseif ($thisObj !== null && HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                self::$traitNullableReturnCache[$function][$thisObj::class] = true;
            }

            if ($value === null) {
                return null;
            }
        }

        if (! $isDynamicDispatch && ($contract['returnUnconstrained'] ?? false)) {
            ReturnChecker::$noReturnContractCache[$effectiveFunction] = true;
            $unconstrainedPlan = [
                'class' => $declaringClass,
                'type' => false,
                'op' => self::PARAM_CHECK_MIXED,
                'extra' => null,
            ];
            self::$simpleReturnPlanCache[$effectiveFunction] = $unconstrainedPlan;
            if ($function === $effectiveFunction) {
                self::$simpleReturnPlanCache[$function] = $unconstrainedPlan;
            } elseif ($thisObj !== null && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                self::$traitReturnPlanCache[$function][$thisObj::class] = [
                    'function' => $effectiveFunction,
                    'type' => false,
                    'op' => self::PARAM_CHECK_MIXED,
                    'extra' => null,
                ];
            }

            return $value;
        }

        $registry = self::$registry ??= new TypeValidatorRegistry();

        if (
            ! $isDynamicDispatch
            && $returnTypeNode !== null
            && ! ($contract['returnUsesGenerics'] ?? true)
            && \count($contract['aliases']) === 0
            && ! ($contract['returnHasConditional'] ?? true)
            && ! $contract['returnIsDynamic']
            && ! ($returnTypeNode instanceof CallableTypeNode)
        ) {
            $resolvedType = ReturnChecker::$resolvedStaticReturnCache[$effectiveFunction]
                ??= SpecialTypeResolver::resolve($returnTypeNode, $effectiveFunction, null);

            if ($resolvedType instanceof IdentifierTypeNode) {
                $lowerName = strtolower($resolvedType->name);
                if ($lowerName === 'mixed') {
                    ReturnChecker::$noReturnContractCache[$effectiveFunction] = true;
                    $unconstrainedPlan = [
                        'class' => $declaringClass,
                        'type' => false,
                        'op' => self::PARAM_CHECK_MIXED,
                        'extra' => null,
                    ];
                    self::$simpleReturnPlanCache[$effectiveFunction] = $unconstrainedPlan;
                    if ($function === $effectiveFunction) {
                        self::$simpleReturnPlanCache[$function] = $unconstrainedPlan;
                    } elseif ($thisObj !== null && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                        self::$traitReturnPlanCache[$function][$thisObj::class] = [
                            'function' => $effectiveFunction,
                            'type' => false,
                            'op' => self::PARAM_CHECK_MIXED,
                            'extra' => null,
                        ];
                    }

                    return $value;
                }
            }

            $isTraversableIterable = IterableWrapper::containsTraversableIterable($resolvedType);

            if (! $isTraversableIterable && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])) {
                [$op, $extra] = self::compileSimpleReturnOp($resolvedType);
                $compiledPlan = [
                    'class' => $declaringClass,
                    'type' => $resolvedType,
                    'op' => $op,
                    'extra' => $extra,
                ];
                self::$simpleReturnPlanCache[$effectiveFunction] = $compiledPlan;
                if ($function === $effectiveFunction) {
                    self::$simpleReturnPlanCache[$function] = $compiledPlan;
                } elseif ($thisObj !== null && HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                    self::$traitReturnPlanCache[$function][$thisObj::class] = [
                        'function' => $effectiveFunction,
                        'type' => $resolvedType,
                        'op' => $op,
                        'extra' => $extra,
                    ];
                }
            }

            $err = $registry->validate($value, $resolvedType, 'Return value');
            if ($err !== null) {
                if (IgnoreManager::isCallerIgnored()) {
                    return $value;
                }

                $formattedErr = ErrorFactory::createError($effectiveFunction . '(): ' . $err->getMessage());

                return ViolationCollector::handle($formattedErr, 'return', $value, function: $effectiveFunction, target: 'return');
            }

            if ($isTraversableIterable && $value instanceof Traversable) {
                return self::wrapIterable($effectiveFunction, 'return', $value, $thisObj, $resolvedType);
            }

            return $value;
        }

        if (
            ! $isDynamicDispatch
            && $thisObj !== null
            && $returnTypeNode instanceof IdentifierTypeNode
            && strtolower($returnTypeNode->name) === 'static'
            && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
        ) {
            if ($function === $effectiveFunction) {
                self::$staticReturnCache[$function] = true;
            } elseif (HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                self::$traitStaticReturnCache[$function][$thisObj::class] = true;
            }
            if ($value instanceof $thisObj) {
                return $value;
            }
        }

        if (
            ! $isDynamicDispatch
            && $thisObj !== null
            && $declaringClass !== null
            && $returnTypeNode !== null
            && ! isset(self::$genericReturnCheckedCache[$effectiveFunction])
            && ! ($contract['returnUsesMethodTemplates'] ?? false)
            && $contract['classTemplates'] !== []
            && \count($contract['aliases']) === 0
            && ! $contract['returnIsDynamic']
            && ! ($contract['returnIsThis'] ?? false)
            && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
        ) {
            self::$genericReturnCheckedCache[$effectiveFunction] = true;
            $compiledGenRet = self::compileGenericClassTemplateReturn($returnTypeNode, $contract['classTemplates']);
            if ($compiledGenRet !== null) {
                if ($function === $effectiveFunction) {
                    self::$genericReturnPlanCache[$function] = ['class' => $declaringClass, ...$compiledGenRet];
                } elseif (HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                    self::$traitGenericReturnPlanCache[$function][$thisObj::class] = $compiledGenRet;
                }
            } elseif ($returnTypeNode instanceof GenericTypeNode && ! ($contract['returnHasConditional'] ?? true)) {
                $compiledGoRet = self::compileGenericObjectReturnPlan($returnTypeNode, $contract['classTemplates']);
                if ($compiledGoRet !== null) {
                    if ($function === $effectiveFunction) {
                        self::$genericObjectReturnPlanCache[$function] = ['class' => $declaringClass, ...$compiledGoRet];
                    } elseif (HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                        self::$traitGenericObjectReturnPlanCache[$function][$thisObj::class] = $compiledGoRet;
                    }
                } elseif (! isset(self::$genericCollectionReturnPlanCache[$function][$thisObj::class])) {
                    $compiledGc = self::compileGenericCollectionReturnPlan($returnTypeNode, $contract['classTemplates']);
                    self::$genericCollectionReturnPlanCache[$function][$thisObj::class] = $compiledGc ?? false;
                }
            }
        }

        if (
            ! $isDynamicDispatch
            && $returnTypeNode instanceof GenericTypeNode
            && ($contract['returnUsesMethodTemplates'] ?? false)
            && \count($contract['aliases']) === 0
            && ! ($contract['returnHasConditional'] ?? true)
            && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
            && ($thisObj === null || HierarchyResolver::getTraitAliases($thisObj::class) === [])
        ) {
            if (! isset(self::$methodGenericObjectReturnPlanCache[$function][$retClassKey])) {
                $compiledMgo = self::compileMethodGenericObjectReturnPlan(
                    $effectiveFunction,
                    $returnTypeNode,
                    $declaringClass,
                    $contract['templates']
                );
                self::$methodGenericObjectReturnPlanCache[$function][$retClassKey] = $compiledMgo ?? false;
            }
        }

        if (
            ! $isDynamicDispatch
            && $thisObj !== null
            && $declaringClass !== null
            && ! isset(self::$identitySelfReturnCheckedCache[$effectiveFunction])
            && ($returnTypeNode instanceof GenericTypeNode || $returnTypeNode instanceof \PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode)
            && ! ($contract['returnUsesMethodTemplates'] ?? false)
            && $contract['classTemplates'] !== []
            && \count($contract['aliases']) === 0
            && ! ($contract['returnHasConditional'] ?? true)
            && ! ($contract['returnIsThis'] ?? false)
            && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction])
        ) {
            self::$identitySelfReturnCheckedCache[$effectiveFunction] = true;
            $identityTemplateNames = self::resolveIdentitySelfGenericReturnTemplates($returnTypeNode, $declaringClass, $thisObj, $contract['classTemplates']);
            if ($identityTemplateNames !== null) {
                self::$identitySelfReturnCache[$effectiveFunction] = $identityTemplateNames;
                if ($function === $effectiveFunction) {
                    self::$identitySelfReturnCache[$function] = $identityTemplateNames;
                } elseif (HierarchyResolver::getTraitAliases($thisObj::class) === []) {
                    self::$traitIdentitySelfReturnCache[$function][$thisObj::class] = $identityTemplateNames;
                }

                if (
                    $value === $thisObj
                    && TemplateManager::$instanceTemplateBindings !== null
                    && isset(TemplateManager::$instanceTemplateBindings[$thisObj])
                ) {
                    $instBindings = TemplateManager::$instanceTemplateBindings[$thisObj];
                    $allBound = true;
                    foreach ($identityTemplateNames as $rtName) {
                        if (! isset($instBindings[$rtName])) {
                            $allBound = false;

                            break;
                        }
                    }
                    if ($allBound) {
                        return $value;
                    }
                }
            }
        }

        $vars = $vars !== null ? $vars : [];

        $res = ReturnChecker::checkReturn(
            $function,
            $value,
            $thisOrClass,
            $vars,
            $registry,
            [self::class, 'wrapIterable'],
            $effectiveFunction,
            $contract
        );

        if ($res instanceof ErrorMessage) {
            if (IgnoreManager::isCallerIgnored()) {
                return $value;
            }

            return ViolationCollector::handle($res, 'return', $value, function: $effectiveFunction, target: 'return');
        }

        return $res;
    }

    /**
     * Checks whether a GenericTypeNode (or IntersectionTypeNode containing one) return contract
     * is an exact identity self-return (e.g. `@return self<T>`, `@return MutableMap<K,V>`,
     * `@return MutableTrackedMap<K,V>&TrackedResult`), returning the required bound template names or null.
     *
     * @param array<string, TemplateTagValueNode> $classTemplates
     *
     * @return list<string>|null
     */
    private static function resolveIdentitySelfGenericReturnTemplates(
        TypeNode $returnTypeNode,
        string $declaringClass,
        object $thisObj,
        array $classTemplates
    ): ?array {
        if ($classTemplates === []) {
            return null;
        }

        $runtimeClass = $thisObj::class;
        $genericNode = null;

        if ($returnTypeNode instanceof GenericTypeNode) {
            $genericNode = $returnTypeNode;
        } elseif ($returnTypeNode instanceof \PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode) {
            foreach ($returnTypeNode->types as $member) {
                if ($member instanceof GenericTypeNode) {
                    if ($genericNode !== null) {
                        return null;
                    }
                    $genericNode = $member;
                } elseif ($member instanceof IdentifierTypeNode) {
                    $mName = ltrim($member->name, '\\');
                    if (! ClassNameValidator::isValid($mName) || ! is_a($runtimeClass, $mName, true)) {
                        return null;
                    }
                } else {
                    return null;
                }
            }
        }

        if ($genericNode === null) {
            return null;
        }

        $baseName = ltrim((string) $genericNode->type, '\\');
        $baseLower = strtolower($baseName);

        if ($baseLower === 'self' || $baseLower === 'static' || $baseLower === '$this') {
            $targetClass = ($baseLower === 'self') ? $declaringClass : $runtimeClass;
        } elseif ($baseName === $declaringClass || $baseName === $runtimeClass) {
            $targetClass = $baseName;
        } elseif (ClassNameValidator::isValid($baseName) && is_a($runtimeClass, $baseName, true)) {
            $targetClass = $baseName;
        } else {
            return null;
        }

        $targetNames = TemplateManager::getDeclaredClassTemplateNames($targetClass);
        if ($targetNames === []) {
            $targetNames = array_keys($classTemplates);
        }

        if (\count($genericNode->genericTypes) !== \count($targetNames)) {
            return null;
        }

        foreach ($targetNames as $idx => $tName) {
            $gt = $genericNode->genericTypes[$idx] ?? null;
            if (! ($gt instanceof IdentifierTypeNode) || $gt->name !== $tName || ! isset($classTemplates[$tName])) {
                return null;
            }

            $variance = $genericNode->variances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;
            if ($variance === GenericTypeNode::VARIANCE_CONTRAVARIANT) {
                return null;
            }
        }

        return $targetNames;
    }

    /**
     * Extracts bare class template (E), nullable (E|null), or boolean conditional ($flag is true ? E : E|null).
     *
     * @param array<string, TemplateTagValueNode> $classTemplates
     *
     * @return array{templateName: string, nullable: bool, condParam: ?string}|null
     */
    private static function compileGenericClassTemplateReturn(TypeNode $node, array $classTemplates): ?array
    {
        if ($node instanceof IdentifierTypeNode && isset($classTemplates[$node->name])) {
            return ['templateName' => $node->name, 'nullable' => false, 'condParam' => null];
        }

        $nullableT = self::extractNullableClassTemplateName($node, $classTemplates);
        if ($nullableT !== null) {
            return ['templateName' => $nullableT, 'nullable' => true, 'condParam' => null];
        }

        if (
            $node instanceof ConditionalTypeForParameterNode
            && ! $node->negated
            && (
                ($node->targetType instanceof IdentifierTypeNode && strtolower($node->targetType->name) === 'true')
                || ($node->targetType instanceof ConstTypeNode && $node->targetType->constExpr instanceof ConstExprTrueNode)
            )
            && $node->if instanceof IdentifierTypeNode
            && isset($classTemplates[$node->if->name])
            && self::extractNullableClassTemplateName($node->else, $classTemplates) === $node->if->name
        ) {
            return [
                'templateName' => $node->if->name,
                'nullable' => false,
                'condParam' => ltrim($node->parameterName, '$'),
            ];
        }

        return null;
    }

    /**
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    private static function extractNullableClassTemplateName(TypeNode $node, array $classTemplates): ?string
    {
        if ($node instanceof NullableTypeNode && $node->type instanceof IdentifierTypeNode && isset($classTemplates[$node->type->name])) {
            return $node->type->name;
        }

        if ($node instanceof UnionTypeNode && \count($node->types) === 2) {
            $t0 = $node->types[0];
            $t1 = $node->types[1];
            if (self::isNullTypeNode($t0) && $t1 instanceof IdentifierTypeNode && isset($classTemplates[$t1->name])) {
                return $t1->name;
            }
            if (self::isNullTypeNode($t1) && $t0 instanceof IdentifierTypeNode && isset($classTemplates[$t0->name])) {
                return $t0->name;
            }
        }

        return null;
    }

    /**
     * @param array<string, TemplateTagValueNode> $classTemplates
     *
     * @return array{targetClass: string, mappings: list<array{0: string, 1: string, 2: bool}>}|null
     */
    private static function compileGenericObjectReturnPlan(GenericTypeNode $node, array $classTemplates): ?array
    {
        $targetClass = ltrim((string) $node->type, '\\');
        $lowerBase = strtolower($targetClass);
        if (
            isset(ReturnChecker::GENERIC_ITERABLES[$lowerBase])
            || SpecialTypeResolver::isBuiltInTypeKeyword($targetClass)
            || ! ClassNameValidator::isValid($targetClass)
        ) {
            return null;
        }

        $targetNames = TemplateManager::getDeclaredClassTemplateNames($targetClass);
        if ($targetNames === [] || \count($targetNames) !== \count($node->genericTypes)) {
            return null;
        }

        $mappings = [];
        foreach ($targetNames as $idx => $targetT) {
            $variance = $node->variances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;
            if ($variance === GenericTypeNode::VARIANCE_CONTRAVARIANT) {
                return null;
            }

            $gt = $node->genericTypes[$idx];
            if (! ($gt instanceof IdentifierTypeNode)) {
                return null;
            }

            if (isset($classTemplates[$gt->name])) {
                $mappings[] = [$targetT, $gt->name, true];
            } elseif (strtolower($gt->name) !== 'mixed' && $gt->name !== '*') {
                $mappings[] = [$targetT, $gt->name, false];
            } else {
                return null;
            }
        }

        return ['targetClass' => $targetClass, 'mappings' => $mappings];
    }

    /**
     * @param array<string, TemplateTagValueNode> $methodTemplates
     *
     * @return array{effective: string, targetClass: string, mappings: list<array{0: string, 1: string, 2: bool}>}|null
     */
    private static function compileMethodGenericObjectReturnPlan(
        string $effectiveFunction,
        GenericTypeNode $node,
        ?string $declaringClass,
        array $methodTemplates
    ): ?array {
        $rawTarget = ltrim((string) $node->type, '\\');
        $lowerBase = strtolower($rawTarget);

        if ($lowerBase === 'self' || $lowerBase === 'static') {
            if ($declaringClass === null) {
                return null;
            }
            $targetClass = $declaringClass;
        } elseif (
            isset(ReturnChecker::GENERIC_ITERABLES[$lowerBase])
            || SpecialTypeResolver::isBuiltInTypeKeyword($rawTarget)
            || ! ClassNameValidator::isValid($rawTarget)
        ) {
            return null;
        } else {
            $targetClass = $rawTarget;
        }

        $targetNames = TemplateManager::getDeclaredClassTemplateNames($targetClass);
        if ($targetNames === [] || \count($targetNames) !== \count($node->genericTypes)) {
            return null;
        }

        $mappings = [];
        foreach ($targetNames as $idx => $targetT) {
            $variance = $node->variances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;
            if ($variance === GenericTypeNode::VARIANCE_CONTRAVARIANT) {
                return null;
            }

            $gt = $node->genericTypes[$idx];
            if (! ($gt instanceof IdentifierTypeNode)) {
                return null;
            }

            if (isset($methodTemplates[$gt->name])) {
                $mappings[] = [$targetT, $gt->name, true];
            } elseif (strtolower($gt->name) !== 'mixed' && $gt->name !== '*') {
                $mappings[] = [$targetT, $gt->name, false];
            } else {
                return null;
            }
        }

        return [
            'effective' => $effectiveFunction,
            'targetClass' => $targetClass,
            'mappings' => $mappings,
        ];
    }

    /**
     * @param array<string, TemplateTagValueNode> $classTemplates
     *
     * @return array{templateName: string, isList: bool}|null
     */
    private static function compileGenericCollectionReturnPlan(GenericTypeNode $node, array $classTemplates): ?array
    {
        $base = strtolower((string) $node->type);
        $count = \count($node->genericTypes);

        if ($base === 'list' && $count === 1) {
            $gt = $node->genericTypes[0];
            if ($gt instanceof IdentifierTypeNode && isset($classTemplates[$gt->name])) {
                return ['templateName' => $gt->name, 'isList' => true];
            }
        } elseif ($base === 'array') {
            if ($count === 1) {
                $gt = $node->genericTypes[0];
                if ($gt instanceof IdentifierTypeNode && isset($classTemplates[$gt->name])) {
                    return ['templateName' => $gt->name, 'isList' => false];
                }
            } elseif ($count === 2) {
                $k = $node->genericTypes[0];
                $v = $node->genericTypes[1];
                $kIsArrayKey = ($k instanceof IdentifierTypeNode && \in_array(strtolower($k->name), ['array-key', 'mixed'], true))
                    || ($k instanceof UnionTypeNode && \count($k->types) === 2
                        && $k->types[0] instanceof IdentifierTypeNode && $k->types[1] instanceof IdentifierTypeNode
                        && \in_array(strtolower($k->types[0]->name), ['int', 'integer', 'string'], true)
                        && \in_array(strtolower($k->types[1]->name), ['int', 'integer', 'string'], true));

                if ($kIsArrayKey && $v instanceof IdentifierTypeNode && isset($classTemplates[$v->name])) {
                    return ['templateName' => $v->name, 'isList' => false];
                }
            }
        }

        return null;
    }

    /**
     * @param non-empty-array<mixed> $items
     */
    private static function fastCheckArrayOfIdentifier(array $items, IdentifierTypeNode $typeNode): bool
    {
        $name = $typeNode->name;
        if ($name === 'mixed') {
            return true;
        }

        $count = \count($items);
        $values = $items;

        if ($count > Config::HYBRID_SAMPLE_THRESHOLD && self::$arrayValidationHybrid) {
            if (array_is_list($items)) {
                $values = [$items[0], $items[$count - 1], $items[mt_rand(1, $count - 2)], $items[mt_rand(1, $count - 2)], $items[mt_rand(1, $count - 2)]];
            } else {
                $values = [];
                $seen = 0;
                foreach ($items as $v) {
                    $values[] = $v;
                    if (++$seen >= 4) {
                        break;
                    }
                }
                $lastK = array_key_last($items);
                if ($lastK !== null) {
                    $values[] = $items[$lastK];
                }
            }
        }

        if ($name === 'string') {
            foreach ($values as $v) {
                if (! \is_string($v)) {
                    return false;
                }
            }

            return true;
        }

        if ($name === 'int') {
            foreach ($values as $v) {
                if (! \is_int($v)) {
                    return false;
                }
            }

            return true;
        }

        if ($name === 'bool') {
            foreach ($values as $v) {
                if (! \is_bool($v)) {
                    return false;
                }
            }

            return true;
        }

        if ($name === 'float') {
            foreach ($values as $v) {
                if (! \is_float($v) && ! \is_int($v)) {
                    return false;
                }
            }

            return true;
        }

        if ($name === 'object') {
            foreach ($values as $v) {
                if (! \is_object($v)) {
                    return false;
                }
            }

            return true;
        }

        if ($typeNode->getAttribute('typephp_recursive_alias') === null && (class_exists($name, false) || interface_exists($name, false))) {
            foreach ($values as $v) {
                if (! ($v instanceof $name)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    private static function executeSimpleReturnPlan(
        string $function,
        TypeNode|false $resolvedType,
        mixed $value,
        int $op = self::PARAM_CHECK_FALLBACK,
        ?string $extra = null
    ): mixed {
        if ($resolvedType === false || $op === self::PARAM_CHECK_MIXED) {
            return $value;
        }

        $ok = match ($op) {
            self::PARAM_CHECK_INT => \is_int($value),
            self::PARAM_CHECK_STRING => \is_string($value),
            self::PARAM_CHECK_BOOL => \is_bool($value),
            self::PARAM_CHECK_FLOAT => \is_float($value) || \is_int($value),
            self::PARAM_CHECK_ARRAY => \is_array($value),
            self::PARAM_CHECK_OBJECT => \is_object($value),
            self::PARAM_CHECK_CLASS => \is_object($value) && $extra !== null && ($value instanceof $extra),
            self::PARAM_CHECK_POSITIVE_INT => \is_int($value) && $value > 0,
            self::PARAM_CHECK_NON_EMPTY_STRING => \is_string($value) && $value !== '',
            self::PARAM_CHECK_ARRAY_KEY => \is_int($value) || \is_string($value),
            self::PARAM_CHECK_LIST => \is_array($value) && ($value === [] || array_is_list($value)),
            self::PARAM_CHECK_NON_NEGATIVE_INT => \is_int($value) && $value >= 0,
            self::PARAM_CHECK_NEGATIVE_INT => \is_int($value) && $value < 0,
            self::PARAM_CHECK_NON_POSITIVE_INT => \is_int($value) && $value <= 0,
            self::PARAM_CHECK_NON_ZERO_INT => \is_int($value) && $value !== 0,
            self::PARAM_CHECK_NULL => $value === null,
            self::PARAM_CHECK_TRUE => $value === true,
            self::PARAM_CHECK_FALSE => $value === false,
            self::PARAM_CHECK_SCALAR => \is_scalar($value),
            self::PARAM_CHECK_NULL_OR_INT => $value === null || \is_int($value),
            self::PARAM_CHECK_NULL_OR_STRING => $value === null || \is_string($value),
            self::PARAM_CHECK_NULL_OR_BOOL => $value === null || \is_bool($value),
            default => false,
        };

        if ($ok) {
            return $value;
        }

        $registry = self::$registry ??= new TypeValidatorRegistry();
        $err = $registry->validate($value, $resolvedType, 'Return value');
        if ($err !== null) {
            if (IgnoreManager::isCallerIgnored()) {
                return $value;
            }

            $formattedErr = ErrorFactory::createError($function . '(): ' . $err->getMessage());

            return ViolationCollector::handle($formattedErr, 'return', $value, function: $function, target: 'return');
        }

        return $value;
    }

    /**
     * @return array{0: int, 1: ?string}
     */
    private static function compileSimpleReturnOp(TypeNode $resolvedType): array
    {
        if (DocblockParser::findBoundViolation($resolvedType) !== null) {
            return [self::PARAM_CHECK_FALLBACK, null];
        }

        $isNullable = false;
        $inner = $resolvedType;

        while ($inner instanceof NullableTypeNode) {
            $isNullable = true;
            $inner = $inner->type;
        }

        if ($inner instanceof UnionTypeNode && \count($inner->types) === 2) {
            $t0 = $inner->types[0];
            $t1 = $inner->types[1];

            if (self::isNullTypeNode($t0)) {
                $isNullable = true;
                $inner = $t1;
            } elseif (self::isNullTypeNode($t1)) {
                $isNullable = true;
                $inner = $t0;
            }

            while ($inner instanceof NullableTypeNode) {
                $isNullable = true;
                $inner = $inner->type;
            }
        }

        if (! ($inner instanceof IdentifierTypeNode)) {
            return [self::PARAM_CHECK_FALLBACK, null];
        }

        $name = $inner->name;
        $lower = strtolower($name);

        if ($isNullable) {
            $nullableOp = match ($lower) {
                'int', 'integer' => self::PARAM_CHECK_NULL_OR_INT,
                'string' => self::PARAM_CHECK_NULL_OR_STRING,
                'bool', 'boolean' => self::PARAM_CHECK_NULL_OR_BOOL,
                default => null,
            };

            if ($nullableOp !== null) {
                return [$nullableOp, null];
            }
        }

        $op = match ($lower) {
            'int', 'integer' => self::PARAM_CHECK_INT,
            'string' => self::PARAM_CHECK_STRING,
            'bool', 'boolean' => self::PARAM_CHECK_BOOL,
            'float', 'double' => self::PARAM_CHECK_FLOAT,
            'array' => self::PARAM_CHECK_ARRAY,
            'object' => self::PARAM_CHECK_OBJECT,
            'positive-int' => self::PARAM_CHECK_POSITIVE_INT,
            'non-empty-string' => self::PARAM_CHECK_NON_EMPTY_STRING,
            'array-key' => self::PARAM_CHECK_ARRAY_KEY,
            'list' => self::PARAM_CHECK_LIST,
            'non-negative-int', 'unsigned-int' => self::PARAM_CHECK_NON_NEGATIVE_INT,
            'negative-int' => self::PARAM_CHECK_NEGATIVE_INT,
            'non-positive-int' => self::PARAM_CHECK_NON_POSITIVE_INT,
            'non-zero-int' => self::PARAM_CHECK_NON_ZERO_INT,
            'mixed' => self::PARAM_CHECK_MIXED,
            'null', 'void' => self::PARAM_CHECK_NULL,
            'true' => self::PARAM_CHECK_TRUE,
            'false' => self::PARAM_CHECK_FALSE,
            'scalar' => self::PARAM_CHECK_SCALAR,
            default => null,
        };

        if ($op !== null) {
            return [$op, null];
        }

        if (
            $inner->getAttribute('typephp_recursive_alias') === null
            && ! SpecialTypeResolver::isBuiltInTypeKeyword($name)
            && ClassNameValidator::isValid($name)
        ) {
            return [self::PARAM_CHECK_CLASS, $name];
        }

        return [self::PARAM_CHECK_FALLBACK, null];
    }

    private static function isNullTypeNode(TypeNode $node): bool
    {
        return ($node instanceof IdentifierTypeNode && strtolower($node->name) === 'null')
            || ($node instanceof ConstTypeNode && $node->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode);
    }

    /**
     * Validates a value sent into a generator via $gen->send() against TSend.
     */
    public static function checkSend(
        string $function,
        mixed $sendValue,
        object|string|null $thisOrClass = null,
        ?ScopeCleaner $scopeCleaner = null
    ): mixed {
        if ($sendValue === null || ! self::$isEnabled) {
            return $sendValue;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);

        if (! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
            return $sendValue;
        }

        $res = GeneratorChecker::checkSend($function, $sendValue, self::getRegistry(), $thisOrClass, $scopeCleaner, $effectiveFunction);

        if ($res instanceof ErrorMessage) {
            if (IgnoreManager::isCallerIgnored()) {
                return $sendValue;
            }

            return ViolationCollector::handle($res, 'send', $sendValue, function: $effectiveFunction);
        }

        return $res;
    }

    /**
     * Validates a value returned from a generator against TReturn.
     */
    public static function checkGeneratorReturn(
        string $function,
        mixed $value,
        object|string|null $thisOrClass = null,
        ?ScopeCleaner $scopeCleaner = null
    ): mixed {
        if (! self::$isEnabled || ! self::$returnsEnabled) {
            return $value;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);

        if (! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
            if (\is_object($value) && DocblockParser::parseClassTemplates($value::class) !== []) {
                GeneratorChecker::checkReturn($function, $value, self::getRegistry(), $thisOrClass, $scopeCleaner, $effectiveFunction);
            }

            return $value;
        }

        $res = GeneratorChecker::checkReturn($function, $value, self::getRegistry(), $thisOrClass, $scopeCleaner, $effectiveFunction);

        if ($res instanceof ErrorMessage) {
            if (IgnoreManager::isCallerIgnored()) {
                return $value;
            }

            return ViolationCollector::handle($res, 'return', $value, function: $effectiveFunction, target: 'return');
        }

        return $res;
    }

    /**
     * Tracks the largest explicit integer yield key in a generator matching Zend VM semantics
     * without duplicating side effects when evaluating complex key expressions.
     */
    public static function trackYieldKey(mixed $key, int &$largestIntKey): mixed
    {
        if (\is_int($key) && $key > $largestIntKey) {
            $largestIntKey = $key;
        }

        return $key;
    }

    /**
     * Resolves a hoisted inline yield-check descriptor once when a generator starts executing.
     *
     * @param ?array{0: ?string, 1: ?string, 2: ?string, 3: ?string} $yieldTrustHint
     *
     * @return int|string|list<int|string|TypeNode|array<string, IdentifierTypeNode>|\WeakMap<object, array<string, TypeNode>>|null>|null
     */
    public static function getFastYieldOp(
        string $function,
        object|string|null $thisOrClass = null,
        ?ScopeCleaner $scopeCleaner = null,
        ?array $yieldTrustHint = null,
        bool $requireUnconstrainedSend = false
    ): int|string|array|null {
        if (! self::$isEnabled) {
            return 0;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        if ($thisObj !== null && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$function]) && str_starts_with($function, $thisObj::class . '::')) {
            $effectiveFunction = $function;
        } else {
            $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);
            if (! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
                return 0;
            }
        }

        return GeneratorChecker::resolveFastYieldOp(
            $function,
            $thisOrClass,
            self::$registry ??= new TypeValidatorRegistry(),
            $scopeCleaner,
            $effectiveFunction,
            $yieldTrustHint,
            $requireUnconstrainedSend
        );
    }

    /**
     * Validates yielded keys and values from a generator function against TKey and TValue.
     */
    public static function checkYield(
        string $function,
        mixed $key,
        mixed $value,
        object|string|null $thisOrClass = null,
        ?ScopeCleaner $scopeCleaner = null
    ): mixed {
        if (! self::$isEnabled) {
            return $value;
        }

        $fastKeyOp = -1;
        $fastKeyExtra = null;
        $fastValOp = 0;
        $fastValExtra = null;

        if ($scopeCleaner !== null) {
            $scoped = $scopeCleaner->resolvedYieldTypes;
            if ($scoped !== null && ! ($scoped[0] instanceof TemplateDeclarationTypeNode)) {
                $fastKeyOp = $scoped[4];
                $fastValOp = $scoped[6];
                if ($fastKeyOp === self::YIELD_OP_NONE && $fastValOp === self::YIELD_OP_NONE) {
                    return $value;
                }
                $fastKeyExtra = $scoped[5];
                $fastValExtra = $scoped[7];
            }
        } elseif (\is_object($thisOrClass) && GeneratorChecker::$fastObjectYieldCache !== null) {
            $entry = GeneratorChecker::$fastObjectYieldCache[$thisOrClass] ?? null;
            if (isset($entry[$function])) {
                $t = $entry[$function]; // [0 => keyOp, 1 => keyExtra, 2 => valOp, 3 => valExtra]
                $fastKeyOp = $t[0];
                $fastValOp = $t[2];
                if ($fastKeyOp === self::YIELD_OP_NONE && $fastValOp === self::YIELD_OP_NONE) {
                    return $value;
                }
                $fastKeyExtra = $t[1];
                $fastValExtra = $t[3];
            }
        } elseif ($thisOrClass === null && isset(GeneratorChecker::$staticYieldTypeCache[$function])) {
            $staticEntry = GeneratorChecker::$staticYieldTypeCache[$function];
            if (! ($staticEntry[0] instanceof TemplateDeclarationTypeNode)) {
                $fastKeyOp = $staticEntry[4];
                $fastValOp = $staticEntry[6];
                if ($fastKeyOp === self::YIELD_OP_NONE && $fastValOp === self::YIELD_OP_NONE) {
                    return $value;
                }
                $fastKeyExtra = $staticEntry[5];
                $fastValExtra = $staticEntry[7];
            }
        }

        if ($fastKeyOp !== -1) {
            $keyOk = ($fastKeyOp === self::YIELD_OP_NONE);
            if (! $keyOk) {
                $keyOk = match ($fastKeyOp) {
                    self::YIELD_OP_STRING => \is_string($key),
                    self::YIELD_OP_INT => \is_int($key),
                    self::YIELD_OP_ARRAY_KEY => \is_int($key) || \is_string($key),
                    self::YIELD_OP_NON_NEGATIVE_INT => \is_int($key) && $key >= 0,
                    self::YIELD_OP_POSITIVE_INT => \is_int($key) && $key > 0,
                    self::YIELD_OP_NON_EMPTY_STRING => \is_string($key) && $key !== '',
                    self::YIELD_OP_BOOL => \is_bool($key),
                    self::YIELD_OP_FLOAT => \is_float($key) || \is_int($key),
                    self::YIELD_OP_OBJECT => \is_object($key),
                    self::YIELD_OP_CLASS => \is_object($key) && \is_string($fastKeyExtra) && ($key instanceof $fastKeyExtra),
                    self::YIELD_OP_MASK => \is_int($fastKeyExtra) && (
                        (\is_string($key) && ($fastKeyExtra & self::PROP_BIT_STRING) !== 0)
                        || (\is_int($key) && ($fastKeyExtra & (self::PROP_BIT_INT | self::PROP_BIT_FLOAT)) !== 0)
                        || (\is_object($key) && ($fastKeyExtra & self::PROP_BIT_OBJECT) !== 0)
                        || (\is_bool($key) && ($fastKeyExtra & self::PROP_BIT_BOOL) !== 0)
                        || (\is_float($key) && ($fastKeyExtra & self::PROP_BIT_FLOAT) !== 0)
                        || ($key === null && ($fastKeyExtra & self::PROP_BIT_NULL) !== 0)
                        || (\is_array($key) && ($fastKeyExtra & self::PROP_BIT_ARRAY) !== 0)
                    ),
                    self::YIELD_OP_GENERIC_1 => \is_object($key)
                        && \is_array($fastKeyExtra)
                        && ($key instanceof $fastKeyExtra[0])
                        && TemplateManager::$instanceTemplateBindings !== null
                        && ($b = TemplateManager::$instanceTemplateBindings[$key] ?? null) !== null
                        && ($b0 = $b[$fastKeyExtra[1]] ?? null) instanceof IdentifierTypeNode
                        && $b0->name === $fastKeyExtra[2]
                        && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$key])),
                    self::YIELD_OP_GENERIC_2 => \is_object($key)
                        && \is_array($fastKeyExtra)
                        && ($key instanceof $fastKeyExtra[0])
                        && TemplateManager::$instanceTemplateBindings !== null
                        && ($b = TemplateManager::$instanceTemplateBindings[$key] ?? null) !== null
                        && ($b0 = $b[$fastKeyExtra[1]] ?? null) instanceof IdentifierTypeNode
                        && $b0->name === $fastKeyExtra[2]
                        && ($b1 = $b[$fastKeyExtra[3]] ?? null) instanceof IdentifierTypeNode
                        && $b1->name === $fastKeyExtra[4]
                        && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$key])),
                    default => false,
                };
            }

            if ($keyOk) {
                $valOk = match ($fastValOp) {
                    self::YIELD_OP_NONE => true,
                    self::YIELD_OP_STRING => \is_string($value),
                    self::YIELD_OP_INT => \is_int($value),
                    self::YIELD_OP_BOOL => \is_bool($value),
                    self::YIELD_OP_FLOAT => \is_float($value) || \is_int($value),
                    self::YIELD_OP_NON_NEGATIVE_INT => \is_int($value) && $value >= 0,
                    self::YIELD_OP_POSITIVE_INT => \is_int($value) && $value > 0,
                    self::YIELD_OP_NON_EMPTY_STRING => \is_string($value) && $value !== '',
                    self::YIELD_OP_ARRAY_KEY => \is_int($value) || \is_string($value),
                    self::YIELD_OP_ARRAY => \is_array($value),
                    self::YIELD_OP_OBJECT => \is_object($value),
                    self::YIELD_OP_CLASS => \is_object($value) && \is_string($fastValExtra) && ($value instanceof $fastValExtra),
                    self::YIELD_OP_MASK => \is_int($fastValExtra) && (
                        (\is_string($value) && ($fastValExtra & self::PROP_BIT_STRING) !== 0)
                        || (\is_int($value) && ($fastValExtra & (self::PROP_BIT_INT | self::PROP_BIT_FLOAT)) !== 0)
                        || (\is_object($value) && ($fastValExtra & self::PROP_BIT_OBJECT) !== 0)
                        || (\is_bool($value) && ($fastValExtra & self::PROP_BIT_BOOL) !== 0)
                        || (\is_float($value) && ($fastValExtra & self::PROP_BIT_FLOAT) !== 0)
                        || ($value === null && ($fastValExtra & self::PROP_BIT_NULL) !== 0)
                        || (\is_array($value) && ($fastValExtra & self::PROP_BIT_ARRAY) !== 0)
                    ),
                    self::YIELD_OP_GENERIC_1 => \is_object($value)
                        && \is_array($fastValExtra)
                        && ($value instanceof $fastValExtra[0])
                        && TemplateManager::$instanceTemplateBindings !== null
                        && ($b = TemplateManager::$instanceTemplateBindings[$value] ?? null) !== null
                        && ($b0 = $b[$fastValExtra[1]] ?? null) instanceof IdentifierTypeNode
                        && $b0->name === $fastValExtra[2]
                        && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$value])),
                    self::YIELD_OP_GENERIC_2 => \is_object($value)
                        && \is_array($fastValExtra)
                        && ($value instanceof $fastValExtra[0])
                        && TemplateManager::$instanceTemplateBindings !== null
                        && ($b = TemplateManager::$instanceTemplateBindings[$value] ?? null) !== null
                        && ($b0 = $b[$fastValExtra[1]] ?? null) instanceof IdentifierTypeNode
                        && $b0->name === $fastValExtra[2]
                        && ($b1 = $b[$fastValExtra[3]] ?? null) instanceof IdentifierTypeNode
                        && $b1->name === $fastValExtra[4]
                        && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$value])),
                    default => false,
                };

                if ($valOk) {
                    return $value;
                }
            }
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        if ($thisObj !== null && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$function]) && str_starts_with($function, $thisObj::class . '::')) {
            $effectiveFunction = $function;
        } else {
            $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);

            if (! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
                return $value;
            }
        }

        $res = GeneratorChecker::checkYield($function, $key, $value, self::$registry ??= new TypeValidatorRegistry(), $thisOrClass, $scopeCleaner, $effectiveFunction);

        if ($res instanceof ErrorMessage) {
            if (IgnoreManager::isCallerIgnored()) {
                return $value;
            }

            return ViolationCollector::handle($res, 'yield', $value, function: $effectiveFunction);
        }

        return $res;
    }

    /**
     * Wraps a callable parameter to intercept calls and validate inputs/returns dynamically.
     *
     * @param ?array{0: string, 1: list<'key'|'val'>} $loopArgTrust
     */
    public static function wrapCallable(
        string $function,
        string $paramName,
        mixed $callable,
        object|string|null $thisOrClass = null,
        ?array $loopArgTrust = null
    ): mixed {
        if (! self::$isEnabled) {
            return $callable;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        if ($thisObj !== null && isset(CallerBoundaryResolver::$nonBypassCalleeCache[$function]) && str_starts_with($function, $thisObj::class . '::')) {
            $effectiveFunction = $function;
        } else {
            $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);
            if (! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
                return $callable;
            }
        }

        return CallableWrapper::wrap($function, $paramName, $callable, self::$registry ??= new TypeValidatorRegistry(), $thisOrClass, $effectiveFunction, $loopArgTrust);
    }

    /**
     * Wraps an iterable or generator parameter to lazily validate items during iteration.
     */
    public static function wrapIterable(
        string $function,
        string $paramName,
        mixed $iterable,
        object|string|null $thisOrClass = null,
        ?TypeNode $resolvedTypeNode = null
    ): mixed {
        if (! self::$isEnabled || (\is_array($iterable) && $paramName !== 'return') || ! is_iterable($iterable)) {
            return $iterable;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $effectiveFunction = ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj);

        if (! isset(CallerBoundaryResolver::$nonBypassCalleeCache[$effectiveFunction]) && CallerBoundaryResolver::shouldBypass($effectiveFunction)) {
            return $iterable;
        }

        $registry = self::$registry ??= new TypeValidatorRegistry();

        if ($resolvedTypeNode !== null && $iterable instanceof Traversable) {
            $prefix = ($paramName === 'return') ? "$effectiveFunction(): Return iterator" : "$effectiveFunction(): Iterator \$$paramName";

            return IterableWrapper::wrapTypeNode($resolvedTypeNode, $iterable, $prefix, $registry, $effectiveFunction);
        }

        return IterableWrapper::wrap($effectiveFunction, $paramName, $iterable, $registry, $thisOrClass);
    }

    /**
     * Executes a clone expression with single operand evaluation and exception-safe generic binding propagation.
     *
     * @param \Closure(mixed): mixed $cloner
     */
    public static function executeClone(mixed $original, \Closure $cloner): mixed
    {
        if (! \is_object($original)) {
            return $cloner($original);
        }

        TemplateManager::pushPendingCloneSource($original);

        try {
            $cloned = $cloner($original);
        } finally {
            TemplateManager::popPendingCloneSource();
        }

        if (\is_object($cloned)) {
            TemplateManager::copyInstanceBindings($original, $cloned);
        }

        return $cloned;
    }

    /**
     * PHP 8.5: Executes clone($object, $withProperties) with single argument evaluation,
     * exception-safe generic binding propagation, and overridden property validation.
     *
     * @param \Closure(mixed, mixed): mixed $cloner
     */
    public static function executeCloneWith(
        mixed $original,
        mixed $overriddenProperties,
        \Closure $cloner,
        string $file = '',
        ?int $line = null,
    ): mixed {
        if (! \is_object($original)) {
            return $cloner($original, $overriddenProperties);
        }

        TemplateManager::pushPendingCloneSource($original);

        try {
            $cloned = $cloner($original, $overriddenProperties);
        } finally {
            TemplateManager::popPendingCloneSource();
        }

        if (! \is_object($cloned)) {
            return $cloned;
        }

        TemplateManager::copyInstanceBindings($original, $cloned);

        if (\is_array($overriddenProperties) && $overriddenProperties !== [] && self::$isEnabled && Config::isInlinePropertiesEnabled()) {
            foreach ($overriddenProperties as $propName => $propValue) {
                $res = self::checkProperty($propValue, $cloned, (string) $propName, $file);
                if ($res instanceof ErrorMessage) {
                    $typeError = new \TypePHP\Exception\TypeError($res->getMessage());

                    throw ErrorFactory::prepareException($typeError, $line, $file !== '' ? $file : null);
                }
            }
        }

        return $cloned;
    }

    /**
     * Evaluates PHP's native increment (++) semantics without mutating the caller's slot.
     */
    public static function computeInc(mixed $value): mixed
    {
        if (\is_int($value) || \is_float($value)) {
            return $value + 1;
        }

        $copy = $value;
        /** @phpstan-ignore preInc.type */
        ++$copy;

        return $copy;
    }

    /**
     * Evaluates PHP's native decrement (--) semantics without mutating the caller's slot.
     */
    public static function computeDec(mixed $value): mixed
    {
        if (\is_int($value) || \is_float($value)) {
            return $value - 1;
        }

        $copy = $value;
        /** @phpstan-ignore preDec.type */
        --$copy;

        return $copy;
    }

    /**
     * Infers a TypeNode AST representation from a raw PHP value.
     */
    public static function inferTypeFromValue(mixed $value): TypeNode
    {
        return TemplateManager::inferTypeFromValue($value);
    }

    /**
     * Returns a singleton instance of the TypeValidatorRegistry.
     */
    public static function getRegistry(): TypeValidatorRegistry
    {
        return self::$registry ??= new TypeValidatorRegistry();
    }

    /**
     * @param array{
     *     0: string,
     *     1: string,
     *     2: int,
     *     3: string,
     *     4: ?string,
     *     5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>,
     *     6: bool,
     *     7: bool,
     *     8?: ?string
     * } $descriptor
     */
    private static function ensureClosureContract(string $closureKey, array $descriptor): void
    {
        if (! DocblockParser::hasContract($closureKey)) {
            DocblockParser::registerClosureContract(
                $closureKey,
                $descriptor[0],
                $descriptor[1],
                $descriptor[2],
                $descriptor[3],
                $descriptor[4],
                $descriptor[5],
                $descriptor[6],
                $descriptor[7],
                $descriptor[8] ?? null
            );
        }
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     * @param array<string, mixed> $vars
     */
    public static function setupClosureScope(string $closureKey, array $descriptor, array $vars, object|string|null $thisOrClass = null): ErrorMessage|ScopeCleaner|null
    {
        if (! self::$isEnabled || ! self::$paramsEnabled) {
            return null;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::setupScope($closureKey, $vars, $thisOrClass);
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     * @param array<string, mixed>|null $vars
     */
    public static function checkClosureReturn(string $closureKey, array $descriptor, mixed $value, object|string|null $thisOrClass = null, ?array $vars = []): mixed
    {
        if (! self::$isEnabled || ! self::$returnsEnabled) {
            return $value;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::checkReturn($closureKey, $value, $thisOrClass, $vars);
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     * @param array<string, mixed>|null $vars
     */
    public static function checkClosureParamOut(string $closureKey, array $descriptor, string $paramName, mixed $value, object|string|null $thisOrClass = null, ?array $vars = []): ?ErrorMessage
    {
        if (! self::$isEnabled || ! self::$paramsOutEnabled) {
            return null;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::checkParamOut($closureKey, $paramName, $value, $thisOrClass, $vars);
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     */
    public static function wrapClosureCallable(string $closureKey, array $descriptor, string $paramName, mixed $callable, object|string|null $thisOrClass = null): mixed
    {
        if (! self::$isEnabled) {
            return $callable;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::wrapCallable($closureKey, $paramName, $callable, $thisOrClass);
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     */
    public static function wrapClosureIterable(string $closureKey, array $descriptor, string $paramName, mixed $iterable, object|string|null $thisOrClass = null): mixed
    {
        if (! self::$isEnabled || (\is_array($iterable) && $paramName !== 'return') || ! is_iterable($iterable)) {
            return $iterable;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::wrapIterable($closureKey, $paramName, $iterable, $thisOrClass);
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     *
     * @return int|string|list<int|string|TypeNode|array<string, IdentifierTypeNode>|\WeakMap<object, array<string, TypeNode>>|null>|null
     */
    public static function getFastClosureYieldOp(
        string $closureKey,
        array $descriptor,
        object|string|null $thisOrClass = null,
        ?ScopeCleaner $scopeCleaner = null
    ): int|string|array|null {
        if (! self::$isEnabled) {
            return 0;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::getFastYieldOp($closureKey, $thisOrClass, $scopeCleaner);
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     */
    public static function checkClosureYield(string $closureKey, array $descriptor, mixed $key, mixed $value, object|string|null $thisOrClass = null, ?ScopeCleaner $scopeCleaner = null): mixed
    {
        if (! self::$isEnabled) {
            return $value;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::checkYield($closureKey, $key, $value, $thisOrClass, $scopeCleaner);
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     */
    public static function checkClosureSend(string $closureKey, array $descriptor, mixed $sendValue, object|string|null $thisOrClass = null, ?ScopeCleaner $scopeCleaner = null): mixed
    {
        if ($sendValue === null || ! self::$isEnabled) {
            return $sendValue;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::checkSend($closureKey, $sendValue, $thisOrClass, $scopeCleaner);
    }

    /**
     * @param array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: list<array{0: string, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool, 6?: bool}>, 6: bool, 7: bool, 8?: ?string} $descriptor
     */
    public static function checkClosureGeneratorReturn(string $closureKey, array $descriptor, mixed $value, object|string|null $thisOrClass = null, ?ScopeCleaner $scopeCleaner = null): mixed
    {
        if (! self::$isEnabled || ! self::$returnsEnabled) {
            return $value;
        }

        self::ensureClosureContract($closureKey, $descriptor);

        return self::checkGeneratorReturn($closureKey, $value, $thisOrClass, $scopeCleaner);
    }
}
