<?php

declare(strict_types=1);

/**
 * @param array $data
 */
function testBareArrayUntypedParam($data): void
{
}

/**
 * @param array $data
 */
function testBareArrayMixedParam(mixed $data): void
{
}

/**
 * @param int $id
 * @param array $data
 */
function testBareArrayWithConstrainedParam(int $id, mixed $data): void
{
}

/**
 * @param ARRAY $data
 */
function testBareArrayUppercaseParam(mixed $data): void
{
}

/**
 * @return array
 */
function testBareArrayUntypedReturn(mixed $val)
{
    return $val;
}

/**
 * @return array
 */
function testBareArrayMixedReturn(mixed $val): mixed
{
    return $val;
}

/**
 * @return ARRAY
 */
function testBareArrayUppercaseReturn(mixed $val): mixed
{
    return $val;
}

/**
 * @template T
 *
 * @param T $input
 *
 * @return T
 */
function testBareArrayGenericReturn(mixed $input, mixed $output): mixed
{
    return $output;
}

/**
 * @param ($expectArray is true ? array : int) $val
 */
function testBareArrayConditionalParam(bool $expectArray, mixed $val): void
{
}

/**
 * @return ($asArray is true ? array : string)
 */
function testBareArrayConditionalReturn(bool $asArray, mixed $val): mixed
{
    return $val;
}

/**
 * @template T
 */
final class BareArrayBox
{
    /**
     * @param T $value
     */
    public function __construct(private mixed $value)
    {
    }

    /**
     * Cold path: hits ReturnChecker::evaluateReturn() on first call.
     *
     * @return T
     */
    public function getCold(mixed $override): mixed
    {
        return $override;
    }

    /**
     * Warm path: first valid call populates RuntimeTypeChecker::$genericReturnPlanCache,
     * second call hits the cached `$tName === 'array'` branch directly.
     *
     * @return T
     */
    public function getWarm(bool $useValid, mixed $override): mixed
    {
        return $useValid ? $this->value : $override;
    }
}

/**
 * @phpstan-type BareArrayAlias array
 */
final class BareArrayAliasHolder
{
    /**
     * @param BareArrayAlias $payload
     */
    public function accept(mixed $payload): void
    {
    }

    /**
     * @return BareArrayAlias
     */
    public function produce(mixed $val): mixed
    {
        return $val;
    }
}

/**
 * @method mixed acceptPayload(array $data)
 * @method array fetchPayload(mixed $val)
 */
final class BareArrayMagicCaller
{
    /**
     * @param array<int, mixed> $args
     */
    public function __call(string $name, array $args): mixed
    {
        return $args[0] ?? null;
    }
}

