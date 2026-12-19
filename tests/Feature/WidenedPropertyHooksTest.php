<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80400) {
    return;
}

use TypePHP\Internal\Util\Config;
use TypePHP\Tests\Fixtures\Types\WidenedSetHooks;

beforeEach(function () {
    Config::reset();

    Config::set([
        'inline_vars' => [
            'properties' => true,
            'generics' => true,
            'callables' => true,
            'scalars' => true,
            'arrays' => true,
            'objects' => true,
        ],
    ]);
});

afterEach(function () {
    Config::reset();
});

describe('PHP 8.4 Widened Set Property Hooks', function () {
    test('allows contravariantly widened native set(int|string $v) on a positive-int property and validates the backing write', function () {
        $fixture = new WidenedSetHooks();

        $fixture->age = '42';
        expect($fixture->age)->toBe(42);

        $fixture->age = -5;
        expect($fixture->age)->toBe(1);

        expect(fn () => $fixture->brokenBlock = '5')
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('enforces explicit @param docblock contracts on widened set hooks', function () {
        $fixture = new WidenedSetHooks();

        $fixture->score = '99';
        expect($fixture->score)->toBe(99);

        expect(fn () => $fixture->score = 'not-numeric')
            ->toThrow(TypeError::class, 'numeric-string')
        ;
    });

    test('allows same-native-type set hooks whose explicit @param widens a refined property @var', function () {
        $fixture = new WidenedSetHooks();

        $fixture->tag = '';
        expect($fixture->tag)->toBe('default');

        $fixture->tag = '  hello  ';
        expect($fixture->tag)->toBe('hello');
    });

    test('validates the result of expression-body widened set hooks against the property @var', function () {
        $fixture = new WidenedSetHooks();

        $fixture->clamped = '25';
        expect($fixture->clamped)->toBe(25);

        expect(fn () => $fixture->brokenExpr = 5)
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('allows widened virtual expression-body set hooks assigning to a backing property', function () {
        $fixture = new WidenedSetHooks();

        $fixture->virtualClamped = '15';
        expect($fixture->virtualClamped)->toBe(15);
    });
});
