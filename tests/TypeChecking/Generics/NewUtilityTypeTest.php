<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Generics;

use stdClass;
use TypePHP\Exception\TypeError;

class NewAnimal
{
}

final class NewDog extends NewAnimal
{
}

final class NewCat extends NewAnimal
{
}

final class NewCar
{
}

/**
 * @phpstan-type DriverClassMap array{dog: NewDog::class, cat: NewCat::class}
 * @phpstan-type BoundedClassMap array{dog: class-string<NewDog>, cat: class-string<NewCat>}
 */
final class NewUtilityFactory
{
    public const DEFAULT_PET_CLASS = NewDog::class;

    public const CLASS_MAP = [
        'dog' => NewDog::class,
        'cat' => NewCat::class,
    ];

    /**
     * @template T of class-string<NewAnimal>
     *
     * @param T $class
     *
     * @return new<T>
     */
    public function create(string $class): NewAnimal
    {
        return new $class();
    }

    /**
     * @template T of class-string<NewAnimal>
     *
     * @param T $class
     *
     * @return new<T>
     */
    public function createBroken(string $class, NewAnimal $wrongInstance): NewAnimal
    {
        return $wrongInstance;
    }

    /**
     * @template T of class-string
     *
     * @param T $class
     *
     * @return new<T>
     */
    public function createAny(string $class): object
    {
        return new $class();
    }

    /**
     * @template T of class-string<NewAnimal>
     *
     * @param T $class
     * @param new<T> $instance
     */
    public function registerInstance(string $class, NewAnimal $instance): void
    {
    }

    /**
     * @template T of class-string<NewAnimal>
     *
     * @param T $first
     * @param T $second
     *
     * @return new<T>
     */
    public function pickOne(string $first, string $second, NewAnimal $returned): NewAnimal
    {
        return $returned;
    }

    /**
     * @return new<NewDog::class>
     */
    public function returnConcreteClassConst(object $value): object
    {
        return $value;
    }

    /**
     * @return new<self::DEFAULT_PET_CLASS>
     */
    public function returnFromClassConstant(object $value): object
    {
        return $value;
    }

    /**
     * @return new<class-string<NewAnimal>>
     */
    public function returnFromClassStringBound(object $value): object
    {
        return $value;
    }

    /**
     * @return new<NewDog::class|NewCat::class>
     */
    public function returnFromUnionClassConst(object $value): object
    {
        return $value;
    }

    /**
     * @template K of key-of<DriverClassMap>
     *
     * @param K $key
     *
     * @return new<DriverClassMap[K]>
     */
    public function createFromShapeAlias(string $key, NewAnimal $instance): NewAnimal
    {
        return $instance;
    }

    /**
     * @template K of key-of<BoundedClassMap>
     *
     * @param K $key
     *
     * @return new<BoundedClassMap[K]>
     */
    public function createFromBoundedShapeAlias(string $key, NewAnimal $instance): NewAnimal
    {
        return $instance;
    }

    /**
     * @template K of key-of<self::CLASS_MAP>
     *
     * @param K $key
     *
     * @return new<self::CLASS_MAP[K]>
     */
    public function createFromConstArray(string $key, NewAnimal $instance): NewAnimal
    {
        return $instance;
    }

    /**
     * @return new<value-of<self::CLASS_MAP>>
     */
    public function returnFromValueOfConstMap(object $instance): object
    {
        return $instance;
    }

    public function checkInlineNewVar(object $value): object
    {
        /** @var new<NewDog::class> $dog */
        $dog = $value;

        return $dog;
    }
}

/**
 * @template T of class-string<NewAnimal>
 */
final class TypedClassFactory
{
    /**
     * @param T $class
     */
    public function __construct(private string $class)
    {
    }

    /**
     * @return new<T>
     */
    public function make(): NewAnimal
    {
        return new ($this->class)();
    }

    /**
     * @return new<T>
     */
    public function makeWrong(NewAnimal $wrong): NewAnimal
    {
        return $wrong;
    }

    /**
     * @param new<T> $instance
     */
    public function accept(NewAnimal $instance): void
    {
    }
}

/**
 * @param TypedClassFactory<NewDog::class> $factory
 */
function acceptDogFactory(TypedClassFactory $factory): NewAnimal
{
    return $factory->make();
}

