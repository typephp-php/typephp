<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;

class DefaultBoundAnimal
{
}

class DefaultBoundDog extends DefaultBoundAnimal
{
}

class DefaultBoundCat extends DefaultBoundAnimal
{
}

class DefaultBoundCar
{
}

/**
 * @template T of DefaultBoundAnimal = DefaultBoundCar
 */
class InvalidDefaultBox
{
    /**
     * @param ?T $item
     */
    public function __construct(public $item = null)
    {
    }
}

/**
 * @template T of DefaultBoundAnimal = DefaultBoundCar
 */
class InvalidDefaultZeroArgBox
{
    public function __construct()
    {
    }
}

/**
 * @template T of DefaultBoundAnimal = DefaultBoundCar
 */
class InvalidDefaultStaticBox
{
    public static function ping(): void
    {
    }
}

/**
 * @template T of DefaultBoundAnimal = DefaultBoundDog
 */
class ValidDefaultBox
{
    /**
     * @param ?T $item
     */
    public function __construct(public $item = null)
    {
    }
}

/**
 * @template T of DefaultBoundAnimal = DefaultBoundAnimal
 */
class SameAsBoundDefaultBox
{
    /**
     * @param ?T $item
     */
    public function __construct(public $item = null)
    {
    }
}

/**
 * @template T of DefaultBoundAnimal = mixed
 */
class MixedPlaceholderDefaultBox
{
    /**
     * @param ?T $item
     */
    public function __construct(public $item = null)
    {
    }
}

/**
 * @template T of DefaultBoundAnimal = DefaultBoundCat
 * @template U of T = DefaultBoundDog
 */
class InvalidDependentDefaultBox
{
    /**
     * @param ?U $item
     */
    public function __construct(public $item = null)
    {
    }
}

/**
 * @template T of DefaultBoundAnimal
 * @template U of T = T
 */
class ValidDependentDefaultBox
{
    /**
     * @param ?U $item
     */
    public function __construct(public $item = null)
    {
    }
}

/**
 * @template T of DefaultBoundAnimal = DefaultBoundCar
 */
function invalidDefaultZeroArgFn(): void
{
}

/**
 * @template T of positive-int = string
 *
 * @param ?T $value
 */
function invalidScalarDefaultFn(mixed $value = null): void
{
}

describe('Default Generic Template Upper Bound Validation', function () {
    // --- Red-phase tests (expected to FAIL before fix) ---

    test('rejects invalid class template default on nullable constructor instantiation', function () {
        expect(fn () => new InvalidDefaultBox())
            ->toThrow(
                TypePHPTypeError::class,
                'Generic type argument DefaultBoundCar (default) does not satisfy upper bound DefaultBoundAnimal of template T'
            )
        ;
    });

    test('rejects invalid class template default on zero-argument constructor', function () {
        expect(fn () => new InvalidDefaultZeroArgBox())
            ->toThrow(TypePHPTypeError::class, 'does not satisfy upper bound DefaultBoundAnimal of template T')
        ;
    });

    test('rejects invalid class template default on static method call', function () {
        expect(fn () => InvalidDefaultStaticBox::ping())
            ->toThrow(TypePHPTypeError::class, 'does not satisfy upper bound DefaultBoundAnimal of template T')
        ;
    });

    test('rejects invalid cross-template dependent default', function () {
        expect(fn () => new InvalidDependentDefaultBox())
            ->toThrow(TypePHPTypeError::class, 'does not satisfy upper bound DefaultBoundCat of template U')
        ;
    });

    test('rejects invalid function template default on zero-argument function', function () {
        expect(fn () => invalidDefaultZeroArgFn())
            ->toThrow(TypePHPTypeError::class, 'does not satisfy upper bound DefaultBoundAnimal of template T')
        ;
    });

    test('rejects invalid scalar refinement template default', function () {
        expect(fn () => invalidScalarDefaultFn())
            ->toThrow(TypePHPTypeError::class, 'does not satisfy upper bound positive-int of template T')
        ;
    });

    test('allows valid subtype, bound-matching, mixed placeholder, and dependent template defaults', function () {
        expect(new ValidDefaultBox())->toBeInstanceOf(ValidDefaultBox::class)
            ->and(new SameAsBoundDefaultBox())->toBeInstanceOf(SameAsBoundDefaultBox::class)
            ->and(new MixedPlaceholderDefaultBox())->toBeInstanceOf(MixedPlaceholderDefaultBox::class)
            ->and(new ValidDependentDefaultBox())->toBeInstanceOf(ValidDependentDefaultBox::class)
        ;
    });
});
