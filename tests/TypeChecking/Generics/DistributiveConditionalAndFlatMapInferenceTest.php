<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\TypePHP;

class FixtureDistCondDog
{
}

class FixtureDistCondCat
{
}

/**
 * @template E
 */
class FixtureFlattenOperation
{
    /**
     * @param iterable<E> $source
     */
    public function __construct(private iterable $source)
    {
    }

    /**
     * @return Generator<int, (E is iterable<mixed> ? value-of<E|array{}> : E)>
     */
    public function items(): Generator
    {
        foreach ($this->source as $item) {
            if (is_iterable($item)) {
                foreach ($item as $sub) {
                    yield $sub;
                }
            } else {
                yield $item;
            }
        }
    }
}

/**
 * @template E
 */
class FixtureDistCondItemList
{
    /**
     * @var list<E>
     */
    private array $items = [];

    /**
     * @param iterable<E> $data
     */
    public function __construct(iterable $data = [])
    {
        foreach ($data as $item) {
            $this->items[] = $item;
        }
    }

    /**
     * @return self<(E is null ? never : E)>
     */
    public function filterNotNull(): self
    {
        return new self((function () {
            foreach ($this->items as $item) {
                if ($item !== null) {
                    yield $item;
                }
            }
        })());
    }

    /**
     * @return self<(E is iterable<mixed> ? value-of<E|array{}> : E)>
     */
    public function flatten(): self
    {
        return new self((new FixtureFlattenOperation($this->items))->items());
    }

    /**
     * @param E $item
     */
    public function contains(mixed $item): bool
    {
        return \in_array($item, $this->items, true);
    }
}

/**
 * @template E
 *
 * @param iterable<E> $data
 *
 * @return FixtureDistCondItemList<E>
 */
function fixtureListOf(iterable $data = []): FixtureDistCondItemList
{
    return new FixtureDistCondItemList($data);
}

/**
 * @template E
 */
class FixtureFlatMapLazyCollection
{
    /**
     * @var list<E>
     */
    private array $items = [];

    /**
     * @param iterable<E> $data
     */
    public function __construct(iterable $data = [])
    {
        foreach ($data as $item) {
            $this->items[] = $item;
        }
    }

    /**
     * @template R
     *
     * @param Closure(E): iterable<R> $transform
     *
     * @return self<R>
     */
    public function flatMap(Closure $transform): self
    {
        return new self((function () use ($transform) {
            foreach ($this->items as $item) {
                foreach ($transform($item) as $sub) {
                    yield $sub;
                }
            }
        })());
    }
}

/**
 * @template V
 */
class FixtureCloneWidenInternalStore
{
    /**
     * @param array<int, V> $items
     */
    public function __construct(public array $items = [])
    {
    }
}

/**
 * @template K
 * @template V
 */
class FixtureCloneWidenOuterMap
{
    /**
     * @var FixtureCloneWidenInternalStore<V>
     */
    private FixtureCloneWidenInternalStore $store;

    /**
     * @param FixtureCloneWidenInternalStore<V> $store
     */
    public function __construct(FixtureCloneWidenInternalStore $store)
    {
        $this->store = $store;
    }

    /**
     * @template NK
     * @template NV
     *
     * @param NK $key
     * @param NV $value
     *
     * @return self<K|NK, V|NV>
     */
    public function put(mixed $key, mixed $value): self
    {
        /** @var FixtureCloneWidenInternalStore<V> $entries */
        $entries = clone $this->store;

        return new self(new FixtureCloneWidenInternalStore([...$entries->items, $value]));
    }
}

/**
 * @template K
 * @template V
 */
class FixtureMapFilterOperation
{
    /**
     * @param array<K, V> $source
     */
    public function __construct(private array $source)
    {
    }

