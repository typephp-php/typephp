<?php

declare(strict_types=1);

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Function_;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use TypePHP\Internal\Ast\Elimination\EliminationSafetyPolicy;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockNormalizer;
use TypePHP\Tests\Fixtures\Domain\Car;
use TypePHP\Tests\Fixtures\Domain\Dog;
use TypePHP\Tests\Fixtures\Domain\EliminationBox;
use TypePHP\TypePHP;

/**
 * @param EliminationBox $box
 *
 * @return ?EliminationBox<Dog>
 */
function testElimReturnNullableDogBox(EliminationBox $box): ?EliminationBox
{
    return $box;
}

/**
 * @param EliminationBox $box
 *
 * @return EliminationBox<Dog>|null
 */
function testElimReturnUnionNullDogBox(EliminationBox $box): ?EliminationBox
{
    return $box;
}

/**
 * @param EliminationBox $box
 *
 * @return EliminationBox<Dog>|string
 */
function testElimReturnUnionStringDogBox(EliminationBox $box): EliminationBox|string
{
    return $box;
}

/**
 * @param list<EliminationBox> $boxes
 *
 * @return list<EliminationBox<Dog>>
 */
function testElimReturnDogBoxList(array $boxes): array
{
    return $boxes;
}

/**
 * @param EliminationBox[] $boxes
 *
 * @return EliminationBox<Dog>[]
 */
function testElimReturnDogBoxTypedArray(array $boxes): array
{
    return $boxes;
}

/**
 * @param EliminationBox $box
 *
 * @return array{box: ?EliminationBox<Dog>}
 */
function testElimReturnShapeWithNullableDogBox(EliminationBox $box): array
{
    return ['box' => $box];
}

/**
 * @param EliminationBox $box
 *
 * @return list<?EliminationBox<Dog>>
 */
function testElimReturnListLiteralWithNullableDogBox(EliminationBox $box): array
{
    return [$box];
}

/**
 * @return ?EliminationBox<Dog>
 */
function testElimReturnInlineVarNullableDogBox(mixed $val): ?EliminationBox
{
    /** @var EliminationBox */
    return $val;
}

/**
 * @param EliminationBox $box
 *
 * @return Generator<int, int, mixed, ?EliminationBox<Dog>>
 */
function testElimGeneratorReturnNullableDogBox(EliminationBox $box): Generator
{
    yield 1;

    return $box;
}

function parseElimTestType(string $typeString): TypeNode
{
    [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
    $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($typeString)));

    return $typeParser->parse($tokens);
}

