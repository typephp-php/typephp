<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\CallablesAndIterators;

use Generator;
use RuntimeException;
use TypePHP\Exception\TypeError;

function gyfThrowValue(): string
{
    throw new RuntimeException('boom during yield value evaluation');
}

/**
 * @return Generator<positive-int, string>
 */
function gyfYieldFromDoesNotAdvanceOuterKey(): Generator
{
    yield from [10 => 'ten'];
    yield 'zero';
}

/**
 * @return Generator<positive-int, string>
 */
function gyfYieldFromPreservesOuterKeyCounter(): Generator
{
    yield 5 => 'five';
    yield from [10 => 'ten'];
    yield 'six';
}

function gyfInnerReturningGenerator(): Generator
{
    yield 1 => 'alpha';
    yield 2 => 'beta';

    return 'inner-summary';
}

/**
 * @return Generator<positive-int, non-empty-string, mixed, non-empty-string>
 */
function gyfOuterCapturingYieldFromReturn(): Generator
{
    $summary = yield from gyfInnerReturningGenerator();

    return $summary;
}

/**
 * @return Generator<positive-int, non-empty-string, mixed, non-empty-string>
 */
function gyfProxyReturningGenerator(): Generator
{
    return gyfInnerReturningGenerator();
}

function gyfInnerReceivingSend(): Generator
{
    $first = yield 1 => 'ready';
    $second = yield 2 => 'got:' . (string) $first;

    return 'final:' . (string) $second;
}

/**
 * @return Generator<positive-int, non-empty-string, positive-int, non-empty-string>
 */
function gyfOuterForwardingSend(): Generator
{
    return yield from gyfInnerReceivingSend();
}

/**
 * @return Generator<positive-int, non-empty-string, positive-int, non-empty-string>
 */
function gyfProxyForwardingSend(): Generator
{
    return gyfInnerReceivingSend();
}

function gyfInnerCatchingThrowAndYielding(): Generator
{
    try {
        yield 1 => 'before';
    } catch (RuntimeException $e) {
        yield 2 => 'caught:' . $e->getMessage();
    }

    return 'recovered';
}

/**
 * @return Generator<positive-int, non-empty-string, mixed, non-empty-string>
 */
function gyfOuterForwardingThrow(): Generator
{
    return yield from gyfInnerCatchingThrowAndYielding();
}

function gyfInnerCatchingThrowAndReturning(): Generator
{
    try {
        yield 1 => 'before';
    } catch (RuntimeException $e) {
        return 'returned:' . $e->getMessage();
    }

    return 'normal';
}

/**
 * @return Generator<positive-int, non-empty-string, mixed, non-empty-string>
 */
function gyfOuterForwardingThrowToReturn(): Generator
{
    return yield from gyfInnerCatchingThrowAndReturning();
}

/**
 * @return Generator<positive-int, string>
 */
function gyfOmittedKeyAfterThrowingYieldValue(): Generator
{
    try {
        yield gyfThrowValue();
    } catch (RuntimeException) {
    }

    yield 'actually-key-zero';
}

/**
 * @return Generator<positive-int, string>
 */
function gyfOmittedKeyAfterThrowingKeyedYieldValue(): Generator
{
    try {
        yield 5 => gyfThrowValue();
    } catch (RuntimeException) {
    }

    yield 'actually-key-zero';
}

describe('Generator yield from Delegation & Key Tracking', function () {
    describe('1. Zend VM Auto-Increment Key Semantics Across yield from (Regression)', function () {
        test('yield from does not advance outer generator auto-increment counter (subsequent omitted yield is key 0)', function () {
            expect(fn () => iterator_to_array(gyfYieldFromDoesNotAdvanceOuterKey()))
                ->toThrow(TypeError::class, 'Return iterator key must be of type positive-int, zero int (0) given')
            ;
        });

        test('subsequent omitted yield after explicit key 5 and yield from [10 => ...] uses key 6', function () {
            $pairs = [];
            foreach (gyfYieldFromPreservesOuterKeyCounter() as $k => $v) {
                $pairs[] = [$k, $v];
            }

            expect($pairs)->toBe([
                [5, 'five'],
                [10, 'ten'],
                [6, 'six'],
            ]);
        });
    });

    describe('2. yield from & Wrapped Generator Return Value Preservation (getReturn)', function () {
        test('preserves inner generator return value from `$res = yield from inner()`', function () {
            $gen = gyfOuterCapturingYieldFromReturn();
            $items = iterator_to_array($gen);

            expect($items)->toBe([1 => 'alpha', 2 => 'beta']);
            expect($gen->getReturn())->toBe('inner-summary');
        });

        test('preserves getReturn() on a wrapped Generator returned from a non-generator function', function () {
            $gen = gyfProxyReturningGenerator();
            $items = iterator_to_array($gen);

            expect($items)->toBe([1 => 'alpha', 2 => 'beta']);
            expect($gen->getReturn())->toBe('inner-summary');
        });
    });

    describe('3. Bidirectional send() Forwarding & TSend Enforcement', function () {
        test('forwards valid send() values through yield from and preserves return value', function () {
            $gen = gyfOuterForwardingSend();

            expect($gen->current())->toBe('ready');
            expect($gen->send(42))->toBe('got:42');
            $gen->send(99);

            expect($gen->valid())->toBeFalse();
            expect($gen->getReturn())->toBe('final:99');
        });

        test('enforces outer TSend contract when send() is called during yield from', function () {
            $gen = gyfOuterForwardingSend();
            expect($gen->current())->toBe('ready');

            expect(fn () => $gen->send(-5))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });

        test('forwards valid send() and enforces TSend on wrapped returned Generator', function () {
            $gen = gyfProxyForwardingSend();

            expect($gen->current())->toBe('ready');
            expect($gen->send(7))->toBe('got:7');

            expect(fn () => $gen->send(0))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });
    });

    describe('4. Exception Forwarding via Generator::throw() Across yield from', function () {
        test('forwards throw() into delegated generator that catches and yields', function () {
            $gen = gyfOuterForwardingThrow();

            expect($gen->current())->toBe('before');
            expect($gen->throw(new RuntimeException('oops')))->toBe('caught:oops');
            expect($gen->key())->toBe(2);

            $gen->next();
            expect($gen->valid())->toBeFalse();
            expect($gen->getReturn())->toBe('recovered');
        });

        test('forwards throw() into delegated generator that catches and returns', function () {
            $gen = gyfOuterForwardingThrowToReturn();

            expect($gen->current())->toBe('before');
            $gen->throw(new RuntimeException('bail'));

            expect($gen->valid())->toBeFalse();
            expect($gen->getReturn())->toBe('returned:bail');
        });
    });

    describe('5. Exception-Safe $__typephpGenKey Tracking', function () {
        test('does not advance $__typephpGenKey when omitted-key yield value throws before yielding', function () {
            expect(fn () => iterator_to_array(gyfOmittedKeyAfterThrowingYieldValue()))
                ->toThrow(TypeError::class, 'Return iterator key must be of type positive-int, zero int (0) given')
            ;
        });

        test('does not advance $__typephpGenKey when keyed yield value throws before yielding', function () {
            expect(fn () => iterator_to_array(gyfOmittedKeyAfterThrowingKeyedYieldValue()))
                ->toThrow(TypeError::class, 'Return iterator key must be of type positive-int, zero int (0) given')
            ;
        });
    });
});
