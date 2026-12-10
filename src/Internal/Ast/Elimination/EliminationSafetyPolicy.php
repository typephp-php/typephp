<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast\Elimination;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\OffsetAccessTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Docblock\BoundedAliasTypeNode;
use TypePHP\Internal\Docblock\InvalidGenericAliasBoundTypeNode;

/**
 * Enforces LSP safety rules and runtime state invariants to determine
 * whether a check can be safely eliminated during AST transformation.
 *
 * @internal
 */
final class EliminationSafetyPolicy
{
    /**
     * O(1) hash map of generic containers that carry no object state or WeakMap template bindings.
     *
     * @var array<string, true>
     */
    private const PERMISSIBLE_NON_OBJECT_GENERICS = [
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
        'class-string-map' => true,
    ];

    /**
     * O(1) hash map of permissible generator return type containers.
     *
     * @var array<string, true>
     */
    private const PERMISSIBLE_GENERATOR_GENERICS = [
        'generator' => true,
        'iterable' => true,
        'traversable' => true,
        'iterator' => true,
    ];

    /**
     * Determines whether a return check can be safely eliminated under LSP rules.
     *
     * Flow of logic:
     * 1. Returns false if no return type is declared.
     * 2. Rejects generic object classes (e.g. Collection<Dog>) to ensure runtime
     *    WeakMap template bindings are preserved. Permits array containers (list<T>, array<K, V>)
     *    and scalar generics (int<min, max>, int-mask) which carry no object state.
     * 3. Authorizes standalone functions, closures, and arrow functions (zero inheritance risk).
     * 4. For class methods:
     *    - Authorizes private methods.
     *    - Rejects trait methods (`isTrait === true`) since traits may be composed into inheriting classes.
     *    - Authorizes classes with no real inheritance (`hasRealInheritance === false`).
     * 5. Defers all other methods (including final methods/classes with inheritance) to runtime
     *    to prevent bypassing unanalyzed parent or interface contracts.
     *
     * @param array{name?: ?string, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool, isTrait?: bool}|null $classContext
     */
    public static function isReturnEliminationSafe(
        ClassMethod|Function_|Closure|ArrowFunction $functionNode,
        ?array $classContext,
        ?TypeNode $returnTypeNode
    ): bool {
        if ($returnTypeNode === null) {
            return false;
        }

        if (self::containsObjectGeneric($returnTypeNode)) {
            return false;
        }

        if ($classContext === null || $functionNode instanceof Function_ || $functionNode instanceof Closure || $functionNode instanceof ArrowFunction) {
            return true;
        }

        if ($functionNode->isPrivate()) {
            return true;
        }

        if ($classContext['isTrait'] ?? false) {
            return false;
        }

        $hasRealInheritance = $classContext['hasRealInheritance'] ?? true;
        if (! $hasRealInheritance) {
            return true;
        }

        return false;
    }

    /**
     * Determines whether generator yield, send, and return checks can be safely eliminated under LSP rules.
     *
     * @param array{name?: ?string, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool, isTrait?: bool}|null $classContext
     */
    public static function isGeneratorEliminationSafe(
        ClassMethod|Function_|Closure|ArrowFunction $functionNode,
        ?array $classContext,
        ?TypeNode $returnTypeNode
    ): bool {
        if ($returnTypeNode === null) {
            return false;
        }

        if ($returnTypeNode instanceof GenericTypeNode) {
            $baseName = strtolower(ltrim((string) $returnTypeNode->type, '\\'));
            if (! isset(self::PERMISSIBLE_GENERATOR_GENERICS[$baseName])) {
                return false;
            }
        } elseif ($returnTypeNode instanceof IdentifierTypeNode) {
            $baseName = strtolower(ltrim($returnTypeNode->name, '\\'));
            if (! isset(self::PERMISSIBLE_GENERATOR_GENERICS[$baseName])) {
                return false;
            }
        } elseif (! ($returnTypeNode instanceof ArrayTypeNode)) {
            return false;
        }

        if ($classContext === null || $functionNode instanceof Function_ || $functionNode instanceof Closure || $functionNode instanceof ArrowFunction) {
            return true;
        }

        if ($classContext['hasTemplates'] ?? false) {
            return false;
        }

        if ($functionNode->isPrivate()) {
            return true;
        }

        if ($classContext['isTrait'] ?? false) {
            return false;
        }

        $hasRealInheritance = $classContext['hasRealInheritance'] ?? true;
        if (! $hasRealInheritance) {
            return true;
        }

        return false;
    }

    /**
     * Recursively checks whether a TypeNode contains any object GenericTypeNode
     * (e.g. Collection<Dog>, ?Collection<Dog>, Collection<Dog>|null, list<Collection<Dog>>,
     * array{c: Collection<Dog>}) whose runtime WeakMap template bindings must be preserved.
     */
    public static function containsObjectGeneric(TypeNode $typeNode): bool
    {
        while ($typeNode instanceof NullableTypeNode || $typeNode instanceof ArrayTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof InvalidGenericAliasBoundTypeNode || $typeNode instanceof BoundedAliasTypeNode) {
            return true;
        }

        if ($typeNode instanceof TemplateDeclarationTypeNode) {
            return self::containsObjectGeneric($typeNode->bound);
        }

        if ($typeNode instanceof GenericTypeNode) {
            $baseName = strtolower((string) $typeNode->type);
            if (! isset(self::PERMISSIBLE_NON_OBJECT_GENERICS[$baseName])) {
                return true;
            }

            foreach ($typeNode->genericTypes as $genericArg) {
                if (self::containsObjectGeneric($genericArg)) {
                    return true;
                }
            }

            return false;
        }

        if ($typeNode instanceof UnionTypeNode || $typeNode instanceof IntersectionTypeNode) {
            foreach ($typeNode->types as $member) {
                if (self::containsObjectGeneric($member)) {
                    return true;
                }
            }

            return false;
        }

        if ($typeNode instanceof ArrayShapeNode) {
            foreach ($typeNode->items as $item) {
                if (self::containsObjectGeneric($item->valueType)) {
                    return true;
                }
            }

            if ($typeNode->unsealedType !== null) {
                if (self::containsObjectGeneric($typeNode->unsealedType->valueType)) {
                    return true;
                }

                if ($typeNode->unsealedType->keyType !== null && self::containsObjectGeneric($typeNode->unsealedType->keyType)) {
                    return true;
                }
            }

            return false;
        }

        if ($typeNode instanceof ObjectShapeNode) {
            foreach ($typeNode->items as $item) {
                if (self::containsObjectGeneric($item->valueType)) {
                    return true;
                }
            }

            return false;
        }

        if ($typeNode instanceof CallableTypeNode) {
            foreach ($typeNode->parameters as $param) {
                if (self::containsObjectGeneric($param->type)) {
                    return true;
                }
            }

            return self::containsObjectGeneric($typeNode->returnType);
        }

        if ($typeNode instanceof ConditionalTypeNode || $typeNode instanceof ConditionalTypeForParameterNode) {
            return self::containsObjectGeneric($typeNode->if)
                || self::containsObjectGeneric($typeNode->else);
        }

        if ($typeNode instanceof OffsetAccessTypeNode) {
            return self::containsObjectGeneric($typeNode->type)
                || self::containsObjectGeneric($typeNode->offset);
        }

        return false;
    }
}
