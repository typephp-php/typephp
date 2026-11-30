<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\TypePHP;

class ClosureReifyUser
{
    public function __construct(public int $id)
    {
    }
}

class ClosureReifyProduct
{
    public function __construct(public string $sku)
    {
    }
}

class ClosureReifyAnimal
{
    public function __construct(public string $name = 'unnamed')
    {
    }
}

class ClosureReifyDog extends ClosureReifyAnimal
{
}

/**
 * @template-covariant T
 */
interface ClosureReifyIEnumerable extends IteratorAggregate
{
    /**
     * @return Traversable<int, T>
     */
    public function getIterator(): Traversable;
}

/**
 * @template T
 *
 * @extends ClosureReifyIEnumerable<T>
 */
interface ClosureReifyICollection extends ClosureReifyIEnumerable, Countable
{
    /**
     * @param T $item
     */
    public function add(mixed $item): void;

    /**
     * @return int<0, max>
     */
    public function count(): int;
}

/**
 * @template T
 *
 * @implements ClosureReifyICollection<T>
 * @implements ArrayAccess<int<0, max>, T>
 */
final class ClosureReifyList implements ClosureReifyICollection, ArrayAccess
{
    /**
     * @var list<T>
     */
    private array $items = [];

    /**
     * @param T $item
     */
    public function add(mixed $item): void
    {
        $this->items[] = $item;
    }

    /**
     * @return int<0, max>
     */
    public function count(): int
    {
        return \count($this->items);
    }

    /**
     * @return Traversable<int, T>
     */
    public function getIterator(): Traversable
    {
        yield from $this->items;
    }

    /**
     * @param int<0, max> $offset
     */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    /**
     * @param int<0, max> $offset
     *
     * @return T
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset];
    }

    /**
     * @param int<0, max>|null $offset
     * @param T $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->items[] = $value;
        } else {
            $this->items[$offset] = $value;
        }
    }

    /**
     * @param int<0, max> $offset
     */
    public function offsetUnset(mixed $offset): void
    {
        array_splice($this->items, $offset, 1);
    }

    /**
     * @param callable(T): bool $match
     *
     * @return T|null
     */
    public function find(callable $match): mixed
    {
        foreach ($this->items as $item) {
            if ($match($item)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @template U
     *
     * @param callable(T): U $converter
     *
     * @return ClosureReifyList<U>
     */
    public function convertAll(callable $converter): self
    {
        /** @var ClosureReifyList<U> $out */
        $out = new ClosureReifyList();

        foreach ($this->items as $item) {
            $out->add($converter($item));
        }

        return $out;
    }
}

/**
 * @template TArg
 *
 * @param callable(TArg): void $first
 * @param callable(TArg): void $second
 * @param TArg $value
 *
 * @return TArg
 */
function closureReifyApplyPair(callable $first, callable $second, mixed $value): mixed
{
    return $value;
}

describe('Closure Template Inference Preservation', function () {
    test('does not overwrite class template binding when an incompatible closure fails in convertAll', function () {
        /** @var ClosureReifyList<ClosureReifyUser> $users */
        $users = new ClosureReifyList();
        $users->add(new ClosureReifyUser(1));

        $names = $users->convertAll(static fn (ClosureReifyUser $u): string => "u{$u->id}");

        expect(TypePHP::getGenericType($users))->toBe(ClosureReifyUser::class)
            ->and($users[0])->toBeInstanceOf(ClosureReifyUser::class)
            ->and(TypePHP::getGenericType($names))->toBe('string')
        ;

        expect(fn () => $names->add(42))->toThrow(TypePHPTypeError::class);
        expect(TypePHP::getGenericType($users))->toBe(ClosureReifyUser::class)
            ->and($users[0])->toBeInstanceOf(ClosureReifyUser::class)
        ;

        expect(fn () => $users->convertAll(static fn (ClosureReifyProduct $p): string => $p->sku))
            ->toThrow(TypeError::class)
        ;

        // RED: currently overwritten to ClosureReifyProduct, causing offsetGet(0) to throw TypeError
        expect(TypePHP::getGenericType($users))->toBe(ClosureReifyUser::class)
            ->and($users[0])->toBeInstanceOf(ClosureReifyUser::class)
        ;
    });

    test('rejects subtype closure parameter on concretely bound class template without narrowing binding', function () {
        /** @var ClosureReifyList<ClosureReifyAnimal> $animals */
        $animals = new ClosureReifyList();
        $animals->add(new ClosureReifyDog('Rex'));

        expect(fn () => $animals->find(static fn (ClosureReifyDog $d): bool => $d->name === 'Rex'))
            ->toThrow(TypePHPTypeError::class)
        ;

        expect(TypePHP::getGenericType($animals))->toBe(ClosureReifyAnimal::class);

        $cat = new ClosureReifyAnimal('Whiskers');
        $animals->add($cat);
        expect($animals[1])->toBe($cat);
    });

    test('does not widen a concretely bound class template when a closure accepts a nullable parameter', function () {
        /** @var ClosureReifyList<ClosureReifyUser> $users */
        $users = new ClosureReifyList();
        $users->add(new ClosureReifyUser(1));

        $labels = $users->convertAll(
            static fn (?ClosureReifyUser $u): string => $u !== null ? "u{$u->id}" : 'none'
        );

        expect($labels[0])->toBe('u1');

        expect(TypePHP::getGenericType($users))->toBe(ClosureReifyUser::class);
        expect(fn () => $users->add(null))->toThrow(TypePHPTypeError::class);
    });

    test('preserves a narrower class template binding when a closure accepts a supertype', function () {
        /** @var ClosureReifyList<ClosureReifyDog> $dogs */
        $dogs = new ClosureReifyList();
        $dogs->add(new ClosureReifyDog('Rex'));

        $labels = $dogs->convertAll(static fn (ClosureReifyAnimal $a): string => $a->name);

        expect($labels[0])->toBe('Rex')
            ->and(TypePHP::getGenericType($dogs))->toBe(ClosureReifyDog::class)
        ;

        expect(fn () => $dogs->add(new ClosureReifyAnimal('Generic')))->toThrow(TypePHPTypeError::class);
    });

    test('does not allow a second closure parameter to overwrite an already-bound method or function template', function () {
        expect(fn () => closureReifyApplyPair(
            static function (ClosureReifyDog $d): void {
            },
            static function (ClosureReifyAnimal $a): void {
            },
            new ClosureReifyAnimal('Generic')
        ))->toThrow(TypePHPTypeError::class);
    });
});
