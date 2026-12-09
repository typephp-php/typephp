<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Boundaries;

use Generator;
use TypePHP\Exception\TypeError;

/**
 * @param positive-int ...$nums
 *
 * @return positive-int
 */
function trustedParamElimVariadicDocReturn(int ...$nums): mixed
{
    return $nums;
}

/**
 * @return int
 */
function trustedParamElimVariadicNativeReturn(int ...$nums): mixed
{
    return $nums;
}

/**
 * @param non-empty-string ...$parts
 *
 * @return Generator<int, string, mixed, non-empty-string>
 */
function trustedParamElimVariadicGeneratorReturn(string ...$parts): Generator
{
    yield 'ok';

    return $parts;
}

/**
 * @param positive-int ...$nums
 *
 * @return list<positive-int>
 */
function trustedParamElimVariadicValidReturn(int ...$nums): array
{
    return array_values($nums);
}

/**
 * @template T
 */
class TrustedParamElimStateBox
{
    /**
     * @var T
     */
    public mixed $item;

    /**
     * @param T $item
     */
    public function __construct(mixed $item)
    {
        $this->item = $item;
    }

    /**
     * @self-out self<string>
     */
    public function transitionToString(): void
    {
        $this->item = 'transitioned';
    }

    /**
     * @param T $x
     *
     * @return T
     */
    public function returnAfterTransition(mixed $x): mixed
    {
        $this->transitionToString();

        return $x;
    }

    /**
     * @param T $x
     *
     * @self-out self<string>
     *
     * @return T
     */
    public function directSelfOutAndReturn(mixed $x): mixed
    {
        $this->item = 'direct';

        return $x;
    }

    /**
     * @param T $x
     *
     * @return T
     */
    public function identity(mixed $x): mixed
    {
        return $x;
    }
}

class TrustedParamElimMutableCounter
{
    public int $count = 1;

    public function breakCount(): void
    {
        $this->count = -5;
    }
}

function trustedParamElimCorruptByRef(mixed &$target): void
{
    $target = -99;
}

/**
 * @param positive-int $x
 *
 * @return positive-int
 */
function trustedParamElimMutatedByEval(int $x): mixed
{
    eval('$x = -99;');

    return $x;
}

/**
 * @param positive-int $x
 *
 * @return positive-int
 */
function trustedParamElimMutatedByInclude(int $x, string $scriptPath): mixed
{
    include $scriptPath;

    return $x;
}

/**
 * @param object{count: positive-int} $counter
 *
 * @return object{count: positive-int}
 */
function trustedParamElimMutatedByMethodCall(TrustedParamElimMutableCounter $counter): object
{
    $counter->breakCount();

    return $counter;
}

/**
 * @param list<positive-int> $items
 *
 * @return list<positive-int>
 */
function trustedParamElimMutatedByDimRefArg(array $items): array
{
    trustedParamElimCorruptByRef($items[0]);

    return $items;
}

/**
 * @param list<positive-int> $items
 *
 * @return list<positive-int>
 */
function trustedParamElimMutatedByForeachRef(array $items): array
{
    foreach ($items as &$item) {
        $item = -1;
    }
    unset($item);

    return $items;
}

/**
 * @param positive-int $x
 *
 * @return positive-int
 */
function trustedParamElimUnmutatedValid(int $x): int
{
    return $x;
}

/**
 * @param object{count: positive-int} $counter
 *
 * @return object{count: positive-int}
 */
function trustedParamElimObjectShapeHandleAlias(TrustedParamElimMutableCounter $counter): object
{
    $alias = $counter;
    $alias->count = -5;

    return $counter;
}

/**
 * @param TrustedParamElimMutableCounter{count: positive-int} $counter
 *
 * @return TrustedParamElimMutableCounter{count: positive-int}
 */
function trustedParamElimClassShapeHandleAlias(TrustedParamElimMutableCounter $counter): TrustedParamElimMutableCounter
{
    $alias = $counter;
    $alias->count = -5;

    return $counter;
}

