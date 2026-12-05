<?php

declare(strict_types=1);

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\Encapsed;
use PhpParser\Node\Scalar\EncapsedStringPart;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockNormalizer;

/**
 * @return array<string|int<-1, 1>, int>
 */
function testDynamicKeyNarrowIntRange(string $suffix): array
{
    return ['1' . $suffix => 42];
}

/**
 * @return array<string|-1|0|1, int>
 */
function testDynamicKeyLiteralIntUnion(string $suffix): array
{
    return ['1' . $suffix => 42];
}

/**
 * @return array<string|int<min, 10>, int>
 */
function testDynamicKeyUpperBoundedIntRange(string $suffix): array
{
    return ['1' . $suffix => 42];
}

/**
 * @return array<string|int<-10, max>, int>
 */
function testDynamicKeyLowerBoundedIntRange(string $suffix): array
{
    return ['-1' . $suffix => 42];
}

/**
 * @return array<string|int<-1, 1>, int>
 */
function testEncapsedDynamicKeyNarrowIntRange(string $suffix): array
{
    return ["1{$suffix}" => 42];
}

function parseDynamicKeyTestType(string $typeString): TypeNode
{
    [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
    $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($typeString)));

    return $typeParser->parse($tokens);
}

describe('Dynamic Numeric String Array Key Elimination Safety', function () {
    describe('StaticTypeEvaluator / ArrayLiteralEvaluator', function () {
        test('does not prove dynamic numeric string keys satisfy narrow int ranges or literal int unions', function () {
            $concatArray = new Array_([
                new ArrayItem(
                    new LNumber(42),
                    new Concat(new String_('1'), new Variable('suffix'))
                ),
            ]);

            $encapsedArray = new Array_([
                new ArrayItem(
                    new LNumber(42),
                    new Encapsed([new EncapsedStringPart('1'), new Variable('suffix')])
                ),
            ]);

            expect(StaticTypeEvaluator::satisfies($concatArray, parseDynamicKeyTestType('array<string|int<-1, 1>, int>')))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($concatArray, parseDynamicKeyTestType('array<string|-1|0|1, int>')))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($concatArray, parseDynamicKeyTestType('array<string|int<min, 10>, int>')))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($concatArray, parseDynamicKeyTestType('array<string|int<-10, max>, int>')))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($concatArray, parseDynamicKeyTestType('non-empty-array<string|int<-1, 1>, int>')))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($encapsedArray, parseDynamicKeyTestType('array<string|int<-1, 1>, int>')))->toBeFalse();
        });

        test('still proves dynamic keys when key type accepts all ints or string is guaranteed non-numeric', function () {
            $numericConcatArray = new Array_([
                new ArrayItem(
                    new LNumber(42),
                    new Concat(new String_('1'), new Variable('suffix'))
                ),
            ]);

            $nonNumericConcatArray = new Array_([
                new ArrayItem(
                    new LNumber(42),
                    new Concat(new String_('user_'), new Variable('suffix'))
                ),
            ]);

            expect(StaticTypeEvaluator::satisfies($numericConcatArray, parseDynamicKeyTestType('array<array-key, int>')))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($numericConcatArray, parseDynamicKeyTestType('array<int|string, int>')))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($numericConcatArray, parseDynamicKeyTestType('array<int<min, max>|string, int>')))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($nonNumericConcatArray, parseDynamicKeyTestType('array<string, int>')))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($nonNumericConcatArray, parseDynamicKeyTestType('array<string|int<-1, 1>, int>')))->toBeTrue();
        });
    });

    describe('End-to-End Runtime Enforcement', function () {
        test('rejects coerced out-of-range integer keys on array<string|int<-1, 1>, int>', function () {
            expect(testDynamicKeyNarrowIntRange('abc'))->toBe(['1abc' => 42]);
            expect(testDynamicKeyNarrowIntRange(''))->toBe([1 => 42]);

            expect(fn () => testDynamicKeyNarrowIntRange('00'))
                ->toThrow(TypeError::class, 'Return value key must be of type')
            ;

            expect(fn () => testEncapsedDynamicKeyNarrowIntRange('00'))
                ->toThrow(TypeError::class, 'Return value key must be of type')
            ;
        });

        test('rejects coerced integer keys outside literal union array<string|-1|0|1, int>', function () {
            expect(testDynamicKeyLiteralIntUnion('x'))->toBe(['1x' => 42]);
            expect(testDynamicKeyLiteralIntUnion(''))->toBe([1 => 42]);

            expect(fn () => testDynamicKeyLiteralIntUnion('00'))
                ->toThrow(TypeError::class, 'Return value key must be of type')
            ;
        });

        test('rejects coerced integer keys outside one-sided int ranges (int<min, 10> and int<-10, max>)', function () {
            expect(testDynamicKeyUpperBoundedIntRange(''))->toBe([1 => 42]);
            expect(testDynamicKeyLowerBoundedIntRange(''))->toBe([-1 => 42]);

            expect(fn () => testDynamicKeyUpperBoundedIntRange('00'))
                ->toThrow(TypeError::class, 'Return value key must be of type')
            ;

            expect(fn () => testDynamicKeyLowerBoundedIntRange('00'))
                ->toThrow(TypeError::class, 'Return value key must be of type')
            ;
        });
    });
});
