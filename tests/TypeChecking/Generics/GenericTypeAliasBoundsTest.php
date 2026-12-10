<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Generics;

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

abstract class GtaBoundAnimal
{
    public function __construct(public string $name)
    {
    }
}

final class GtaBoundDog extends GtaBoundAnimal
{
}

final class GtaBoundCat extends GtaBoundAnimal
{
}

final class GtaBoundCar
{
}

interface GtaBoundReadable
{
}

interface GtaBoundWritable
{
}

final class GtaBoundReadWrite implements GtaBoundReadable, GtaBoundWritable
{
}

/**
 * @phpstan-type AnimalSlot<T of GtaBoundAnimal> array{resident: T}
 *
 * @psalm-type AnimalList<T of GtaBoundAnimal> list<T>
 *
 * @phpstan-type OptionalAnimalSlot<T of GtaBoundAnimal> array{resident?: T}
 * @phpstan-type PositiveBox<T of positive-int> array{value: T}
 * @phpstan-type ReadableBox<T of GtaBoundReadable> array{target: T}
 * @phpstan-type PhantomTagged<T of GtaBoundAnimal> array{id: positive-int}
 * @phpstan-type DependentPair<TBase of GtaBoundAnimal, TSub of TBase> array{base: TBase, sub: TSub}
 */
final class GtaBoundRegistry
{
    /**
     * @param AnimalSlot<GtaBoundDog> $slot
     */
    public function boardDog(array $slot): string
    {
        return $slot['resident']->name;
    }

    /**
     * @param AnimalSlot<GtaBoundAnimal> $slot
     */
    public function boardAnyAnimal(array $slot): string
    {
        return $slot['resident']->name;
    }

    /**
     * @param PositiveBox<positive-int> $box
     */
    public function acceptPositiveBox(array $box): int
    {
        return $box['value'];
    }

    /**
     * @param DependentPair<GtaBoundAnimal, GtaBoundDog> $pair
     */
    public function acceptValidDependentPair(array $pair): bool
    {
        return true;
    }

    /**
     * Concrete bound violation: Car violates `T of GtaBoundAnimal`
     *
     * @param AnimalSlot<GtaBoundCar> $slot
     */
    public function boardInvalidCar(array $slot): bool
    {
        return true;
    }

    /**
     * Chained concrete bound violation: Animal does not satisfy `TSub of GtaBoundDog`
     *
     * @param DependentPair<GtaBoundDog, GtaBoundAnimal> $pair
     */
    public function acceptInvalidDependentPair(array $pair): bool
    {
        return true;
    }

    /**
     * Concrete bound violation on return type
     *
     * @return AnimalSlot<GtaBoundCar>
     */
    public function returnInvalidCarSlot(): array
    {
        return ['resident' => new GtaBoundCar()];
    }

    /**
     * Inline @var concrete bound violation
     */
    public function assignInvalidInlineVar(): void
    {
        /** @var AnimalSlot<GtaBoundCar> $slot */
        $slot = ['resident' => new GtaBoundCar()];
    }

    /**
     * False-negative check: int violates `T of positive-int` even when runtime value is 5
     *
     * @param PositiveBox<int> $box
     */
    public function acceptInvalidPositiveBoxParam(array $box): int
    {
        return $box['value'];
    }

    /**
     * False-negative + static-elimination check: literal `['value' => 5]` must still fail
     *
     * @return PositiveBox<int>
     */
    public function returnInvalidPositiveBoxLiteral(): array
    {
        return ['value' => 5];
    }

    /**
     * False-negative check: GtaBoundWritable violates `T of GtaBoundReadable`
     * even when runtime object implements both interfaces
     *
     * @param ReadableBox<GtaBoundWritable> $box
     */
    public function acceptInvalidReadableBox(array $box): bool
    {
        return true;
    }

    /**
     * False-negative check: empty list skips element check unless bound violation is enforced at alias root
     *
     * @param AnimalList<GtaBoundCar> $items
     */
    public function acceptInvalidAnimalList(array $items): bool
    {
        return true;
    }

    /**
     * False-negative check: omitted optional key skips T slot
     *
     * @param OptionalAnimalSlot<GtaBoundCar> $slot
     */
    public function acceptInvalidOptionalSlot(array $slot): bool
    {
        return true;
    }