/**
 * @param object{count: positive-int}|string $counter
 *
 * @return object{count: positive-int}|string
 */
function trustedParamElimUnionObjectShapeHandleAlias(TrustedParamElimMutableCounter|string $counter): TrustedParamElimMutableCounter|string
{
    if ($counter instanceof TrustedParamElimMutableCounter) {
        $alias = $counter;
        $alias->count = -5;
    }

    return $counter;
}

/**
 * @param list<object{count: positive-int}> $items
 *
 * @return list<object{count: positive-int}>
 */
function trustedParamElimListObjectShapeForeachByVal(array $items): array
{
    foreach ($items as $item) {
        $item->count = -5;
    }

    return $items;
}

/**
 * @param array{counter: object{count: positive-int}} $data
 *
 * @return array{counter: object{count: positive-int}}
 */
function trustedParamElimArrayShapeObjectShapeHandleAlias(array $data): array
{
    $c = $data['counter'];
    $c->count = -5;

    return $data;
}

/**
 * @param object{count: positive-int} $counter
 *
 * @return object{count: positive-int}
 */
function trustedParamElimObjectShapeByValClosure(TrustedParamElimMutableCounter $counter): object
{
    $mutate = static function () use ($counter): void {
        $counter->count = -5;
    };
    $mutate();

    return $counter;
}

/**
 * @phpstan-type TrustedParamElimCounterShape object{count: positive-int}
 *
 * @param TrustedParamElimCounterShape $counter
 *
 * @return TrustedParamElimCounterShape
 */
function trustedParamElimAliasedObjectShapeHandleAlias(TrustedParamElimMutableCounter $counter): object
{
    $alias = $counter;
    $alias->count = -5;

    return $counter;
}

/**
 * @param object{count: positive-int} $counter
 *
 * @return Generator<int, string, mixed, object{count: positive-int}>
 */
function trustedParamElimGeneratorObjectShapeHandleAlias(TrustedParamElimMutableCounter $counter): Generator
{
    $alias = $counter;
    $alias->count = -5;

    yield 'step';

    return $counter;
}

/**
 * @param object{count: positive-int} $counter
 *
 * @return object{count: positive-int}
 */
function trustedParamElimObjectShapeUnmutatedValid(TrustedParamElimMutableCounter $counter): object
{
    return $counter;
}

