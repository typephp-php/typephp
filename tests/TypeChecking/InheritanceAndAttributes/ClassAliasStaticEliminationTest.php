<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\InheritanceAndAttributes;

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;

final class ShadowedAliasClass
{
}

final class ExpectedAliasTargetClass
{
}

/**
 * @template T
 */
final class AliasedGenericHolder
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }
}

/**
 * @phpstan-type PositiveId positive-int
 * @phpstan-type ShadowedAliasClass ExpectedAliasTargetClass
 * @phpstan-type IntHolder AliasedGenericHolder<int>
 */
final class ClassAliasEliminationFixture
{
    /**
     * @var PositiveId
     */
    public const VALID_ID = 42;

    /**
     * @var PositiveId
     */
    public int $defaultId = 10;

    public function assignShadowedAliasWithOriginalClass(): object
    {
        /** @var ShadowedAliasClass $item */
        $item = new ShadowedAliasClass();

        return $item;
    }

    public function instantiateAliasedGenericWithInvalidArg(): object
    {
        /** @var IntHolder $holder */
        $holder = new AliasedGenericHolder('not_an_int');

        return $holder;
    }

    public function assignInvalidLocalAlias(): int
    {
        /** @var PositiveId $id */
        $id = -5;

        return $id;
    }
}

describe('Class-Level Type Alias Expansion Before Static Elimination in ContractVisitor', function () {
    test('does not falsely eliminate new ClassName() when a class-level @phpstan-type alias shadows that class name', function () {
        $fixture = new ClassAliasEliminationFixture();

        expect(fn () => $fixture->assignShadowedAliasWithOriginalClass())
            ->toThrow(TypeError::class, 'ExpectedAliasTargetClass')
        ;
    });

    test('pre-binds pending generic constructor arguments when inline @var uses a class-level generic alias', function () {
        $fixture = new ClassAliasEliminationFixture();

        expect(fn () => $fixture->instantiateAliasedGenericWithInvalidArg())
            ->toThrow(TypeError::class)
        ;
    });

    test('instruments class constant closures typed via a class-level callable alias', function () {
        $source = <<<'PHP'
<?php

namespace App\AliasConstClosure;

/**
 * @phpstan-type PosCallback callable(positive-int): positive-int
 */
final class CallbackConstFixture
{
    /**
     * @var PosCallback
     */
    public const STEP_CALLBACK = static function (int $n): int {
        return $n - 10;
    };
}

return CallbackConstFixture::STEP_CALLBACK;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_class_alias_const_closure.php');

        expect($transformed)->toContain('RuntimeTypeChecker::checkConstantClosureParam')
            ->and($transformed)->toContain('RuntimeTypeChecker::checkConstantClosureReturn')
            ->and($transformed)->toContain("'App\\AliasConstClosure\\CallbackConstFixture::STEP_CALLBACK'")
            ->and($transformed)->toContain("'positive-int'")
        ;

        if (\PHP_VERSION_ID >= 80500) {
            $tmpFile = sys_get_temp_dir() . '/typephp_const_closure_' . bin2hex(random_bytes(8)) . '.php';
            file_put_contents($tmpFile, $transformed);

            try {
                /** @var callable(int): int $cb */
                $cb = require $tmpFile;
            } finally {
                @unlink($tmpFile);
            }

            expect($cb(15))->toBe(5);
            expect(fn () => $cb(-1))->toThrow(TypeError::class, 'Argument $n');
            expect(fn () => $cb(5))->toThrow(TypeError::class, 'Return value');
        }
    });

    test('eliminates statically proven checks on aliased constants, property defaults, and local @var assignments while keeping unproven ones', function () {
        $source = <<<'PHP'
<?php

namespace App\AliasElim;

/**
 * @phpstan-type PositiveId positive-int
 */
final class AliasElimSample
{
    /** @var PositiveId */
    public const PROVEN_CONST = 42;

    /** @var PositiveId */
    public const UNPROVEN_CONST = -1;

    /** @var PositiveId */
    public int $provenProp = 10;

    /** @var PositiveId */
    public int $unprovenProp = 0;

    public function run(): void
    {
        /** @var PositiveId $provenLocal */
        $provenLocal = 100;

        /** @var PositiveId $unprovenLocal */
        $unprovenLocal = -5;
    }
}
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_class_alias_elim.php');

        expect($transformed)->not()->toContain("'App\\AliasElim\\AliasElimSample::PROVEN_CONST'")
            ->and($transformed)->toContain("'App\\AliasElim\\AliasElimSample::UNPROVEN_CONST'")
            ->and($transformed)->not()->toContain("'provenProp'")
            ->and($transformed)->toContain("'unprovenProp'")
            ->and($transformed)->not()->toContain("'provenLocal'")
            ->and($transformed)->toContain("'unprovenLocal'")
        ;

        $fixture = new ClassAliasEliminationFixture();
        expect(fn () => $fixture->assignInvalidLocalAlias())->toThrow(TypeError::class);
    });
});
