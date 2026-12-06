<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\CallablesAndIterators;

use ArrayIterator;
use IteratorAggregate;
use Traversable;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Checker\ParamChecker;
use TypePHP\Internal\Checker\ReturnChecker;
use TypePHP\Internal\Resolver\HierarchyResolver;
use TypePHP\TypePHP;

/**
 * @template K of string|int|object
 * @template V
 */
final class CowBackingStore
{
    /**
     * @var array<string, K>
     */
    public array $keys = [];

    /**
     * @var array<string, V>
     */
    public array $values = [];

    /**
     * @param iterable<K, V> $entries
     */
    public function __construct(iterable $entries = [])
    {
        foreach ($entries as $k => $v) {
            $hash = \is_object($k) ? 'o:' . spl_object_id($k) : (\is_int($k) ? 'i:' . $k : 's:' . $k);
            $this->keys[$hash] = $k;
            $this->values[$hash] = $v;
        }
    }
}

/**
 * @template K of string|int|object
 * @template V
 *
 * @implements IteratorAggregate<K, V>
 */
trait CowHashMapTrait
{
    /**
     * @var CowBackingStore<K, V>
     */
    public CowBackingStore $store;

    public int $rebuiltCount = 0;

    /**
     * @param iterable<K, V> $entries
     */
    public function __construct(iterable $entries = [])
    {
        if ($entries instanceof CowHashMapBase) {
            $this->store = clone $entries->store;

            return;
        }

        $this->rebuiltCount++;
        $this->store = new CowBackingStore($entries);
    }

    public function getIterator(): Traversable
    {
        foreach ($this->store->keys as $hash => $key) {
            yield $key => $this->store->values[$hash];
        }
    }
}

/**
 * @template K of string|int|object
 * @template V
 *
 * @implements IteratorAggregate<K, V>
 */
abstract class CowHashMapBase implements IteratorAggregate
{
    /**
     * @use CowHashMapTrait<K, V>
     */
    use CowHashMapTrait;
}

/**
 * @template K of string|int|object
 * @template V
 *
 * @extends CowHashMapBase<K, V>
 */
final class CowImmutableHashMap extends CowHashMapBase
{
}

/**
 * @template K of string|int|object
 * @template V
 *
 * @extends CowHashMapBase<K, V>
 */
final class CowMutableHashMap extends CowHashMapBase
{
    /**
     * @return CowImmutableHashMap<K, V>
     */
    public function toImmutable(): CowImmutableHashMap
    {
        return new CowImmutableHashMap($this);
    }
}

/**
 * @template K of string|int|object
 * @template V
 *
 * @implements IteratorAggregate<K, V>
 */
final class DelegatingCowImmutableMap implements IteratorAggregate
{
    /**
     * @var CowBackingStore<K, V>
     */
    public CowBackingStore $store;

    public int $rebuiltCount = 0;

    /**
     * @param iterable<K, V> $entries
     */
    public function __construct(iterable $entries = [])
    {
        $this->store = $this->resolveStore($entries);
    }

    /**
     * @param iterable<K, V> $entries
     *
     * @return CowBackingStore<K, V>
     */
    private function resolveStore(iterable $entries): CowBackingStore
    {
        if ($entries instanceof CowHashMapBase) {
            return clone $entries->store;
        }

        $this->rebuiltCount++;

        return new CowBackingStore($entries);
    }

    public function getIterator(): Traversable
    {
        foreach ($this->store->keys as $hash => $key) {
            yield $key => $this->store->values[$hash];
        }
    }
}

trait MixedTraitAliasCostFixtureTrait
{
    /**
     * @param positive-int $n
     */
    public function strictTarget(int $n): int
    {
        return $n;
    }

    public function fastUncontracted(int $n): int
    {
        return $n;
    }
}

final class MixedTraitAliasCostHost
{
    use MixedTraitAliasCostFixtureTrait {
        strictTarget as strictTargetAlias;
    }

    public function strictTarget(int $n): int
    {
        return $n;
    }
}

