<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

class FixtureBuiltinDog
{
    public function __construct(public string $name = 'Rex', public int $age = 3)
    {
    }
}

class FixtureBuiltinCar
{
    public function __construct(public string $model = 'Sedan')
    {
    }
}

/**
 * Writes a temporary stub + runner script, boots TypePHP with that stub, executes the runner,
 * runs assertions while the stub config & WeakMap bindings are active, and cleans up.
 *
 * @param callable(array<string, mixed>): void $assert
 */
$runWithBuiltinStub = static function (string $stubContent, string $runnerContent, callable $assert): void {
    $sysTemp = realpath(sys_get_temp_dir());
    $baseTemp = rtrim(str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir()), '/');
    $rawTempDir = $baseTemp . '/typephp_builtin_stub_' . uniqid('', true);
    mkdir($rawTempDir, 0777, true);
    $realTempDir = realpath($rawTempDir);
    $tempDir = str_replace('\\', '/', $realTempDir !== false ? $realTempDir : $rawTempDir);

    $stubPath = $tempDir . '/builtins.stub';
    $runnerPath = $tempDir . '/runner.php';

    file_put_contents($stubPath, $stubContent);
    file_put_contents($runnerPath, $runnerContent);

    try {
        Config::set([
            'cache' => false,
            'include' => [$tempDir . '/**'],
            'exclude' => ['vendor/**'],
            'stubs' => [$stubPath],
        ]);
        TypePHP::boot();

        /** @var array<string, mixed> $res */
        $res = require $runnerPath;
        $assert($res);
    } finally {
        @unlink($stubPath);
        @unlink($runnerPath);
        @rmdir($tempDir);
        Config::reset();
        TypePHP::boot();
    }
};

