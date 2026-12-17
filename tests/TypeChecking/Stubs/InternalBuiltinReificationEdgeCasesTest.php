<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

class FixtureStubEdgeDog
{
    public function __construct(public string $name = 'Rex', public int $age = 3)
    {
    }
}

class FixtureStubEdgeCar
{
    public function __construct(public string $model = 'Sedan')
    {
    }
}

/**
 * Boots TypePHP with a temporary internal stub file and executes an instrumented runner script.
 *
 * @param callable(array<string, mixed>, string): void $assert
 */
$runEdgeCaseWithStub = static function (string $stubContent, string $runnerContent, callable $assert): void {
    $sysTemp = realpath(sys_get_temp_dir());
    $baseTemp = rtrim(str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir()), '/');
    $rawTempDir = $baseTemp . '/typephp_builtin_edge_' . uniqid('', true);
    mkdir($rawTempDir, 0777, true);
    $realTempDir = realpath($rawTempDir);
    $tempDir = str_replace('\\', '/', $realTempDir !== false ? $realTempDir : $rawTempDir);

    $stubPath = $tempDir . '/builtins_edge.stub';
    $runnerPath = $tempDir . '/runner_edge.php';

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
        $assert($res, $tempDir);
    } finally {
        @unlink($stubPath);
        @unlink($runnerPath);
        @rmdir($tempDir);
        Config::reset();
        TypePHP::boot();
    }
};

