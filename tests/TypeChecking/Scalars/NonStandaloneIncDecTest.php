<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;

class IncDecCounter
{
    /**
     * @var positive-int
     */
    public int $count = 1;

    /**
     * @var int<1, 3>
     */
    public int $bounded = 3;

    /**
     * @var positive-int
     */
    public static int $staticCount = 1;
}

function incDecReturnCounterPostDec(IncDecCounter $counter): int
{
    return $counter->count--;
}

describe('Non-Standalone Post-Increment and Post-Decrement', function () {
    test('rejects non-standalone post-decrement violating @var positive-int on assignment', function () {
        /** @var positive-int $count */
        $count = 1;

        expect(function () use (&$count): int {
            $old = $count--;

            return $old;
        })->toThrow(TypePHPTypeError::class);
    });

    test('rejects non-standalone post-increment violating @var int<1, 3> on assignment', function () {
        /** @var int<1, 3> $count */
        $count = 3;

        expect(function () use (&$count): int {
            $old = $count++;

            return $old;
        })->toThrow(TypePHPTypeError::class);
    });

    test('preserves post-increment and post-decrement old return value when valid', function () {
        /** @var positive-int $count */
        $count = 2;

        $oldDec = $count--;
        expect($oldDec)->toBe(2)
            ->and($count)->toBe(1)
        ;

        $oldInc = $count++;
        expect($oldInc)->toBe(1)
            ->and($count)->toBe(2)
        ;
    });

    test('preserves post-decrement old return value inside an arrow function', function () {
        $counter = new IncDecCounter();
        $counter->count = 2;

        $fn = static fn (): int => $counter->count--;

        // RED: ArrowFunction marks expr as typephp_is_standalone = true, returning 1 instead of 2
        expect($fn())->toBe(2)
            ->and($counter->count)->toBe(1)
        ;
    });

    test('rejects non-standalone post-decrement on instance and static properties', function () {
        $counter = new IncDecCounter();
        $counter->count = 1;

        expect(function () use ($counter): int {
            $old = $counter->count--;

            return $old;
        })->toThrow(TypePHPTypeError::class);

        IncDecCounter::$staticCount = 1;

        expect(function (): int {
            $old = IncDecCounter::$staticCount--;

            return $old;
        })->toThrow(TypePHPTypeError::class);
    });

    test('evaluates impure receiver once and validates non-standalone property post-decrement', function () {
        $counter = new IncDecCounter();
        $counter->count = 2;
        $calls = 0;

        $getCounter = static function () use ($counter, &$calls): IncDecCounter {
            $calls++;

            return $counter;
        };

        $old = $getCounter()->count--;
        expect($calls)->toBe(1)
            ->and($old)->toBe(2)
            ->and($counter->count)->toBe(1)
        ;

        expect(static function () use ($getCounter): int {
            return $getCounter()->count--;
        })->toThrow(TypePHPTypeError::class);

        expect($calls)->toBe(2);
    });

    test('rejects post-decrement violation in return statement while preserving valid return value', function () {
        $validCounter = new IncDecCounter();
        $validCounter->count = 2;

        expect(incDecReturnCounterPostDec($validCounter))->toBe(2)
            ->and($validCounter->count)->toBe(1)
        ;

        $invalidCounter = new IncDecCounter();
        $invalidCounter->count = 1;

        expect(static fn (): int => incDecReturnCounterPostDec($invalidCounter))
            ->toThrow(TypePHPTypeError::class)
        ;
    });

    test('rejects post-increment and post-decrement violations in for-loop and while-loop expressions', function () {
        expect(function (): void {
            /** @var int<0, 2> $i */
            for ($i = 0; $i < 3; $i++) {
            }
        })->toThrow(TypePHPTypeError::class);

        expect(function (): void {
            /** @var positive-int $n */
            $n = 1;
            while ($n-- > 0) {
            }
        })->toThrow(TypePHPTypeError::class);
    });

    test('preserves operator precedence and validates post-increment in array index and arithmetic expressions', function () {
        /** @var int<0, 1> $idx */
        $idx = 0;
        $items = ['first', 'second'];

        $picked = $items[$idx++];
        expect($picked)->toBe('first')
            ->and($idx)->toBe(1)
        ;

        expect(function () use (&$idx, $items): string {
            return $items[$idx++];
        })->toThrow(TypePHPTypeError::class);

        /** @var int<1, 5> $n */
        $n = 2;
        $calc = $n++ * 10;
        expect($calc)->toBe(20)
            ->and($n)->toBe(3)
        ;
    });

    test('rejects non-standalone post-decrement violating array shape field contract', function () {
        /** @var array{count: positive-int} $state */
        $state = ['count' => 2];

        $old = $state['count']--;
        expect($old)->toBe(2)
            ->and($state['count'])->toBe(1)
        ;

        expect(function () use (&$state): int {
            $nextOld = $state['count']--;

            return $nextOld;
        })->toThrow(TypePHPTypeError::class);
    });
});
