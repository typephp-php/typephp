<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast\Elimination\Evaluator;

use BackedEnum;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\BitwiseOr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use ReflectionClass;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Io\CacheManager;
use UnitEnum;

/**
 * Statically evaluates whether constant fetches, enum cases, bitmasks,
 * and wildcard patterns satisfy expected TypeNode contracts.
 *
 * @internal
 */
final class ConstantAndEnumEvaluator
{
    /**
     * O(1) hash map of relative class keywords.
     *
     * @var array<string, true>
     */
    private const RELATIVE_CLASS_KEYWORDS = [
        'self' => true,
        'static' => true,
        'parent' => true,
        '$this' => true,
    ];

    /**
     * Determines whether an expression satisfies constant or enum contracts.
     *
     * Flow of logic:
     * 1. Evaluates ClassConstFetch nodes against exact constants, wildcards, and loaded enum cases.
     * 2. Evaluates bitwise OR expressions (A | B) against `int-mask-of` wildcards.
     * 3. Evaluates backed enum property reads (Enum::Case->value) against `value-of<Enum>`.
     */
    public static function satisfies(
        Expr $expr,
        TypeNode $typeNode,
        string $currentFile = '',
        ?string $currentNamespace = null
    ): bool {
        if ($expr instanceof ClassConstFetch) {
            return self::satisfiesClassConst($expr, $typeNode, $currentFile, $currentNamespace);
        }

        if ($expr instanceof BitwiseOr) {
            return self::satisfiesBitwiseOr($expr, $typeNode, $currentFile, $currentNamespace);
        }

        if ($expr instanceof PropertyFetch) {
            return self::satisfiesEnumBackingValue($expr, $typeNode, $currentFile, $currentNamespace);
        }

        return false;
    }

    /**
     * Evaluates a class constant fetch against ConstTypeNode, IdentifierTypeNode, or int-mask-of.
     */
    private static function satisfiesClassConst(
        ClassConstFetch $fetch,
        TypeNode $typeNode,
        string $currentFile,
        ?string $currentNamespace = null
    ): bool {
        if (! ($fetch->class instanceof Name) || ! ($fetch->name instanceof Identifier)) {
            return false;
        }

        $constName = $fetch->name->toString();
        if (strtolower($constName) === 'class') {
            return false;
        }

        $targetClassNode = $fetch->class;

        if ($typeNode instanceof ConstTypeNode && $typeNode->constExpr instanceof ConstFetchNode) {
            if (! self::classesMatch($targetClassNode, $typeNode->constExpr->className, $currentFile, $currentNamespace)) {
                return false;
            }

            $docConstName = $typeNode->constExpr->name;

            if (str_contains($docConstName, '*')) {
                return self::matchesWildcard($constName, $docConstName);
            }

            return $constName === $docConstName;
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            if (! self::classesMatch($targetClassNode, $typeNode->name, $currentFile, $currentNamespace)) {
                return false;
            }

            $resolvedEnum = self::resolveClassForReflection($targetClassNode, $currentFile, $currentNamespace);
            if ($resolvedEnum === '' || ! enum_exists($resolvedEnum, false)) {
                return false;
            }

            return self::isEnumCase($resolvedEnum, $constName);
        }

        if ($typeNode instanceof GenericTypeNode && strtolower((string) $typeNode->type) === 'int-mask-of') {
            $inner = $typeNode->genericTypes[0] ?? null;
            if ($inner instanceof ConstTypeNode && $inner->constExpr instanceof ConstFetchNode) {
                if (! self::classesMatch($targetClassNode, $inner->constExpr->className, $currentFile, $currentNamespace)) {
                    return false;
                }

                $isSyntheticSelf = $currentFile === ''
                    && ! $targetClassNode->isFullyQualified()
                    && ! $targetClassNode->isRelative()
                    && strtolower($targetClassNode->toString()) === 'self';

                if (! $isSyntheticSelf) {
                    $resolvedClass = self::resolveClassForReflection($targetClassNode, $currentFile, $currentNamespace);
                    if (! self::isLoadedIntConstant($resolvedClass, $constName)) {
                        return false;
                    }
                }

                $pattern = $inner->constExpr->name;
                if (str_contains($pattern, '*')) {
                    return self::matchesWildcard($constName, $pattern);
                }

                return $constName === $pattern;
            }
        }

        return false;
    }

    /**
     * Recursively verifies that both operands of a bitwise OR expression satisfy an `int-mask-of` wildcard.
     */
    private static function satisfiesBitwiseOr(
        BitwiseOr $expr,
        TypeNode $typeNode,
        string $currentFile,
        ?string $currentNamespace = null
    ): bool {
        if (! ($typeNode instanceof GenericTypeNode) || strtolower((string) $typeNode->type) !== 'int-mask-of') {
            return false;
        }

        return self::satisfies($expr->left, $typeNode, $currentFile, $currentNamespace)
            && self::satisfies($expr->right, $typeNode, $currentFile, $currentNamespace);
    }

