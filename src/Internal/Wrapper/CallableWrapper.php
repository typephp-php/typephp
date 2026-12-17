<?php

declare(strict_types=1);

namespace TypePHP\Internal\Wrapper;

use Closure;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeParameterNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use ReflectionFunction;
use TypeError;
use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Internal\Checker\ConditionalChecker;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Diagnostic\TypeFormatter;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\GenericTypeAlias;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Generics\TemplateSubstitutor;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Resolver\CallerBoundaryResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\IgnoreManager;
use TypePHP\Internal\Validator\TypeValidatorRegistry;

/**
 * Wraps callables to enforce argument and return type contracts dynamically at runtime.
 *
 * @internal
 */
final class CallableWrapper
{
    private const OP_FALLBACK = 0;

    private const OP_INT = 1;

    private const OP_STRING = 2;

    private const OP_BOOL = 3;

    private const OP_FLOAT = 4;

    private const OP_ARRAY = 5;

    private const OP_OBJECT = 6;

    private const OP_ARRAY_KEY = 7;

    private const OP_NON_NEGATIVE_INT = 8;

    private const OP_POSITIVE_INT = 9;

    private const OP_NON_EMPTY_STRING = 10;

    private const OP_CLASS = 11;

    private const OP_GENERIC_1 = 12;

    private const OP_GENERIC_2 = 13;

    private const OP_MASK = 14;

    private const BIT_INT = 1;

    private const BIT_STRING = 2;

    private const BIT_BOOL = 4;

    private const BIT_FLOAT = 8;

    private const BIT_OBJECT = 16;

    private const BIT_NULL = 32;

    private const BIT_ARRAY = 64;

    private const UNSET_ARG = "\0__typephp_unset__\0";

    /**
     * Tracks closures already created by CallableWrapper to prevent redundant nested wrapping.
     *
     * @var \WeakMap<Closure, array{0: CallableTypeNode, 1: string, 2: callable}>|null
     */
    private static ?\WeakMap $wrappedClosures = null;

    /**
     * Tracks pure forwarding arrow functions (e.g. `fn ($v, $k) => $transform($v, $k)`) pointing to an
     * already-wrapped closure along with their outer-to-inner parameter index map.
     *
     * @var \WeakMap<Closure, array{0: Closure, 1: list<int>}>|null
     */
    private static ?\WeakMap $forwardingClosures = null;

    /**
     * Cache for monomorphized callable AST nodes by function, parameter name, and argument signature:
     * [$function][$paramName][$argTypesSignature] => CallableTypeNode.
     *
     * @var array<string, array<string, array<string, CallableTypeNode>>>
     */
    private static array $specializedCallableCache = [];

    /**
     * Per-function/parameter metadata cache to avoid repeated parsing and conditional checks.
     *
     * @var array<string, array<string, ?array{
     *     typeNode: TypeNode,
     *     templates: array<string, TemplateTagValueNode>,
     *     hasMethodTemplates: bool,
     *     hasConditionals: bool,
     *     isDynamic: bool
     * }>>
     */
    private static array $callablePlanCache = [];

    /**
     * Cache for resolved non-conditional callable TypeNodes keyed by [$effectiveFunction][$paramName][$sig].
     *
     * @var array<string, array<string, array<string, TypeNode>>>
     */
    private static array $wrappedNodeCache = [];

    /**
     * Compiled dispatcher plan cache per CallableTypeNode to avoid repeating parameter loops
     * and compileFastCallableOp() calls on every wrapCallable() invocation.
     *
     * @var \WeakMap<CallableTypeNode, array{
     *     hasAnyRef: bool,
     *     isVariadicRef: bool,
     *     refMode: int,
     *     hasVariadic: bool,
     *     paramChecks: list<array{0: int, 1: TypeNode, 2: string, 3: int, 4: string|int|array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null}>,
     *     isVoidOrMixedReturn: bool,
     *     retIsCallable: bool,
     *     retOp: int,
     *     retExtra: string|int|array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     * }>|null
     */
    private static ?\WeakMap $dispatcherPlanCache = null;

    public static function reset(): void
    {
        self::$specializedCallableCache = [];
        self::$callablePlanCache = [];
        self::$wrappedNodeCache = [];
        self::$wrappedClosures = null;
        self::$forwardingClosures = null;
        self::$dispatcherPlanCache = null;
    }

    /**
     * Registers a pure forwarding arrow function (`fn ($a, $b) => $target($a, $b)`) when `$target`
     * is already wrapped by CallableWrapper, allowing downstream wrapTypeNode() calls to skip
     * redundant outer dispatcher closures when the inner contract subsumes the outer one.
     *
     * @param list<int> $argMap
     */
    public static function registerForwardingClosure(Closure $wrapper, mixed $target, array $argMap): Closure
    {
        if ($target instanceof Closure && self::$wrappedClosures !== null && isset(self::$wrappedClosures[$target])) {
            self::$forwardingClosures ??= new \WeakMap();
            self::$forwardingClosures[$wrapper] = [$target, $argMap];
        }

        return $wrapper;
    }

    /**
     * Returns the reified CallableTypeNode contract for a closure wrapped by CallableWrapper, if any.
     */
    public static function getWrappedCallableTypeNode(Closure $closure): ?CallableTypeNode
    {
        if (self::$wrappedClosures !== null && isset(self::$wrappedClosures[$closure])) {
            return self::$wrappedClosures[$closure][0];
        }

        return null;
    }

    /**
     * Safely checks if a value is callable without triggering PHP 8.2+ deprecation warnings
     * on partially supported callables (e.g. 'static::method', ['static', 'method']).
     */
    public static function isCallable(mixed $value): bool
    {
        if ($value instanceof Closure) {
            return true;
        }

        if (\is_object($value)) {
            return method_exists($value, '__invoke');
        }

        if (\is_string($value)) {
            if ($value === '' || str_starts_with($value, 'static::') || str_starts_with($value, 'self::') || str_starts_with($value, 'parent::')) {
                return false;
            }

            return \is_callable($value);
        }

        if (\is_array($value)) {
            if (! isset($value[0], $value[1]) || \count($value) !== 2) {
                return false;
            }

            if (\is_string($value[0]) && \in_array(strtolower($value[0]), ['static', 'self', 'parent'], true)) {
                return false;
            }

            return \is_callable($value);
        }

        return false;
    }

