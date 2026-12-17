<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

class FixtureBindAnimal
{
}

class FixtureBindDog extends FixtureBindAnimal
{
}

class FixtureBindCat extends FixtureBindAnimal
{
}

class FixtureBindCar
{
}

/**
 * @template T
 *
 * @param T ...$items
 *
 * @return list<T>
 */
function fixtureBindAdd(mixed ...$items): array
{
    return $items;
}

/**
 * @template K
 * @template V
 *
 * @param K $key
 * @param V $value
 *
 * @return array{0: K, 1: V}
 */
function fixtureBindPair(mixed $key, mixed $value): array
{
    return [$key, $value];
}

/**
 * @template T of FixtureBindAnimal
 *
 * @param T ...$items
 *
 * @return list<T>
 */
function fixtureBindAdoptAnimals(mixed ...$items): array
{
    return $items;
}

/**
 * @template T
 *
 * @return T
 */
function fixtureBindReturnOnly(mixed $raw): mixed
{
    return $raw;
}

/**
 * @template T
 */
class FixtureBindBox
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
    }

    /**
     * @template E
     *
     * @param E ...$items
     *
     * @return self<E>
     */
    public static function ofVariadic(mixed ...$items): self
    {
        return new self($items);
    }

    /**
     * @template E
     *
     * @return self<E>
     */
    public static function emptyTyped(): self
    {
        return new self([]);
    }

    /**
     * @template R
     *
     * @param Closure(T): R $transform
     *
     * @return self<R>
     */
    public function map(Closure $transform): self
    {
        $mapped = [];
        foreach ($this->items as $item) {
            $mapped[] = $transform($item);
        }

        return new self($mapped);
    }
}

function fixtureBindEchoInt(): int
{
    /**
     * @template T
     *
     * @param T $val
     *
     * @return T
     */
    $identity = static fn (mixed $val): mixed => $val;

    return $identity(123);
}

function fixtureBindAcceptAnything(mixed $v): mixed
{
    return $v;
}

function fixtureBindReturnExplicitString(): mixed
{
    /** @template-bind <string> */
    return fixtureBindAdd('a', 2);
}

/**
 * @typephp-ignore
 */
function fixtureBindIgnoredCaller(): void
{
    /** @template-bind <string> */
    fixtureBindAdd(1, 2, 3, '4');
}

/**
 * @template T
 *
 * @param T $target
 * @param T $replacement
 */
function fixtureBindSwapInPlace(mixed &$target, mixed $replacement): void
{
    $target = $replacement;
}

/**
 * @template T of FixtureBindAnimal
 *
 * @param class-string<T> $className
 *
 * @return T
 */
function fixtureBindInstantiate(string $className): FixtureBindAnimal
{
    return new $className();
}

/**
 * @template T of FixtureBindAnimal
 * @template U of T
 *
 * @param T $base
 * @param U $sub
 *
 * @return array{0: T, 1: U}
 */
function fixtureBindHierarchyPair(FixtureBindAnimal $base, FixtureBindAnimal $sub): array
{
    return [$base, $sub];
}

/**
 * @template T of FixtureBindAnimal
 *
 * @return T
 */
function fixtureBindRecursiveReturnAnimal(bool $recurse, FixtureBindAnimal $toReturn): FixtureBindAnimal
{
    if ($recurse) {
        /** @template-bind <FixtureBindCat> */
        fixtureBindRecursiveReturnAnimal(false, new FixtureBindCat());
    }

    return $toReturn;
}

function fixtureBindThrowRuntime(): never
{
    throw new RuntimeException('boom');
}

/**
 * @template T
 *
 * @param T $val
 *
 * @return T
 */
function fixtureBindThrowsInBody(mixed $val): mixed
{
    throw new RuntimeException('body boom');
}

/**
 * @phpstan-type BindPayload array{id: positive-int, tag: non-empty-string}
 */
class FixtureBindAliasCaller
{
    /**
     * @return list<BindPayload>
     */
    public function valid(): array
    {
        /** @template-bind <BindPayload> */
        return fixtureBindAdd(['id' => 1, 'tag' => 'ok']);
    }

