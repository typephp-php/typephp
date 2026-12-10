<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Boundaries;

use Closure;
use ReflectionProperty;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

final class SprvDefaults
{
    /**
     * @var positive-int
     */
    public static int $invalidDefault = -5;

    /**
     * @var positive-int
     */
    public static int $validLimit = 10;
}

final class SprvByRefStore
{
    /**
     * @var non-empty-list<positive-int>
     */
    public static array $ids = [1];

    /**
     * @var list<positive-int>
     */
    public static array $scores = [10];
}

final class SprvReflectionTarget
{
    /**
     * @var positive-int
     */
    public static int $limit = 10;

    /**
     * @var non-empty-list<non-empty-string>
     */
    public static array $tags = ['v1'];

    /**
     * @var object{id: positive-int}
     */
    public static object $holder;
}

final class SprvIgnoredFirst
{
    /**
     * @var positive-int
     */
    public static int $bad = -1;

    /**
     * @typephp-ignore
     */
    public static function readIgnored(): int
    {
        return self::$bad;
    }

    public static function readStrict(): int
    {
        return self::$bad;
    }
}

final class SprvCallbacks
{
    /**
     * @var callable(positive-int): positive-int
     */
    public static Closure $fn;
}

final class SprvReportBad
{
    /**
     * @var positive-int
     */
    public static int $bad = -1;
}

describe('Static Property Read Validation & Cache Soundness', function () {
    describe('1. Baseline Static Property Reads', function () {
        test('catches invalid static property default on first read and permits valid repeated reads', function () {
            expect(fn () => SprvDefaults::$invalidDefault)
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;

            expect(SprvDefaults::$validLimit)->toBe(10);
            expect(SprvDefaults::$validLimit)->toBe(10);
        });
    });

    describe('2. Mutations via PHP Built-In By-Ref Functions After First Read', function () {
        test('re-validates static non-empty-list after array_pop empties it', function () {
            $before = SprvByRefStore::$ids;
            expect($before)->toBe([1]);

            array_pop(SprvByRefStore::$ids);

            expect(static function () {
                $after = SprvByRefStore::$ids;

                return $after;
            })->toThrow(TypeError::class, 'must be a non-empty list');
        });

        test('re-validates static typed list after array_push appends an invalid element', function () {
            $before = SprvByRefStore::$scores;
            expect($before)->toBe([10]);

            array_push(SprvByRefStore::$scores, -3);

            expect(static function () {
                $after = SprvByRefStore::$scores;

                return $after;
            })->toThrow(TypeError::class, 'must be of type positive-int');
        });
    });

    describe('3. External / Reflection & In-Place Object Mutations After First Read', function () {
        test('re-validates static scalar after ReflectionProperty::setValue mutation', function () {
            $before = SprvReflectionTarget::$limit;
            expect($before)->toBe(10);

            (new ReflectionProperty(SprvReflectionTarget::class, 'limit'))->setValue(null, -5);

            expect(static function () {
                $after = SprvReflectionTarget::$limit;

                return $after;
            })->toThrow(TypeError::class, 'must be of type positive-int');
        });

        test('re-validates static array after ReflectionProperty::setValue mutation', function () {
            $before = SprvReflectionTarget::$tags;
            expect($before)->toBe(['v1']);

            (new ReflectionProperty(SprvReflectionTarget::class, 'tags'))->setValue(null, ['']);

            expect(static function () {
                $after = SprvReflectionTarget::$tags;

                return $after;
            })->toThrow(TypeError::class, 'must be of type non-empty-string');
        });

        test('re-validates static object shape after in-place property mutation on the object handle', function () {
            SprvReflectionTarget::$holder = (object) ['id' => 1];
            $before = SprvReflectionTarget::$holder;
            expect($before->id)->toBe(1);

            $rawHandle = (new ReflectionProperty(SprvReflectionTarget::class, 'holder'))->getValue();
            $rawHandle->id = -9;

            expect(static function () {
                $after = SprvReflectionTarget::$holder;

                return $after;
            })->toThrow(TypeError::class, 'must be of type positive-int');
        });
    });

    describe('4. Suppressed Reads (@typephp-ignore & Report Mode) Must Not Poison Cache', function () {
        test('does not permanently cache an invalid static property after a @typephp-ignore read', function () {
            expect(SprvIgnoredFirst::readIgnored())->toBe(-1);

            expect(fn () => SprvIgnoredFirst::readStrict())
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });

        test('reports violations at distinct read sites in report mode and still throws once strict mode resumes', function () {
            $prevMode = Config::getOnViolation();
            ViolationCollector::clear();
            Config::set(['on_violation' => 'report']);

            try {
                $first = SprvReportBad::$bad;
                $second = SprvReportBad::$bad;

                expect($first)->toBe(-1)->and($second)->toBe(-1);
                expect(TypePHP::getViolations())->toHaveCount(2);
            } finally {
                ViolationCollector::clear();
                Config::set(['on_violation' => $prevMode]);
            }

            expect(fn () => SprvReportBad::$bad)
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });
    });

    describe('5. Static Callable Properties Returned Wrapped on Read', function () {
        test('returns wrapped callable from checkStaticProperty even when set externally via Reflection', function () {
            (new ReflectionProperty(SprvCallbacks::class, 'fn'))
                ->setValue(null, static fn (int $x): int => $x)
            ;

            $fn = SprvCallbacks::$fn;

            expect($fn(5))->toBe(5);
            expect(fn () => $fn(-5))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });
    });
});
