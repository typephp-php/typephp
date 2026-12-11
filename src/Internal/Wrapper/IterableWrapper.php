<?php

declare(strict_types=1);

namespace TypePHP\Internal\Wrapper;

use Generator;
use Iterator;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use Traversable;
use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Internal\Checker\ConditionalChecker;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\GenericTypeAlias;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Generics\TemplateSubstitutor;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Resolver\CallerBoundaryResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\IgnoreManager;
use TypePHP\Internal\Validator\GenericValidator;
use TypePHP\Internal\Validator\TypeValidatorRegistry;

/**
 * Wraps Traversable objects and Generators to evaluate key and value type constraints lazily during iteration.
 *
 * @internal
 */
final class IterableWrapper
{
    private const OP_NONE = 0;

    private const OP_INT = 1;

    private const OP_STRING = 2;

    private const OP_BOOL = 3;

    private const OP_FLOAT = 4;

    private const OP_NON_NEGATIVE_INT = 5;

    private const OP_POSITIVE_INT = 6;

    private const OP_NON_EMPTY_STRING = 7;

    private const OP_ARRAY_KEY = 8;

    private const OP_ARRAY = 9;

    private const OP_OBJECT = 10;

    private const OP_CLASS = 11;

    private const OP_MASK = 12;

    private const OP_GENERIC_1 = 13;

    private const OP_GENERIC_2 = 14;

    private const OP_FALLBACK = 15;

    private const BIT_INT = 1;

    private const BIT_STRING = 2;

    private const BIT_BOOL = 4;

    private const BIT_FLOAT = 8;

    private const BIT_OBJECT = 16;

    private const BIT_NULL = 32;

    private const BIT_ARRAY = 64;

    private const STANDARD_ITERABLES = [
        'iterable' => true,
        'traversable' => true,
        'iterator' => true,
        'generator' => true,
    ];

    /**
     * @var array<string, array<string, ?array{
     *     typeNode: TypeNode,
     *     aliases: array<string, TypeNode|GenericTypeAlias>,
     *     templates: array<string, \PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode>,
     *     hasMethodTemplates: bool,
     *     hasConditionals: bool,
     *     isDynamic: bool
     * }>>
     */
    private static array $iterablePlanCache = [];

    /**
     * @var array<string, array<string, array<string, ?array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode}>>>
     */
    private static array $resolvedIterableCache = [];

    /**
     * @var \WeakMap<TypeNode, bool>|null
     */
    private static ?\WeakMap $containsTraversableCache = null;

    /**
     * Tracks Generator instances produced by wrapGenerator() along with their enforced contract tuple.
     *
     * @var \WeakMap<Generator<mixed, mixed>, array{0: int, 1: string|int|array<int, string>|null, 2: ?TypeNode, 3: int, 4: string|int|array<int, string>|null, 5: ?TypeNode, 6: ?TypeNode}>|null
     */
    private static ?\WeakMap $wrappedGenerators = null;

    /**
     * Memoizes whether a Traversable class is instrumented (non-excluded, non-ignored, and has a DocBlock return contract).
     *
     * @var array<string, bool>
     */
    private static array $instrumentedTraversableClassCache = [];

    /**
     * @var array<string, bool>
     */
    private static array $instrumentedGeneratorFuncCache = [];

    /**
     * Memoizes whether a generator function/method only contains unkeyed `yield` expressions
     * (no keyed `yield $k => $v` and no `yield from`), guaranteeing PHP-enforced `non-negative-int` keys.
     *
     * @var array<string, bool>
     */
    private static array $unkeyedGeneratorCache = [];

    /**
     * Cached ReflectionProperty metadata for resolveTrustedIterablePropTypes:
     * [$className][$propName] => ?\ReflectionProperty (non-static, non-virtual, non-hooked, non-public/readonly).
     *
     * @var array<string, array<string, ?\ReflectionProperty>>
     */
    private static array $trustedPropRefCache = [];

    public static function reset(): void
    {
        self::$iterablePlanCache = [];
        self::$resolvedIterableCache = [];
        self::$containsTraversableCache = null;
        self::$wrappedGenerators = null;
        self::$instrumentedTraversableClassCache = [];
        self::$instrumentedGeneratorFuncCache = [];
        self::$unkeyedGeneratorCache = [];
        self::$trustedPropRefCache = [];
    }

    /**
     * Checks whether a TypeNode is or contains an iterable/Traversable/Iterator/Generator branch
     * (including nullable and union forms such as ?iterable<int> or iterable<int>|false).
     */
    public static function containsTraversableIterable(TypeNode $typeNode): bool
    {
        if ($typeNode instanceof IdentifierTypeNode) {
            return isset(self::STANDARD_ITERABLES[strtolower(ltrim($typeNode->name, '\\'))]);
        }

        if ($typeNode instanceof GenericTypeNode) {
            return isset(self::STANDARD_ITERABLES[strtolower(ltrim((string) $typeNode->type, '\\'))]);
        }

        self::$containsTraversableCache ??= new \WeakMap();
        if (isset(self::$containsTraversableCache[$typeNode])) {
            return self::$containsTraversableCache[$typeNode];
        }

        return self::$containsTraversableCache[$typeNode] = self::computeContainsTraversableIterable($typeNode);
    }

    private static function computeContainsTraversableIterable(TypeNode $typeNode): bool
    {
        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            return isset(self::STANDARD_ITERABLES[strtolower(ltrim($typeNode->name, '\\'))]);
        }

        if ($typeNode instanceof GenericTypeNode) {
            return isset(self::STANDARD_ITERABLES[strtolower(ltrim((string) $typeNode->type, '\\'))]);
        }

