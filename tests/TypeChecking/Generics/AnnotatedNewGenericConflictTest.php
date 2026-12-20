<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\TypePHP;

/**
 * @template T
 */
class FixtureAnnotatedNewBox
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
    }

    /**
     * @return self<T>
     */
    public function selfRef(): self
    {
        return $this;
    }
}

class FixtureAnnotatedAnimal
{
}

class FixtureAnnotatedDog extends FixtureAnnotatedAnimal
{
}

/**
 * @template-covariant T
 */
class FixtureCovariantAnnotatedNewBox
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
    }
}

describe('Annotated new Generic Binding Conflicts', function () {
    test('rejects conflicting generic @var on new during annotated variable assignment', function () {
        expect(function (): void {
            /** @var FixtureAnnotatedNewBox<float> $box */
            $box = /** @var FixtureAnnotatedNewBox<int> */ new FixtureAnnotatedNewBox();
            $box->items[] = 1.5;
        })->toThrow(
            TypePHPTypeError::class,
            'expects FixtureAnnotatedNewBox<invariant float>, but FixtureAnnotatedNewBox<int> was given'
        );
    });

    test('rejects conflicting generic @var on new when reassigning a previously typed variable', function () {
        expect(function (): void {
            /** @var FixtureAnnotatedNewBox<float> $box */
            $box = new FixtureAnnotatedNewBox();
            $box = /** @var FixtureAnnotatedNewBox<int> */ new FixtureAnnotatedNewBox();
        })->toThrow(
            TypePHPTypeError::class,
            'expects FixtureAnnotatedNewBox<invariant float>, but FixtureAnnotatedNewBox<int> was given'
        );
    });

    test('rejects conflicting generic @var on new during annotated return statement', function () {
        $fn = function () {
            /** @var FixtureAnnotatedNewBox<float> */
            return /** @var FixtureAnnotatedNewBox<int> */ new FixtureAnnotatedNewBox();
        };

        expect(fn () => $fn())->toThrow(
            TypePHPTypeError::class,
            'expects FixtureAnnotatedNewBox<invariant float>, but FixtureAnnotatedNewBox<int> was returned'
        );
    });

    test('rejects conflicting generic @var on new assigned through a by-reference alias', function () {
        expect(function (): void {
            /** @var FixtureAnnotatedNewBox<float> $target */
            $target = new FixtureAnnotatedNewBox();
            $alias = &$target;
            $alias = /** @var FixtureAnnotatedNewBox<int> */ new FixtureAnnotatedNewBox();
        })->toThrow(
            TypePHPTypeError::class,
            'expects FixtureAnnotatedNewBox<invariant float>, but FixtureAnnotatedNewBox<int> was given'
        );
    });

    test('preserves narrower reified type on covariant generic when new has its own @var', function () {
        /** @var FixtureCovariantAnnotatedNewBox<FixtureAnnotatedAnimal> $box */
        $box = /** @var FixtureCovariantAnnotatedNewBox<FixtureAnnotatedDog> */ new FixtureCovariantAnnotatedNewBox();

        expect(TypePHP::getGenericType($box))->toBe(FixtureAnnotatedDog::class);
    });

    test('rejects conflicting generic @var on chained new expression', function () {
        expect(function (): void {
            /** @var FixtureAnnotatedNewBox<float> $box */
            $box = (/** @var FixtureAnnotatedNewBox<int> */ new FixtureAnnotatedNewBox())->selfRef();
        })->toThrow(
            TypePHPTypeError::class,
            'expects FixtureAnnotatedNewBox<invariant float>, but FixtureAnnotatedNewBox<int> was given'
        );
    });

    test('allows matching generic @var on both variable and new and enforces property mutations', function () {
        /** @var FixtureAnnotatedNewBox<int> $box */
        $box = /** @var FixtureAnnotatedNewBox<int> */ new FixtureAnnotatedNewBox();

        expect(TypePHP::getGenericType($box))->toBe('int');

        expect(function () use ($box): void {
            $box->items[] = 'not_an_int';
        })->toThrow(TypePHPTypeError::class);
    });

    test('still inherits variable generic binding when new has a non-@var docblock', function () {
        /** @var FixtureAnnotatedNewBox<float> $box */
        $box = /** Instantiate empty float box */ new FixtureAnnotatedNewBox();

        expect(TypePHP::getGenericType($box))->toBe('float');

        expect(function () use ($box): void {
            $box->items[] = 'not_a_float';
        })->toThrow(TypePHPTypeError::class);
    });
});
