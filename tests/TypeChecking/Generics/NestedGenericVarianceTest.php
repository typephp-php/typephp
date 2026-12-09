<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Generics;

use TypePHP\Exception\TypeError;

class NestedVarAnimal
{
}

class NestedVarDog extends NestedVarAnimal
{
}

class NestedVarCat extends NestedVarAnimal
{
}

/**
 * @template T
 */
class NestedVarBox
{
    /**
     * @param T $item
     */
    public function __construct(public mixed $item)
    {
    }
}

/**
 * @template T
 *
 * @extends NestedVarBox<T>
 */
class NestedVarSubBox extends NestedVarBox
{
}

/**
 * @template-covariant T
 */
class NestedVarCovariantBox
{
    /**
     * @param T $item
     */
    public function __construct(public mixed $item)
    {
    }
}

/**
 * @template-contravariant T
 */
class NestedVarConsumer
{
    /**
     * @param T $item
     */
    public function consume(mixed $item): void
    {
    }
}

/**
 * @param NestedVarBox<NestedVarCovariantBox<NestedVarAnimal>> $box
 */
function nestedVarAcceptInvariantOuterCovariantInner(NestedVarBox $box): void
{
}

/**
 * @param NestedVarBox<covariant NestedVarCovariantBox<NestedVarAnimal>> $box
 */
function nestedVarAcceptUseSiteCovariantOuter(NestedVarBox $box): void
{
}

/**
 * @param NestedVarCovariantBox<NestedVarCovariantBox<NestedVarAnimal>> $box
 */
function nestedVarAcceptCovariantOuterCovariantInner(NestedVarCovariantBox $box): void
{
}

/**
 * @param NestedVarBox<NestedVarConsumer<NestedVarDog>> $box
 */
function nestedVarAcceptInvariantOuterContravariantInner(NestedVarBox $box): void
{
}

/**
 * @param NestedVarCovariantBox<NestedVarConsumer<NestedVarDog>> $box
 */
function nestedVarAcceptCovariantOuterContravariantInner(NestedVarCovariantBox $box): void
{
}

/**
 * @param NestedVarConsumer<NestedVarConsumer<NestedVarAnimal>> $consumer
 */
function nestedVarAcceptDoubleContravariant(NestedVarConsumer $consumer): void
{
}

/**
 * @param NestedVarBox<list<NestedVarAnimal>> $box
 */
function nestedVarAcceptInvariantListBox(NestedVarBox $box): void
{
}

/**
 * @param NestedVarBox<array<int, NestedVarDog>> $box
 */
function nestedVarAcceptInvariantArrayBox(NestedVarBox $box): void
{
}

/**
 * @param NestedVarBox<list<NestedVarDog>> $box
 */
function nestedVarAcceptInvariantDogListBox(NestedVarBox $box): void
{
}

/**
 * @param NestedVarBox<array<string, NestedVarAnimal>> $box
 */
function nestedVarAcceptInvariantMapBox(NestedVarBox $box): void
{
}

/**
 * @param NestedVarCovariantBox<list<NestedVarAnimal>> $box
 */
function nestedVarAcceptCovariantListBox(NestedVarCovariantBox $box): void
{
}

/**
 * @param NestedVarCovariantBox<array<int, NestedVarAnimal>> $box
 */
function nestedVarAcceptCovariantArrayBox(NestedVarCovariantBox $box): void
{
}

/**
 * @param NestedVarBox<covariant list<NestedVarAnimal>> $box
 */
function nestedVarAcceptUseSiteCovariantListBox(NestedVarBox $box): void
{
}

/**
 * @param NestedVarBox<NestedVarBox<int>> $box
 */
function nestedVarAcceptInvariantParentGenericBox(NestedVarBox $box): void
{
}

/**
 * @param NestedVarCovariantBox<NestedVarBox<int>> $box
 */
function nestedVarAcceptCovariantParentGenericBox(NestedVarCovariantBox $box): void
{
}

/**
 * @param NestedVarBox<list<NestedVarDog>> &$box
 */
function nestedVarSwapDogListBoxToAnimalListBox(NestedVarBox &$box): void
{
    /** @var NestedVarBox<list<NestedVarAnimal>> $animalListBox */
    $animalListBox = new NestedVarBox([new NestedVarAnimal()]);
    $box = $animalListBox;
}

