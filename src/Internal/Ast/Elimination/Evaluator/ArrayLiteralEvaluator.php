<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast\Elimination\Evaluator;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Scalar\Encapsed;
use PhpParser\Node\Scalar\EncapsedStringPart;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;

/**
 * Statically evaluates whether an AST array expression (literal array, list, or shape)
 * deterministically satisfies an expected array, list, or shape TypeNode contract.
 *
 * @internal
 */
final class ArrayLiteralEvaluator
{
    /**
     * O(1) hash map of identifier types satisfied by an empty array ([]).
     *
     * @var array<string, true>
     */
    private const EMPTY_ARRAY_ALLOWED_IDENTIFIERS = [
        'array' => true,
        'list' => true,
        'iterable' => true,
        'mixed' => true,
    ];

    /**
     * O(1) hash map of generic container base names satisfied by an empty array ([]).
     *
     * @var array<string, true>
     */
    private const EMPTY_ARRAY_ALLOWED_GENERICS = [
        'array' => true,
        'list' => true,
        'iterable' => true,
    ];

    /**
     * O(1) hash map of identifier types satisfied by every possible PHP integer.
     *
     * @var array<string, true>
     */
    private const ANY_INT_ALLOWED_IDENTIFIERS = [
        'int' => true,
        'integer' => true,
        'array-key' => true,
        'scalar' => true,
        'numeric' => true,
        'number' => true,
        'float' => true,
        'double' => true,
        'mixed' => true,
    ];

