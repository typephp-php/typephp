<?php

declare(strict_types=1);

/**
 * @template K
 * @template V
 *
 * @implements IteratorAggregate<K, V>
 */
final class UnionIterableMapFixture implements IteratorAggregate
{
    /**
     * @param array<int|string, mixed> $entries
     */
    public function __construct(private array $entries)
    {
    }

    /**
     * @return Traversable<K, V>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->entries);
    }
}

/**
 * @template E
 *
 * @param iterable<E>|Closure():iterable<E> $source
 */
function testUnionIterableOrClosureParamPreservesAggregate(iterable|Closure $source): bool
{
    return $source instanceof IteratorAggregate;
}

/**
 * @template K
 * @template V
 *
 * @param iterable<array{0: K, 1: V}>|UnionIterableMapFixture<K, V>|Closure():iterable<array{0: K, 1: V}> $data
 */
function testUnionPairsOrMapParamPreservesMap(iterable|Closure $data): bool
{
    return $data instanceof UnionIterableMapFixture;
}

/**
 * @return iterable<array{0: string, 1: int}>|UnionIterableMapFixture<string, string>
 */
function testReturnUnionPairsOrMap(mixed $val): iterable
{
    return $val;
}

/**
 * @return ?iterable<int>
 */
function testReturnNullableIterable(mixed $val): ?iterable
{
    return $val;
}

/**
 * @return ?Traversable<string, int>
 */
function testReturnNullableTraversable(mixed $val): ?Traversable
{
    return $val;
}

/**
 * @return ?Iterator<int>
 */
function testReturnNullableIterator(mixed $val): ?Iterator
{
    return $val;
}

/**
 * @return ?Generator<string, int>
 */
function testReturnNullableGenerator(mixed $val): ?Generator
{
    return $val;
}

/**
 * @return iterable<int>|null
 */
function testReturnUnionNullIterable(mixed $val): ?iterable
{
    return $val;
}

/**
 * @return iterable<string, int>|false
 */
function testReturnUnionFalseIterable(mixed $val): iterable|false
{
    return $val;
}

/**
 * @return Traversable<int>|string
 */
function testReturnUnionStringTraversable(mixed $val): Traversable|string
{
    return $val;
}

/**
 * @return Generator<int>|array<int>
 */
function testReturnUnionGeneratorOrArray(mixed $val): Generator|array
{
    return $val;
}

/**
 * @return ($asIterable is true ? iterable<int> : string)
 */
function testReturnConditionalIterable(bool $asIterable, mixed $val): iterable|string
{
    return $val;
}

/**
 * @template T
 */
final class GenericIterableReturnBox
{
    /**
     * @param T $seed
     */
    public function __construct(public mixed $seed)
    {
    }

    /**
     * @return iterable<T>
     */
    public function stream(mixed $val): iterable
    {
        return $val;
    }