describe('Bare array PHPDoc Contract Enforcement', function () {
    describe('Parameter Contracts (@param array)', function () {
        test('accepts valid arrays (empty, list, associative)', function () {
            testBareArrayUntypedParam([]);
            testBareArrayUntypedParam([1, 2, 3]);
            testBareArrayUntypedParam(['a' => 1]);
            testBareArrayMixedParam(['k' => 'v']);
            testBareArrayWithConstrainedParam(1, ['ok' => true]);
            testBareArrayUppercaseParam([1]);

            expect(true)->toBeTrue();
        });

        test('throws TypeError when non-array is passed to untyped @param array', function () {
            expect(fn () => testBareArrayUntypedParam(123))
                ->toThrow(TypeError::class, 'Argument $data must be of type array')
            ;

            expect(fn () => testBareArrayUntypedParam('not-an-array'))
                ->toThrow(TypeError::class, 'Argument $data must be of type array')
            ;

            expect(fn () => testBareArrayUntypedParam(null))
                ->toThrow(TypeError::class, 'Argument $data must be of type array')
            ;
        });

        test('throws TypeError when non-array is passed to native mixed @param array', function () {
            expect(fn () => testBareArrayMixedParam(42))
                ->toThrow(TypeError::class, 'Argument $data must be of type array')
            ;
        });

        test('throws TypeError when bare array param is paired with another constrained param (cold and warm)', function () {
            testBareArrayWithConstrainedParam(1, ['valid']);

            expect(fn () => testBareArrayWithConstrainedParam(2, 'not-an-array'))
                ->toThrow(TypeError::class, 'Argument $data must be of type array')
            ;
        });

        test('throws TypeError for case-insensitive @param ARRAY', function () {
            expect(fn () => testBareArrayUppercaseParam(false))
                ->toThrow(TypeError::class, 'Argument $data must be of type ARRAY')
            ;
        });
    });

    describe('Return Contracts (@return array)', function () {
        test('accepts valid array returns', function () {
            expect(testBareArrayUntypedReturn([]))->toBe([]);
            expect(testBareArrayUntypedReturn(['a' => 1]))->toBe(['a' => 1]);
            expect(testBareArrayMixedReturn([1, 2]))->toBe([1, 2]);
            expect(testBareArrayUppercaseReturn([]))->toBe([]);
        });

        test('throws TypeError when untyped @return array returns a non-array (cold and warm)', function () {
            expect(fn () => testBareArrayUntypedReturn('nope'))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;

            // Second call verifies noReturnContractCache / simpleReturnPlanCache did not bypass validation
            expect(fn () => testBareArrayUntypedReturn(123))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;
        });

        test('throws TypeError when native mixed @return array returns a non-array', function () {
            expect(testBareArrayMixedReturn(['ok']))->toBe(['ok']);

            expect(fn () => testBareArrayMixedReturn(new stdClass()))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;
        });

        test('throws TypeError for case-insensitive @return ARRAY', function () {
            expect(fn () => testBareArrayUppercaseReturn('nope'))
                ->toThrow(TypeError::class, 'Return value must be of type ARRAY')
            ;
        });
    });

    describe('Generic Template Bound to array (T = array)', function () {
        test('throws TypeError on generic class @return T when T is array (cold ReturnChecker path)', function () {
            $box = new BareArrayBox(['key' => 'val']);

            expect(fn () => $box->getCold('not-an-array'))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;
        });

        test('throws TypeError on generic class @return T when T is array (warm genericReturnPlanCache path)', function () {
            $box = new BareArrayBox(['key' => 'val']);

            // Populates RuntimeTypeChecker::$genericReturnPlanCache
            expect($box->getWarm(true, null))->toBe(['key' => 'val']);

            // Hits cached `$tName === 'array'` fast path
            expect(fn () => $box->getWarm(false, 123))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;
        });

        test('throws TypeError on standalone generic function @return T when T is inferred as array', function () {
            expect(testBareArrayGenericReturn(['k' => 'v'], ['other' => 1]))->toBe(['other' => 1]);

            expect(fn () => testBareArrayGenericReturn(['k' => 'v'], 'not-an-array'))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;
        });
    });

    describe('Conditionals, Aliases, and Magic Methods Resolving to array', function () {
        test('throws TypeError when conditional @param resolves to bare array', function () {
            testBareArrayConditionalParam(true, ['ok']);
            testBareArrayConditionalParam(false, 10);

            expect(fn () => testBareArrayConditionalParam(true, 'not-an-array'))
                ->toThrow(TypeError::class, 'Argument $val must be of type array')
            ;
        });

        test('throws TypeError when conditional @return resolves to bare array', function () {
            expect(testBareArrayConditionalReturn(true, ['ok']))->toBe(['ok']);
            expect(testBareArrayConditionalReturn(false, 'ok'))->toBe('ok');

            expect(fn () => testBareArrayConditionalReturn(true, 999))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;
        });

        test('throws TypeError when type alias resolving to bare array is violated', function () {
            $holder = new BareArrayAliasHolder();
            $holder->accept(['ok' => 1]);
            expect($holder->produce(['ok' => 1]))->toBe(['ok' => 1]);

            expect(fn () => $holder->accept('not-an-array'))
                ->toThrow(TypeError::class, 'Argument $payload must be of type array')
            ;

            expect(fn () => $holder->produce(42))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;
        });

        test('throws TypeError when @method bare array param or return is violated', function () {
            $caller = new BareArrayMagicCaller();
            expect($caller->acceptPayload(['ok']))->toBe(['ok']);
            expect($caller->fetchPayload(['ok']))->toBe(['ok']);

            expect(fn () => $caller->acceptPayload(123))
                ->toThrow(TypeError::class, 'Argument $data must be of type array')
            ;

            expect(fn () => $caller->fetchPayload('not-an-array'))
                ->toThrow(TypeError::class, 'Return value must be of type array')
            ;
        });
    });
});
