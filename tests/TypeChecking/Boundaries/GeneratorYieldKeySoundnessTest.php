<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Boundaries;

use ArrayIterator;
use Generator;
use IteratorAggregate;
use Traversable;
use TypePHP\Exception\TypeError;

/**
 * @return Generator<0, string>
 */
function genKeySoundLiteralZeroYieldsTwice(): Generator
{
    yield 'first';
    yield 'second';
}

/**
 * @return Generator<int<0, 0>, string>
 */
function genKeySoundZeroRangeYieldsTwice(): Generator
{
    yield 'first';
    yield 'second';
}

/**
 * @return Generator<int<0, 1>, string>
 */
function genKeySoundBoundedRangeYieldsThreeTimes(): Generator
{
    yield 'first';
    yield 'second';
    yield 'third';
}

/**
 * @return Generator<0|1, string>
 */
function genKeySoundLiteralUnionYieldsThreeTimes(): Generator
{
    yield 'first';
    yield 'second';
    yield 'third';
}

/**
 * @return Generator<falsy, string>
 */
function genKeySoundFalsyYieldsTwice(): Generator
{
    yield 'first';
    yield 'second';
}

/**
 * @return Generator<int<0, 5>, string>
 */
function genKeySoundJumpThenAutoIncrementOutOfBounds(string $val): Generator
{
    yield 5 => 'at-bound';
    yield $val;
}

/**
 * @return Generator<positive-int, string>
 */
function genKeySoundPositiveIntValidAutoIncrementAfterExplicit(): Generator
{
    yield 1 => 'first';
    yield 'second';
}

/**
 * @return Generator<string, string>
 */
function genKeySoundStringKeyWithOmittedKey(): Generator
{
    yield 'hello';
}

/**
 * @return Generator<int, string>
 */
function genKeySoundIntKeyWithExplicitNull(): Generator
{
    yield null => 'hello';
}

/**
 * @return Generator<string, string>
 */
function genKeySoundStringKeyWithExplicitNull(): Generator
{
    yield null => 'hello';
}

/**
 * @return Generator<array-key, string>
 */
function genKeySoundArrayKeyWithExplicitNull(): Generator
{
    yield null => 'hello';
}

/**
 * @return Generator<string|null, string>
 */
function genKeySoundNullableUnionKeyAllowsNull(): Generator
{
    yield null => 'ok';
    yield 'k' => 'ok2';
}

/**
 * @return Generator<?int, string>
 */
function genKeySoundNullableIntKeyAllowsNullAndInt(): Generator
{
    yield null => 'null-ok';
    yield 'auto-zero';
}

/**
 * @return Generator<non-negative-int, string>
 */
function genKeySoundNonNegativeIntValid(): Generator
{
    yield 'a';
    yield 'b';
    yield 10 => 'c';
    yield 'd';
}

/**
 * @return Generator<int<0, max>, string>
 */
function genKeySoundZeroToMaxValid(): Generator
{
    yield 'a';
    yield 'b';
}

/**
 * @param iterable<string, string> $items
 */
function genKeySoundConsumeStringKeyIterable(iterable $items): void
{
    foreach ($items as $k => $v) {
    }
}

/**
 * @param iterable<array-key, string> $items
 */
function genKeySoundConsumeArrayKeyIterable(iterable $items): void
{
    foreach ($items as $k => $v) {
    }
}

/**
 * @param iterable<int|string, string> $items
 */
function genKeySoundConsumeIntOrStringIterable(iterable $items): void
{
    foreach ($items as $k => $v) {
    }
}

/**
 * @param Traversable<string|null, string> $items
 */
function genKeySoundConsumeNullableStringKeyTraversable(Traversable $items): void
{
    foreach ($items as $k => $v) {
    }
}

/**
 * @param iterable<string> $items
 */
function genKeySoundConsumeValueOnlyIterable(iterable $items): void
{
    foreach ($items as $k => $v) {
    }
}

/**
 * @implements IteratorAggregate<mixed, string>
 */
class GenKeySoundNullKeyAggregate implements IteratorAggregate
{
    public function getIterator(): Traversable
    {
        yield null => 'hello';
    }
}

interface GenKeySoundContractInterface
{
    /**
     * @return Generator<positive-int, string>
     */
    public function produce(): Generator;
}

class GenKeySoundInheritedProducer implements GenKeySoundContractInterface
{
    public function produce(): Generator
    {
        yield 'omitted-zero';
    }
}

