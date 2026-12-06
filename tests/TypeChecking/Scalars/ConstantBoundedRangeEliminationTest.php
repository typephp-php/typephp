<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Scalars;

use PhpParser\Node\Scalar\DNumber;
use PhpParser\Node\Scalar\LNumber;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Ast\Elimination\Evaluator\ScalarEvaluator;
use TypePHP\Internal\Io\StreamWrapper;

if (! \defined('TYPEPHP_TEST_RANGE_MIN')) {
    \define('TYPEPHP_TEST_RANGE_MIN', 10);
}

if (! \defined('TYPEPHP_TEST_RANGE_MAX')) {
    \define('TYPEPHP_TEST_RANGE_MAX', 50);
}

if (! \defined('TYPEPHP_TEST_FLOAT_MIN')) {
    \define('TYPEPHP_TEST_FLOAT_MIN', 0.5);
}

final class ConstantRangeFixture
{
    public const MIN = 10;

    public const MAX = 50;

    public const FLOAT_MIN = 0.5;

    public const FLOAT_MAX = 1.5;

    /**
     * @return int<self::MIN, 100>
     */
    public function returnBelowSelfMin(): int
    {
        return 0;
    }

    /**
     * @return int<0, self::MAX>
     */
    public function returnAboveSelfMax(): int
    {
        return 100;
    }

    /**
     * @return int<self::MIN, self::MAX>
     */
    public function returnWithinSelfBounds(): int
    {
        return 25;
    }

    /**
     * @return float<self::FLOAT_MIN, 2.0>
     */
    public function returnFloatBelowSelfMin(): float
    {
        return 0.1;
    }

    /**
     * @return float<0.0, self::FLOAT_MAX>
     */
    public function returnIntAboveSelfFloatMax(): float
    {
        return 2;
    }

    /**
     * @return float<self::FLOAT_MIN, self::FLOAT_MAX>
     */
    public function returnFloatWithinSelfBounds(): float
    {
        return 1.0;
    }
}

/**
 * @return int<TYPEPHP_TEST_RANGE_MIN, TYPEPHP_TEST_RANGE_MAX>
 */
function returnBelowGlobalConstRangeMin(): int
{
    return 5;
}

/**
 * @return float<TYPEPHP_TEST_FLOAT_MIN, 2.0>
 */
function returnBelowGlobalConstFloatMin(): float
{
    return 0.2;
}

