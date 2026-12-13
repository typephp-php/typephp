<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\TypePHP;

class FixtureAnonAnimal
{
}

class FixtureAnonDog extends FixtureAnonAnimal
{
}

class FixtureAnonCat extends FixtureAnonAnimal
{
}

class FixtureAnonCar
{
}

/**
 * @template T
 */
interface FixtureAnonBoxInterface
{
    /**
     * @param T $item
     *
     * @return $this
     */
    public function push(mixed $item): static;
}

/**
 * @template T
 *
 * @implements FixtureAnonBoxInterface<T>
 */
class FixtureAnonBaseBox implements FixtureAnonBoxInterface
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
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
}

function fixtureAnonPassThrough(mixed $obj): mixed
{
    return $obj;
}

function fixtureAnonReturnInvalid(): FixtureAnonBaseBox
{
    /** @var FixtureAnonBaseBox<int> */
    return new class ([1, 2, '5']) extends FixtureAnonBaseBox {
        public function tag(): string
        {
            return 'anon';
        }
    };
}

describe('Standalone & Chained Reification on Anonymous Classes', function () {
    test('reifies standalone anonymous class extending generic base class', function () {
        /** @var FixtureAnonBaseBox<int> */
        new class ([1, 2, 3]) extends FixtureAnonBaseBox {
            public function tag(): string
            {
                return 'ok';
            }
        };

        expect(function () {
            /** @var FixtureAnonBaseBox<int> */
            new class ([1, 2, '5']) extends FixtureAnonBaseBox {
                public function tag(): string
                {
                    return 'bad';
                }
            };
        })->toThrow(TypeError::class, '::__construct(): Argument $items[2] must be of type int');
    });

    test('reifies chained and inline anonymous classes extending generic base or implementing generic interface', function () {
        // Standalone chained anonymous class
        expect(function () {
            /** @var FixtureAnonBaseBox<int> */
            (new class ([]) extends FixtureAnonBaseBox {})->push(1)->push('bad');
        })->toThrow(TypeError::class, '::push(): Argument $item');

        // Anonymous class implementing generic interface with union generic in assigned fluent chain
        /** @var FixtureAnonBoxInterface<FixtureAnonDog|FixtureAnonCat> $pets */
        $pets = (new class () implements FixtureAnonBoxInterface {
            /**
             * @var list<T>
             */
            public array $items = [];

            public function push(mixed $item): static
            {
                $this->items[] = $item;

                return $this;
            }
        })->push(new FixtureAnonDog())->push(new FixtureAnonCat());

        expect(\count($pets->items))->toBe(2);
        expect(fn () => $pets->push(new FixtureAnonCar()))
            ->toThrow(TypeError::class)
        ;

        // Anonymous class passed as argument with @var
        $argAnon = fixtureAnonPassThrough(
            /** @var FixtureAnonBaseBox<int> */
            new class ([]) extends FixtureAnonBaseBox {}
        );
        expect(TypePHP::getGenericType($argAnon))->toBe('int');
        expect(fn () => $argAnon->push('bad'))
            ->toThrow(TypeError::class, 'int')
        ;

        // Anonymous class inside array literal with @var
        $arrAnon = [
            /** @var FixtureAnonBaseBox<int> */
            new class ([]) extends FixtureAnonBaseBox {},
        ];
        expect(TypePHP::getGenericType($arrAnon[0]))->toBe('int');
        expect(fn () => $arrAnon[0]->push('bad'))
            ->toThrow(TypeError::class, 'int')
        ;

        // Returned anonymous class with @var
        expect(fn () => fixtureAnonReturnInvalid())
            ->toThrow(TypeError::class, '::__construct(): Argument $items[2] must be of type int')
        ;
    });
});

if (\PHP_VERSION_ID >= 80400) {
    require_once __DIR__ . '/../../Fixtures/Generics/StandaloneNewPhp84Fixture.php';

    describe('PHP 8.4 Unparenthesized new Chaining & Property Hooks Reification', function () {
        test('enforces generics across PHP 8.4 unparenthesized new chains and property hooks', function () {
            fixturePhp84UnparenthesizedChainValid();
            fixturePhp84UnparenthesizedSetHookValid();
            expect(fixturePhp84UnparenthesizedVirtualGetHookValid())->toBe(10);

            expect(fn () => fixturePhp84UnparenthesizedChainInvalid())
                ->toThrow(TypeError::class, 'FixturePhp84HookBox::push(): Argument $item')
            ;

            expect(fn () => fixturePhp84UnparenthesizedSetHookInvalid())
                ->toThrow(TypeError::class, 'int')
            ;

            expect(fn () => fixturePhp84UnparenthesizedShortSetHookInvalid())
                ->toThrow(TypeError::class, 'int')
            ;

            expect(fn () => fixturePhp84UnparenthesizedVirtualGetHookInvalid())
                ->toThrow(TypeError::class, 'int')
            ;

            expect(fn () => fixturePhp84UnparenthesizedByRefGetDimWriteInvalid())
                ->toThrow(TypeError::class, 'int')
            ;

            $assigned = fixturePhp84AssignedUnparenthesizedUnionChain();
            expect($assigned->count())->toBe(2);
            expect(fn () => $assigned->push(new FixturePhp84Car()))
                ->toThrow(TypeError::class)
            ;

            $returned = fixturePhp84ReturnedUnparenthesizedUnionChain();
            expect($returned->count())->toBe(2);
            expect(fn () => $returned->push(new FixturePhp84Car()))
                ->toThrow(TypeError::class)
            ;
        });

        test('enforces PHP 8.4 property hooks and unparenthesized chaining on anonymous classes', function () {
            $anon = fixturePhp84AnonWithInterfacePropertyHooksValid();
            expect($anon->value)->toBe(123)
                ->and(TypePHP::getGenericType($anon))->toBe('int')
            ;
            expect(function () use ($anon) {
                $anon->value = 'wrong';
            })->toThrow(TypeError::class, 'int');
            expect(fn () => $anon->push('wrong'))
                ->toThrow(TypeError::class, 'int')
            ;

            expect(fn () => fixturePhp84AnonWithPropertyHookStandaloneSetInvalid())
                ->toThrow(TypeError::class, 'int')
            ;

            expect(fn () => fixturePhp84AnonExtendingHookBoxChainInvalid())
                ->toThrow(TypeError::class, '::push(): Argument $item')
            ;
        });
    });
}
