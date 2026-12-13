<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\TypePHP;

class FixtureHktAnimal
{
    public function __construct(public string $name = 'Animal')
    {
    }
}

class FixtureHktDog extends FixtureHktAnimal
{
    public function __construct(public string $name = 'Rex', public int $age = 3)
    {
        parent::__construct($name);
    }
}

class FixtureHktCar
{
    public function __construct(public string $model = 'Sedan')
    {
    }
}

// =========================================================================
// Part 1: Direct HKT Syntax (@template F applied as F<A>)
// =========================================================================

/**
 * @template T
 */
class FixtureHktSimpleBox
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }
}

/**
 * @template T
 */
class FixtureHktOtherBox
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }
}

/**
 * @template F
 * @template A
 * @template B
 *
 * @param F<A> $fa
 * @param Closure(A): B $fn
 *
 * @return F<B>
 */
function fixtureHktDirectMap(mixed $fa, Closure $fn): mixed
{
    return new FixtureHktSimpleBox($fn($fa->value));
}

/**
 * @template F
 * @template A
 * @template B
 *
 * @param F<A> $fa
 * @param Closure(A): B $fn
 *
 * @return F<B>
 */
function fixtureHktDirectMapBrokenReturn(mixed $fa, Closure $fn): mixed
{
    return new FixtureHktOtherBox($fn($fa->value));
}

// =========================================================================
// Part 2: Emulated HKT via Kind<F, covariant A>
// =========================================================================

/**
 * Represents higher-kinded type F<A>.
 *
 * @template F
 *
 * @template-covariant A
 */
interface FixtureHktKind
{
}

final class FixtureHktListWitness
{
}

final class FixtureHktBoxWitness
{
}

/**
 * @template-covariant A
 *
 * @implements FixtureHktKind<FixtureHktListWitness, A>
 */
final class FixtureHktList implements FixtureHktKind
{
    /**
     * @param list<A> $items
     */
    public function __construct(public readonly array $items = [])
    {
    }
}

/**
 * @template-covariant A
 *
 * @implements FixtureHktKind<FixtureHktBoxWitness, A>
 */
class FixtureHktBox implements FixtureHktKind
{
    /**
     * @param A $value
     */
    public function __construct(public readonly mixed $value)
    {
    }
}

/**
 * Multi-hop inheritance: SubBox<X> -> Box<X> -> Kind<BoxWitness, X>
 *
 * @template-covariant X
 *
 * @extends FixtureHktBox<X>
 */
final class FixtureHktSubBox extends FixtureHktBox
{
}

/**
 * @template F
 */
interface FixtureHktFunctor
{
    /**
     * @template A
     * @template B
     *
     * @param FixtureHktKind<F, A> $fa
     * @param Closure(A): B $fn
     *
     * @return FixtureHktKind<F, B>
     */
    public function map(FixtureHktKind $fa, Closure $fn): FixtureHktKind;
}

/**
 * @template F
 *
 * @extends FixtureHktFunctor<F>
 */
interface FixtureHktMonad extends FixtureHktFunctor
{
    /**
     * @template A
     * @template B
     *
     * @param FixtureHktKind<F, A> $fa
     * @param Closure(A): FixtureHktKind<F, B> $fn
     *
     * @return FixtureHktKind<F, B>
     */
    public function flatMap(FixtureHktKind $fa, Closure $fn): FixtureHktKind;
}

/**
 * @implements FixtureHktMonad<FixtureHktListWitness>
 */
final class FixtureHktListMonad implements FixtureHktMonad
{
    /**
     * @template A
     * @template B
     *
     * @param FixtureHktKind<FixtureHktListWitness, A> $fa
     * @param Closure(A): B $fn
     *
     * @return FixtureHktKind<FixtureHktListWitness, B>
     */
    public function map(FixtureHktKind $fa, Closure $fn): FixtureHktKind
    {
        /** @var FixtureHktList<A> $list */
        $list = $fa;
        $out = [];
        foreach ($list->items as $item) {
            $out[] = $fn($item);
        }

        return new FixtureHktList($out);
    }

