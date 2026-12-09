<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Boundaries;

use TypePHP\Exception\TypeError;

class ByRefInvAnimal
{
}

class ByRefInvDog extends ByRefInvAnimal
{
}

class ByRefInvCat extends ByRefInvAnimal
{
}

/**
 * @template T
 */
class ByRefInvBox
{
    /**
     * @param T $item
     */
    public function __construct(public mixed $item)
    {
    }
}

/**
 * @template-covariant T
 */
class ByRefInvCovariantBox
{
    /**
     * @param T $item
     */
    public function __construct(public mixed $item)
    {
    }
}

/**
 * @param ByRefInvBox<ByRefInvDog> &$box
 */
function byRefInvSwapToCat(ByRefInvBox &$box): void
{
    $box = new ByRefInvBox(new ByRefInvCat());
}

/**
 * @param ByRefInvBox<ByRefInvDog> &$box
 */
function byRefInvSwapToDog(ByRefInvBox &$box): void
{
    $box = new ByRefInvBox(new ByRefInvDog());
}

/**
 * @param ByRefInvBox<ByRefInvDog> &$box
 */
function byRefInvSwapToAnimal(ByRefInvBox &$box): void
{
    $box = new ByRefInvBox(new ByRefInvAnimal());
}

/**
 * @param ByRefInvCovariantBox<ByRefInvAnimal> &$box
 */
function byRefInvSwapCovariantToDog(ByRefInvCovariantBox &$box): void
{
    $box = new ByRefInvCovariantBox(new ByRefInvDog());
}

/**
 * @param ByRefInvCovariantBox<ByRefInvDog> &$box
 */
function byRefInvSwapCovariantToCat(ByRefInvCovariantBox &$box): void
{
    $box = new ByRefInvCovariantBox(new ByRefInvCat());
}

/**
 * @template T
 *
 * @param T &$ref
 */
function byRefInvCorruptTemplateRef(mixed &$ref): void
{
    $ref = 'I am a string now!';
}

/**
 * @template T
 *
 * @param T &$ref
 */
function byRefInvKeepIntTemplateRef(mixed &$ref): void
{
    $ref = 99;
}

/**
 * @template T of ByRefInvAnimal
 *
 * @param T &$ref
 */
function byRefInvSwapBoundedTemplateToCat(ByRefInvAnimal &$ref): void
{
    $ref = new ByRefInvCat();
}

/**
 * @template T
 *
 * @param T &$ref
 */
function byRefInvSwapGenericBoxTemplateToCat(mixed &$ref): void
{
    $ref = new ByRefInvBox(new ByRefInvCat());
}

/**
 * @template T
 *
 * @param list<T> &$items
 */
function byRefInvAppendInvalidToList(array &$items): void
{
    $items[] = 'not an int';
}

/**
 * @template T
 *
 * @param list<T> &$items
 */
function byRefInvAppendValidIntToList(array &$items): void
{
    $items[] = 4;
}

/**
 * @param positive-int &$n
 */
function byRefInvCorruptPositiveInt(int &$n): void
{
    $n = -1;
}

/**
 * @param positive-int &$n
 */
function byRefInvIntermediateZeroThenPositive(int &$n): void
{
    $n = 0;
    $n += 10;
}

/**
 * @param positive-int &$n
 */
function byRefInvEarlyReturnCorrupt(int &$n, bool $shouldCorrupt): void
{
    if ($shouldCorrupt) {
        $n = -5;

        return;
    }

    $n += 1;
}

/**
 * @param list<positive-int> &$items
 */
function byRefInvIndirectArrayPushCorrupt(array &$items): void
{
    array_push($items, -10);
}

/**
 * @param positive-int &...$numbers
 */
function byRefInvVariadicCorrupt(int &...$numbers): void
{
    if (isset($numbers[1])) {
        $numbers[1] = -99;
    }
}

/**
 * @param positive-int &$n
 *
 * @param-out int $n
 */
function byRefInvExplicitParamOutWidens(int &$n): void
{
    $n = -1;
}

/**
 * @param positive-int &$n
 *
 * @param-out mixed $n
 */
function byRefInvExplicitParamOutMixedOptOut(mixed &$n): void
{
    $n = 'opted out to mixed';
}

/**
 * @param ByRefInvBox<ByRefInvDog> &$box
 *
 * @param-out ByRefInvBox<ByRefInvCat> $box
 */
function byRefInvExplicitParamOutSwapToCat(ByRefInvBox &$box): void
{
    $box = new ByRefInvBox(new ByRefInvCat());
}

/**
 * @param mixed &$val
 */
function byRefInvMixedParam(mixed &$val): void
{
    $val = 'anything';
}