    /**
     * @param Closure(V, K): bool $predicate
     *
     * @return array<K, V>
     */
    public function byPredicate(Closure $predicate): array
    {
        $result = [];
        foreach ($this->source as $k => $v) {
            if ($predicate($v, $k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    /**
     * @param Closure(K): bool $predicate
     *
     * @return array<K, V>
     */
    public function byKey(Closure $predicate): array
    {
        return $this->byPredicate(fn ($v, $k) => $predicate($k));
    }
}

/**
 * @template K of string|int|bool|float|object
 * @template V
 */
class FixtureFilterableMap
{
    /**
     * @var array<K, V>
     */
    private array $items;

    /**
     * @param array<K, V> $items
     */
    public function __construct(array $items = [])
    {
        $this->items = $items;
    }

    /**
     * @param Closure(K): bool $predicate
     *
     * @return self<K, V>
     */
    public function filterKeys(Closure $predicate): self
    {
        return new self((new FixtureMapFilterOperation($this->items))->byKey($predicate));
    }

    /**
     * @param Closure(V, K): bool $predicate
     *
     * @return self<K, V>
     */
    public function filter(Closure $predicate): self
    {
        return new self((new FixtureMapFilterOperation($this->items))->byPredicate($predicate));
    }

    public function count(): int
    {
        return \count($this->items);
    }
}

describe('Distributive Template Conditionals, FlatMap Closure Inference & Clone Widening Guard', function () {
    test('distributes template conditional (E is null ? never : E) over union types to strip null', function () {
        /** @var FixtureDistCondItemList<FixtureDistCondDog|null> $nullable */
        $nullable = new FixtureDistCondItemList([new FixtureDistCondDog(), null]);

        $nonNull = $nullable->filterNotNull();

        expect(TypePHP::getGenericType($nonNull))->toBe(FixtureDistCondDog::class);
        expect(fn () => $nonNull->contains(null))
            ->toThrow(TypeError::class, FixtureDistCondDog::class)
        ;
    });

    test('infers template R from @var-wrapped Closure(E): list<R> passed to flatMap(@param Closure(E): iterable<R>)', function () {
        /** @var FixtureFlatMapLazyCollection<string> $words */
        $words = new FixtureFlatMapLazyCollection(['Rex']);

        /** @var Closure(string): list<string> $split */
        $split = fn (string $name): array => str_split($name);

        $letters = $words->flatMap($split);

        expect(TypePHP::getGenericType($letters))->toBe('string');
    });

    test('does not widen cloned internal store when store class is not an instance of the enclosing method return type', function () {
        /** @var FixtureCloneWidenInternalStore<FixtureDistCondDog> $store */
        $store = new FixtureCloneWidenInternalStore([1 => new FixtureDistCondDog()]);

        /** @var FixtureCloneWidenOuterMap<int, FixtureDistCondDog> $map */
        $map = new FixtureCloneWidenOuterMap($store);

        $widened = $map->put('two', new FixtureDistCondCat());

        expect(TypePHP::getGenericType($widened, 'V'))
            ->toContain(FixtureDistCondDog::class)
            ->toContain(FixtureDistCondCat::class)
        ;
    });

    test('does not misbind forwarding key-predicate closure fn($v, $k) => $predicate($k) against value template V', function () {
        /** @var FixtureFilterableMap<string, FixtureDistCondDog> $map */
        $map = new FixtureFilterableMap([
            'a' => new FixtureDistCondDog(),
            'b' => new FixtureDistCondDog(),
        ]);

        $filtered = $map->filterKeys(fn (string $k): bool => $k !== 'b');
        expect($filtered->count())->toBe(1)
            ->and(TypePHP::getGenericType($filtered, 'K'))->toBe('string')
            ->and(TypePHP::getGenericType($filtered, 'V'))->toBe(FixtureDistCondDog::class)
        ;

        $emptyMap = new FixtureFilterableMap([]);
        $filteredEmpty = $emptyMap->filter(fn (mixed $v, string|int $k): bool => $k !== 'x');
        expect($filteredEmpty->count())->toBe(0);
    });

    test('refines shallow list binding via @var list<Dog> and expands value-of<E|array{}> in flatten()', function () {
        /** @var FixtureDistCondItemList<list<FixtureDistCondDog>> $nested */
        $nested = fixtureListOf([[new FixtureDistCondDog()], [new FixtureDistCondDog()]]);

        $flattened = $nested->flatten();

        expect(TypePHP::getGenericType($flattened))->toBe(FixtureDistCondDog::class);
        expect(fn () => $flattened->contains(new FixtureDistCondCat()))
            ->toThrow(TypeError::class, FixtureDistCondDog::class)
        ;
    });
});
