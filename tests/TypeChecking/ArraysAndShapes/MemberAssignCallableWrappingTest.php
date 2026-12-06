<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\CallablesAndIterators;

use ArrayObject;
use TypePHP\Exception\TypeError;
use TypePHP\TypePHP;

final class CallablePropertyHolder
{
    /**
     * @var callable(positive-int): non-empty-string
     */
    public $handler;

    /**
     * @var list<callable(positive-int): non-empty-string>
     */
    public array $callbacks = [];
}

/**
 * @template T
 */
final class GenericCallbackRegistry
{
    /**
     * @var array<string, callable(T): positive-int>
     */
    public array $handlers = [];

    /**
     * @param T $seed
     */
    public function __construct(public mixed $seed)
    {
    }
}

afterEach(function (): void {
    TypePHP::clearViolations();
    TypePHP::resetConfig();
});

describe('Callable Wrapping on Member Mutations (MemberAssignChecker)', function () {
    describe('1. Local @var Collection Mutations (Full Mode)', function () {
        test('wraps callables appended to list<callable(...)> via [] =', function () {
            /** @var list<callable(positive-int): non-empty-string> $cbs */
            $cbs = [];
            $cbs[] = static fn (int $n): string => $n === 99 ? '' : (string) $n;

            expect($cbs[0](5))->toBe('5');
            expect(fn () => $cbs[0](-1))->toThrow(TypeError::class);
            expect(fn () => $cbs[0](99))->toThrow(TypeError::class);
        });

        test('wraps callables assigned to array<string, callable(...)> and (callable(...))[]', function () {
            /** @var array<string, callable(int): positive-int> $handlers */
            $handlers = [];
            $handlers['ok'] = static fn (int $n): int => $n + 1;
            $handlers['bad'] = static fn (int $n): int => -$n;

            expect($handlers['ok'](5))->toBe(6);
            expect(fn () => $handlers['bad'](5))->toThrow(TypeError::class);

            /** @var (callable(int): positive-int)[] $arr */
            $arr = [];
            $arr[] = static fn (int $n): int => $n > 0 ? $n : 0;

            expect($arr[0](3))->toBe(3);
            expect(fn () => $arr[0](-1))->toThrow(TypeError::class);
        });

        test('wraps callables inside nested collections and nullable callable elements', function () {
            /** @var array<string, list<callable(int): positive-int>> $groups */
            $groups = ['a' => []];
            $groups['a'][] = static fn (int $n): int => $n === 0 ? -1 : $n;
            $groups['b'] = [static fn (int $n): int => -5];

            expect($groups['a'][0](4))->toBe(4);
            expect(fn () => $groups['a'][0](0))->toThrow(TypeError::class);
            expect(fn () => $groups['b'][0](1))->toThrow(TypeError::class);

            /** @var list<?callable(int): positive-int> $nullableCbs */
            $nullableCbs = [];
            $nullableCbs[] = null;
            $nullableCbs[] = static fn (int $n): int => -2;

            expect($nullableCbs[0])->toBeNull();
            expect(fn () => $nullableCbs[1](1))->toThrow(TypeError::class);
        });
    });

    describe('2. Local @var Array Shape & Object Shape Mutations', function () {
        test('wraps callables mutated on sealed, nested, unsealed, and list-bearing array shapes', function () {
            /**
             * @var array{
             *     onDone: callable(positive-int): non-empty-string,
             *     hooks?: array{before: callable(int): positive-int},
             *     listeners?: list<callable(positive-int): void>
             * } $cfg
             */
            $cfg = ['onDone' => static fn (int $n): string => 'init'];

            $cfg['onDone'] = static fn (int $n): string => $n === 99 ? '' : "id:{$n}";
            expect($cfg['onDone'](5))->toBe('id:5');
            expect(fn () => $cfg['onDone'](-1))->toThrow(TypeError::class);
            expect(fn () => $cfg['onDone'](99))->toThrow(TypeError::class);

            $cfg['hooks']['before'] = static fn (int $n): int => -1;
            expect(fn () => $cfg['hooks']['before'](1))->toThrow(TypeError::class);

            $cfg['listeners'] = [];
            $cfg['listeners'][] = static function (int $n): void {
            };
            $cfg['listeners'][0](1);
            expect(fn () => $cfg['listeners'][0](0))->toThrow(TypeError::class);

            /** @var array{id: int, ...<string, callable(int): positive-int>} $unsealed */
            $unsealed = ['id' => 1];
            $unsealed['extra'] = static fn (int $n): int => -3;
            expect(fn () => $unsealed['extra'](1))->toThrow(TypeError::class);
        });

        test('wraps callables on object shape initial assignment and property mutation', function () {
            /** @var object{handler: callable(positive-int): non-empty-string} $obj */
            $obj = (object) ['handler' => static fn (int $n): string => $n === 88 ? '' : (string) $n];

            expect(($obj->handler)(5))->toBe('5');
            expect(fn () => ($obj->handler)(88))->toThrow(TypeError::class);

            $obj->handler = static fn (int $n): string => $n === 99 ? '' : (string) $n;

            expect(($obj->handler)(7))->toBe('7');
            expect(fn () => ($obj->handler)(-1))->toThrow(TypeError::class);
            expect(fn () => ($obj->handler)(99))->toThrow(TypeError::class);
        });
    });

    describe('3. Hybrid Mode & ArrayAccess Mutations', function () {
        test('wraps callables mutated in hybrid array validation mode', function () {
            TypePHP::setConfig(['array_validation' => 'hybrid']);

            /** @var list<callable(positive-int): non-empty-string> $cbs */
            $cbs = [];
            $cbs[] = static fn (int $n): string => $n === 99 ? '' : (string) $n;

            expect($cbs[0](5))->toBe('5');
            expect(fn () => $cbs[0](-1))->toThrow(TypeError::class);
            expect(fn () => $cbs[0](99))->toThrow(TypeError::class);

            /** @var array<string, callable(int): positive-int> $map */
            $map = [];
            $map['neg'] = static fn (int $n): int => -$n;

            expect(fn () => $map['neg'](5))->toThrow(TypeError::class);
        });

        test('wraps callables assigned through ArrayAccess dimension mutation', function () {
            /** @var ArrayObject<string, callable(int): positive-int> $ao */
            $ao = new ArrayObject();
            $ao['bad'] = static fn (int $n): int => -1;

            expect(fn () => $ao['bad'](1))->toThrow(TypeError::class);
        });
    });

    describe('4. Class Property & Generic Property Collection Mutations', function () {
        test('wraps callables assigned to class properties and property collections in full and hybrid modes', function () {
            $holder = new CallablePropertyHolder();
            $holder->handler = static fn (int $n): string => $n === 99 ? '' : (string) $n;

            expect(($holder->handler)(5))->toBe('5');
            expect(fn () => ($holder->handler)(-1))->toThrow(TypeError::class);
            expect(fn () => ($holder->handler)(99))->toThrow(TypeError::class);

            $holder->callbacks[] = static fn (int $n): string => $n === 99 ? '' : (string) $n;
            expect($holder->callbacks[0](5))->toBe('5');
            expect(fn () => $holder->callbacks[0](0))->toThrow(TypeError::class);
            expect(fn () => $holder->callbacks[0](99))->toThrow(TypeError::class);

            TypePHP::setConfig(['array_validation' => 'hybrid']);
            $holder->callbacks[] = static fn (int $n): string => '';
            expect(fn () => $holder->callbacks[1](5))->toThrow(TypeError::class);
        });

        test('wraps callables added to generic class property collections with substituted class templates', function () {
            $registry = new GenericCallbackRegistry('seed');
            $registry->handlers['len'] = static fn (string $s): int => \strlen($s);

            expect($registry->handlers['len']('hi'))->toBe(2);
            expect(fn () => $registry->handlers['len'](''))->toThrow(TypeError::class);
            expect(fn () => $registry->handlers['len'](123))->toThrow(TypeError::class);
        });
    });

    describe('5. Configuration & Report Mode Interop', function () {
        test('skips wrapping mutated callables when inline_vars.callables is disabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'callables' => false,
                ],
            ]);

            /** @var list<callable(positive-int): non-empty-string> $cbs */
            $cbs = [];
            $cbs[] = static fn (int $n): string => '';

            expect($cbs[0](-1))->toBe('');
        });

        test('records callback violations from mutated callables in report mode', function () {
            TypePHP::setConfig([
                'on_violation' => 'report',
                'report_file' => null,
            ]);

            /** @var list<callable(positive-int): non-empty-string> $cbs */
            $cbs = [];
            $cbs[] = static fn (int $n): string => '';

            expect($cbs[0](-1))->toBe('');

            $violations = TypePHP::getViolations();
            $kinds = array_map(static fn ($v) => $v->kind, $violations);

            expect($kinds)->toBe(['callback', 'callback']);
        });
    });
});
