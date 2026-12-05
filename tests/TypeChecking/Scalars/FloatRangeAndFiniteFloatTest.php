<?php

declare(strict_types=1);

use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\DNumber;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Stmt\Function_;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use TypePHP\Internal\Ast\Elimination\EliminationSafetyPolicy;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockNormalizer;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\TypePHP;

/**
 * @param finite-float $value
 *
 * @return finite-float
 */
function testFiniteFloatContract(mixed $value): float
{
    return $value;
}

/**
 * @param float<0, 1.5> $ratio
 *
 * @return float<0, 1.5>
 */
function testBoundedFloatRangeContract(mixed $ratio): float
{
    return $ratio;
}

/**
 * @param float<min, 10.5> $val
 */
function testMinToMaxFloatRangeParam(mixed $val): void
{
}

/**
 * @param float<0.5, max> $val
 */
function testPositiveBoundToMaxFloatRangeParam(mixed $val): void
{
}

/**
 * @param float<min, max> $val
 */
function testFullMinMaxFloatRangeParam(mixed $val): void
{
}

/**
 * @param float<-1.5, 1.5> $val
 */
function testNegativeFloatRangeParam(mixed $val): void
{
}

function testInlineVarFloatRange(mixed $val): mixed
{
    /** @var float<0, 1.5> $x */
    $x = $val;

    return $x;
}

function testInlineVarFiniteFloat(mixed $val): mixed
{
    /** @var finite-float $x */
    $x = $val;

    return $x;
}

/**
 * @template T
 */
final class FloatRefinementBox
{
    /**
     * @var T|null
     */
    public mixed $value = null;

    /**
     * @param T $value
     */
    public function set(mixed $value): void
    {
        $this->value = $value;
    }
}

/**
 * @template-covariant T
 */
final class FloatRefinementProducer
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }
}

final class FloatRefinementPromotedHolder
{
    /**
     * @param float<0, 1.5> $ratio
     * @param finite-float $finite
     */
    public function __construct(
        public float $ratio,
        public float $finite,
    ) {
    }
}

/**
 * @param FloatRefinementProducer<float> $producer
 */
function testAcceptFloatProducer(FloatRefinementProducer $producer): void
{
}

/**
 * @param FloatRefinementProducer<numeric> $producer
 */
function testAcceptNumericProducer(FloatRefinementProducer $producer): void
{
}

/**
 * @param FloatRefinementProducer<scalar> $producer
 */
function testAcceptScalarProducer(FloatRefinementProducer $producer): void
{
}

function parseFloatTestType(string $typeString): TypeNode
{
    [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
    $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($typeString)));

    return $typeParser->parse($tokens);
}

