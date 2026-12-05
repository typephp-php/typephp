<?php

declare(strict_types=1);

use TypePHP\Tests\Fixtures\Domain\Animal;
use TypePHP\Tests\Fixtures\Domain\Car;
use TypePHP\Tests\Fixtures\Domain\Cat;
use TypePHP\Tests\Fixtures\Domain\Dog;
use TypePHP\TypePHP;

/**
 * @template T
 */
final class InvariantVarianceBox
{
    /**
     * @var list<T>
     */
    public array $items = [];

    /**
     * @param T $item
     */
    public function add(mixed $item): void
    {
        $this->items[] = $item;
    }
}

/**
 * @template-covariant T
 */
final class CovariantVarianceBox
{
    /**
     * @param T|null $item
     */
    public function __construct(public mixed $item = null)
    {
    }
}

/**
 * @template-contravariant T
 */
final class ContravariantVarianceBox
{
    /**
     * @param callable(T): void $handler
     */
    public function __construct(public mixed $handler)
    {
    }
}

/**
 * @param InvariantVarianceBox<?Animal> $box
 */
function testAcceptNullableAnimalBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<Animal|null> $box
 */
function testAcceptUnionNullAnimalBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<Animal|Car> $box
 */
function testAcceptUnionAnimalOrCarBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<Animal&Countable> $box
 */
function testAcceptIntersectionAnimalCountableBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<Animal> $box
 */
function testAcceptInvariantAnimalBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<?Dog> $box
 */
function testAcceptNullableDogBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<Dog|Cat> $box
 */
function testAcceptDogOrCatBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<Dog|Cat|Car> $box
 */
function testAcceptDogCatOrCarBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<?int> $box
 */
function testAcceptNullableIntBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<array-key|null> $box
 */
function testAcceptNullableArrayKeyBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<string|int|bool|float|object> $box
 */
function testAcceptBroadUpperBoundUnionBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<Countable&ArrayAccess> $box
 */
function testAcceptCountableArrayAccessBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<Countable> $box
 */