describe('new<T> Utility Type', function () {
    describe('1. Standalone Method Templates (@template T of class-string<X>)', function () {
        test('instantiates and enforces exact runtime class for new<T> return type', function () {
            $factory = new NewUtilityFactory();

            expect($factory->create(NewDog::class))->toBeInstanceOf(NewDog::class)
                ->and($factory->create(NewCat::class))->toBeInstanceOf(NewCat::class)
                ->and($factory->createAny(stdClass::class))->toBeInstanceOf(stdClass::class)
            ;

            expect(fn () => $factory->createBroken(NewDog::class, new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;

            expect(fn () => $factory->create(NewCar::class))
                ->toThrow(TypeError::class, NewAnimal::class)
            ;
        });

        test('enforces new<T> on subsequent parameters using bound class-string template T', function () {
            $factory = new NewUtilityFactory();

            $factory->registerInstance(NewDog::class, new NewDog());
            expect(true)->toBeTrue();

            expect(fn () => $factory->registerInstance(NewDog::class, new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;
        });

        test('widens template T across two class-string parameters and distributes new<T> over union', function () {
            $factory = new NewUtilityFactory();

            expect($factory->pickOne(NewDog::class, NewCat::class, new NewDog()))->toBeInstanceOf(NewDog::class)
                ->and($factory->pickOne(NewDog::class, NewCat::class, new NewCat()))->toBeInstanceOf(NewCat::class)
            ;

            expect(fn () => $factory->pickOne(NewDog::class, NewCat::class, new NewAnimal()))
                ->toThrow(TypeError::class)
            ;
        });
    });

    describe('2. Concrete & Utility Arguments Inside new<...>', function () {
        test('enforces new<Dog::class>, new<self::CONST>, new<class-string<X>>, and new<A::class|B::class>', function () {
            $factory = new NewUtilityFactory();

            expect($factory->returnConcreteClassConst(new NewDog()))->toBeInstanceOf(NewDog::class);
            expect(fn () => $factory->returnConcreteClassConst(new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;

            expect($factory->returnFromClassConstant(new NewDog()))->toBeInstanceOf(NewDog::class);
            expect(fn () => $factory->returnFromClassConstant(new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;

            expect($factory->returnFromClassStringBound(new NewCat()))->toBeInstanceOf(NewCat::class);
            expect(fn () => $factory->returnFromClassStringBound(new NewCar()))
                ->toThrow(TypeError::class, NewAnimal::class)
            ;

            expect($factory->returnFromUnionClassConst(new NewDog()))->toBeInstanceOf(NewDog::class)
                ->and($factory->returnFromUnionClassConst(new NewCat()))->toBeInstanceOf(NewCat::class)
            ;
            expect(fn () => $factory->returnFromUnionClassConst(new NewCar()))
                ->toThrow(TypeError::class)
            ;
        });

        test('enforces new<Map[K]> on array shape aliases, constant arrays, and value-of<self::CLASS_MAP>', function () {
            $factory = new NewUtilityFactory();

            expect($factory->createFromShapeAlias('dog', new NewDog()))->toBeInstanceOf(NewDog::class)
                ->and($factory->createFromShapeAlias('cat', new NewCat()))->toBeInstanceOf(NewCat::class)
            ;
            expect(fn () => $factory->createFromShapeAlias('dog', new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;

            expect($factory->createFromBoundedShapeAlias('cat', new NewCat()))->toBeInstanceOf(NewCat::class);
            expect(fn () => $factory->createFromBoundedShapeAlias('cat', new NewDog()))
                ->toThrow(TypeError::class, NewCat::class)
            ;

            expect($factory->createFromConstArray('dog', new NewDog()))->toBeInstanceOf(NewDog::class)
                ->and($factory->createFromConstArray('cat', new NewCat()))->toBeInstanceOf(NewCat::class)
            ;
            expect(fn () => $factory->createFromConstArray('dog', new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;

            expect($factory->returnFromValueOfConstMap(new NewDog()))->toBeInstanceOf(NewDog::class);
            expect(fn () => $factory->returnFromValueOfConstMap(new NewCar()))
                ->toThrow(TypeError::class)
            ;
        });

        test('enforces inline @var new<Dog::class>', function () {
            $factory = new NewUtilityFactory();

            expect($factory->checkInlineNewVar(new NewDog()))->toBeInstanceOf(NewDog::class);
            expect(fn () => $factory->checkInlineNewVar(new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;
        });
    });

    describe('3. Class-Level Generic Factory with @template T of class-string<X>', function () {
        test('binds literal class-string on instance and enforces new<T> on methods and generic parameters', function () {
            $dogFactory = new TypedClassFactory(NewDog::class);
            $catFactory = new TypedClassFactory(NewCat::class);

            expect($dogFactory->make())->toBeInstanceOf(NewDog::class)
                ->and($catFactory->make())->toBeInstanceOf(NewCat::class)
                ->and(acceptDogFactory($dogFactory))->toBeInstanceOf(NewDog::class)
            ;

            $dogFactory->accept(new NewDog());
            expect(fn () => $dogFactory->accept(new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;

            expect(fn () => $dogFactory->makeWrong(new NewCat()))
                ->toThrow(TypeError::class, NewDog::class)
            ;

            expect(fn () => acceptDogFactory($catFactory))
                ->toThrow(TypeError::class)
            ;

            /** @var TypedClassFactory<NewDog::class> $preBound */
            $preBound = new TypedClassFactory(NewDog::class);
            expect($preBound->make())->toBeInstanceOf(NewDog::class);
        });
    });
});