    /**
     * @return ?iterable<T>
     */
    public function streamNullable(mixed $val): ?iterable
    {
        return $val;
    }
}

/**
 * @phpstan-type NullableIntStream ?iterable<int>
 */
final class AliasIterableReturnHolder
{
    /**
     * @return NullableIntStream
     */
    public function stream(mixed $val): ?iterable
    {
        return $val;
    }
}

/**
 * @method ?iterable<int> streamNumbers(mixed $val)
 */
final class MagicIterableReturnCaller
{
    /**
     * @param array<int, mixed> $args
     */
    public function __call(string $name, array $args): mixed
    {
        return $args[0] ?? null;
    }
}

describe('Nullable and Union Iterable / Generator Return Wrapping', function () {
    describe('Nullable Iterable Returns (?iterable, ?Traversable, ?Iterator, ?Generator)', function () {
        test('accepts null and valid iterables while lazily validating invalid Traversable values on @return ?iterable<int> (cold and warm)', function () {
            expect(testReturnNullableIterable(null))->toBeNull();
            expect(testReturnNullableIterable([1, 2]))->toBe([1, 2]);
            expect(iterator_to_array(testReturnNullableIterable(new ArrayIterator([1, 2]))))->toBe([1, 2]);

            expect(fn () => testReturnNullableIterable(['bad']))
                ->toThrow(TypeError::class, 'must be of type int')
            ;

            $wrapped = testReturnNullableIterable(new ArrayIterator([1, 'bad']));
            expect(fn () => iterator_to_array($wrapped))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });

        test('lazily validates keys and values on @return ?Traversable<string, int> and @return ?Iterator<int>', function () {
            expect(testReturnNullableTraversable(null))->toBeNull();
            expect(iterator_to_array(testReturnNullableTraversable(new ArrayIterator(['a' => 1]))))->toBe(['a' => 1]);

            $badKey = testReturnNullableTraversable(new ArrayIterator([0 => 1]));
            expect(fn () => iterator_to_array($badKey))
                ->toThrow(TypeError::class, 'Return iterator key must be of type string')
            ;

            $badVal = testReturnNullableTraversable(new ArrayIterator(['a' => 'nope']));
            expect(fn () => iterator_to_array($badVal))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;

            expect(testReturnNullableIterator(null))->toBeNull();
            $badIter = testReturnNullableIterator(new ArrayIterator(['nope']));
            expect(fn () => iterator_to_array($badIter))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });

        test('lazily validates yielded keys and values on @return ?Generator<string, int>', function () {
            expect(testReturnNullableGenerator(null))->toBeNull();

            $validGen = (static function (): Generator {
                yield 'ok' => 42;
            })();
            expect(iterator_to_array(testReturnNullableGenerator($validGen)))->toBe(['ok' => 42]);

            $badKeyGen = (static function (): Generator {
                yield 0 => 42;
            })();
            $wrappedBadKey = testReturnNullableGenerator($badKeyGen);
            expect(fn () => iterator_to_array($wrappedBadKey))
                ->toThrow(TypeError::class, 'Return iterator key must be of type string')
            ;

            $badValGen = (static function (): Generator {
                yield 'ok' => 'nope';
            })();
            $wrappedBadVal = testReturnNullableGenerator($badValGen);
            expect(fn () => iterator_to_array($wrappedBadVal))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });
    });

    describe('Union Iterable Returns (|null, |false, |string, |array)', function () {
        test('lazily validates Traversable on @return iterable<int>|null (cold and warm)', function () {
            expect(testReturnUnionNullIterable(null))->toBeNull();
            expect(iterator_to_array(testReturnUnionNullIterable(new ArrayIterator([10, 20]))))->toBe([10, 20]);

            $wrapped = testReturnUnionNullIterable(new ArrayIterator(['bad']));
            expect(fn () => iterator_to_array($wrapped))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });

        test('lazily validates keys and values on @return iterable<string, int>|false', function () {
            expect(testReturnUnionFalseIterable(false))->toBeFalse();
            expect(iterator_to_array(testReturnUnionFalseIterable(new ArrayIterator(['k' => 1]))))->toBe(['k' => 1]);

            $badKey = testReturnUnionFalseIterable(new ArrayIterator([0 => 1]));
            expect(fn () => iterator_to_array($badKey))
                ->toThrow(TypeError::class, 'Return iterator key must be of type string')
            ;

            $badVal = testReturnUnionFalseIterable(new ArrayIterator(['k' => 'bad']));
            expect(fn () => iterator_to_array($badVal))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });

        test('lazily validates Traversable on @return Traversable<int>|string and Generator on @return Generator<int>|array<int>', function () {
            expect(testReturnUnionStringTraversable('fallback'))->toBe('fallback');
            expect(iterator_to_array(testReturnUnionStringTraversable(new ArrayIterator([1, 2]))))->toBe([1, 2]);

            $badTrav = testReturnUnionStringTraversable(new ArrayIterator(['bad']));
            expect(fn () => iterator_to_array($badTrav))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;

            expect(testReturnUnionGeneratorOrArray([1, 2]))->toBe([1, 2]);
            $badGen = (static function (): Generator {
                yield 'bad';
            })();
            $wrappedGen = testReturnUnionGeneratorOrArray($badGen);
            expect(fn () => iterator_to_array($wrappedGen))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });

        test('does not wrap IteratorAggregate or matching Traversable class branches in union parameters or returns', function () {
            /** @var UnionIterableMapFixture<string, string> $map */
            $map = new UnionIterableMapFixture(['k' => 'value_0']);

            expect(testUnionIterableOrClosureParamPreservesAggregate($map))->toBeTrue();
            expect(testUnionPairsOrMapParamPreservesMap($map))->toBeTrue();

            $returnedMap = testReturnUnionPairsOrMap($map);
            expect($returnedMap)->toBe($map);
            expect(iterator_to_array($returnedMap))->toBe(['k' => 'value_0']);

            $badPairs = testReturnUnionPairsOrMap(new ArrayIterator([['k', 'not-an-int']]));
            expect(fn () => iterator_to_array($badPairs))
                ->toThrow(TypeError::class, "Return iterator value['1'] must be of type int")
            ;
        });
    });

    describe('Generic, Conditional, Alias, and Magic @method Iterable Returns', function () {
        test('lazily validates @return iterable<T> and @return ?iterable<T> on generic class instances', function () {
            $box = new GenericIterableReturnBox(1);

            expect(iterator_to_array($box->stream(new ArrayIterator([1, 2]))))->toBe([1, 2]);
            expect($box->streamNullable(null))->toBeNull();
            expect(iterator_to_array($box->streamNullable(new ArrayIterator([3, 4]))))->toBe([3, 4]);

            $badStream = $box->stream(new ArrayIterator(['not-an-int']));
            expect(fn () => iterator_to_array($badStream))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;

            $badNullableStream = $box->streamNullable(new ArrayIterator(['not-an-int']));
            expect(fn () => iterator_to_array($badNullableStream))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });

        test('lazily validates conditional return resolving to iterable<int>', function () {
            expect(testReturnConditionalIterable(false, 'text'))->toBe('text');
            expect(iterator_to_array(testReturnConditionalIterable(true, new ArrayIterator([1, 2]))))->toBe([1, 2]);

            $badCond = testReturnConditionalIterable(true, new ArrayIterator(['not-an-int']));
            expect(fn () => iterator_to_array($badCond))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });

        test('lazily validates type alias resolving to ?iterable<int>', function () {
            $holder = new AliasIterableReturnHolder();
            expect($holder->stream(null))->toBeNull();
            expect(iterator_to_array($holder->stream(new ArrayIterator([1, 2]))))->toBe([1, 2]);

            $badAlias = $holder->stream(new ArrayIterator(['not-an-int']));
            expect(fn () => iterator_to_array($badAlias))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });

        test('lazily validates magic @method returning ?iterable<int>', function () {
            $caller = new MagicIterableReturnCaller();
            expect($caller->streamNumbers(null))->toBeNull();
            expect(iterator_to_array($caller->streamNumbers(new ArrayIterator([1, 2]))))->toBe([1, 2]);

            $badMagic = $caller->streamNumbers(new ArrayIterator(['not-an-int']));
            expect(fn () => iterator_to_array($badMagic))
                ->toThrow(TypeError::class, 'Return iterator value must be of type int')
            ;
        });
    });
});