describe('Generator Yield Key Elimination & Runtime Key Soundness', function () {
    describe('1. Compile-Time Elimination of Omitted Yield Keys', function () {
        test('rejects second omitted key (1) for Generator<0, string>', function () {
            expect(fn () => iterator_to_array(genKeySoundLiteralZeroYieldsTwice()))
                ->toThrow(TypeError::class, 'literal 0')
            ;
        });

        test('rejects second omitted key (1) for Generator<int<0, 0>, string>', function () {
            expect(fn () => iterator_to_array(genKeySoundZeroRangeYieldsTwice()))
                ->toThrow(TypeError::class, '<= 0')
            ;
        });

        test('rejects third omitted key (2) for Generator<int<0, 1>, string>', function () {
            expect(fn () => iterator_to_array(genKeySoundBoundedRangeYieldsThreeTimes()))
                ->toThrow(TypeError::class, '<= 1')
            ;
        });

        test('rejects third omitted key (2) for Generator<0|1, string>', function () {
            expect(fn () => iterator_to_array(genKeySoundLiteralUnionYieldsThreeTimes()))
                ->toThrow(TypeError::class, '(0 | 1)')
            ;
        });

        test('rejects second omitted key (1) for Generator<falsy, string>', function () {
            expect(fn () => iterator_to_array(genKeySoundFalsyYieldsTwice()))
                ->toThrow(TypeError::class, 'falsy')
            ;
        });

        test('tracks auto-incremented key after explicit int key (yield 5 => ...; yield $val -> 6 > 5)', function () {
            expect(fn () => iterator_to_array(genKeySoundJumpThenAutoIncrementOutOfBounds('boom')))
                ->toThrow(TypeError::class, '<= 5')
            ;
        });

        test('allows Generator<positive-int, string> when explicit 1 is followed by omitted key 2', function () {
            expect(iterator_to_array(genKeySoundPositiveIntValidAutoIncrementAfterExplicit()))
                ->toBe([1 => 'first', 2 => 'second'])
            ;
        });

        test('continues allowing multiple omitted keys for non-negative-int and int<0, max>', function () {
            expect(iterator_to_array(genKeySoundNonNegativeIntValid()))
                ->toBe([0 => 'a', 1 => 'b', 10 => 'c', 11 => 'd'])
                ->and(iterator_to_array(genKeySoundZeroToMaxValid()))
                ->toBe([0 => 'a', 1 => 'b'])
            ;
        });
    });

    describe('2. Runtime Omitted Key Validation (Not Masked as null)', function () {
        test('throws TypeError when Generator<string, string> yields with an omitted int key (0)', function () {
            expect(fn () => iterator_to_array(genKeySoundStringKeyWithOmittedKey()))
                ->toThrow(TypeError::class, 'string')
            ;
        });

        test('throws TypeError when annotated closure Generator<string, string> yields with an omitted int key (0)', function () {
            /**
             * @return Generator<string, string>
             */
            $genFn = function (): Generator {
                yield 'hello';
            };

            expect(fn () => iterator_to_array($genFn()))
                ->toThrow(TypeError::class, 'string')
            ;
        });

        test('throws TypeError when interface-inherited Generator<positive-int, string> yields omitted key (0)', function () {
            $producer = new GenKeySoundInheritedProducer();

            expect(fn () => iterator_to_array($producer->produce()))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });
    });

    describe('3. Explicit null Key Validation Across GeneratorChecker, IterableWrapper & IteratorProxy', function () {
        test('throws TypeError when Generator<int, string> explicitly yields null key', function () {
            expect(fn () => iterator_to_array(genKeySoundIntKeyWithExplicitNull()))
                ->toThrow(TypeError::class, 'int')
            ;
        });

        test('throws TypeError when Generator<string, string> explicitly yields null key', function () {
            expect(fn () => iterator_to_array(genKeySoundStringKeyWithExplicitNull()))
                ->toThrow(TypeError::class, 'string')
            ;
        });

        test('throws TypeError when Generator<array-key, string> explicitly yields null key', function () {
            expect(fn () => iterator_to_array(genKeySoundArrayKeyWithExplicitNull()))
                ->toThrow(TypeError::class, 'array-key')
            ;
        });

        test('throws TypeError when unannotated Generator yielding null key is passed to iterable<string, string>', function () {
            $unannotated = (static function (): Generator {
                yield null => 'hello';
            })();

            expect(fn () => genKeySoundConsumeStringKeyIterable($unannotated))
                ->toThrow(TypeError::class, 'string')
            ;
        });

        test('throws TypeError when unannotated Generator yielding null key is passed to iterable<array-key, string>', function () {
            $unannotated = (static function (): Generator {
                yield null => 'hello';
            })();

            expect(fn () => genKeySoundConsumeArrayKeyIterable($unannotated))
                ->toThrow(TypeError::class, 'array-key')
            ;
        });

        test('throws TypeError when unannotated Generator yielding null key is passed to iterable<int|string, string>', function () {
            $unannotated = (static function (): Generator {
                yield null => 'hello';
            })();

            expect(fn () => genKeySoundConsumeIntOrStringIterable($unannotated))
                ->toThrow(TypeError::class, '(int | string)')
            ;
        });

        test('throws TypeError when IteratorAggregate yielding null key is passed to iterable<string, string> (IteratorProxy)', function () {
            expect(fn () => genKeySoundConsumeStringKeyIterable(new GenKeySoundNullKeyAggregate()))
                ->toThrow(TypeError::class, 'string')
            ;
        });

        test('allows explicit null keys when key contract permits null (string|null, ?int, value-only iterable)', function () {
            $res1 = [];
            foreach (genKeySoundNullableUnionKeyAllowsNull() as $k => $v) {
                $res1[] = [$k, $v];
            }

            $res2 = [];
            foreach (genKeySoundNullableIntKeyAllowsNullAndInt() as $k => $v) {
                $res2[] = [$k, $v];
            }

            genKeySoundConsumeNullableStringKeyTraversable(new GenKeySoundNullKeyAggregate());
            genKeySoundConsumeValueOnlyIterable(new GenKeySoundNullKeyAggregate());
            genKeySoundConsumeStringKeyIterable(new ArrayIterator(['a' => 'ok']));

            expect($res1)->toBe([[null, 'ok'], ['k', 'ok2']])
                ->and($res2)->toBe([[null, 'null-ok'], [0, 'auto-zero']])
            ;
        });
    });
});
