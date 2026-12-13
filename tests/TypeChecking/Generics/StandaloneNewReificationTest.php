<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\TypePHP;

class FixtureStandaloneAnimal
{
}

class FixtureStandaloneDog extends FixtureStandaloneAnimal
{
}

class FixtureStandaloneCat extends FixtureStandaloneAnimal
{
}

class FixtureStandaloneCar
{
}

/**
 * @template T
 */
interface FixtureStandaloneBoxInterface
{
    /**
     * @param T $item
     */
    public function add(mixed $item): void;
}

/**
 * @template U
 */
class FixtureOtherGenericBox
{
    /**
     * @param U $value
     */
    public function __construct(public mixed $value)
    {
    }
}

/**
 * @template T
 *
 * @implements FixtureStandaloneBoxInterface<T>
 */
class FixtureStandaloneBox implements FixtureStandaloneBoxInterface
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
    }

    /**
     * @param T $item
     */
    public function add(mixed $item): void
    {
        $this->items[] = $item;
    }

    /**
     * @param T $item
     *
     * @return $this
     */
    public function push(mixed $item): static
    {
        $this->items[] = $item;

        return $this;
    }

    public function count(): int
    {
        return \count($this->items);
    }

    /**
     * @template U
     *
     * @param U $val
     *
     * @return FixtureOtherGenericBox<U>
     */
    public function toOther(mixed $val): FixtureOtherGenericBox
    {
        return new FixtureOtherGenericBox($val);
    }
}

/**
 * @template T of FixtureStandaloneAnimal
 */
class FixtureBoundedAnimalBox
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
    }
}

/**
 * @template T
 */
class FixtureOuterStandaloneBox
{
    /**
     * @param T $inner
     */
    public function __construct(public mixed $inner)
    {
    }
}

function fixtureAcceptAnyBox(mixed $box): mixed
{
    return $box;
}

function fixtureReturnPreboundInvalidBox(): FixtureStandaloneBox
{
    /** @var FixtureStandaloneBox<int> */
    return new FixtureStandaloneBox([1, 2, '5']);
}

function fixtureReturnPreboundEmptyBox(): FixtureStandaloneBox
{
    /** @var FixtureStandaloneBox<int> */
    return new FixtureStandaloneBox([]);
}

function fixtureReturnChainedUnionBox(): FixtureStandaloneBox
{
    /** @var FixtureStandaloneBox<FixtureStandaloneDog|FixtureStandaloneCat> */
    return (new FixtureStandaloneBox([]))
        ->push(new FixtureStandaloneDog())
        ->push(new FixtureStandaloneCat())
    ;
}

/**
 * @typephp-ignore
 */
function fixtureIgnoredStandaloneNew(): void
{
    /** @var FixtureStandaloneBox<int> */
    new FixtureStandaloneBox(['a', 'b']);

    /** @var FixtureBoundedAnimalBox<FixtureStandaloneCar> */
    new FixtureBoundedAnimalBox();
}

class FixtureIgnoredStandaloneHost
{
    /**
     * @typephp-ignore
     */
    public function runIgnored(): void
    {
        /** @var FixtureStandaloneBox<int> */
        new FixtureStandaloneBox(['a', 'b']);

        /** @var FixtureBoundedAnimalBox<FixtureStandaloneCar> */
        new FixtureBoundedAnimalBox();
    }
}

