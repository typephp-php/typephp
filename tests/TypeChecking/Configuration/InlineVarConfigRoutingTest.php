<?php

declare(strict_types=1);

use TypePHP\TypePHP;

trait InlineConfigRoutingTestTrait
{
}

enum InlineConfigRoutingTestEnum
{
    case A;
}

final class InlineConfigRoutingHolder
{
    /**
     * @var non-empty-list<int>
     */
    public mixed $nonEmptyIntList = null;

    /**
     * @var class-string
     */
    public mixed $classString = null;
}

/**
 * @template T
 */
final class InlineConfigRoutingGenericBox
{
    /**
     * @var T
     */
    public mixed $value = null;

    /**
     * @param T $value
     */
    public function set(mixed $value): void
    {
        $this->value = $value;
    }
}

function testInlineRoutingNonEmptyArray(mixed $val): mixed
{
    /** @var non-empty-array $x */
    $x = $val;

    return $x;
}

function testInlineRoutingNonEmptyList(mixed $val): mixed
{
    /** @var non-empty-list $x */
    $x = $val;

    return $x;
}

function testInlineRoutingGenericNonEmptyList(mixed $val): mixed
{
    /** @var non-empty-list<int> $x */
    $x = $val;

    return $x;
}

function testInlineRoutingGenericNonEmptyArray(mixed $val): mixed
{
    /** @var non-empty-array<string, int> $x */
    $x = $val;

    return $x;
}

function testInlineRoutingNonEmptyCallableList(mixed $val): mixed
{
    /** @var non-empty-list<callable(int): string> $callbacks */
    $callbacks = $val;

    return $callbacks;
}

function testInlineRoutingNumber(mixed $val): mixed
{
    /** @var number $x */
    $x = $val;

    return $x;
}

function testInlineRoutingLiteralString(mixed $val): mixed
{
    /** @var literal-string $x */
    $x = $val;

    return $x;
}

function testInlineRoutingTruthyString(mixed $val): mixed
{
    /** @var truthy-string $x */
    $x = $val;

    return $x;
}

function testInlineRoutingNonFalsyString(mixed $val): mixed
{
    /** @var non-falsy-string $x */
    $x = $val;

    return $x;
}

function testInlineRoutingFalsey(mixed $val): mixed
{
    /** @var falsey $x */
    $x = $val;

    return $x;
}

function testInlineRoutingClassString(mixed $val): mixed
{
    /** @var class-string $x */
    $x = $val;

    return $x;
}

function testInlineRoutingInterfaceString(mixed $val): mixed
{
    /** @var interface-string $x */
    $x = $val;

    return $x;
}

function testInlineRoutingTraitString(mixed $val): mixed
{
    /** @var trait-string $x */
    $x = $val;

    return $x;
}

function testInlineRoutingEnumString(mixed $val): mixed
{
    /** @var enum-string $x */
    $x = $val;

    return $x;
}

function testInlineRoutingCallableString(mixed $val): mixed
{
    /** @var callable-string $x */
    $x = $val;

    return $x;
}

function testInlineRoutingIntRange(mixed $val): mixed
{
    /** @var int<1, 10> $x */
    $x = $val;

    return $x;
}

function testInlineRoutingIntMask(mixed $val): mixed
{
    /** @var int-mask<1, 2, 4> $x */
    $x = $val;

    return $x;
}

function testInlineRoutingGenericClassString(mixed $val): mixed
{
    /** @var class-string<Throwable> $x */
    $x = $val;

    return $x;
}

function testInlineRoutingKeyOf(mixed $val): mixed
{
    /** @var key-of<array{a: int, b: int}> $x */
    $x = $val;

    return $x;
}

function testInlineRoutingStdClass(mixed $val): mixed
{
    /** @var stdClass $x */
    $x = $val;

    return $x;
}