    /**
     * Resolves callable contract metadata for a function parameter or return value and wraps the callable.
     *
     * @param ?array{0: string, 1: list<'key'|'val'>} $loopArgTrust
     */
    public static function wrap(
        string $function,
        string $paramName,
        mixed $callable,
        TypeValidatorRegistry $registry,
        object|string|null $thisOrClass = null,
        ?string $effectiveFunction = null,
        ?array $loopArgTrust = null
    ): mixed {
        if ($callable === null || (! \is_array($callable) && ! self::isCallable($callable))) {
            return $callable;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;
        if ($effectiveFunction === null) {
            $effectiveFunction = $thisOrClass !== null
                ? \TypePHP\Internal\Checker\ParamChecker::resolveEffectiveFunction($function, $thisOrClass, $thisObj)
                : $function;
        }

        $typeNode = self::resolveCallableParamTypeNode($effectiveFunction, $paramName, $thisObj, $registry);
        if ($typeNode === null) {
            return $callable;
        }

        $prefix = ($paramName === 'return') ? "$function(): Return value" : "$function(): Callback \$$paramName";

        if (self::isCallable($callable)) {
            $provenArgTypes = null;
            if ($loopArgTrust !== null && $thisObj !== null) {
                $propTypes = IterableWrapper::resolveTrustedIterablePropTypes($thisObj, $loopArgTrust[0]);
                if ($propTypes !== null) {
                    $resolvedArgs = [];
                    $allKnown = true;
                    foreach ($loopArgTrust[1] as $part) {
                        $t = $part === 'key' ? $propTypes[0] : $propTypes[1];
                        if ($t === null) {
                            $allKnown = false;

                            break;
                        }
                        $resolvedArgs[] = $t;
                    }
                    if ($allKnown && $resolvedArgs !== []) {
                        $provenArgTypes = $resolvedArgs;
                    }
                }
            }

            return self::wrapTypeNode($typeNode, $callable, $prefix, $registry, $function, $paramName, $provenArgTypes);
        }

        if (\is_array($callable)) {
            $unwrappedNode = $typeNode;
            while ($unwrappedNode instanceof NullableTypeNode) {
                $unwrappedNode = $unwrappedNode->type;
            }
            if ($unwrappedNode instanceof UnionTypeNode) {
                $nonNullNode = null;
                $nonNullCount = 0;
                foreach ($unwrappedNode->types as $member) {
                    if ($member instanceof IdentifierTypeNode && strtolower($member->name) === 'null') {
                        continue;
                    }
                    $nonNullCount++;
                    $nonNullNode = $member;
                }
                if ($nonNullCount === 1 && $nonNullNode !== null) {
                    $unwrappedNode = $nonNullNode;
                }
            }

            $innerCallableTypeNode = null;

            if ($unwrappedNode instanceof GenericTypeNode && \in_array(strtolower((string) $unwrappedNode->type), ['list', 'array', 'iterable'], strict: true)) {
                $innerCallableTypeNode = $unwrappedNode->genericTypes[1] ?? $unwrappedNode->genericTypes[0] ?? null;
            } elseif ($unwrappedNode instanceof ArrayTypeNode) {
                $innerCallableTypeNode = $unwrappedNode->type;
            }

            if ($innerCallableTypeNode instanceof CallableTypeNode) {
                $wrappedArray = [];
                foreach ($callable as $k => $item) {
                    if (self::isCallable($item)) {
                        $itemPrefix = $prefix . (\is_int($k) ? "[$k]" : "['$k']");
                        $wrappedArray[$k] = self::wrapTypeNode($innerCallableTypeNode, $item, $itemPrefix, $registry, $function, $paramName);
                    } else {
                        $wrappedArray[$k] = $item;
                    }
                }

                return $wrappedArray;
            }
        }

        return $callable;
    }

    /**
     * @return array{0: int, 1: string|int|array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null}
     */
    private static function compileFastCallableOp(TypeNode $typeNode): array
    {
        if ($typeNode instanceof IdentifierTypeNode) {
            $name = $typeNode->name;
            $op = match (strtolower($name)) {
                'int', 'integer' => self::OP_INT,
                'string' => self::OP_STRING,
                'bool', 'boolean' => self::OP_BOOL,
                'float', 'double' => self::OP_FLOAT,
                'array' => self::OP_ARRAY,
                'object' => self::OP_OBJECT,
                'array-key' => self::OP_ARRAY_KEY,
                'non-negative-int', 'unsigned-int' => self::OP_NON_NEGATIVE_INT,
                'positive-int' => self::OP_POSITIVE_INT,
                'non-empty-string' => self::OP_NON_EMPTY_STRING,
                default => self::OP_FALLBACK,
            };

            if ($op !== self::OP_FALLBACK) {
                return [$op, null];
            }

            if (
                $typeNode->getAttribute('typephp_recursive_alias') === null
                && ! SpecialTypeResolver::isBuiltInTypeKeyword($name)
                && \TypePHP\Internal\Util\ClassNameValidator::isValid($name)
            ) {
                return [self::OP_CLASS, $name];
            }

            return [self::OP_FALLBACK, null];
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

        if ($typeNode instanceof GenericTypeNode) {
            $spec = TemplateManager::getFastGenericSpec($typeNode);
            if ($spec !== null) {
                return [\count($spec) === 3 ? self::OP_GENERIC_1 : self::OP_GENERIC_2, $spec];
            }
        }

        return [self::OP_FALLBACK, null];
    }

    private static function resolveCallableParamTypeNode(
        string $effectiveFunction,
        string $paramName,
        ?object $thisObj,
        TypeValidatorRegistry $registry
    ): ?TypeNode {
        if (! isset(self::$callablePlanCache[$effectiveFunction]) || ! \array_key_exists($paramName, self::$callablePlanCache[$effectiveFunction])) {
            $contract = DocblockParser::parse($effectiveFunction);
            $rawTypeNode = ($paramName === 'return')
                ? ($contract['return'] ?? null)
                : ($contract['types'][$paramName] ?? null);

            if ($rawTypeNode === null) {
                self::$callablePlanCache[$effectiveFunction][$paramName] = null;

                return null;
            }

            $aliases = $contract['aliases'] ?? [];
            if ($rawTypeNode instanceof IdentifierTypeNode && isset($aliases[$rawTypeNode->name])) {
                $aliasEntry = $aliases[$rawTypeNode->name];
                $rawTypeNode = $aliasEntry instanceof GenericTypeAlias
                    ? DocblockParser::substituteAliases($rawTypeNode, $aliases)
                    : $aliasEntry;
            }

            $templates = [...($contract['classTemplates'] ?? []), ...($contract['templates'] ?? [])];

            self::$callablePlanCache[$effectiveFunction][$paramName] = [
                'typeNode' => $rawTypeNode,
                'templates' => $templates,
                'hasMethodTemplates' => ($contract['templates'] ?? []) !== [],
                'hasConditionals' => ConditionalChecker::containsConditional($rawTypeNode),
                'isDynamic' => str_contains((string) $rawTypeNode, 'static') || str_contains((string) $rawTypeNode, '$this'),
            ];
        }

        $plan = self::$callablePlanCache[$effectiveFunction][$paramName];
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

            if (isset(self::$wrappedNodeCache[$effectiveFunction][$paramName][$sig])) {
                return self::$wrappedNodeCache[$effectiveFunction][$paramName][$sig];
            }
        }

        $typeNode = $plan['typeNode'];

        if ($boundTemplates !== [] || $templates !== []) {
            $subNode = TemplateSubstitutor::substitute($typeNode, $boundTemplates, $templates);
            if ($subNode !== $typeNode || $plan['isDynamic']) {
                $typeNode = SpecialTypeResolver::resolve($subNode, $effectiveFunction, $thisObj);
            }
        } elseif ($plan['isDynamic']) {
            $typeNode = SpecialTypeResolver::resolve($typeNode, $effectiveFunction, $thisObj);
        }

        if ($plan['hasConditionals'] || (! ($typeNode instanceof IdentifierTypeNode) && ConditionalChecker::containsConditional($typeNode))) {
            $typeNode = ConditionalChecker::resolve($typeNode, [], $boundTemplates, $registry, $effectiveFunction);
        }

        if ($sig !== null) {
            self::$wrappedNodeCache[$effectiveFunction][$paramName][$sig] = $typeNode;
        }

        return $typeNode;
    }

    /**
     * Wraps a callable with runtime argument and return value type validation based on a CallableTypeNode AST.
     *
     * @param ?list<TypeNode> $provenArgTypes
     */
    public static function wrapTypeNode(
        ?TypeNode $typeNode,
        mixed $callable,
        string $prefix,
        TypeValidatorRegistry $registry,
        string $function = '',
        string $paramName = 'callback',
        ?array $provenArgTypes = null
    ): mixed {
        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof UnionTypeNode) {
            $nonNullCallable = null;
            $callableCount = 0;
            $nonNullNonCallables = [];
            foreach ($typeNode->types as $member) {
                $unwrappedMember = $member;
                while ($unwrappedMember instanceof NullableTypeNode) {
                    $unwrappedMember = $unwrappedMember->type;
                }
                if ($unwrappedMember instanceof IdentifierTypeNode && strtolower($unwrappedMember->name) === 'null') {
                    continue;
                }
                if ($unwrappedMember instanceof CallableTypeNode) {
                    $callableCount++;
                    $nonNullCallable = $unwrappedMember;
                } else {
                    $nonNullNonCallables[] = $unwrappedMember;
                }
            }

            if ($callableCount === 1 && $nonNullCallable !== null) {
                if ($nonNullNonCallables === []) {
                    $typeNode = $nonNullCallable;
                } elseif (self::isCallable($callable)) {
                    $otherAccepted = false;
                    foreach ($nonNullNonCallables as $otherMember) {
                        if ($registry->validate($callable, $otherMember, '') === null) {
                            $otherAccepted = true;

                            break;
                        }
                    }
                    if (! $otherAccepted) {
                        $typeNode = $nonNullCallable;
                    }
                }
            }
        }

        if (! ($typeNode instanceof CallableTypeNode) || ! self::isCallable($callable)) {
            return $callable;
        }

        $identifierName = strtolower(ltrim((string) $typeNode->identifier, '\\'));
        self::enforceClosureConstraints($identifierName, $callable, $prefix);

        $outerProvenUnconstrained = $provenArgTypes !== null
            && self::areCallbackParamsProvenAndReturnUnconstrained($typeNode, $provenArgTypes);

        if ($callable instanceof Closure) {
            if (self::$wrappedClosures !== null && isset(self::$wrappedClosures[$callable])) {
                $existing = self::$wrappedClosures[$callable];
                if ($outerProvenUnconstrained && $provenArgTypes !== null && self::areCallbackParamsProvenAndReturnUnconstrained($existing[0], $provenArgTypes)) {
                    $raw = $existing[2];
                    if ($raw instanceof Closure || $identifierName !== 'closure') {
                        return $raw;
                    }
                }
                if (
                    $existing[0] === $typeNode
                    || $existing[1] === (string) $typeNode
                    || self::isCallableContractSubsumed($existing[0], $typeNode)
                ) {
                    return $callable;
                }
            } elseif (self::$forwardingClosures !== null && isset(self::$forwardingClosures[$callable])) {
                [$targetClosure, $argMap] = self::$forwardingClosures[$callable];
                if (self::$wrappedClosures !== null && isset(self::$wrappedClosures[$targetClosure])) {
                    $existing = self::$wrappedClosures[$targetClosure];
                    if (self::isCallableContractSubsumed($existing[0], $typeNode, $argMap)) {
                        if (self::canUnwrapIdentityForwarding($existing[0], $typeNode, $argMap)) {
                            if ($outerProvenUnconstrained && $provenArgTypes !== null && self::areCallbackParamsProvenAndReturnUnconstrained($existing[0], $provenArgTypes)) {
                                $raw = $existing[2];
                                if ($raw instanceof Closure || $identifierName !== 'closure') {
                                    return $raw;
                                }
                            }

                            return $targetClosure;
                        }

                        return $callable;
                    }
                }
            }
        }

        if ($outerProvenUnconstrained) {
            return $callable;
        }

        /** @var callable $callable */
        $wrapped = self::createDispatcherClosure($typeNode, $callable, $prefix, $registry, $function, $paramName);

        if ($wrapped !== $callable) {
            if (self::$wrappedClosures === null) {
                /** @var \WeakMap<Closure, array{0: CallableTypeNode, 1: string, 2: callable}> $wc */
                $wc = new \WeakMap();
                self::$wrappedClosures = $wc;
            }
            self::$wrappedClosures[$wrapped] = [$typeNode, (string) $typeNode, $callable];
        }

        return $wrapped;
    }

