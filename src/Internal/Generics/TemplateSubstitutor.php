<?php

declare(strict_types=1);

namespace TypePHP\Internal\Generics;

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeUnsealedTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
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
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Docblock\BoundedAliasTypeNode;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\InvalidGenericAliasBoundTypeNode;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\ClassNameValidator;

/**
 * @internal Recursively substitutes template placeholders (like T) with their bound concrete types (like int).
 */
final class TemplateSubstitutor
{
    /**
     * Recursively substitutes template placeholders (like T) with their bound concrete types (like int).
     *
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     */
    public static function substitute(TypeNode $node, array $boundTemplates, array $declaredTemplates = []): TypeNode
    {
        if (\count($boundTemplates) === 0 && \count($declaredTemplates) === 0) {
            return $node;
        }

        /** @var array<int, IdentifierTypeNode> $recursiveMemo */
        $recursiveMemo = [];

        return self::substituteNode($node, $boundTemplates, $declaredTemplates, [], $recursiveMemo);
    }

    /**
     * Flattens, deduplicates, and normalizes union types recursively.
     *
     * @param array<TypeNode> $types
     */
    public static function normalizeUnion(array $types): TypeNode
    {
        $unique = [];
        /** @var list<TypeNode> $deduped */
        $deduped = [];
        $sawNever = false;

        foreach (self::flatten($types, UnionTypeNode::class) as $t) {
            if ($t instanceof IdentifierTypeNode) {
                $lower = strtolower($t->name);
                if ($lower === 'mixed') {
                    return new IdentifierTypeNode('mixed');
                }
                if ($lower === 'never' || $lower === 'never-return' || $lower === 'never-returns' || $lower === 'no-return') {
                    $sawNever = true;

                    continue;
                }
            }

            $str = (string) $t;
            if (! isset($unique[$str])) {
                $unique[$str] = true;
                $deduped[] = $t;
            }
        }

        if (\count($deduped) === 0) {
            return new IdentifierTypeNode($sawNever ? 'never' : 'mixed');
        }

        return \count($deduped) === 1 ? $deduped[0] : new UnionTypeNode($deduped);
    }

    /**
     * Flattens, deduplicates, and normalizes intersection types recursively.
     *
     * @param array<TypeNode> $types
     */
    public static function normalizeIntersection(array $types): TypeNode
    {
        $unique = [];
        /** @var list<TypeNode> $deduped */
        $deduped = [];

        foreach (self::flatten($types, IntersectionTypeNode::class) as $t) {
            if ($t instanceof IdentifierTypeNode && strtolower($t->name) === 'mixed') {
                continue;
            }

            $str = (string) $t;
            if (! isset($unique[$str])) {
                $unique[$str] = true;
                $deduped[] = $t;
            }
        }

        if (\count($deduped) === 0) {
            return new IdentifierTypeNode('mixed');
        }

        return \count($deduped) === 1 ? $deduped[0] : new IntersectionTypeNode($deduped);
    }