/**
 * @param iterable<positive-int> $items
 *
 * @return list<positive-int>
 */
function inspectIterableIdentity(iterable $items, bool &$usedFastPath = false): array
{
    if ($items instanceof ArrayIterator) {
        $usedFastPath = true;

        /** @var list<positive-int> $copy */
        $copy = $items->getArrayCopy();

        return $copy;
    }

    $usedFastPath = false;
    $out = [];
    foreach ($items as $item) {
        $out[] = $item;
    }

    return $out;
}

/**
 * @return list<mixed>
 */
function iteratePureTraitMethod(): array
{
    $host = new class () {
        use PureIterableConsumerTrait;
    };

    return $host->collect(new ArrayIterator([1, -5]));
}

trait PureIterableConsumerTrait
{
    /**
     * @param iterable<positive-int> $items
     *
     * @return list<positive-int>
     */
    public function collect(iterable $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item;
        }

        return $out;
    }
}

afterEach(function (): void {
    TypePHP::resetConfig();
});

describe('IteratorProxy Transparency, Copy-on-Write & Per-Method Trait Alias Fast-Skip', function () {
    test('preserves instanceof and O(1) copy-on-write memory when passing Traversable collection to trait/inherited iterable<K, V> constructor', function () {
        $warmup = (new CowMutableHashMap(['warmup' => 1]))->toImmutable();
        unset($warmup);

        $data = [];
        for ($i = 0; $i < 5000; $i++) {
            $data['key_' . $i] = $i;
        }

        $mutable = new CowMutableHashMap($data);

        $memBefore = memory_get_usage();
        $immutable = $mutable->toImmutable();
        $memDelta = memory_get_usage() - $memBefore;

        expect($immutable->rebuiltCount)->toBe(0)
            ->and($immutable->store)->not->toBe($mutable->store)
            ->and(\count($immutable->store->values))->toBe(5000)
            ->and($memDelta)->toBeLessThan(8192)
        ;
    });

    test('preserves instanceof copy-on-write when constructor delegates iterable parameter to helper method', function () {
        $mutable = new CowMutableHashMap(['a' => 1, 'b' => 2]);
        $delegated = new DelegatingCowImmutableMap($mutable);

        expect($delegated->rebuiltCount)->toBe(0)
            ->and($delegated->store->values)->toBe(['s:a' => 1, 's:b' => 2])
        ;
    });

    test('preserves instanceof ArrayIterator on standalone function with @param iterable<positive-int>', function () {
        $iter = new ArrayIterator([10, 20, 30]);
        $usedFastPath = false;

        expect(inspectIterableIdentity($iter, $usedFastPath))->toBe([10, 20, 30])
            ->and($usedFastPath)->toBeTrue()
        ;
    });

    test('still wraps iterable parameters in IteratorProxy when body purely iterates them', function () {
        expect(fn () => iteratePureTraitMethod())->toThrow(TypeError::class);
    });

    test('only bypasses fast-skip caches for aliased origin methods, keeping non-aliased trait methods fast-cached', function () {
        $host = new MixedTraitAliasCostHost();

        $host->fastUncontracted(-1);
        $host->strictTarget(-1);
        expect($host->strictTargetAlias(5))->toBe(5);
        expect(fn () => $host->strictTargetAlias(-5))->toThrow(TypeError::class);

        expect(ParamChecker::$noParamContractCache[MixedTraitAliasCostHost::class . '::fastUncontracted'] ?? false)->toBeTrue()
            ->and(ReturnChecker::$noReturnContractCache[MixedTraitAliasCostHost::class . '::fastUncontracted'] ?? false)->toBeTrue()
            ->and(isset(HierarchyResolver::$aliasedOriginKeyCache[MixedTraitAliasCostHost::class . '::fastUncontracted']))->toBeFalse()
            ->and(isset(HierarchyResolver::$aliasedOriginKeyCache[MixedTraitAliasCostHost::class . '::strictTarget']))->toBeTrue()
        ;
    });
});