    /**
     * Checks whether a callable contract has an unconstrained return (`mixed`/`void`) and
     * every parameter type is covariantly satisfied by the caller's statically proven loop arguments.
     *
     * @param list<TypeNode> $provenArgTypes
     */
    private static function areCallbackParamsProvenAndReturnUnconstrained(
        CallableTypeNode $node,
        array $provenArgTypes
    ): bool {
        if ($node->templateTypes !== []) {
            return false;
        }

        $ret = $node->returnType;
        if (! ($ret instanceof IdentifierTypeNode) || ! \in_array(strtolower($ret->name), ['void', 'mixed'], true)) {
            return false;
        }

        $arity = \count($provenArgTypes);
        if (\count($node->parameters) !== $arity) {
            return false;
        }

        for ($i = 0; $i < $arity; $i++) {
            if (! isset($node->parameters[$i])) {
                return false;
            }
            $param = $node->parameters[$i];
            if ($param->isVariadic || $param->isReference) {
                return false;
            }
            if ($param->type instanceof IdentifierTypeNode && strtolower($param->type->name) === 'mixed') {
                continue;
            }

            $actual = $provenArgTypes[$i];
            if (
                $actual !== $param->type
                && (string) $actual !== (string) $param->type
                && ! TemplateManager::checkVariance($actual, $param->type, GenericTypeNode::VARIANCE_COVARIANT)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks whether an already-enforced callable contract guarantees every parameter and return
     * constraint required by `$newNode` (optionally through a forwarding parameter index map).
     *
     * @param ?list<int> $argMap
     */
    private static function isCallableContractSubsumed(
        CallableTypeNode $existing,
        CallableTypeNode $newNode,
        ?array $argMap = null
    ): bool {
        if ($existing->templateTypes !== [] || $newNode->templateTypes !== []) {
            return false;
        }

        foreach ($existing->parameters as $p) {
            if ($p->isVariadic || $p->isReference) {
                return false;
            }
        }

        foreach ($newNode->parameters as $p) {
            if ($p->isVariadic || $p->isReference) {
                return false;
            }
        }

        if ($argMap === null) {
            if (\count($existing->parameters) !== \count($newNode->parameters)) {
                return false;
            }

            foreach ($newNode->parameters as $idx => $newParam) {
                if ($newParam->type instanceof IdentifierTypeNode && strtolower($newParam->type->name) === 'mixed') {
                    continue;
                }

                $exParam = $existing->parameters[$idx];
                if ($exParam->isOptional && ! $newParam->isOptional) {
                    return false;
                }

                if (
                    $exParam->type !== $newParam->type
                    && (string) $exParam->type !== (string) $newParam->type
                    && ! TemplateManager::checkVariance($exParam->type, $newParam->type, GenericTypeNode::VARIANCE_COVARIANT)
                ) {
                    return false;
                }
            }
        } else {
            if (\count($existing->parameters) < \count($argMap)) {
                return false;
            }

            $outerToInner = [];
            foreach ($argMap as $innerIdx => $outerIdx) {
                $outerToInner[$outerIdx] = $innerIdx;
            }

            foreach ($newNode->parameters as $outerIdx => $newParam) {
                if ($newParam->type instanceof IdentifierTypeNode && strtolower($newParam->type->name) === 'mixed') {
                    continue;
                }

                if (! isset($outerToInner[$outerIdx])) {
                    return false;
                }

                $innerIdx = $outerToInner[$outerIdx];
                if (! isset($existing->parameters[$innerIdx])) {
                    return false;
                }

                $exParam = $existing->parameters[$innerIdx];
                if ($exParam->isOptional && ! $newParam->isOptional) {
                    return false;
                }

                if (
                    $exParam->type !== $newParam->type
                    && (string) $exParam->type !== (string) $newParam->type
                    && ! TemplateManager::checkVariance($exParam->type, $newParam->type, GenericTypeNode::VARIANCE_COVARIANT)
                ) {
                    return false;
                }
            }
        }

        $newRet = $newNode->returnType;
        if ($newRet instanceof IdentifierTypeNode && \in_array(strtolower($newRet->name), ['void', 'mixed'], true)) {
            return true;
        }

        $exRet = $existing->returnType;
        if ($exRet instanceof IdentifierTypeNode && \in_array(strtolower($exRet->name), ['void', 'mixed'], true)) {
            return false;
        }

        return $exRet === $newRet
            || (string) $exRet === (string) $newRet
            || TemplateManager::checkVariance($exRet, $newRet, GenericTypeNode::VARIANCE_COVARIANT);
    }

    /**
     * Checks whether a forwarding arrow function (`fn ($a, $b) => $target($a, $b)`) forwards
     * parameters in exact identity order with matching non-optional, non-variadic, non-reference
     * arity so `$target` can be returned directly without keeping the trampoline closure.
     *
     * @param list<int> $argMap
     */
    private static function canUnwrapIdentityForwarding(
        CallableTypeNode $existing,
        CallableTypeNode $newNode,
        array $argMap
    ): bool {
        $arity = \count($argMap);
        if ($arity === 0 || \count($existing->parameters) !== $arity || \count($newNode->parameters) !== $arity) {
            return false;
        }

        for ($i = 0; $i < $arity; $i++) {
            if ($argMap[$i] !== $i || ! isset($existing->parameters[$i], $newNode->parameters[$i])) {
                return false;
            }
            $exParam = $existing->parameters[$i];
            $newParam = $newNode->parameters[$i];
            if (
                $exParam->isOptional || $exParam->isVariadic || $exParam->isReference
                || $newParam->isOptional || $newParam->isVariadic || $newParam->isReference
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Compiles reusable parameter/return check metadata for a CallableTypeNode.
     *
     * @return array{
     *     hasAnyRef: bool,
     *     isVariadicRef: bool,
     *     refMode: int,
     *     hasVariadic: bool,
     *     paramChecks: list<array{0: int, 1: TypeNode, 2: string, 3: int, 4: string|int|array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null}>,
     *     isVoidOrMixedReturn: bool,
     *     retIsCallable: bool,
     *     retOp: int,
     *     retExtra: string|int|array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     * }
     */
    private static function compileDispatcherPlan(CallableTypeNode $typeNode): array
    {
        $hasAnyRef = false;
        $isVariadicRef = false;
        $paramIdx = 0;
        $refMask = 0;

        foreach ($typeNode->parameters as $p) {
            if ($p->isReference) {
                $hasAnyRef = true;
                if ($p->isVariadic) {
                    $isVariadicRef = true;
                } elseif ($paramIdx < 2) {
                    $refMask |= (1 << $paramIdx);
                }
            }
            $paramIdx++;
        }

        $refMode = 0;
        if ($hasAnyRef && ! $isVariadicRef) {
            if ($paramIdx === 1 && $refMask === 1) {
                $refMode = 1;
            } elseif ($paramIdx === 2) {
                $refMode = match ($refMask) {
                    1 => 2,
                    2 => 3,
                    3 => 4,
                    default => 0,
                };
            }
        }

        $hasVariadic = false;
        /** @var list<array{0: int, 1: TypeNode, 2: string, 3: int, 4: string|int|array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null}> $paramChecks */
        $paramChecks = [];
        $isVoidOrMixedReturn = false;
        $retIsCallable = false;
        $retOp = self::OP_FALLBACK;
        $retExtra = null;

        if (! $hasAnyRef && $typeNode->templateTypes === []) {
            foreach ($typeNode->parameters as $idx => $p) {
                if ($p->isVariadic) {
                    $hasVariadic = true;

                    break;
                }
                if ($p->type instanceof IdentifierTypeNode && strtolower($p->type->name) === 'mixed') {
                    continue;
                }
                $rawName = ltrim($p->parameterName ?? '', '$');
                $label = $rawName !== '' ? "\$$rawName" : ('argument #' . ($idx + 1));
                [$pOp, $pExtra] = self::compileFastCallableOp($p->type);
                $paramChecks[] = [$idx, $p->type, $label, $pOp, $pExtra];
            }

            $retType = $typeNode->returnType;
            $isVoidOrMixedReturn = $retType instanceof IdentifierTypeNode
                && \in_array(strtolower($retType->name), ['void', 'mixed'], true);
            $retIsCallable = $retType instanceof CallableTypeNode;
            [$retOp, $retExtra] = $isVoidOrMixedReturn ? [self::OP_FALLBACK, null] : self::compileFastCallableOp($retType);
        }

        return [
            'hasAnyRef' => $hasAnyRef,
            'isVariadicRef' => $isVariadicRef,
            'refMode' => $refMode,
            'hasVariadic' => $hasVariadic,
            'paramChecks' => $paramChecks,
            'isVoidOrMixedReturn' => $isVoidOrMixedReturn,
            'retIsCallable' => $retIsCallable,
            'retOp' => $retOp,
            'retExtra' => $retExtra,
        ];
    }

    /**
     * Dispatches to a closure matching the exact by-reference signature of the callable.
     */
    private static function createDispatcherClosure(
        CallableTypeNode $typeNode,
        callable $callable,
        string $prefix,
        TypeValidatorRegistry $registry,
        string $function = '',
        string $paramName = 'callback'
    ): Closure {
        $cache = self::$dispatcherPlanCache;
        if ($cache === null) {
            /**
             * @var \WeakMap<CallableTypeNode, array{
             *     hasAnyRef: bool,
             *     isVariadicRef: bool,
             *     refMode: int,
             *     hasVariadic: bool,
             *     paramChecks: list<array{0: int, 1: TypeNode, 2: string, 3: int, 4: string|int|array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null}>,
             *     isVoidOrMixedReturn: bool,
             *     retIsCallable: bool,
             *     retOp: int,
             *     retExtra: string|int|array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null
             * }> $cache
             */
            $cache = new \WeakMap();
            self::$dispatcherPlanCache = $cache;
        }

        $plan = $cache[$typeNode] ?? null;
        if ($plan === null) {
            $plan = self::compileDispatcherPlan($typeNode);
            $cache[$typeNode] = $plan;
        }

        $hasAnyRef = $plan['hasAnyRef'];
        $isVariadicRef = $plan['isVariadicRef'];
        $refMode = $plan['refMode'];

        if (! $hasAnyRef) {
            if ($typeNode->templateTypes === []) {
                $hasVariadic = $plan['hasVariadic'];
                $paramChecks = $plan['paramChecks'];
                $retType = $typeNode->returnType;
                $isVoidOrMixedReturn = $plan['isVoidOrMixedReturn'];
                $retIsCallable = $plan['retIsCallable'];
                $retOp = $plan['retOp'];
                $retExtra = $plan['retExtra'];

                if (! $hasVariadic) {
                    if ($paramChecks === [] && $isVoidOrMixedReturn) {
                        return $callable instanceof Closure ? $callable : $callable(...);
                    }

                    // Fast zero-allocation closure for 2-param (Generic2, int|non-negative-int|array-key|mask) callbacks
                    if (
                        \count($paramChecks) === 2
                        && $paramChecks[0][0] === 0
                        && $paramChecks[1][0] === 1
                        && $paramChecks[0][3] === self::OP_GENERIC_2
                        && ($paramChecks[1][3] === self::OP_INT || $paramChecks[1][3] === self::OP_NON_NEGATIVE_INT || $paramChecks[1][3] === self::OP_ARRAY_KEY || $paramChecks[1][3] === self::OP_MASK)
                        && \is_array($paramChecks[0][4])
                        && isset($paramChecks[0][4][3], $paramChecks[0][4][4])
                        && ($isVoidOrMixedReturn || $retOp === self::OP_BOOL || $retOp === self::OP_INT || $retOp === self::OP_STRING)
                        && ! $retIsCallable
                    ) {
                        $gClass = $paramChecks[0][4][0];
                        $k0 = $paramChecks[0][4][1];
                        $e0Node = TemplateManager::getSingletonIdentifierNode($paramChecks[0][4][2]);
                        $k1 = $paramChecks[0][4][3];
                        $e1Node = TemplateManager::getSingletonIdentifierNode($paramChecks[0][4][4]);
                        $expectedBindings = TemplateManager::getPooledBindings2($k0, $e0Node, $k1, $e1Node);
                        $bindingsMap = TemplateManager::$instanceTemplateBindings ??= new \WeakMap();
                        $p1Op = $paramChecks[1][3];
                        $p1Mask = \is_int($paramChecks[1][4]) ? $paramChecks[1][4] : 0;

                        if ($isVoidOrMixedReturn && $p1Op === self::OP_INT) {
                            return static function (
                                mixed $__tp0 = self::UNSET_ARG,
                                mixed $__tp1 = self::UNSET_ARG,
                                mixed ...$__tpExtra
                            ) use ($callable, $typeNode, $registry, $prefix, $gClass, $expectedBindings, $bindingsMap, $k0, $e0Node, $k1, $e1Node) {
                                if (
                                    $__tpExtra === []
                                    && \is_int($__tp1)
                                    && ($__tp0 instanceof $gClass)
                                    && ($b = $bindingsMap[$__tp0] ?? null) !== null
                                    && ($b === $expectedBindings || (($b[$k0] ?? null) === $e0Node && ($b[$k1] ?? null) === $e1Node))
                                    && (! isset(TemplateManager::$fallbackBoundClasses[$__tp0::class]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$__tp0]))
                                ) {
                                    try {
                                        return $callable($__tp0, $__tp1);
                                    } catch (TypeError $e) {
                                        throw ErrorFactory::prepareException($e);
                                    }
                                }

                                $args = self::rebuildArgs2($__tp0, $__tp1, $__tpExtra);
                                self::validateCallbackArguments($typeNode, $args, $prefix, $registry, $callable);

                                try {
                                    return $callable(...$args);
                                } catch (TypeError $e) {
                                    throw ErrorFactory::prepareException($e);
                                }
                            };
                        }

                        if ($isVoidOrMixedReturn && ($p1Op === self::OP_ARRAY_KEY || ($p1Op === self::OP_MASK && $p1Mask === (self::BIT_INT | self::BIT_STRING | self::BIT_BOOL | self::BIT_FLOAT | self::BIT_OBJECT)))) {
                            $allowAllMapKeys = ($p1Op === self::OP_MASK);

                            return static function (
                                mixed $__tp0 = self::UNSET_ARG,
                                mixed $__tp1 = self::UNSET_ARG,
                                mixed ...$__tpExtra
                            ) use ($callable, $typeNode, $registry, $prefix, $gClass, $expectedBindings, $bindingsMap, $k0, $e0Node, $k1, $e1Node, $allowAllMapKeys) {
                                if (
                                    $__tpExtra === []
                                    && (\is_int($__tp1) || (\is_string($__tp1) && $__tp1 !== self::UNSET_ARG) || ($allowAllMapKeys && (\is_bool($__tp1) || \is_float($__tp1) || \is_object($__tp1))))
                                    && ($__tp0 instanceof $gClass)
                                    && ($b = $bindingsMap[$__tp0] ?? null) !== null
                                    && ($b === $expectedBindings || (($b[$k0] ?? null) === $e0Node && ($b[$k1] ?? null) === $e1Node))
                                    && (! isset(TemplateManager::$fallbackBoundClasses[$__tp0::class]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$__tp0]))
                                ) {
                                    try {
                                        return $callable($__tp0, $__tp1);
                                    } catch (TypeError $e) {
                                        throw ErrorFactory::prepareException($e);
                                    }
                                }

                                $args = self::rebuildArgs2($__tp0, $__tp1, $__tpExtra);
                                self::validateCallbackArguments($typeNode, $args, $prefix, $registry, $callable);

                                try {
                                    return $callable(...$args);
                                } catch (TypeError $e) {
                                    throw ErrorFactory::prepareException($e);
                                }
                            };
                        }

                        return static function (
                            mixed $__tp0 = self::UNSET_ARG,
                            mixed $__tp1 = self::UNSET_ARG,
                            mixed ...$__tpExtra
                        ) use ($callable, $typeNode, $retType, $isVoidOrMixedReturn, $retOp, $registry, $prefix, $gClass, $expectedBindings, $bindingsMap, $k0, $e0Node, $k1, $e1Node, $p1Op, $p1Mask) {
                            if ($__tpExtra === [] && $__tp1 !== self::UNSET_ARG) {
                                $p1Ok = match ($p1Op) {
                                    self::OP_INT => \is_int($__tp1),
                                    self::OP_NON_NEGATIVE_INT => \is_int($__tp1) && $__tp1 >= 0,
                                    self::OP_ARRAY_KEY => \is_int($__tp1) || \is_string($__tp1),
                                    default => (\is_int($__tp1) && ($p1Mask & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                                        || (\is_string($__tp1) && ($p1Mask & self::BIT_STRING) !== 0)
                                        || (\is_object($__tp1) && ($p1Mask & self::BIT_OBJECT) !== 0)
                                        || (\is_bool($__tp1) && ($p1Mask & self::BIT_BOOL) !== 0)
                                        || (\is_float($__tp1) && ($p1Mask & self::BIT_FLOAT) !== 0)
                                        || (\is_array($__tp1) && ($p1Mask & self::BIT_ARRAY) !== 0),
                                };
                                if (
                                    $p1Ok
                                    && ($__tp0 instanceof $gClass)
                                    && ($b = $bindingsMap[$__tp0] ?? null) !== null
                                    && ($b === $expectedBindings || (($b[$k0] ?? null) === $e0Node && ($b[$k1] ?? null) === $e1Node))
                                    && (! isset(TemplateManager::$fallbackBoundClasses[$__tp0::class]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$__tp0]))
                                ) {
                                    try {
                                        $result = $callable($__tp0, $__tp1);
                                    } catch (TypeError $e) {
                                        throw ErrorFactory::prepareException($e);
                                    }

                                    if ($isVoidOrMixedReturn) {
                                        return $result;
                                    }

                                    $retOk = match ($retOp) {
                                        self::OP_BOOL => \is_bool($result),
                                        self::OP_INT => \is_int($result),
                                        default => \is_string($result),
                                    };

                                    if (! $retOk) {
                                        $err = $registry->validate($result, $retType, '');
                                        if ($err !== null && ! CallerBoundaryResolver::shouldBypassCallback($callable, $prefix) && ! IgnoreManager::isCallerIgnored()) {
                                            $fullErr = ErrorFactory::createError("$prefix return value" . $err->getMessage());
                                            $handled = ViolationCollector::handle($fullErr, 'callback', $result);
                                            if ($handled instanceof ErrorMessage) {
                                                throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                                            }
                                        }
                                    }

                                    return $result;
                                }
                            }

                            $args = self::rebuildArgs2($__tp0, $__tp1, $__tpExtra);
                            self::validateCallbackArguments($typeNode, $args, $prefix, $registry, $callable);

                            try {
                                $result = $callable(...$args);
                            } catch (TypeError $e) {
                                throw ErrorFactory::prepareException($e);
                            }

                            if (! $isVoidOrMixedReturn) {
                                $retOk = match ($retOp) {
                                    self::OP_BOOL => \is_bool($result),
                                    self::OP_INT => \is_int($result),
                                    default => \is_string($result),
                                };

                                if (! $retOk) {
                                    $err = $registry->validate($result, $retType, '');
                                    if ($err !== null && ! CallerBoundaryResolver::shouldBypassCallback($callable, $prefix) && ! IgnoreManager::isCallerIgnored()) {
                                        $fullErr = ErrorFactory::createError("$prefix return value" . $err->getMessage());
                                        $handled = ViolationCollector::handle($fullErr, 'callback', $result);
                                        if ($handled instanceof ErrorMessage) {
                                            throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                                        }
                                    }
                                }
                            }

                            return $result;
                        };
                    }

                    // Fast zero-allocation closure for 2-param scalar/class callbacks
                    if (
                        \count($paramChecks) === 2
                        && $paramChecks[0][0] === 0
                        && $paramChecks[1][0] === 1
                        && $paramChecks[0][3] >= self::OP_INT
                        && $paramChecks[0][3] <= self::OP_CLASS
                        && ($paramChecks[1][3] === self::OP_INT || $paramChecks[1][3] === self::OP_NON_NEGATIVE_INT || $paramChecks[1][3] === self::OP_ARRAY_KEY || $paramChecks[1][3] === self::OP_STRING || $paramChecks[1][3] === self::OP_MASK)
                        && ($isVoidOrMixedReturn || $retOp === self::OP_BOOL || $retOp === self::OP_INT || $retOp === self::OP_STRING)
                        && ! $retIsCallable
                    ) {
                        $p0Op = $paramChecks[0][3];
                        $p0Extra = \is_string($paramChecks[0][4]) ? $paramChecks[0][4] : null;
                        $p1Op = $paramChecks[1][3];
                        $p1Mask = \is_int($paramChecks[1][4]) ? $paramChecks[1][4] : 0;

                        return static function (
                            mixed $__tp0 = self::UNSET_ARG,
                            mixed $__tp1 = self::UNSET_ARG,
                            mixed ...$__tpExtra
                        ) use ($callable, $typeNode, $retType, $isVoidOrMixedReturn, $retOp, $p0Op, $p0Extra, $p1Op, $p1Mask, $registry, $prefix) {
                            if ($__tpExtra === [] && $__tp1 !== self::UNSET_ARG) {
                                $p0Ok = match ($p0Op) {
                                    self::OP_INT => \is_int($__tp0),
                                    self::OP_STRING => \is_string($__tp0),
                                    self::OP_BOOL => \is_bool($__tp0),
                                    self::OP_FLOAT => \is_float($__tp0) || \is_int($__tp0),
                                    self::OP_ARRAY => \is_array($__tp0),
                                    self::OP_OBJECT => \is_object($__tp0),
                                    self::OP_ARRAY_KEY => \is_int($__tp0) || \is_string($__tp0),
                                    self::OP_NON_NEGATIVE_INT => \is_int($__tp0) && $__tp0 >= 0,
                                    self::OP_POSITIVE_INT => \is_int($__tp0) && $__tp0 > 0,
                                    self::OP_NON_EMPTY_STRING => \is_string($__tp0) && $__tp0 !== '',
                                    default => \is_object($__tp0) && $p0Extra !== null && ($__tp0 instanceof $p0Extra),
                                };
                                $p1Ok = $p0Ok && match ($p1Op) {
                                    self::OP_INT => \is_int($__tp1),
                                    self::OP_NON_NEGATIVE_INT => \is_int($__tp1) && $__tp1 >= 0,
                                    self::OP_ARRAY_KEY => \is_int($__tp1) || \is_string($__tp1),
                                    self::OP_STRING => \is_string($__tp1),
                                    default => (\is_int($__tp1) && ($p1Mask & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                                        || (\is_string($__tp1) && ($p1Mask & self::BIT_STRING) !== 0)
                                        || (\is_object($__tp1) && ($p1Mask & self::BIT_OBJECT) !== 0)
                                        || (\is_bool($__tp1) && ($p1Mask & self::BIT_BOOL) !== 0)
                                        || (\is_float($__tp1) && ($p1Mask & self::BIT_FLOAT) !== 0)
                                        || (\is_array($__tp1) && ($p1Mask & self::BIT_ARRAY) !== 0),
                                };

                                if ($p1Ok) {
                                    try {
                                        $result = $callable($__tp0, $__tp1);
                                    } catch (TypeError $e) {
                                        throw ErrorFactory::prepareException($e);
                                    }

                                    if ($isVoidOrMixedReturn) {
                                        return $result;
                                    }

                                    $retOk = match ($retOp) {
                                        self::OP_BOOL => \is_bool($result),
                                        self::OP_INT => \is_int($result),
                                        default => \is_string($result),
                                    };

                                    if ($retOk) {
                                        return $result;
                                    }

                                    $err = $registry->validate($result, $retType, '');
                                    if ($err !== null && ! CallerBoundaryResolver::shouldBypassCallback($callable, $prefix) && ! IgnoreManager::isCallerIgnored()) {
                                        $fullErr = ErrorFactory::createError("$prefix return value" . $err->getMessage());
                                        $handled = ViolationCollector::handle($fullErr, 'callback', $result);
                                        if ($handled instanceof ErrorMessage) {
                                            throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                                        }
                                    }

                                    return $result;
                                }
                            }

                            $args = self::rebuildArgs2($__tp0, $__tp1, $__tpExtra);
                            self::validateCallbackArguments($typeNode, $args, $prefix, $registry, $callable);

                            try {
                                $result = $callable(...$args);
                            } catch (TypeError $e) {
                                throw ErrorFactory::prepareException($e);
                            }

                            if (! $isVoidOrMixedReturn) {
                                $retOk = match ($retOp) {
                                    self::OP_BOOL => \is_bool($result),
                                    self::OP_INT => \is_int($result),
                                    default => \is_string($result),
                                };

                                if (! $retOk) {
                                    $err = $registry->validate($result, $retType, '');
                                    if ($err !== null && ! CallerBoundaryResolver::shouldBypassCallback($callable, $prefix) && ! IgnoreManager::isCallerIgnored()) {
                                        $fullErr = ErrorFactory::createError("$prefix return value" . $err->getMessage());
                                        $handled = ViolationCollector::handle($fullErr, 'callback', $result);
                                        if ($handled instanceof ErrorMessage) {
                                            throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                                        }
                                    }
                                }
                            }

                            return $result;
                        };
                    }

                    // Fast zero-allocation closure for 1-param scalar/class callbacks
                    if (
                        \count($paramChecks) === 1
                        && $paramChecks[0][0] === 0
                        && \count($typeNode->parameters) === 1
                        && $paramChecks[0][3] >= self::OP_INT
                        && $paramChecks[0][3] <= self::OP_CLASS
                        && ($isVoidOrMixedReturn || $retOp === self::OP_BOOL || $retOp === self::OP_INT || $retOp === self::OP_STRING)
                        && ! $retIsCallable
                    ) {
                        $p0Op = $paramChecks[0][3];
                        $p0Extra = \is_string($paramChecks[0][4]) ? $paramChecks[0][4] : null;

                        return static function (
                            mixed $__tp0 = self::UNSET_ARG,
                            mixed ...$__tpExtra
                        ) use ($callable, $typeNode, $retType, $isVoidOrMixedReturn, $retOp, $p0Op, $p0Extra, $registry, $prefix) {
                            if ($__tpExtra === [] && $__tp0 !== self::UNSET_ARG) {
                                $p0Ok = match ($p0Op) {
                                    self::OP_INT => \is_int($__tp0),
                                    self::OP_STRING => \is_string($__tp0),
                                    self::OP_BOOL => \is_bool($__tp0),
                                    self::OP_FLOAT => \is_float($__tp0) || \is_int($__tp0),
                                    self::OP_ARRAY => \is_array($__tp0),
                                    self::OP_OBJECT => \is_object($__tp0),
                                    self::OP_ARRAY_KEY => \is_int($__tp0) || \is_string($__tp0),
                                    self::OP_NON_NEGATIVE_INT => \is_int($__tp0) && $__tp0 >= 0,
                                    self::OP_POSITIVE_INT => \is_int($__tp0) && $__tp0 > 0,
                                    self::OP_NON_EMPTY_STRING => \is_string($__tp0) && $__tp0 !== '',
                                    default => \is_object($__tp0) && $p0Extra !== null && ($__tp0 instanceof $p0Extra),
                                };

                                if ($p0Ok) {
                                    try {
                                        $result = $callable($__tp0);
                                    } catch (TypeError $e) {
                                        throw ErrorFactory::prepareException($e);
                                    }

                                    if ($isVoidOrMixedReturn) {
                                        return $result;
                                    }

                                    $retOk = match ($retOp) {
                                        self::OP_BOOL => \is_bool($result),
                                        self::OP_INT => \is_int($result),
                                        default => \is_string($result),
                                    };

                                    if ($retOk) {
                                        return $result;
                                    }

                                    $err = $registry->validate($result, $retType, '');
                                    if ($err !== null && ! CallerBoundaryResolver::shouldBypassCallback($callable, $prefix) && ! IgnoreManager::isCallerIgnored()) {
                                        $fullErr = ErrorFactory::createError("$prefix return value" . $err->getMessage());
                                        $handled = ViolationCollector::handle($fullErr, 'callback', $result);
                                        if ($handled instanceof ErrorMessage) {
                                            throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                                        }
                                    }

                                    return $result;
                                }
                            }

                            $args = self::rebuildArgs1($__tp0, $__tpExtra);
                            self::validateCallbackArguments($typeNode, $args, $prefix, $registry, $callable);

                            try {
                                $result = $callable(...$args);
                            } catch (TypeError $e) {
                                throw ErrorFactory::prepareException($e);
                            }

                            if (! $isVoidOrMixedReturn) {
                                $retOk = match ($retOp) {
                                    self::OP_BOOL => \is_bool($result),
                                    self::OP_INT => \is_int($result),
                                    default => \is_string($result),
                                };

                                if (! $retOk) {
                                    $err = $registry->validate($result, $retType, '');
                                    if ($err !== null && ! CallerBoundaryResolver::shouldBypassCallback($callable, $prefix) && ! IgnoreManager::isCallerIgnored()) {
                                        $fullErr = ErrorFactory::createError("$prefix return value" . $err->getMessage());
                                        $handled = ViolationCollector::handle($fullErr, 'callback', $result);
                                        if ($handled instanceof ErrorMessage) {
                                            throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                                        }
                                    }
                                }
                            }

                            return $result;
                        };
                    }

                    return function (...$args) use ($callable, $typeNode, $paramChecks, $retType, $isVoidOrMixedReturn, $retIsCallable, $retOp, $retExtra, $registry, $prefix) {
                        if ($paramChecks !== []) {
                            if ($args !== [] && ! array_is_list($args)) {
                                self::validateCallbackArguments($typeNode, $args, $prefix, $registry, $callable);
                            } else {
                                foreach ($paramChecks as $pc) {
                                    $idx = $pc[0];
                                    if (isset($args[$idx]) || \array_key_exists($idx, $args)) {
                                        $argVal = $args[$idx];
                                        $pOp = $pc[3];
                                        $pExtra = $pc[4];
                                        $pOk = match ($pOp) {
                                            self::OP_INT => \is_int($argVal),
                                            self::OP_STRING => \is_string($argVal),
                                            self::OP_BOOL => \is_bool($argVal),
                                            self::OP_FLOAT => \is_float($argVal) || \is_int($argVal),
                                            self::OP_ARRAY => \is_array($argVal),
                                            self::OP_OBJECT => \is_object($argVal),
                                            self::OP_ARRAY_KEY => \is_int($argVal) || \is_string($argVal),
                                            self::OP_NON_NEGATIVE_INT => \is_int($argVal) && $argVal >= 0,
                                            self::OP_POSITIVE_INT => \is_int($argVal) && $argVal > 0,
                                            self::OP_NON_EMPTY_STRING => \is_string($argVal) && $argVal !== '',
                                            self::OP_CLASS => \is_object($argVal) && \is_string($pExtra) && ($argVal instanceof $pExtra),
                                            self::OP_MASK => \is_int($pExtra) && (
                                                (\is_string($argVal) && ($pExtra & self::BIT_STRING) !== 0)
                                                || (\is_int($argVal) && ($pExtra & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                                                || (\is_object($argVal) && ($pExtra & self::BIT_OBJECT) !== 0)
                                                || (\is_bool($argVal) && ($pExtra & self::BIT_BOOL) !== 0)
                                                || (\is_float($argVal) && ($pExtra & self::BIT_FLOAT) !== 0)
                                                || ($argVal === null && ($pExtra & self::BIT_NULL) !== 0)
                                                || (\is_array($argVal) && ($pExtra & self::BIT_ARRAY) !== 0)
                                            ),
                                            self::OP_GENERIC_1 => \is_object($argVal)
                                                && \is_array($pExtra)
                                                && ($argVal instanceof $pExtra[0])
                                                && TemplateManager::$instanceTemplateBindings !== null
                                                && ($b = TemplateManager::$instanceTemplateBindings[$argVal] ?? null) !== null
                                                && ($b0 = $b[$pExtra[1]] ?? null) instanceof IdentifierTypeNode
                                                && $b0->name === $pExtra[2]
                                                && (! isset(TemplateManager::$fallbackBoundClasses[$pExtra[0]]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$argVal])),
                                            self::OP_GENERIC_2 => \is_object($argVal)
                                                && \is_array($pExtra)
                                                && isset($pExtra[3], $pExtra[4])
                                                && ($argVal instanceof $pExtra[0])
                                                && TemplateManager::$instanceTemplateBindings !== null
                                                && ($b = TemplateManager::$instanceTemplateBindings[$argVal] ?? null) !== null
                                                && ($b0 = $b[$pExtra[1]] ?? null) instanceof IdentifierTypeNode
                                                && $b0->name === $pExtra[2]
                                                && ($b1 = $b[$pExtra[3]] ?? null) instanceof IdentifierTypeNode
                                                && $b1->name === $pExtra[4]
                                                && (! isset(TemplateManager::$fallbackBoundClasses[$pExtra[0]]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$argVal])),
                                            default => false,
                                        };
                                        if ($pOk) {
                                            continue;
                                        }

                                        $err = $registry->validate($argVal, $pc[1], '');
                                        if ($err !== null) {
                                            if (CallerBoundaryResolver::shouldBypassCallback($callable, $prefix)) {
                                                continue;
                                            }
                                            if (IgnoreManager::isCallerIgnored()) {
                                                continue;
                                            }
                                            $fullErr = ErrorFactory::createError("$prefix {$pc[2]}" . $err->getMessage());
                                            $handled = ViolationCollector::handle($fullErr, 'callback', null);
                                            if ($handled instanceof ErrorMessage) {
                                                throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                                            }
                                        }
                                    }
                                }
                            }
                        }

                        try {
                            $result = $callable(...$args);
                        } catch (TypeError $e) {
                            throw ErrorFactory::prepareException($e);
                        }

                        if (! $isVoidOrMixedReturn) {
                            $retOk = match ($retOp) {
                                self::OP_STRING => \is_string($result),
                                self::OP_INT => \is_int($result),
                                self::OP_BOOL => \is_bool($result),
                                self::OP_FLOAT => \is_float($result) || \is_int($result),
                                self::OP_ARRAY => \is_array($result),
                                self::OP_OBJECT => \is_object($result),
                                self::OP_ARRAY_KEY => \is_int($result) || \is_string($result),
                                self::OP_NON_NEGATIVE_INT => \is_int($result) && $result >= 0,
                                self::OP_POSITIVE_INT => \is_int($result) && $result > 0,
                                self::OP_NON_EMPTY_STRING => \is_string($result) && $result !== '',
                                self::OP_CLASS => \is_object($result) && \is_string($retExtra) && ($result instanceof $retExtra),
                                self::OP_MASK => \is_int($retExtra) && (
                                    (\is_string($result) && ($retExtra & self::BIT_STRING) !== 0)
                                    || (\is_int($result) && ($retExtra & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                                    || (\is_object($result) && ($retExtra & self::BIT_OBJECT) !== 0)
                                    || (\is_bool($result) && ($retExtra & self::BIT_BOOL) !== 0)
                                    || (\is_float($result) && ($retExtra & self::BIT_FLOAT) !== 0)
                                    || ($result === null && ($retExtra & self::BIT_NULL) !== 0)
                                    || (\is_array($result) && ($retExtra & self::BIT_ARRAY) !== 0)
                                ),
                                self::OP_GENERIC_1 => \is_object($result)
                                    && \is_array($retExtra)
                                    && ($result instanceof $retExtra[0])
                                    && TemplateManager::$instanceTemplateBindings !== null
                                    && ($b = TemplateManager::$instanceTemplateBindings[$result] ?? null) !== null
                                    && ($b0 = $b[$retExtra[1]] ?? null) instanceof IdentifierTypeNode
                                    && $b0->name === $retExtra[2]
                                    && (! isset(TemplateManager::$fallbackBoundClasses[$retExtra[0]]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$result])),
                                self::OP_GENERIC_2 => \is_object($result)
                                    && \is_array($retExtra)
                                    && isset($retExtra[3], $retExtra[4])
                                    && ($result instanceof $retExtra[0])
                                    && TemplateManager::$instanceTemplateBindings !== null
                                    && ($b = TemplateManager::$instanceTemplateBindings[$result] ?? null) !== null
                                    && ($b0 = $b[$retExtra[1]] ?? null) instanceof IdentifierTypeNode
                                    && $b0->name === $retExtra[2]
                                    && ($b1 = $b[$retExtra[3]] ?? null) instanceof IdentifierTypeNode
                                    && $b1->name === $retExtra[4]
                                    && (! isset(TemplateManager::$fallbackBoundClasses[$retExtra[0]]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$result])),
                                default => false,
                            };

                            if (! $retOk) {
                                $err = $registry->validate($result, $retType, '');
                                if ($err !== null) {
                                    if (! CallerBoundaryResolver::shouldBypassCallback($callable, $prefix) && ! IgnoreManager::isCallerIgnored()) {
                                        $fullErr = ErrorFactory::createError("$prefix return value" . $err->getMessage());
                                        $handled = ViolationCollector::handle($fullErr, 'callback', $result);
                                        if ($handled instanceof ErrorMessage) {
                                            throw ErrorFactory::prepareException(new TypePHPTypeError($fullErr->getMessage()));
                                        }
                                    }
                                }
                            }
                        }

                        if ($retIsCallable && self::isCallable($result)) {
                            $result = self::wrapTypeNode($retType, $result, "$prefix: Returned callback", $registry);
                        }

                        return $result;
                    };
                }
            }

            return function (...$args) use ($callable, $typeNode, $registry, $prefix, $function, $paramName) {
                $effectiveTypeNode = self::resolveEffectiveCallableTypeNode($typeNode, $args, $prefix, $registry, $callable, $function, $paramName);

                self::validateCallbackArguments($effectiveTypeNode, $args, $prefix, $registry, $callable);

                try {
                    $result = $callable(...$args);
                } catch (TypeError $e) {
                    throw ErrorFactory::prepareException($e);
                }

                return self::validateCallbackReturn($effectiveTypeNode, $result, $prefix, $registry, $callable);
            };
        }

        if ($isVariadicRef) {
            return function (&...$args) use ($callable, $typeNode, $registry, $prefix, $function, $paramName) {
                $effectiveTypeNode = self::resolveEffectiveCallableTypeNode($typeNode, $args, $prefix, $registry, $callable, $function, $paramName);

                self::validateCallbackArguments($effectiveTypeNode, $args, $prefix, $registry, $callable);

                try {
                    $result = $callable(...$args);
                } catch (TypeError $e) {
                    throw ErrorFactory::prepareException($e);
                }

                self::validateCallbackByRefMutations($effectiveTypeNode, $args, $prefix, $registry, $callable);

                return self::validateCallbackReturn($effectiveTypeNode, $result, $prefix, $registry, $callable);
            };
        }

        if ($refMode === 1) {
            return function (mixed &$a = null) use ($callable, $typeNode, $registry, $prefix, $function, $paramName) {
                $args = [&$a];
                $effectiveTypeNode = self::resolveEffectiveCallableTypeNode($typeNode, $args, $prefix, $registry, $callable, $function, $paramName);

                self::validateCallbackArguments($effectiveTypeNode, $args, $prefix, $registry, $callable);

                try {
                    $result = $callable($a);
                } catch (TypeError $e) {
                    throw ErrorFactory::prepareException($e);
                }

                self::validateCallbackByRefMutations($effectiveTypeNode, $args, $prefix, $registry, $callable);

                return self::validateCallbackReturn($effectiveTypeNode, $result, $prefix, $registry, $callable);
            };
        }

        if ($refMode === 2) {
            return function (mixed &$a = null, mixed $b = null) use ($callable, $typeNode, $registry, $prefix, $function, $paramName) {
                $args = [&$a, $b];
                $effectiveTypeNode = self::resolveEffectiveCallableTypeNode($typeNode, $args, $prefix, $registry, $callable, $function, $paramName);

                self::validateCallbackArguments($effectiveTypeNode, $args, $prefix, $registry, $callable);

                try {
                    $result = $callable($a, $b);
                } catch (TypeError $e) {
                    throw ErrorFactory::prepareException($e);
                }

                self::validateCallbackByRefMutations($effectiveTypeNode, $args, $prefix, $registry, $callable);

                return self::validateCallbackReturn($effectiveTypeNode, $result, $prefix, $registry, $callable);
            };
        }

        if ($refMode === 3) {
            return function (mixed $a = null, mixed &$b = null) use ($callable, $typeNode, $registry, $prefix, $function, $paramName) {
                $args = [$a, &$b];
                $effectiveTypeNode = self::resolveEffectiveCallableTypeNode($typeNode, $args, $prefix, $registry, $callable, $function, $paramName);

                self::validateCallbackArguments($effectiveTypeNode, $args, $prefix, $registry, $callable);

                try {
                    $result = $callable($a, $b);
                } catch (TypeError $e) {
                    throw ErrorFactory::prepareException($e);
                }

                self::validateCallbackByRefMutations($effectiveTypeNode, $args, $prefix, $registry, $callable);

                return self::validateCallbackReturn($effectiveTypeNode, $result, $prefix, $registry, $callable);
            };
        }

        if ($refMode === 4) {
            return function (mixed &$a = null, mixed &$b = null) use ($callable, $typeNode, $registry, $prefix, $function, $paramName) {
                $args = [&$a, &$b];
                $effectiveTypeNode = self::resolveEffectiveCallableTypeNode($typeNode, $args, $prefix, $registry, $callable, $function, $paramName);

                self::validateCallbackArguments($effectiveTypeNode, $args, $prefix, $registry, $callable);

                try {
                    $result = $callable($a, $b);
                } catch (TypeError $e) {
                    throw ErrorFactory::prepareException($e);
                }

                self::validateCallbackByRefMutations($effectiveTypeNode, $args, $prefix, $registry, $callable);

                return self::validateCallbackReturn($effectiveTypeNode, $result, $prefix, $registry, $callable);
            };
        }

        return function (&...$args) use ($callable, $typeNode, $registry, $prefix, $function, $paramName) {
            $effectiveTypeNode = self::resolveEffectiveCallableTypeNode($typeNode, $args, $prefix, $registry, $callable, $function, $paramName);

            self::validateCallbackArguments($effectiveTypeNode, $args, $prefix, $registry, $callable);

            try {
                $result = $callable(...$args);
            } catch (TypeError $e) {
                throw ErrorFactory::prepareException($e);
            }

            self::validateCallbackByRefMutations($effectiveTypeNode, $args, $prefix, $registry, $callable);

            return self::validateCallbackReturn($effectiveTypeNode, $result, $prefix, $registry, $callable);
        };
    }

    /**
     * @param array<int|string, mixed> $args
     */
    private static function resolveEffectiveCallableTypeNode(
        CallableTypeNode $typeNode,
        array $args,
        string $prefix,
        TypeValidatorRegistry $registry,
        mixed $callable = null,
        string $function = '',
        string $paramName = 'callback'
    ): CallableTypeNode {
        if ($typeNode->templateTypes === []) {
            return $typeNode;
        }

        /** @var array<string, TemplateTagValueNode> $localTemplates */
        $localTemplates = [];
        foreach ($typeNode->templateTypes as $tTag) {
            if (! SpecialTypeResolver::isBuiltInTypeKeyword($tTag->name)) {
                $localTemplates[$tTag->name] = $tTag;
            }
        }

        if ($localTemplates === []) {
            return $typeNode;
        }

        $sigParts = [];
        foreach ($args as $arg) {
            $sigParts[] = get_debug_type($arg);
        }
        $sig = implode('|', $sigParts);

        if ($function !== '' && isset(self::$specializedCallableCache[$function][$paramName][$sig])) {
            return self::$specializedCallableCache[$function][$paramName][$sig];
        }

        $boundLocal = [];
        $argValues = array_values($args);

        foreach ($typeNode->parameters as $index => $paramNode) {
            $rawParamName = ltrim($paramNode->parameterName !== null ? $paramNode->parameterName : '', '$');

            if ($paramNode->isVariadic) {
                $variadicVals = \array_slice($argValues, $index);
                foreach ($variadicVals as $vIdx => $vVal) {
                    self::inferLocalTemplateFromParam(
                        $paramNode->type,
                        $vVal,
                        $localTemplates,
                        $boundLocal,
                        $prefix . ' variadic argument #' . ($index + $vIdx + 1),
                        $registry,
                        $callable,
                        $function
                    );
                }

                break;
            }

            $val = null;
            $hasVal = false;

            if ($rawParamName !== '' && \array_key_exists($rawParamName, $args)) {
                $val = $args[$rawParamName];
                $hasVal = true;
            } elseif (\array_key_exists($index, $argValues)) {
                $val = $argValues[$index];
                $hasVal = true;
            }

            if ($hasVal) {
                $argLabel = $rawParamName !== '' ? "\$$rawParamName" : ('argument #' . ($index + 1));
                self::inferLocalTemplateFromParam(
                    $paramNode->type,
                    $val,
                    $localTemplates,
                    $boundLocal,
                    $prefix . ' ' . $argLabel,
                    $registry,
                    $callable,
                    $function
                );
            }
        }

        if ($callable instanceof Closure) {
            $ref = new ReflectionFunction($callable);
            if ($ref->hasReturnType()) {
                $retType = $ref->getReturnType();
                if ($retType instanceof \ReflectionNamedType && $retType->getName() !== 'mixed') {
                    $retName = $retType->getName();
                    if ($typeNode->returnType instanceof IdentifierTypeNode && isset($localTemplates[$typeNode->returnType->name])) {
                        $rName = $typeNode->returnType->name;
                        if (! isset($boundLocal[$rName])) {
                            $boundLocal[$rName] = new IdentifierTypeNode($retName);
                        }
                    }
                }
            }
        }

        $resolvedParams = [];
        foreach ($typeNode->parameters as $p) {
            $resolvedParams[] = new CallableTypeParameterNode(
                TemplateSubstitutor::substitute($p->type, $boundLocal, $localTemplates),
                $p->isReference,
                $p->isVariadic,
                $p->parameterName,
                $p->isOptional
            );
        }

        $resolvedReturn = TemplateSubstitutor::substitute($typeNode->returnType, $boundLocal, $localTemplates);
        $monomorphizedNode = new CallableTypeNode($typeNode->identifier, $resolvedParams, $resolvedReturn, $typeNode->templateTypes);

        if ($function !== '') {
            self::$specializedCallableCache[$function][$paramName][$sig] = $monomorphizedNode;
        }

        return $monomorphizedNode;
    }

    /**
     * @param array<string, TemplateTagValueNode> $localTemplates
     * @param array<string, TypeNode> $boundLocal
     */
    private static function inferLocalTemplateFromParam(
        TypeNode $typeNode,
        mixed $value,
        array $localTemplates,
        array &$boundLocal,
        string $context,
        TypeValidatorRegistry $registry,
        mixed $callable = null,
        string $function = ''
    ): void {
        if ($typeNode instanceof NullableTypeNode) {
            if ($value !== null) {
                self::inferLocalTemplateFromParam($typeNode->type, $value, $localTemplates, $boundLocal, $context, $registry, $callable, $function);
            }

            return;
        }

        if ($typeNode instanceof IdentifierTypeNode && isset($localTemplates[$typeNode->name])) {
            $tName = $typeNode->name;
            $tTag = $localTemplates[$tName];

            if ($tTag->bound !== null) {
                $boundToValidate = $tTag->bound;
                if ($function !== '') {
                    $boundToValidate = SpecialTypeResolver::resolve($tTag->bound, $function);
                } elseif ($callable instanceof Closure) {
                    $cFile = (new ReflectionFunction($callable))->getFileName();
                    if ($cFile !== false && $cFile !== '') {
                        $boundToValidate = SpecialTypeResolver::resolveForFile($tTag->bound, $cFile);
                    }
                }

                $boundErr = $registry->validate($value, $boundToValidate, $context);
                if ($boundErr !== null) {
                    if ($callable !== null && CallerBoundaryResolver::shouldBypassCallback($callable, $context)) {
                        return;
                    }

                    if (IgnoreManager::isCallerIgnored()) {
                        return;
                    }

                    $handled = ViolationCollector::handle($boundErr, 'callback', null);
                    if ($handled instanceof ErrorMessage) {
                        throw ErrorFactory::prepareException(new TypePHPTypeError($boundErr->getMessage()));
                    }
                }
            }

            $inferred = TemplateManager::inferTypeFromValue($value);

            if (! isset($boundLocal[$tName])) {
                $boundLocal[$tName] = $inferred;
            } else {
                $existingType = $boundLocal[$tName];
                if ($registry->validate($value, $existingType, '') !== null && $tTag->bound !== null) {
                    $boundToCheck = $function !== ''
                        ? SpecialTypeResolver::resolve($tTag->bound, $function)
                        : $tTag->bound;

                    if ($registry->validate($value, $boundToCheck, '') === null) {
                        $boundLocal[$tName] = self::unifyLocalTypes($existingType, $inferred);
                    }
                }
            }

            return;
        }

        if ($typeNode instanceof ArrayTypeNode && \is_array($value)) {
            foreach ($value as $item) {
                self::inferLocalTemplateFromParam($typeNode->type, $item, $localTemplates, $boundLocal, $context, $registry, $callable, $function);
            }

            return;
        }

        if ($typeNode instanceof GenericTypeNode) {
            $baseName = strtolower((string) $typeNode->type);
            if (\in_array($baseName, ['list', 'array', 'iterable'], true) && \is_array($value)) {
                $innerType = $typeNode->genericTypes[1] ?? $typeNode->genericTypes[0] ?? null;
                if ($innerType !== null) {
                    foreach ($value as $item) {
                        self::inferLocalTemplateFromParam($innerType, $item, $localTemplates, $boundLocal, $context, $registry, $callable, $function);
                    }
                }
            }

            return;
        }

        if ($typeNode instanceof ArrayShapeNode && \is_array($value)) {
            $nextIdx = 0;
            foreach ($typeNode->items as $item) {
                $key = match (true) {
                    $item->keyName instanceof ConstExprStringNode => $item->keyName->value,
                    $item->keyName instanceof ConstExprIntegerNode => (int) $item->keyName->value,
                    $item->keyName instanceof IdentifierTypeNode => $item->keyName->name,
                    $item->keyName !== null => (string) $item->keyName,
                    default => $nextIdx,
                };
                if (\is_int($key)) {
                    $nextIdx = max($nextIdx, $key + 1);
                }
                if (\array_key_exists($key, $value)) {
                    self::inferLocalTemplateFromParam($item->valueType, $value[$key], $localTemplates, $boundLocal, $context, $registry, $callable, $function);
                }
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
                    self::inferLocalTemplateFromParam($item->valueType, $propVal, $localTemplates, $boundLocal, $context, $registry, $callable, $function);
                }
            }
        }
    }

    private static function unifyLocalTypes(TypeNode $type1, TypeNode $type2): TypeNode
    {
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

    private static function validateCallbackReturn(
        CallableTypeNode $typeNode,
        mixed $result,
        string $prefix,
        TypeValidatorRegistry $registry,
        mixed $callable
    ): mixed {
        $isVoidReturn = ($typeNode->returnType instanceof IdentifierTypeNode)
            && strtolower($typeNode->returnType->name) === 'void';

        if (! $isVoidReturn) {
            $err = $registry->validate($result, $typeNode->returnType, "$prefix return value");
            if ($err !== null) {
                if (! CallerBoundaryResolver::shouldBypassCallback($callable, $prefix)) {
                    if (IgnoreManager::isCallerIgnored()) {
                        return $result;
                    }

                    $handled = ViolationCollector::handle($err, 'callback', $result);
                    if ($handled instanceof ErrorMessage) {
                        throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
                    }
                }
            }
        }

        if ($typeNode->returnType instanceof CallableTypeNode && self::isCallable($result)) {
            $result = self::wrapTypeNode($typeNode->returnType, $result, "$prefix: Returned callback", $registry);
        }

        return $result;
    }

    /**
     * Enforces strict Closure and static-closure constraints on the provided callable.
     */
    private static function enforceClosureConstraints(string $identifierName, mixed $callable, string $prefix): void
    {
        if (str_contains($identifierName, 'closure') && ! ($callable instanceof Closure)) {
            if (CallerBoundaryResolver::shouldBypassCallback($callable, $prefix)) {
                return;
            }

            if (IgnoreManager::isCallerIgnored()) {
                return;
            }

            $err = new ErrorMessage($prefix . ' must be of type Closure, ' . TypeFormatter::formatGivenValue($callable) . ' given');
            $handled = ViolationCollector::handle($err, 'callback', null);

            if ($handled instanceof ErrorMessage) {
                throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
            }
        }

        if (str_contains($identifierName, 'static') && $callable instanceof Closure) {
            $refFunc = new ReflectionFunction($callable);
            if ($refFunc->getClosureThis() !== null) {
                if (CallerBoundaryResolver::shouldBypassCallback($callable, $prefix)) {
                    return;
                }

                if (IgnoreManager::isCallerIgnored()) {
                    return;
                }

                $err = new ErrorMessage($prefix . ' must be a static Closure (not bound to $this)');
                $handled = ViolationCollector::handle($err, 'callback', null);

                if ($handled instanceof ErrorMessage) {
                    throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
                }
            }
        }
    }

    /**
     * Validates variadic, positional, and named arguments passed into an intercepted callback.
     *
     * @param array<int|string, mixed> $args
     */
    private static function validateCallbackArguments(
        CallableTypeNode $typeNode,
        array &$args,
        string $prefix,
        TypeValidatorRegistry $registry,
        mixed $callable = null
    ): void {
        $argValues = array_values($args);
        $argCount = \count($argValues);

        foreach ($typeNode->parameters as $index => $paramNode) {
            $rawParamName = ltrim($paramNode->parameterName !== null ? $paramNode->parameterName : '', '$');

            if ($paramNode->isVariadic) {
                for ($vIdx = $index; $vIdx < $argCount; $vIdx++) {
                    $err = $registry->validate($argValues[$vIdx], $paramNode->type, "$prefix variadic argument #" . ($vIdx + 1));
                    if ($err !== null) {
                        if ($callable !== null && CallerBoundaryResolver::shouldBypassCallback($callable, $prefix)) {
                            continue;
                        }

                        if (IgnoreManager::isCallerIgnored()) {
                            break;
                        }

                        $handled = ViolationCollector::handle($err, 'callback', null);
                        if ($handled instanceof ErrorMessage) {
                            throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
                        }
                    }
                }

                break;
            }

            $val = null;
            $hasVal = false;

            if ($rawParamName !== '' && \array_key_exists($rawParamName, $args)) {
                $val = $args[$rawParamName];
                $hasVal = true;
            } elseif (\array_key_exists($index, $argValues)) {
                $val = $argValues[$index];
                $hasVal = true;
            }

            if ($hasVal) {
                $argLabel = $rawParamName !== '' ? "\$$rawParamName" : ('argument #' . ($index + 1));
                $err = $registry->validate($val, $paramNode->type, "$prefix $argLabel");
                if ($err !== null) {
                    if ($callable !== null && CallerBoundaryResolver::shouldBypassCallback($callable, $prefix)) {
                        continue;
                    }

                    if (IgnoreManager::isCallerIgnored()) {
                        continue;
                    }

                    $handled = ViolationCollector::handle($err, 'callback', null);
                    if ($handled instanceof ErrorMessage) {
                        throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
                    }
                }
            }
        }
    }

    /**
     * Validates in-place reference mutations after the callback finishes execution.
     *
     * @param array<int|string, mixed> $args
     */
    private static function validateCallbackByRefMutations(
        CallableTypeNode $typeNode,
        array &$args,
        string $prefix,
        TypeValidatorRegistry $registry,
        mixed $callable = null
    ): void {
        $argValues = array_values($args);
        $argCount = \count($argValues);

        foreach ($typeNode->parameters as $index => $paramNode) {
            if (! $paramNode->isReference) {
                continue;
            }

            $rawParamName = ltrim($paramNode->parameterName !== null ? $paramNode->parameterName : '', '$');

            if ($paramNode->isVariadic) {
                for ($vIdx = $index; $vIdx < $argCount; $vIdx++) {
                    $err = $registry->validate($argValues[$vIdx], $paramNode->type, "$prefix variadic argument #" . ($vIdx + 1));
                    if ($err !== null) {
                        if ($callable !== null && CallerBoundaryResolver::shouldBypassCallback($callable, $prefix)) {
                            continue;
                        }

                        if (IgnoreManager::isCallerIgnored()) {
                            break;
                        }

                        $handled = ViolationCollector::handle($err, 'callback', null);
                        if ($handled instanceof ErrorMessage) {
                            throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
                        }
                    }
                }

                break;
            }

            $val = null;
            $hasVal = false;

            if ($rawParamName !== '' && \array_key_exists($rawParamName, $args)) {
                $val = $args[$rawParamName];
                $hasVal = true;
            } elseif (\array_key_exists($index, $argValues)) {
                $val = $argValues[$index];
                $hasVal = true;
            }

            if ($hasVal) {
                $argLabel = $rawParamName !== '' ? "\$$rawParamName" : ('argument #' . ($index + 1));
                $err = $registry->validate($val, $paramNode->type, "$prefix $argLabel");
                if ($err !== null) {
                    if ($callable !== null && CallerBoundaryResolver::shouldBypassCallback($callable, $prefix)) {
                        continue;
                    }

                    if (IgnoreManager::isCallerIgnored()) {
                        continue;
                    }

                    $handled = ViolationCollector::handle($err, 'callback', null);
                    if ($handled instanceof ErrorMessage) {
                        throw ErrorFactory::prepareException(new TypePHPTypeError($err->getMessage()));
                    }
                }
            }
        }
    }

    /**
     * @param array<int|string, mixed> $extra
     *
     * @return array<int|string, mixed>
     */
    private static function rebuildArgs1(mixed $a0, array $extra): array
    {
        $args = [];
        if ($a0 !== self::UNSET_ARG) {
            $args[] = $a0;
        }
        foreach ($extra as $k => $v) {
            if (\is_int($k)) {
                $args[] = $v;
            } else {
                $args[$k] = $v;
            }
        }

        return $args;
    }

    /**
     * @param array<int|string, mixed> $extra
     *
     * @return array<int|string, mixed>
     */
    private static function rebuildArgs2(mixed $a0, mixed $a1, array $extra): array
    {
        $args = [];
        if ($a0 !== self::UNSET_ARG) {
            $args[] = $a0;
        }
        if ($a1 !== self::UNSET_ARG) {
            $args[] = $a1;
        }
        foreach ($extra as $k => $v) {
            if (\is_int($k)) {
                $args[] = $v;
            } else {
                $args[$k] = $v;
            }
        }

        return $args;
    }
}