    /**
     * Inlines nested nodes of the given container class iteratively while preserving in-order traversal.
     *
     * @param array<TypeNode> $types
     * @param class-string<UnionTypeNode>|class-string<IntersectionTypeNode> $containerClass
     *
     * @return list<TypeNode>
     */
    private static function flatten(array $types, string $containerClass): array
    {
        $result = [];

        foreach ($types as $t) {
            if ($t instanceof $containerClass) {
                $stack = array_reverse($t->types);
                while ($stack !== []) {
                    $item = array_pop($stack);
                    if ($item instanceof $containerClass) {
                        for ($k = \count($item->types) - 1; $k >= 0; $k--) {
                            $stack[] = $item->types[$k];
                        }
                    } else {
                        $result[] = $item;
                    }
                }
            } else {
                $result[] = $t;
            }
        }

        return $result;
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteNode(
        TypeNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): TypeNode {
        if ($node instanceof InvalidGenericAliasBoundTypeNode) {
            return $node;
        }

        if ($node instanceof BoundedAliasTypeNode) {
            $subInner = self::substituteNode($node->inner, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
            $subConstraints = [];

            foreach ($node->constraints as $constraint) {
                $subConstraints[] = [
                    'alias' => $constraint['alias'],
                    'template' => $constraint['template'],
                    'arg' => self::substituteNode($constraint['arg'], $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
                    'bound' => self::substituteNode($constraint['bound'], $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
                ];
            }

            return (new BoundedAliasTypeNode($subInner, $subConstraints))->evaluateConstraints();
        }

        if ($node instanceof IdentifierTypeNode) {
            return self::substituteIdentifier($node, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        if ($node instanceof CallableTypeNode) {
            return self::substituteCallable($node, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        if ($node instanceof ConditionalTypeNode) {
            return self::substituteConditional($node, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        if ($node instanceof ConditionalTypeForParameterNode) {
            return self::substituteParameterConditional($node, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        if ($node instanceof ArrayTypeNode) {
            $inner = self::substituteNode($node->type, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);

            return $inner === $node->type ? $node : new ArrayTypeNode($inner);
        }

        if ($node instanceof TemplateDeclarationTypeNode) {
            $bound = self::substituteNode($node->bound, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);

            return $bound === $node->bound ? $node : new TemplateDeclarationTypeNode($node->name, $bound);
        }

        if ($node instanceof GenericTypeNode) {
            return self::substituteGeneric($node, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        if ($node instanceof NullableTypeNode) {
            $inner = self::substituteNode($node->type, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);

            return $inner === $node->type ? $node : new NullableTypeNode($inner);
        }

        if ($node instanceof UnionTypeNode) {
            $types = [];
            $changed = false;
            foreach ($node->types as $t) {
                $sub = self::substituteNode($t, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
                if ($sub !== $t) {
                    $changed = true;
                }
                $types[] = $sub;
            }

            return $changed ? self::normalizeUnion($types) : $node;
        }

        if ($node instanceof IntersectionTypeNode) {
            $types = [];
            $changed = false;
            foreach ($node->types as $t) {
                $sub = self::substituteNode($t, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
                if ($sub !== $t) {
                    $changed = true;
                }
                $types[] = $sub;
            }

            return $changed ? self::normalizeIntersection($types) : $node;
        }

        if ($node instanceof ArrayShapeNode) {
            return self::substituteArrayShape($node, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        if ($node instanceof ObjectShapeNode) {
            return self::substituteObjectShape($node, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        if ($node instanceof OffsetAccessTypeNode) {
            return self::substituteOffsetAccess($node, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        return $node;
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteIdentifier(
        IdentifierTypeNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): TypeNode {
        if (isset($boundTemplates[$node->name])) {
            return $boundTemplates[$node->name];
        }

        $recursiveTarget = $node->getAttribute('typephp_recursive_alias');
        if ($recursiveTarget instanceof TypeNode) {
            $allTemplateKeys = $declaredTemplates === []
                ? $boundTemplates
                : ($boundTemplates === [] ? $declaredTemplates : [...$declaredTemplates, ...$boundTemplates]);

            if (! DocblockParser::typeReferencesTemplate($recursiveTarget, $allTemplateKeys)) {
                return $node;
            }

            $targetId = spl_object_id($recursiveTarget);
            if (isset($recursiveMemo[$targetId])) {
                return $recursiveMemo[$targetId];
            }

            $placeholder = new IdentifierTypeNode($node->name);
            $placeholder->setAttribute('typephp_recursive_alias_name', $node->getAttribute('typephp_recursive_alias_name') ?? $node->name);
            $placeholder->setAttribute('typephp_resolved', true);
            $recursiveMemo[$targetId] = $placeholder;

            $substitutedTarget = self::substituteNode($recursiveTarget, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
            $placeholder->setAttribute('typephp_recursive_alias', $substitutedTarget);

            return $placeholder;
        }

        if (isset($declaredTemplates[$node->name])) {
            if (isset($visited[$node->name])) {
                return new IdentifierTypeNode('mixed');
            }
            $visited[$node->name] = true;

            $templateTag = $declaredTemplates[$node->name];
            $fallback = $templateTag->default ?? $templateTag->bound ?? new IdentifierTypeNode('mixed');

            return self::substituteNode($fallback, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        }

        return $node;
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteCallable(
        CallableTypeNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): CallableTypeNode {
        $localTemplateNames = [];
        foreach ($node->templateTypes as $tTag) {
            $localTemplateNames[$tTag->name] = true;
        }

        $unboundLocalNames = array_diff_key($localTemplateNames, $boundTemplates);
        $effectiveDeclared = $unboundLocalNames !== []
            ? array_diff_key($declaredTemplates, $unboundLocalNames)
            : $declaredTemplates;

        $parameters = [];
        foreach ($node->parameters as $param) {
            $parameters[] = new CallableTypeParameterNode(
                self::substituteNode($param->type, $boundTemplates, $effectiveDeclared, $visited, $recursiveMemo),
                $param->isReference,
                $param->isVariadic,
                $param->parameterName,
                $param->isOptional
            );
        }

        $returnType = self::substituteNode($node->returnType, $boundTemplates, $effectiveDeclared, $visited, $recursiveMemo);

        return new CallableTypeNode(
            $node->identifier,
            $parameters,
            $returnType,
            $node->templateTypes
        );
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteConditional(
        ConditionalTypeNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): ConditionalTypeNode {
        return new ConditionalTypeNode(
            self::substituteNode($node->subjectType, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
            self::substituteNode($node->targetType, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
            self::substituteNode($node->if, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
            self::substituteNode($node->else, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
            $node->negated
        );
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteParameterConditional(
        ConditionalTypeForParameterNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): ConditionalTypeForParameterNode {
        return new ConditionalTypeForParameterNode(
            $node->parameterName,
            self::substituteNode($node->targetType, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
            self::substituteNode($node->if, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
            self::substituteNode($node->else, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo),
            $node->negated
        );
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    /**
     * Evaluates the inner type argument of `new<Arg>` into its instantiated object TypeNode,
     * or returns null if the argument still contains unresolved templates.
     */
    public static function resolveNewType(TypeNode $arg): ?TypeNode
    {
        while ($arg instanceof NullableTypeNode) {
            $arg = $arg->type;
        }

        if ($arg instanceof UnionTypeNode) {
            $resolvedMembers = [];
            foreach ($arg->types as $member) {
                $resolved = self::resolveNewType($member);
                if ($resolved === null) {
                    return null;
                }
                $resolvedMembers[] = $resolved;
            }

            return $resolvedMembers !== [] ? self::normalizeUnion($resolvedMembers) : new IdentifierTypeNode('object');
        }

        if ($arg instanceof ConstTypeNode) {
            $expr = $arg->constExpr;
            if ($expr instanceof ConstExprStringNode) {
                $className = ltrim($expr->value, '\\');
                if (ClassNameValidator::isValidClassString($className)) {
                    $resolved = new IdentifierTypeNode($className);
                    $resolved->setAttribute('typephp_resolved', true);

                    return $resolved;
                }

                return null;
            }

            if ($expr instanceof ConstFetchNode) {
                if ($expr->className !== '' && strtolower($expr->name) === 'class') {
                    $className = ltrim($expr->className, '\\');
                    $lowerClass = strtolower($className);
                    if (
                        $lowerClass !== 'self'
                        && $lowerClass !== 'static'
                        && $lowerClass !== 'parent'
                        && $lowerClass !== '$this'
                        && ClassNameValidator::isValid($className)
                    ) {
                        $resolved = new IdentifierTypeNode($className);
                        $resolved->setAttribute('typephp_resolved', true);

                        return $resolved;
                    }

                    return null;
                }

                $rawVal = self::resolveConstantFetchString($expr->className, $expr->name);
                if ($rawVal !== null) {
                    $className = ltrim($rawVal, '\\');
                    if (ClassNameValidator::isValidClassString($className)) {
                        $resolved = new IdentifierTypeNode($className);
                        $resolved->setAttribute('typephp_resolved', true);

                        return $resolved;
                    }
                }

                return null;
            }

            return null;
        }

        if ($arg instanceof GenericTypeNode) {
            $base = strtolower((string) $arg->type);
            if ($base === 'class-string') {
                return $arg->genericTypes[0] ?? new IdentifierTypeNode('object');
            }

            if ($base === 'value-of' || $base === 'key-of') {
                $expanded = TemplateManager::expandKeyOrValueOf($arg);
                if ($expanded !== null) {
                    return self::resolveNewType($expanded);
                }
            }

            return null;
        }

        if ($arg instanceof IdentifierTypeNode) {
            $lower = strtolower($arg->name);
            if ($lower === 'class-string' || $lower === 'mixed' || $lower === 'string' || $lower === 'object') {
                return new IdentifierTypeNode('object');
            }

            return null;
        }

        return null;
    }

    private static function resolveConstantFetchString(string $fqcn, string $constName): ?string
    {
        try {
            if ($fqcn !== '') {
                $lowerClass = strtolower($fqcn);
                if ($lowerClass === 'self' || $lowerClass === 'static' || $lowerClass === 'parent' || $lowerClass === '$this') {
                    return null;
                }

                if (ClassNameValidator::isValid($fqcn) && (class_exists($fqcn) || interface_exists($fqcn) || enum_exists($fqcn))) {
                    /** @var class-string<object> $fqcn */
                    $refClass = new \ReflectionClass($fqcn);
                    if ($refClass->hasConstant($constName)) {
                        $val = $refClass->getConstant($constName);

                        return \is_string($val) ? $val : null;
                    }
                }

                return null;
            }

            if (\defined($constName)) {
                $val = \constant($constName);

                return \is_string($val) ? $val : null;
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return null;
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteGeneric(
        GenericTypeNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): TypeNode {
        $type = self::substituteNode($node->type, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        $changed = ($type !== $node->type);
        $baseType = $type instanceof IdentifierTypeNode ? $type : $node->type;
        $isClassStringMap = $baseType instanceof IdentifierTypeNode && strtolower($baseType->name) === 'class-string-map';

        $argBound = $boundTemplates;
        $argDeclared = $declaredTemplates;
        $genericTypes = [];

        foreach ($node->genericTypes as $idx => $gt) {
            if ($idx === 0 && $gt instanceof TemplateDeclarationTypeNode) {
                $sub = self::substituteNode($gt, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
                unset($argBound[$gt->name], $argDeclared[$gt->name]);
            } elseif ($idx === 0 && $isClassStringMap && $gt instanceof IdentifierTypeNode) {
                $sub = $gt;
                unset($argBound[$gt->name], $argDeclared[$gt->name]);
            } else {
                $sub = self::substituteNode($gt, $argBound, $argDeclared, $visited, $recursiveMemo);
            }

            if ($sub !== $gt) {
                $changed = true;
            }
            $genericTypes[] = $sub;
        }

        if ($baseType instanceof IdentifierTypeNode && strtolower($baseType->name) === 'new' && isset($genericTypes[0])) {
            $resolvedNew = self::resolveNewType($genericTypes[0]);
            if ($resolvedNew !== null) {
                return $resolvedNew;
            }
        }

        if (! $changed) {
            return $node;
        }

        return new GenericTypeNode($baseType, $genericTypes, $node->variances);
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteArrayShape(
        ArrayShapeNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): ArrayShapeNode {
        $newItems = [];
        foreach ($node->items as $item) {
            $newItems[] = new ArrayShapeItemNode(
                $item->keyName,
                $item->optional,
                self::substituteNode($item->valueType, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo)
            );
        }

        $newUnsealed = null;
        if ($node->unsealedType !== null) {
            $valBound = $boundTemplates;
            $valDeclared = $declaredTemplates;
            $unsealedKey = $node->unsealedType->keyType !== null
                ? self::substituteNode($node->unsealedType->keyType, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo)
                : null;
            if ($node->unsealedType->keyType instanceof TemplateDeclarationTypeNode) {
                unset($valBound[$node->unsealedType->keyType->name], $valDeclared[$node->unsealedType->keyType->name]);
            }
            $unsealedVal = self::substituteNode($node->unsealedType->valueType, $valBound, $valDeclared, $visited, $recursiveMemo);
            $newUnsealed = new ArrayShapeUnsealedTypeNode($unsealedVal, $unsealedKey);
        }

        if ($node->sealed) {
            return ArrayShapeNode::createSealed($newItems, $node->kind);
        }

        return ArrayShapeNode::createUnsealed($newItems, $newUnsealed, $node->kind);
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteObjectShape(
        ObjectShapeNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): ObjectShapeNode {
        $newItems = [];
        foreach ($node->items as $item) {
            $newItems[] = new ObjectShapeItemNode(
                $item->keyName,
                $item->optional,
                self::substituteNode($item->valueType, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo)
            );
        }

        return new ObjectShapeNode($newItems);
    }

    /**
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     * @param array<string, true> $visited
     * @param array<int, IdentifierTypeNode> $recursiveMemo
     */
    private static function substituteOffsetAccess(
        OffsetAccessTypeNode $node,
        array $boundTemplates,
        array $declaredTemplates,
        array $visited,
        array &$recursiveMemo
    ): TypeNode {
        $baseType = self::substituteNode($node->type, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);
        $offsetType = self::substituteNode($node->offset, $boundTemplates, $declaredTemplates, $visited, $recursiveMemo);

        if ($offsetType instanceof UnionTypeNode) {
            $unionResults = [];
            $allResolved = true;
            foreach ($offsetType->types as $offsetMember) {
                $memberResult = self::resolveSingleOffset($baseType, $offsetMember);
                if ($memberResult === null) {
                    $allResolved = false;

                    break;
                }
                $unionResults[] = $memberResult;
            }

            if ($allResolved && $unionResults !== []) {
                return self::normalizeUnion($unionResults);
            }
        } else {
            $resolved = self::resolveSingleOffset($baseType, $offsetType);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        if ($baseType === $node->type && $offsetType === $node->offset) {
            return $node;
        }

        return new OffsetAccessTypeNode($baseType, $offsetType);
    }

    private static function resolveSingleOffset(TypeNode $baseType, TypeNode $offsetType): ?TypeNode
    {
        if ($baseType instanceof ArrayShapeNode) {
            $offsetKey = self::extractOffsetKey($offsetType);

            if ($offsetKey !== null) {
                $autoIdx = 0;
                foreach ($baseType->items as $item) {
                    $itemKey = match (true) {
                        $item->keyName instanceof ConstExprStringNode => $item->keyName->value,
                        $item->keyName instanceof ConstExprIntegerNode => (int) $item->keyName->value,
                        $item->keyName instanceof IdentifierTypeNode => $item->keyName->name,
                        default => $autoIdx,
                    };

                    if (\is_int($itemKey)) {
                        $autoIdx = max($autoIdx, $itemKey + 1);
                    }

                    if ($itemKey === $offsetKey) {
                        return $item->valueType;
                    }
                }

                if ($baseType->unsealedType !== null) {
                    return $baseType->unsealedType->valueType;
                }
            }
        } elseif ($baseType instanceof ConstTypeNode && $baseType->constExpr instanceof ConstFetchNode) {
            $offsetKey = self::extractOffsetKey($offsetType);
            if ($offsetKey !== null) {
                return SpecialTypeResolver::resolveConstantOffsetValue(
                    $baseType->constExpr->className,
                    $baseType->constExpr->name,
                    $offsetKey
                );
            }
        } elseif ($baseType instanceof GenericTypeNode) {
            $baseName = strtolower((string) $baseType->type);
            if (\in_array($baseName, ['list', 'non-empty-list', 'non-empty-array-list'], true)) {
                return $baseType->genericTypes[0] ?? new IdentifierTypeNode('mixed');
            }
            if (\in_array($baseName, ['array', 'non-empty-array', 'iterable'], true)) {
                return $baseType->genericTypes[1] ?? $baseType->genericTypes[0] ?? new IdentifierTypeNode('mixed');
            }
        } elseif ($baseType instanceof ArrayTypeNode) {
            return $baseType->type;
        }

        return null;
    }

    private static function extractOffsetKey(TypeNode $offsetType): string|int|null
    {
        if ($offsetType instanceof ConstTypeNode) {
            if ($offsetType->constExpr instanceof ConstExprStringNode) {
                return $offsetType->constExpr->value;
            }
            if ($offsetType->constExpr instanceof ConstExprIntegerNode) {
                return (int) $offsetType->constExpr->value;
            }
        } elseif ($offsetType instanceof IdentifierTypeNode) {
            return $offsetType->name;
        }

        return null;
    }
}