    /**
     * False-negative check: phantom template T unused in alias body
     *
     * @param PhantomTagged<GtaBoundCar> $tagged
     */
    public function acceptInvalidPhantomTagged(array $tagged): bool
    {
        return true;
    }

    /**
     * False-negative check: nullable invalid alias passed null
     *
     * @param ?AnimalSlot<GtaBoundCar> $slot
     */
    public function acceptNullableInvalidSlot(?array $slot): bool
    {
        return true;
    }

    /**
     * Union containing invalid generic alias
     *
     * @param AnimalSlot<GtaBoundCar>|string $input
     */
    public function acceptUnionWithInvalidSlot(array|string $input): bool
    {
        return true;
    }

    /**
     * Outer unbounded method @template U passed into bounded alias AnimalSlot<U>
     *
     * @template U
     *
     * @param AnimalSlot<U> $slot
     *
     * @return U
     */
    public function acceptTemplatedSlot(array $slot): mixed
    {
        return $slot['resident'];
    }

    /**
     * Outer @template U inferred from first param, then used in empty AnimalList<U>
     *
     * @template U
     *
     * @param U $item
     * @param AnimalList<U> $list
     */
    public function acceptItemAndTemplatedList(mixed $item, array $list): bool
    {
        return true;
    }

    /**
     * Outer @template U used in bounded alias on @return
     *
     * @template U
     *
     * @param U $item
     *
     * @return AnimalSlot<U>
     */
    public function wrapAsTemplatedAnimalSlot(mixed $item): array
    {
        return ['resident' => $item];
    }

    /**
     * Two outer @template params checked against chained alias bound `TSub of TBase`
     *
     * @template U
     * @template V
     *
     * @param DependentPair<U, V> $pair
     */
    public function acceptTemplatedDependentPair(array $pair): bool
    {
        return true;
    }

    /**
     * @typephp-ignore
     */
    public function ignoredCaller(): bool
    {
        return $this->boardInvalidCar(['resident' => new GtaBoundCar()]);
    }
}

/**
 * @phpstan-import-type AnimalSlot from GtaBoundRegistry
 */
final class GtaBoundImporter
{
    /**
     * @param AnimalSlot<GtaBoundDog> $slot
     */
    public function acceptValidImported(array $slot): string
    {
        return $slot['resident']->name;
    }

    /**
     * @param AnimalSlot<GtaBoundCar> $slot
     */
    public function acceptInvalidImported(array $slot): bool
    {
        return true;
    }
}

/**
 * @phpstan-import-type AnimalSlot from GtaBoundRegistry
 */
final class GtaBoundPropertyHolder
{
    /**
     * @var AnimalSlot<GtaBoundCar>
     */
    public array $invalidSlot;
}

/**
 * Class-level unbounded @template U passed into bounded generic alias
 *
 * @template U
 *
 * @phpstan-import-type AnimalSlot from GtaBoundRegistry
 * @phpstan-import-type AnimalList from GtaBoundRegistry
 */
final class GtaBoundGenericCage
{
    /**
     * @param U $specimen
     */
    public function __construct(public mixed $specimen)
    {
    }

    /**
     * @param AnimalSlot<U> $slot
     */
    public function inspectSlot(array $slot): bool
    {
        return true;
    }

    /**
     * @param AnimalList<U> $items
     */
    public function inspectList(array $items): bool
    {
        return true;
    }
}