    /**
     * Determines whether an AST array expression satisfies a target type contract.
     *
     * @param array<string, TypeNode> $trustedVariableTypes
     */
    public static function satisfies(
        Array_ $arrayExpr,
        TypeNode $typeNode,
        string $currentFile = '',
        array $trustedVariableTypes = [],
        ?string $currentNamespace = null
    ): bool {
        $count = \count($arrayExpr->items);

        if ($count === 0) {
            return self::satisfiesEmptyArray($typeNode);
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            return self::satisfiesIdentifierArray($arrayExpr, $typeNode);
        }

        if ($typeNode instanceof ArrayTypeNode) {
            return self::satisfiesList($arrayExpr, $typeNode->type, false, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if ($typeNode instanceof GenericTypeNode) {
            return self::satisfiesGenericArray($arrayExpr, $typeNode, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if ($typeNode instanceof ArrayShapeNode) {
            return self::satisfiesArrayShape($arrayExpr, $typeNode, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        return false;
    }

    /**
     * Checks if a type contract permits an empty array ([]).
     */
    public static function satisfiesEmptyArray(TypeNode $typeNode): bool
    {
        if ($typeNode instanceof IdentifierTypeNode) {
            return isset(self::EMPTY_ARRAY_ALLOWED_IDENTIFIERS[strtolower($typeNode->name)]);
        }

        if ($typeNode instanceof ArrayTypeNode) {
            return true;
        }

        if ($typeNode instanceof GenericTypeNode) {
            return isset(self::EMPTY_ARRAY_ALLOWED_GENERICS[strtolower((string) $typeNode->type)]);
        }

        if ($typeNode instanceof ArrayShapeNode) {
            foreach ($typeNode->items as $item) {
                if (! $item->optional) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Evaluates an array expression against bare identifier types (array, list, non-empty-list).
     */
    private static function satisfiesIdentifierArray(Array_ $arrayExpr, IdentifierTypeNode $node): bool
    {
        $name = strtolower($node->name);

        return match ($name) {
            'array', 'iterable', 'mixed' => true,
            'list' => self::isSequentialList($arrayExpr),
            'non-empty-array' => self::hasConcreteItem($arrayExpr),
            'non-empty-list' => self::hasConcreteItem($arrayExpr) && self::isSequentialList($arrayExpr),
            default => false,
        };
    }

    /**
     * @param array<string, TypeNode> $trustedVariableTypes
     */
    private static function satisfiesGenericArray(
        Array_ $arrayExpr,
        GenericTypeNode $node,
        string $currentFile,
        array $trustedVariableTypes = [],
        ?string $currentNamespace = null
    ): bool {
        $base = strtolower((string) $node->type);
        $genericCount = \count($node->genericTypes);

        if ($base === 'list' && $genericCount >= 1) {
            return self::satisfiesList($arrayExpr, $node->genericTypes[0], false, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if ($base === 'non-empty-list' && $genericCount >= 1) {
            return self::satisfiesList($arrayExpr, $node->genericTypes[0], true, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if (($base === 'array' || $base === 'iterable') && $genericCount === 1) {
            return self::satisfiesList($arrayExpr, $node->genericTypes[0], false, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if (($base === 'array' || $base === 'iterable') && $genericCount >= 2) {
            return self::satisfiesKeyValueArray($arrayExpr, $node->genericTypes[0], $node->genericTypes[1], false, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if ($base === 'non-empty-array' && $genericCount === 1) {
            return self::satisfiesList($arrayExpr, $node->genericTypes[0], true, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        if ($base === 'non-empty-array' && $genericCount >= 2) {
            return self::satisfiesKeyValueArray($arrayExpr, $node->genericTypes[0], $node->genericTypes[1], true, $currentFile, $trustedVariableTypes, $currentNamespace);
        }

        return false;
    }

    /**
     * @param array<string, TypeNode> $trustedVariableTypes
     */
    private static function satisfiesList(
        Array_ $arrayExpr,
        TypeNode $itemType,
        bool $requireNonEmpty,
        string $currentFile,
        array $trustedVariableTypes = [],
        ?string $currentNamespace = null
    ): bool {
        $count = \count($arrayExpr->items);
        if ($requireNonEmpty && $count === 0) {
            return false;
        }

        $expectedIdx = 0;
        foreach ($arrayExpr->items as $item) {
            if ($item === null || $item->unpack) {
                return false;
            }

            if ($item->key !== null) {
                if (! ($item->key instanceof LNumber) || $item->key->value !== $expectedIdx) {
                    return false;
                }
            }
            $expectedIdx++;

            if (! StaticTypeEvaluator::satisfies($item->value, $itemType, $currentFile, $trustedVariableTypes, $currentNamespace)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, TypeNode> $trustedVariableTypes
     */
    private static function satisfiesKeyValueArray(
        Array_ $arrayExpr,
        TypeNode $keyType,
        TypeNode $valueType,
        bool $requireNonEmpty,
        string $currentFile,
        array $trustedVariableTypes = [],
        ?string $currentNamespace = null
    ): bool {
        $count = \count($arrayExpr->items);
        if ($requireNonEmpty && $count === 0) {
            return false;
        }

        /** @var int|null $currentIdx */
        $currentIdx = null;
        $nextIdxOverflowed = false;
        foreach ($arrayExpr->items as $item) {
            if ($item === null || $item->unpack) {
                return false;
            }

            $mayCoerceToInt = false;

            if ($item->key === null) {
                if ($nextIdxOverflowed) {
                    return false;
                }
                $assignedIdx = $currentIdx ?? 0;
                $keyExpr = new LNumber($assignedIdx);
                if ($assignedIdx === PHP_INT_MAX) {
                    $nextIdxOverflowed = true;
                } else {
                    $currentIdx = $assignedIdx + 1;
                }
            } elseif (($intKey = self::extractStaticIntKey($item->key)) !== null) {
                $keyExpr = $item->key;
                if ($currentIdx === null || $intKey >= $currentIdx) {
                    if ($intKey === PHP_INT_MAX) {
                        $nextIdxOverflowed = true;
                    } else {
                        $currentIdx = $intKey + 1;
                    }
                }
            } elseif ($item->key instanceof String_) {
                $rawKey = $item->key->value;
                if ($rawKey !== '' && (string) (int) $rawKey === $rawKey) {
                    $coercedInt = (int) $rawKey;
                    $keyExpr = new LNumber($coercedInt);
                    if ($currentIdx === null || $coercedInt >= $currentIdx) {
                        if ($coercedInt === PHP_INT_MAX) {
                            $nextIdxOverflowed = true;
                        } else {
                            $currentIdx = $coercedInt + 1;
                        }
                    }
                } else {
                    $keyExpr = $item->key;
                }
            } elseif ($item->key instanceof Concat || $item->key instanceof Encapsed) {
                $keyExpr = $item->key;
                $mayCoerceToInt = ! self::isGuaranteedNonNumericStringExpr($item->key);
            } else {
                return false;
            }

            if (! StaticTypeEvaluator::satisfies($keyExpr, $keyType, $currentFile, $trustedVariableTypes, $currentNamespace)) {
                return false;
            }

            if ($mayCoerceToInt && ! self::acceptsAnyInt($keyType)) {
                return false;
            }

            if (! StaticTypeEvaluator::satisfies($item->value, $valueType, $currentFile, $trustedVariableTypes, $currentNamespace)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, TypeNode> $trustedVariableTypes
     */
    private static function satisfiesArrayShape(
        Array_ $arrayExpr,
        ArrayShapeNode $shapeNode,
        string $currentFile,
        array $trustedVariableTypes = [],
        ?string $currentNamespace = null
    ): bool {
        if ($shapeNode->kind === ArrayShapeNode::KIND_LIST && ! self::isSequentialList($arrayExpr)) {
            return false;
        }

        $shapeMap = [];
        $autoIdx = 0;
        foreach ($shapeNode->items as $shapeItem) {
            $key = match (true) {
                $shapeItem->keyName instanceof ConstExprStringNode => $shapeItem->keyName->value,
                $shapeItem->keyName instanceof ConstExprIntegerNode => (int) $shapeItem->keyName->value,
                $shapeItem->keyName instanceof IdentifierTypeNode => $shapeItem->keyName->name,
                $shapeItem->keyName !== null => (string) $shapeItem->keyName,
                default => $autoIdx,
            };

            if (\is_int($key)) {
                $autoIdx = max($autoIdx, $key + 1);
            }

            $shapeMap[$key] = $shapeItem;
        }

        $actualItems = [];
        /** @var int|null $currentIdx */
        $currentIdx = null;
        $nextIdxOverflowed = false;
        foreach ($arrayExpr->items as $item) {
            if ($item === null || $item->unpack) {
                return false;
            }

            if ($item->key === null) {
                if ($nextIdxOverflowed) {
                    return false;
                }
                $key = $currentIdx ?? 0;
                if ($key === PHP_INT_MAX) {
                    $nextIdxOverflowed = true;
                } else {
                    $currentIdx = $key + 1;
                }
            } elseif (($intKey = self::extractStaticIntKey($item->key)) !== null) {
                $key = $intKey;
                if ($currentIdx === null || $key >= $currentIdx) {
                    if ($key === PHP_INT_MAX) {
                        $nextIdxOverflowed = true;
                    } else {
                        $currentIdx = $key + 1;
                    }
                }
            } elseif ($item->key instanceof String_) {
                $rawKey = $item->key->value;
                if ($rawKey !== '' && (string) (int) $rawKey === $rawKey) {
                    $key = (int) $rawKey;
                    if ($currentIdx === null || $key >= $currentIdx) {
                        if ($key === PHP_INT_MAX) {
                            $nextIdxOverflowed = true;
                        } else {
                            $currentIdx = $key + 1;
                        }
                    }
                } else {
                    $key = $rawKey;
                }
            } else {
                return false;
            }

            $actualItems[$key] = $item->value;
        }

        foreach ($shapeMap as $expectedKey => $shapeItem) {
            if (! \array_key_exists($expectedKey, $actualItems)) {
                if (! $shapeItem->optional) {
                    return false;
                }

                continue;
            }

            if (! StaticTypeEvaluator::satisfies($actualItems[$expectedKey], $shapeItem->valueType, $currentFile, $trustedVariableTypes, $currentNamespace)) {
                return false;
            }
        }

        foreach ($actualItems as $actualKey => $actualValueExpr) {
            if (\array_key_exists($actualKey, $shapeMap)) {
                continue;
            }

            if ($shapeNode->sealed) {
                return false;
            }

            if ($shapeNode->unsealedType !== null) {
                if ($shapeNode->unsealedType->keyType !== null) {
                    $keyExpr = \is_int($actualKey) ? new LNumber($actualKey) : new String_($actualKey);
                    if (! StaticTypeEvaluator::satisfies($keyExpr, $shapeNode->unsealedType->keyType, $currentFile, $trustedVariableTypes, $currentNamespace)) {
                        return false;
                    }
                }

                if (! StaticTypeEvaluator::satisfies($actualValueExpr, $shapeNode->unsealedType->valueType, $currentFile, $trustedVariableTypes, $currentNamespace)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Evaluates a static integer array key expression (e.g. 5, -5, 1 + 2), returning null for floats or dynamic expressions.
     */
    private static function extractStaticIntKey(Expr $expr): ?int
    {
        if ($expr instanceof LNumber) {
            return $expr->value;
        }

        $folded = ArithmeticEvaluator::evaluate($expr);

        return \is_int($folded) ? $folded : null;
    }

    /**
     * Checks whether a string concatenation or interpolation contains a static fragment that
     * guarantees the resulting key can never coerce into a PHP canonical integer key.
     */
    private static function isGuaranteedNonNumericStringExpr(Expr $expr): bool
    {
        if ($expr instanceof String_) {
            return preg_match('/[^0-9\-]|[\s\S]-/', $expr->value) === 1;
        }

        if ($expr instanceof Concat) {
            return self::isGuaranteedNonNumericStringExpr($expr->left)
                || self::isGuaranteedNonNumericStringExpr($expr->right);
        }

        if ($expr instanceof Encapsed) {
            foreach ($expr->parts as $part) {
                if ($part instanceof EncapsedStringPart && preg_match('/[^0-9\-]|[\s\S]-/', $part->value) === 1) {
                    return true;
                }
                if ($part instanceof String_ && preg_match('/[^0-9\-]|[\s\S]-/', $part->value) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checks whether an array expression has sequential 0..n-1 integer keys.
     */
    private static function isSequentialList(Array_ $arrayExpr): bool
    {
        $expectedIdx = 0;
        foreach ($arrayExpr->items as $item) {
            if ($item === null || $item->unpack) {
                return false;
            }

            if ($item->key !== null) {
                if (! ($item->key instanceof LNumber) || $item->key->value !== $expectedIdx) {
                    return false;
                }
            }
            $expectedIdx++;
        }

        return true;
    }

    /**
     * Checks whether an array expression contains at least one non-unpacked concrete item.
     */
    private static function hasConcreteItem(Array_ $arrayExpr): bool
    {
        foreach ($arrayExpr->items as $item) {
            if ($item !== null && ! $item->unpack) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determines whether a key TypeNode deterministically accepts every possible PHP integer
     * (PHP_INT_MIN .. PHP_INT_MAX), preventing false static proofs for narrow ranges or literal unions.
     */
    private static function acceptsAnyInt(TypeNode $typeNode): bool
    {
        while ($typeNode instanceof NullableTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof UnionTypeNode) {
            foreach ($typeNode->types as $member) {
                if (self::acceptsAnyInt($member)) {
                    return true;
                }
            }

            return false;
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            return isset(self::ANY_INT_ALLOWED_IDENTIFIERS[strtolower($typeNode->name)]);
        }

        if ($typeNode instanceof GenericTypeNode) {
            $base = strtolower((string) $typeNode->type);
            if ($base !== 'int' && $base !== 'integer') {
                return false;
            }

            return self::isUnboundedRangeBound($typeNode->genericTypes[0] ?? null, 'min')
                && self::isUnboundedRangeBound($typeNode->genericTypes[1] ?? null, 'max');
        }

        return false;
    }

    /**
     * Checks whether a range bound node is omitted or explicitly unbounded ('min'/'max'/'*').
     */
    private static function isUnboundedRangeBound(?TypeNode $boundNode, string $unboundedKeyword): bool
    {
        if ($boundNode === null) {
            return true;
        }

        if ($boundNode instanceof IdentifierTypeNode) {
            $lower = strtolower($boundNode->name);

            return $lower === $unboundedKeyword || $lower === '*';
        }

        return false;
    }
}