describe('Object-Generic Return Check Elimination Safety', function () {
    $boxFqcn = EliminationBox::class;
    $dogFqcn = Dog::class;
    $carBoxLabel = EliminationBox::class . '<' . Car::class . '>';

    describe('EliminationSafetyPolicy::isReturnEliminationSafe()', function () use ($boxFqcn, $dogFqcn) {
        test('rejects nullable, union, and container-wrapped object generics', function () use ($boxFqcn, $dogFqcn) {
            $fn = new Function_('dummy');

            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("{$boxFqcn}<{$dogFqcn}>")))->toBeFalse();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("?{$boxFqcn}<{$dogFqcn}>")))->toBeFalse();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("{$boxFqcn}<{$dogFqcn}>|null")))->toBeFalse();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("{$boxFqcn}<{$dogFqcn}>|string")))->toBeFalse();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("list<{$boxFqcn}<{$dogFqcn}>>")))->toBeFalse();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("array<string, {$boxFqcn}<{$dogFqcn}>>")))->toBeFalse();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("{$boxFqcn}<{$dogFqcn}>[]")))->toBeFalse();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("array{box: {$boxFqcn}<{$dogFqcn}>}")))->toBeFalse();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("array{box: ?{$boxFqcn}<{$dogFqcn}>}")))->toBeFalse();
        });

        test('still permits non-generic objects, scalar generics, and non-object-generic collections', function () use ($dogFqcn) {
            $fn = new Function_('dummy');

            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("?{$dogFqcn}")))->toBeTrue();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType("list<{$dogFqcn}>")))->toBeTrue();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType('list<int>')))->toBeTrue();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType('?int')))->toBeTrue();
            expect(EliminationSafetyPolicy::isReturnEliminationSafe($fn, null, parseElimTestType('int<1, 10>|null')))->toBeTrue();
        });
    });

    describe('StaticTypeEvaluator::satisfies()', function () use ($boxFqcn, $dogFqcn) {
        test('does not prove a trusted raw-class variable satisfies nullable, union, or nested object generics', function () use ($boxFqcn, $dogFqcn) {
            $boxVar = new Variable('box');
            $boxesVar = new Variable('boxes');
            $rawBoxTrusted = ['box' => parseElimTestType($boxFqcn)];
            $rawBoxListTrusted = ['boxes' => parseElimTestType("list<{$boxFqcn}>")];
            $rawBoxArrayTrusted = ['boxes' => parseElimTestType("{$boxFqcn}[]")];

            expect(StaticTypeEvaluator::satisfies($boxVar, parseElimTestType("?{$boxFqcn}<{$dogFqcn}>"), '', $rawBoxTrusted))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($boxVar, parseElimTestType("{$boxFqcn}<{$dogFqcn}>|null"), '', $rawBoxTrusted))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($boxVar, parseElimTestType("{$boxFqcn}<{$dogFqcn}>|string"), '', $rawBoxTrusted))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($boxesVar, parseElimTestType("list<{$boxFqcn}<{$dogFqcn}>>"), '', $rawBoxListTrusted))->toBeFalse();
            expect(StaticTypeEvaluator::satisfies($boxesVar, parseElimTestType("{$boxFqcn}<{$dogFqcn}>[]"), '', $rawBoxArrayTrusted))->toBeFalse();

            $shapeLiteral = new Array_([
                new ArrayItem($boxVar, new String_('box')),
            ]);
            expect(StaticTypeEvaluator::satisfies($shapeLiteral, parseElimTestType("array{box: ?{$boxFqcn}<{$dogFqcn}>}"), '', $rawBoxTrusted))->toBeFalse();

            $listLiteral = new Array_([
                new ArrayItem($boxVar),
            ]);
            expect(StaticTypeEvaluator::satisfies($listLiteral, parseElimTestType("list<?{$boxFqcn}<{$dogFqcn}>>"), '', $rawBoxTrusted))->toBeFalse();
        });

        test('still proves sound non-generic trusted variable returns', function () use ($boxFqcn, $dogFqcn) {
            $xVar = new Variable('x');

            expect(StaticTypeEvaluator::satisfies($xVar, parseElimTestType('?int'), '', ['x' => parseElimTestType('?int')]))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($xVar, parseElimTestType('int|string'), '', ['x' => parseElimTestType('int|string')]))->toBeTrue();
            expect(StaticTypeEvaluator::satisfies($xVar, parseElimTestType("{$boxFqcn}<{$dogFqcn}>|int"), '', ['x' => parseElimTestType('int')]))->toBeTrue();
        });
    });

    describe('End-to-End Runtime Enforcement and WeakMap Binding Preservation', function () use ($carBoxLabel) {
        test('rejects Box<Car> and preserves WeakMap binding on @return ?Box<Dog>', function () use ($carBoxLabel) {
            $carBox = new EliminationBox();
            $carBox->set(new Car());

            expect(fn () => testElimReturnNullableDogBox($carBox))
                ->toThrow(TypeError::class, $carBoxLabel)
            ;

            $unboundBox = new EliminationBox();
            $boundBox = testElimReturnNullableDogBox($unboundBox);

            expect($boundBox)->toBe($unboundBox);
            expect(TypePHP::getGenericType($boundBox))->toBe(Dog::class);
            expect(fn () => $boundBox->set(new Car()))
                ->toThrow(TypeError::class, Dog::class)
            ;
        });

        test('rejects Box<Car> on union @return Box<Dog>|null and Box<Dog>|string', function () use ($carBoxLabel) {
            $carBox = new EliminationBox();
            $carBox->set(new Car());

            expect(fn () => testElimReturnUnionNullDogBox($carBox))
                ->toThrow(TypeError::class, $carBoxLabel)
            ;

            expect(fn () => testElimReturnUnionStringDogBox($carBox))
                ->toThrow(TypeError::class, $carBoxLabel)
            ;
        });

        test('rejects list<Box<Car>> on @return list<Box<Dog>> and @return Box<Dog>[]', function () use ($carBoxLabel) {
            $carBox = new EliminationBox();
            $carBox->set(new Car());

            expect(fn () => testElimReturnDogBoxList([$carBox]))
                ->toThrow(TypeError::class, $carBoxLabel)
            ;

            expect(fn () => testElimReturnDogBoxTypedArray([$carBox]))
                ->toThrow(TypeError::class, $carBoxLabel)
            ;
        });

        test('rejects Box<Car> in array shape and list literals targeting nullable object generics', function () use ($carBoxLabel) {
            $carBox = new EliminationBox();
            $carBox->set(new Car());

            expect(fn () => testElimReturnShapeWithNullableDogBox($carBox))
                ->toThrow(TypeError::class, $carBoxLabel)
            ;

            expect(fn () => testElimReturnListLiteralWithNullableDogBox($carBox))
                ->toThrow(TypeError::class, $carBoxLabel)
            ;
        });

        test('does not let inline @var Box subsume @return ?Box<Dog>', function () use ($carBoxLabel) {
            $carBox = new EliminationBox();
            $carBox->set(new Car());

            expect(fn () => testElimReturnInlineVarNullableDogBox($carBox))
                ->toThrow(TypeError::class, $carBoxLabel)
            ;
        });

        test('does not eliminate generator TReturn check on Generator<int, int, mixed, ?Box<Dog>>', function () use ($carBoxLabel) {
            $carBox = new EliminationBox();
            $carBox->set(new Car());

            expect(function () use ($carBox) {
                $gen = testElimGeneratorReturnNullableDogBox($carBox);
                iterator_to_array($gen);
                $gen->getReturn();
            })->toThrow(TypeError::class, $carBoxLabel);

            $unboundBox = new EliminationBox();
            $gen = testElimGeneratorReturnNullableDogBox($unboundBox);
            iterator_to_array($gen);
            $boundBox = $gen->getReturn();

            expect($boundBox)->toBe($unboundBox);
            expect(TypePHP::getGenericType($boundBox))->toBe(Dog::class);
        });
    });
});
