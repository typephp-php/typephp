<?php

declare(strict_types=1);

use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\Encapsed;
use PhpParser\Node\Scalar\EncapsedStringPart;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;

/**
 * @return array<string, string>
 */
function elimNumericStringKeyToStringMap(): array
{
    return ['123' => 'hello'];
}

/**
 * @return array<string, string>
 */
function elimZeroStringKeyToStringMap(): array
{
    return ['0' => 'zero'];
}

/**
 * @return array<string, string>
 */
function elimDynamicNumericConcatKey(string $suffix): array
{
    return ['1' . $suffix => 'val'];
}

/**
 * @return array<non-empty-string, string>
 */
function elimDynamicNumericInterpolatedKey(string $suffix): array
{
    return ["1{$suffix}" => 'val'];
}

/**
 * @return array<0|5, string>
 */
function elimStringIntKeyShiftsAutoKey(): array
{
    return ['5' => 'five', 'six'];
}

/**
 * @return array{'5': string, 0: int}
 */
function elimShapeStringKeyAutoIndexMismatch(): array
{
    return ['5' => 'five', 99];
}

/**
 * @return array{-5: string, 0: int}
 */
function elimShapeNegativeKeyAutoIndexMismatch(): array
{
    return [-5 => 'neg', 99];
}

/**
 * @return array<string, string>
 */
function elimValidNonCanonicalStringKeys(): array
{
    return [
        '01' => 'leading-zero',
        '-0' => 'neg-zero',
        '+1' => 'plus-one',
        '1.0' => 'dot-zero',
        ' 1' => 'leading-space',
        '9223372036854775808' => 'overflow',
    ];
}

/**
 * @return array<non-empty-string, string>
 */
function elimValidNonNumericInterpolatedKey(int $id): array
{
    return ["user_{$id}" => 'ok'];
}