describe('Reifying Standalone & Inline Generic Object Instantiations Without Assignment', function () {
    test('reifies and enforces constructor arguments on standalone @var Box<int> new Box(...)', function () {
        /** @var FixtureStandaloneBox<int> */
        new FixtureStandaloneBox([1, 2, 3]);

        expect(function () {
            /** @var FixtureStandaloneBox<int> */
            new FixtureStandaloneBox([1, 2, 3, 4, '5']);
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::__construct(): Argument $items[4] must be of type int');

        expect(function () {
            /** @var FixtureBoundedAnimalBox<FixtureStandaloneCar> */
            new FixtureBoundedAnimalBox();
        })->toThrow(TypeError::class, 'does not satisfy upper bound');
    });

    test('reifies generic root on chained (new Box(...))->method() without breaking void returns or outer @var', function () {
        /** @var FixtureStandaloneBox<int> */
        (new FixtureStandaloneBox([]))->add(42);

        expect(function () {
            /** @var FixtureStandaloneBox<int> */
            (new FixtureStandaloneBox([]))->add('bad');
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::add(): Argument $item');

        expect(function () {
            /** @var FixtureStandaloneBoxInterface<int> */
            (new FixtureStandaloneBox([]))->add('bad');
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::add(): Argument $item');

        // Outer scalar @var on chained method call must not break root instantiation
        /** @var int */
        (new FixtureStandaloneBox([1, 2]))->count();

        // Outer unrelated generic @var on chained conversion call must not break root instantiation
        /** @var FixtureOtherGenericBox<string> */
        (new FixtureStandaloneBox([1, 2]))->toOther('ok');

        expect(true)->toBeTrue();
    });

    test('pre-binds generic constructor on @var Box<int> return new Box(...)', function () {
        expect(fn () => fixtureReturnPreboundInvalidBox())
            ->toThrow(TypeError::class, 'FixtureStandaloneBox::__construct(): Argument $items[2] must be of type int')
        ;

        $emptyBox = fixtureReturnPreboundEmptyBox();
        expect(TypePHP::getGenericType($emptyBox))->toBe('int');
        expect(fn () => $emptyBox->add('bad'))
            ->toThrow(TypeError::class, 'int')
        ;
    });

    test('reifies inline @var Box<int> new Box(...) in arguments, array items, inline expressions, and nested new', function () {
        $passed = fixtureAcceptAnyBox(
            /** @var FixtureStandaloneBox<int> */
            new FixtureStandaloneBox([])
        );
        expect(TypePHP::getGenericType($passed))->toBe('int');

        expect(function () {
            fixtureAcceptAnyBox(
                /** @var FixtureStandaloneBox<int> */
                new FixtureStandaloneBox([1, '5'])
            );
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::__construct(): Argument $items[1] must be of type int');

        $boxes = [
            /** @var FixtureStandaloneBox<int> */
            new FixtureStandaloneBox([]),
        ];
        expect(TypePHP::getGenericType($boxes[0]))->toBe('int');

        expect(function () {
            return [
                /** @var FixtureStandaloneBox<int> */
                new FixtureStandaloneBox([1, '5']),
            ];
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::__construct(): Argument $items[1] must be of type int');

        expect(function () {
            (/** @var FixtureStandaloneBox<int> */ new FixtureStandaloneBox([]))->add('bad');
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::add(): Argument $item');

        expect(function () {
            /** @var FixtureOuterStandaloneBox<FixtureStandaloneBox<int>> */
            new FixtureOuterStandaloneBox(
                /** @var FixtureStandaloneBox<int> */
                new FixtureStandaloneBox([1, '5'])
            );
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::__construct(): Argument $items[1] must be of type int');
    });

    test('ignores named @var $other and respects function/method-scoped @typephp-ignore on standalone new', function () {
        /** @var FixtureStandaloneBox<int> $unrelated */
        new FixtureStandaloneBox(['a', 'b']);

        fixtureIgnoredStandaloneNew();
        (new FixtureIgnoredStandaloneHost())->runIgnored();

        expect(true)->toBeTrue();
    });

    test('reifies multi-step fluent chains, nullsafe chains, and property/dim write chains off new', function () {
        /** @var FixtureStandaloneBox<int> */
        (new FixtureStandaloneBox([]))->push(1)->push(2)->push(3);

        expect(function () {
            /** @var FixtureStandaloneBox<int> */
            (new FixtureStandaloneBox([]))->push(1)->push(2)->push('bad');
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::push(): Argument $item');

        // Multi-step fluent chain failing inside constructor before chain runs
        expect(function () {
            /** @var FixtureStandaloneBox<int> */
            (new FixtureStandaloneBox([1, 'bad']))->push(2);
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::__construct(): Argument $items[1] must be of type int');

        // Nullsafe method call chain
        expect(function () {
            /** @var FixtureStandaloneBox<int> */
            (new FixtureStandaloneBox([]))?->add('bad');
        })->toThrow(TypeError::class, 'FixtureStandaloneBox::add(): Argument $item');

        // Property/dim write chain off standalone new
        expect(function () {
            /** @var FixtureStandaloneBox<int> */
            (new FixtureStandaloneBox([]))->push(1)->items[] = 'bad';
        })->toThrow(TypeError::class, 'int');

        $chainedArg = fixtureAcceptAnyBox(
            /** @var FixtureStandaloneBox<FixtureStandaloneDog|FixtureStandaloneCat> */
            (new FixtureStandaloneBox([]))
                ->push(new FixtureStandaloneDog())
                ->push(new FixtureStandaloneCat())
        );
        expect($chainedArg->count())->toBe(2);

        // Chained union generic inside array item
        $chainedArr = [
            /** @var FixtureStandaloneBox<FixtureStandaloneDog|FixtureStandaloneCat> */
            (new FixtureStandaloneBox([]))
                ->push(new FixtureStandaloneDog())
                ->push(new FixtureStandaloneCat()),
        ];
        expect($chainedArr[0]->count())->toBe(2);
    });

    test('pre-binds root new on assigned and returned fluent chains', function () {
        /** @var FixtureStandaloneBox<FixtureStandaloneDog|FixtureStandaloneCat> $pets */
        $pets = (new FixtureStandaloneBox([]))
            ->push(new FixtureStandaloneDog())
            ->push(new FixtureStandaloneCat())
        ;

        expect($pets->count())->toBe(2);
        expect(fn () => $pets->push(new FixtureStandaloneCar()))
            ->toThrow(TypeError::class)
        ;

        /** @var FixtureOtherGenericBox<string> $other */
        $other = (new FixtureStandaloneBox([1, 2]))->toOther('ok');
        expect($other->value)->toBe('ok')
            ->and(TypePHP::getGenericType($other))->toBe('string')
        ;

        $returned = fixtureReturnChainedUnionBox();
        expect($returned->count())->toBe(2);
        expect(fn () => $returned->push(new FixtureStandaloneCar()))
            ->toThrow(TypeError::class)
        ;
    });
});