    /**
     * @return list<mixed>
     */
    public function invalid(): array
    {
        /** @template-bind <BindPayload> */
        return fixtureBindAdd(['id' => 0, 'tag' => 'ok']);
    }

    /**
     * @return list<self>
     */
    public function selfBound(mixed $item): array
    {
        /** @template-bind <self> */
        return fixtureBindAdd($item);
    }
}

/**
 * @template T
 */
class FixtureBindOuterGeneric
{
    /**
     * @param T $seed
     */
    public function __construct(public mixed $seed)
    {
    }

    /**
     * @return list<T>
     */
    public function wrapWith(mixed $other): array
    {
        /** @template-bind <T> */
        return fixtureBindAdd($this->seed, $other);
    }
}

describe('Explicit Call-Site Generic Binding (@template-bind <...>)', function () {
    test('forces template binding on variadic standalone function calls without inference or widening', function () {
        /** @template-bind <string> */
        $validStrings = fixtureBindAdd('Hello', 'World');
        expect($validStrings)->toBe(['Hello', 'World']);

        expect(function () {
            /** @template-bind <string> */
            fixtureBindAdd(1, 2, 3, '4');
        })->toThrow(TypeError::class, 'Argument $items[0] (template T = string) must be of type string');

        /** @template-bind <int|string> */
        $mixed = fixtureBindAdd(1, 2, 3, '4');
        expect($mixed)->toBe([1, 2, 3, '4']);

        expect(function () {
            /** @template-bind <int|string> */
            fixtureBindAdd(1, '2', true);
        })->toThrow(TypeError::class, '(int | string)');
    });

    test('locks bounded templates against implicit widening and enforces upper bounds on @template-bind', function () {
        /** @template-bind <FixtureBindDog> */
        $dogs = fixtureBindAdoptAnimals(new FixtureBindDog());
        expect(\count($dogs))->toBe(1);

        expect(function () {
            /** @template-bind <FixtureBindDog> */
            fixtureBindAdoptAnimals(new FixtureBindDog(), new FixtureBindCat());
        })->toThrow(TypeError::class, FixtureBindDog::class);

        /** @template-bind <FixtureBindDog|FixtureBindCat> */
        $pets = fixtureBindAdoptAnimals(new FixtureBindDog(), new FixtureBindCat());
        expect(\count($pets))->toBe(2);

        expect(function () {
            /** @template-bind <FixtureBindCar> */
            fixtureBindAdoptAnimals(new FixtureBindDog());
        })->toThrow(TypeError::class, 'does not satisfy upper bound');
    });

    test('binds multiple sequential templates, complex shapes, wildcards, and multi-line tags', function () {
        /** @template-bind <array-key, int> */
        $p1 = fixtureBindPair('age', 30);
        expect($p1)->toBe(['age', 30]);

        /** @template-bind <string, positive-int> */
        $p2 = fixtureBindPair('score', 10);
        expect($p2)->toBe(['score', 10]);

        expect(function () {
            /** @template-bind <string, positive-int> */
            fixtureBindPair('score', 0);
        })->toThrow(TypeError::class, 'positive-int');

        expect(function () {
            /** @template-bind <*, positive-int> */
            fixtureBindPair('ok', 0);
        })->toThrow(TypeError::class, 'positive-int');

        /** @template-bind <array{id: positive-int, name: non-empty-string}> user payload */
        $shaped = fixtureBindAdd(['id' => 1, 'name' => 'Alice']);
        expect($shaped)->toBe([['id' => 1, 'name' => 'Alice']]);

        expect(function () {
            /**
             * @template-bind <
             *     array{
             *         id: positive-int,
             *         name: non-empty-string
             *     }
             * >
             */
            fixtureBindAdd(['id' => -1, 'name' => 'Alice']);
        })->toThrow(TypeError::class, "['id'] must be of type positive-int");
    });

    test('supports static methods, instance methods without clobbering class templates, and zero-param return-only functions', function () {
        /** @template-bind <string> */
        $box = FixtureBindBox::ofVariadic('a', 'b');
        expect(TypePHP::getGenericType($box))->toBe('string');

        expect(function () {
            /** @template-bind <string> */
            FixtureBindBox::ofVariadic(1, 'b');
        })->toThrow(TypeError::class, 'Argument $items[0] (template E = string) must be of type string');

        /** @template-bind <int> */
        $emptyIntBox = FixtureBindBox::emptyTyped();
        expect(TypePHP::getGenericType($emptyIntBox))->toBe('int');

        /** @template-bind <positive-int> */
        $val = fixtureBindReturnOnly(42);
        expect($val)->toBe(42);

        expect(function () {
            /** @template-bind <positive-int> */
            fixtureBindReturnOnly(-5);
        })->toThrow(TypeError::class, 'positive-int');

        /** @var FixtureBindBox<int> $nums */
        $nums = new FixtureBindBox([1, 2]);
        /** @template-bind <non-empty-string> */
        $mapped = $nums->map(fn ($n) => "n={$n}");
        expect($mapped->items)->toBe(['n=1', 'n=2'])
            ->and(TypePHP::getGenericType($mapped))->toBe('non-empty-string')
            ->and(TypePHP::getGenericType($nums))->toBe('int')
        ;

        expect(function () use ($nums) {
            /** @template-bind <non-empty-string> */
            $nums->map(fn ($n) => '');
        })->toThrow(TypeError::class, 'non-empty-string');
    });

    test('supports return, Arg, ArrayItem, generic closures, nested calls in args, and @typephp-ignore', function () {
        expect(fn () => fixtureBindReturnExplicitString())
            ->toThrow(TypeError::class, 'Argument $items[1] (template T = string) must be of type string')
        ;

        $fromArg = fixtureBindAcceptAnything(
            /** @template-bind <int> */
            fixtureBindAdd(1, 2)
        );
        expect($fromArg)->toBe([1, 2]);

        expect(function () {
            fixtureBindAcceptAnything(
                /** @template-bind <string> */
                fixtureBindAdd(1, 2)
            );
        })->toThrow(TypeError::class, 'Argument $items[0] (template T = string) must be of type string');

        $fromArr = [
            /** @template-bind <int> */
            fixtureBindAdd(10, 20),
        ];
        expect($fromArr)->toBe([[10, 20]]);

        /**
         * @template T
         *
         * @param T ...$items
         *
         * @return list<T>
         */
        $closureAdd = static fn (mixed ...$items): array => $items;

        expect(function () use ($closureAdd) {
            /** @template-bind <string> */
            $closureAdd(1, '2');
        })->toThrow(TypeError::class, 'Argument $items[0] (template T = string) must be of type string');

        expect(function () {
            /** @template-bind <string> */
            fixtureBindAdd(fixtureBindEchoInt(), 2);
        })->toThrow(TypeError::class, 'Argument $items[0] (template T = string) must be of type string, int (123) given');

        fixtureBindIgnoredCaller();
    });

    test('handles nested @template-bind calls, chained receivers, and recursive stack restoration', function () {
        /** @template-bind <list<int>> */
        $nested = fixtureBindAdd(
            /** @template-bind <int> */
            fixtureBindAdd(1, 2),
            /** @template-bind <int> */
            fixtureBindAdd(3, 4)
        );
        expect($nested)->toBe([[1, 2], [3, 4]]);

        expect(function () {
            /** @template-bind <list<string>> */
            fixtureBindAdd(
                /** @template-bind <int> */
                fixtureBindAdd(1, 2)
            );
        })->toThrow(TypeError::class, 'must be of type string');

        /** @template-bind <non-empty-string> */
        $chained = FixtureBindBox::ofVariadic(1, 2)->map(fn ($n) => "item-{$n}");
        expect($chained->items)->toBe(['item-1', 'item-2'])
            ->and(TypePHP::getGenericType($chained))->toBe('non-empty-string')
        ;

        /** @template-bind <FixtureBindDog> */
        $outerDog = fixtureBindRecursiveReturnAnimal(true, new FixtureBindDog());
        expect($outerDog)->toBeInstanceOf(FixtureBindDog::class);

        expect(function () {
            /** @template-bind <FixtureBindDog> */
            fixtureBindRecursiveReturnAnimal(true, new FixtureBindCat());
        })->toThrow(TypeError::class, FixtureBindDog::class);
    });

    test('cleans up pending binds on exceptions and across repeated zero-param calls', function () {
        expect(function () {
            /** @template-bind <string> */
            fixtureBindAdd(fixtureBindThrowRuntime(), 'ok');
        })->toThrow(RuntimeException::class, 'boom');

        expect(fixtureBindAdd(1, 2))->toBe([1, 2]);

        expect(function () {
            /** @template-bind <string> */
            fixtureBindThrowsInBody('ok');
        })->toThrow(RuntimeException::class, 'body boom');

        expect(fixtureBindAdd(1, 2))->toBe([1, 2]);

        // Unannotated call first, then @template-bind call, then unannotated call again
        $untypedFirst = FixtureBindBox::emptyTyped();
        expect(TypePHP::getGenericType($untypedFirst))->toBe('mixed');

        /** @template-bind <positive-int> */
        $typedSecond = FixtureBindBox::emptyTyped();
        expect(TypePHP::getGenericType($typedSecond))->toBe('positive-int');

        $untypedThird = FixtureBindBox::emptyTyped();
        expect(TypePHP::getGenericType($untypedThird))->toBe('mixed');
    });

    test('supports by-reference arguments, named arguments, nullsafe calls, match arms, and zero-param generic closures', function () {
        $slot = 'hello';
        /** @template-bind <string> */
        fixtureBindSwapInPlace($slot, 'world');
        expect($slot)->toBe('world');

        expect(function () use (&$slot) {
            /** @template-bind <string> */
            fixtureBindSwapInPlace($slot, 123);
        })->toThrow(TypeError::class, 'must be of type string');
        expect($slot)->toBe('world');

        /** @template-bind <string, positive-int> */
        $named = fixtureBindPair(value: 7, key: 'rank');
        expect($named)->toBe(['rank', 7]);

        expect(function () {
            /** @template-bind <string, positive-int> */
            fixtureBindPair(value: 0, key: 'rank');
        })->toThrow(TypeError::class, 'positive-int');

        /** @var FixtureBindBox<int>|null $nullBox */
        $nullBox = null;
        /** @template-bind <non-empty-string> */
        $nullRes = $nullBox?->map(fixtureBindThrowRuntime());
        expect($nullRes)->toBeNull();
        // Ensure the skipped nullsafe call did not leak its pending bind
        expect(fixtureBindAdd(1, 2))->toBe([1, 2]);

        /** @var FixtureBindBox<int>|null $presentBox */
        $presentBox = new FixtureBindBox([10]);
        /** @template-bind <non-empty-string> */
        $nonNullRes = $presentBox?->map(fn ($n) => "v={$n}");
        expect($nonNullRes)->toBeInstanceOf(FixtureBindBox::class)
            ->and(TypePHP::getGenericType($nonNullRes))->toBe('non-empty-string')
        ;

        $fromMatch = match (1) {
            /** @template-bind <string> */
            1 => fixtureBindAdd('x', 'y'),
            default => [],
        };
        expect($fromMatch)->toBe(['x', 'y']);

        expect(function () {
            match (1) {
                /** @template-bind <string> */
                1 => fixtureBindAdd(1, 2),
                default => [],
            };
        })->toThrow(TypeError::class, 'Argument $items[0] (template T = string) must be of type string');

        /**
         * @template T
         *
         * @return T
         */
        $zeroParamClosure = static fn (): mixed => 42;

        /** @template-bind <positive-int> */
        expect($zeroParamClosure())->toBe(42);

        expect(function () use ($zeroParamClosure) {
            /** @template-bind <string> */
            $zeroParamClosure();
        })->toThrow(TypeError::class, 'must be of type string');
    });

    test('resolves call-site aliases, self, outer class templates, class-string<T>, partial binds, and cross-referenced bounds', function () {
        $aliasCaller = new FixtureBindAliasCaller();
        expect($aliasCaller->valid())->toBe([['id' => 1, 'tag' => 'ok']]);
        expect(fn () => $aliasCaller->invalid())->toThrow(TypeError::class, "['id'] must be of type positive-int");

        expect($aliasCaller->selfBound($aliasCaller))->toBe([$aliasCaller]);
        expect(fn () => $aliasCaller->selfBound(new stdClass()))->toThrow(TypeError::class, FixtureBindAliasCaller::class);

        /**
         * @phpstan-type ClosureBindId positive-int
         */
        $withClosureAlias = static function (mixed $v): array {
            /** @template-bind <ClosureBindId> */
            return fixtureBindAdd($v);
        };
        expect($withClosureAlias(5))->toBe([5]);
        expect(fn () => $withClosureAlias(0))->toThrow(TypeError::class, 'positive-int');

        $outerStr = new FixtureBindOuterGeneric('hello');
        expect($outerStr->wrapWith('world'))->toBe(['hello', 'world']);
        expect(fn () => $outerStr->wrapWith(999))->toThrow(TypeError::class, 'template T = string');

        $outerInt = new FixtureBindOuterGeneric(10);
        expect($outerInt->wrapWith(20))->toBe([10, 20]);
        expect(fn () => $outerInt->wrapWith('bad'))->toThrow(TypeError::class, 'template T = int');

        /** @template-bind <FixtureBindDog> */
        $instantiated = fixtureBindInstantiate(FixtureBindDog::class);
        expect($instantiated)->toBeInstanceOf(FixtureBindDog::class);

        expect(function () {
            /** @template-bind <FixtureBindDog> */
            fixtureBindInstantiate(FixtureBindCat::class);
        })->toThrow(TypeError::class, 'class-string of ' . FixtureBindDog::class);

        expect(function () {
            /** @template-bind <FixtureBindCar> */
            fixtureBindInstantiate(FixtureBindDog::class);
        })->toThrow(TypeError::class, 'does not satisfy upper bound');

        // Partial bind (1st template locked, 2nd template inferred)
        /** @template-bind <non-empty-string> */
        $partial = fixtureBindPair('ok', 123);
        expect($partial)->toBe(['ok', 123]);

        expect(function () {
            /** @template-bind <non-empty-string> */
            fixtureBindPair('', 123);
        })->toThrow(TypeError::class, 'non-empty-string');

        // Cross-referenced bounds (@template T of Animal, @template U of T)
        /** @template-bind <FixtureBindAnimal, FixtureBindDog> */
        $hierOk = fixtureBindHierarchyPair(new FixtureBindAnimal(), new FixtureBindDog());
        expect(\count($hierOk))->toBe(2);

        expect(function () {
            /** @template-bind <FixtureBindDog, FixtureBindCat> */
            fixtureBindHierarchyPair(new FixtureBindDog(), new FixtureBindCat());
        })->toThrow(TypeError::class, 'does not satisfy upper bound');

        expect(function () {
            /** @template-bind <*, FixtureBindCat> */
            fixtureBindHierarchyPair(new FixtureBindDog(), new FixtureBindCat());
        })->toThrow(TypeError::class, FixtureBindDog::class);
    });

    test('supports combined @var + @template-bind, prefixed tag priority, and report mode', function () {
        /**
         * @var list<positive-int> $combined
         *
         * @template-bind <positive-int>
         */
        $combined = fixtureBindAdd(1, 2, 3);
        expect($combined)->toBe([1, 2, 3]);

        expect(function () {
            /**
             * @template-bind <int>
             *
             * @psalm-template-bind <string>
             *
             * @phpstan-template-bind <positive-int>
             */
            fixtureBindAdd(0);
        })->toThrow(TypeError::class, 'positive-int');

        Config::set(['on_violation' => 'report']);

        try {
            TypePHP::clearViolations();

            /** @template-bind <string> */
            $reported = fixtureBindAdd(1, 2);
            expect($reported)->toBe([1, 2]);

            /** @template-bind <FixtureBindCar> */
            fixtureBindAdoptAnimals(new FixtureBindDog());

            expect(\count(TypePHP::getViolations()))->toBeGreaterThanOrEqual(2);
        } finally {
            Config::reset();
        }
    });
});
