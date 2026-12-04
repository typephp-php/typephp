<?php

declare(strict_types=1);

use PhpParser\Node\Expr\BinaryOp\BitwiseOr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;

final class IntMaskFlagsFixture
{
    public const FLAG_READ = 1;
    public const FLAG_WRITE = 2;
    public const FLAG_LABEL = 'read';
    public const FLAG_STR_NUM_A = '1';
    public const FLAG_STR_NUM_B = '2';
    public const FLAG_FLOAT = 1.5;
    public const FLAG_FLOAT_OUT = 4.0;
    public const FLAG_BOOL = true;
    public const FLAG_ARRAY = [1];
    public const FLAG_NULL = null;
}

enum IntMaskBackedEnumFixture: int
{
    case FLAG_CASE = 1;
}

/**
 * @return int-mask-of<IntMaskFlagsFixture::FLAG_*>
 */
function returnStringFlagInIntMask(): mixed
{
    return IntMaskFlagsFixture::FLAG_LABEL;
}

/**
 * @return int-mask-of<IntMaskFlagsFixture::FLAG_*>
 */
function returnFloatFlagInIntMask(): mixed
{
    return IntMaskFlagsFixture::FLAG_FLOAT;
}

/**
 * @return int-mask-of<IntMaskFlagsFixture::FLAG_*>
 */
function returnBoolFlagInIntMask(): mixed
{
    return IntMaskFlagsFixture::FLAG_BOOL;
}

/**
 * @return int-mask-of<IntMaskFlagsFixture::FLAG_*>
 */
function returnArrayFlagInIntMask(): mixed
{
    return IntMaskFlagsFixture::FLAG_ARRAY;
}

/**
 * @return int-mask-of<IntMaskFlagsFixture::FLAG_*>
 */
function returnBitwiseOrWithStringFlag(): mixed
{
    return IntMaskFlagsFixture::FLAG_STR_NUM_A | IntMaskFlagsFixture::FLAG_STR_NUM_B;
}

/**
 * @return int-mask-of<IntMaskFlagsFixture::FLAG_*>
 */
function returnBitwiseOrWithFloatFlag(): int
{
    return IntMaskFlagsFixture::FLAG_FLOAT_OUT | IntMaskFlagsFixture::FLAG_READ;
}

final class SelfMaskFlagsFixture
{
    public const FLAG_READ = 1;
    public const FLAG_LABEL = 'read';

    /**
     * @return int-mask-of<self::FLAG_*>
     */
    public function returnSelfNonIntFlag(): mixed
    {
        return self::FLAG_LABEL;
    }
}

/**
 * @return int-mask-of<IntMaskFlagsFixture::FLAG_LABEL>
 */
function returnExactStringFlagInIntMask(): mixed
{
    return IntMaskFlagsFixture::FLAG_LABEL;
}

/**
 * @return int-mask-of<IntMaskBackedEnumFixture::FLAG_*>
 */
function returnBackedEnumCaseInIntMask(): mixed
{
    return IntMaskBackedEnumFixture::FLAG_CASE;
}

/**
 * @return int-mask-of<IntMaskFlagsFixture::FLAG_*>
 */
function returnValidIntFlagsMask(): int
{
    return IntMaskFlagsFixture::FLAG_READ | IntMaskFlagsFixture::FLAG_WRITE;
}