describe('PHPStan 2.3.6 Float Range & finite-float Refinements', function () {
    describe('finite-float validation', function () {
        test('accepts finite floats and integers while rejecting INF, -INF, NAN, and non-numeric values', function () {
            expect(testFiniteFloatContract(0.0))->toBe(0.0);
            expect(testFiniteFloatContract(0))->toBe(0.0);
            expect(testFiniteFloatContract(-42.5))->toBe(-42.5);
            expect(testFiniteFloatContract(1.5e10))->toBe(1.5e10);

            expect(fn () => testFiniteFloatContract(INF))
                ->toThrow(TypeError::class, 'Argument $value must be of type finite-float')
            ;
            expect(fn () => testFiniteFloatContract(-INF))
                ->toThrow(TypeError::class, 'Argument $value must be of type finite-float')
            ;
            expect(fn () => testFiniteFloatContract(NAN))
                ->toThrow(TypeError::class, 'Argument $value must be of type finite-float')
            ;
            expect(fn () => testFiniteFloatContract('1.5'))
                ->toThrow(TypeError::class, 'Argument $value must be of type finite-float')
            ;
        });
    });

    describe('float<min, max> validation', function () {
        test('enforces inclusive int and float bounds and rejects out-of-range, INF, -INF, and NAN', function () {
            expect(testBoundedFloatRangeContract(0))->toBe(0.0);
            expect(testBoundedFloatRangeContract(0.0))->toBe(0.0);
            expect(testBoundedFloatRangeContract(1))->toBe(1.0);
            expect(testBoundedFloatRangeContract(1.5))->toBe(1.5);

            expect(fn () => testBoundedFloatRangeContract(-0.01))
                ->toThrow(TypeError::class, 'Argument $ratio must be >= 0')
            ;
            expect(fn () => testBoundedFloatRangeContract(1.51))
                ->toThrow(TypeError::class, 'Argument $ratio must be <= 1.5')
            ;
            expect(fn () => testBoundedFloatRangeContract(INF))
                ->toThrow(TypeError::class, 'Argument $ratio must be <= 1.5')
            ;
            expect(fn () => testBoundedFloatRangeContract(-INF))
                ->toThrow(TypeError::class, 'Argument $ratio must be >= 0')
            ;
            expect(fn () => testBoundedFloatRangeContract(NAN))
                ->toThrow(TypeError::class, 'NAN')
            ;
        });

        test('handles one-sided min/max, negative bounds, and float<min, max> excluding only NAN', function () {
            testMinToMaxFloatRangeParam(-INF);
            testMinToMaxFloatRangeParam(-999.9);
            testMinToMaxFloatRangeParam(10.5);
            expect(fn () => testMinToMaxFloatRangeParam(10.6))->toThrow(TypeError::class, 'must be <= 10.5');
            expect(fn () => testMinToMaxFloatRangeParam(NAN))->toThrow(TypeError::class, 'NAN');

            testPositiveBoundToMaxFloatRangeParam(0.5);
            testPositiveBoundToMaxFloatRangeParam(INF);
            expect(fn () => testPositiveBoundToMaxFloatRangeParam(0.49))->toThrow(TypeError::class, 'must be >= 0.5');
            expect(fn () => testPositiveBoundToMaxFloatRangeParam(-INF))->toThrow(TypeError::class, 'must be >= 0.5');
            expect(fn () => testPositiveBoundToMaxFloatRangeParam(NAN))->toThrow(TypeError::class, 'NAN');

            testFullMinMaxFloatRangeParam(-INF);
            testFullMinMaxFloatRangeParam(INF);
            testFullMinMaxFloatRangeParam(0.0);
            expect(fn () => testFullMinMaxFloatRangeParam(NAN))->toThrow(TypeError::class, 'NAN');

            testNegativeFloatRangeParam(-1.5);
            testNegativeFloatRangeParam(0);
            testNegativeFloatRangeParam(1.5);
            expect(fn () => testNegativeFloatRangeParam(-1.51))->toThrow(TypeError::class, 'must be >= -1.5');
        });

        test('validates promoted constructor properties with float<0, 1.5> and finite-float', function () {
            $holder = new FloatRefinementPromotedHolder(1.5, 42.0);
            expect($holder->ratio)->toBe(1.5)
                ->and($holder->finite)->toBe(42.0)
            ;

            expect(fn () => new FloatRefinementPromotedHolder(2.0, 1.0))
                ->toThrow(TypeError::class, 'must be <= 1.5')
            ;
            expect(fn () => new FloatRefinementPromotedHolder(1.0, INF))
                ->toThrow(TypeError::class, 'finite-float')
            ;
        });
    });

    describe('Inline Config Routing & Built-in Keyword Recognition', function () {
        $originalInlineVars = null;

        beforeEach(function () use (&$originalInlineVars) {
            $originalInlineVars = TypePHP::getConfig()['inline_vars'];
        });

        afterEach(function () use (&$originalInlineVars) {
            TypePHP::setConfig(['inline_vars' => $originalInlineVars]);
        });

        test('recognizes finite-float as built-in keyword', function () {
            expect(SpecialTypeResolver::isBuiltInTypeKeyword('finite-float'))->toBeTrue();
        });

        test('routes @var float<0, 1.5> and @var finite-float exclusively through inline_vars.scalars', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'scalars' => true,
                    'objects' => false,
                    'generics' => false,
                    'arrays' => false,
                    'callables' => false,
                ],
            ]);

            expect(testInlineVarFloatRange(0.5))->toBe(0.5);
            expect(testInlineVarFiniteFloat(3.14))->toBe(3.14);

            expect(fn () => testInlineVarFloatRange(2.0))
                ->toThrow(TypeError::class, 'Variable $x must be <= 1.5')
            ;
            expect(fn () => testInlineVarFiniteFloat(INF))
                ->toThrow(TypeError::class, 'Variable $x must be of type finite-float')
            ;

            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'scalars' => false,
                    'objects' => true,
                    'generics' => true,
                    'arrays' => false,
                    'callables' => false,
                ],
            ]);

            expect(testInlineVarFloatRange(2.0))->toBe(2.0);
            expect(testInlineVarFiniteFloat(INF))->toBe(INF);
        });
    });

    describe('Compile-Time Elimination & Generic Variance', function () {
        test('EliminationSafetyPolicy and StaticTypeEvaluator handle finite-float and float<min, max> soundly', function () {
            $fn = new Function_('dummy');
            $finiteFloat = parseFloatTestType('finite-float');
            $boundedFloat = parseFloatTestType('float<0, 1.5>');
            $minMaxFloat = parseFloatTestType('float<min, max>');

            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, $finiteFloat))->toBeTrue();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, $boundedFloat))->toBeTrue();

            expect(StaticTypeEvaluator::satisfies(new DNumber(0.5), $boundedFloat))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies(new LNumber(1), $boundedFloat))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies(new Plus(new DNumber(0.1), new DNumber(0.2)), $boundedFloat))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies(new DNumber(2.0), $boundedFloat))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies(new ConstFetch(new Name('NAN')), $boundedFloat))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies(new ConstFetch(new Name('NAN')), $minMaxFloat))->toBeFalse();

            expect(StaticTypeEvaluator::satisfies(new DNumber(42.5), $finiteFloat))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies(new LNumber(10), $finiteFloat))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies(new ConstFetch(new Name('INF')), $finiteFloat))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies(new ConstFetch(new Name('NAN')), $finiteFloat))->toBeFalse();
        });

        test('supports generic boxes and covariant variance for finite-float and float<0, 1.5>', function () {
            /** @var FloatRefinementBox<finite-float> $finiteBox */
            $finiteBox = new FloatRefinementBox();
            $finiteBox->set(12.5);
            expect($finiteBox->value)->toBe(12.5);
            expect(fn () => $finiteBox->set(INF))->toThrow(TypeError::class, 'finite-float');

            /** @var FloatRefinementBox<float<0, 1.5>> $rangeBox */
            $rangeBox = new FloatRefinementBox();
            $rangeBox->set(1.5);
            expect($rangeBox->value)->toBe(1.5);
            expect(fn () => $rangeBox->set(2.0))->toThrow(TypeError::class, 'must be <= 1.5');
            expect(fn () => $rangeBox->set(NAN))->toThrow(TypeError::class, 'NAN');

            /** @var FloatRefinementProducer<finite-float> $finiteProducer */
            $finiteProducer = new FloatRefinementProducer(1.25);
            testAcceptFloatProducer($finiteProducer);
            testAcceptNumericProducer($finiteProducer);
            testAcceptScalarProducer($finiteProducer);

            /** @var FloatRefinementProducer<float<0, 1.5>> $rangeProducer */
            $rangeProducer = new FloatRefinementProducer(1.25);
            testAcceptFloatProducer($rangeProducer);
            testAcceptNumericProducer($rangeProducer);
            testAcceptScalarProducer($rangeProducer);
        });
    });
});
