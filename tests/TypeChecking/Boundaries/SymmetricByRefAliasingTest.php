<?php

declare(strict_types=1);

class SymmetricRefBox
{
    /**
     * @var int
     */
    public $value;
}

class SymmetricRefPositiveBox
{
    /**
     * @var positive-int
     */
    public $value;
}

class SymmetricRefStaticBox
{
    /**
     * @var int
     */
    public static $value = 0;

    /**
     * @var positive-int
     */
    public static $count = 1;
}

/**
 * @template T
 */
class SymmetricRefGenericBox
{
    /**
     * @var T
     */
    public $value;
}

class SymmetricRefArrayHolder
{
    /**
     * @var list<positive-int>
     */
    public array $scores = [10];
}

describe('Symmetric By-Reference Aliasing ($target = &$var)', function () {
    beforeEach(function () {
        SymmetricRefStaticBox::$value = 0;
        SymmetricRefStaticBox::$count = 1;
    });

    describe('Instance Property on LHS ($obj->prop = &$var)', function () {
        test('allows valid mutations through the aliased variable and reflects them on the property', function () {
            $box = new SymmetricRefBox();
            $myVar = 42;

            $box->value = &$myVar;
            expect($box->value)->toBe(42);

            $myVar = 100;
            expect($myVar)->toBe(100)
                ->and($box->value)->toBe(100)
            ;
        });

        test('throws TypeError when initial RHS value violates property contract during reference assignment', function () {
            $box = new SymmetricRefBox();
            $myVar = 'not an int';

            $thrown = null;

            try {
                $box->value = &$myVar;
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($box->value)->toBeNull()
            ;
        });

        test('throws TypeError when mutating RHS variable to an invalid type after $box->value = &$myVar', function () {
            $box = new SymmetricRefBox();
            $myVar = 42;

            $box->value = &$myVar;
            expect($box->value)->toBe(42);

            $thrown = null;

            try {
                $myVar = 'I am a string now!';
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($myVar)->toBe(42)
                ->and($box->value)->toBe(42)
            ;
        });

        test('enforces property contract on compound assignments and decrements of the aliased variable', function () {
            $box = new SymmetricRefPositiveBox();
            $n = 1;

            $box->value = &$n;
            expect($box->value)->toBe(1);

            $thrownCompound = null;

            try {
                $n -= 5;
            } catch (TypeError $e) {
                $thrownCompound = $e;
            }

            expect($thrownCompound)->toBeInstanceOf(TypeError::class)
                ->and($thrownCompound?->getMessage())->toContain('positive-int')
                ->and($n)->toBe(1)
                ->and($box->value)->toBe(1)
            ;

            $thrownDec = null;

            try {
                $n--;
            } catch (TypeError $e) {
                $thrownDec = $e;
            }

            expect($thrownDec)->toBeInstanceOf(TypeError::class)
                ->and($thrownDec?->getMessage())->toContain('positive-int')
                ->and($n)->toBe(1)
                ->and($box->value)->toBe(1)
            ;
        });

        test('enforces generic class property contract when mutating RHS variable aliased to $genericBox->value', function () {
            /** @var SymmetricRefGenericBox<int> $box */
            $box = new SymmetricRefGenericBox();
            $myVar = 42;

            $box->value = &$myVar;
            expect($box->value)->toBe(42);

            $thrown = null;

            try {
                $myVar = 'wrong generic type';
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($myVar)->toBe(42)
                ->and($box->value)->toBe(42)
            ;
        });

        test('preserves existing reverse direction ($myVar = &$box->value) enforcement', function () {
            $box = new SymmetricRefBox();
            $box->value = 42;
            $myVar = &$box->value;

            $thrown = null;

            try {
                $myVar = 'invalid reverse mutation';
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($myVar)->toBe(42)
                ->and($box->value)->toBe(42)
            ;
        });
    });

    describe('Static Property on LHS (ClassName::$prop = &$var)', function () {
        test('throws TypeError when mutating RHS variable aliased to a static property', function () {
            $myVar = 42;
            SymmetricRefStaticBox::$value = &$myVar;

            $myVar = 99;
            expect(SymmetricRefStaticBox::$value)->toBe(99);

            $thrown = null;

            try {
                $myVar = 'invalid static value';
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($myVar)->toBe(99)
                ->and(SymmetricRefStaticBox::$value)->toBe(99)
            ;
        });

        test('enforces positive-int contract on compound mutation of static property alias', function () {
            $count = 5;
            SymmetricRefStaticBox::$count = &$count;

            $thrown = null;

            try {
                $count -= 10;
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('positive-int')
                ->and($count)->toBe(5)
                ->and(SymmetricRefStaticBox::$count)->toBe(5)
            ;
        });
    });

    describe('Typed Local Variable on LHS (@var Type $a; $a = &$b)', function () {
        test('throws TypeError when mutating untyped RHS variable aliased by a @var-typed LHS variable', function () {
            /** @var int $a */
            $a = 10;
            $b = 20;

            $a = &$b;
            expect($a)->toBe(20);

            $thrown = null;

            try {
                $b = 'corrupted via $b';
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($a)->toBe(20)
                ->and($b)->toBe(20)
            ;
        });

        test('enforces both contracts when two @var-typed variables with different refinements are aliased', function () {
            /** @var int $a */
            $a = 10;
            /** @var positive-int $b */
            $b = 20;

            $a = &$b;

            // Negative int satisfies $a (@var int) but violates $b (@var positive-int)
            $thrown = null;

            try {
                $a = -5;
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('positive-int')
                ->and($a)->toBe(20)
                ->and($b)->toBe(20)
            ;
        });
    });

    describe('Typed Array, Shape, and Property Array Dim on LHS', function () {
        test('throws TypeError when mutating RHS variable aliased to a typed local list element', function () {
            /** @var list<positive-int> $items */
            $items = [10];
            $val = 20;

            $items[0] = &$val;
            expect($items[0])->toBe(20);

            $thrown = null;

            try {
                $val = -5;
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('positive-int')
                ->and($val)->toBe(20)
                ->and($items[0])->toBe(20)
            ;
        });

        test('throws TypeError when mutating RHS variable aliased to a local array shape key', function () {
            /** @var array{id: positive-int, name: non-empty-string} $user */
            $user = ['id' => 1, 'name' => 'Alice'];
            $id = 2;

            $user['id'] = &$id;
            expect($user['id'])->toBe(2);

            $thrown = null;

            try {
                $id = 0;
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('positive-int')
                ->and($id)->toBe(2)
                ->and($user['id'])->toBe(2)
            ;
        });

        test('throws TypeError when mutating RHS variable aliased to an object property array element', function () {
            $holder = new SymmetricRefArrayHolder();
            $score = 50;

            $holder->scores[0] = &$score;
            expect($holder->scores[0])->toBe(50);

            $thrown = null;

            try {
                $score = -1;
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('positive-int')
                ->and($score)->toBe(50)
                ->and($holder->scores[0])->toBe(50)
            ;
        });
    });

    describe('Multiple Contracts and Transitive Reference Chains', function () {
        test('enforces all bound property contracts when multiple properties alias the same variable', function () {
            $intBox = new SymmetricRefBox();
            $posBox = new SymmetricRefPositiveBox();
            $shared = 10;

            $intBox->value = &$shared;
            $posBox->value = &$shared;

            // -5 satisfies $intBox->value (int), but MUST fail $posBox->value (positive-int)
            $thrown = null;

            try {
                $shared = -5;
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('positive-int')
                ->and($shared)->toBe(10)
                ->and($intBox->value)->toBe(10)
                ->and($posBox->value)->toBe(10)
            ;
        });

        test('enforces both local @var contract and bound property contract on the same variable', function () {
            /** @var int $shared */
            $shared = 10;
            $posBox = new SymmetricRefPositiveBox();

            $posBox->value = &$shared;

            // -5 satisfies @var int on $shared, but MUST fail $posBox->value (positive-int)
            $thrown = null;

            try {
                $shared = -5;
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('positive-int')
                ->and($shared)->toBe(10)
                ->and($posBox->value)->toBe(10)
            ;
        });

        test('enforces property contract across forward transitive chain ($box->value = &$a; $b = &$a)', function () {
            $box = new SymmetricRefBox();
            $a = 42;

            $box->value = &$a;
            $b = &$a;

            $thrown = null;

            try {
                $b = 'corrupted transitively';
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($a)->toBe(42)
                ->and($b)->toBe(42)
                ->and($box->value)->toBe(42)
            ;
        });

        test('enforces property contract across pre-existing transitive chain ($b = &$a; $box->value = &$a)', function () {
            $box = new SymmetricRefBox();
            $a = 42;
            $b = &$a;

            $box->value = &$a;

            $thrown = null;

            try {
                $b = 'corrupted via pre-existing alias';
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($a)->toBe(42)
                ->and($b)->toBe(42)
                ->and($box->value)->toBe(42)
            ;
        });
    });

    describe('Closure Captures of Aliased Variables', function () {
        test('enforces property contract when aliased variable is captured by reference via use (&$var)', function () {
            $box = new SymmetricRefBox();
            $myVar = 42;
            $box->value = &$myVar;

            $mutator = function () use (&$myVar) {
                $myVar = 'corrupted inside closure';
            };

            expect($mutator)->toThrow(TypeError::class, 'int');
            expect($myVar)->toBe(42)
                ->and($box->value)->toBe(42)
            ;
        });

        test('enforces generic property alias captured by reference via use (&$ref)', function () {
            /** @var SymmetricRefGenericBox<positive-int> $box */
            $box = new SymmetricRefGenericBox();
            $box->value = 10;
            $ref = &$box->value;

            $mutator = function () use (&$ref) {
                $ref = -5;
            };

            expect($mutator)->toThrow(TypeError::class, 'positive-int');
            expect($ref)->toBe(10)
                ->and($box->value)->toBe(10)
            ;
        });

        test('does not enforce property alias when variable is captured by value via use ($var)', function () {
            $box = new SymmetricRefBox();
            $myVar = 42;
            $box->value = &$myVar;

            $byValClosure = function () use ($myVar): string {
                $myVar = 'local copy only';

                return $myVar;
            };

            expect($byValClosure())->toBe('local copy only')
                ->and($myVar)->toBe(42)
                ->and($box->value)->toBe(42)
            ;
        });
    });

    describe('Reference Detachment (Breaking the Alias)', function () {
        test('detaches variable when rebound by reference to another variable ($myVar = &$other)', function () {
            $box = new SymmetricRefBox();
            $myVar = 42;
            $box->value = &$myVar;

            $other = 'free string';
            $myVar = &$other;
            $myVar = 'updated string';

            expect($myVar)->toBe('updated string')
                ->and($other)->toBe('updated string')
                ->and($box->value)->toBe(42)
            ;
        });

        test('detaches variable after unset($myVar)', function () {
            $box = new SymmetricRefBox();
            $myVar = 42;
            $box->value = &$myVar;

            unset($myVar);
            $myVar = 'reborn as string';

            expect($myVar)->toBe('reborn as string')
                ->and($box->value)->toBe(42)
            ;
        });

        test('detaches old variable and tracks new variable when property is rebound ($box->value = &$other)', function () {
            $box = new SymmetricRefBox();
            $first = 42;
            $second = 99;

            $box->value = &$first;
            $box->value = &$second;

            $first = 'detached safely';
            expect($first)->toBe('detached safely')
                ->and($box->value)->toBe(99)
            ;

            $thrown = null;

            try {
                $second = 'should fail on rebound variable';
            } catch (TypeError $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TypeError::class)
                ->and($thrown?->getMessage())->toContain('int')
                ->and($second)->toBe(99)
                ->and($box->value)->toBe(99)
            ;
        });
    });
});
