<?php

declare(strict_types=1);

namespace TypePHP\Internal\Docblock;

use PHPStan\PhpDocParser\Ast\NodeAttributes;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;

/**
 * Represents a statically or dynamically proven generic type alias upper-bound violation
 * (e.g. AnimalSlot<Car> when AnimalSlot<T of Animal>), evaluated lazily at validation time
 * so report/warn modes, @typephp-ignore, and vendor boundaries are honored uniformly.
 *
 * @internal
 */
final class InvalidGenericAliasBoundTypeNode implements TypeNode
{
    use NodeAttributes;

    public function __construct(
        public readonly string $aliasName,
        public readonly string $templateName,
        public readonly TypeNode $argumentType,
        public readonly TypeNode $boundType,
    ) {
    }

    public function createError(string $context = ''): ErrorMessage
    {
        $contextPrefix = $context !== ''
            ? (str_ends_with($context, ':') ? $context . ' ' : $context . ' ')
            : ' ';

        return ErrorFactory::createError(
            $contextPrefix . "Generic type argument {$this->argumentType} does not satisfy upper bound {$this->boundType} of template {$this->templateName} in {$this->aliasName}"
        );
    }

    public function __toString(): string
    {
        return "{$this->aliasName}<{$this->argumentType}>";
    }
}
