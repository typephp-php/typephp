<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Internal\Io\StreamWrapper;

class FixtureByRefAnimal
{
    public function __construct(public string $name)
    {
    }
}

class FixtureByRefDog extends FixtureByRefAnimal
{
}

class FixtureByRefCat extends FixtureByRefAnimal
{
}

class FixtureByRefDogHolder
{
    /**
     * @var list<FixtureByRefDog>
     */
    public array $dogs = [];
}

class FixtureByRefMutator
{
    /**
     * @param list<FixtureByRefAnimal> &$items
     */
    public function corrupt(array &$items): void
    {
        $items[] = new FixtureByRefCat('Shadow');
    }

    /**
     * @param list<FixtureByRefAnimal> &$items
     */
    public static function corruptStatic(array &$items): void
    {
        $items[] = new FixtureByRefCat('Shadow');
    }
}

/**
 * @param list<FixtureByRefAnimal> &$items
 */
function fixtureSneakyMutateList(array &$items): void
{
    $items[] = new FixtureByRefCat('Shadow');
}

/**
 * @param list<FixtureByRefAnimal> &$items
 */
function fixturePushValidAndReturnCount(array &$items, FixtureByRefAnimal $animal): int
{
    $items[] = $animal;

    return \count($items);
}

/**
 * @param int &$n
 */
function fixtureSneakyMutateInt(int &$n): void
{
    $n = -5;
}

/**
 * @param array<string, mixed> &$shape
 */
function fixtureSneakyMutateShape(array &$shape): void
{
    $shape['id'] = -1;
}

/**
 * @param list<FixtureByRefDog> $dogs
 */
function fixtureReadDogList(array $dogs): int
{
    return \count($dogs);
}

describe('By-Reference Call-Site Contract Re-Validation', function () {
    // --- Red-phase tests (expected to FAIL before fix) ---

    test('rejects list<Dog> corrupted by userland by-ref function at the call line', function () {
        $reachedAfter = false;

        expect(function () use (&$reachedAfter): void {
            /** @var list<FixtureByRefDog> $dogs */
            $dogs = [new FixtureByRefDog('Rocky')];
            fixtureSneakyMutateList($dogs);
            $reachedAfter = true;
        })->toThrow(TypePHPTypeError::class, 'FixtureByRefDog');

        expect($reachedAfter)->toBeFalse();
    });

    test('rejects positive-int corrupted by userland by-ref function at the call line', function () {
        $reachedAfter = false;

        expect(function () use (&$reachedAfter): void {
            /** @var positive-int $count */
            $count = 10;
            fixtureSneakyMutateInt($count);
            $reachedAfter = true;
        })->toThrow(TypePHPTypeError::class, 'positive-int');

        expect($reachedAfter)->toBeFalse();
    });

    test('rejects array shape corrupted by userland by-ref function at the call line', function () {
        $reachedAfter = false;

        expect(function () use (&$reachedAfter): void {
            /** @var array{id: positive-int, name: non-empty-string} $payload */
            $payload = ['id' => 1, 'name' => 'ok'];
            fixtureSneakyMutateShape($payload);
            $reachedAfter = true;
        })->toThrow(TypePHPTypeError::class, 'positive-int');

        expect($reachedAfter)->toBeFalse();
    });

    test('rejects corruption when by-ref call is used inside an expression', function () {
        expect(function (): void {
            /** @var list<FixtureByRefDog> $dogs */
            $dogs = [new FixtureByRefDog('Rocky')];
            $count = fixturePushValidAndReturnCount($dogs, new FixtureByRefCat('Shadow'));
            unset($count);
        })->toThrow(TypePHPTypeError::class, 'FixtureByRefDog');
    });

    test('rejects corruption when passed using named argument syntax', function () {
        expect(function (): void {
            /** @var list<FixtureByRefDog> $dogs */
            $dogs = [new FixtureByRefDog('Rocky')];
            fixtureSneakyMutateList(items: $dogs);
        })->toThrow(TypePHPTypeError::class, 'FixtureByRefDog');
    });

    test('rejects corruption through dynamic closure by-ref call', function () {
        $reachedAfter = false;

        expect(function () use (&$reachedAfter): void {
            $mutator = static function (array &$items): void {
                $items[] = new FixtureByRefCat('Shadow');
            };

            /** @var list<FixtureByRefDog> $dogs */
            $dogs = [new FixtureByRefDog('Rocky')];
            $mutator($dogs);
            $reachedAfter = true;
        })->toThrow(TypePHPTypeError::class, 'FixtureByRefDog');

        expect($reachedAfter)->toBeFalse();
    });

    test('rejects corruption through instance and static method by-ref calls', function () {
        $mutator = new FixtureByRefMutator();

        expect(function () use ($mutator): void {
            /** @var list<FixtureByRefDog> $dogs */
            $dogs = [new FixtureByRefDog('Rocky')];
            $mutator->corrupt($dogs);
        })->toThrow(TypePHPTypeError::class, 'FixtureByRefDog');

        expect(function (): void {
            /** @var list<FixtureByRefDog> $dogs */
            $dogs = [new FixtureByRefDog('Rocky')];
            FixtureByRefMutator::corruptStatic($dogs);
        })->toThrow(TypePHPTypeError::class, 'FixtureByRefDog');
    });

    test('rejects corruption when a by-ref alias of a typed variable is passed by reference', function () {
        expect(function (): void {
            /** @var list<FixtureByRefDog> $dogs */
            $dogs = [new FixtureByRefDog('Rocky')];
            $alias = &$dogs;
            fixtureSneakyMutateList($alias);
        })->toThrow(TypePHPTypeError::class, 'FixtureByRefDog');
    });

    test('rejects corruption when a typed object property is passed to a known by-ref function', function () {
        expect(function (): void {
            $holder = new FixtureByRefDogHolder();
            $holder->dogs = [new FixtureByRefDog('Rocky')];
            fixtureSneakyMutateList($holder->dogs);
        })->toThrow(TypePHPTypeError::class, 'FixtureByRefDog');
    });

    test('rejects corruption for unloaded cross-file callee transformed before callee exists', function () {
        $callerCode = <<<'PHP'
            <?php
            /** @var list<FixtureByRefDog> $dogs */
            $dogs = [new FixtureByRefDog('Rocky')];
            fixtureUnloadedByRefMutator($dogs);
            PHP;

        $transformed = StreamWrapper::transformSource($callerCode);

        if (! \function_exists('fixtureUnloadedByRefMutator')) {
            eval('function fixtureUnloadedByRefMutator(array &$items): void { $items[] = new FixtureByRefCat("Shadow"); }');
        }

        expect(fn () => eval(substr($transformed, 5)))
            ->toThrow(TypePHPTypeError::class, 'FixtureByRefDog')
        ;
    });

    test('preserves native by-ref mutation and return value when contract stays valid', function () {
        /** @var list<FixtureByRefDog> $dogs */
        $dogs = [new FixtureByRefDog('Rocky')];
        $count = fixturePushValidAndReturnCount($dogs, new FixtureByRefDog('Buddy'));

        expect($count)->toBe(2);
        expect($dogs)->toHaveCount(2);
        expect($dogs[1]->name)->toBe('Buddy');
    });

    test('allows by-value calls with constrained @var arguments without interference', function () {
        /** @var list<FixtureByRefDog> $dogs */
        $dogs = [new FixtureByRefDog('Rocky')];

        expect(fixtureReadDogList($dogs))->toBe(1);
    });
});