describe('Generic Type Alias Bounds (@phpstan-type Alias<T of Bound>)', function () {
    describe('1. Valid Concrete Bounds (Baseline)', function () {
        test('accepts concrete subtype and exact bound in generic alias', function () {
            $registry = new GtaBoundRegistry();

            expect($registry->boardDog(['resident' => new GtaBoundDog('Buddy')]))->toBe('Buddy');
            expect($registry->boardAnyAnimal(['resident' => new GtaBoundDog('Rex')]))->toBe('Rex');
            expect($registry->acceptPositiveBox(['value' => 42]))->toBe(42);
            expect($registry->acceptValidDependentPair([
                'base' => new GtaBoundCat('Milo'),
                'sub' => new GtaBoundDog('Buddy'),
            ]))->toBeTrue();
        });

        test('still enforces normal value type error when generic alias bound is valid', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->boardDog(['resident' => new GtaBoundCar()]))
                ->toThrow(TypeError::class, 'must be of type ' . GtaBoundDog::class)
            ;

            expect(fn () => $registry->acceptPositiveBox(['value' => -5]))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });

        test('accepts valid imported generic alias', function () {
            $importer = new GtaBoundImporter();

            expect($importer->acceptValidImported(['resident' => new GtaBoundDog('Luna')]))->toBe('Luna');
        });
    });

    describe('2. Concrete Bound Violations — Diagnostics (No Synthetic Intersection)', function () {
        test('reports explicit generic bound violation instead of synthetic intersection (Animal & Car)', function () {
            $registry = new GtaBoundRegistry();

            try {
                $registry->boardInvalidCar(['resident' => new GtaBoundCar()]);
                $this->fail('Expected TypeError was not thrown.');
            } catch (TypeError $e) {
                expect($e->getMessage())
                    ->toContain('Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
                    ->not->toContain('&')
                ;
            }
        });

        test('reports chained dependent bound violation (TSub of TBase)', function () {
            $registry = new GtaBoundRegistry();

            try {
                $registry->acceptInvalidDependentPair([
                    'base' => new GtaBoundDog('Buddy'),
                    'sub' => new GtaBoundCat('Milo'),
                ]);
                $this->fail('Expected TypeError was not thrown.');
            } catch (TypeError $e) {
                expect($e->getMessage())
                    ->toContain('Generic type argument ' . GtaBoundAnimal::class . ' does not satisfy upper bound ' . GtaBoundDog::class . ' of template TSub in DependentPair')
                    ->not->toContain('&')
                ;
            }
        });

        test('reports clean bound violation for imported generic alias', function () {
            $importer = new GtaBoundImporter();

            try {
                $importer->acceptInvalidImported(['resident' => new GtaBoundCar()]);
                $this->fail('Expected TypeError was not thrown.');
            } catch (TypeError $e) {
                expect($e->getMessage())
                    ->toContain('Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
                    ->not->toContain('&')
                ;
            }
        });

        test('reports clean bound violation on @return position', function () {
            $registry = new GtaBoundRegistry();

            try {
                $registry->returnInvalidCarSlot();
                $this->fail('Expected TypeError was not thrown.');
            } catch (TypeError $e) {
                expect($e->getMessage())
                    ->toContain('Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
                    ->not->toContain('&')
                ;
            }
        });

        test('reports clean bound violation on inline @var assignment', function () {
            $registry = new GtaBoundRegistry();

            try {
                $registry->assignInvalidInlineVar();
                $this->fail('Expected TypeError was not thrown.');
            } catch (TypeError $e) {
                expect($e->getMessage())
                    ->toContain('Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
                    ->not->toContain('&')
                ;
            }
        });

        test('reports clean bound violation on class property @var assignment', function () {
            $holder = new GtaBoundPropertyHolder();

            try {
                $holder->invalidSlot = ['resident' => new GtaBoundCar()];
                $this->fail('Expected TypeError was not thrown.');
            } catch (TypeError $e) {
                expect($e->getMessage())
                    ->toContain('Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
                    ->not->toContain('&')
                ;
            }
        });
    });

    describe('3. Concrete Bound Violations — Semantic False Negatives', function () {
        test('rejects PositiveBox<int> even when runtime value 5 satisfies positive-int', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->acceptInvalidPositiveBoxParam(['value' => 5]))
                ->toThrow(TypeError::class, 'Generic type argument int does not satisfy upper bound positive-int of template T in PositiveBox')
            ;
        });

        test('rejects @return PositiveBox<int> even for statically provable literal array', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->returnInvalidPositiveBoxLiteral())
                ->toThrow(TypeError::class, 'Generic type argument int does not satisfy upper bound positive-int of template T in PositiveBox')
            ;
        });

        test('rejects ReadableBox<Writable> even when runtime object implements both interfaces', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->acceptInvalidReadableBox(['target' => new GtaBoundReadWrite()]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundWritable::class . ' does not satisfy upper bound ' . GtaBoundReadable::class . ' of template T in ReadableBox')
            ;
        });

        test('rejects AnimalList<Car> even when passed an empty list []', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->acceptInvalidAnimalList([]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalList')
            ;
        });

        test('rejects OptionalAnimalSlot<Car> even when optional key is omitted', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->acceptInvalidOptionalSlot([]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in OptionalAnimalSlot')
            ;
        });

        test('reports bound violation on AnimalSlot<Car> even when required key is missing', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->boardInvalidCar([]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
            ;
        });

        test('rejects PhantomTagged<Car> even when T is unused in alias body', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->acceptInvalidPhantomTagged(['id' => 1]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in PhantomTagged')
            ;
        });

        test('rejects ?AnimalSlot<Car> even when passed null', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->acceptNullableInvalidSlot(null))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
            ;
        });

        test('rejects AnimalSlot<Car>|string regardless of runtime value', function () {
            $registry = new GtaBoundRegistry();

            expect(fn () => $registry->acceptUnionWithInvalidSlot(['resident' => new GtaBoundCar()]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
            ;

            expect(fn () => $registry->acceptUnionWithInvalidSlot('hello'))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
            ;
        });
    });

    describe('4. Outer @template Parameters Passed into Bounded Generic Aliases', function () {
        test('enforces alias bound when method @template U is inferred from AnimalSlot<U>', function () {
            $registry = new GtaBoundRegistry();

            $dog = new GtaBoundDog('Rex');
            expect($registry->acceptTemplatedSlot(['resident' => $dog]))->toBe($dog);

            expect(fn () => $registry->acceptTemplatedSlot(['resident' => new GtaBoundCar()]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
            ;
        });

        test('enforces alias bound when method @template U is bound by earlier param and passed to empty AnimalList<U>', function () {
            $registry = new GtaBoundRegistry();

            expect($registry->acceptItemAndTemplatedList(new GtaBoundDog('Rex'), []))->toBeTrue();

            expect(fn () => $registry->acceptItemAndTemplatedList(new GtaBoundCar(), []))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalList')
            ;
        });

        test('enforces alias bound when method @template U is used in @return AnimalSlot<U>', function () {
            $registry = new GtaBoundRegistry();

            $dog = new GtaBoundDog('Rex');
            expect($registry->wrapAsTemplatedAnimalSlot($dog))->toBe(['resident' => $dog]);

            expect(fn () => $registry->wrapAsTemplatedAnimalSlot(new GtaBoundCar()))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
            ;
        });

        test('enforces alias bound when class @template U is passed into AnimalSlot<U> and AnimalList<U>', function () {
            $dogCage = new GtaBoundGenericCage(new GtaBoundDog('Buddy'));
            expect($dogCage->inspectSlot(['resident' => new GtaBoundDog('Max')]))->toBeTrue();
            expect($dogCage->inspectList([]))->toBeTrue();

            $carCage = new GtaBoundGenericCage(new GtaBoundCar());

            expect(fn () => $carCage->inspectSlot(['resident' => new GtaBoundCar()]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalSlot')
            ;

            expect(fn () => $carCage->inspectList([]))
                ->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCar::class . ' does not satisfy upper bound ' . GtaBoundAnimal::class . ' of template T in AnimalList')
            ;
        });

        test('enforces chained alias bound (TSub of TBase) when both args are outer @template parameters', function () {
            $registry = new GtaBoundRegistry();

            expect($registry->acceptTemplatedDependentPair([
                'base' => new GtaBoundDog('Rex'),
                'sub' => new GtaBoundDog('Buddy'),
            ]))->toBeTrue();

            expect(fn () => $registry->acceptTemplatedDependentPair([
                'base' => new GtaBoundDog('Rex'),
                'sub' => new GtaBoundCat('Milo'),
            ]))->toThrow(TypeError::class, 'Generic type argument ' . GtaBoundCat::class . ' does not satisfy upper bound ' . GtaBoundDog::class . ' of template TSub in DependentPair');
        });
    });

    describe('5. Violation Reporting & @typephp-ignore Integration', function () {
        test('records structured bound violation metadata in report mode without throwing', function () {
            $prevMode = Config::getOnViolation();
            ViolationCollector::clear();
            Config::set(['on_violation' => 'report']);

            try {
                $registry = new GtaBoundRegistry();
                expect($registry->boardInvalidCar(['resident' => new GtaBoundCar()]))->toBeTrue();

                $violations = TypePHP::getViolations();
                expect($violations)->toHaveCount(1);
                expect($violations[0]->expected)->toBe(GtaBoundAnimal::class);
                expect($violations[0]->given)->toBe('type argument ' . GtaBoundCar::class);
            } finally {
                ViolationCollector::clear();
                Config::set(['on_violation' => $prevMode]);
            }
        });

        test('respects @typephp-ignore on caller invoking a method with an invalid generic alias bound', function () {
            $registry = new GtaBoundRegistry();

            expect($registry->ignoredCaller())->toBeTrue();
        });
    });
});
