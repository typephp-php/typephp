<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast\Elimination;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Ast\Elimination\Evaluator\ArrayLiteralEvaluator;
use TypePHP\Internal\Ast\Elimination\Evaluator\ConstantAndEnumEvaluator;
use TypePHP\Internal\Ast\Elimination\Evaluator\ObjectEvaluator;
use TypePHP\Internal\Ast\Elimination\Evaluator\ScalarEvaluator;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\Config;

/**
 * Central compile-time evaluator orchestrating static satisfaction checks across AST nodes.
 *
 * @internal
 */
final class StaticTypeEvaluator
{
    /**
     * O(1) hash map of generic containers that carry no object state or WeakMap template bindings.
     *
     * @var array<string, true>
     */
    private const PERMISSIBLE_GENERIC_CONTAINERS = [
        'int' => true,
        'integer' => true,
        'float' => true,
        'double' => true,
        'int-mask' => true,
        'int-mask-of' => true,
        'value-of' => true,
        'list' => true,
        'non-empty-list' => true,
        'array' => true,
        'non-empty-array' => true,
        'iterable' => true,
    ];

    /**
     * Determines whether an AST expression deterministically satisfies a TypeNode contract.
     *
     * @param array<string, TypeNode> $trustedVariableTypes
     */
    public static function satisfies(
        Expr $expr,
        TypeNode $typeNode,
        string $currentFile = '',
        array $trustedVariableTypes = [],
        ?string $currentNamespace = null
    ): bool {
        if (! Config::isEliminateStaticallyProvenChecksEnabled()) {
            return false;
        }

        if ($typeNode instanceof IntersectionTypeNode) {
            return false;
        }

        if ($typeNode instanceof GenericTypeNode) {
            $baseName = strtolower((string) $typeNode->type);
            if (! isset(self::PERMISSIBLE_GENERIC_CONTAINERS[$baseName])) {
                return false;
            }
        }

        if (
            $expr instanceof Variable
            && \is_string($expr->name)
            && isset($trustedVariableTypes[$expr->name])
            && ! EliminationSafetyPolicy::containsObjectGeneric($typeNode)
        ) {
            $resolvedTarget = $currentFile !== ''
                ? SpecialTypeResolver::resolveForFile($typeNode, $currentFile, $currentNamespace, false)
                : $typeNode;

            return TemplateManager::checkVariance(
                $trustedVariableTypes[$expr->name],
                $resolvedTarget,
                GenericTypeNode::VARIANCE_COVARIANT
            );
        }

        if ($expr instanceof Ternary && $expr->if !== null) {
            return self::satisfies($expr->if, $typeNode, $currentFile, $trustedVariableTypes, $currentNamespace)
                && self::satisfies($expr->else, $typeNode, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if ($typeNode instanceof NullableTypeNode) {
            if (ScalarEvaluator::isNullLiteral($expr)) {
                return true;
            }

            return self::satisfies($expr, $typeNode->type, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if ($typeNode instanceof UnionTypeNode) {
            foreach ($typeNode->types as $member) {
                if (self::satisfies($expr, $member, $currentFile, $trustedVariableTypes, $currentNamespace)) {
                    return true;
                }
            }

            return false;
        }

        if ($expr instanceof Array_) {
            return ArrayLiteralEvaluator::satisfies($expr, $typeNode, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        return ConstantAndEnumEvaluator::satisfies($expr, $typeNode, $currentFile, $currentNamespace)
            || ObjectEvaluator::satisfies($expr, $typeNode, $currentFile, $currentNamespace)
            || ScalarEvaluator::satisfies($expr, $typeNode);
    }

    /**
     * Determines whether unsetting a member at the given accessor chain can never
     * violate the target TypeNode contract (e.g., unset($map['k']) on array<K, V> or T[]).
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    public static function isUnsetSafe(TypeNode $typeNode, array $chain, bool $skipConfigCheck = false): bool
    {
        if (! $skipConfigCheck && ! Config::isEliminateStaticallyProvenChecksEnabled()) {
            return false;
        }

        if ($chain === []) {
            return true;
        }

        $firstKind = $chain[0][0];
        if ($firstKind !== 'dim') {
            return false;
        }

        if ($typeNode instanceof NullableTypeNode) {
            return self::isUnsetSafe($typeNode->type, $chain, true);
        }

        if ($typeNode instanceof UnionTypeNode) {
            $hasArrayMember = false;
            foreach ($typeNode->types as $member) {
                if ($member instanceof IdentifierTypeNode && strtolower($member->name) === 'null') {
                    continue;
                }

                $hasArrayMember = true;
                if (! self::isUnsetSafe($member, $chain, true)) {
                    return false;
                }
            }

            return $hasArrayMember;
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            $lower = strtolower($typeNode->name);

            return $lower === 'array' || $lower === 'iterable' || $lower === 'mixed';
        }

        if ($typeNode instanceof ArrayTypeNode) {
            if (\count($chain) === 1) {
                return true;
            }

            return self::isUnsetSafe($typeNode->type, \array_slice($chain, 1), true);
        }

        if ($typeNode instanceof GenericTypeNode) {
            $base = strtolower((string) $typeNode->type);
            if ($base !== 'array' && $base !== 'iterable' && $base !== 'class-string-map') {
                return false;
            }

            if (\count($chain) === 1) {
                return true;
            }

            if ($base === 'class-string-map') {
                return false;
            }

            $genericCount = \count($typeNode->genericTypes);
            if ($genericCount === 0) {
                return true;
            }

            $valueType = $genericCount >= 2 ? $typeNode->genericTypes[1] : $typeNode->genericTypes[0];

            return self::isUnsetSafe($valueType, \array_slice($chain, 1), true);
        }

        return false;
    }

    /**
     * Resolves a PHP AST Name node to its exact FQCN using strict PHP syntactic name resolution
     * rules (without autoloading or global fallback for unqualified names inside a namespace).
     */
    public static function resolveAstClassName(
        Name $nameNode,
        string $currentFile = '',
        ?string $currentNamespace = null
    ): string {
        $raw = $nameNode->toString();

        if ($nameNode->isFullyQualified()) {
            return $raw;
        }

        $namespace = $currentNamespace ?? ($currentFile !== '' ? SpecialTypeResolver::getNamespaceFromFile($currentFile) : '');

        if ($nameNode->isRelative()) {
            return $namespace !== '' ? $namespace . '\\' . $raw : $raw;
        }

        $imports = $currentFile !== ''
            ? SpecialTypeResolver::getUseImportsFromFile($currentFile, $currentNamespace)
            : [];

        if (isset($imports[$raw])) {
            return $imports[$raw];
        }

        if (str_contains($raw, '\\')) {
            [$first, $rest] = explode('\\', $raw, 2);
            if (isset($imports[$first])) {
                return $imports[$first] . '\\' . $rest;
            }
        }

        return $namespace !== '' ? $namespace . '\\' . $raw : $raw;
    }

    /**
     * Deterministically checks whether a PHP AST class Name node and a PHPDoc class name string
     * refer to the exact same class or enum in the given file and namespace context.
     */
    public static function classNamesMatch(
        Name $astClassNode,
        string $docClassName,
        string $currentFile = '',
        ?string $currentNamespace = null
    ): bool {
        if ($docClassName === '') {
            return false;
        }

        $docIsFqn = str_starts_with($docClassName, '\\');
        $docTrimmed = ltrim($docClassName, '\\');
        if ($docTrimmed === '') {
            return false;
        }

        if (! $docIsFqn && SpecialTypeResolver::isBuiltInTypeKeyword($docTrimmed)) {
            return false;
        }

        if ($currentFile === '') {
            if ($astClassNode->isFullyQualified()) {
                return $docIsFqn && $astClassNode->toString() === $docTrimmed;
            }

            if ($astClassNode->isRelative()) {
                if (! $docIsFqn || $currentNamespace === null) {
                    return false;
                }

                $astFqcn = $currentNamespace !== ''
                    ? $currentNamespace . '\\' . $astClassNode->toString()
                    : $astClassNode->toString();

                return $astFqcn === $docTrimmed;
            }

            if ($docIsFqn) {
                return false;
            }

            return $astClassNode->toString() === $docTrimmed;
        }

        $resolvedAstClass = self::resolveAstClassName($astClassNode, $currentFile, $currentNamespace);
        if ($resolvedAstClass === '') {
            return false;
        }

        if ($docIsFqn) {
            return $resolvedAstClass === $docTrimmed;
        }

        $namespace = $currentNamespace ?? SpecialTypeResolver::getNamespaceFromFile($currentFile);
        $imports = SpecialTypeResolver::getUseImportsFromFile($currentFile, $currentNamespace);

        if (isset($imports[$docTrimmed])) {
            $resolvedDocClass = $imports[$docTrimmed];
        } elseif (str_contains($docTrimmed, '\\')) {
            [$first, $rest] = explode('\\', $docTrimmed, 2);
            $resolvedDocClass = isset($imports[$first])
                ? $imports[$first] . '\\' . $rest
                : ($namespace !== '' ? $namespace . '\\' . $docTrimmed : $docTrimmed);
        } else {
            $resolvedDocClass = $namespace !== '' ? $namespace . '\\' . $docTrimmed : $docTrimmed;
        }

        return $resolvedAstClass === $resolvedDocClass;
    }
}