    /**
     * @template A
     * @template B
     *
     * @param FixtureHktKind<FixtureHktListWitness, A> $fa
     * @param Closure(A): FixtureHktKind<FixtureHktListWitness, B> $fn
     *
     * @return FixtureHktKind<FixtureHktListWitness, B>
     */
    public function flatMap(FixtureHktKind $fa, Closure $fn): FixtureHktKind
    {
        /** @var FixtureHktList<A> $list */
        $list = $fa;
        $out = [];
        foreach ($list->items as $item) {
            /** @var FixtureHktList<B> $inner */
            $inner = $fn($item);
            foreach ($inner->items as $sub) {
                $out[] = $sub;
            }
        }

        return new FixtureHktList($out);
    }
}

/**
 * @implements FixtureHktMonad<FixtureHktBoxWitness>
 */
final class FixtureHktBoxMonad implements FixtureHktMonad
{
    /**
     * @template A
     * @template B
     *
     * @param FixtureHktKind<FixtureHktBoxWitness, A> $fa
     * @param Closure(A): B $fn
     *
     * @return FixtureHktKind<FixtureHktBoxWitness, B>
     */
    public function map(FixtureHktKind $fa, Closure $fn): FixtureHktKind
    {
        /** @var FixtureHktBox<A> $box */
        $box = $fa;

        return new FixtureHktBox($fn($box->value));
    }

    /**
     * @template A
     * @template B
     *
     * @param FixtureHktKind<FixtureHktBoxWitness, A> $fa
     * @param Closure(A): FixtureHktKind<FixtureHktBoxWitness, B> $fn
     *
     * @return FixtureHktKind<FixtureHktBoxWitness, B>
     */
    public function flatMap(FixtureHktKind $fa, Closure $fn): FixtureHktKind
    {
        /** @var FixtureHktBox<A> $box */
        $box = $fa;

        return $fn($box->value);
    }
}

/**
 * @implements FixtureHktFunctor<FixtureHktListWitness>
 */
final class FixtureHktBrokenListFunctor implements FixtureHktFunctor
{
    /**
     * @template A
     * @template B
     *
     * @param FixtureHktKind<FixtureHktListWitness, A> $fa
     * @param Closure(A): B $fn
     *
     * @return FixtureHktKind<FixtureHktListWitness, B>
     */
    public function map(FixtureHktKind $fa, Closure $fn): FixtureHktKind
    {
        /** @var FixtureHktList<A> $list */
        $list = $fa;

        return new FixtureHktBox($fn($list->items[0]));
    }
}

/**
 * @template F
 *
 * @param FixtureHktFunctor<F> $functor
 * @param FixtureHktKind<F, FixtureHktDog> $dogs
 *
 * @return FixtureHktKind<F, string>
 */
function fixtureHktExtractDogNames(FixtureHktFunctor $functor, FixtureHktKind $dogs): FixtureHktKind
{
    return $functor->map($dogs, fn (FixtureHktDog $d): string => $d->name);
}

/**
 * @param FixtureHktKind<FixtureHktListWitness, FixtureHktKind<FixtureHktBoxWitness, FixtureHktDog>> $nested
 *
 * @return list<string>
 */
function fixtureHktReadNestedDogBoxes(FixtureHktKind $nested): array
{
    /** @var FixtureHktList<FixtureHktBox<FixtureHktDog>> $list */
    $list = $nested;
    $out = [];
    foreach ($list->items as $box) {
        $out[] = $box->value->name;
    }

    return $out;
}

/**
 * @param FixtureHktKind<FixtureHktListWitness, FixtureHktKind<FixtureHktBoxWitness, FixtureHktAnimal>> $nested
 *
 * @return list<string>
 */
function fixtureHktReadNestedAnimalBoxes(FixtureHktKind $nested): array
{
    /** @var FixtureHktList<FixtureHktBox<FixtureHktAnimal>> $list */
    $list = $nested;
    $out = [];
    foreach ($list->items as $box) {
        $out[] = $box->value->name;
    }

    return $out;
}

// =========================================================================
// Part 3: Generalized Nested Projection Fixtures (Arity Reduction & Reordering)
// =========================================================================

/**
 * @template-covariant T
 */