/**
 * @param NestedVarBox<NestedVarCovariantBox<NestedVarAnimal>> &$box
 */
function nestedVarSwapCovariantInnerToDog(NestedVarBox &$box): void
{
    /** @var NestedVarBox<NestedVarCovariantBox<NestedVarDog>> $dogInner */
    $dogInner = new NestedVarBox(new NestedVarCovariantBox(new NestedVarDog()));
    $box = $dogInner;
}

/**
 * @return NestedVarBox<list<NestedVarAnimal>>
 */
function nestedVarReturnDogListBoxAsAnimalListBox(): NestedVarBox
{
    /** @var NestedVarBox<list<NestedVarDog>> $box */
    $box = new NestedVarBox([new NestedVarDog()]);

    return $box;
}

describe('Gap B: Nested Generic Invariance', function () {
    describe('1. Invariant Outer Wrapping Covariant / Contravariant Inner Generic', function () {
        test('rejects Box<CovariantBox<Dog>> where invariant Box<CovariantBox<Animal>> is expected', function () {
            /** @var NestedVarBox<NestedVarCovariantBox<NestedVarDog>> $box */
            $box = new NestedVarBox(new NestedVarCovariantBox(new NestedVarDog()));

            expect(fn () => nestedVarAcceptInvariantOuterCovariantInner($box))
                ->toThrow(TypeError::class, NestedVarAnimal::class)
            ;
        });

        test('allows Box<CovariantBox<Dog>> when outer Box uses use-site covariant or is CovariantBox', function () {
            /** @var NestedVarBox<NestedVarCovariantBox<NestedVarDog>> $invBox */
            $invBox = new NestedVarBox(new NestedVarCovariantBox(new NestedVarDog()));
            nestedVarAcceptUseSiteCovariantOuter($invBox);

            /** @var NestedVarCovariantBox<NestedVarCovariantBox<NestedVarDog>> $covBox */
            $covBox = new NestedVarCovariantBox(new NestedVarCovariantBox(new NestedVarDog()));
            nestedVarAcceptCovariantOuterCovariantInner($covBox);

            expect(true)->toBeTrue();
        });

        test('rejects Box<Consumer<Animal>> where invariant Box<Consumer<Dog>> is expected', function () {
            /** @var NestedVarConsumer<NestedVarAnimal> $animalConsumer */
            $animalConsumer = new NestedVarConsumer();
            /** @var NestedVarBox<NestedVarConsumer<NestedVarAnimal>> $box */
            $box = new NestedVarBox($animalConsumer);

            expect(fn () => nestedVarAcceptInvariantOuterContravariantInner($box))
                ->toThrow(TypeError::class, NestedVarDog::class)
            ;
        });

        test('allows CovariantBox<Consumer<Animal>> where CovariantBox<Consumer<Dog>> is expected', function () {
            /** @var NestedVarConsumer<NestedVarAnimal> $animalConsumer */
            $animalConsumer = new NestedVarConsumer();
            /** @var NestedVarCovariantBox<NestedVarConsumer<NestedVarAnimal>> $box */
            $box = new NestedVarCovariantBox($animalConsumer);

            nestedVarAcceptCovariantOuterContravariantInner($box);

            expect(true)->toBeTrue();
        });

        test('preserves double contravariance: Consumer<Consumer<Dog>> satisfies Consumer<Consumer<Animal>>', function () {
            /** @var NestedVarConsumer<NestedVarConsumer<NestedVarDog>> $doubleDogConsumer */
            $doubleDogConsumer = new NestedVarConsumer();

            nestedVarAcceptDoubleContravariant($doubleDogConsumer);

            expect(true)->toBeTrue();
        });
    });

    describe('2. Invariant Outer Wrapping Generic Collections (list<T>, array<K, V>, non-empty-list<T>)', function () {
        test('rejects Box<list<Dog>> where invariant Box<list<Animal>> is expected', function () {
            /** @var NestedVarBox<list<NestedVarDog>> $box */
            $box = new NestedVarBox([new NestedVarDog()]);

            expect(fn () => nestedVarAcceptInvariantListBox($box))
                ->toThrow(TypeError::class, NestedVarAnimal::class)
            ;
        });

        test('rejects Box<array<string, Dog>> where invariant Box<array<string, Animal>> is expected', function () {
            /** @var NestedVarBox<array<string, NestedVarDog>> $box */
            $box = new NestedVarBox(['a' => new NestedVarDog()]);

            expect(fn () => nestedVarAcceptInvariantMapBox($box))
                ->toThrow(TypeError::class, NestedVarAnimal::class)
            ;
        });

        test('rejects Box<list<Dog>> where invariant Box<array<int, Dog>> is expected (different container kind)', function () {
            /** @var NestedVarBox<list<NestedVarDog>> $box */
            $box = new NestedVarBox([new NestedVarDog()]);

            expect(fn () => nestedVarAcceptInvariantArrayBox($box))
                ->toThrow(TypeError::class, 'array')
            ;
        });

        test('rejects Box<non-empty-list<Dog>> where invariant Box<list<Dog>> is expected', function () {
            /** @var NestedVarBox<non-empty-list<NestedVarDog>> $box */
            $box = new NestedVarBox([new NestedVarDog()]);

            expect(fn () => nestedVarAcceptInvariantDogListBox($box))
                ->toThrow(TypeError::class, 'list')
            ;
        });

        test('allows CovariantBox<list<Dog>> and Box<covariant list<Animal>> covariance for nested collections', function () {
            /** @var NestedVarCovariantBox<list<NestedVarDog>> $covBox */
            $covBox = new NestedVarCovariantBox([new NestedVarDog()]);

            nestedVarAcceptCovariantListBox($covBox);
            nestedVarAcceptCovariantArrayBox($covBox);

            /** @var NestedVarBox<list<NestedVarDog>> $invBox */
            $invBox = new NestedVarBox([new NestedVarDog()]);
            nestedVarAcceptUseSiteCovariantListBox($invBox);

            expect(true)->toBeTrue();
        });
    });

    describe('3. Invariant Outer Wrapping Generic Subclass (Box<SubBox<int>> vs Box<Box<int>>)', function () {
        test('rejects Box<SubBox<int>> where invariant Box<Box<int>> is expected', function () {
            /** @var NestedVarBox<NestedVarSubBox<int>> $box */
            $box = new NestedVarBox(new NestedVarSubBox(42));

            expect(fn () => nestedVarAcceptInvariantParentGenericBox($box))
                ->toThrow(TypeError::class, NestedVarBox::class)
            ;
        });

        test('allows CovariantBox<SubBox<int>> where CovariantBox<Box<int>> is expected', function () {
            /** @var NestedVarCovariantBox<NestedVarSubBox<int>> $box */
            $box = new NestedVarCovariantBox(new NestedVarSubBox(42));

            nestedVarAcceptCovariantParentGenericBox($box);

            expect(true)->toBeTrue();
        });
    });

    describe('4. Return & By-Reference Contracts with Nested Invariant Generics', function () {
        test('rejects returning Box<list<Dog>> when @return Box<list<Animal>> is declared', function () {
            expect(fn () => nestedVarReturnDogListBoxAsAnimalListBox())
                ->toThrow(TypeError::class, NestedVarAnimal::class)
            ;
        });

        test('rejects swapping Box<list<Dog>> &$box to Box<list<Animal>> on exit', function () {
            /** @var NestedVarBox<list<NestedVarDog>> $box */
            $box = new NestedVarBox([new NestedVarDog()]);

            expect(function () use (&$box) {
                nestedVarSwapDogListBoxToAnimalListBox($box);
            })->toThrow(TypeError::class, NestedVarDog::class);
        });

        test('rejects swapping Box<CovariantBox<Animal>> &$box to Box<CovariantBox<Dog>> on exit', function () {
            /** @var NestedVarBox<NestedVarCovariantBox<NestedVarAnimal>> $box */
            $box = new NestedVarBox(new NestedVarCovariantBox(new NestedVarAnimal()));

            expect(function () use (&$box) {
                nestedVarSwapCovariantInnerToDog($box);
            })->toThrow(TypeError::class, NestedVarAnimal::class);
        });
    });
});