        if ($typeNode instanceof UnionTypeNode) {
            foreach ($typeNode->types as $member) {
                if (self::containsTraversableIterable($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Wraps a Traversable or Generator using an already-resolved TypeNode AST
     * (preserving resolved class/method generics, conditionals, aliases, and magic @method contracts).
     *
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     */
    public static function wrapTypeNode(
        TypeNode $typeNode,
        mixed $iterable,
        string $prefix,
        TypeValidatorRegistry $registry,
        string $function = '',
        array $aliases = []
    ): mixed {
        if (! ($iterable instanceof Traversable)) {
            return $iterable;
        }

        $traversableNode = self::extractTraversableTypeNode($typeNode, $iterable, $aliases);
        if ($traversableNode === null) {
            return $iterable;
        }

        [$keyTypeNode, $itemTypeNode, $sendTypeNode] = self::extractKeyAndItemTypeNodes($traversableNode, $aliases);
        $hasSendCheck = $iterable instanceof Generator && ! self::isUnconstrained($sendTypeNode);
        if (self::isUnconstrainedKey($keyTypeNode) && self::isUnconstrained($itemTypeNode) && ! $hasSendCheck) {
            return $iterable;
        }

        [$keyOp, $keyExtra] = self::compileFastOp($keyTypeNode, true);
        [$valOp, $valExtra] = $keyTypeNode instanceof TemplateDeclarationTypeNode
            ? [self::OP_FALLBACK, null]
            : self::compileFastOp($itemTypeNode, false);

        return self::applyTraversableWrapper(
            $iterable,
            $registry,
            $keyTypeNode,
            $itemTypeNode,
            $sendTypeNode,
            $keyOp,
            $keyExtra,
            $valOp,
            $valExtra,
            $prefix,
            $function
        );
    }

    /**
     * Wraps Traversable iterators and Generators to lazily validate keys and values during iteration.
     */
    public static function wrap(
        string $function,
        string $paramName,
        mixed $iterable,
        TypeValidatorRegistry $registry,
        object|string|null $thisOrClass = null
    ): mixed {
        if (! is_iterable($iterable)) {
            return $iterable;
        }

        if (\is_array($iterable) && $paramName !== 'return') {
            return $iterable;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        $keyAndItem = self::resolveKeyAndItemTypes($function, $paramName, $thisObj, $registry);
        if ($keyAndItem === null) {
            return $iterable;
        }

        [$keyTypeNode, $itemTypeNode, $sendTypeNode] = $keyAndItem;

        $hasSendCheck = $iterable instanceof Generator && ! self::isUnconstrained($sendTypeNode);
        if (self::isUnconstrainedKey($keyTypeNode) && self::isUnconstrained($itemTypeNode) && ! $hasSendCheck) {
            return $iterable;
        }

        $prefix = ($paramName === 'return') ? "$function(): Return iterator" : "$function(): Iterator \$$paramName";
        [$keyOp, $keyExtra] = self::compileFastOp($keyTypeNode, true);
        [$valOp, $valExtra] = $keyTypeNode instanceof TemplateDeclarationTypeNode
            ? [self::OP_FALLBACK, null]
            : self::compileFastOp($itemTypeNode, false);

        if (\is_array($iterable)) {
            $typeCheckCallback = self::createValidationCallback($registry, $keyTypeNode, $itemTypeNode, $prefix, $function);

            return self::wrapGenerator($iterable, $typeCheckCallback, $keyOp, $keyExtra, $valOp, $valExtra);
        }

        return self::applyTraversableWrapper(
            $iterable,
            $registry,
            $keyTypeNode,
            $itemTypeNode,
            $sendTypeNode,
            $keyOp,
            $keyExtra,
            $valOp,
            $valExtra,
            $prefix,
            $function
        );
    }

    /**
     * @param Traversable<mixed, mixed> $iterable
     * @param string|int|array<int, string>|null $keyExtra
     * @param string|int|array<int, string>|null $valExtra
     *
     * @return Traversable<mixed, mixed>
     */
    private static function applyTraversableWrapper(
        Traversable $iterable,
        TypeValidatorRegistry $registry,
        ?TypeNode $keyTypeNode,
        ?TypeNode $itemTypeNode,
        ?TypeNode $sendTypeNode,
        int $keyOp,
        string|int|array|null $keyExtra,
        int $valOp,
        string|int|array|null $valExtra,
        string $prefix,
        string $function
    ): Traversable {
        if ($iterable instanceof IteratorProxy) {
            if (self::isContractSubsumed(
                $iterable->keyOp,
                $iterable->keyExtra,
                $iterable->keyType,
                $iterable->valOp,
                $iterable->valExtra,
                $iterable->valType,
                $keyOp,
                $keyExtra,
                $keyTypeNode,
                $valOp,
                $valExtra,
                $itemTypeNode
            )) {
                return $iterable;
            }

            if (self::isContractSubsumed(
                $keyOp,
                $keyExtra,
                $keyTypeNode,
                $valOp,
                $valExtra,
                $itemTypeNode,
                $iterable->keyOp,
                $iterable->keyExtra,
                $iterable->keyType,
                $iterable->valOp,
                $iterable->valExtra,
                $iterable->valType
            )) {
                $iterable = $iterable->getRawIterable();
            }
        }

        if ($iterable instanceof Generator) {
            $hasSendCheck = ! self::isUnconstrained($sendTypeNode);

            if (self::$wrappedGenerators !== null && isset(self::$wrappedGenerators[$iterable])) {
                $meta = self::$wrappedGenerators[$iterable];
                $sendOk = ! $hasSendCheck || (
                    $meta[6] !== null
                    && $sendTypeNode !== null
                    && TemplateManager::checkVariance($meta[6], $sendTypeNode, GenericTypeNode::VARIANCE_COVARIANT)
                );

                if ($sendOk && self::isContractSubsumed(
                    $meta[0],
                    $meta[1],
                    $meta[2],
                    $meta[3],
                    $meta[4],
                    $meta[5],
                    $keyOp,
                    $keyExtra,
                    $keyTypeNode,
                    $valOp,
                    $valExtra,
                    $itemTypeNode
                )) {
                    return $iterable;
                }
            }

            if (! $hasSendCheck && self::isInstrumentedGeneratorSatisfied($iterable, $keyOp, $keyTypeNode, $valOp, $itemTypeNode)) {
                return $iterable;
            }

            $typeCheckCallback = self::createValidationCallback($registry, $keyTypeNode, $itemTypeNode, $prefix, $function);
            $sendCheckCallback = self::createSendValidationCallback($registry, $sendTypeNode, $function);
            $wrapped = self::wrapGenerator($iterable, $typeCheckCallback, $keyOp, $keyExtra, $valOp, $valExtra, $sendCheckCallback);

            self::$wrappedGenerators ??= new \WeakMap();
            self::$wrappedGenerators[$wrapped] = [$keyOp, $keyExtra, $keyTypeNode, $valOp, $valExtra, $itemTypeNode, $sendTypeNode];

            return $wrapped;
        }

        if (! ($iterable instanceof IteratorProxy) && self::isReifiedGenericTraversableSatisfied($iterable, $keyOp, $keyTypeNode, $valOp, $itemTypeNode)) {
            return $iterable;
        }

        $typeCheckCallback = self::createValidationCallback($registry, $keyTypeNode, $itemTypeNode, $prefix, $function);

        return new IteratorProxy($iterable, $typeCheckCallback, $keyOp, $keyExtra, $valOp, $valExtra, $keyTypeNode, $itemTypeNode);
    }

    /**
     * @param Generator<mixed, mixed> $generator
     */
    private static function isInstrumentedGeneratorSatisfied(
        Generator $generator,
        int $keyOp,
        ?TypeNode $keyTypeNode,
        int $valOp,
        ?TypeNode $itemTypeNode
    ): bool {
        if (
            ! \TypePHP\Internal\RuntimeTypeChecker::$returnsEnabled
            || $keyTypeNode instanceof TemplateDeclarationTypeNode
        ) {
            return false;
        }

        [$actualKey, $actualVal, $funcKey, $genFunc] = \TypePHP\Internal\Checker\ParamChecker::resolveGeneratorInfo($generator);

        if ($funcKey === null || $genFunc === null) {
            return false;
        }

        if (! isset(self::$instrumentedGeneratorFuncCache[$funcKey])) {
            $file = $genFunc->getFileName();
            $isInst = false;
            if (
                $file !== false
                && ! \TypePHP\Internal\Util\FileFilter::isFileExcluded($file)
                && ! IgnoreManager::isFileIgnored($file)
                && ! IgnoreManager::hasIgnoreDocTag($genFunc->getDocComment())
            ) {
                $classIgnored = $genFunc instanceof \ReflectionMethod
                    && IgnoreManager::hasIgnoreDocTag($genFunc->getDeclaringClass()->getDocComment());
                if (! $classIgnored) {
                    $contract = DocblockParser::parse($funcKey);
                    $isInst = ($contract['return'] !== null);
                }
            }
            self::$instrumentedGeneratorFuncCache[$funcKey] = $isInst;
        }

        if (! self::$instrumentedGeneratorFuncCache[$funcKey]) {
            return false;
        }

        if ($keyOp !== self::OP_NONE && $keyTypeNode !== null) {
            $effectiveKey = $actualKey;
            if ($effectiveKey === null && self::isUnkeyedGeneratorReflection($genFunc, $funcKey)) {
                $effectiveKey = TemplateManager::getSingletonIdentifierNode('non-negative-int');
            }
            if ($effectiveKey === null || ! TemplateManager::checkVariance($effectiveKey, $keyTypeNode, GenericTypeNode::VARIANCE_COVARIANT)) {
                return false;
            }
        }

        if ($valOp !== self::OP_NONE && $itemTypeNode !== null) {
            if ($actualVal === null || ! TemplateManager::checkVariance($actualVal, $itemTypeNode, GenericTypeNode::VARIANCE_COVARIANT)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks whether an existing wrapper contract is equal to or stricter than a new contract.
     *
     * @param string|int|array<int, string>|null $existingKeyExtra
     * @param string|int|array<int, string>|null $existingValExtra
     * @param string|int|array<int, string>|null $newKeyExtra
     * @param string|int|array<int, string>|null $newValExtra
     */
    private static function isContractSubsumed(
        int $existingKeyOp,
        string|int|array|null $existingKeyExtra,
        ?TypeNode $existingKeyType,
        int $existingValOp,
        string|int|array|null $existingValExtra,
        ?TypeNode $existingValType,
        int $newKeyOp,
        string|int|array|null $newKeyExtra,
        ?TypeNode $newKeyType,
        int $newValOp,
        string|int|array|null $newValExtra,
        ?TypeNode $newValType
    ): bool {
        if ($existingKeyType instanceof TemplateDeclarationTypeNode || $newKeyType instanceof TemplateDeclarationTypeNode) {
            return false;
        }

        return self::isOpSideSubsumed($existingKeyOp, $existingKeyExtra, $existingKeyType, $newKeyOp, $newKeyExtra, $newKeyType)
            && self::isOpSideSubsumed($existingValOp, $existingValExtra, $existingValType, $newValOp, $newValExtra, $newValType);
    }

    /**
     * @param string|int|array<int, string>|null $existingExtra
     * @param string|int|array<int, string>|null $newExtra
     */
    private static function isOpSideSubsumed(
        int $existingOp,
        string|int|array|null $existingExtra,
        ?TypeNode $existingType,
        int $newOp,
        string|int|array|null $newExtra,
        ?TypeNode $newType
    ): bool {
        if ($newOp === self::OP_NONE) {
            return true;
        }

        if ($existingOp !== self::OP_FALLBACK && $existingOp === $newOp && $existingExtra === $newExtra) {
            return true;
        }

        if (
            $newOp === self::OP_ARRAY_KEY
            && ($existingOp === self::OP_INT || $existingOp === self::OP_STRING || $existingOp === self::OP_NON_NEGATIVE_INT || $existingOp === self::OP_POSITIVE_INT || $existingOp === self::OP_NON_EMPTY_STRING)
        ) {
            return true;
        }

        if ($existingType !== null && $newType !== null) {
            if ($existingType === $newType || (string) $existingType === (string) $newType) {
                return true;
            }

            return TemplateManager::checkVariance($existingType, $newType, GenericTypeNode::VARIANCE_COVARIANT);
        }

        return false;
    }

    /**
     * Checks whether a reified generic Traversable from an instrumented class already guarantees
     * yielded keys and values satisfy the target contract without an extra IteratorProxy layer.
     *
     * @param Traversable<mixed, mixed> $iterable
     */
    private static function isReifiedGenericTraversableSatisfied(
        Traversable $iterable,
        int $keyOp,
        ?TypeNode $keyTypeNode,
        int $valOp,
        ?TypeNode $itemTypeNode
    ): bool {
        if (
            ! \TypePHP\Internal\RuntimeTypeChecker::$returnsEnabled
            || $keyTypeNode instanceof TemplateDeclarationTypeNode
            || TemplateManager::$instanceTemplateBindings === null
            || ! isset(TemplateManager::$instanceTemplateBindings[$iterable])
        ) {
            return false;
        }

        $className = $iterable::class;
        if (
            isset(TemplateManager::$fallbackBoundClasses[$className])
            && TemplateManager::$fallbackBoundTemplates !== null
            && isset(TemplateManager::$fallbackBoundTemplates[$iterable])
        ) {
            return false;
        }

        if (! self::isInstrumentedTraversableClass($className)) {
            return false;
        }

        [$actualKey, $actualVal] = \TypePHP\Internal\Checker\ParamChecker::resolveTraversableItemTypes($iterable);

        if ($keyOp !== self::OP_NONE && $keyTypeNode !== null) {
            $effectiveKey = $actualKey;
            if ($effectiveKey === null && self::isUnkeyedGeneratorTraversableClass($className)) {
                $effectiveKey = TemplateManager::getSingletonIdentifierNode('non-negative-int');
            }
            if ($effectiveKey === null || ! TemplateManager::checkVariance($effectiveKey, $keyTypeNode, GenericTypeNode::VARIANCE_COVARIANT)) {
                return false;
            }
        }

        if ($valOp !== self::OP_NONE && $itemTypeNode !== null) {
            if ($actualVal === null || ! TemplateManager::checkVariance($actualVal, $itemTypeNode, GenericTypeNode::VARIANCE_COVARIANT)) {
                return false;
            }
        }

        return true;
    }

    private static function isUnkeyedGeneratorTraversableClass(string $className): bool
    {
        $cacheKey = $className . '::getIterator';
        if (isset(self::$unkeyedGeneratorCache[$cacheKey])) {
            return self::$unkeyedGeneratorCache[$cacheKey];
        }

        try {
            /** @var class-string<object> $className */
            $ref = new \ReflectionClass($className);
            if (! $ref->implementsInterface(\IteratorAggregate::class) || ! $ref->hasMethod('getIterator')) {
                return self::$unkeyedGeneratorCache[$cacheKey] = false;
            }

            return self::isUnkeyedGeneratorReflection($ref->getMethod('getIterator'), $cacheKey);
        } catch (\Throwable) {
            return self::$unkeyedGeneratorCache[$cacheKey] = false;
        }
    }

    private static function isUnkeyedGeneratorReflection(\ReflectionFunctionAbstract $func, string $cacheKey): bool
    {
        if (isset(self::$unkeyedGeneratorCache[$cacheKey])) {
            return self::$unkeyedGeneratorCache[$cacheKey];
        }

        if (! $func->isGenerator()) {
            return self::$unkeyedGeneratorCache[$cacheKey] = false;
        }

        $file = $func->getFileName();
        $start = $func->getStartLine();
        $end = $func->getEndLine();

        if ($file === false || $start === false || $end === false || $start < 1 || $end < $start || ! is_file($file)) {
            return self::$unkeyedGeneratorCache[$cacheKey] = false;
        }

        $lines = @file($file);
        if ($lines === false) {
            return self::$unkeyedGeneratorCache[$cacheKey] = false;
        }

        $slice = implode('', \array_slice($lines, $start - 1, $end - $start + 1));
        $tokens = @token_get_all("<?php\n" . $slice);

        $isClosure = $func->isClosure();
        if ($isClosure) {
            $funcTokenCount = 0;
            foreach ($tokens as $tok) {
                if (\is_array($tok) && $tok[0] === \T_FUNCTION) {
                    $funcTokenCount++;
                    if ($funcTokenCount > 1) {
                        return self::$unkeyedGeneratorCache[$cacheKey] = false;
                    }
                }
            }
        }

        $expectedName = $isClosure ? '' : strtolower($func->getShortName());
        $matchedFunc = false;
        $expectingName = false;
        $inBody = false;
        $braceDepth = 0;
        $sawYield = false;
        $inYield = false;
        $yieldDepth = 0;

        foreach ($tokens as $tok) {
            if (\is_string($tok)) {
                if (! $inBody) {
                    if ($expectingName) {
                        if ($tok !== '&') {
                            $expectingName = false;
                        }

                        continue;
                    }

                    if ($matchedFunc && $tok === '{') {
                        $inBody = true;
                        $braceDepth = 1;
                    }

                    continue;
                }

                if ($tok === '{') {
                    $braceDepth++;
                } elseif ($tok === '}') {
                    $braceDepth--;
                    if ($braceDepth <= 0) {
                        break;
                    }
                }

                if ($inYield) {
                    if ($tok === '(' || $tok === '[' || $tok === '{') {
                        $yieldDepth++;
                    } elseif ($tok === ')' || $tok === ']' || $tok === '}') {
                        if ($yieldDepth === 0) {
                            $inYield = false;
                        } else {
                            $yieldDepth--;
                        }
                    } elseif (($tok === ';' || $tok === ',') && $yieldDepth === 0) {
                        $inYield = false;
                    }
                }

                continue;
            }

            $tokId = $tok[0];
            if (! $inBody) {
                if (! $matchedFunc) {
                    if ($expectingName) {
                        if ($tokId === \T_WHITESPACE || $tokId === \T_COMMENT || $tokId === \T_DOC_COMMENT) {
                            continue;
                        }
                        if (strtolower($tok[1]) === $expectedName) {
                            $matchedFunc = true;
                        }
                        $expectingName = false;
                    } elseif ($tokId === \T_FUNCTION) {
                        if ($isClosure) {
                            $matchedFunc = true;
                        } else {
                            $expectingName = true;
                        }
                    }
                }

                continue;
            }

            if ($tokId === \T_CURLY_OPEN || $tokId === \T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                if ($inYield) {
                    $yieldDepth++;
                }

                continue;
            }

            if ($tokId === \T_YIELD_FROM || $tokId === \T_FUNCTION || $tokId === \T_FN || $tokId === \T_CLASS) {
                return self::$unkeyedGeneratorCache[$cacheKey] = false;
            }

            if ($tokId === \T_YIELD) {
                if ($inYield) {
                    return self::$unkeyedGeneratorCache[$cacheKey] = false;
                }
                $sawYield = true;
                $inYield = true;
                $yieldDepth = 0;

                continue;
            }

            if ($inYield) {
                if ($tokId === \T_DOUBLE_ARROW && $yieldDepth === 0) {
                    return self::$unkeyedGeneratorCache[$cacheKey] = false;
                } elseif ($tokId === \T_CLOSE_TAG && $yieldDepth === 0) {
                    $inYield = false;
                }
            }
        }

        return self::$unkeyedGeneratorCache[$cacheKey] = $sawYield;
    }

    /**
     * Resolves runtime-proven [keyType, valueType] for an iterable property `$object->$propName`
     * when its yielded keys/values are guaranteed to be validated by TypePHP.
     *
     * @return ?array{0: ?TypeNode, 1: ?TypeNode}
     */
    public static function resolveTrustedIterablePropTypes(object $object, string $propName): ?array
    {
        if (! \TypePHP\Internal\RuntimeTypeChecker::$onViolationThrow) {
            return null;
        }

        $className = $object::class;
        if (! isset(self::$trustedPropRefCache[$className]) || ! \array_key_exists($propName, self::$trustedPropRefCache[$className])) {
            $entry = null;

            try {
                $ref = new \ReflectionClass($className);
                while ($ref !== false) {
                    if ($ref->hasProperty($propName)) {
                        $prop = $ref->getProperty($propName);
                        if (
                            ! $prop->isStatic()
                            && ! (\PHP_VERSION_ID >= 80400 && $prop->isVirtual())
                            && ! (\PHP_VERSION_ID >= 80400 && $prop->hasHooks())
                            && (! $prop->isPublic() || $prop->isReadOnly())
                        ) {
                            $entry = $prop;
                        }

                        break;
                    }
                    $ref = $ref->getParentClass();
                }
            } catch (\Throwable) {
                $entry = null;
            }
            self::$trustedPropRefCache[$className][$propName] = $entry;
        }

        $prop = self::$trustedPropRefCache[$className][$propName];
        if ($prop === null) {
            return null;
        }

        if ((\PHP_VERSION_ID >= 80400 && $prop->isLazy($object)) || ! $prop->isInitialized($object)) {
            return null;
        }

        $propVal = $prop->getValue($object);
        if (\is_array($propVal)) {
            return \TypePHP\Internal\Checker\MemberAssignChecker::resolveTrustedArrayPropertyTypes($object, $propName);
        }

        if ($propVal instanceof IteratorProxy) {
            return [$propVal->keyType, $propVal->valType];
        }

        if ($propVal instanceof Generator) {
            if (self::$wrappedGenerators !== null && isset(self::$wrappedGenerators[$propVal])) {
                $meta = self::$wrappedGenerators[$propVal];

                return [$meta[2], $meta[5]];
            }

            if (! \TypePHP\Internal\RuntimeTypeChecker::$returnsEnabled) {
                return null;
            }

            [$actualKey, $actualVal, $funcKey, $genFunc] = \TypePHP\Internal\Checker\ParamChecker::resolveGeneratorInfo($propVal);
            if ($funcKey === null || $genFunc === null) {
                return null;
            }

            if (! isset(self::$instrumentedGeneratorFuncCache[$funcKey])) {
                $file = $genFunc->getFileName();
                $isInst = false;
                if (
                    $file !== false
                    && ! \TypePHP\Internal\Util\FileFilter::isFileExcluded($file)
                    && ! IgnoreManager::isFileIgnored($file)
                    && ! IgnoreManager::hasIgnoreDocTag($genFunc->getDocComment())
                ) {
                    $classIgnored = $genFunc instanceof \ReflectionMethod
                        && IgnoreManager::hasIgnoreDocTag($genFunc->getDeclaringClass()->getDocComment());
                    if (! $classIgnored) {
                        $contract = DocblockParser::parse($funcKey);
                        $isInst = ($contract['return'] !== null);
                    }
                }
                self::$instrumentedGeneratorFuncCache[$funcKey] = $isInst;
            }

            if (! self::$instrumentedGeneratorFuncCache[$funcKey]) {
                return null;
            }

            if ($actualKey === null && self::isUnkeyedGeneratorReflection($genFunc, $funcKey)) {
                $actualKey = TemplateManager::getSingletonIdentifierNode('non-negative-int');
            }

            return [$actualKey, $actualVal];
        }

        if ($propVal instanceof Traversable) {
            if (
                ! \TypePHP\Internal\RuntimeTypeChecker::$returnsEnabled
                || TemplateManager::$instanceTemplateBindings === null
                || ! isset(TemplateManager::$instanceTemplateBindings[$propVal])
            ) {
                return null;
            }

            $valClass = $propVal::class;
            if (
                isset(TemplateManager::$fallbackBoundClasses[$valClass])
                && TemplateManager::$fallbackBoundTemplates !== null
                && isset(TemplateManager::$fallbackBoundTemplates[$propVal])
            ) {
                return null;
            }

            if (! self::isInstrumentedTraversableClass($valClass)) {
                return null;
            }

            [$actualKey, $actualVal] = \TypePHP\Internal\Checker\ParamChecker::resolveTraversableItemTypes($propVal);
            if ($actualKey === null && self::isUnkeyedGeneratorTraversableClass($valClass)) {
                $actualKey = TemplateManager::getSingletonIdentifierNode('non-negative-int');
            }

            return [$actualKey, $actualVal];
        }

        return null;
    }

    private static function isInstrumentedTraversableClass(string $className): bool
    {
        if (isset(self::$instrumentedTraversableClassCache[$className])) {
            return self::$instrumentedTraversableClassCache[$className];
        }

        try {
            /** @var class-string<object> $className */
            $ref = new \ReflectionClass($className);
            $classFile = $ref->getFileName();
            if ($classFile === false || \TypePHP\Internal\Util\FileFilter::isFileExcluded($classFile) || IgnoreManager::isFileIgnored($classFile)) {
                return self::$instrumentedTraversableClassCache[$className] = false;
            }

            if (IgnoreManager::hasIgnoreDocTag($ref->getDocComment())) {
                return self::$instrumentedTraversableClassCache[$className] = false;
            }

            if ($ref->implementsInterface(\IteratorAggregate::class) && $ref->hasMethod('getIterator')) {
                $m = $ref->getMethod('getIterator');
                $mFile = $m->getFileName();
                if ($mFile === false || \TypePHP\Internal\Util\FileFilter::isFileExcluded($mFile) || IgnoreManager::isFileIgnored($mFile) || IgnoreManager::hasIgnoreDocTag($m->getDocComment())) {
                    return self::$instrumentedTraversableClassCache[$className] = false;
                }

                $contract = DocblockParser::parse($className . '::getIterator');

                return self::$instrumentedTraversableClassCache[$className] = ($contract['return'] !== null);
            }

            if ($ref->implementsInterface(Iterator::class) && $ref->hasMethod('current') && $ref->hasMethod('key')) {
                foreach (['current', 'key'] as $mName) {
                    $m = $ref->getMethod($mName);
                    $mFile = $m->getFileName();
                    if ($mFile === false || \TypePHP\Internal\Util\FileFilter::isFileExcluded($mFile) || IgnoreManager::isFileIgnored($mFile) || IgnoreManager::hasIgnoreDocTag($m->getDocComment())) {
                        return self::$instrumentedTraversableClassCache[$className] = false;
                    }
                }

                $contract = DocblockParser::parse($className . '::current');

                return self::$instrumentedTraversableClassCache[$className] = ($contract['return'] !== null);
            }
        } catch (\Throwable) {
            return self::$instrumentedTraversableClassCache[$className] = false;
        }

        return self::$instrumentedTraversableClassCache[$className] = false;
    }

    /**
     * @return array{0: ?TypeNode, 1: ?TypeNode, 2: ?TypeNode}|null
     */
    public static function resolveKeyAndItemTypes(
        string $effectiveFunction,
        string $paramName,
        ?object $thisObj,
        TypeValidatorRegistry $registry
    ): ?array {
        if (! isset(self::$iterablePlanCache[$effectiveFunction]) || ! \array_key_exists($paramName, self::$iterablePlanCache[$effectiveFunction])) {
            $contract = DocblockParser::parse($effectiveFunction);
            $typeNode = ($paramName === 'return') ? ($contract['return'] ?? null) : ($contract['types'][$paramName] ?? null);

            if ($typeNode === null) {
                self::$iterablePlanCache[$effectiveFunction][$paramName] = null;

                return null;
            }

            $templates = [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];

            self::$iterablePlanCache[$effectiveFunction][$paramName] = [
                'typeNode' => $typeNode,
                'aliases' => $contract['aliases'] ?? [],
                'templates' => $templates,
                'hasMethodTemplates' => ($contract['templates'] ?? []) !== [],
                'hasConditionals' => ConditionalChecker::containsConditional($typeNode),
                'isDynamic' => str_contains((string) $typeNode, 'static') || str_contains((string) $typeNode, '$this'),
            ];
        }

        $plan = self::$iterablePlanCache[$effectiveFunction][$paramName];
        if ($plan === null) {
            return null;
        }

        $templates = $plan['templates'];
        $boundTemplates = [];
        if ($templates !== []) {
            $boundTemplates = ($thisObj !== null && ! $plan['hasMethodTemplates'])
                ? TemplateManager::getInstanceBindingsFast($thisObj)
                : TemplateManager::getBoundTemplates($effectiveFunction, $thisObj, $templates);
        }

        $sig = null;
        if (! $plan['hasConditionals'] && ! $plan['isDynamic'] && \count($boundTemplates) <= 2) {
            if ($boundTemplates === []) {
                $sig = '';
            } elseif (\count($boundTemplates) === 1) {
                $firstKey = (string) array_key_first($boundTemplates);
                $first = $boundTemplates[$firstKey];
                $sig = $firstKey . '=' . ($first instanceof IdentifierTypeNode ? $first->name : (string) $first);
            } else {
                $sig = '';
                foreach ($boundTemplates as $k => $v) {
                    $sig .= $k . '=' . ($v instanceof IdentifierTypeNode ? $v->name : (string) $v) . '|';
                }
            }

            if (isset(self::$resolvedIterableCache[$effectiveFunction][$paramName]) && \array_key_exists($sig, self::$resolvedIterableCache[$effectiveFunction][$paramName])) {
                return self::$resolvedIterableCache[$effectiveFunction][$paramName][$sig];
            }
        }

        $typeNode = $plan['typeNode'];

        if ($plan['hasConditionals']) {
            $typeNode = ConditionalChecker::resolve($typeNode, [], $boundTemplates, $registry, $effectiveFunction);
        }

        if ($boundTemplates !== [] || $templates !== []) {
            $subNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $templates);
            if ($subNode !== $typeNode || $plan['isDynamic']) {
                $typeNode = SpecialTypeResolver::resolve($subNode, $effectiveFunction, $thisObj);
            }
        } elseif ($plan['isDynamic']) {
            $typeNode = SpecialTypeResolver::resolve($typeNode, $effectiveFunction, $thisObj);
        }

        if (ConditionalChecker::containsConditional($typeNode)) {
            $typeNode = ConditionalChecker::resolve($typeNode, [], $boundTemplates, $registry, $effectiveFunction);
            if ($boundTemplates !== [] || $templates !== []) {
                $typeNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $templates);
                $typeNode = SpecialTypeResolver::resolve($typeNode, $effectiveFunction, $thisObj);
            }
        }

        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof UnionTypeNode) {
            $nonNullNode = null;
            $nonNullCount = 0;
            foreach ($typeNode->types as $member) {
                if ($member instanceof IdentifierTypeNode && strtolower($member->name) === 'null') {
                    continue;
                }
                $nonNullCount++;
                $nonNullNode = $member;
            }
            if ($nonNullCount === 1 && $nonNullNode !== null) {
                $typeNode = $nonNullNode;
            }
        }

        $baseName = '';
        if ($typeNode instanceof IdentifierTypeNode) {
            $baseName = strtolower(ltrim($typeNode->name, '\\'));
        } elseif ($typeNode instanceof GenericTypeNode) {
            $baseName = strtolower(ltrim((string) $typeNode->type, '\\'));
        }

        $result = null;
        if (isset(self::STANDARD_ITERABLES[$baseName])) {
            [$keyTypeNode, $itemTypeNode, $sendTypeNode] = self::extractKeyAndItemTypeNodes($typeNode, $plan['aliases']);
            if (! self::isUnconstrainedKey($keyTypeNode) || ! self::isUnconstrained($itemTypeNode) || ! self::isUnconstrained($sendTypeNode)) {
                $result = [$keyTypeNode, $itemTypeNode, $sendTypeNode];
            }
        }

        if ($sig !== null) {
            self::$resolvedIterableCache[$effectiveFunction][$paramName][$sig] = $result;
        }

        return $result;
    }

    /**
     * Checks if a key type node is absent or covers all possible collection keys (mixed, array-key, or any scalar/object).
     */
    private static function isUnconstrainedKey(?TypeNode $node): bool
    {
        if ($node === null) {
            return true;
        }

        if ($node instanceof IdentifierTypeNode) {
            $lower = strtolower($node->name);

            return \in_array($lower, ['mixed', 'array-key'], true);
        }

        if ($node instanceof UnionTypeNode) {
            $types = [];
            foreach ($node->types as $t) {
                if ($t instanceof IdentifierTypeNode) {
                    $types[strtolower($t->name)] = true;
                }
            }

            if (isset($types['mixed']) || isset($types['array-key'])) {
                return true;
            }

            if (isset($types['string'], $types['int'], $types['bool'], $types['float'], $types['object'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if a type node is absent or unconstrained mixed.
     */
    private static function isUnconstrained(?TypeNode $node): bool
    {
        if ($node === null) {
            return true;
        }

        return $node instanceof IdentifierTypeNode && strtolower($node->name) === 'mixed';
    }

    /**
     * Extracts key, value, and send (TSend) TypeNodes from an iterable type node AST or type alias.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     *
     * @return array{?TypeNode, ?TypeNode, ?TypeNode}
     */
    private static function extractKeyAndItemTypeNodes(?TypeNode $typeNode, array $aliases): array
    {
        if ($typeNode instanceof IdentifierTypeNode && isset($aliases[$typeNode->name])) {
            $aliasEntry = $aliases[$typeNode->name];
            $typeNode = $aliasEntry instanceof GenericTypeAlias
                ? DocblockParser::substituteAliases($typeNode, $aliases)
                : $aliasEntry;
        }

        $itemTypeNode = null;
        $keyTypeNode = null;
        $sendTypeNode = null;

        if ($typeNode instanceof GenericTypeNode) {
            $typesCount = \count($typeNode->genericTypes);
            if ($typesCount === 1) {
                $itemTypeNode = $typeNode->genericTypes[0];
            } elseif ($typesCount === 2) {
                $keyTypeNode = $typeNode->genericTypes[0];
                $itemTypeNode = $typeNode->genericTypes[1];
            } elseif ($typesCount >= 3) {
                $keyTypeNode = $typeNode->genericTypes[0];
                $itemTypeNode = $typeNode->genericTypes[1];
                $sendTypeNode = $typeNode->genericTypes[2];
            }
        } elseif ($typeNode instanceof ArrayTypeNode) {
            $itemTypeNode = $typeNode->type;
        }

        return [$keyTypeNode, $itemTypeNode, $sendTypeNode];
    }

    /**
     * Compiles a key or value TypeNode into an integer opcode and auxiliary payload
     * synchronized with IteratorProxy::OP_*.
     *
     * @return array{0: int, 1: string|int|array<int, string>|null}
     */
    private static function compileFastOp(?TypeNode $typeNode, bool $isKey): array
    {
        if ($typeNode === null) {
            return [self::OP_NONE, null];
        }

        if ($typeNode instanceof TemplateDeclarationTypeNode) {
            return [self::OP_FALLBACK, null];
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            $name = $typeNode->name;
            $lower = strtolower($name);
            if ($lower === 'mixed') {
                return [self::OP_NONE, null];
            }

            return match ($lower) {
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
                default => (
                    $typeNode->getAttribute('typephp_recursive_alias') === null
                    && ! SpecialTypeResolver::isBuiltInTypeKeyword($name)
                    && \TypePHP\Internal\Util\ClassNameValidator::isValid($name)
                ) ? [self::OP_CLASS, $name] : [self::OP_FALLBACK, null],
            };
        }

        if ($typeNode instanceof UnionTypeNode) {
            $mask = self::compilePrimitiveUnionMask($typeNode);
            if ($mask === (self::BIT_INT | self::BIT_STRING)) {
                return [self::OP_ARRAY_KEY, null];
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

    private static function compilePrimitiveUnionMask(?TypeNode $node): int
    {
        if (! ($node instanceof UnionTypeNode)) {
            return 0;
        }

        $mask = 0;
        foreach ($node->types as $member) {
            if (! ($member instanceof IdentifierTypeNode)) {
                return 0;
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
                return 0;
            }

            $mask |= $bit;
        }

        return $mask;
    }

    /**
     * Builds a validation closure to check yielded keys and values during iteration.
     *
     * @return \Closure(mixed, mixed): void
     */
    private static function createValidationCallback(
        TypeValidatorRegistry $registry,
        ?TypeNode $keyTypeNode,
        ?TypeNode $itemTypeNode,
        string $prefix,
        string $function = ''
    ): \Closure {
        if ($keyTypeNode instanceof TemplateDeclarationTypeNode) {
            return function (mixed $key, mixed $value) use ($registry, $keyTypeNode, $itemTypeNode, $prefix, $function): void {
                $err = GenericValidator::validateDependentSingleEntry(
                    $key,
                    $value,
                    $keyTypeNode,
                    $itemTypeNode,
                    "$prefix key",
                    "$prefix value",
                    $registry
                );
                if ($err !== null) {
                    if ($function !== '' ? CallerBoundaryResolver::shouldBypass($function) : (Config::isVendorBoundaryOnlyEnabled() && CallerBoundaryResolver::isCallerVendor())) {
                        return;
                    }
                    if (IgnoreManager::isCallerIgnored()) {
                        return;
                    }

                    $handled = ViolationCollector::handle($err, 'yield', null, function: $function);
                    if ($handled instanceof ErrorMessage) {
                        throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
                    }
                }
            };
        }

        $keyName = $keyTypeNode instanceof IdentifierTypeNode ? strtolower($keyTypeNode->name) : null;
        if ($keyName === 'mixed') {
            $keyTypeNode = null;
        }
        $valName = $itemTypeNode instanceof IdentifierTypeNode ? strtolower($itemTypeNode->name) : null;
        if ($valName === 'mixed') {
            $itemTypeNode = null;
        }

        $keyMask = self::compilePrimitiveUnionMask($keyTypeNode);
        $valMask = self::compilePrimitiveUnionMask($itemTypeNode);
        $valGenericSpec = ($itemTypeNode instanceof GenericTypeNode)
            ? TemplateManager::getFastGenericSpec($itemTypeNode)
            : null;
        $valClass = (
            $valName !== null
            && ! \in_array($valName, ['int', 'integer', 'string', 'bool', 'boolean', 'float', 'double', 'array', 'object', 'mixed'], true)
            && $itemTypeNode instanceof IdentifierTypeNode
            && $itemTypeNode->getAttribute('typephp_recursive_alias') === null
            && ! SpecialTypeResolver::isBuiltInTypeKeyword($itemTypeNode->name)
            && \TypePHP\Internal\Util\ClassNameValidator::isValid($itemTypeNode->name)
        ) ? $itemTypeNode->name : null;

        return function (mixed $key, mixed $value) use ($registry, $keyTypeNode, $itemTypeNode, $keyName, $valName, $keyMask, $valMask, $valGenericSpec, $valClass, $prefix, $function): void {
            if ($keyTypeNode !== null) {
                $keyOk = $keyMask !== 0
                    ? (
                        (\is_string($key) && ($keyMask & self::BIT_STRING) !== 0)
                        || (\is_int($key) && ($keyMask & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                        || (\is_object($key) && ($keyMask & self::BIT_OBJECT) !== 0)
                        || (\is_bool($key) && ($keyMask & self::BIT_BOOL) !== 0)
                        || (\is_float($key) && ($keyMask & self::BIT_FLOAT) !== 0)
                        || ($key === null && ($keyMask & self::BIT_NULL) !== 0)
                        || (\is_array($key) && ($keyMask & self::BIT_ARRAY) !== 0)
                    )
                    : match ($keyName) {
                        'int', 'integer' => \is_int($key),
                        'string' => \is_string($key),
                        'array-key' => \is_int($key) || \is_string($key),
                        'non-negative-int', 'unsigned-int' => \is_int($key) && $key >= 0,
                        'positive-int' => \is_int($key) && $key > 0,
                        'non-empty-string' => \is_string($key) && $key !== '',
                        default => false,
                    };

                if (! $keyOk) {
                    $err = $registry->validate($key, $keyTypeNode, '');
                    if ($err !== null) {
                        if ($function !== '' ? CallerBoundaryResolver::shouldBypass($function) : (Config::isVendorBoundaryOnlyEnabled() && CallerBoundaryResolver::isCallerVendor())) {
                            return;
                        }
                        if (IgnoreManager::isCallerIgnored()) {
                            return;
                        }

                        $fullErr = ErrorFactory::createError("$prefix key" . $err->getMessage());
                        $handled = ViolationCollector::handle($fullErr, 'yield', null, function: $function);
                        if ($handled instanceof ErrorMessage) {
                            throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                        }
                    }
                }
            }

            if ($itemTypeNode !== null) {
                if ($valGenericSpec !== null) {
                    $valOk = \is_object($value)
                        && ($value instanceof $valGenericSpec[0])
                        && TemplateManager::$instanceTemplateBindings !== null
                        && ($b = TemplateManager::$instanceTemplateBindings[$value] ?? null) !== null
                        && ($b0 = $b[$valGenericSpec[1]] ?? null) instanceof IdentifierTypeNode
                        && $b0->name === $valGenericSpec[2]
                        && (! isset($valGenericSpec[3]) || (($b1 = $b[$valGenericSpec[3]] ?? null) instanceof IdentifierTypeNode && $b1->name === $valGenericSpec[4]))
                        && (TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$value]));
                } elseif ($valClass !== null) {
                    $valOk = \is_object($value) && ($value instanceof $valClass);
                } elseif ($valMask !== 0) {
                    $valOk = (\is_string($value) && ($valMask & self::BIT_STRING) !== 0)
                        || (\is_int($value) && ($valMask & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                        || (\is_object($value) && ($valMask & self::BIT_OBJECT) !== 0)
                        || (\is_bool($value) && ($valMask & self::BIT_BOOL) !== 0)
                        || (\is_float($value) && ($valMask & self::BIT_FLOAT) !== 0)
                        || ($value === null && ($valMask & self::BIT_NULL) !== 0)
                        || (\is_array($value) && ($valMask & self::BIT_ARRAY) !== 0);
                } else {
                    $valOk = match ($valName) {
                        'int', 'integer' => \is_int($value),
                        'string' => \is_string($value),
                        'bool', 'boolean' => \is_bool($value),
                        'float', 'double' => \is_float($value) || \is_int($value),
                        'non-negative-int', 'unsigned-int' => \is_int($value) && $value >= 0,
                        'positive-int' => \is_int($value) && $value > 0,
                        'non-empty-string' => \is_string($value) && $value !== '',
                        'array' => \is_array($value),
                        'object' => \is_object($value),
                        default => false,
                    };
                }

                if (! $valOk) {
                    $err = $registry->validate($value, $itemTypeNode, '');
                    if ($err !== null) {
                        if ($function !== '' ? CallerBoundaryResolver::shouldBypass($function) : (Config::isVendorBoundaryOnlyEnabled() && CallerBoundaryResolver::isCallerVendor())) {
                            return;
                        }
                        if (IgnoreManager::isCallerIgnored()) {
                            return;
                        }

                        $fullErr = ErrorFactory::createError("$prefix value" . $err->getMessage());
                        $handled = ViolationCollector::handle($fullErr, 'yield', null, function: $function);
                        if ($handled instanceof ErrorMessage) {
                            throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                        }
                    }
                }
            }
        };
    }

    /**
     * Builds a validation closure to enforce TSend on values sent into a wrapped Generator.
     *
     * @return (\Closure(mixed): void)|null
     */
    private static function createSendValidationCallback(
        TypeValidatorRegistry $registry,
        ?TypeNode $sendTypeNode,
        string $function = ''
    ): ?\Closure {
        if ($sendTypeNode === null || self::isUnconstrained($sendTypeNode)) {
            return null;
        }

        $context = ($function !== '' ? "{$function}(): " : '') . 'Generator sent value (TSend)';

        return static function (mixed $sent) use ($registry, $sendTypeNode, $context, $function): void {
            if ($sent === null) {
                return;
            }

            $err = $registry->validate($sent, $sendTypeNode, $context);
            if ($err !== null) {
                if ($function !== '' ? CallerBoundaryResolver::shouldBypass($function) : (Config::isVendorBoundaryOnlyEnabled() && CallerBoundaryResolver::isCallerVendor())) {
                    return;
                }
                if (IgnoreManager::isCallerIgnored()) {
                    return;
                }

                $handled = ViolationCollector::handle($err, 'send', null, function: $function);
                if ($handled instanceof ErrorMessage) {
                    throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
                }
            }
        };
    }

    /**
     * @param iterable<mixed, mixed> $iterable
     * @param \Closure(mixed, mixed): void $typeCheckCallback
     * @param string|int|array<int, string>|null $keyExtra
     * @param string|int|array<int, string>|null $valExtra
     * @param (\Closure(mixed): void)|null $sendCheckCallback
     *
     * @return Generator<mixed, mixed>
     */
    private static function wrapGenerator(
        iterable $iterable,
        \Closure $typeCheckCallback,
        int $keyOp = self::OP_FALLBACK,
        string|int|array|null $keyExtra = null,
        int $valOp = self::OP_FALLBACK,
        string|int|array|null $valExtra = null,
        ?\Closure $sendCheckCallback = null,
    ): Generator {
        if ($iterable instanceof Generator) {
            while ($iterable->valid()) {
                $key = $iterable->key();
                $value = $iterable->current();
                $keyOk = ($keyOp === self::OP_NONE) || match ($keyOp) {
                    self::OP_INT => \is_int($key),
                    self::OP_STRING => \is_string($key),
                    self::OP_NON_NEGATIVE_INT => \is_int($key) && $key >= 0,
                    self::OP_POSITIVE_INT => \is_int($key) && $key > 0,
                    self::OP_NON_EMPTY_STRING => \is_string($key) && $key !== '',
                    self::OP_ARRAY_KEY => \is_int($key) || \is_string($key),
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
                $valOk = $keyOk && match ($valOp) {
                    self::OP_NONE => true,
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
                if (! $valOk) {
                    $typeCheckCallback($key, $value);
                }

                try {
                    $sent = yield $key => $value;
                } catch (\Throwable $e) {
                    $iterable->throw($e);

                    continue;
                }

                if ($sendCheckCallback !== null && $sent !== null) {
                    $sendCheckCallback($sent);
                }

                $iterable->send($sent);
            }

            try {
                return $iterable->getReturn();
            } catch (\Exception) {
                return null;
            }
        }

        foreach ($iterable as $key => $value) {
            $typeCheckCallback($key, $value);
            yield $key => $value;
        }
    }

    /**
     * Extracts the unique matching Traversable/iterable TypeNode from a direct, nullable, or union TypeNode.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     */
    private static function extractTraversableTypeNode(TypeNode $typeNode, mixed $iterable = null, array $aliases = []): ?TypeNode
    {
        /** @var list<TypeNode> $matches */
        $matches = [];
        $hasOtherMatchingBranch = false;
        self::collectTraversableBranches($typeNode, $iterable, $aliases, $matches, $hasOtherMatchingBranch);

        if ($hasOtherMatchingBranch) {
            return null;
        }

        if (\count($matches) === 1) {
            return $matches[0];
        }

        if (\count($matches) > 1) {
            [$firstKey, $firstItem, $firstSend] = self::extractKeyAndItemTypeNodes($matches[0], $aliases);
            $firstKeyStr = $firstKey !== null ? (string) $firstKey : '';
            $firstItemStr = $firstItem !== null ? (string) $firstItem : '';
            $firstSendStr = $firstSend !== null ? (string) $firstSend : '';

            for ($i = 1, $count = \count($matches); $i < $count; $i++) {
                [$k, $v, $s] = self::extractKeyAndItemTypeNodes($matches[$i], $aliases);
                if (
                    ($k !== null ? (string) $k : '') !== $firstKeyStr
                    || ($v !== null ? (string) $v : '') !== $firstItemStr
                    || ($s !== null ? (string) $s : '') !== $firstSendStr
                ) {
                    return null;
                }
            }

            return $matches[0];
        }

        return null;
    }

    /**
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param list<TypeNode> $matches
     */
    private static function collectTraversableBranches(
        TypeNode $typeNode,
        mixed $iterable,
        array $aliases,
        array &$matches,
        bool &$hasOtherMatchingBranch
    ): void {
        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof IdentifierTypeNode && isset($aliases[$typeNode->name])) {
            $aliasEntry = $aliases[$typeNode->name];
            $typeNode = $aliasEntry instanceof GenericTypeAlias
                ? DocblockParser::substituteAliases($typeNode, $aliases)
                : $aliasEntry;
            while ($typeNode instanceof NullableTypeNode) {
                $typeNode = $typeNode->type;
            }
        }

        if ($typeNode instanceof UnionTypeNode) {
            foreach ($typeNode->types as $member) {
                self::collectTraversableBranches($member, $iterable, $aliases, $matches, $hasOtherMatchingBranch);
            }

            return;
        }

        $baseName = '';
        if ($typeNode instanceof IdentifierTypeNode) {
            $baseName = strtolower(ltrim($typeNode->name, '\\'));
        } elseif ($typeNode instanceof GenericTypeNode) {
            $baseName = strtolower(ltrim((string) $typeNode->type, '\\'));
        }

        if ($baseName !== '' && isset(self::STANDARD_ITERABLES[$baseName])) {
            if (self::traversableBranchMatchesValue($baseName, $iterable)) {
                $matches[] = $typeNode;
            }

            return;
        }

        if ($iterable instanceof Traversable && self::nonStandardBranchMatchesTraversable($typeNode, $iterable)) {
            $hasOtherMatchingBranch = true;
        }
    }

    /**
     * @param Traversable<mixed, mixed> $iterable
     */
    private static function nonStandardBranchMatchesTraversable(TypeNode $typeNode, Traversable $iterable): bool
    {
        if ($typeNode instanceof IdentifierTypeNode) {
            $name = ltrim($typeNode->name, '\\');
            $lower = strtolower($name);

            if ($lower === 'object' || $lower === 'mixed') {
                return true;
            }

            return ! SpecialTypeResolver::isBuiltInTypeKeyword($name) && ($iterable instanceof $name);
        }

        if ($typeNode instanceof GenericTypeNode) {
            $name = ltrim((string) $typeNode->type, '\\');
            $lower = strtolower($name);

            if ($lower === 'object' || $lower === 'mixed') {
                return true;
            }

            return ! SpecialTypeResolver::isBuiltInTypeKeyword($name) && ($iterable instanceof $name);
        }

        return $typeNode instanceof ObjectShapeNode || $typeNode instanceof IntersectionTypeNode;
    }

    private static function traversableBranchMatchesValue(string $baseName, mixed $iterable): bool
    {
        if (! ($iterable instanceof Traversable)) {
            return true;
        }

        return match ($baseName) {
            'iterable', 'traversable' => true,
            'iterator' => $iterable instanceof Iterator,
            'generator' => $iterable instanceof Generator,
            default => false,
        };
    }
}
