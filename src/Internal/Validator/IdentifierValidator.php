<?php

declare(strict_types=1);

namespace TypePHP\Internal\Validator;

use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Diagnostic\TypeFormatter;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Wrapper\CallableWrapper;

/**
 * @internal Class for validating basic scalar identifier types like int, string, bool, array, list, object, callable, resource, null, true, false, mixed, scalar, void.
 */
final class IdentifierValidator implements TypeValidatorInterface
{
    public function validate(mixed $value, TypeNode $node, string $context, TypeValidatorRegistry $registry, bool $isSensitive = false): ?ErrorMessage
    {
        /** @var IdentifierTypeNode $identifierNode */
        $identifierNode = $node;
        $name = $identifierNode->name;

        if ($name === 'int') {
            return \is_int($value) ? null : ErrorFactory::createError($context . ' must be of type int, ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }
        if ($name === 'string') {
            return \is_string($value) ? null : ErrorFactory::createError($context . ' must be of type string, ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }
        if ($name === 'positive-int') {
            return (\is_int($value) && $value > 0) ? null : ErrorFactory::createError($context . ' must be of type positive-int, ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }
        if ($name === 'non-empty-string') {
            return (\is_string($value) && $value !== '') ? null : ErrorFactory::createError($context . ' must be of type non-empty-string, ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }
        if ($name === 'array-key') {
            return (\is_int($value) || \is_string($value)) ? null : ErrorFactory::createError($context . ' must be of type array-key, ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }
        if ($name === 'bool') {
            return \is_bool($value) ? null : ErrorFactory::createError($context . ' must be of type bool, ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }
        if ($name === 'array') {
            return \is_array($value) ? null : ErrorFactory::createError($context . ' must be of type array, ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }
        if ($name === 'mixed') {
            return null;
        }
        if ($name === 'float') {
            return (\is_float($value) || \is_int($value)) ? null : ErrorFactory::createError($context . ' must be of type float, ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }

        $lower = strtolower($name);

        $ok = match ($lower) {
            'int' => \is_int($value),
            'integer' => \is_int($value) || (\is_object($value) && $name !== 'integer' && $this->validateClassOrIgnore($value, $name)),
            'string' => \is_string($value),
            'float' => \is_float($value) || \is_int($value),
            'double' => \is_float($value) || \is_int($value) || (\is_object($value) && $name !== 'double' && $this->validateClassOrIgnore($value, $name)),
            'bool' => \is_bool($value),
            'boolean' => \is_bool($value) || (\is_object($value) && $name !== 'boolean' && $this->validateClassOrIgnore($value, $name)),
            'array' => \is_array($value),
            'list' => \is_array($value) && (\count($value) === 0 || array_is_list($value)),
            'object', 'self', 'static', 'parent', '$this' => \is_object($value),
            'callable', 'pure-callable' => CallableWrapper::isCallable($value),
            'static-closure', 'static-pure-closure' => $value instanceof \Closure && (new \ReflectionFunction($value))->getClosureThis() === null,
            'iterable' => is_iterable($value),
            'resource' => \is_resource($value),
            'null' => $value === null,
            'true' => $value === true,
            'false' => $value === false,
            'mixed' => true,
            'scalar' => \is_scalar($value),
            'void' => $value === null,
            'never', 'never-return', 'never-returns', 'no-return' => false,
            'positive-int' => \is_int($value) && $value > 0,
            'negative-int' => \is_int($value) && $value < 0,
            'non-positive-int' => \is_int($value) && $value <= 0,
            'non-negative-int' => \is_int($value) && $value >= 0,
            'non-zero-int' => \is_int($value) && $value !== 0,
            'unsigned-int' => \is_int($value) && $value >= 0,
            'positive-float' => (\is_float($value) || \is_int($value)) && $value > 0,
            'negative-float' => (\is_float($value) || \is_int($value)) && $value < 0,
            'non-positive-float' => (\is_float($value) || \is_int($value)) && $value <= 0,
            'non-negative-float' => (\is_float($value) || \is_int($value)) && $value >= 0,
            'non-zero-float' => (\is_float($value) || \is_int($value)) && $value !== 0 && $value !== 0.0,
            'finite-float' => (\is_float($value) || \is_int($value)) && is_finite((float) $value),
            'class-string' => \is_string($value) && ClassNameValidator::isValidClassString($value),
            'interface-string' => \is_string($value) && interface_exists($value),
            'trait-string' => \is_string($value) && trait_exists($value),
            'enum-string' => \is_string($value) && enum_exists($value),
            'callable-string' => \is_string($value) && CallableWrapper::isCallable($value),
            'numeric-string' => \is_string($value) && is_numeric($value),
            'non-empty-string' => \is_string($value) && $value !== '',
            'lowercase-string' => \is_string($value) && strtolower($value) === $value,
            'non-empty-lowercase-string' => \is_string($value) && $value !== '' && strtolower($value) === $value,
            'uppercase-string' => \is_string($value) && strtoupper($value) === $value,
            'non-empty-uppercase-string' => \is_string($value) && $value !== '' && strtoupper($value) === $value,
            'array-key' => \is_int($value) || \is_string($value),
            'literal-string' => \is_string($value),
            'truthy-string', 'non-falsy-string' => \is_string($value) && (bool) $value === true,
            'non-empty-array' => \is_array($value) && \count($value) > 0,
            'non-empty-list' => \is_array($value) && \count($value) > 0 && array_is_list($value),
            'number', 'numeric' => \is_int($value) || \is_float($value) || (\is_string($value) && is_numeric($value)),
            'truthy' => (bool) $value === true,
            'falsy', 'falsey' => (bool) $value === false,
            'open-resource' => \is_resource($value),
            'closed-resource' => ! \is_resource($value) && get_debug_type($value) === 'resource (closed)',
            default => $this->validateClassOrIgnore($value, $name),
        };

        if (! $ok) {
            if (($lower === 'static-closure' || $lower === 'static-pure-closure') && $value instanceof \Closure && (new \ReflectionFunction($value))->getClosureThis() !== null) {
                return ErrorFactory::createError($context . ' must be a static Closure (not bound to $this)');
            }

            return ErrorFactory::createError($context . ' must be of type ' . $identifierNode->name . ', ' . TypeFormatter::formatGivenValue($value, $isSensitive) . ' given');
        }

        return null;
    }

    private function validateClassOrIgnore(mixed $value, string $name): bool
    {
        if (! ClassNameValidator::isValid($name)) {
            return true;
        }

        return \is_object($value) && is_a($value, $name);
    }
}