describe('Constant & Template Bounded Ranges in Static Elimination (ScalarEvaluator)', function () {
    describe('1. End-to-End Runtime Enforcement (Must Not Eliminate Violating Literals)', function () {
        test('rejects literal int returns violating class-constant int<self::MIN, ...> and int<..., self::MAX> bounds', function () {
            $fixture = new ConstantRangeFixture();

            expect($fixture->returnWithinSelfBounds())->toBe(25);
            expect(fn () => $fixture->returnBelowSelfMin())->toThrow(TypeError::class);
            expect(fn () => $fixture->returnAboveSelfMax())->toThrow(TypeError::class);
        });

        test('rejects literal float and int returns violating class-constant float<self::FLOAT_MIN, ...> bounds', function () {
            $fixture = new ConstantRangeFixture();

            expect($fixture->returnFloatWithinSelfBounds())->toBe(1.0);
            expect(fn () => $fixture->returnFloatBelowSelfMin())->toThrow(TypeError::class);
            expect(fn () => $fixture->returnIntAboveSelfFloatMax())->toThrow(TypeError::class);
        });

        test('rejects literal returns violating global-constant range bounds', function () {
            expect(fn () => returnBelowGlobalConstRangeMin())->toThrow(TypeError::class);
            expect(fn () => returnBelowGlobalConstFloatMin())->toThrow(TypeError::class);
        });

        test('rejects inline @var literal assignment violating constant-bounded range', function () {
            expect(function (): void {
                /** @var int<ConstantRangeFixture::MIN, 100> $val */
                $val = 5;
            })->toThrow(TypeError::class);

            expect(function (): void {
                /** @var float<ConstantRangeFixture::FLOAT_MIN, 2.0> $f */
                $f = 0.1;
            })->toThrow(TypeError::class);
        });

        test('does not eliminate return checks on constant-bounded ranges during AST transformation', function () {
            $source = <<<'PHP'
<?php
final class RangeAstCheck
{
    public const MIN = 10;

    /** @return int<self::MIN, 100> */
    public function boundedByConst(): int
    {
        return 0;
    }

    /** @return int<10, 100> */
    public function boundedByLiterals(): int
    {
        return 50;
    }
}
PHP;

            $transformed = StreamWrapper::transformSource($source, 'test_const_range_elim.php');

            expect($transformed)->toContain('return ($__typephpRet = 0)')
                ->and($transformed)->toContain('return 50;')
            ;
        });
    });

    describe('2. ScalarEvaluator Unit Assertions (Unresolvable vs Explicit Unbounded)', function () {
        test('returns false for constant, template, and non-literal int<...> bounds', function () {
            $constMin = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new ConstTypeNode(new ConstFetchNode('self', 'MIN')),
                    new ConstTypeNode(new ConstExprIntegerNode('100')),
                ]
            );

            $constMax = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new ConstTypeNode(new ConstExprIntegerNode('0')),
                    new ConstTypeNode(new ConstFetchNode('self', 'MAX')),
                ]
            );

            $globalConst = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new IdentifierTypeNode('MY_MIN'),
                    new ConstTypeNode(new ConstExprIntegerNode('100')),
                ]
            );

            $templateBound = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new IdentifierTypeNode('TMin'),
                    new IdentifierTypeNode('max'),
                ]
            );

            $floatBoundInIntRange = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new ConstTypeNode(new ConstExprFloatNode('1.5')),
                    new ConstTypeNode(new ConstExprIntegerNode('10')),
                ]
            );

            $swappedKeywords = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new IdentifierTypeNode('max'),
                    new IdentifierTypeNode('min'),
                ]
            );

            expect(ScalarEvaluator::satisfies(new LNumber(50), $constMin))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new LNumber(50), $constMax))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new LNumber(50), $globalConst))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new LNumber(50), $templateBound))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new LNumber(5), $floatBoundInIntRange))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new LNumber(5), $swappedKeywords))->toBeFalse()
            ;
        });

        test('returns false for constant and template float<...> bounds', function () {
            $constFloatMin = new GenericTypeNode(
                new IdentifierTypeNode('float'),
                [
                    new ConstTypeNode(new ConstFetchNode('self', 'FLOAT_MIN')),
                    new ConstTypeNode(new ConstExprFloatNode('2.0')),
                ]
            );

            $globalFloatMax = new GenericTypeNode(
                new IdentifierTypeNode('float'),
                [
                    new IdentifierTypeNode('min'),
                    new IdentifierTypeNode('GLOBAL_MAX_FLOAT'),
                ]
            );

            expect(ScalarEvaluator::satisfies(new DNumber(1.0), $constFloatMin))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new LNumber(1), $constFloatMin))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new DNumber(1.0), $globalFloatMax))->toBeFalse()
            ;
        });

        test('still proves explicit literal and min/max/* unbounded int<...> and float<...> ranges', function () {
            $literalInt = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new ConstTypeNode(new ConstExprIntegerNode('10')),
                    new ConstTypeNode(new ConstExprIntegerNode('50')),
                ]
            );

            $unboundedInt = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new IdentifierTypeNode('min'),
                    new ConstTypeNode(new ConstExprIntegerNode('100')),
                ]
            );

            $wildcardInt = new GenericTypeNode(
                new IdentifierTypeNode('int'),
                [
                    new ConstTypeNode(new ConstExprIntegerNode('0')),
                    new IdentifierTypeNode('*'),
                ]
            );

            $literalFloat = new GenericTypeNode(
                new IdentifierTypeNode('float'),
                [
                    new ConstTypeNode(new ConstExprFloatNode('0.5')),
                    new IdentifierTypeNode('max'),
                ]
            );

            expect(ScalarEvaluator::satisfies(new LNumber(25), $literalInt))->toBeTrue()
                ->and(ScalarEvaluator::satisfies(new LNumber(5), $literalInt))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new LNumber(-999), $unboundedInt))->toBeTrue()
                ->and(ScalarEvaluator::satisfies(new LNumber(101), $unboundedInt))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new LNumber(42), $wildcardInt))->toBeTrue()
                ->and(ScalarEvaluator::satisfies(new LNumber(-1), $wildcardInt))->toBeFalse()
                ->and(ScalarEvaluator::satisfies(new DNumber(1.5), $literalFloat))->toBeTrue()
                ->and(ScalarEvaluator::satisfies(new DNumber(0.2), $literalFloat))->toBeFalse()
            ;
        });
    });
});
