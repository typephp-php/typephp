<?php

declare(strict_types=1);

use TypePHP\TypePHP;

function postCondSetOutValue(mixed &$out, mixed $value): bool
{
    $out = $value;

    return true;
}

function postCondSetOutAndReturnInt(mixed &$out, mixed $outVal, int $retVal): int
{
    $out = $outVal;

    return $retVal;
}

function postCondThrowBeforeOut(mixed &$out): int
{
    throw new RuntimeException('helper failed');
}

function postCondSetOutAndReturnString(mixed &$out, mixed $value): string
{
    $out = $value;

    return 'done';
}

function postCondThrowString(mixed &$out): string
{
    throw new RuntimeException('generator helper failed');
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 */
function testPostCondPopulateOutInReturn(mixed &$out): bool
{
    return postCondSetOutValue($out, 42);
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 */
function testPostCondCorruptOutInReturn(mixed &$out): bool
{
    $out = 10;

    return postCondSetOutValue($out, -5);
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 */
function testPostCondInlineAssignInReturn(mixed &$out, int $value): int
{
    return $out = $value;
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 *
 * @return positive-int
 */
function testPostCondBothParamOutAndReturn(mixed &$out, mixed $outVal, int $retVal): int
{
    return postCondSetOutAndReturnInt($out, $outVal, $retVal);
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 */
function testPostCondThrowInReturn(mixed &$out): int
{
    return postCondThrowBeforeOut($out);
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 *
 * @return Generator<int, int, mixed, string>
 */
function testPostCondGenPopulateInReturn(mixed &$out): Generator
{
    $out = 10;
    yield 1;
    $out = null;

    return postCondSetOutAndReturnString($out, 77);
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 *
 * @return Generator<int, int, mixed, string>
 */
function testPostCondGenCorruptInReturn(mixed &$out): Generator
{
    $out = 10;
    yield 1;

    return postCondSetOutAndReturnString($out, -3);
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 *
 * @return Generator<int, int, mixed, string>
 */
function testPostCondGenThrowInReturn(mixed &$out): Generator
{
    $out = 10;
    yield 1;
    $out = null;

    return postCondThrowString($out);
}
/**
 * @template T
 */
final class PostCondSelfOutBox
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }

    /**
     * @return T
     */
    public function getValue(): mixed
    {
        return $this->value;
    }

    private function readIntAndRewriteToString(): int
    {
        $old = $this->getValue();
        $this->value = 'migrated';

        return \is_int($old) ? $old : 0;
    }

    private function throwOnTransition(): string
    {
        throw new RuntimeException('transition failed');
    }

    /**
     * @phpstan-self-out self<string>
     */
    public function readOldThenTransition(): int
    {
        return $this->readIntAndRewriteToString();
    }

    /**
     * @phpstan-self-out self<string>
     */
    public function failDuringTransition(): string
    {
        return $this->throwOnTransition();
    }
}

describe('Return Expression Evaluation Order vs @param-out / @self-out', function () {
    describe('Non-generator @param-out post-conditions', function () {
        test('evaluates return expression before checking @param-out when return expression populates &$out', function () {
            $out = null;
            $result = testPostCondPopulateOutInReturn($out);

            expect($result)->toBeTrue();
            expect($out)->toBe(42);
        });

        test('catches @param-out violation when return expression mutates &$out from valid to invalid', function () {
            $out = null;

            expect(fn () => testPostCondCorruptOutInReturn($out))
                ->toThrow(TypeError::class, 'Argument &$out (param-out)')
            ;
        });

        test('evaluates inline assignment inside return expression before checking @param-out', function () {
            $out = null;
            expect(testPostCondInlineAssignInReturn($out, 25))->toBe(25);
            expect($out)->toBe(25);

            $out = 5;
            expect(fn () => testPostCondInlineAssignInReturn($out, -1))
                ->toThrow(TypeError::class, 'Argument &$out (param-out)')
            ;
        });

        test('enforces both @param-out and @return after evaluating return expression', function () {
            $out = null;
            expect(testPostCondBothParamOutAndReturn($out, 15, 99))->toBe(99);
            expect($out)->toBe(15);

            $out = null;
            expect(fn () => testPostCondBothParamOutAndReturn($out, 15, -1))
                ->toThrow(TypeError::class, 'Return value must be of type positive-int')
            ;
        });

        test('does not run @param-out check when return expression throws an exception', function () {
            $out = null;

            expect(fn () => testPostCondThrowInReturn($out))
                ->toThrow(RuntimeException::class, 'helper failed')
            ;
        });
    });

    describe('@self-out post-conditions', function () {
        test('evaluates return expression under pre-transition state before applying @self-out', function () {
            $box = new PostCondSelfOutBox(42);

            $old = $box->readOldThenTransition();

            expect($old)->toBe(42);
            expect(TypePHP::getGenericType($box))->toBe('string');
            expect($box->getValue())->toBe('migrated');
        });

        test('does not apply @self-out transition when return expression throws an exception', function () {
            $box = new PostCondSelfOutBox(42);

            expect(fn () => $box->failDuringTransition())
                ->toThrow(RuntimeException::class, 'transition failed')
            ;

            expect(TypePHP::getGenericType($box))->toBe('int');
            expect($box->getValue())->toBe(42);
        });
    });

    describe('Generator return expressions with @param-out', function () {
        test('evaluates generator return expression before checking @param-out', function () {
            $out = null;
            $gen = testPostCondGenPopulateInReturn($out);
            iterator_to_array($gen);

            expect($gen->getReturn())->toBe('done');
            expect($out)->toBe(77);
        });

        test('catches @param-out violation mutated inside generator return expression', function () {
            $out = null;
            $gen = testPostCondGenCorruptInReturn($out);

            expect(fn () => iterator_to_array($gen))
                ->toThrow(TypeError::class, 'Argument &$out (param-out)')
            ;
        });

        test('does not run @param-out check when generator return expression throws an exception', function () {
            $out = null;
            $gen = testPostCondGenThrowInReturn($out);

            expect(fn () => iterator_to_array($gen))
                ->toThrow(RuntimeException::class, 'generator helper failed')
            ;
        });
    });
});
