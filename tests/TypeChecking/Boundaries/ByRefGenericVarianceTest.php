<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Boundaries;

use TypePHP\Exception\TypeError;

class ByRefVarAnimal
{
}

class ByRefVarDog extends ByRefVarAnimal
{
}

class ByRefVarPuppy extends ByRefVarDog
{
}

class ByRefVarCat extends ByRefVarAnimal
{
}

/**
 * @template T
 */
class ByRefVarBox
{
    /**
     * @param T $item
     */
    public function __construct(public mixed $item)
    {
    }
}

/**
 * @template-covariant T
 */
class ByRefVarCovariantBox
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
class ByRefVarConsumer
{
    /**
     * @param T $item
     */
    public function consume(mixed $item): void
    {
    }
}

/**
 * @param ByRefVarCovariantBox<ByRefVarAnimal> $box
 */
function byRefVarReadCovariantByVal(ByRefVarCovariantBox $box): ByRefVarAnimal
{
    /** @var ByRefVarAnimal */
    return $box->item;
}

/**
 * @param ByRefVarCovariantBox<ByRefVarAnimal> &$box
 */
function byRefVarSwapCovariantToCat(ByRefVarCovariantBox &$box): void
{
    $box = new ByRefVarCovariantBox(new ByRefVarCat());
}

/**
 * @param ByRefVarCovariantBox<ByRefVarAnimal> &$box
 */
function byRefVarSwapCovariantToDog(ByRefVarCovariantBox &$box): void
{
    $box = new ByRefVarCovariantBox(new ByRefVarDog());
}

/**
 * @param ByRefVarCovariantBox<ByRefVarAnimal> &$box
 *
 * @param-out ByRefVarCovariantBox<ByRefVarCat> $box
 */
function byRefVarExplicitParamOutCovariantSwap(ByRefVarCovariantBox &$box): void
{
    $box = new ByRefVarCovariantBox(new ByRefVarCat());
}

/**
 * @param ByRefVarConsumer<ByRefVarDog> $consumer
 */
function byRefVarUseConsumerByVal(ByRefVarConsumer $consumer): void
{
    $consumer->consume(new ByRefVarDog());
}

/**
 * @param ByRefVarConsumer<ByRefVarDog> &$consumer
 */
function byRefVarNarrowConsumerToDog(ByRefVarConsumer &$consumer): void
{
    /** @var ByRefVarConsumer<ByRefVarDog> $dogOnly */
    $dogOnly = new ByRefVarConsumer();
    $consumer = $dogOnly;
}

/**
 * @param ByRefVarConsumer<ByRefVarDog> &$consumer
 */
function byRefVarUpgradeConsumerToAnimal(ByRefVarConsumer &$consumer): void
{
    /** @var ByRefVarConsumer<ByRefVarAnimal> $animalConsumer */
    $animalConsumer = new ByRefVarConsumer();
    $consumer = $animalConsumer;
}

/**
 * @param ByRefVarConsumer<ByRefVarDog> &$consumer
 */
function byRefVarCorruptConsumerToPuppy(ByRefVarConsumer &$consumer): void
{
    /** @var ByRefVarConsumer<ByRefVarPuppy> $puppyConsumer */
    $puppyConsumer = new ByRefVarConsumer();
    $consumer = $puppyConsumer;
}

/**
 * @param ByRefVarConsumer<ByRefVarDog> &$consumer
 *
 * @param-out ByRefVarConsumer<ByRefVarDog> $consumer
 */
function byRefVarExplicitParamOutContravariant(ByRefVarConsumer &$consumer): void
{
    /** @var ByRefVarConsumer<ByRefVarDog> $dogOnly */
    $dogOnly = new ByRefVarConsumer();
    $consumer = $dogOnly;
}

/**
 * @param ByRefVarBox<covariant ByRefVarAnimal> &$box
 */
function byRefVarUseSiteCovariantSwapToCat(ByRefVarBox &$box): void
{
    $box = new ByRefVarBox(new ByRefVarCat());
}

/**
 * @param ByRefVarBox<covariant ByRefVarAnimal> &$box
 */
function byRefVarUseSiteCovariantSwapToString(ByRefVarBox &$box): void
{
    $box = new ByRefVarBox('not an animal');
}

/**
 * @param ByRefVarBox<contravariant ByRefVarDog> &$box
 */
function byRefVarUseSiteContravariantSwapToAnimal(ByRefVarBox &$box): void
{
    $box = new ByRefVarBox(new ByRefVarAnimal());
}

/**
 * @param ByRefVarBox<contravariant ByRefVarDog> &$box
 */
function byRefVarUseSiteContravariantSwapToPuppy(ByRefVarBox &$box): void
{
    $box = new ByRefVarBox(new ByRefVarPuppy());
}

/**
 * @param ByRefVarBox<*> &$box
 */