final class FixtureHktProducer
{
    /**
     * @param T $item
     */
    public function __construct(public readonly mixed $item)
    {
    }
}

/**
 * @template K
 *
 * @template-covariant V
 */
interface FixtureHktMap
{
}

/**
 * Fixes K = string (1 template -> 2 parent templates)
 *
 * @template-covariant V
 *
 * @implements FixtureHktMap<string, V>
 */
final class FixtureHktStringMap implements FixtureHktMap
{
    /**
     * @param array<string, V> $entries
     */
    public function __construct(public readonly array $entries = [])
    {
    }
}

/**
 * @template-covariant A
 * @template-covariant B
 */
interface FixtureHktPair
{
}

/**
 * Reorders same-named templates (A, B -> Pair<B, A>)
 *
 * @template-covariant A
 * @template-covariant B
 *
 * @implements FixtureHktPair<B, A>
 */
final class FixtureHktSwappedPair implements FixtureHktPair
{
    /**
     * @param A $first
     * @param B $second
     */
    public function __construct(public readonly mixed $first, public readonly mixed $second)
    {
    }
}

/**
 * @param FixtureHktProducer<FixtureHktMap<string, FixtureHktAnimal>> $producer
 */
function fixtureHktAcceptStringAnimalMap(FixtureHktProducer $producer): void
{
}

/**
 * @param FixtureHktProducer<FixtureHktPair<string, int>> $producer
 */
function fixtureHktAcceptStringIntPair(FixtureHktProducer $producer): void
{
}

// =========================================================================
// Tests
// =========================================================================

