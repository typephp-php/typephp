<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Boundaries;

use TypePHP\Exception\TypeError;

class ByRefParamOutAnimal
{
}

class ByRefParamOutDog extends ByRefParamOutAnimal
{
}

/**
 * @template-contravariant T
 */
final class ByRefParamOutConsumer
{
}

final class ByRefParamOutHolder
{
    /**
     * @var int
     */
    public int|string $count = 0;

    /**
     * @var int
     */
    public static int|string $total = 0;

    /**
     * @param-out string $x
     */
    public function overwriteInstance(mixed &$x): void
    {
        $x = 'boom';
    }

    /**
     * @param-out string $x
     */
    public static function overwriteStatic(mixed &$x): void
    {
        $x = 'boom';
    }
}

/**
 * @param-out string $x
 */
function byRefParamOutOverwriteWithString(mixed &$x): void
{
    $x = 'boom';
}

/**
 * @param-out int $x
 */
function byRefParamOutSetInt(mixed &$x): void
{
    $x = 42;
}

/**
 * @param-out int $x
 */
function byRefParamOutSetNegativeInt(mixed &$x): void
{
    $x = -1;
}

/**
 * @param-out positive-int $n
 */
function byRefParamOutSetPositive(int &$n): void
{
    $n = 5;
}

/**
 * @param-out list<string> $items
 */
function byRefParamOutConvertToStrings(array &$items): void
{
    $items = array_map('strval', $items);
}

/**
 * @template T
 *
 * @param T $newValue
 *
 * @param-out T $x
 */
function byRefParamOutOverwriteGeneric(mixed &$x, mixed $newValue): void
{
    $x = $newValue;
}

/**
 * @param ByRefParamOutConsumer<ByRefParamOutDog> &$consumer
 *
 * @param-out ByRefParamOutConsumer<ByRefParamOutDog> $consumer
 */
function byRefParamOutNarrowConsumerToDog(ByRefParamOutConsumer &$consumer): void
{
    /** @var ByRefParamOutConsumer<ByRefParamOutDog> $dogOnly */
    $dogOnly = new ByRefParamOutConsumer();
    $consumer = $dogOnly;
}

