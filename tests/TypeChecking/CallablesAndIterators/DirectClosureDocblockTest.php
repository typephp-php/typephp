<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\CallablesAndIterators;

use Generator;
use stdClass as AliasedStdClass;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\TypePHP;

/**
 * @template T
 *
 * @phpstan-type PositiveId positive-int
 */
final class ClosureHostContainer
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }

    /**
     * @return \Closure(mixed): mixed
     */
    public function makeClassContextClosure(): \Closure
    {
        return /**
         * @param PositiveId $id
         * @param T $item
         *
         * @return self
         */
        function (int $id, mixed $item): object {
            return $item === $this->value ? $this : new AliasedStdClass();
        };
    }

    /**
     * @return \Closure(mixed): mixed
     */
    public function makeShadowingTemplateClosure(): \Closure
    {
        return /**
         * @template T
         *
         * @param T $a
         * @param T $b
         *
         * @return T
         */
        function (mixed $a, mixed $b): mixed {
            return $a;
        };
    }

    /**
     * @return \Closure(int): int
     */
    public function makeAliasArrow(): \Closure
    {
        return /** @param PositiveId $id @return PositiveId */ fn (int $id): int => $id;
    }

    /**
     * @return T
     */
    public function getValue(): mixed
    {
        return $this->value;
    }
}

afterEach(function (): void {
    TypePHP::clearViolations();
    TypePHP::resetConfig();
});