describe('Internal Stub Reification Edge Cases (TDD Reproductions)', function () use ($runEdgeCaseWithStub) {
    describe('1. Annotated new with variable / referenceable constructor arguments', function () use ($runEdgeCaseWithStub) {
        test('enforces internal __construct @param contracts and pre-binds wider invariant types when annotated new receives variable arguments', function () use ($runEdgeCaseWithStub) {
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

return [
    'inlineNewWithBadVarArg' => static function (): ArrayObject {
        $badItems = ['bad' => new FixtureStubEdgeCar()];

        return /** @var ArrayObject<string, FixtureStubEdgeDog> */ new ArrayObject($badItems);
    },
    'chainedNewWithBadVarArg' => static function (): int {
        $badItems = ['bad' => new FixtureStubEdgeCar()];

        /** @var ArrayObject<string, FixtureStubEdgeDog> */
        return (new ArrayObject($badItems))->count();
    },
    'preboundWidenedUnionWithVarArg' => static function (): ArrayObject {
        $onlyInts = ['a' => 1];

        /** @var ArrayObject<string, int|string> $ao */
        $ao = new ArrayObject($onlyInts);
        $ao->append('now_a_string_is_allowed');

        return $ao;
    },
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res): void {
                /** @var Closure(): mixed $inlineNewWithBadVarArg */
                $inlineNewWithBadVarArg = $res['inlineNewWithBadVarArg'];
                /** @var Closure(): mixed $chainedNewWithBadVarArg */
                $chainedNewWithBadVarArg = $res['chainedNewWithBadVarArg'];
                /** @var Closure(): ArrayObject<string, int|string> $preboundWidenedUnionWithVarArg */
                $preboundWidenedUnionWithVarArg = $res['preboundWidenedUnionWithVarArg'];

                expect($inlineNewWithBadVarArg)->toThrow(TypeError::class, FixtureStubEdgeDog::class);
                expect($chainedNewWithBadVarArg)->toThrow(TypeError::class, FixtureStubEdgeDog::class);

                $widenedAo = $preboundWidenedUnionWithVarArg();
                expect(TypePHP::getGenericTypes($widenedAo))->toBe([
                    'TKey' => 'string',
                    'TValue' => '(int | string)',
                ]);
            });
        });
    });

    describe('2. By-ref methods, unpacked arguments, named arguments, and 0-arg constructors', function () use ($runEdgeCaseWithStub) {
        test('enforces by-ref internal function contracts when called with named arguments (in-order and out-of-order)', function () use ($runEdgeCaseWithStub) {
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

$dogs = [new FixtureStubEdgeDog('Zoe', 5), new FixtureStubEdgeDog('Ada', 2)];
usort(
    callback: fn (FixtureStubEdgeDog $a, FixtureStubEdgeDog $b): int => $a->age <=> $b->age,
    array: $dogs,
);

return [
    'sortedNames' => array_map(static fn (FixtureStubEdgeDog $d): string => $d->name, $dogs),
    'namedInOrderInvalidCallback' => static function (): bool {
        $items = [new FixtureStubEdgeDog('Rex')];

        return usort(
            array: $items,
            callback: fn (FixtureStubEdgeCar $a, FixtureStubEdgeCar $b): int => 0,
        );
    },
    'namedReverseOrderInvalidCallbackReturn' => static function (): bool {
        $items = [new FixtureStubEdgeDog('Rex', 3), new FixtureStubEdgeDog('Ada', 1)];

        return usort(
            callback: fn (FixtureStubEdgeDog $a, FixtureStubEdgeDog $b): mixed => 'not_an_int',
            array: $items,
        );
    },
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res): void {
                /** @var Closure(): mixed $namedInOrderInvalidCallback */
                $namedInOrderInvalidCallback = $res['namedInOrderInvalidCallback'];
                /** @var Closure(): mixed $namedReverseOrderInvalidCallbackReturn */
                $namedReverseOrderInvalidCallbackReturn = $res['namedReverseOrderInvalidCallbackReturn'];

                expect($res['sortedNames'])->toBe(['Ada', 'Zoe']);
                expect($namedInOrderInvalidCallback)->toThrow(TypeError::class, FixtureStubEdgeCar::class);
                expect($namedReverseOrderInvalidCallbackReturn)->toThrow(TypeError::class, 'must be of type int');
            });
        });

        test('enforces internal constructor and by-ref function contracts when non-by-ref arguments use ...$unpack', function () use ($runEdgeCaseWithStub) {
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
}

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

/**
 * @extends ArrayObject<string, FixtureStubEdgeDog>
 */
class FixtureEdgeUnpackDogArrayObject extends ArrayObject
{
}

$unpackedValidAo = new ArrayObject(...[['first' => new FixtureStubEdgeDog('Rex')]]);

return [
    'unpackedValidAo' => $unpackedValidAo,
    'unpackedSubclassInvalidCtor' => static function (): FixtureEdgeUnpackDogArrayObject {
        $args = [['bad' => new FixtureStubEdgeCar()]];

        return new FixtureEdgeUnpackDogArrayObject(...$args);
    },
    'unpackedArrayPushInvalid' => static function (): int {
        $dogs = [new FixtureStubEdgeDog('Rex')];
        $extra = [new FixtureStubEdgeCar()];

        return array_push($dogs, ...$extra);
    },
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res): void {
                $unpackedValidAo = $res['unpackedValidAo'];
                \assert($unpackedValidAo instanceof ArrayObject);
                /** @var Closure(): mixed $unpackedSubclassInvalidCtor */
                $unpackedSubclassInvalidCtor = $res['unpackedSubclassInvalidCtor'];
                /** @var Closure(): mixed $unpackedArrayPushInvalid */
                $unpackedArrayPushInvalid = $res['unpackedArrayPushInvalid'];

                expect(TypePHP::getGenericTypes($unpackedValidAo))->toBe([
                    'TKey' => 'string',
                    'TValue' => FixtureStubEdgeDog::class,
                ]);
                expect($unpackedSubclassInvalidCtor)->toThrow(TypeError::class, FixtureStubEdgeDog::class);
                expect($unpackedArrayPushInvalid)->toThrow(TypeError::class, FixtureStubEdgeDog::class);
            });
        });

        test('preserves native by-ref parameter mutation on stubbed internal instance methods (SplFileObject::flock)', function () use ($runEdgeCaseWithStub) {
            $stub = <<<'PHP'
<?php

class SplFileObject
{
    /**
     * @param int $operation
     * @param int|null &$wouldBlock
     * @param-out int $wouldBlock
     */
    public function flock(int $operation, ?int &$wouldBlock = null): bool {}
}
PHP;

            $runner = <<<'PHP'
<?php

declare(strict_types=1);

return [
    'captureFlockWouldBlock' => static function (string $lockFilePath): ?int {
        $file = new SplFileObject($lockFilePath, 'c+');
        $wouldBlock = null;
        $file->flock(LOCK_EX | LOCK_NB, $wouldBlock);
        $file->flock(LOCK_UN);

        return $wouldBlock;
    },
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res, string $tempDir): void {
                $lockFilePath = $tempDir . '/lockfile_mut.txt';
                file_put_contents($lockFilePath, 'lock');

                try {
                    /** @var Closure(string): ?int $captureFlockWouldBlock */
                    $captureFlockWouldBlock = $res['captureFlockWouldBlock'];

                    // Native flock() mutates $wouldBlock from null to 0 by reference.
                    expect($captureFlockWouldBlock($lockFilePath))->toBe(0);
                } finally {
                    @unlink($lockFilePath);
                }
            });
        });

        test('enforces @param-out contracts on stubbed internal instance methods with by-ref parameters (SplFileObject::flock)', function () use ($runEdgeCaseWithStub) {
            $stub = <<<'PHP'
<?php

class SplFileObject
{
    /**
     * @param int $operation
     * @param int|null &$wouldBlock
     * @param-out positive-int $wouldBlock
     */
    public function flock(int $operation, ?int &$wouldBlock = null): bool {}
}
PHP;

            $runner = <<<'PHP'
<?php

declare(strict_types=1);

return [
    'testFlockParamOutViolation' => static function (string $lockFilePath): ?int {
        $file = new SplFileObject($lockFilePath, 'c+');
        $wouldBlock = null;
        $file->flock(LOCK_EX | LOCK_NB, $wouldBlock);
        $file->flock(LOCK_UN);

        return $wouldBlock;
    },
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res, string $tempDir): void {
                $lockFilePath = $tempDir . '/lockfile_out.txt';
                file_put_contents($lockFilePath, 'lock');

                try {
                    /** @var Closure(string): ?int $testFlockParamOutViolation */
                    $testFlockParamOutViolation = $res['testFlockParamOutViolation'];

                    // Native flock() sets $wouldBlock = 0 by reference, which violates @param-out positive-int!
                    expect(static fn () => $testFlockParamOutViolation($lockFilePath))
                        ->toThrow(TypeError::class, 'positive-int')
                    ;
                } finally {
                    @unlink($lockFilePath);
                }
            });
        });

        test('validates 0-argument internal constructors against stubbed default parameter contracts and template defaults', function () use ($runEdgeCaseWithStub) {
            $stub = <<<'PHP'
<?php

/**
 * @template T = int
 */
class SplQueue
{
    public function __construct() {}
}

/**
 * @template TKey of array-key
 * @template TValue
 */
class ArrayObject
{
    /** @param non-empty-array<TKey, TValue> $array */
    public function __construct(array|object $array = []) {}
}
PHP;

            $runner = <<<'PHP'
<?php

declare(strict_types=1);

$defaultQueue = new SplQueue();

return [
    'defaultQueue' => $defaultQueue,
    'zeroArgViolatingDefaultCtor' => static fn (): ArrayObject => new ArrayObject(),
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res): void {
                $defaultQueue = $res['defaultQueue'];
                \assert($defaultQueue instanceof SplQueue);
                /** @var Closure(): mixed $zeroArgViolatingDefaultCtor */
                $zeroArgViolatingDefaultCtor = $res['zeroArgViolatingDefaultCtor'];

                expect(TypePHP::getGenericType($defaultQueue))->toBe('int');
                expect($zeroArgViolatingDefaultCtor)->toThrow(TypeError::class, 'non-empty');
            });
        });
    });

    describe('3. Variadic callable and Traversable argument wrapping on internal stubs', function () use ($runEdgeCaseWithStub) {
        test('wraps variadic callable and Traversable arguments passed to stubbed internal functions', function () use ($runEdgeCaseWithStub) {
            $stub = <<<'PHP'
<?php

/**
 * @param callable(mixed ...$forwarded): mixed $callback
 * @param (callable(int): positive-int)|Traversable<int, positive-int> ...$args
 */
function call_user_func(callable $callback, mixed ...$args): mixed {}
PHP;

            $runner = <<<'PHP'
<?php

declare(strict_types=1);

return [
    'variadicCallableInvalidReturn' => static function (): mixed {
        return call_user_func(
            static fn (callable $cb): int => $cb(5),
            static fn (int $n): int => $n - 100,
        );
    },
    'variadicTraversableInvalidYield' => static function (): mixed {
        $badGen = (static function (): Generator {
            yield 10;
            yield -5;
        })();

        return call_user_func(
            static fn (Traversable $stream): array => iterator_to_array($stream),
            $badGen,
        );
    },
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res): void {
                /** @var Closure(): mixed $variadicCallableInvalidReturn */
                $variadicCallableInvalidReturn = $res['variadicCallableInvalidReturn'];
                /** @var Closure(): mixed $variadicTraversableInvalidYield */
                $variadicTraversableInvalidYield = $res['variadicTraversableInvalidYield'];

                expect($variadicCallableInvalidReturn)->toThrow(TypeError::class, 'positive-int');
                expect($variadicTraversableInvalidYield)->toThrow(TypeError::class, 'positive-int');
            });
        });
    });

    describe('4. Implicit operator dispatches on reified internal objects and first-class callables', function () use ($runEdgeCaseWithStub) {
        test('enforces ArrayAccess bracket mutations, reads, and unsets on reified internal ArrayObject without variable @var', function () use ($runEdgeCaseWithStub) {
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

    /**
     * @param TKey $key
     */
    public function offsetUnset(mixed $key): void {}
}
PHP;

            $runner = <<<'PHP'
<?php

declare(strict_types=1);

$dogAo = new ArrayObject(['first' => new FixtureStubEdgeDog('Rex')]);
$dogAo['second'] = new FixtureStubEdgeDog('Max');

return [
    'dogAo' => $dogAo,
    'bracketAssignInvalidValue' => static function () use ($dogAo): void {
        $dogAo['third'] = new FixtureStubEdgeCar();
    },
    'bracketAssignInvalidKey' => static function () use ($dogAo): void {
        $dogAo[123] = new FixtureStubEdgeDog('Luna');
    },
    'bracketAppendInvalidValue' => static function () use ($dogAo): void {
        $dogAo[] = new FixtureStubEdgeCar();
    },
    'bracketReadInvalidKey' => static fn (): mixed => $dogAo[123],
    'bracketUnsetInvalidKey' => static function () use ($dogAo): void {
        unset($dogAo[123]);
    },
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res): void {
                /** @var Closure(): mixed $bracketAssignInvalidValue */
                $bracketAssignInvalidValue = $res['bracketAssignInvalidValue'];
                /** @var Closure(): mixed $bracketAssignInvalidKey */
                $bracketAssignInvalidKey = $res['bracketAssignInvalidKey'];
                /** @var Closure(): mixed $bracketAppendInvalidValue */
                $bracketAppendInvalidValue = $res['bracketAppendInvalidValue'];
                /** @var Closure(): mixed $bracketReadInvalidKey */
                $bracketReadInvalidKey = $res['bracketReadInvalidKey'];
                /** @var Closure(): mixed $bracketUnsetInvalidKey */
                $bracketUnsetInvalidKey = $res['bracketUnsetInvalidKey'];

                expect($bracketAssignInvalidValue)->toThrow(TypeError::class, FixtureStubEdgeDog::class);
                expect($bracketAssignInvalidKey)->toThrow(TypeError::class, 'string');
                expect($bracketAppendInvalidValue)->toThrow(TypeError::class, FixtureStubEdgeDog::class);
                expect($bracketReadInvalidKey)->toThrow(TypeError::class, 'string');
                expect($bracketUnsetInvalidKey)->toThrow(TypeError::class, 'string');
            });
        });

        test('enforces element and key types during foreach iteration over a reified internal Traversable', function () use ($runEdgeCaseWithStub) {
            $stub = <<<'PHP'
<?php

/**
 * @template TKey of array-key
 * @template TValue
 * @implements SeekableIterator<TKey, TValue>
 */
class ArrayIterator implements SeekableIterator
{
    /** @return TValue */
    public function current(): mixed {}

    /** @return TKey */
    public function key(): string|int|null {}
}
PHP;

            $runner = <<<'PHP'
<?php

declare(strict_types=1);

$seedCorrupted =
    /** @typephp-ignore */
    static fn (): ArrayIterator => new ArrayIterator(['valid_key' => new FixtureStubEdgeCar()]);

$makeReifiedCorrupted = static function () use ($seedCorrupted): ArrayIterator {
    /** @var ArrayIterator<string, FixtureStubEdgeDog> */
    return $seedCorrupted();
};

$reifiedIterator = $makeReifiedCorrupted();

return [
    'reifiedIterator' => $reifiedIterator,
    'iterateReifiedInternalTraversable' => static function () use ($reifiedIterator): array {
        $out = [];
        foreach ($reifiedIterator as $k => $v) {
            $out[$k] = $v;
        }

        return $out;
    },
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res): void {
                $reifiedIterator = $res['reifiedIterator'];
                \assert($reifiedIterator instanceof ArrayIterator);
                /** @var Closure(): mixed $iterateReifiedInternalTraversable */
                $iterateReifiedInternalTraversable = $res['iterateReifiedInternalTraversable'];

                expect(TypePHP::getGenericTypes($reifiedIterator))->toBe([
                    'TKey' => 'string',
                    'TValue' => FixtureStubEdgeDog::class,
                ]);
                expect($iterateReifiedInternalTraversable)->toThrow(TypeError::class, FixtureStubEdgeDog::class);
            });
        });

        test('enforces contracts and reifies returns on first-class callables of stubbed internal functions and methods', function () use ($runEdgeCaseWithStub) {
            $stub = <<<'PHP'
<?php

/**
 * @param positive-int $num
 * @return positive-int
 */
function abs(int|float $num): int|float {}

/**
 * @template T
 */
class SplStack
{
    /** @param T $value */
    public function push(mixed $value): void {}
}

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
}
PHP;

            $runner = <<<'PHP'
<?php

declare(strict_types=1);

/** @var SplStack<int> */
$intStack = new SplStack();
$pusher = $intStack->push(...);
$pusher(10);

$absFn = abs(...);

$fromArrayFactory = SplFixedArray::fromArray(...);
$reifiedDogs = $fromArrayFactory([new FixtureStubEdgeDog('Rex')]);

return [
    'reifiedDogs' => $reifiedDogs,
    'firstClassMethodInvalidArg' => static fn () => $pusher('not_an_int'),
    'firstClassFuncInvalidArg' => static fn () => $absFn(-5),
];
PHP;

            $runEdgeCaseWithStub($stub, $runner, static function (array $res): void {
                $reifiedDogs = $res['reifiedDogs'];
                \assert($reifiedDogs instanceof SplFixedArray);
                /** @var Closure(): mixed $firstClassMethodInvalidArg */
                $firstClassMethodInvalidArg = $res['firstClassMethodInvalidArg'];
                /** @var Closure(): mixed $firstClassFuncInvalidArg */
                $firstClassFuncInvalidArg = $res['firstClassFuncInvalidArg'];

                expect(TypePHP::getGenericType($reifiedDogs))->toBe(FixtureStubEdgeDog::class);
                expect($firstClassMethodInvalidArg)->toThrow(TypeError::class, 'int');
                expect($firstClassFuncInvalidArg)->toThrow(TypeError::class, 'positive-int');
            });
        });
    });
});