function testAcceptInvariantCountableBox(InvariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<(Countable&ArrayAccess)|null> $box
 */
function testAcceptNullableCountableArrayAccessBox(InvariantVarianceBox $box): void
{
}

/**
 * @param CovariantVarianceBox<Countable&ArrayAccess> $box
 */
function testAcceptCovariantCountableArrayAccessBox(CovariantVarianceBox $box): void
{
}

/**
 * @param CovariantVarianceBox<Countable> $box
 */
function testAcceptCovariantCountableBox(CovariantVarianceBox $box): void
{
}

/**
 * @param ContravariantVarianceBox<Countable&ArrayAccess> $box
 */
function testAcceptContravariantCountableArrayAccessBox(ContravariantVarianceBox $box): void
{
}

/**
 * @param InvariantVarianceBox<covariant Animal|null> $box
 */
function testAcceptUseSiteCovariantNullableAnimalBox(InvariantVarianceBox $box): void
{
}

/**
 * @param CovariantVarianceBox<?Animal> $box
 */
function testAcceptCovariantProducerNullableAnimalBox(CovariantVarianceBox $box): void
{
}

/**
 * @param ContravariantVarianceBox<Dog> $box
 */
function testAcceptContravariantDogBox(ContravariantVarianceBox $box): void
{
}

describe('Invariant Class Hierarchy Enforcement Inside Nullable, Union, and Intersection Generics', function () {
    describe('Rejects Class-Hierarchy Covariance Leaks Under Invariance', function () {
        test('rejects Box<Dog> when Box<?Animal>, Box<Animal|null>, or Box<Animal|Car> is expected', function () {
            /** @var InvariantVarianceBox<Dog> $dogBox */
            $dogBox = new InvariantVarianceBox();

            expect(fn () => testAcceptNullableAnimalBox($dogBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;

            expect(fn () => testAcceptUnionNullAnimalBox($dogBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;

            expect(fn () => testAcceptUnionAnimalOrCarBox($dogBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;
        });

        test('rejects Box<Dog|Car> when Box<Animal|Car> is expected', function () {
            /** @var InvariantVarianceBox<Dog|Car> $dogOrCarBox */
            $dogOrCarBox = new InvariantVarianceBox();

            expect(fn () => testAcceptUnionAnimalOrCarBox($dogOrCarBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;
        });

        test('rejects Box<Dog&Countable> when Box<Animal&Countable> or Box<Animal> is expected', function () {
            /** @var InvariantVarianceBox<Dog&Countable> $dogCountableBox */
            $dogCountableBox = new InvariantVarianceBox();

            expect(fn () => testAcceptIntersectionAnimalCountableBox($dogCountableBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;

            expect(fn () => testAcceptInvariantAnimalBox($dogCountableBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;
        });

        test('rejects inline @var reassignment of Box<Dog> into Box<?Animal>', function () {
            /** @var InvariantVarianceBox<Dog> $dogBox */
            $dogBox = new InvariantVarianceBox();

            expect(function () use ($dogBox) {
                /** @var InvariantVarianceBox<?Animal> $animalBox */
                $animalBox = $dogBox;

                return $animalBox;
            })->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class);
        });

        test('rejects invariant intersection widening (A&B&C -> A&B and A&B -> A)', function () {
            /** @var InvariantVarianceBox<Countable&ArrayAccess&Iterator> $wideIntersectionBox */
            $wideIntersectionBox = new InvariantVarianceBox();

            expect(fn () => testAcceptCountableArrayAccessBox($wideIntersectionBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;

            expect(fn () => testAcceptNullableCountableArrayAccessBox($wideIntersectionBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;

            /** @var InvariantVarianceBox<Countable&ArrayAccess> $intersectionBox */
            $intersectionBox = new InvariantVarianceBox();

            expect(fn () => testAcceptInvariantCountableBox($intersectionBox))
                ->toThrow(TypeError::class, 'expects ' . InvariantVarianceBox::class)
            ;
        });
    });

    describe('Preserves Pragmatic Subset Widening & Explicit Covariance/Contravariance', function () {
        test('still permits exact union subsets, scalar refinements, upper-bound object, and intersection widening while keeping WeakMap write protection', function () {
            /** @var InvariantVarianceBox<Dog> $dogBox */
            $dogBox = new InvariantVarianceBox();
            $dogBox->add(new Dog());

            testAcceptNullableDogBox($dogBox);
            testAcceptDogOrCatBox($dogBox);
            testAcceptBroadUpperBoundUnionBox($dogBox);

            // WeakMap remains pinned to Dog
            expect(TypePHP::getGenericType($dogBox))->toBe(Dog::class);
            expect(fn () => $dogBox->add(null))
                ->toThrow(TypeError::class, Dog::class)
            ;

            /** @var InvariantVarianceBox<Dog|Cat> $petBox */
            $petBox = new InvariantVarianceBox();
            testAcceptDogCatOrCarBox($petBox);

            /** @var InvariantVarianceBox<positive-int> $posIntBox */
            $posIntBox = new InvariantVarianceBox();
            testAcceptNullableIntBox($posIntBox);

            /** @var InvariantVarianceBox<string> $strBox */
            $strBox = new InvariantVarianceBox();
            testAcceptNullableArrayKeyBox($strBox);

            /** @var InvariantVarianceBox<ArrayAccess&Countable> $reorderedIntersectionBox */
            $reorderedIntersectionBox = new InvariantVarianceBox();
            testAcceptCountableArrayAccessBox($reorderedIntersectionBox);
            testAcceptNullableCountableArrayAccessBox($reorderedIntersectionBox);
            testAcceptBroadUpperBoundUnionBox($reorderedIntersectionBox);
        });

        test('still permits class covariance under @template-covariant, use-site <covariant ?Animal>, and @template-contravariant', function () {
            /** @var InvariantVarianceBox<Dog> $dogBox */
            $dogBox = new InvariantVarianceBox();
            testAcceptUseSiteCovariantNullableAnimalBox($dogBox);

            /** @var CovariantVarianceBox<Dog> $covDogBox */
            $covDogBox = new CovariantVarianceBox(new Dog());
            testAcceptCovariantProducerNullableAnimalBox($covDogBox);

            /** @var ContravariantVarianceBox<?Animal> $contraAnimalBox */
            $contraAnimalBox = new ContravariantVarianceBox(static fn (?Animal $a): mixed => null);
            testAcceptContravariantDogBox($contraAnimalBox);

            /** @var CovariantVarianceBox<Countable&ArrayAccess&Iterator> $covWideIntersectionBox */
            $covWideIntersectionBox = new CovariantVarianceBox();
            testAcceptCovariantCountableArrayAccessBox($covWideIntersectionBox);
            testAcceptCovariantCountableBox($covWideIntersectionBox);

            /** @var ContravariantVarianceBox<Countable> $contraCountableBox */
            $contraCountableBox = new ContravariantVarianceBox(static fn (Countable $c): mixed => null);
            testAcceptContravariantCountableArrayAccessBox($contraCountableBox);

            expect(true)->toBeTrue();
        });
    });
});
