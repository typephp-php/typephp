<?php

declare(strict_types=1);

namespace TypePHP\Internal\Wrapper;

use Countable;
use Iterator;
use IteratorAggregate;
use OuterIterator;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use Traversable;
use TypePHP\Internal\Generics\TemplateManager;

/**
 * @internal Proxy wrapper around Traversable objects to evaluate type contracts on current items while preserving rewindability, Countable support, and method forwarding.
 *
 * Local `private const` opcodes (`OP_*`, `BIT_*`) mirror `IterableWrapper::OP_*` / `BIT_*`
 * so PHP compiles O(1) `ZEND_MATCH` jump tables inside `current()` without invoking the
 * fallback validation closure on valid elements.
 *
 * @implements OuterIterator<mixed, mixed>
 */
final class IteratorProxy implements OuterIterator, Countable
{
    private const OP_NONE = 0;

    private const OP_INT = 1;

    private const OP_STRING = 2;

    private const OP_BOOL = 3;

    private const OP_FLOAT = 4;

    private const OP_NON_NEGATIVE_INT = 5;

    private const OP_POSITIVE_INT = 6;

    private const OP_NON_EMPTY_STRING = 7;

    private const OP_ARRAY_KEY = 8;

    private const OP_ARRAY = 9;

    private const OP_OBJECT = 10;

    private const OP_CLASS = 11;

    private const OP_MASK = 12;

    private const OP_GENERIC_1 = 13;

    private const OP_GENERIC_2 = 14;

    private const OP_FALLBACK = 15;

    private const BIT_INT = 1;

    private const BIT_STRING = 2;

    private const BIT_BOOL = 4;

    private const BIT_FLOAT = 8;

    private const BIT_OBJECT = 16;

    private const BIT_NULL = 32;

    private const BIT_ARRAY = 64;

    private ?Iterator $inner = null;

    /**
     * @param Traversable<mixed, mixed> $iterable
     * @param \Closure(mixed, mixed): void $typeCheckCallback
     * @param string|int|array<int, string>|null $keyExtra
     * @param string|int|array<int, string>|null $valExtra
     */
    public function __construct(
        private Traversable $iterable,
        private \Closure $typeCheckCallback,
        public readonly int $keyOp = self::OP_FALLBACK,
        public readonly string|int|array|null $keyExtra = null,
        public readonly int $valOp = self::OP_FALLBACK,
        public readonly string|int|array|null $valExtra = null,
        public readonly ?TypeNode $keyType = null,
        public readonly ?TypeNode $valType = null,
    ) {
    }

    /**
     * @return Traversable<mixed, mixed>
     */
    public function getRawIterable(): Traversable
    {
        return $this->iterable;
    }

    /**
     * Recursively unwraps IteratorAggregate instances until a concrete Iterator is found.
     *
     * @param Traversable<mixed, mixed> $iterable
     */
    private static function resolveIterator(Traversable $iterable): Iterator
    {
        while ($iterable instanceof IteratorAggregate) {
            $iterable = $iterable->getIterator();
        }

        /** @var Iterator $iterable */
        return $iterable;
    }

    private function getInner(): Iterator
    {
        if ($this->inner === null) {
            $this->inner = self::resolveIterator($this->iterable);
        }

        return $this->inner;
    }

    public function rewind(): void
    {
        if ($this->iterable instanceof IteratorAggregate) {
            $this->inner = self::resolveIterator($this->iterable);
        } else {
            $this->inner ??= self::resolveIterator($this->iterable);
        }

        if (! ($this->inner instanceof \Generator)) {
            $this->inner->rewind();
        }
    }

    public function valid(): bool
    {
        return ($this->inner ??= self::resolveIterator($this->iterable))->valid();
    }

