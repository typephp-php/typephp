<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\ArraysAndShapes;

use TypePHP\Exception\TypeError;
use TypePHP\TypePHP;

final class HybridLargeListPropertyHolder
{
    /**
     * @var list<int>
     */
    public array $items = [];

    public function __construct()
    {
        $this->items = range(1, 135);
    }
}

beforeEach(function (): void {
    TypePHP::setConfig([
        'array_validation' => 'hybrid',
    ]);
});

afterEach(function (): void {
    TypePHP::resetConfig();
});

describe('Hybrid Mode list<T> Index Contiguity on Dimension Mutations', function () {
    test('permits contiguous writes and rejects sparse or negative integer keys on local @var list<T> in hybrid mode', function () {
        /** @var list<int> $list */
        $list = [10, 20];

        $list[] = 30;
        $list[0] = 15;
        $list[3] = 40;

        expect($list)->toBe([15, 20, 30, 40]);

        expect(function () use (&$list): void {
            $list[99] = 50;
        })->toThrow(TypeError::class, 'must be a list, non-sequential array (index 99) given');

        expect(function () use (&$list): void {
            $list[-1] = 50;
        })->toThrow(TypeError::class, 'must be a list, non-sequential array (index -1) given');
    });

    test('rejects sparse and negative integer keys on local @var non-empty-list<T> in hybrid mode', function () {
        /** @var non-empty-list<string> $names */
        $names = ['alice', 'bob'];

        $names[1] = 'charlie';
        $names[2] = 'dave';
        expect($names)->toBe(['alice', 'charlie', 'dave']);

        expect(function () use (&$names): void {
            $names[10] = 'eve';
        })->toThrow(TypeError::class, 'must be a list, non-sequential array (index 10) given');

        expect(function () use (&$names): void {
            $names[-2] = 'frank';
        })->toThrow(TypeError::class, 'must be a list, non-sequential array (index -2) given');
    });

    test('permits contiguous writes and rejects sparse or negative keys on large (>128 item) property list<T> in hybrid mode', function () {
        $holder = new HybridLargeListPropertyHolder();

        $holder->items[] = 136;
        $holder->items[0] = 999;
        $holder->items[136] = 137;

        expect($holder->items[0])->toBe(999)
            ->and(\count($holder->items))->toBe(137)
        ;

        expect(function () use ($holder): void {
            $holder->items[500] = 42;
        })->toThrow(TypeError::class, 'must be a list, non-sequential array (index 500) given');

        expect(function () use ($holder): void {
            $holder->items[-5] = 42;
        })->toThrow(TypeError::class, 'must be a list, non-sequential array (index -5) given');
    });
});