describe('Built-In PHP Class & Function Reification via Stubs', function () use ($runWithBuiltinStub) {
    test('SplStack: prebound @var and first-use inference enforce push() and pop()', function () use ($runWithBuiltinStub) {
        $stub = <<<'PHP'
<?php

/**
 * @template T
 */
class SplStack
{
    /** @param T $value */
    public function push(mixed $value): void {}

    /** @return T */
    public function pop(): mixed {}
}
PHP;

        $runner = <<<'PHP'
<?php

declare(strict_types=1);

/** @var SplStack<int> */
$intStack = new SplStack();
$intStack->push(10);
$intStack->push(20);

$dogStack = new SplStack();
$dogStack->push(new FixtureBuiltinDog('Buddy'));

return [
    'intStack' => $intStack,
    'dogStack' => $dogStack,
    'pushInvalidInt' => static fn () => $intStack->push('not_an_int'),
    'pushInvalidDog' => static fn () => $dogStack->push(new FixtureBuiltinCar()),
];
PHP;

        $runWithBuiltinStub($stub, $runner, static function (array $res): void {
            $intStack = $res['intStack'];
            $dogStack = $res['dogStack'];
            \assert($intStack instanceof SplStack);
            \assert($dogStack instanceof SplStack);
            /** @var Closure(): mixed $pushInvalidInt */
            $pushInvalidInt = $res['pushInvalidInt'];
            /** @var Closure(): mixed $pushInvalidDog */
            $pushInvalidDog = $res['pushInvalidDog'];

            expect(TypePHP::getGenericType($intStack))->toBe('int')
                ->and($intStack->pop())->toBe(20)
                ->and(TypePHP::getGenericType($dogStack))->toBe(FixtureBuiltinDog::class)
            ;

            expect($pushInvalidInt)->toThrow(TypeError::class, 'SplStack::push(): Argument $value (template T = int) must be of type int');
            expect($pushInvalidDog)->toThrow(TypeError::class, FixtureBuiltinDog::class);
        });
    });

    test('ArrayObject: infers from literal and variable constructor args, validates prebound constructors, and enforces append()', function () use ($runWithBuiltinStub) {
        $stub = <<<'PHP'
<?php

/**
 * @template TKey of array-key
 * @template TValue
 */
class ArrayObject
{
    /** @param array<TKey, TValue> $array */
    public function __construct(array|object $array = []) {}

    /** @param TValue $value */
    public function append(mixed $value): void {}
}
PHP;

        $runner = <<<'PHP'
<?php

declare(strict_types=1);

$dogAo = new ArrayObject(['first' => new FixtureBuiltinDog('Rex')]);
$dogAo->append(new FixtureBuiltinDog('Max'));

$initialVar = ['k' => new FixtureBuiltinDog('Luna')];
$varAo = new ArrayObject($initialVar);

return [
    'dogAo' => $dogAo,
    'varAo' => $varAo,
    'appendInvalidDogAo' => static fn () => $dogAo->append(new FixtureBuiltinCar()),
    'appendInvalidVarAo' => static fn () => $varAo->append(new FixtureBuiltinCar()),
    'invalidPreboundCtor' => static function (): ArrayObject {
        /** @var ArrayObject<string, FixtureBuiltinDog> */
        return new ArrayObject(['bad' => new FixtureBuiltinCar()]);
    },
];
PHP;

        $runWithBuiltinStub($stub, $runner, static function (array $res): void {
            $dogAo = $res['dogAo'];
            $varAo = $res['varAo'];
            \assert($dogAo instanceof ArrayObject);
            \assert($varAo instanceof ArrayObject);
            /** @var Closure(): mixed $appendInvalidDogAo */
            $appendInvalidDogAo = $res['appendInvalidDogAo'];
            /** @var Closure(): mixed $appendInvalidVarAo */
            $appendInvalidVarAo = $res['appendInvalidVarAo'];
            /** @var Closure(): mixed $invalidPreboundCtor */
            $invalidPreboundCtor = $res['invalidPreboundCtor'];

            expect(TypePHP::getGenericTypes($dogAo))->toBe(['TKey' => 'string', 'TValue' => FixtureBuiltinDog::class])
                ->and(TypePHP::getGenericTypes($varAo))->toBe(['TKey' => 'string', 'TValue' => FixtureBuiltinDog::class])
            ;

            expect($appendInvalidDogAo)->toThrow(TypeError::class, FixtureBuiltinDog::class);
            expect($appendInvalidVarAo)->toThrow(TypeError::class, FixtureBuiltinDog::class);
            expect($invalidPreboundCtor)->toThrow(TypeError::class, FixtureBuiltinDog::class);
        });
    });

    test('SplFixedArray::fromArray and WeakMap enforce static factories and template upper bounds', function () use ($runWithBuiltinStub) {
        $stub = <<<'PHP'
<?php

/**
 * @template T
 */
class SplFixedArray
{
    /**
     * @template TItem
     * @param array<int|string, TItem> $array
     * @return SplFixedArray<TItem>
     */
    public static function fromArray(array $array, bool $preserveKeys = true): SplFixedArray {}

    /** @return T|null */
    public function offsetGet(int $index): mixed {}
}

/**
 * @template TKey of object
 * @template TValue
 */
class WeakMap
{
}
PHP;

        $runner = <<<'PHP'
<?php

declare(strict_types=1);

$dogs = SplFixedArray::fromArray([new FixtureBuiltinDog('Rex'), new FixtureBuiltinDog('Ada')]);

return [
    'dogs' => $dogs,
    'firstDog' => $dogs->offsetGet(0),
    'mixedFromArray' => static function (): SplFixedArray {
        /** @template-bind <FixtureBuiltinDog> */
        return SplFixedArray::fromArray([new FixtureBuiltinDog('Rex'), new FixtureBuiltinCar()]);
    },
    'invalidWeakMapBound' => static function (): WeakMap {
        /** @var WeakMap<int, string> */
        return new WeakMap();
    },
];
PHP;

        $runWithBuiltinStub($stub, $runner, static function (array $res): void {
            $dogs = $res['dogs'];
            \assert($dogs instanceof SplFixedArray);
            /** @var Closure(): mixed $mixedFromArray */
            $mixedFromArray = $res['mixedFromArray'];
            /** @var Closure(): mixed $invalidWeakMapBound */
            $invalidWeakMapBound = $res['invalidWeakMapBound'];

            expect(TypePHP::getGenericType($dogs))->toBe(FixtureBuiltinDog::class)
                ->and($res['firstDog'])->toBeInstanceOf(FixtureBuiltinDog::class)
            ;

            expect($mixedFromArray)->toThrow(TypeError::class, FixtureBuiltinDog::class);
            expect($invalidWeakMapBound)->toThrow(TypeError::class, 'does not satisfy upper bound object');
        });
    });

    test('array_map: validates bidirectional inference and @template-bind callback returns', function () use ($runWithBuiltinStub) {
        $stub = <<<'PHP'
<?php

/**
 * @template TKey of array-key
 * @template TValue
 * @template TReturn
 * @param (callable(TValue): TReturn)|null $callback
 * @param array<TKey, TValue> $array
 * @return array<TKey, TReturn>
 */
function array_map(?callable $callback, array $array, array ...$arrays): array {}
PHP;

        $runner = <<<'PHP'
<?php

declare(strict_types=1);

$mapped = array_map(
    fn (FixtureBuiltinDog $d): string => $d->name,
    ['a' => new FixtureBuiltinDog('Apollo')]
);

return [
    'mapped' => $mapped,
    'invalidInput' => static fn () => array_map(
        fn (string $s): int => strlen($s),
        ['k' => 123]
    ),
    'invalidCallbackReturn' => static function (): array {
        /** @template-bind <string, int, positive-int> */
        return array_map(fn (int $n): int => $n - 10, ['a' => 5]);
    },
];
PHP;

        $runWithBuiltinStub($stub, $runner, static function (array $res): void {
            /** @var Closure(): mixed $invalidInput */
            $invalidInput = $res['invalidInput'];
            /** @var Closure(): mixed $invalidCallbackReturn */
            $invalidCallbackReturn = $res['invalidCallbackReturn'];

            expect($res['mapped'])->toBe(['a' => 'Apollo']);
            expect($invalidInput)->toThrow(TypeError::class, 'array_map(): Argument $array[\'k\'] must be of type string');
            expect($invalidCallbackReturn)->toThrow(TypeError::class, 'positive-int');
        });
    });

    test('usort: sorts by-reference in-place and enforces callback argument and return types', function () use ($runWithBuiltinStub) {
        $stub = <<<'PHP'
<?php

/**
 * @template T
 * @param list<T> &$array
 * @param callable(T, T): int $callback
 * @return true
 */
function usort(array &$array, callable $callback): bool {}
PHP;

        $runner = <<<'PHP'
<?php

declare(strict_types=1);

$dogs = [new FixtureBuiltinDog('Zoe', 5), new FixtureBuiltinDog('Ada', 2)];
usort($dogs, fn (FixtureBuiltinDog $a, FixtureBuiltinDog $b): int => $a->age <=> $b->age);

return [
    'sortedNames' => array_map(fn (FixtureBuiltinDog $d): string => $d->name, $dogs),
    'invalidCallbackType' => static function (): bool {
        $items = [new FixtureBuiltinDog('Rex')];

        return usort($items, fn (FixtureBuiltinCar $a, FixtureBuiltinCar $b): int => 0);
    },
    'invalidCallbackReturn' => static function (): bool {
        $items = [new FixtureBuiltinDog('Rex', 3), new FixtureBuiltinDog('Ada', 1)];

        return usort($items, fn (FixtureBuiltinDog $a, FixtureBuiltinDog $b): mixed => 'not_an_int');
    },
];
PHP;

        $runWithBuiltinStub($stub, $runner, static function (array $res): void {
            /** @var Closure(): mixed $invalidCallbackType */
            $invalidCallbackType = $res['invalidCallbackType'];
            /** @var Closure(): mixed $invalidCallbackReturn */
            $invalidCallbackReturn = $res['invalidCallbackReturn'];

            expect($res['sortedNames'])->toBe(['Ada', 'Zoe']);
            expect($invalidCallbackType)->toThrow(TypeError::class, FixtureBuiltinCar::class);
            expect($invalidCallbackReturn)->toThrow(TypeError::class, 'must be of type int');
        });
    });

    test('array_push: appends by-reference in-place and rejects incompatible element types', function () use ($runWithBuiltinStub) {
        $stub = <<<'PHP'
<?php

/**
 * @template T
 * @param list<T> &$array
 * @param T ...$values
 * @return int
 */
function array_push(array &$array, mixed ...$values): int {}
PHP;

        $runner = <<<'PHP'
<?php

declare(strict_types=1);

$dogs = [new FixtureBuiltinDog('Rex')];
$count = array_push($dogs, new FixtureBuiltinDog('Max'), new FixtureBuiltinDog('Luna'));

return [
    'count' => $count,
    'names' => array_map(fn (FixtureBuiltinDog $d): string => $d->name, $dogs),
    'invalidPushItem' => static function (): int {
        $items = [new FixtureBuiltinDog('Rex')];

        return array_push($items, new FixtureBuiltinCar());
    },
];
PHP;

        $runWithBuiltinStub($stub, $runner, static function (array $res): void {
            /** @var Closure(): mixed $invalidPushItem */
            $invalidPushItem = $res['invalidPushItem'];

            expect($res['count'])->toBe(3)
                ->and($res['names'])->toBe(['Rex', 'Max', 'Luna'])
            ;

            expect($invalidPushItem)->toThrow(TypeError::class, FixtureBuiltinDog::class);
        });
    });

    test('ArrayObject subclass (@extends ArrayObject<string, FixtureBuiltinDog>) enforces inherited internal methods and constructor', function () use ($runWithBuiltinStub) {
        $stub = <<<'PHP'
<?php

/**
 * @template TKey of array-key
 * @template TValue
 */
class ArrayObject
{
    /** @param array<TKey, TValue>|object $array */
    public function __construct(array|object $array = [], int $flags = 0, string $iteratorClass = ArrayIterator::class) {}

    /**
     * @param TKey|null $key
     * @param TValue $value
     */
    public function offsetSet(mixed $key, mixed $value): void {}

    /**
     * @param TKey $key
     * @return TValue
     */
    public function offsetGet(mixed $key): mixed {}

    /** @param TValue $value */
    public function append(mixed $value): void {}
}
PHP;

        $runner = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * @extends ArrayObject<string, FixtureBuiltinDog>
 */
class FixtureDogArrayObject extends ArrayObject
{
}

$dogs = new FixtureDogArrayObject();
$dogs->offsetSet('a', new FixtureBuiltinDog('Rex'));

return [
    'dogs' => $dogs,
    'offsetSetInvalidValue' => static fn () => $dogs->offsetSet('b', new FixtureBuiltinCar()),
    'offsetSetInvalidKey' => static fn () => $dogs->offsetSet(123, new FixtureBuiltinDog('Rex')),
    'offsetGetInvalidKey' => static fn () => $dogs->offsetGet(123),
    'appendInvalidValue' => static fn () => $dogs->append(new FixtureBuiltinCar()),
    'ctorInvalidValue' => static fn () => new FixtureDogArrayObject(['a' => new FixtureBuiltinCar()]),
];
PHP;

        $runWithBuiltinStub($stub, $runner, static function (array $res): void {
            $dogs = $res['dogs'];
            \assert($dogs instanceof ArrayObject);
            /** @var Closure(): mixed $offsetSetInvalidValue */
            $offsetSetInvalidValue = $res['offsetSetInvalidValue'];
            /** @var Closure(): mixed $offsetSetInvalidKey */
            $offsetSetInvalidKey = $res['offsetSetInvalidKey'];
            /** @var Closure(): mixed $offsetGetInvalidKey */
            $offsetGetInvalidKey = $res['offsetGetInvalidKey'];
            /** @var Closure(): mixed $appendInvalidValue */
            $appendInvalidValue = $res['appendInvalidValue'];
            /** @var Closure(): mixed $ctorInvalidValue */
            $ctorInvalidValue = $res['ctorInvalidValue'];

            expect(TypePHP::getGenericTypes($dogs))->toBe([
                'TKey' => 'string',
                'TValue' => FixtureBuiltinDog::class,
            ]);

            expect($offsetSetInvalidValue)->toThrow(TypeError::class, FixtureBuiltinDog::class);
            expect($offsetSetInvalidKey)->toThrow(TypeError::class, 'string');
            expect($offsetGetInvalidKey)->toThrow(TypeError::class, 'string');
            expect($appendInvalidValue)->toThrow(TypeError::class, FixtureBuiltinDog::class);
            expect($ctorInvalidValue)->toThrow(TypeError::class, FixtureBuiltinDog::class);
        });
    });

    test('instruments runner scripts when include and stub paths traverse non-canonical or symlinked temp directories', function () {
        $rawBase = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $realTargetDir = $rawBase . '/typephp_builtin_real_' . uniqid('', true);
        $aliasLinkDir = $rawBase . '/typephp_builtin_alias_' . uniqid('', true);
        mkdir($realTargetDir, 0777, true);

        $createdLink = @symlink($realTargetDir, $aliasLinkDir);
        $uncanonicalDir = $createdLink ? ($aliasLinkDir . '/sub') : ($realTargetDir . '/sub');
        mkdir($uncanonicalDir, 0777, true);

        $stubPath = $uncanonicalDir . '/builtins.stub';
        $runnerPath = $uncanonicalDir . '/runner.php';

        file_put_contents($stubPath, <<<'PHP'
<?php

/**
 * @template T
 */
class SplStack
{
    /** @param T $value */
    public function push(mixed $value): void {}
}
PHP);

        file_put_contents($runnerPath, <<<'PHP'
<?php

declare(strict_types=1);

/** @var SplStack<int> */
$stack = new SplStack();
$stack->push(42);

return [
    'stack' => $stack,
    'pushInvalid' => static fn () => $stack->push('invalid'),
];
PHP);

        try {
            Config::set([
                'cache' => false,
                'include' => [$uncanonicalDir . '/**'],
                'exclude' => ['vendor/**'],
                'stubs' => [$stubPath],
            ]);
            TypePHP::boot();

            /** @var array<string, mixed> $res */
            $res = require $runnerPath;
            $stack = $res['stack'];
            \assert($stack instanceof SplStack);
            /** @var Closure(): mixed $pushInvalid */
            $pushInvalid = $res['pushInvalid'];

            expect(TypePHP::getGenericType($stack))->toBe('int');
            expect($pushInvalid)->toThrow(TypeError::class, 'SplStack::push(): Argument $value (template T = int) must be of type int');
        } finally {
            @unlink($stubPath);
            @unlink($runnerPath);
            @rmdir($uncanonicalDir);
            if ($createdLink) {
                if (DIRECTORY_SEPARATOR === '\\') {
                    @rmdir($aliasLinkDir);
                } else {
                    @unlink($aliasLinkDir);
                }
            }
            @rmdir($realTargetDir);
            Config::reset();
            TypePHP::boot();
        }
    });
});
