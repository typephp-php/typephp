<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\TypePHP;

interface FixtureExplicitBindAnimal
{
}

class FixtureExplicitBindDog implements FixtureExplicitBindAnimal
{
    public function __construct(public string $name = 'Rex', public int $age = 3)
    {
    }
}

class FixtureExplicitBindCat implements FixtureExplicitBindAnimal
{
    public function __construct(public string $name = 'Whiskers', public int $age = 2)
    {
    }
}

class FixtureExplicitBindCar
{
    public function __construct(public string $model = 'Sedan')
    {
    }
}

/**
 * @template E
 */
class FixtureExplicitBindBox
{
    /**
     * @param list<E> $items
     */
    public function __construct(private array $items = [])
    {
    }

    /**
     * @param E $item
     */
    public function add(mixed $item): void
    {
        $this->items[] = $item;
    }

    /**
     * Method-level @template R alongside class-level @template E.
     *
     * @template R
     *
     * @param Closure(E): R $fn
     *
     * @return FixtureExplicitBindBox<R>
     */
    public function map(Closure $fn): self
    {
        $out = [];
        foreach ($this->items as $item) {
            $out[] = $fn($item);
        }

        return new self($out);
    }

    /**
     * @param Closure(E): bool $predicate
     *
     * @return FixtureExplicitBindBox<E>
     */
    public function filter(Closure $predicate): self
    {
        $out = [];
        foreach ($this->items as $item) {
            if ($predicate($item)) {
                $out[] = $item;
            }
        }

        return new self($out);
    }

    /**
     * @return list<E>
     */
    public function all(): array
    {
        return $this->items;
    }
}

/**
 * @template K
 * @template V
 */
class FixtureExplicitBindPairMap
{
    /**
     * @var array<int|string, V>
     */
    private array $items = [];

    /**
     * @return FixtureExplicitBindPairMap<K, V>
     */
    public static function empty(): self
    {
        return new self();
    }

    /**
     * @param K $key
     * @param V $value
     */
    public function put(mixed $key, mixed $value): void
    {
        $this->items[(string) $key] = $value;
    }
}

/**
 * @template T
 *
 * @param T ...$items
 */
function fixtureExplicitBindVariadicBox(mixed ...$items): void
{
}

/**
 * @template T
 *
 * @param T $val
 *
 * @return T
 */
function fixtureExplicitBindIdentity(mixed $val): mixed
{
    return $val;
}

/**
 * @template K
 * @template V = string
 *
 * @param K $k
 * @param V $v
 *
 * @return array{0: K, 1: V}
 */
function fixtureExplicitBindMakePair(mixed $k, mixed $v): array
{
    return [$k, $v];
}

/**
 * @template E = mixed
 *
 * @return FixtureExplicitBindBox<E>
 */
function fixtureExplicitBindMakeBox(): FixtureExplicitBindBox
{
    return new FixtureExplicitBindBox();
}

/**
 * @template T of FixtureExplicitBindAnimal
 *
 * @param T $animal
 *
 * @return T
 */
function fixtureExplicitBindPetHospital(FixtureExplicitBindAnimal $animal): FixtureExplicitBindAnimal
{
    return $animal;
}

/**
 * @template T of FixtureExplicitBindDog
 *
 * @param T $animal
 *
 * @return T
 */
function fixtureExplicitBindDogHospital(FixtureExplicitBindAnimal $animal): FixtureExplicitBindAnimal
{
    return $animal;
}

/**
 * @param FixtureExplicitBindBox<FixtureExplicitBindDog> $dogs
 */
function fixtureExplicitBindAcceptDogBox(FixtureExplicitBindBox $dogs): void
{
}