describe('ArrayLiteralEvaluator Key Coercion & Auto-Index Soundness', function () {
    beforeEach(function () {
        Config::set(['eliminate_statically_proven_checks' => true]);
    });

    afterEach(function () {
        Config::reset();
    });

    describe('Numeric string key coercion in array<K, V>', function () {
        test('does not satisfy array<string, string> for canonical numeric string keys', function () {
            $stringMap = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new IdentifierTypeNode('string'),
                new IdentifierTypeNode('string'),
            ]);
            $nonEmptyStringMap = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new IdentifierTypeNode('non-empty-string'),
                new IdentifierTypeNode('string'),
            ]);

            foreach (['0', '1', '-1', '123', '-42', (string) PHP_INT_MAX, (string) PHP_INT_MIN] as $numStr) {
                $arr = new Array_([new ArrayItem(new String_('val'), new String_($numStr))]);

                expect(StaticTypeEvaluator::satisfies($arr, $stringMap))->toBeFalse();
                expect(StaticTypeEvaluator::satisfies($arr, $nonEmptyStringMap))->toBeFalse();
            }
        });

        test('throws TypeError at runtime instead of eliminating numeric string keys in array<string, string>', function () {
            expect(fn () => elimNumericStringKeyToStringMap())
                ->toThrow(TypeError::class, 'key must be of type string')
            ;

            expect(fn () => elimZeroStringKeyToStringMap())
                ->toThrow(TypeError::class, 'key must be of type string')
            ;
        });

        test('evaluates canonical numeric string keys as int against constrained int key types', function () {
            $posIntMap = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new IdentifierTypeNode('positive-int'),
                new IdentifierTypeNode('string'),
            ]);
            $intMap = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new IdentifierTypeNode('int'),
                new IdentifierTypeNode('string'),
            ]);

            $negArr = new Array_([new ArrayItem(new String_('val'), new String_('-5'))]);
            $posArr = new Array_([new ArrayItem(new String_('val'), new String_('5'))]);

            expect(StaticTypeEvaluator::satisfies($negArr, $posIntMap))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($negArr, $intMap))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($posArr, $posIntMap))->toBeTrue();
        });

        test('still eliminates non-canonical numeric strings for array<string, string>', function () {
            expect(elimValidNonCanonicalStringKeys())->toBe([
                '01' => 'leading-zero',
                '-0' => 'neg-zero',
                '+1' => 'plus-one',
                '1.0' => 'dot-zero',
                ' 1' => 'leading-space',
                '9223372036854775808' => 'overflow',
            ]);

            $transformed = StreamWrapper::transformSource((string) file_get_contents(__FILE__), __FILE__);
            preg_match('/function elimValidNonCanonicalStringKeys\b.*?\{(.*?)\}/s', $transformed, $matches);
            expect($matches[1] ?? '')->not->toContain('checkReturn');
        });
    });

    describe('Dynamic Concat and Encapsed key coercion risk', function () {
        test('does not eliminate Concat or Encapsed keys that may coerce to integer keys against string/non-empty-string', function () {
            $stringMap = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new IdentifierTypeNode('string'),
                new IdentifierTypeNode('string'),
            ]);
            $nonEmptyStringMap = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new IdentifierTypeNode('non-empty-string'),
                new IdentifierTypeNode('string'),
            ]);
            $arrayKeyMap = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new IdentifierTypeNode('array-key'),
                new IdentifierTypeNode('string'),
            ]);

            $concatKey = new Concat(new String_('1'), new Variable('suffix'));
            $encapsedKey = new Encapsed([new EncapsedStringPart('1'), new Variable('suffix')]);

            $arrConcat = new Array_([new ArrayItem(new String_('val'), $concatKey)]);
            $arrEncapsed = new Array_([new ArrayItem(new String_('val'), $encapsedKey)]);

            expect(StaticTypeEvaluator::satisfies($arrConcat, $stringMap))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($arrConcat, $nonEmptyStringMap))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($arrEncapsed, $stringMap))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($arrEncapsed, $nonEmptyStringMap))->toBeFalse();

            expect(StaticTypeEvaluator::satisfies($arrConcat, $arrayKeyMap))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($arrEncapsed, $arrayKeyMap))->toBeTrue();
        });

        test('throws TypeError at runtime when dynamic Concat or Encapsed key coerces to int', function () {
            expect(fn () => elimDynamicNumericConcatKey('23'))
                ->toThrow(TypeError::class, 'key must be of type string')
            ;

            expect(fn () => elimDynamicNumericInterpolatedKey(''))
                ->toThrow(TypeError::class, 'key must be of type non-empty-string')
            ;
        });

        test('still eliminates Concat and Encapsed keys guaranteed non-numeric by static chunks', function () {
            expect(elimValidNonNumericInterpolatedKey(7))->toBe(['user_7' => 'ok']);

            $transformed = StreamWrapper::transformSource((string) file_get_contents(__FILE__), __FILE__);
            preg_match('/function elimValidNonNumericInterpolatedKey\b.*?\{(.*?)\}/s', $transformed, $matches);
            expect($matches[1] ?? '')->not->toContain('checkReturn');
        });
    });

    describe('Auto-increment index synchronization after numeric string and negative keys', function () {
        test('advances auto-key index after numeric string keys in array<K, V> and shapes', function () {
            $union0Or5Map = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new UnionTypeNode([
                    new ConstTypeNode(new ConstExprIntegerNode('0')),
                    new ConstTypeNode(new ConstExprIntegerNode('5')),
                ]),
                new IdentifierTypeNode('string'),
            ]);
            $union5Or6Map = new GenericTypeNode(new IdentifierTypeNode('array'), [
                new UnionTypeNode([
                    new ConstTypeNode(new ConstExprIntegerNode('5')),
                    new ConstTypeNode(new ConstExprIntegerNode('6')),
                ]),
                new IdentifierTypeNode('string'),
            ]);

            $arr = new Array_([
                new ArrayItem(new String_('five'), new String_('5')),
                new ArrayItem(new String_('six')),
            ]);

            expect(StaticTypeEvaluator::satisfies($arr, $union0Or5Map))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($arr, $union5Or6Map))->toBeTrue();

            expect(fn () => elimStringIntKeyShiftsAutoKey())
                ->toThrow(TypeError::class, 'key')
            ;
        });

        test('handles negative integer keys using PHP 8+ auto-index rules in shapes and maps', function () {
            $shapeMinus5AndMinus4 = ArrayShapeNode::createSealed([
                new ArrayShapeItemNode(new ConstExprIntegerNode('-5'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('-4'), false, new IdentifierTypeNode('int')),
            ]);
            $shapeMinus5And0 = ArrayShapeNode::createSealed([
                new ArrayShapeItemNode(new ConstExprIntegerNode('-5'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('0'), false, new IdentifierTypeNode('int')),
            ]);

            $negLitArr = new Array_([
                new ArrayItem(new String_('neg'), new UnaryMinus(new LNumber(5))),
                new ArrayItem(new LNumber(99)),
            ]);
            $negStrArr = new Array_([
                new ArrayItem(new String_('neg'), new String_('-5')),
                new ArrayItem(new LNumber(99)),
            ]);
            $strThenNegArr = new Array_([
                new ArrayItem(new String_('x'), new String_('foo')),
                new ArrayItem(new String_('neg'), new UnaryMinus(new LNumber(5))),
                new ArrayItem(new LNumber(99)),
            ]);

            $shapeFooMinus5Minus4 = ArrayShapeNode::createSealed([
                new ArrayShapeItemNode(new ConstExprStringNode('foo', ConstExprStringNode::SINGLE_QUOTED), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('-5'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('-4'), false, new IdentifierTypeNode('int')),
            ]);
            $shapeFooMinus5And0 = ArrayShapeNode::createSealed([
                new ArrayShapeItemNode(new ConstExprStringNode('foo', ConstExprStringNode::SINGLE_QUOTED), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('-5'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('0'), false, new IdentifierTypeNode('int')),
            ]);

            expect(StaticTypeEvaluator::satisfies($negLitArr, $shapeMinus5AndMinus4))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($negStrArr, $shapeMinus5AndMinus4))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($negLitArr, $shapeMinus5And0))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($negStrArr, $shapeMinus5And0))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($strThenNegArr, $shapeFooMinus5Minus4))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($strThenNegArr, $shapeFooMinus5And0))->toBeFalse();

            expect(fn () => elimShapeStringKeyAutoIndexMismatch())
                ->toThrow(TypeError::class)
            ;

            expect(fn () => elimShapeNegativeKeyAutoIndexMismatch())
                ->toThrow(TypeError::class)
            ;
        });

        test('matches PHP auto-key after explicit positive then negative keys ([2 => a, -5 => b, c] => key 3)', function () {
            $shapeValid = ArrayShapeNode::createSealed([
                new ArrayShapeItemNode(new ConstExprIntegerNode('2'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('-5'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('3'), false, new IdentifierTypeNode('string')),
            ]);
            $shapeWrong = ArrayShapeNode::createSealed([
                new ArrayShapeItemNode(new ConstExprIntegerNode('2'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('-5'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('-4'), false, new IdentifierTypeNode('string')),
            ]);

            $arr = new Array_([
                new ArrayItem(new String_('a'), new LNumber(2)),
                new ArrayItem(new String_('b'), new UnaryMinus(new LNumber(5))),
                new ArrayItem(new String_('c')),
            ]);

            expect(StaticTypeEvaluator::satisfies($arr, $shapeValid))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($arr, $shapeWrong))->toBeFalse();

            $shape5And6 = ArrayShapeNode::createSealed([
                new ArrayShapeItemNode(new ConstExprIntegerNode('5'), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('6'), false, new IdentifierTypeNode('int')),
            ]);
            $shape5And0 = ArrayShapeNode::createSealed([
                new ArrayShapeItemNode(new ConstExprStringNode('5', ConstExprStringNode::SINGLE_QUOTED), false, new IdentifierTypeNode('string')),
                new ArrayShapeItemNode(new ConstExprIntegerNode('0'), false, new IdentifierTypeNode('int')),
            ]);

            $str5Arr = new Array_([
                new ArrayItem(new String_('five'), new String_('5')),
                new ArrayItem(new LNumber(99)),
            ]);

            expect(StaticTypeEvaluator::satisfies($str5Arr, $shape5And0))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($str5Arr, $shape5And6))->toBeTrue();
        });
    });
});