describe('By-Reference @param-out Caller Contract Enforcement', function () {
    describe('1. Direct Persistent @var Variables', function () {
        test('rejects @param-out string overwriting caller @var int variable', function () {
            /** @var int $a */
            $a = 1;

            expect(function () use (&$a) {
                byRefParamOutOverwriteWithString($a);
            })->toThrow(TypeError::class, 'int');
        });

        test('rejects @param-out list<string> overwriting caller @var list<int> variable', function () {
            /** @var list<int> $nums */
            $nums = [1, 2, 3];

            expect(function () use (&$nums) {
                byRefParamOutConvertToStrings($nums);
            })->toThrow(TypeError::class, 'int');
        });

        test('rejects wider @param-out int overwriting caller @var positive-int variable', function () {
            /** @var positive-int $pos */
            $pos = 1;

            expect(function () use (&$pos) {
                byRefParamOutSetNegativeInt($pos);
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('allows compatible subtype @param-out positive-int on caller @var int variable', function () {
            /** @var int $n */
            $n = 1;

            byRefParamOutSetPositive($n);

            expect($n)->toBe(5);
        });

        test('allows compatible narrowing @param-out int on caller @var int|null variable', function () {
            /** @var int|null $x */
            $x = null;

            byRefParamOutSetInt($x);

            expect($x)->toBe(42);
        });

        test('still allows @param-out to freely overwrite an unconstrained caller variable', function () {
            $untyped = 1;

            byRefParamOutOverwriteWithString($untyped);

            expect($untyped)->toBe('boom');
        });
    });

    describe('2. Named Arguments, Methods & Dynamic Closures', function () {
        test('rejects incompatible @param-out via named argument', function () {
            /** @var int $a */
            $a = 1;

            expect(function () use (&$a) {
                byRefParamOutOverwriteWithString(x: $a);
            })->toThrow(TypeError::class, 'int');
        });

        test('rejects incompatible @param-out on instance and static methods', function () {
            $holder = new ByRefParamOutHolder();
            /** @var int $a */
            $a = 1;

            expect(function () use ($holder, &$a) {
                $holder->overwriteInstance($a);
            })->toThrow(TypeError::class, 'int');

            /** @var int $b */
            $b = 1;

            expect(function () use (&$b) {
                ByRefParamOutHolder::overwriteStatic($b);
            })->toThrow(TypeError::class, 'int');
        });

        test('rejects incompatible @param-out through dynamic closure invocation', function () {
            $fn = /** @param-out string $x */ static function (mixed &$x): void {
                $x = 'boom';
            };

            /** @var int $a */
            $a = 1;

            expect(function () use ($fn, &$a) {
                $fn($a);
            })->toThrow(TypeError::class, 'int');
        });
    });

    describe('3. Reference Aliases, Array Slots & foreach By-Reference', function () {
        test('rejects incompatible @param-out through a variable reference alias', function () {
            /** @var int $a */
            $a = 1;
            $ref = &$a;

            expect(function () use (&$ref) {
                byRefParamOutOverwriteWithString($ref);
            })->toThrow(TypeError::class, 'int');
        });

        test('rejects incompatible @param-out on an array element slot $nums[0]', function () {
            /** @var list<int> $nums */
            $nums = [1, 2];

            expect(function () use (&$nums) {
                byRefParamOutOverwriteWithString($nums[0]);
            })->toThrow(TypeError::class, 'int');
        });

        test('rejects incompatible @param-out inside foreach ($nums as &$item)', function () {
            /** @var list<int> $nums */
            $nums = [1, 2];

            expect(function () use (&$nums) {
                foreach ($nums as &$item) {
                    byRefParamOutOverwriteWithString($item);
                }
            })->toThrow(TypeError::class, 'int');
        });
    });

    describe('4. Object & Static Property Contracts', function () {
        test('rejects incompatible @param-out on object and static properties', function () {
            $holder = new ByRefParamOutHolder();

            expect(function () use ($holder) {
                byRefParamOutOverwriteWithString($holder->count);
            })->toThrow(TypeError::class, 'int');

            expect(function () {
                byRefParamOutOverwriteWithString(ByRefParamOutHolder::$total);
            })->toThrow(TypeError::class, 'int');
        });

        test('allows compatible @param-out positive-int on object property @var int', function () {
            $holder = new ByRefParamOutHolder();

            byRefParamOutSetPositive($holder->count);

            expect($holder->count)->toBe(5);
        });
    });

    describe('5. Generic @param-out & Variance Interaction', function () {
        test('enforces caller @var against generic @param-out T inferred from sibling argument', function () {
            /** @var int $a */
            $a = 1;

            byRefParamOutOverwriteGeneric($a, 99);
            expect($a)->toBe(99);

            expect(function () use (&$a) {
                byRefParamOutOverwriteGeneric($a, 'nope');
            })->toThrow(TypeError::class, 'int');
        });

        test('rejects explicit @param-out Consumer<Dog> narrowing a caller @var Consumer<Animal>', function () {
            /** @var ByRefParamOutConsumer<ByRefParamOutAnimal> $animalConsumer */
            $animalConsumer = new ByRefParamOutConsumer();

            expect(function () use (&$animalConsumer) {
                byRefParamOutNarrowConsumerToDog($animalConsumer);
            })->toThrow(TypeError::class, ByRefParamOutAnimal::class);
        });

        test('allows explicit @param-out Consumer<Dog> when caller variable has no @var contract', function () {
            $consumer = new ByRefParamOutConsumer();

            byRefParamOutNarrowConsumerToDog($consumer);
            expect($consumer)->toBeInstanceOf(ByRefParamOutConsumer::class);
        });
    });
});