describe('InlineChecker Config Routing (inline_vars)', function () {
    $originalInlineVars = null;

    beforeEach(function () use (&$originalInlineVars) {
        $originalInlineVars = TypePHP::getConfig()['inline_vars'];
    });

    afterEach(function () use (&$originalInlineVars) {
        TypePHP::setConfig(['inline_vars' => $originalInlineVars]);
    });

    describe('Array Refinements (non-empty-array, non-empty-list)', function () {
        test('enforces non-empty-array and non-empty-list when only arrays (+ properties) are enabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'arrays' => true,
                    'scalars' => false,
                    'objects' => false,
                    'generics' => false,
                    'callables' => false,
                ],
            ]);

            expect(testInlineRoutingNonEmptyArray(['a' => 1]))->toBe(['a' => 1]);
            expect(testInlineRoutingNonEmptyList([1, 2]))->toBe([1, 2]);
            expect(testInlineRoutingGenericNonEmptyList([1, 2]))->toBe([1, 2]);
            expect(testInlineRoutingGenericNonEmptyArray(['a' => 1]))->toBe(['a' => 1]);

            expect(fn () => testInlineRoutingNonEmptyArray([]))
                ->toThrow(TypeError::class, 'Variable $x must be of type non-empty-array')
            ;

            expect(fn () => testInlineRoutingNonEmptyList([]))
                ->toThrow(TypeError::class, 'Variable $x must be of type non-empty-list')
            ;

            expect(fn () => testInlineRoutingGenericNonEmptyList([]))
                ->toThrow(TypeError::class, 'Variable $x must be a non-empty list')
            ;

            expect(fn () => testInlineRoutingGenericNonEmptyList(['bad']))
                ->toThrow(TypeError::class, 'Variable $x[0] must be of type int')
            ;

            expect(fn () => testInlineRoutingGenericNonEmptyArray(['a' => 'bad']))
                ->toThrow(TypeError::class, "Variable \$x['a'] must be of type int")
            ;

            $holder = new InlineConfigRoutingHolder();
            expect(fn () => $holder->nonEmptyIntList = ['bad'])
                ->toThrow(TypeError::class, 'Property InlineConfigRoutingHolder::$nonEmptyIntList[0] must be of type int')
            ;
        });

        test('does not downgrade generic non-empty-list/non-empty-array element types when generics is disabled and objects is enabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'arrays' => true,
                    'objects' => true,
                    'generics' => false,
                    'scalars' => false,
                    'callables' => false,
                ],
            ]);

            expect(fn () => testInlineRoutingGenericNonEmptyList(['not-an-int']))
                ->toThrow(TypeError::class, 'Variable $x[0] must be of type int')
            ;

            expect(fn () => testInlineRoutingGenericNonEmptyArray(['a' => 'not-an-int']))
                ->toThrow(TypeError::class, "Variable \$x['a'] must be of type int")
            ;
        });

        test('skips non-empty-array and non-empty-list when arrays is disabled even if objects and generics are enabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'arrays' => false,
                    'objects' => true,
                    'generics' => true,
                    'scalars' => false,
                    'callables' => false,
                ],
            ]);

            expect(testInlineRoutingNonEmptyArray([]))->toBe([]);
            expect(testInlineRoutingNonEmptyList([]))->toBe([]);
            expect(testInlineRoutingGenericNonEmptyList(['bad']))->toBe(['bad']);
            expect(testInlineRoutingGenericNonEmptyArray(['a' => 'bad']))->toBe(['a' => 'bad']);

            // Sanity check: actual object types are still enforced
            expect(fn () => testInlineRoutingStdClass('not-an-object'))
                ->toThrow(TypeError::class, 'Variable $x must be of type stdClass')
            ;
        });

        test('wraps callables inside non-empty-list<callable(...)>', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'arrays' => true,
                    'callables' => true,
                    'objects' => false,
                    'generics' => false,
                    'scalars' => false,
                ],
            ]);

            $callbacks = testInlineRoutingNonEmptyCallableList([
                static fn ($n) => (string) $n,
            ]);

            expect($callbacks[0](42))->toBe('42');
            expect(fn () => $callbacks[0]('not-an-int'))
                ->toThrow(TypeError::class, 'must be of type int')
            ;
        });
    });

    describe('Scalar Refinement Identifiers', function () {
        test('enforces all scalar refinement identifiers when only scalars (+ properties) are enabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'scalars' => true,
                    'arrays' => false,
                    'objects' => false,
                    'generics' => false,
                    'callables' => false,
                ],
            ]);

            // Valid values pass
            expect(testInlineRoutingNumber(3.14))->toBe(3.14);
            expect(testInlineRoutingLiteralString('abc'))->toBe('abc');
            expect(testInlineRoutingTruthyString('yes'))->toBe('yes');
            expect(testInlineRoutingNonFalsyString('yes'))->toBe('yes');
            expect(testInlineRoutingFalsey(''))->toBe('');
            expect(testInlineRoutingClassString(stdClass::class))->toBe(stdClass::class);
            expect(testInlineRoutingInterfaceString(Throwable::class))->toBe(Throwable::class);
            expect(testInlineRoutingTraitString(InlineConfigRoutingTestTrait::class))->toBe(InlineConfigRoutingTestTrait::class);
            expect(testInlineRoutingEnumString(InlineConfigRoutingTestEnum::class))->toBe(InlineConfigRoutingTestEnum::class);
            expect(testInlineRoutingCallableString('strlen'))->toBe('strlen');

            // Invalid values throw
            expect(fn () => testInlineRoutingNumber('not-a-number'))
                ->toThrow(TypeError::class, 'Variable $x must be of type number')
            ;
            expect(fn () => testInlineRoutingLiteralString(123))
                ->toThrow(TypeError::class, 'Variable $x must be of type literal-string')
            ;
            expect(fn () => testInlineRoutingTruthyString('0'))
                ->toThrow(TypeError::class, 'Variable $x must be of type truthy-string')
            ;
            expect(fn () => testInlineRoutingNonFalsyString('0'))
                ->toThrow(TypeError::class, 'Variable $x must be of type non-falsy-string')
            ;
            expect(fn () => testInlineRoutingFalsey('truthy'))
                ->toThrow(TypeError::class, 'Variable $x must be of type falsey')
            ;
            expect(fn () => testInlineRoutingClassString('NotARealClass'))
                ->toThrow(TypeError::class, 'Variable $x must be of type class-string')
            ;
            expect(fn () => testInlineRoutingInterfaceString(stdClass::class))
                ->toThrow(TypeError::class, 'Variable $x must be of type interface-string')
            ;
            expect(fn () => testInlineRoutingTraitString(stdClass::class))
                ->toThrow(TypeError::class, 'Variable $x must be of type trait-string')
            ;
            expect(fn () => testInlineRoutingEnumString(stdClass::class))
                ->toThrow(TypeError::class, 'Variable $x must be of type enum-string')
            ;
            expect(fn () => testInlineRoutingCallableString('not_a_real_callable_fn'))
                ->toThrow(TypeError::class, 'Variable $x must be of type callable-string')
            ;

            $holder = new InlineConfigRoutingHolder();
            expect(fn () => $holder->classString = 'NotARealClass')
                ->toThrow(TypeError::class, 'Property InlineConfigRoutingHolder::$classString must be of type class-string')
            ;
        });

        test('skips all scalar refinement identifiers when scalars is disabled even if objects is enabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'scalars' => false,
                    'objects' => true,
                    'arrays' => false,
                    'generics' => false,
                    'callables' => false,
                ],
            ]);

            expect(testInlineRoutingNumber('not-a-number'))->toBe('not-a-number');
            expect(testInlineRoutingLiteralString(123))->toBe(123);
            expect(testInlineRoutingTruthyString('0'))->toBe('0');
            expect(testInlineRoutingNonFalsyString('0'))->toBe('0');
            expect(testInlineRoutingFalsey('truthy'))->toBe('truthy');
            expect(testInlineRoutingClassString('NotARealClass'))->toBe('NotARealClass');
            expect(testInlineRoutingInterfaceString(stdClass::class))->toBe(stdClass::class);
            expect(testInlineRoutingTraitString(stdClass::class))->toBe(stdClass::class);
            expect(testInlineRoutingEnumString(stdClass::class))->toBe(stdClass::class);
            expect(testInlineRoutingCallableString('not_a_real_callable_fn'))->toBe('not_a_real_callable_fn');
        });
    });

    describe('Scalar Generic Refinements (int<min, max>, int-mask, class-string<T>, key-of)', function () {
        test('enforces scalar generics when only scalars is enabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'scalars' => true,
                    'objects' => false,
                    'generics' => false,
                    'arrays' => false,
                    'callables' => false,
                ],
            ]);

            expect(testInlineRoutingIntRange(5))->toBe(5);
            expect(testInlineRoutingIntMask(3))->toBe(3);
            expect(testInlineRoutingGenericClassString(RuntimeException::class))->toBe(RuntimeException::class);
            expect(testInlineRoutingKeyOf('a'))->toBe('a');

            expect(fn () => testInlineRoutingIntRange(99))
                ->toThrow(TypeError::class, 'Variable $x must be <= 10')
            ;
            expect(fn () => testInlineRoutingIntMask(8))
                ->toThrow(TypeError::class, 'Variable $x must be a valid bitmask combination')
            ;
            expect(fn () => testInlineRoutingGenericClassString(stdClass::class))
                ->toThrow(TypeError::class, 'Variable $x must be a class-string of Throwable')
            ;
            expect(fn () => testInlineRoutingKeyOf('c'))
                ->toThrow(TypeError::class, 'Variable $x must be a key of the specified array shape')
            ;
        });

        test('does not strip scalar generic parameters when generics is disabled and objects is enabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'scalars' => true,
                    'objects' => true,
                    'generics' => false,
                    'arrays' => false,
                    'callables' => false,
                ],
            ]);

            expect(fn () => testInlineRoutingIntRange(99))
                ->toThrow(TypeError::class, 'Variable $x must be <= 10')
            ;
            expect(fn () => testInlineRoutingIntMask(8))
                ->toThrow(TypeError::class, 'Variable $x must be a valid bitmask combination')
            ;
            expect(fn () => testInlineRoutingGenericClassString(stdClass::class))
                ->toThrow(TypeError::class, 'Variable $x must be a class-string of Throwable')
            ;
            expect(fn () => testInlineRoutingKeyOf('c'))
                ->toThrow(TypeError::class, 'Variable $x must be a key of the specified array shape')
            ;
        });

        test('skips scalar generics when scalars is disabled even if generics is enabled', function () {
            TypePHP::setConfig([
                'inline_vars' => [
                    'properties' => true,
                    'scalars' => false,
                    'generics' => true,
                    'objects' => false,
                    'arrays' => false,
                    'callables' => false,
                ],
            ]);

            expect(testInlineRoutingIntRange(99))->toBe(99);
            expect(testInlineRoutingIntMask(8))->toBe(8);
            expect(testInlineRoutingGenericClassString(stdClass::class))->toBe(stdClass::class);
            expect(testInlineRoutingKeyOf('c'))->toBe('c');
        });
    });

    describe('SpecialTypeResolver Built-in Keyword Recognition', function () {
        test('recognizes non-falsy-string and pure-callable as built-in keywords when binding generic instances', function () {
            /** @var InlineConfigRoutingGenericBox<non-falsy-string> $box */
            $box = new InlineConfigRoutingGenericBox();

            $box->set('valid');
            expect($box->value)->toBe('valid');

            expect(fn () => $box->set('0'))
                ->toThrow(TypeError::class, 'must be of type non-falsy-string')
            ;

            expect(\TypePHP\Internal\Resolver\SpecialTypeResolver::isBuiltInTypeKeyword('non-falsy-string'))->toBeTrue();
            expect(\TypePHP\Internal\Resolver\SpecialTypeResolver::isBuiltInTypeKeyword('pure-callable'))->toBeTrue();
            expect(\TypePHP\Internal\Resolver\SpecialTypeResolver::isBuiltInTypeKeyword('non-empty-array-list'))->toBeTrue();
        });
    });
});