describe('Trusted Parameter Return-Elimination Soundness', function () {
    describe('1. Variadic Parameters (...$params)', function () {
        test('does not eliminate return check when returning @param positive-int ...$nums for @return positive-int', function () {
            expect(fn () => trustedParamElimVariadicDocReturn(1, 2, 3))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('does not eliminate return check when returning native int ...$nums for @return int', function () {
            expect(fn () => trustedParamElimVariadicNativeReturn(1, 2, 3))
                ->toThrow(TypeError::class, 'int')
            ;
        });

        test('does not eliminate generator TReturn check when returning variadic ...$parts', function () {
            $gen = trustedParamElimVariadicGeneratorReturn('a', 'b');

            expect(function () use ($gen) {
                iterator_to_array($gen);
                $gen->getReturn();
            })->toThrow(TypeError::class, 'non-empty-string');
        });

        test('continues accepting valid variadic list returns', function () {
            expect(trustedParamElimVariadicValidReturn(1, 2, 3))->toBe([1, 2, 3]);
        });
    });

    describe('2. Class-Level @template T with @self-out State Transitions', function () {
        test('does not eliminate @return T check when a called method transitions T via @self-out', function () {
            $box = new TrustedParamElimStateBox(42);

            expect(fn () => $box->returnAfterTransition(99))
                ->toThrow(TypeError::class, 'string')
            ;
        });

        test('does not eliminate @return T check when the method itself declares @self-out', function () {
            $box = new TrustedParamElimStateBox(42);

            expect(fn () => $box->directSelfOutAndReturn(99))
                ->toThrow(TypeError::class, 'string')
            ;
        });

        test('still allows valid @param T / @return T identity returns without state transition', function () {
            $box = new TrustedParamElimStateBox(42);

            expect($box->identity(99))->toBe(99);
        });
    });

    describe('3. Indirect Parameter Mutations in findUnmutatedVariables()', function () {
        test('catches parameter mutated via eval()', function () {
            expect(fn () => trustedParamElimMutatedByEval(10))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('catches parameter mutated via include', function () {
            $tmp = tempnam(sys_get_temp_dir(), 'typephp_inc_');
            expect($tmp)->toBeString();
            file_put_contents((string) $tmp, "<?php\n\$x = -99;\n");

            try {
                expect(fn () => trustedParamElimMutatedByInclude(10, (string) $tmp))
                    ->toThrow(TypeError::class, 'positive-int')
                ;
            } finally {
                @unlink((string) $tmp);
            }
        });

        test('catches object{...} shape parameter mutated via method call ($counter->breakCount())', function () {
            $counter = new TrustedParamElimMutableCounter();

            expect(fn () => trustedParamElimMutatedByMethodCall($counter))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('catches array parameter mutated when an element ($items[0]) is passed to a by-ref helper', function () {
            expect(fn () => trustedParamElimMutatedByDimRefArg([10, 20]))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('catches array parameter mutated via foreach ($items as &$item)', function () {
            expect(fn () => trustedParamElimMutatedByForeachRef([10, 20]))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('preserves valid unmutated parameter return', function () {
            expect(trustedParamElimUnmutatedValid(10))->toBe(10);
        });
    });

    describe('4. Object Shape (object{...}) Handle Aliasing', function () {
        test('does not eliminate return check when object{...} is mutated via handle copy ($alias = $counter)', function () {
            $counter = new TrustedParamElimMutableCounter();

            expect(fn () => trustedParamElimObjectShapeHandleAlias($counter))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('does not eliminate return check when ClassName{...} intersection shape is mutated via handle copy', function () {
            $counter = new TrustedParamElimMutableCounter();

            expect(fn () => trustedParamElimClassShapeHandleAlias($counter))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('does not eliminate return check when union containing object{...} is mutated via handle copy', function () {
            $counter = new TrustedParamElimMutableCounter();

            expect(fn () => trustedParamElimUnionObjectShapeHandleAlias($counter))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('does not eliminate return check when list<object{...}> element is mutated in by-value foreach', function () {
            $items = [new TrustedParamElimMutableCounter()];

            expect(fn () => trustedParamElimListObjectShapeForeachByVal($items))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('does not eliminate return check when array{counter: object{...}} element is mutated via handle copy', function () {
            $data = ['counter' => new TrustedParamElimMutableCounter()];

            expect(fn () => trustedParamElimArrayShapeObjectShapeHandleAlias($data))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('does not eliminate return check when object{...} is mutated inside a by-value closure capture', function () {
            $counter = new TrustedParamElimMutableCounter();

            expect(fn () => trustedParamElimObjectShapeByValClosure($counter))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('does not eliminate return check when @phpstan-type aliased object{...} is mutated via handle copy', function () {
            $counter = new TrustedParamElimMutableCounter();

            expect(fn () => trustedParamElimAliasedObjectShapeHandleAlias($counter))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('does not eliminate generator TReturn check when object{...} is mutated via handle copy', function () {
            $counter = new TrustedParamElimMutableCounter();
            $gen = trustedParamElimGeneratorObjectShapeHandleAlias($counter);

            expect(function () use ($gen) {
                iterator_to_array($gen);
                $gen->getReturn();
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('still accepts valid unmutated object{...} shape returns', function () {
            $counter = new TrustedParamElimMutableCounter();

            expect(trustedParamElimObjectShapeUnmutatedValid($counter))->toBe($counter);
        });
    });
});