    public function current(): mixed
    {
        $inner = $this->inner ??= self::resolveIterator($this->iterable);
        $val = $inner->current();
        $keyOp = $this->keyOp;
        $key = null;
        $keyOk = ($keyOp === self::OP_NONE);

        if (! $keyOk) {
            $key = $inner->key();
            $kExtra = $this->keyExtra;
            $keyOk = match ($keyOp) {
                self::OP_INT => \is_int($key),
                self::OP_STRING => \is_string($key),
                self::OP_NON_NEGATIVE_INT => \is_int($key) && $key >= 0,
                self::OP_POSITIVE_INT => \is_int($key) && $key > 0,
                self::OP_NON_EMPTY_STRING => \is_string($key) && $key !== '',
                self::OP_ARRAY_KEY => \is_int($key) || \is_string($key),
                self::OP_BOOL => \is_bool($key),
                self::OP_FLOAT => \is_float($key) || \is_int($key),
                self::OP_OBJECT => \is_object($key),
                self::OP_CLASS => \is_object($key) && \is_string($kExtra) && ($key instanceof $kExtra),
                self::OP_MASK => \is_int($kExtra) && (
                    (\is_string($key) && ($kExtra & self::BIT_STRING) !== 0)
                    || (\is_int($key) && ($kExtra & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                    || (\is_object($key) && ($kExtra & self::BIT_OBJECT) !== 0)
                    || (\is_bool($key) && ($kExtra & self::BIT_BOOL) !== 0)
                    || (\is_float($key) && ($kExtra & self::BIT_FLOAT) !== 0)
                    || ($key === null && ($kExtra & self::BIT_NULL) !== 0)
                    || (\is_array($key) && ($kExtra & self::BIT_ARRAY) !== 0)
                ),
                self::OP_GENERIC_1 => \is_object($key)
                    && \is_array($kExtra)
                    && ($key instanceof $kExtra[0])
                    && TemplateManager::$instanceTemplateBindings !== null
                    && ($b = TemplateManager::$instanceTemplateBindings[$key] ?? null) !== null
                    && ($b0 = $b[$kExtra[1]] ?? null) instanceof IdentifierTypeNode
                    && $b0->name === $kExtra[2]
                    && (! isset(TemplateManager::$fallbackBoundClasses[$kExtra[0]]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$key])),
                self::OP_GENERIC_2 => \is_object($key)
                    && \is_array($kExtra)
                    && ($key instanceof $kExtra[0])
                    && TemplateManager::$instanceTemplateBindings !== null
                    && ($b = TemplateManager::$instanceTemplateBindings[$key] ?? null) !== null
                    && ($b0 = $b[$kExtra[1]] ?? null) instanceof IdentifierTypeNode
                    && $b0->name === $kExtra[2]
                    && ($b1 = $b[$kExtra[3]] ?? null) instanceof IdentifierTypeNode
                    && $b1->name === $kExtra[4]
                    && (! isset(TemplateManager::$fallbackBoundClasses[$kExtra[0]]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$key])),
                default => false,
            };
        }

        if ($keyOk) {
            $vExtra = $this->valExtra;
            $valOk = match ($this->valOp) {
                self::OP_NONE => true,
                self::OP_STRING => \is_string($val),
                self::OP_INT => \is_int($val),
                self::OP_BOOL => \is_bool($val),
                self::OP_FLOAT => \is_float($val) || \is_int($val),
                self::OP_NON_NEGATIVE_INT => \is_int($val) && $val >= 0,
                self::OP_POSITIVE_INT => \is_int($val) && $val > 0,
                self::OP_NON_EMPTY_STRING => \is_string($val) && $val !== '',
                self::OP_ARRAY_KEY => \is_int($val) || \is_string($val),
                self::OP_ARRAY => \is_array($val),
                self::OP_OBJECT => \is_object($val),
                self::OP_CLASS => \is_object($val) && \is_string($vExtra) && ($val instanceof $vExtra),
                self::OP_MASK => \is_int($vExtra) && (
                    (\is_string($val) && ($vExtra & self::BIT_STRING) !== 0)
                    || (\is_int($val) && ($vExtra & (self::BIT_INT | self::BIT_FLOAT)) !== 0)
                    || (\is_object($val) && ($vExtra & self::BIT_OBJECT) !== 0)
                    || (\is_bool($val) && ($vExtra & self::BIT_BOOL) !== 0)
                    || (\is_float($val) && ($vExtra & self::BIT_FLOAT) !== 0)
                    || ($val === null && ($vExtra & self::BIT_NULL) !== 0)
                    || (\is_array($val) && ($vExtra & self::BIT_ARRAY) !== 0)
                ),
                self::OP_GENERIC_1 => \is_object($val)
                    && \is_array($vExtra)
                    && ($val instanceof $vExtra[0])
                    && TemplateManager::$instanceTemplateBindings !== null
                    && ($b = TemplateManager::$instanceTemplateBindings[$val] ?? null) !== null
                    && ($b0 = $b[$vExtra[1]] ?? null) instanceof IdentifierTypeNode
                    && $b0->name === $vExtra[2]
                    && (! isset(TemplateManager::$fallbackBoundClasses[$vExtra[0]]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$val])),
                self::OP_GENERIC_2 => \is_object($val)
                    && \is_array($vExtra)
                    && ($val instanceof $vExtra[0])
                    && TemplateManager::$instanceTemplateBindings !== null
                    && ($b = TemplateManager::$instanceTemplateBindings[$val] ?? null) !== null
                    && ($b0 = $b[$vExtra[1]] ?? null) instanceof IdentifierTypeNode
                    && $b0->name === $vExtra[2]
                    && ($b1 = $b[$vExtra[3]] ?? null) instanceof IdentifierTypeNode
                    && $b1->name === $vExtra[4]
                    && (! isset(TemplateManager::$fallbackBoundClasses[$vExtra[0]]) || TemplateManager::$fallbackBoundTemplates === null || ! isset(TemplateManager::$fallbackBoundTemplates[$val])),
                default => false,
            };

            if ($valOk) {
                return $val;
            }
        }

        if ($keyOp === self::OP_NONE) {
            $key = $inner->key();
        }

        ($this->typeCheckCallback)($key, $val);

        return $val;
    }

    public function key(): mixed
    {
        return ($this->inner ??= self::resolveIterator($this->iterable))->key();
    }

    public function next(): void
    {
        ($this->inner ??= self::resolveIterator($this->iterable))->next();
    }

    public function getInnerIterator(): Iterator
    {
        return $this->getInner();
    }

    public function count(): int
    {
        if ($this->iterable instanceof Countable) {
            return $this->iterable->count();
        }

        $inner = $this->getInner();
        if ($inner instanceof Countable) {
            return $inner->count();
        }

        return iterator_count($inner);
    }

    /**
     * @param array<int|string, mixed> $args
     */
    public function __call(string $method, array $args): mixed
    {
        if (method_exists($this->iterable, $method)) {
            // @phpstan-ignore method.dynamicName
            return $this->iterable->$method(...$args);
        }

        $inner = $this->getInner();
        if ($inner !== $this->iterable && method_exists($inner, $method)) {
            // @phpstan-ignore method.dynamicName
            return $inner->$method(...$args);
        }

        // @phpstan-ignore method.dynamicName
        return $this->iterable->$method(...$args);
    }
}
