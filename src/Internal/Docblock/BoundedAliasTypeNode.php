<?php

declare(strict_types=1);

namespace TypePHP\Internal\Docblock;

use PHPStan\PhpDocParser\Ast\NodeAttributes;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use TypePHP\Internal\Generics\TemplateManager;

/**
 * Wraps an expanded generic type alias body alongside deferred `of` upper-bound constraints
 * (e.g. outer @template parameters or AST-time unloaded classes) until types become concrete.
 *
 * @internal
 */
final class BoundedAliasTypeNode implements TypeNode
{
    use NodeAttributes;

    /**
     * @param non-empty-list<array{alias: string, template: string, arg: TypeNode, bound: TypeNode}> $constraints
     */
    public function __construct(
        public readonly TypeNode $inner,
        public readonly array $constraints,
    ) {
    }

    /**
     * Evaluates any constraints whose argument and bound are now concrete.
     * - Returns InvalidGenericAliasBoundTypeNode immediately if any concrete bound fails.
     * - Unwraps to $this->inner if all constraints are satisfied.
     * - Returns a narrowed BoundedAliasTypeNode if unresolved constraints remain.
     */
    public function evaluateConstraints(): TypeNode
    {
        /** @var list<array{alias: string, template: string, arg: TypeNode, bound: TypeNode}> $remaining */
        $remaining = [];

        foreach ($this->constraints as $constraint) {
            $arg = $constraint['arg'];
            $bound = $constraint['bound'];

            if ($bound instanceof IdentifierTypeNode && strtolower($bound->name) === 'mixed') {
                continue;
            }

            if (DocblockParser::isConcreteTypeForBoundCheck($arg) && DocblockParser::isConcreteTypeForBoundCheck($bound)) {
                if (! TemplateManager::checkVariance($arg, $bound, GenericTypeNode::VARIANCE_COVARIANT)) {
                    return new InvalidGenericAliasBoundTypeNode(
                        $constraint['alias'],
                        $constraint['template'],
                        $arg,
                        $bound
                    );
                }

                continue;
            }

            $remaining[] = $constraint;
        }

        if ($remaining === []) {
            return $this->inner;
        }

        return new self($this->inner, $remaining);
    }

    public function hasDynamicConstraint(): bool
    {
        foreach ($this->constraints as $constraint) {
            $argStr = (string) $constraint['arg'];
            $boundStr = (string) $constraint['bound'];
            if (
                str_contains($argStr, 'static') || str_contains($argStr, '$this')
                || str_contains($boundStr, 'static') || str_contains($boundStr, '$this')
            ) {
                return true;
            }
        }

        return false;
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }
}