function byRefVarWildcardByRef(ByRefVarBox &$box): void
{
    $box = new ByRefVarBox(new ByRefVarCat());
}

/**
 * @param ?ByRefVarCovariantBox<ByRefVarAnimal> &$box
 */
function byRefVarNullableCovariantByRef(?ByRefVarCovariantBox &$box): void
{
    $box = new ByRefVarCovariantBox(new ByRefVarCat());
}

/**
 * @param ByRefVarCovariantBox<ByRefVarDog|ByRefVarCat> &$box
 */
function byRefVarUnionArgCovariantByRef(ByRefVarCovariantBox &$box): void
{
    $box = new ByRefVarCovariantBox(new ByRefVarCat());
}

/**
 * @param list<ByRefVarCovariantBox<ByRefVarAnimal>> &$boxes
 */
function byRefVarAppendCatBoxToList(array &$boxes): void
{
    $boxes[] = new ByRefVarCovariantBox(new ByRefVarCat());
}

describe('Gap A: By-Reference Entry Invariance Across Generic Variance Forms', function () {
    describe('1. Declaration-Site Covariance (@template-covariant T)', function () {
        test('still allows passing CovariantBox<Dog> by VALUE to CovariantBox<Animal>', function () {
            $dogBox = new ByRefVarCovariantBox(new ByRefVarDog());

            expect(byRefVarReadCovariantByVal($dogBox))->toBeInstanceOf(ByRefVarDog::class);
        });

        test('rejects passing CovariantBox<Dog> by REFERENCE to CovariantBox<Animal> &$box on entry (prevents heap pollution)', function () {
            /** @var ByRefVarCovariantBox<ByRefVarDog> $dogBox */
            $dogBox = new ByRefVarCovariantBox(new ByRefVarDog());

            expect(function () use (&$dogBox) {
                byRefVarSwapCovariantToCat($dogBox);
            })->toThrow(TypeError::class, ByRefVarAnimal::class);

            // Rejected on entry, so $dogBox must remain untouched
            expect($dogBox->item)->toBeInstanceOf(ByRefVarDog::class);
        });

        test('allows passing CovariantBox<Animal> by reference and writing subtype CovariantBox<Dog> on exit', function () {
            /** @var ByRefVarCovariantBox<ByRefVarAnimal> $animalBox */
            $animalBox = new ByRefVarCovariantBox(new ByRefVarAnimal());

            byRefVarSwapCovariantToDog($animalBox);

            expect($animalBox->item)->toBeInstanceOf(ByRefVarDog::class);
        });

        test('allows covariant entry when explicit @param-out declares the new output type', function () {
            $dogBox = new ByRefVarCovariantBox(new ByRefVarDog());

            byRefVarExplicitParamOutCovariantSwap($dogBox);

            expect($dogBox->item)->toBeInstanceOf(ByRefVarCat::class);
        });
    });

    describe('2. Declaration-Site Contravariance (@template-contravariant T)', function () {
        test('still allows passing Consumer<Animal> by VALUE to Consumer<Dog>', function () {
            /** @var ByRefVarConsumer<ByRefVarAnimal> $animalConsumer */
            $animalConsumer = new ByRefVarConsumer();

            byRefVarUseConsumerByVal($animalConsumer);
            expect(true)->toBeTrue();
        });

        test('rejects passing Consumer<Animal> by REFERENCE to Consumer<Dog> &$c on entry (prevents narrowing caller variable)', function () {
            /** @var ByRefVarConsumer<ByRefVarAnimal> $animalConsumer */
            $animalConsumer = new ByRefVarConsumer();

            expect(function () use (&$animalConsumer) {
                byRefVarNarrowConsumerToDog($animalConsumer);
            })->toThrow(TypeError::class, ByRefVarDog::class);
        });

        test('allows passing Consumer<Dog> by reference and upgrading to Consumer<Animal> on exit', function () {
            /** @var ByRefVarConsumer<ByRefVarDog> $dogConsumer */
            $dogConsumer = new ByRefVarConsumer();

            byRefVarUpgradeConsumerToAnimal($dogConsumer);
            $dogConsumer->consume(new ByRefVarCat());

            expect(true)->toBeTrue();
        });

        test('rejects corrupting Consumer<Dog> &$c to narrower Consumer<Puppy> on exit', function () {
            /** @var ByRefVarConsumer<ByRefVarDog> $dogConsumer */
            $dogConsumer = new ByRefVarConsumer();

            expect(function () use (&$dogConsumer) {
                byRefVarCorruptConsumerToPuppy($dogConsumer);
            })->toThrow(TypeError::class, ByRefVarDog::class);
        });

        test('allows contravariant entry when explicit @param-out is declared', function () {
            /** @var ByRefVarConsumer<ByRefVarAnimal> $animalConsumer */
            $animalConsumer = new ByRefVarConsumer();

            byRefVarExplicitParamOutContravariant($animalConsumer);
            expect(true)->toBeTrue();
        });
    });

    describe('3. Use-Site Variance (covariant, contravariant, *) on By-Reference Parameters', function () {
        test('rejects passing Box<Dog> to Box<covariant Animal> &$box on entry', function () {
            $dogBox = new ByRefVarBox(new ByRefVarDog());

            expect(function () use (&$dogBox) {
                byRefVarUseSiteCovariantSwapToCat($dogBox);
            })->toThrow(TypeError::class, ByRefVarAnimal::class);

            expect($dogBox->item)->toBeInstanceOf(ByRefVarDog::class);
        });

        test('allows passing Box<Animal> to Box<covariant Animal> &$box and writing Box<Cat>, but rejects Box<string> on exit', function () {
            /** @var ByRefVarBox<covariant ByRefVarAnimal> $animalBox */
            $animalBox = new ByRefVarBox(new ByRefVarAnimal());

            byRefVarUseSiteCovariantSwapToCat($animalBox);
            expect($animalBox->item)->toBeInstanceOf(ByRefVarCat::class);

            /** @var ByRefVarBox<ByRefVarAnimal> $animalBox2 */
            $animalBox2 = new ByRefVarBox(new ByRefVarAnimal());

            expect(function () use (&$animalBox2) {
                byRefVarUseSiteCovariantSwapToString($animalBox2);
            })->toThrow(TypeError::class, ByRefVarAnimal::class);
        });

        test('rejects passing Box<Animal> to Box<contravariant Dog> &$box on entry', function () {
            $animalBox = new ByRefVarBox(new ByRefVarAnimal());

            expect(function () use (&$animalBox) {
                byRefVarUseSiteContravariantSwapToAnimal($animalBox);
            })->toThrow(TypeError::class, ByRefVarDog::class);
        });

        test('allows passing Box<Dog> to Box<contravariant Dog> &$box and writing Box<Animal>, but rejects Box<Puppy> on exit', function () {
            $dogBox = new ByRefVarBox(new ByRefVarDog());

            byRefVarUseSiteContravariantSwapToAnimal($dogBox);
            expect($dogBox->item)->toBeInstanceOf(ByRefVarAnimal::class);

            $dogBox2 = new ByRefVarBox(new ByRefVarDog());

            expect(function () use (&$dogBox2) {
                byRefVarUseSiteContravariantSwapToPuppy($dogBox2);
            })->toThrow(TypeError::class, ByRefVarDog::class);
        });

        test('still allows any Box<T> for bivariant wildcard Box<*> &$box', function () {
            $dogBox = new ByRefVarBox(new ByRefVarDog());

            byRefVarWildcardByRef($dogBox);

            expect($dogBox->item)->toBeInstanceOf(ByRefVarCat::class);
        });
    });

    describe('4. Nullable, Union Type Arguments & Collection False-Positive Guards', function () {
        test('enforces entry invariance through nullable ?CovariantBox<Animal> &$box while allowing null', function () {
            $nullable = null;
            byRefVarNullableCovariantByRef($nullable);
            expect($nullable)->toBeInstanceOf(ByRefVarCovariantBox::class);

            $dogBox = new ByRefVarCovariantBox(new ByRefVarDog());

            expect(function () use (&$dogBox) {
                byRefVarNullableCovariantByRef($dogBox);
            })->toThrow(TypeError::class, ByRefVarAnimal::class);

            expect($dogBox->item)->toBeInstanceOf(ByRefVarDog::class);
        });

        test('rejects passing CovariantBox<Dog> to CovariantBox<Dog|Cat> &$box on entry, while allowing CovariantBox<Dog|Cat>', function () {
            $dogBox = new ByRefVarCovariantBox(new ByRefVarDog());

            expect(function () use (&$dogBox) {
                byRefVarUnionArgCovariantByRef($dogBox);
            })->toThrow(TypeError::class, ByRefVarDog::class);

            expect($dogBox->item)->toBeInstanceOf(ByRefVarDog::class);

            /** @var ByRefVarCovariantBox<ByRefVarDog|ByRefVarCat> $unionBox */
            $unionBox = new ByRefVarCovariantBox(new ByRefVarDog());

            byRefVarUnionArgCovariantByRef($unionBox);
            expect($unionBox->item)->toBeInstanceOf(ByRefVarCat::class);
        });

        test('does NOT falsely reject list<CovariantBox<Animal>> &$boxes containing CovariantBox<Dog> elements', function () {
            /** @var list<ByRefVarCovariantBox<ByRefVarAnimal>> $boxes */
            $boxes = [new ByRefVarCovariantBox(new ByRefVarDog())];

            byRefVarAppendCatBoxToList($boxes);

            expect($boxes)->toHaveCount(2)
                ->and($boxes[0]->item)->toBeInstanceOf(ByRefVarDog::class)
                ->and($boxes[1]->item)->toBeInstanceOf(ByRefVarCat::class)
            ;
        });
    });
});
