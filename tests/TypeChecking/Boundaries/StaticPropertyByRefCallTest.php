<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Boundaries;

use TypePHP\Exception\TypeError;

class StaticPropByRefFixture
{
    /**
     * @var positive-int
     */
    public static int $count = 10;

    /**
     * @var list<positive-int>
     */
    public static array $items = [10, 20];

    /**
     * @var int
     */
    public static int $replaceCount = 0;

    /**
     * @var ?positive-int
     */
    public static ?int $uninitValid;

    /**
     * @var ?positive-int
     */
    public static ?int $uninitInvalid;

    /**
     * @var positive-int
     */
    private static int $secret = 5;

    public static function reset(): void
    {
        self::$count = 10;
        self::$items = [10, 20];
        self::$replaceCount = 0;
        self::$secret = 5;
    }

    public static function mutateSecretViaUserFunc(): int
    {
        staticPropByRefAddTen(self::$secret);

        return self::$secret;
    }
}

class StaticPropByRefInvalidFixture
{
    /**
     * @var positive-int
     */
    public static int $badInMethod = -5;

    /**
     * @var positive-int
     */
    public static int $badInStaticCall = -5;

    /**
     * @var positive-int
     */
    public static int $badInNew = -5;

    /**
     * @var positive-int
     */
    public static int $badInFunc = -5;
}

class StaticPropByRefService
{
    public function __construct(public int $received = 0)
    {
    }

    public function mutateRef(int &$target): void
    {
        $target += 5;
    }

    public function consume(int $val): int
    {
        return $val;
    }

    public static function consumeStatic(int $val): int
    {
        return $val;
    }
}

/**
 * @param positive-int &$target
 */
function staticPropByRefAddTen(int &$target): void
{
    $target += 10;
}

/**
 * @param positive-int &$target
 */
function staticPropByRefCorruptPositive(int &$target): void
{
    $target = -99;
}

function staticPropByRefSetInt(?int &$target, int $val): void
{
    $target = $val;
}

function staticPropByRefConsumeInt(?int $val): ?int
{
    return $val;
}

describe('Static Property Passed to By-Reference Functions and Callables', function () {
    beforeEach(function () {
        StaticPropByRefFixture::reset();
    });

    test('allows passing a static property to a user-defined by-reference function', function () {
        staticPropByRefAddTen(StaticPropByRefFixture::$count);

        expect(StaticPropByRefFixture::$count)->toBe(20);
    });

    test('catches contract violation instead of crashing when user-defined by-ref function breaks static property param contract', function () {
        expect(fn () => staticPropByRefCorruptPositive(StaticPropByRefFixture::$count))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('allows passing a static property to a dynamic closure/callable taking by-reference', function () {
        $closure = static function (int &$n): void {
            $n *= 3;
        };

        $closure(StaticPropByRefFixture::$count);

        expect(StaticPropByRefFixture::$count)->toBe(30);
    });

    test('allows passing a static property array element (Class::$items[0]) by reference to functions and methods', function () {
        staticPropByRefAddTen(StaticPropByRefFixture::$items[0]);
        expect(StaticPropByRefFixture::$items[0])->toBe(20);

        $service = new StaticPropByRefService();
        $service->mutateRef(StaticPropByRefFixture::$items[1]);
        expect(StaticPropByRefFixture::$items[1])->toBe(25);
    });

    test('allows passing a static property to built-in functions with by-ref out params not in BY_REF_BUILTIN_FUNCTIONS', function () {
        $replaced = str_replace('a', 'b', 'banana', StaticPropByRefFixture::$replaceCount);

        expect($replaced)->toBe('bbnbnb')
            ->and(StaticPropByRefFixture::$replaceCount)->toBe(3)
        ;
    });

    test('allows initializing an uninitialized nullable typed static property via a user-defined by-ref out-parameter', function () {
        staticPropByRefSetInt(StaticPropByRefFixture::$uninitValid, 42);

        expect(StaticPropByRefFixture::$uninitValid)->toBe(42);
    });

    test('validates uninitialized nullable typed static property on subsequent read if initialized to invalid value', function () {
        staticPropByRefSetInt(StaticPropByRefFixture::$uninitInvalid, -5);

        expect(fn () => staticPropByRefConsumeInt(StaticPropByRefFixture::$uninitInvalid))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('still validates invalid static property values when passed by value to FuncCall, MethodCall, StaticCall, and New_', function () {
        $service = new StaticPropByRefService();

        expect(fn () => staticPropByRefConsumeInt(StaticPropByRefInvalidFixture::$badInFunc))
            ->toThrow(TypeError::class, 'positive-int')
            ->and(fn () => $service->consume(StaticPropByRefInvalidFixture::$badInMethod))
            ->toThrow(TypeError::class, 'positive-int')
            ->and(fn () => StaticPropByRefService::consumeStatic(StaticPropByRefInvalidFixture::$badInStaticCall))
            ->toThrow(TypeError::class, 'positive-int')
            ->and(fn () => new StaticPropByRefService(StaticPropByRefInvalidFixture::$badInNew))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('allows passing private self::$secret by reference inside the declaring class', function () {
        expect(StaticPropByRefFixture::mutateSecretViaUserFunc())->toBe(15);
    });
});
