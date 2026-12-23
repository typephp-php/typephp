<?php

declare(strict_types=1);

use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\TypePHP;

/**
 * @template T
 */
interface FixtureEnumLabelProvider
{
    /**
     * @return T
     */
    public function label(): mixed;
}

/**
 * @implements FixtureEnumLabelProvider<string>
 */
enum FixtureLabeledStatus: string implements FixtureEnumLabelProvider
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function label(): mixed
    {
        return $this->value;
    }

    /**
     * @template T
     *
     * @param T $value
     * @param T $default
     *
     * @return T
     */
    public function echoSame(mixed $value, mixed $default): mixed
    {
        return $default;
    }
}

/**
 * @template T
 */
trait FixtureEnumGenericTrait
{
    /**
     * @param T $item
     */
    public function acceptItem(mixed $item): void
    {
    }
}

/**
 * @use FixtureEnumGenericTrait<int>
 */
enum FixtureEnumUsingGenericTrait
{
    use FixtureEnumGenericTrait;
    case A;
}

trait FixtureEnumOverrideTrait
{
    /**
     * @return positive-int
     */
    public function score(): int
    {
        return 1;
    }

    /**
     * @param positive-int $n
     */
    public function takesPositive(int $n): int
    {
        return $n;
    }
}

enum FixtureEnumWithTraitOverride
{
    use FixtureEnumOverrideTrait;
    case A;

    public function score(): int
    {
        return -5;
    }

    public function takesPositive(int $n): int
    {
        return $n;
    }
}

/**
 * @template T of class-string
 */
class FixtureEnumClassStringHolder
{
}

/**
 * @template-covariant T
 */
class FixtureEnumCovariantBox
{
}

/**
 * @param FixtureEnumLabelProvider<string> $provider
 */
function acceptStringLabelProvider(FixtureEnumLabelProvider $provider): mixed
{
    return $provider->label();
}

/**
 * @param FixtureEnumLabelProvider<int> $provider
 */
function acceptIntLabelProvider(FixtureEnumLabelProvider $provider): mixed
{
    return $provider->label();
}

/**
 * @param FixtureEnumCovariantBox<class-string> $box
 */
function acceptCovariantClassStringBox(FixtureEnumCovariantBox $box): void
{
}

describe('Generics and Contracts on Enums', function () {
    // --- Red-phase tests (expected to FAIL before fix) ---

    test('rejects trait return contract violation when enum overrides trait method without docblock', function () {
        expect(fn () => FixtureEnumWithTraitOverride::A->score())
            ->toThrow(TypePHPTypeError::class, 'positive-int')
        ;
    });

    test('rejects trait param contract violation when enum overrides trait method without docblock', function () {
        expect(fn () => FixtureEnumWithTraitOverride::A->takesPositive(-1))
            ->toThrow(TypePHPTypeError::class, 'positive-int')
        ;
    });

    test('treats enum-string as a subtype of class-string in variance checks', function () {
        expect(TemplateManager::checkVariance(
            new IdentifierTypeNode('enum-string'),
            new IdentifierTypeNode('class-string'),
            GenericTypeNode::VARIANCE_COVARIANT
        ))->toBeTrue();

        expect(TemplateManager::checkVariance(
            new IdentifierTypeNode('class-string'),
            new IdentifierTypeNode('enum-string'),
            GenericTypeNode::VARIANCE_CONTRAVARIANT
        ))->toBeTrue();
    });

    test('allows enum-string for class-string upper bound and covariant generic container', function () {
        /** @var FixtureEnumClassStringHolder<enum-string> $holder */
        $holder = new FixtureEnumClassStringHolder();
        expect(TypePHP::getGenericType($holder))->toBe('enum-string');

        /** @var FixtureEnumCovariantBox<enum-string> $enumBox */
        $enumBox = new FixtureEnumCovariantBox();
        acceptCovariantClassStringBox($enumBox);
        expect(TypePHP::getGenericType($enumBox))->toBe('enum-string');
    });

    test('rejects invalid @var contract on enum public constant', function () {
        $code = <<<'PHP'
            <?php
            enum FixtureInvalidPublicConstEnum: string
            {
                case A = 'a';

                /** @var positive-int */
                public const BAD_PUBLIC = -10;
            }
            PHP;

        $transformed = StreamWrapper::transformSource($code);

        expect(fn () => eval(substr($transformed, 5)))
            ->toThrow(TypePHPTypeError::class, 'BAD_PUBLIC')
        ;
    });

    test('rejects invalid @var contract on enum private constant', function () {
        $code = <<<'PHP'
            <?php
            enum FixtureInvalidPrivateConstEnum: string
            {
                case A = 'a';

                /** @var non-empty-string */
                private const BAD_PRIVATE = '';
            }
            PHP;

        $transformed = StreamWrapper::transformSource($code);

        expect(fn () => eval(substr($transformed, 5)))
            ->toThrow(TypePHPTypeError::class, 'BAD_PRIVATE')
        ;
    });

    // --- Control / regression tests (expected to PASS already) ---

    test('enforces @implements generic interface bindings on enum cases', function () {
        expect(acceptStringLabelProvider(FixtureLabeledStatus::Active))->toBe('active');
        expect(TypePHP::getGenericType(FixtureLabeledStatus::Active))->toBe('string');

        expect(fn () => acceptIntLabelProvider(FixtureLabeledStatus::Active))
            ->toThrow(TypePHPTypeError::class, 'expects FixtureEnumLabelProvider<invariant int>, but FixtureEnumLabelProvider<string> was given')
        ;
    });

    test('enforces method-level generic templates on enum methods', function () {
        expect(FixtureLabeledStatus::Active->echoSame(1, 2))->toBe(2);

        expect(fn () => FixtureLabeledStatus::Active->echoSame(1, 'two'))
            ->toThrow(TypePHPTypeError::class, 'template T = int')
        ;
    });

    test('enforces @use generic trait contracts on enums', function () {
        FixtureEnumUsingGenericTrait::A->acceptItem(42);

        expect(fn () => FixtureEnumUsingGenericTrait::A->acceptItem('bad'))
            ->toThrow(TypePHPTypeError::class, 'must be of type int')
        ;
    });

    test('keeps enum-string stricter than class-string in covariant direction', function () {
        expect(TemplateManager::checkVariance(
            new IdentifierTypeNode('class-string'),
            new IdentifierTypeNode('enum-string'),
            GenericTypeNode::VARIANCE_COVARIANT
        ))->toBeFalse();
    });
});