describe('Higher-Kinded Types & Nested Generic Ancestor Projection', function () {
    describe('1. Direct HKT Syntax (@template F applied as F<A>)', function () {
        test('supports explicit @template-bind on F<A> -> F<B> and enforces mismatches', function () {
            /** @var FixtureHktSimpleBox<FixtureHktDog> $sb */
            $sb = new FixtureHktSimpleBox(new FixtureHktDog('Rex'));
            $res = /** @template-bind <FixtureHktSimpleBox, FixtureHktDog, string> */ fixtureHktDirectMap($sb, fn (FixtureHktDog $d): string => $d->name);

            expect($res)->toBeInstanceOf(FixtureHktSimpleBox::class)
                ->and($res->value)->toBe('Rex')
                ->and(TypePHP::getGenericType($res))->toBe('string')
            ;

            expect(function () {
                /** @var FixtureHktSimpleBox<FixtureHktCar> $carBox */
                $carBox = new FixtureHktSimpleBox(new FixtureHktCar());
                /** @template-bind <FixtureHktSimpleBox, FixtureHktDog, string> */
                fixtureHktDirectMap($carBox, fn (FixtureHktDog $d): string => $d->name);
            })->toThrow(TypeError::class, FixtureHktDog::class);

            expect(function () {
                /** @var FixtureHktSimpleBox<FixtureHktDog> $dogBox */
                $dogBox = new FixtureHktSimpleBox(new FixtureHktDog('Rex'));
                /** @template-bind <FixtureHktSimpleBox, FixtureHktDog, int> */
                fixtureHktDirectMap($dogBox, fn (FixtureHktDog $d): string => $d->name);
            })->toThrow(TypeError::class, 'must be of type int');

            expect(function () {
                /** @var FixtureHktOtherBox<FixtureHktDog> $otherBox */
                $otherBox = new FixtureHktOtherBox(new FixtureHktDog('Rex'));
                /** @template-bind <FixtureHktSimpleBox, FixtureHktDog, string> */
                fixtureHktDirectMap($otherBox, fn (FixtureHktDog $d): string => $d->name);
            })->toThrow(TypeError::class, FixtureHktSimpleBox::class);
        });

        test('infers F, A, and B directly from F<A> without @template-bind and catches container/element mismatches', function () {
            /** @var FixtureHktSimpleBox<FixtureHktDog> $dogBox */
            $dogBox = new FixtureHktSimpleBox(new FixtureHktDog('Rex'));

            $res = fixtureHktDirectMap($dogBox, fn (FixtureHktDog $d): string => $d->name);

            expect($res)->toBeInstanceOf(FixtureHktSimpleBox::class)
                ->and($res->value)->toBe('Rex')
                ->and(TypePHP::getGenericType($res))->toBe('string')
            ;

            expect(function () {
                /** @var FixtureHktSimpleBox<FixtureHktCar> $carBox */
                $carBox = new FixtureHktSimpleBox(new FixtureHktCar());
                fixtureHktDirectMap($carBox, fn (FixtureHktDog $d): string => $d->name);
            })->toThrow(TypeError::class, FixtureHktDog::class);

            expect(function () use ($dogBox) {
                fixtureHktDirectMapBrokenReturn($dogBox, fn (FixtureHktDog $d): string => $d->name);
            })->toThrow(TypeError::class, FixtureHktSimpleBox::class);
        });
    });

    describe('2. Emulated HKT via Kind<F, covariant A> (Functor & Monad)', function () {
        test('runs polymorphic Functor::map and rejects Kind witness or element mismatches', function () {
            /** @var FixtureHktList<FixtureHktDog> $dogs */
            $dogs = new FixtureHktList([new FixtureHktDog('Rex'), new FixtureHktDog('Buddy')]);

            $names = fixtureHktExtractDogNames(new FixtureHktListMonad(), $dogs);
            expect($names)->toBeInstanceOf(FixtureHktList::class)
                ->and($names->items)->toBe(['Rex', 'Buddy'])
            ;

            /** @var FixtureHktBox<FixtureHktDog> $dogBox */
            $dogBox = new FixtureHktBox(new FixtureHktDog('Apollo'));

            $nameBox = fixtureHktExtractDogNames(new FixtureHktBoxMonad(), $dogBox);
            expect($nameBox)->toBeInstanceOf(FixtureHktBox::class)
                ->and($nameBox->value)->toBe('Apollo')
            ;

            expect(fn () => fixtureHktExtractDogNames(new FixtureHktListMonad(), $dogBox))
                ->toThrow(TypeError::class, FixtureHktListWitness::class)
            ;

            expect(function () {
                /** @var FixtureHktList<FixtureHktCar> $cars */
                $cars = new FixtureHktList([new FixtureHktCar()]);
                fixtureHktExtractDogNames(new FixtureHktListMonad(), $cars);
            })->toThrow(TypeError::class, FixtureHktDog::class);

            expect(fn () => fixtureHktExtractDogNames(new FixtureHktBrokenListFunctor(), $dogs))
                ->toThrow(TypeError::class, FixtureHktListWitness::class)
            ;

            expect(function () use ($dogBox) {
                /** @var FixtureHktKind<FixtureHktListWitness, string> $wrongKind */
                $wrongKind = fixtureHktExtractDogNames(new FixtureHktBoxMonad(), $dogBox);
            })->toThrow(TypeError::class, FixtureHktListWitness::class);
        });

        test('enforces Monad::flatMap witness preservation and rejects monad context switching', function () {
            /** @var FixtureHktList<FixtureHktDog> $dogs */
            $dogs = new FixtureHktList([new FixtureHktDog('Rex'), new FixtureHktDog('Buddy')]);
            $monad = new FixtureHktListMonad();

            /** @var Closure(FixtureHktDog): FixtureHktKind<FixtureHktListWitness, string> $split */
            $split = fn (FixtureHktDog $d): FixtureHktList => new FixtureHktList(str_split($d->name));

            $chars = $monad->flatMap($dogs, $split);
            expect($chars)->toBeInstanceOf(FixtureHktList::class)
                ->and($chars->items)->toHaveCount(8)
            ;

            expect(function () use ($dogs, $monad) {
                /** @var Closure(FixtureHktDog): FixtureHktKind<FixtureHktBoxWitness, string> $wrongMonad */
                $wrongMonad = fn (FixtureHktDog $d): FixtureHktBox => new FixtureHktBox($d->name);
                $monad->flatMap($dogs, $wrongMonad);
            })->toThrow(TypeError::class, FixtureHktListWitness::class);
        });
    });

    describe('3. Nested Covariant Generic Projection via @implements & @extends', function () {
        test('projects nested HktBox<Dog> and multi-hop HktSubBox<Dog> onto Kind<BoxWitness, Dog|Animal>', function () {
            /** @var FixtureHktBox<FixtureHktDog> $b1 */
            $b1 = new FixtureHktBox(new FixtureHktDog('Rex'));
            /** @var FixtureHktList<FixtureHktBox<FixtureHktDog>> $nested */
            $nested = new FixtureHktList([$b1]);

            expect(fixtureHktReadNestedDogBoxes($nested))->toBe(['Rex'])
                ->and(fixtureHktReadNestedAnimalBoxes($nested))->toBe(['Rex'])
            ;

            /** @var FixtureHktSubBox<FixtureHktDog> $subBox */
            $subBox = new FixtureHktSubBox(new FixtureHktDog('Nova'));
            /** @var FixtureHktList<FixtureHktSubBox<FixtureHktDog>> $multiHop */
            $multiHop = new FixtureHktList([$subBox]);

            expect(fixtureHktReadNestedDogBoxes($multiHop))->toBe(['Nova'])
                ->and(fixtureHktReadNestedAnimalBoxes($multiHop))->toBe(['Nova'])
            ;
        });

        test('rejects invalid inner element or inner Kind witness after nested projection', function () {
            expect(function () {
                /** @var FixtureHktBox<FixtureHktCar> $carBox */
                $carBox = new FixtureHktBox(new FixtureHktCar());
                /** @var FixtureHktList<FixtureHktBox<FixtureHktCar>> $badNested */
                $badNested = new FixtureHktList([$carBox]);

                fixtureHktReadNestedDogBoxes($badNested);
            })->toThrow(TypeError::class, FixtureHktDog::class);

            expect(function () {
                /** @var FixtureHktList<FixtureHktDog> $innerList */
                $innerList = new FixtureHktList([new FixtureHktDog('Rex')]);
                /** @var FixtureHktList<FixtureHktList<FixtureHktDog>> $wrongWitness */
                $wrongWitness = new FixtureHktList([$innerList]);

                fixtureHktReadNestedDogBoxes($wrongWitness);
            })->toThrow(TypeError::class, FixtureHktBoxWitness::class);
        });

        test('projects nested arity-reducing and template-reordering @implements classes', function () {
            /** @var FixtureHktStringMap<FixtureHktDog> $dogMap */
            $dogMap = new FixtureHktStringMap(['a' => new FixtureHktDog('Rex')]);
            /** @var FixtureHktProducer<FixtureHktStringMap<FixtureHktDog>> $dogMapProducer */
            $dogMapProducer = new FixtureHktProducer($dogMap);

            fixtureHktAcceptStringAnimalMap($dogMapProducer);
            expect(true)->toBeTrue();

            expect(function () {
                /** @var FixtureHktStringMap<FixtureHktCar> $carMap */
                $carMap = new FixtureHktStringMap(['a' => new FixtureHktCar()]);
                /** @var FixtureHktProducer<FixtureHktStringMap<FixtureHktCar>> $carMapProducer */
                $carMapProducer = new FixtureHktProducer($carMap);

                fixtureHktAcceptStringAnimalMap($carMapProducer);
            })->toThrow(TypeError::class, FixtureHktAnimal::class);

            /** @var FixtureHktSwappedPair<int, string> $swappedOk */
            $swappedOk = new FixtureHktSwappedPair(42, 'ok');
            /** @var FixtureHktProducer<FixtureHktSwappedPair<int, string>> $swappedOkProducer */
            $swappedOkProducer = new FixtureHktProducer($swappedOk);

            fixtureHktAcceptStringIntPair($swappedOkProducer);
            expect(true)->toBeTrue();

            expect(function () {
                /** @var FixtureHktSwappedPair<string, int> $swappedBad */
                $swappedBad = new FixtureHktSwappedPair('wrong', 42);
                /** @var FixtureHktProducer<FixtureHktSwappedPair<string, int>> $swappedBadProducer */
                $swappedBadProducer = new FixtureHktProducer($swappedBad);

                fixtureHktAcceptStringIntPair($swappedBadProducer);
            })->toThrow(TypeError::class, 'FixtureHktPair<string, int>');
        });
    });
});