describe('Explicit @template-bind End-to-End Scenarios', function () {
    describe('1. Pre-call override vs first-arg inference (variadic, widening, refined)', function () {
        test('1a. widening override allows mixed int|string in variadic function', function () {
            /** @template-bind <int|string> */
            fixtureExplicitBindVariadicBox(1, 2, '3');

            expect(true)->toBeTrue();
        });

        test('1b. explicit scalar refinement rejects 0 for positive-int', function () {
            expect(function () {
                /** @template-bind <positive-int> */
                fixtureExplicitBindVariadicBox(1, 2, 0);
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('1c. pre-call check fails inside identity() before @var assignment', function () {
            expect(function () {
                /** @var int */
                $var =
                    /** @template-bind <int> */
                    fixtureExplicitBindIdentity('hello');
            })->toThrow(TypeError::class, 'fixtureExplicitBindIdentity()');
        });

        test('1d. @template-bind passes identity(), then @var rejects wrong return', function () {
            expect(function () {
                /** @var int */
                $var =
                    /** @template-bind <string> */
                    fixtureExplicitBindIdentity('hello');
            })->toThrow(TypeError::class, 'Variable $var');
        });
    });

    describe('2. Multi-template binding & template defaults', function () {
        test('2a. partial bind keeps default V = string', function () {
            /** @template-bind <int> */
            $pair = fixtureExplicitBindMakePair(1, 'ok');

            expect($pair)->toBe([1, 'ok']);
        });

        test('2b. partial bind enforces default V = string and explicit * opts into inference', function () {
            expect(function () {
                /** @template-bind <int> */
                fixtureExplicitBindMakePair(1, 999);
            })->toThrow(TypeError::class, 'string');

            /** @template-bind <int, *> */
            $inferred = fixtureExplicitBindMakePair(1, 999);

            expect($inferred)->toBe([1, 999]);
        });

        test('2c. full bind <string, int> rejects string for 2nd arg', function () {
            expect(function () {
                /** @template-bind <string, int> */
                fixtureExplicitBindMakePair('age', 'not-int');
            })->toThrow(TypeError::class, 'int');
        });
    });

    describe('3. Upper bound validation on @template-bind', function () {
        test('3a. rejects @template-bind violating upper bound (T of Animal given Car)', function () {
            expect(function () {
                /** @template-bind <FixtureExplicitBindCar> */
                fixtureExplicitBindPetHospital(new FixtureExplicitBindDog());
            })->toThrow(TypeError::class, 'does not satisfy upper bound');
        });

        test('3b. honors upper bound (T of Animal given Dog)', function () {
            /** @template-bind <FixtureExplicitBindDog> */
            $dog = fixtureExplicitBindPetHospital(new FixtureExplicitBindDog());

            expect($dog)->toBeInstanceOf(FixtureExplicitBindDog::class);
        });

        test('3c. rejects @template-bind <Cat> for T of Dog when native param is Animal', function () {
            expect(function () {
                /** @template-bind <FixtureExplicitBindCat> */
                fixtureExplicitBindDogHospital(new FixtureExplicitBindCat());
            })->toThrow(TypeError::class, 'does not satisfy upper bound');
        });
    });

    describe('4. Empty factory return-type propagation', function () {
        test('4a. propagates <Dog> to returned Box<Dog>', function () {
            $b =
                /** @template-bind <FixtureExplicitBindDog> */
                fixtureExplicitBindMakeBox();

            expect(TypePHP::getGenericType($b))->toBe(FixtureExplicitBindDog::class);

            $b->add(new FixtureExplicitBindDog('Buddy'));

            expect($b->all())->toHaveCount(1);
        });

        test('4b. factory-bound Box<Dog> rejects Car on add()', function () {
            $b =
                /** @template-bind <FixtureExplicitBindDog> */
                fixtureExplicitBindMakeBox();

            expect(fn () => $b->add(new FixtureExplicitBindCar()))
                ->toThrow(TypeError::class, FixtureExplicitBindDog::class)
            ;
        });

        test('4c. factory-bound Box<Cat> is rejected by acceptDogBox(Box<Dog>)', function () {
            expect(function () {
                fixtureExplicitBindAcceptDogBox(
                    /** @template-bind <FixtureExplicitBindCat> */
                    fixtureExplicitBindMakeBox()
                );
            })->toThrow(TypeError::class, FixtureExplicitBindDog::class);
        });

        test('4d. propagates inside arrow function and array literals', function () {
            $make = fn () =>
                /** @template-bind <FixtureExplicitBindDog> */
                fixtureExplicitBindMakeBox();

            $arr = [
                /** @template-bind <FixtureExplicitBindDog> */
                fixtureExplicitBindMakeBox(),
                /** @template-bind <FixtureExplicitBindCat> */
                fixtureExplicitBindMakeBox(),
            ];

            expect(TypePHP::getGenericType($make()))->toBe(FixtureExplicitBindDog::class)
                ->and(TypePHP::getGenericType($arr[0]))->toBe(FixtureExplicitBindDog::class)
                ->and(TypePHP::getGenericType($arr[1]))->toBe(FixtureExplicitBindCat::class)
            ;
        });
    });

    describe('5. Static calls, method calls, and chained class+method templates (E vs R)', function () {
        test('5a. static factory PairMap::empty() binds <string, Dog> on key', function () {
            $map =
                /** @template-bind <string, FixtureExplicitBindDog> */
                FixtureExplicitBindPairMap::empty();

            expect(fn () => $map->put(123, new FixtureExplicitBindDog()))
                ->toThrow(TypeError::class, 'string')
            ;
        });

        test('5b. static factory PairMap::empty() binds <string, Dog> on value', function () {
            $map =
                /** @template-bind <string, FixtureExplicitBindDog> */
                FixtureExplicitBindPairMap::empty();

            expect(fn () => $map->put('k', new FixtureExplicitBindCar()))
                ->toThrow(TypeError::class, FixtureExplicitBindDog::class)
            ;
        });

        test('5c. method template bind preserves class E = Dog while binding R = string', function () {
            /** @var FixtureExplicitBindBox<FixtureExplicitBindDog> */
            $dogs = new FixtureExplicitBindBox([new FixtureExplicitBindDog('Rex', 5)]);

            $names = $dogs->
                /** @template-bind <string> */
                map(fn (FixtureExplicitBindDog $d): string => $d->name);

            expect(TypePHP::getGenericType($dogs))->toBe(FixtureExplicitBindDog::class)
                ->and(TypePHP::getGenericType($names))->toBe('string')
                ->and($names->all())->toBe(['Rex'])
            ;

            $dogs->add(new FixtureExplicitBindDog('Buddy'));
            expect($dogs->all())->toHaveCount(2);
        });

        test('5d. chained filter()->map() preserves E = Dog and enforces R = positive-int', function () {
            /** @var FixtureExplicitBindBox<FixtureExplicitBindDog> */
            $dogs = new FixtureExplicitBindBox([new FixtureExplicitBindDog('Rex', 5)]);

            expect(function () use ($dogs) {
                $dogs
                    ->filter(fn (FixtureExplicitBindDog $d): bool => $d->age > 0)
                    ->
                    /** @template-bind <positive-int> */
                    map(fn (FixtureExplicitBindDog $d): int => -5)
                ;
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('5e. method template bind does not weaken class E = Dog on $dogs', function () {
            /** @var FixtureExplicitBindBox<FixtureExplicitBindDog> */
            $dogs = new FixtureExplicitBindBox([new FixtureExplicitBindDog('Rex', 5)]);

            $dogs->
                /** @template-bind <string> */
                map(fn (FixtureExplicitBindDog $d): string => $d->name);

            expect(fn () => $dogs->add(new FixtureExplicitBindCat()))
                ->toThrow(TypeError::class, FixtureExplicitBindDog::class)
            ;
        });
    });

    describe('6. Complex nested types inside @template-bind <...>', function () {
        test('6a. array shape rejects invalid nested field', function () {
            expect(function () {
                /** @template-bind <array{id: positive-int, name: non-empty-string}> */
                fixtureExplicitBindIdentity(['id' => -1, 'name' => 'Alice']);
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('6b. nested union list allows Dog|Cat', function () {
            /** @template-bind <list<FixtureExplicitBindDog|FixtureExplicitBindCat>> */
            $list = fixtureExplicitBindIdentity([new FixtureExplicitBindDog(), new FixtureExplicitBindCat()]);

            expect($list)->toHaveCount(2);
        });

        test('6c. nested union list rejects Car', function () {
            expect(function () {
                /** @template-bind <list<FixtureExplicitBindDog|FixtureExplicitBindCat>> */
                fixtureExplicitBindIdentity([new FixtureExplicitBindDog(), new FixtureExplicitBindCar()]);
            })->toThrow(TypeError::class);
        });

        test('6d. nested angle brackets Box<Box<int>> preserve inner generic type', function () {
            $nested =
                /** @template-bind <FixtureExplicitBindBox<int>> */
                fixtureExplicitBindMakeBox();

            $nested->add(new FixtureExplicitBindBox([1, 2, 3]));

            expect(TypePHP::getGenericType($nested))->toBe(FixtureExplicitBindBox::class . '<int>');
        });

        test('6e. nested Box<Box<int>> rejects Box<string> on add()', function () {
            $nested =
                /** @template-bind <FixtureExplicitBindBox<int>> */
                fixtureExplicitBindMakeBox();

            expect(fn () => $nested->add(new FixtureExplicitBindBox(['bad'])))
                ->toThrow(TypeError::class)
            ;
        });

        test('6f. callable signature inside @template-bind validates Closure return', function () {
            $fn =
                /** @template-bind <Closure(FixtureExplicitBindDog): positive-int> */
                fixtureExplicitBindIdentity(fn (FixtureExplicitBindDog $d): int => -1);

            expect(fn () => $fn(new FixtureExplicitBindDog()))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });
    });

    describe('7. Whitespace / docblock formatting & scope isolation', function () {
        test('7a. compact no-space /**@template-bind <int>*/ works', function () {
            expect(function () {
                /**@template-bind <int>*/
                fixtureExplicitBindVariadicBox('bad');
            })->toThrow(TypeError::class, 'int');
        });

        test('7b. multiline docblock with prose description + @template-bind works', function () {
            expect(function () {
                /**
                 * Explicit template bind with description
                 *
                 * @template-bind <int>
                 */
                fixtureExplicitBindVariadicBox('bad');
            })->toThrow(TypeError::class, 'int');
        });

        test('7c. no scope leakage after valid @template-bind call', function () {
            /** @template-bind <string> */
            fixtureExplicitBindIdentity('first');

            expect(fixtureExplicitBindIdentity(123))->toBe(123);
        });

        test('7d. no scope leakage after failing @template-bind call', function () {
            expect(function () {
                /** @template-bind <int> */
                fixtureExplicitBindIdentity('boom');
            })->toThrow(TypeError::class);

            expect(fixtureExplicitBindIdentity('after-error'))->toBe('after-error');
        });
    });
});