    /**
     * Verifies whether a BackedEnum::Case->value property access satisfies `value-of<Enum>`.
     */
    private static function satisfiesEnumBackingValue(
        PropertyFetch $fetch,
        TypeNode $typeNode,
        string $currentFile,
        ?string $currentNamespace = null
    ): bool {
        if (! ($fetch->name instanceof Identifier) || $fetch->name->name !== 'value') {
            return false;
        }

        if (! ($fetch->var instanceof ClassConstFetch) || ! ($fetch->var->class instanceof Name) || ! ($fetch->var->name instanceof Identifier)) {
            return false;
        }

        if (! ($typeNode instanceof GenericTypeNode) || strtolower((string) $typeNode->type) !== 'value-of') {
            return false;
        }

        $enumTarget = $typeNode->genericTypes[0] ?? null;
        if (! ($enumTarget instanceof IdentifierTypeNode)) {
            return false;
        }

        $enumClassNode = $fetch->var->class;
        $caseName = $fetch->var->name->toString();

        if (strtolower($caseName) === 'class') {
            return false;
        }

        if (! self::classesMatch($enumClassNode, $enumTarget->name, $currentFile, $currentNamespace)) {
            return false;
        }

        $resolvedEnum = self::resolveClassForReflection($enumClassNode, $currentFile, $currentNamespace);
        if ($resolvedEnum === '' || ! enum_exists($resolvedEnum, false) || ! is_subclass_of($resolvedEnum, BackedEnum::class)) {
            return false;
        }

        return self::isEnumCase($resolvedEnum, $caseName);
    }

    /**
     * Verifies whether an AST class Name node and a PHPDoc class name deterministically denote the same class/enum.
     */
    private static function classesMatch(Name $fetchClassNode, string $docClass, string $currentFile, ?string $currentNamespace = null): bool
    {
        if ($docClass === '') {
            return false;
        }

        $lowerFetch = strtolower($fetchClassNode->toString());
        $lowerDoc = strtolower($docClass);

        if (! $fetchClassNode->isFullyQualified() && ! $fetchClassNode->isRelative()) {
            if ($lowerFetch === 'self' && $lowerDoc === 'self') {
                return true;
            }

            if (isset(self::RELATIVE_CLASS_KEYWORDS[$lowerFetch])) {
                return false;
            }
        }

        if (isset(self::RELATIVE_CLASS_KEYWORDS[$lowerDoc])) {
            return false;
        }

        return StaticTypeEvaluator::classNamesMatch($fetchClassNode, $docClass, $currentFile, $currentNamespace);
    }

    /**
     * Resolves an AST class Name node to its FQCN without invoking autoloading.
     */
    private static function resolveClassForReflection(Name $classNode, string $currentFile, ?string $currentNamespace = null): string
    {
        $resolved = StaticTypeEvaluator::resolveAstClassName($classNode, $currentFile, $currentNamespace);

        if (
            ! $classNode->isFullyQualified()
            && ! $classNode->isRelative()
            && ! self::isLoadedSymbol($resolved)
        ) {
            $raw = $classNode->toString();
            if (str_contains($raw, '\\') && self::isLoadedSymbol($raw)) {
                return $raw;
            }
        }

        return $resolved;
    }

    /**
     * Checks whether a class, interface, or enum is already loaded without triggering autoloading.
     */
    private static function isLoadedSymbol(string $symbol): bool
    {
        return $symbol !== '' && (
            class_exists($symbol, false)
            || interface_exists($symbol, false)
            || enum_exists($symbol, false)
        );
    }

    /**
     * Verifies via non-autoloading reflection that a constant exists, is not an enum case,
     * and evaluates to a concrete integer.
     */
    private static function isLoadedIntConstant(string $resolvedClass, string $constName): bool
    {
        if (! self::isLoadedSymbol($resolvedClass)) {
            return false;
        }

        try {
            /** @var class-string<object> $resolvedClass */
            $refClass = new ReflectionClass($resolvedClass);
            $refFile = $refClass->getFileName();
            if ($refFile !== false) {
                CacheManager::recordDependency($refFile);
            }
            $refConst = $refClass->getReflectionConstant($constName);
            if ($refConst === false || $refConst->isEnumCase()) {
                return false;
            }

            return \is_int($refConst->getValue());
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return false;
        }
    }

    /**
     * Verifies that a symbol is a declared enum case (excluding regular class constants on enums).
     */
    private static function isEnumCase(string $enumClass, string $caseName): bool
    {
        if (! enum_exists($enumClass, false) || ! is_subclass_of($enumClass, UnitEnum::class)) {
            return false;
        }

        try {
            $refFile = (new ReflectionClass($enumClass))->getFileName();
            if ($refFile !== false) {
                CacheManager::recordDependency($refFile);
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        foreach ($enumClass::cases() as $case) {
            if ($case->name === $caseName) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compares a constant name against a wildcard pattern (e.g. 'STATUS_PAID' vs 'STATUS_*').
     */
    private static function matchesWildcard(string $actualName, string $pattern): bool
    {
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/i';

        return preg_match($regex, $actualName) === 1;
    }
}
