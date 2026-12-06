<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Scalars;

use Generator;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;

final class FloatRefCoercionHolder
{
    public float $num = 0.0;

    public function self(): self
    {
        return $this;
    }
}

/**
 * @return int
 */
function returnCoercedByRefParam(int|float &$x): int|float
{
    $x = 42;

    return $x;
}

/**
 * @return int
 */
function returnCoercedLocalAssignRef(FloatRefCoercionHolder $holder): int|float
{
    $x = &$holder->self()->num;
    $x = 42;

    return $x;
}

/**
 * @return Generator<int, int>
 */
function yieldCoercedLocalAssignRef(FloatRefCoercionHolder $holder): Generator
{
    $prop = 'num';
    $x = &$holder->$prop;
    $x = 42;
    yield $x;
}

describe('Preceding Assignment Static Elimination Guard for Reference-Bound Variables', function () {
    test('does not eliminate @return int check when a by-reference parameter coerces int literal to float', function () {
        $holder = new FloatRefCoercionHolder();

        expect(fn () => returnCoercedByRefParam($holder->num))
            ->toThrow(TypeError::class, 'must be of type int, float (42) returned')
        ;
    });

    test('does not eliminate @return int check when a local variable bound via AssignRef coerces int literal to float', function () {
        $holder = new FloatRefCoercionHolder();

        expect(fn () => returnCoercedLocalAssignRef($holder))
            ->toThrow(TypeError::class, 'must be of type int, float (42) returned')
        ;
    });

    test('does not eliminate generator checkYield when a yielded variable bound via AssignRef coerces int literal to float', function () {
        $holder = new FloatRefCoercionHolder();

        expect(fn () => iterator_to_array(yieldCoercedLocalAssignRef($holder)))
            ->toThrow(TypeError::class, 'must be of type int, float (42) given')
        ;
    });

    test('does not eliminate Closure @return int check when a by-ref use(&$x) capture coerces int literal to float', function () {
        $holder = new FloatRefCoercionHolder();
        $ref = &$holder->num;

        /**
         * @return int
         */
        $closure = static function () use (&$ref): int|float {
            $ref = 42;

            return $ref;
        };

        expect(fn () => $closure())
            ->toThrow(TypeError::class, 'must be of type int, float (42) returned')
        ;
    });

    test('still eliminates return check for pure local variables while keeping it for reference-tainted variables', function () {
        $source = <<<'PHP'
<?php

/** @return int */
function pureLocalReturn(): int
{
    $pure = 42;

    return $pure;
}

/** @return int */
function refTaintedReturn(object $h): int|float
{
    $p = 'num';
    $tainted = &$h->$p;
    $tainted = 42;

    return $tainted;
}
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_ref_tainted_preceding_assign.php');

        expect($transformed)->toContain('return $pure;')
            ->and($transformed)->toContain('RuntimeTypeChecker::checkReturn')
        ;
    });
});
