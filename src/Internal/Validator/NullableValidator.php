<?php

declare(strict_types=1);

namespace TypePHP\Internal\Validator;

use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Docblock\BoundedAliasTypeNode;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\InvalidGenericAliasBoundTypeNode;

/**
 * @internal Class for validating nullable types like ?int.
 */
final class NullableValidator implements TypeValidatorInterface
{
    public function validate(mixed $value, TypeNode $node, string $context, TypeValidatorRegistry $registry, bool $isSensitive = false): ?ErrorMessage
    {
        $inner = $node;
        while ($inner instanceof NullableTypeNode) {
            $inner = $inner->type;
        }

        if ($inner instanceof InvalidGenericAliasBoundTypeNode) {
            return $inner->createError($context);
        }

        if ($inner instanceof BoundedAliasTypeNode) {
            $evaluated = $inner->evaluateConstraints();
            if ($evaluated instanceof InvalidGenericAliasBoundTypeNode) {
                return $evaluated->createError($context);
            }
            $inner = $evaluated instanceof BoundedAliasTypeNode ? $evaluated->inner : $evaluated;
        }

        if ($value === null) {
            $violation = DocblockParser::findBoundViolation($inner);
            if ($violation !== null) {
                return $violation->createError($context);
            }

            return null;
        }

        return $registry->validate($value, $inner, $context, $isSensitive);
    }
}
