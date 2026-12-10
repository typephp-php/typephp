<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Generics;

use TypePHP\Exception\TypeError;

abstract class OcGtaAnimal
{
    public function __construct(public string $name)
    {
    }
}

final class OcGtaDog extends OcGtaAnimal
{
}

final class OcGtaCar
{
}

/**
 * @phpstan-type ProviderPair<TFirst, TSecond = TFirst> array{first: TFirst, second: TSecond}
 */
final class OcGtaProvider
{
}

/**
 * @phpstan-type ClassLabel non-empty-string
 */
final class OcGtaHostService
{
    /**
     * @return \Closure(array{label: non-empty-string, items: array{0: positive-int, 1: positive-int}}): int
     */
    public function makeNestedClosure(): \Closure
    {
        /**
         * @phpstan-type Pair<TFirst, TSecond = TFirst> array{0: TFirst, 1: TSecond}
         */
        $outer = function (): \Closure {
            /**
             * @param array{label: ClassLabel, items: Pair<positive-int>} $payload
             *
             * @return positive-int
             */
            return function (array $payload): int {
                return $payload['items'][0] + $payload['items'][1];
            };
        };

        return $outer();
    }
}

describe('Outer Closure GenericTypeAlias Embedding', function () {
    describe('1. Basic & Defaulted Generic Aliases in Nested Closures', function () {
        test('propagates single-template generic alias from outer closure to nested closure', function () {
            /**
             * @phpstan-type Box<T> array{value: T}
             */
            $outer = function (): \Closure {
                /**
                 * @param Box<positive-int> $box
                 *
                 * @return Box<positive-int>
                 */
                return function (array $box): array {
                    return $box;
                };
            };

            $inner = $outer();

            expect($inner(['value' => 42]))->toBe(['value' => 42]);
            expect(fn () => $inner(['value' => -5]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });

        test('propagates multi-template generic alias with default parameter referencing earlier template', function () {
            /**
             * @phpstan-type Pair<TFirst, TSecond = TFirst> array{0: TFirst, 1: TSecond}
             */
            $outer = function (): \Closure {
                /**
                 * @param Pair<positive-int> $samePair
                 * @param Pair<non-empty-string, positive-int> $labeledPair
                 *
                 * @return Pair<positive-int>
                 */
                return function (array $samePair, array $labeledPair): array {
                    return [$samePair[0], $labeledPair[1]];
                };
            };

            $inner = $outer();

            expect($inner([10, 20], ['score', 99]))->toBe([10, 99]);

            expect(fn () => $inner([10, -2], ['score', 99]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;

            expect(fn () => $inner([10, 20], ['', 99]))
                ->toThrow(TypeError::class, 'must be of type non-empty-string')
            ;
        });

        test('propagates outer generic alias into a nested closure with a single-line docblock', function () {
            /**
             * @phpstan-type Pair<TFirst, TSecond = TFirst> array{0: TFirst, 1: TSecond}
             */
            $outer = function (): \Closure {
                /** @param Pair<positive-int> $pair */
                return function (array $pair): int {
                    return $pair[0] + $pair[1];
                };
            };

            $inner = $outer();

            expect($inner([3, 4]))->toBe(7);
            expect(fn () => $inner([3, -4]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });
    });

    describe('2. Arrow Functions, Multi-Level Nesting & Composed Generic Aliases', function () {
        test('propagates outer generic alias into a nested arrow function', function () {
            /**
             * @phpstan-type ApiResult<T> array{ok: true, data: T}|array{ok: false, error: non-empty-string}
             */
            $outer = function (): \Closure {
                /**
                 * @param ApiResult<positive-int> $result
                 */
                return fn (array $result): bool => $result['ok'];
            };

            $inner = $outer();

            expect($inner(['ok' => true, 'data' => 42]))->toBeTrue();
            expect($inner(['ok' => false, 'error' => 'Rate limited']))->toBeFalse();

            expect(fn () => $inner(['ok' => true, 'data' => 0]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });

        test('propagates outer generic alias through an unannotated middle closure (3-level nesting)', function () {
            /**
             * @phpstan-type Pair<TFirst, TSecond = TFirst> array{0: TFirst, 1: TSecond}
             */
            $grandparent = function (): \Closure {
                $parent = function (): \Closure {
                    /**
                     * @param Pair<positive-int> $pair
                     */
                    return function (array $pair): int {
                        return $pair[0] + $pair[1];
                    };
                };

                return $parent();
            };

            $child = $grandparent();

            expect($child([5, 10]))->toBe(15);
            expect(fn () => $child(['bad', 10]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });

        test('propagates composed outer generic aliases referencing sibling generic aliases', function () {
            /**
             * @phpstan-type Pair<TFirst, TSecond = TFirst> array{0: TFirst, 1: TSecond}
             * @phpstan-type LabeledPair<T> array{label: non-empty-string, pair: Pair<T>}
             */
            $outer = function (): \Closure {
                /**
                 * @param LabeledPair<positive-int> $item
                 */
                return function (array $item): string {
                    return $item['label'];
                };
            };

            $inner = $outer();

            expect($inner(['label' => 'ok', 'pair' => [1, 2]]))->toBe('ok');
            expect(fn () => $inner(['label' => '', 'pair' => [1, 2]]))
                ->toThrow(TypeError::class, 'must be of type non-empty-string')
            ;
            expect(fn () => $inner(['label' => 'ok', 'pair' => [1, -2]]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });
    });

    describe('3. Bounded Generic Aliases (of) on Outer Closures', function () {
        test('enforces valid and invalid concrete bounds on outer closure generic alias inside nested closure', function () {
            /**
             * @psalm-type AnimalSlot<T of OcGtaAnimal> array{resident: T}
             */
            $outer = function (): array {
                /**
                 * @param AnimalSlot<OcGtaDog> $slot
                 */
                $validHandler = function (array $slot): string {
                    return $slot['resident']->name;
                };

                /**
                 * @param AnimalSlot<OcGtaCar> $slot
                 */
                $invalidHandler = function (array $slot): bool {
                    return true;
                };

                return [$validHandler, $invalidHandler];
            };

            [$validHandler, $invalidHandler] = $outer();

            expect($validHandler(['resident' => new OcGtaDog('Buddy')]))->toBe('Buddy');
            expect(fn () => $validHandler(['resident' => new OcGtaCar()]))
                ->toThrow(TypeError::class, 'must be of type ' . OcGtaDog::class)
            ;

            expect(fn () => $invalidHandler(['resident' => new OcGtaCar()]))
                ->toThrow(TypeError::class, 'Generic type argument ' . OcGtaCar::class . ' does not satisfy upper bound ' . OcGtaAnimal::class . ' of template T in AnimalSlot')
            ;
        });

        test('enforces outer closure generic alias bound when nested closure passes its own @template U', function () {
            /**
             * @psalm-type AnimalSlot<T of OcGtaAnimal> array{resident: T}
             */
            $outer = function (): \Closure {
                /**
                 * @template U
                 *
                 * @param AnimalSlot<U> $slot
                 *
                 * @return U
                 */
                return function (array $slot): mixed {
                    return $slot['resident'];
                };
            };

            $inner = $outer();

            $dog = new OcGtaDog('Rex');
            expect($inner(['resident' => $dog]))->toBe($dog);

            expect(fn () => $inner(['resident' => new OcGtaCar()]))
                ->toThrow(TypeError::class, 'Generic type argument ' . OcGtaCar::class . ' does not satisfy upper bound ' . OcGtaAnimal::class . ' of template T in AnimalSlot')
            ;
        });
    });

    describe('4. Imported Generic Aliases, Shadowing & Class-Method Scope', function () {
        test('propagates generic alias imported with `as` on outer closure into nested closure', function () {
            /**
             * @phpstan-import-type ProviderPair from OcGtaProvider as LocalPair
             */
            $outer = function (): \Closure {
                /**
                 * @param LocalPair<positive-int> $pair
                 */
                return function (array $pair): int {
                    return $pair['first'] + $pair['second'];
                };
            };

            $inner = $outer();

            expect($inner(['first' => 4, 'second' => 6]))->toBe(10);
            expect(fn () => $inner(['first' => 4, 'second' => -6]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });

        test('allows nested closure to shadow an outer closure generic alias using @psalm-type', function () {
            /**
             * @phpstan-type Box<T> array{outer: T}
             */
            $outer = function (): \Closure {
                /**
                 * @psalm-type Box<T> array{inner: T}
                 *
                 * @param Box<positive-int> $box
                 */
                return function (array $box): int {
                    return $box['inner'];
                };
            };

            $inner = $outer();

            expect($inner(['inner' => 7]))->toBe(7);
            expect(fn () => $inner(['outer' => 7]))
                ->toThrow(TypeError::class, "is missing required key 'inner'")
            ;
        });

        test('combines outer closure generic alias with enclosing class aliases inside a class method', function () {
            $host = new OcGtaHostService();
            $inner = $host->makeNestedClosure();

            expect($inner(['label' => 'scores', 'items' => [10, 20]]))->toBe(30);
            expect(fn () => $inner(['label' => '', 'items' => [10, 20]]))
                ->toThrow(TypeError::class, 'must be of type non-empty-string')
            ;
            expect(fn () => $inner(['label' => 'scores', 'items' => [10, -1]]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });
    });
});