describe('ConstantAndEnumEvaluator int-mask-of<Class::PREFIX_*> Soundness', function () {
    beforeEach(function () {
        Config::set(['eliminate_statically_proven_checks' => true]);
    });

    afterEach(function () {
        Config::reset();
    });

    test('does not satisfy int-mask-of when matching constant is string, float, bool, array, or null', function () {
        $maskWildcard = new GenericTypeNode(new IdentifierTypeNode('int-mask-of'), [
            new ConstTypeNode(new ConstFetchNode(IntMaskFlagsFixture::class, 'FLAG_*')),
        ]);
        $maskExactNonInt = new GenericTypeNode(new IdentifierTypeNode('int-mask-of'), [
            new ConstTypeNode(new ConstFetchNode(IntMaskFlagsFixture::class, 'FLAG_LABEL')),
        ]);

        foreach (['FLAG_LABEL', 'FLAG_FLOAT', 'FLAG_BOOL', 'FLAG_ARRAY', 'FLAG_NULL'] as $constName) {
            $fetch = new ClassConstFetch(new Name(IntMaskFlagsFixture::class), new Identifier($constName));
            expect(StaticTypeEvaluator::satisfies($fetch, $maskWildcard, __FILE__))->toBeFalse();
        }

        $labelFetch = new ClassConstFetch(new Name(IntMaskFlagsFixture::class), new Identifier('FLAG_LABEL'));
        expect(StaticTypeEvaluator::satisfies($labelFetch, $maskExactNonInt, __FILE__))->toBeFalse();
    });

    test('does not satisfy int-mask-of when BitwiseOr includes a non-int constant', function () {
        $maskWildcard = new GenericTypeNode(new IdentifierTypeNode('int-mask-of'), [
            new ConstTypeNode(new ConstFetchNode(IntMaskFlagsFixture::class, 'FLAG_*')),
        ]);

        $intFetch = new ClassConstFetch(new Name(IntMaskFlagsFixture::class), new Identifier('FLAG_READ'));
        $strFetch = new ClassConstFetch(new Name(IntMaskFlagsFixture::class), new Identifier('FLAG_LABEL'));
        $floatFetch = new ClassConstFetch(new Name(IntMaskFlagsFixture::class), new Identifier('FLAG_FLOAT'));

        expect(StaticTypeEvaluator::satisfies(new BitwiseOr($intFetch, $strFetch), $maskWildcard, __FILE__))->toBeFalse();
        expect(StaticTypeEvaluator::satisfies(new BitwiseOr($intFetch, $floatFetch), $maskWildcard, __FILE__))->toBeFalse();
    });

    test('does not satisfy int-mask-of when matching symbol is an enum case object', function () {
        $maskEnumWildcard = new GenericTypeNode(new IdentifierTypeNode('int-mask-of'), [
            new ConstTypeNode(new ConstFetchNode(IntMaskBackedEnumFixture::class, 'FLAG_*')),
        ]);

        $enumFetch = new ClassConstFetch(new Name(IntMaskBackedEnumFixture::class), new Identifier('FLAG_CASE'));

        expect(StaticTypeEvaluator::satisfies($enumFetch, $maskEnumWildcard, __FILE__))->toBeFalse();
    });

    test('does not satisfy int-mask-of for unloaded external classes', function () {
        $unloadedClass = 'NonExistentUnloadedFlags_' . bin2hex(random_bytes(4));
        $mask = new GenericTypeNode(new IdentifierTypeNode('int-mask-of'), [
            new ConstTypeNode(new ConstFetchNode('\\' . $unloadedClass, 'FLAG_*')),
        ]);
        $fetch = new ClassConstFetch(new FullyQualified($unloadedClass), new Identifier('FLAG_A'));

        expect(StaticTypeEvaluator::satisfies($fetch, $mask, __FILE__))->toBeFalse();
    });

    test('retains checkReturn and throws TypeError at runtime for non-int constants matching int-mask-of', function () {
        expect(fn () => returnStringFlagInIntMask())
            ->toThrow(TypeError::class, 'must be of type int (bitmask)')
        ;

        expect(fn () => returnFloatFlagInIntMask())
            ->toThrow(TypeError::class, 'must be of type int (bitmask)')
        ;

        expect(fn () => returnBoolFlagInIntMask())
            ->toThrow(TypeError::class, 'must be of type int (bitmask)')
        ;

        expect(fn () => returnArrayFlagInIntMask())
            ->toThrow(TypeError::class, 'must be of type int (bitmask)')
        ;

        expect(fn () => returnBitwiseOrWithStringFlag())
            ->toThrow(TypeError::class, 'must be of type int (bitmask)')
        ;

        expect(fn () => returnBitwiseOrWithFloatFlag())
            ->toThrow(TypeError::class, 'must be a valid bitmask combination')
        ;

        expect(fn () => (new SelfMaskFlagsFixture())->returnSelfNonIntFlag())
            ->toThrow(TypeError::class, 'must be of type int (bitmask)')
        ;

        expect(fn () => returnExactStringFlagInIntMask())
            ->toThrow(TypeError::class, 'must be of type int (bitmask)')
        ;

        expect(fn () => returnBackedEnumCaseInIntMask())
            ->toThrow(TypeError::class, 'must be of type int (bitmask)')
        ;
    });

    test('still eliminates int-mask-of checks for genuine loaded integer constants and bitwise ORs', function () {
        $maskWildcard = new GenericTypeNode(new IdentifierTypeNode('int-mask-of'), [
            new ConstTypeNode(new ConstFetchNode(IntMaskFlagsFixture::class, 'FLAG_*')),
        ]);

        $readFetch = new ClassConstFetch(new Name(IntMaskFlagsFixture::class), new Identifier('FLAG_READ'));
        $writeFetch = new ClassConstFetch(new Name(IntMaskFlagsFixture::class), new Identifier('FLAG_WRITE'));

        expect(StaticTypeEvaluator::satisfies($readFetch, $maskWildcard, __FILE__))->toBeTrue();
        expect(StaticTypeEvaluator::satisfies(new BitwiseOr($readFetch, $writeFetch), $maskWildcard, __FILE__))->toBeTrue();
        expect(returnValidIntFlagsMask())->toBe(3);

        $transformed = StreamWrapper::transformSource((string) file_get_contents(__FILE__), __FILE__);
        preg_match('/function returnValidIntFlagsMask\b.*?\{(.*?)\}/s', $transformed, $matches);
        expect($matches[1] ?? '')->not->toContain('checkReturn');
    });
});