function byRefInvUntypedParam(mixed &$val): void
{
    $val = 'anything';
}

interface ByRefInvContractInterface
{
    /**
     * @param positive-int &$value
     */
    public function mutateInherited(int &$value): void;
}

class ByRefInvStandaloneService
{
    /**
     * @param ByRefInvBox<ByRefInvDog> &$box
     */
    public function swapBox(ByRefInvBox &$box): void
    {
        $box = new ByRefInvBox(new ByRefInvCat());
    }
}

class ByRefInvInheritedService implements ByRefInvContractInterface
{
    public function mutateInherited(int &$value): void
    {
        $value = -1;
    }
}

/**
 * @template T
 */
class ByRefInvGenericHolder
{
    /**
     * @param T $seed
     */
    public function __construct(public mixed $seed)
    {
    }

    /**
     * @param T &$ref
     */
    public function corruptByRef(mixed &$ref): void
    {
        $ref = 'corrupted class template';
    }
}

describe('By-Reference Parameter Invariance (Implicit @param-out)', function () {
    describe('1. Generic Object Reference Reassignment (@param Box<Dog> &$box)', function () {
        test('throws TypeError when reassigning Box<Dog> &$box to Box<Cat>', function () {
            /** @var ByRefInvBox<ByRefInvDog> $dogBox */
            $dogBox = new ByRefInvBox(new ByRefInvDog());

            expect(function () use (&$dogBox) {
                byRefInvSwapToCat($dogBox);
            })->toThrow(TypeError::class, ByRefInvDog::class);
        });

        test('allows reassigning Box<Dog> &$box to another valid Box<Dog>', function () {
            /** @var ByRefInvBox<ByRefInvDog> $dogBox */
            $dogBox = new ByRefInvBox(new ByRefInvDog());
            $original = $dogBox;

            byRefInvSwapToDog($dogBox);

            expect($dogBox)->not->toBe($original)
                ->and($dogBox->item)->toBeInstanceOf(ByRefInvDog::class)
            ;
        });

        test('throws TypeError when reassigning invariant Box<Dog> &$box to supertype Box<Animal>', function () {
            /** @var ByRefInvBox<ByRefInvDog> $dogBox */
            $dogBox = new ByRefInvBox(new ByRefInvDog());

            expect(function () use (&$dogBox) {
                byRefInvSwapToAnimal($dogBox);
            })->toThrow(TypeError::class, ByRefInvDog::class);
        });

        test('respects @template-covariant on by-reference generic objects', function () {
            /** @var ByRefInvCovariantBox<ByRefInvAnimal> $animalBox */
            $animalBox = new ByRefInvCovariantBox(new ByRefInvAnimal());

            byRefInvSwapCovariantToDog($animalBox);
            expect($animalBox->item)->toBeInstanceOf(ByRefInvDog::class);

            /** @var ByRefInvCovariantBox<ByRefInvDog> $dogBox */
            $dogBox = new ByRefInvCovariantBox(new ByRefInvDog());

            expect(function () use (&$dogBox) {
                byRefInvSwapCovariantToCat($dogBox);
            })->toThrow(TypeError::class, ByRefInvDog::class);
        });
    });

    describe('2. Generic Template Parameter Inference (@template T, @param T &$ref)', function () {
        test('throws TypeError when primitive T inferred as int is overwritten with string', function () {
            $myInt = 42;

            expect(function () use (&$myInt) {
                byRefInvCorruptTemplateRef($myInt);
            })->toThrow(TypeError::class, 'int');
        });

        test('allows mutating template reference to another value of the same inferred type', function () {
            $myInt = 42;

            byRefInvKeepIntTemplateRef($myInt);

            expect($myInt)->toBe(99);
        });

        test('throws TypeError when bounded template T inferred as Dog is overwritten with sibling Cat', function () {
            $pet = new ByRefInvDog();

            expect(function () use (&$pet) {
                byRefInvSwapBoundedTemplateToCat($pet);
            })->toThrow(TypeError::class, ByRefInvDog::class);
        });

        test('throws TypeError when template T inferred as Box<Dog> is overwritten with Box<Cat>', function () {
            $box = new ByRefInvBox(new ByRefInvDog());

            expect(function () use (&$box) {
                byRefInvSwapGenericBoxTemplateToCat($box);
            })->toThrow(TypeError::class, ByRefInvDog::class);
        });
    });

    describe('3. Generic Collections, Scalar Refinements & Variadic By-Ref', function () {
        test('throws TypeError when appending mismatched element to generic list<T> &$items', function () {
            $nums = [1, 2, 3];

            expect(function () use (&$nums) {
                byRefInvAppendInvalidToList($nums);
            })->toThrow(TypeError::class, 'int');
        });

        test('allows appending valid element matching inferred list<T> &$items', function () {
            $nums = [1, 2, 3];

            byRefInvAppendValidIntToList($nums);

            expect($nums)->toBe([1, 2, 3, 4]);
        });

        test('throws TypeError when positive-int &$n is mutated to negative on exit', function () {
            $n = 10;

            expect(function () use (&$n) {
                byRefInvCorruptPositiveInt($n);
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('allows temporary invalid intermediate value if final exit value satisfies contract', function () {
            $n = 5;

            byRefInvIntermediateZeroThenPositive($n);

            expect($n)->toBe(10);
        });

        test('enforces implicit @param-out on early return branches', function () {
            $ok = 5;
            byRefInvEarlyReturnCorrupt($ok, false);
            expect($ok)->toBe(6);

            $bad = 5;
            expect(function () use (&$bad) {
                byRefInvEarlyReturnCorrupt($bad, true);
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('catches indirect array_push corruption on list<positive-int> &$items', function () {
            $items = [1, 2, 3];

            expect(function () use (&$items) {
                byRefInvIndirectArrayPushCorrupt($items);
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('catches corruption of any variadic by-reference parameter (&...$numbers)', function () {
            $a = 1;
            $b = 2;
            $c = 3;

            expect(function () use (&$a, &$b, &$c) {
                byRefInvVariadicCorrupt($a, $b, $c);
            })->toThrow(TypeError::class, 'positive-int');
        });
    });

    describe('4. Explicit @param-out Overrides & Unconstrained Controls', function () {
        test('explicit @param-out widens and overrides implicit @param exit check', function () {
            $n = 10;

            byRefInvExplicitParamOutWidens($n);

            expect($n)->toBe(-1);
        });

        test('explicit @param-out mixed opts out of exit enforcement', function () {
            $n = 10;

            byRefInvExplicitParamOutMixedOptOut($n);

            expect($n)->toBe('opted out to mixed');
        });

        test('explicit @param-out Box<Cat> allows swapping Box<Dog> &$box to Box<Cat>', function () {
            /** @var ByRefInvBox<ByRefInvDog> $box */
            $box = new ByRefInvBox(new ByRefInvDog());

            byRefInvExplicitParamOutSwapToCat($box);

            expect($box->item)->toBeInstanceOf(ByRefInvCat::class);
        });

        test('untyped and @param mixed &$val remain unconstrained on exit', function () {
            $a = 42;
            byRefInvMixedParam($a);
            expect($a)->toBe('anything');

            $b = 42;
            byRefInvUntypedParam($b);
            expect($b)->toBe('anything');
        });
    });

    describe('5. OOP Methods, Inherited Contracts & Annotated Closures', function () {
        test('enforces implicit @param-out on standalone class method without inheritance', function () {
            $service = new ByRefInvStandaloneService();
            /** @var ByRefInvBox<ByRefInvDog> $dogBox */
            $dogBox = new ByRefInvBox(new ByRefInvDog());

            expect(function () use ($service, &$dogBox) {
                $service->swapBox($dogBox);
            })->toThrow(TypeError::class, ByRefInvDog::class);
        });

        test('enforces implicit @param-out for interface-inherited @param contract', function () {
            $service = new ByRefInvInheritedService();
            $val = 10;

            expect(function () use ($service, &$val) {
                $service->mutateInherited($val);
            })->toThrow(TypeError::class, 'positive-int');
        });

        test('enforces implicit @param-out using class-level generic template T on method', function () {
            $holder = new ByRefInvGenericHolder(123);
            $val = 456;

            expect(function () use ($holder, &$val) {
                $holder->corruptByRef($val);
            })->toThrow(TypeError::class, 'int');
        });

        test('enforces implicit @param-out on annotated closure with generic object parameter', function () {
            /** @param ByRefInvBox<ByRefInvDog> &$box */
            $swap = function (ByRefInvBox &$box): void {
                $box = new ByRefInvBox(new ByRefInvCat());
            };

            /** @var ByRefInvBox<ByRefInvDog> $dogBox */
            $dogBox = new ByRefInvBox(new ByRefInvDog());

            expect(function () use ($swap, &$dogBox) {
                $swap($dogBox);
            })->toThrow(TypeError::class, ByRefInvDog::class);
        });

        test('enforces implicit @param-out on generic annotated closure with @template T', function () {
            /**
             * @template T
             *
             * @param T &$ref
             */
            $corrupt = function (mixed &$ref): void {
                $ref = 'corrupted inside closure';
            };

            $myInt = 42;

            expect(function () use ($corrupt, &$myInt) {
                $corrupt($myInt);
            })->toThrow(TypeError::class, 'int');
        });
    });
});