describe('Direct PHPDoc Annotations on Closures and Arrow Functions', function () {
    describe('1. Closure (@param, @return, Attachment Sites & Advanced Tags)', function () {
        test('enforces inline @param and @return docblocks directly on Closure', function () {
            $fn = /** @param positive-int $x @return non-empty-string */ function (int $x, bool $emptyReturn = false): string {
                return $emptyReturn ? '' : (string) $x;
            };

            expect($fn(5))->toBe('5');
            expect(fn () => $fn(0))->toThrow(TypeError::class);
            expect(fn () => $fn(-3))->toThrow(TypeError::class);
            expect(fn () => $fn(5, true))->toThrow(TypeError::class);
        });

        test('enforces statement-level docblock above Closure assignment', function () {
            /**
             * @param non-empty-string $name
             *
             * @return positive-int
             */
            $len = function (string $name, bool $returnZero = false): int {
                return $returnZero ? 0 : \strlen($name);
            };

            expect($len('hello'))->toBe(5);
            expect(fn () => $len(''))->toThrow(TypeError::class);
            expect(fn () => $len('hello', true))->toThrow(TypeError::class);
        });

        test('enforces docblocks on Closure passed as call argument, returned, or inside array literal', function () {
            $invoke = static fn (callable $cb, int $val): mixed => $cb($val);

            expect($invoke(
                /**
                 * @param positive-int $n
                 *
                 * @return positive-int
                 */
                function (int $n): int {
                    return $n + 1;
                },
                5
            ))->toBe(6);

            expect(fn () => $invoke(
                /**
                 * @param positive-int $n
                 *
                 * @return positive-int
                 */
                function (int $n): int {
                    return $n + 1;
                },
                -1
            ))->toThrow(TypeError::class);

            $factory = static function (): \Closure {
                /**
                 * @param positive-int $n
                 *
                 * @return positive-int
                 */
                return function (int $n): int {
                    return $n > 10 ? 0 : $n;
                };
            };

            $returned = $factory();
            expect($returned(3))->toBe(3);
            expect(fn () => $returned(0))->toThrow(TypeError::class);
            expect(fn () => $returned(20))->toThrow(TypeError::class);

            $handlers = [
                /**
                 * @param positive-int $n
                 */
                function (int $n): int {
                    return $n;
                },
            ];

            expect($handlers[0](7))->toBe(7);
            expect(fn () => $handlers[0](-2))->toThrow(TypeError::class);
        });

        test('respects @phpstan-param/@phpstan-return precedence and variadic parameters on Closure', function () {
            /**
             * @param int ...$nums
             *
             * @phpstan-param positive-int ...$nums
             *
             * @return int
             *
             * @phpstan-return positive-int
             */
            $sum = function (int ...$nums): int {
                return array_sum($nums);
            };

            expect($sum(1, 2, 3))->toBe(6);
            expect(fn () => $sum(1, -2))->toThrow(TypeError::class);
            expect(fn () => $sum())->toThrow(TypeError::class);
        });

        test('enforces @param-out on by-reference Closure parameters', function () {
            /**
             * @param-out positive-int $out
             */
            $populate = function (mixed &$out, int $value): void {
                $out = $value;
            };

            $slot = null;
            $populate($slot, 42);
            expect($slot)->toBe(42);

            expect(function () use ($populate): void {
                $bad = null;
                $populate($bad, -5);
            })->toThrow(TypeError::class);
        });

        test('wraps callable and iterable parameters declared on Closure', function () {
            /**
             * @param callable(int): positive-int $mapper
             * @param iterable<positive-int> $items
             *
             * @return list<positive-int>
             */
            $mapAll = function (callable $mapper, iterable $items): array {
                $out = [];
                foreach ($items as $item) {
                    $out[] = $mapper($item);
                }

                return $out;
            };

            $validGen = (static function (): Generator {
                yield 1;
                yield 2;
            })();

            expect($mapAll(static fn (int $n): int => $n * 2, $validGen))->toBe([2, 4]);

            $badCallbackGen = (static function (): Generator {
                yield 1;
            })();
            expect(fn () => $mapAll(static fn (int $n): int => -1, $badCallbackGen))->toThrow(TypeError::class);

            $badItemGen = (static function (): Generator {
                yield 1;
                yield -9;
            })();
            expect(fn () => $mapAll(static fn (int $n): int => $n, $badItemGen))->toThrow(TypeError::class);
        });

        test('enforces Generator yield contracts on generator Closures', function () {
            /**
             * @return Generator<int, positive-int>
             */
            $genFn = function (bool $emitInvalid): Generator {
                yield 10;
                yield $emitInvalid ? -5 : 20;
            };

            expect(iterator_to_array($genFn(false)))->toBe([10, 20]);
            expect(fn () => iterator_to_array($genFn(true)))->toThrow(TypeError::class);
        });
    });

    describe('2. ArrowFunction (@param, @return, Attachment Sites & Capture Preservation)', function () {
        test('enforces inline @param and @return on ArrowFunction while preserving by-value outer captures', function () {
            $offset = 10;

            $add = /** @param positive-int $x @return positive-int */ fn (int $x): int => $x + $offset;

            $offset = -100; // Must NOT affect captured $offset = 10

            expect($add(5))->toBe(15);
            expect(fn () => $add(0))->toThrow(TypeError::class);

            $negative = -100;
            $badReturn = /** @param positive-int $x @return positive-int */ fn (int $x): int => $x + $negative;
            expect(fn () => $badReturn(5))->toThrow(TypeError::class);
        });

        test('enforces statement-level docblock above ArrowFunction assignment', function () {
            /**
             * @param non-empty-string $s
             *
             * @return non-empty-string
             */
            $trimmer = fn (string $s): string => trim($s);

            expect($trimmer('  ok  '))->toBe('ok');
            expect(fn () => $trimmer(''))->toThrow(TypeError::class);
            expect(fn () => $trimmer('   '))->toThrow(TypeError::class);
        });

        test('enforces docblock on ArrowFunction passed directly to array_map', function () {
            $valid = array_map(
                /**
                 * @param positive-int $n
                 *
                 * @return positive-int
                 */
                fn (int $n): int => $n * 2,
                [1, 2, 3]
            );

            expect($valid)->toBe([2, 4, 6]);

            expect(fn () => array_map(
                /**
                 * @param positive-int $n
                 *
                 * @return positive-int
                 */
                fn (int $n): int => $n * 2,
                [1, -2, 3]
            ))->toThrow(TypeError::class);
        });

        test('supports @param-only and @return-only contracts and callable param wrapping on ArrowFunction', function () {
            $paramOnly = /** @param positive-int $x */ fn (int $x): int => $x - 10;
            expect($paramOnly(5))->toBe(-5);
            expect(fn () => $paramOnly(0))->toThrow(TypeError::class);

            $returnOnly = /** @return positive-int */ fn (int $x): int => $x;
            expect($returnOnly(5))->toBe(5);
            expect(fn () => $returnOnly(-1))->toThrow(TypeError::class);

            $withCallable = /** @param callable(int): positive-int $cb */ fn (callable $cb): int => $cb(5);
            expect($withCallable(static fn (int $n): int => $n + 1))->toBe(6);
            expect(fn () => $withCallable(static fn (int $n): int => -1))->toThrow(TypeError::class);
        });
    });

    describe('3. Generics, Class Context, Aliases, Imports & Conditionals', function () {
        test('enforces @template contracts on standalone Closure and ArrowFunction without leaking frames', function () {
            /**
             * @template T
             *
             * @param T $first
             * @param T $second
             *
             * @return T
             */
            $pickFirst = function (mixed $first, mixed $second, mixed $override = null): mixed {
                return $override ?? $first;
            };

            expect($pickFirst(1, 2))->toBe(1)
                ->and($pickFirst('a', 'b'))->toBe('a')
            ;
            expect(fn () => $pickFirst(1, 'mismatch'))->toThrow(TypeError::class);
            expect(fn () => $pickFirst(1, 2, 'bad_return'))->toThrow(TypeError::class);

            /**
             * @template T
             *
             * @param T $a
             * @param T $b
             *
             * @return T
             */
            $arrowPick = fn (mixed $a, mixed $b): mixed => $a;

            expect($arrowPick(10, 20))->toBe(10)
                ->and($arrowPick('x', 'y'))->toBe('x')
            ;
            expect(fn () => $arrowPick(10, 'bad'))->toThrow(TypeError::class);
            expect(TemplateManager::$topCallFrame)->toBe([]);
        });

        test('resolves class templates, aliases, self, and preserves $this bindings on shadowing closure @template', function () {
            $host = new ClosureHostContainer(42);
            $cb = $host->makeClassContextClosure();

            expect($cb(1, 42))->toBe($host);
            expect(fn () => $cb(0, 42))->toThrow(TypeError::class);
            expect(fn () => $cb(1, 'not_an_int'))->toThrow(TypeError::class);
            expect(fn () => $cb(1, 99))->toThrow(TypeError::class);

            $aliasArrow = $host->makeAliasArrow();
            expect($aliasArrow(5))->toBe(5);
            expect(fn () => $aliasArrow(-1))->toThrow(TypeError::class);

            $shadow = $host->makeShadowingTemplateClosure();
            expect($shadow('hello', 'world'))->toBe('hello')
                ->and($host->getValue())->toBe(42)
                ->and(TypePHP::getGenericType($host, 'T'))->toBe('int')
            ;
            expect(fn () => $shadow('hello', 123))->toThrow(TypeError::class);
        });

        test('enforces conditional return types and file use-import aliases on Closures and ArrowFunctions', function () {
            /**
             * @return ($asString is true ? non-empty-string : positive-int)
             */
            $condClosure = function (bool $asString, mixed $value): int|string {
                return $value;
            };

            expect($condClosure(true, 'ok'))->toBe('ok')
                ->and($condClosure(false, 7))->toBe(7)
            ;
            expect(fn () => $condClosure(true, ''))->toThrow(TypeError::class);
            expect(fn () => $condClosure(false, 0))->toThrow(TypeError::class);

            $condArrow = /** @return ($asString is true ? non-empty-string : positive-int) */ fn (bool $asString, mixed $value): int|string => $value;
            expect($condArrow(true, 'ok'))->toBe('ok');
            expect(fn () => $condArrow(false, -3))->toThrow(TypeError::class);

            $importCheck = /** @param AliasedStdClass $obj @return AliasedStdClass */ fn (object $obj): object => $obj;
            $std = new AliasedStdClass();
            expect($importCheck($std))->toBe($std);
            expect(fn () => $importCheck(new \ArrayObject()))->toThrow(TypeError::class);
        });
    });

    describe('4. Ignore Tags, Report Mode, Nullability, @var Interop & Static Elimination', function () {
        test('respects @typephp-ignore on Closure and ArrowFunction', function () {
            /**
             * @typephp-ignore
             *
             * @param positive-int $x
             *
             * @return positive-int
             */
            $ignoredClosure = function (int $x): int {
                return $x;
            };

            $ignoredArrow = /** @typephp-ignore @param positive-int $x @return positive-int */ fn (int $x): int => $x;

            expect($ignoredClosure(-5))->toBe(-5)
                ->and($ignoredArrow(-5))->toBe(-5)
            ;
        });

        test('records Closure and ArrowFunction violations in report mode without throwing', function () {
            TypePHP::setConfig([
                'on_violation' => 'report',
                'report_file' => null,
            ]);

            $fn = /** @param positive-int $x @return positive-int */ fn (int $x): int => $x;

            expect($fn(-5))->toBe(-5);

            $violations = TypePHP::getViolations();
            $kinds = array_map(static fn ($v) => $v->kind, $violations);

            expect($kinds)->toBe(['parameter', 'return']);
        });

        test('respects respect_native_nullability on Closure and ArrowFunction parameters', function () {
            $fn = /** @param positive-int $x */ fn (?int $x = null): ?int => $x;

            expect($fn(null))->toBeNull()
                ->and($fn(5))->toBe(5)
            ;

            TypePHP::setConfig(['respect_native_nullability' => false]);

            expect(fn () => $fn(null))->toThrow(TypeError::class);
        });

        test('does not break statement-level @var callable annotations on Closure assignments', function () {
            /** @var callable(positive-int): non-empty-string $cb */
            $cb = function (int $x): string {
                return $x === 99 ? '' : (string) $x;
            };

            expect($cb(5))->toBe('5');
            expect(fn () => $cb(-1))->toThrow(TypeError::class);
            expect(fn () => $cb(99))->toThrow(TypeError::class);
        });

        test('eliminates statically proven literal returns on standalone Closures and ArrowFunctions', function () {
            $source = <<<'PHP'
<?php
$provenClosure = /** @return positive-int */ function (): int {
    return 42;
};
$provenArrow = /** @return positive-int */ fn (): int => 42;
$dynamicArrow = /** @return positive-int */ fn (int $x): int => $x;
PHP;

            $transformed = StreamWrapper::transformSource($source, __FILE__);

            expect($transformed)->toContain('return 42;')
                ->and($transformed)->toContain('fn (): int => 42;')
                ->and($transformed)->toContain('checkClosureReturn')
            ;
        });
    });
});
