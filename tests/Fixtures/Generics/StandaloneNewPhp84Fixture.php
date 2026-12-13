<?php

declare(strict_types=1);

class FixturePhp84Animal
{
}

class FixturePhp84Dog extends FixturePhp84Animal
{
}

class FixturePhp84Cat extends FixturePhp84Animal
{
}

class FixturePhp84Car
{
}

/**
 * @template T
 */
interface FixturePhp84HookBoxInterface
{
    /**
     * @var T|null
     */
    public mixed $value { get; set; }

    /**
     * @param T $item
     *
     * @return $this
     */
    public function push(mixed $item): static;
}

/**
 * @template T
 *
 * @implements FixturePhp84HookBoxInterface<T>
 */
class FixturePhp84HookBox implements FixturePhp84HookBoxInterface
{
    /**
     * @var list<T>
     */
    private array $backingItems = [];

    /**
     * @var T|null
     */
    public mixed $value = null {
        get => $this->value;
        set {
            $this->value = $value;
        }
    }

    /**
     * @var T|null
     */
    public mixed $shortValue = null {
        set => $this->shortValue = $value;
    }

    /**
     * @var T
     */
    public mixed $first {
        get => $this->backingItems[0];
    }

    /**
     * @var T
     */
    public mixed $brokenVirtual {
        get => 'not-an-int';
    }

    /**
     * @var list<T>
     */
    public array $liveItems {
        &get => $this->backingItems;
    }

    /**
     * @param list<T> $items
     */
    public function __construct(array $items = [])
    {
        $this->backingItems = $items;
    }

    /**
     * @param T $item
     *
     * @return $this
     */
    public function push(mixed $item): static
    {
        $this->backingItems[] = $item;

        return $this;
    }

    public function count(): int
    {
        return \count($this->backingItems);
    }
}

function fixturePhp84UnparenthesizedChainValid(): void
{
    /** @var FixturePhp84HookBox<int> */
    new FixturePhp84HookBox()->push(1)->push(2);
}

function fixturePhp84UnparenthesizedChainInvalid(): void
{
    /** @var FixturePhp84HookBox<int> */
    new FixturePhp84HookBox()->push(1)->push('bad');
}

function fixturePhp84UnparenthesizedSetHookValid(): void
{
    /** @var FixturePhp84HookBox<int> */
    new FixturePhp84HookBox()->push(1)->value = 42;

    /** @var FixturePhp84HookBox<int> */
    new FixturePhp84HookBox()->push(1)->shortValue = 99;
}

function fixturePhp84UnparenthesizedSetHookInvalid(): void
{
    /** @var FixturePhp84HookBox<int> */
    new FixturePhp84HookBox()->push(1)->value = 'bad';
}

function fixturePhp84UnparenthesizedShortSetHookInvalid(): void
{
    /** @var FixturePhp84HookBox<int> */
    new FixturePhp84HookBox()->push(1)->shortValue = 'bad';
}

function fixturePhp84UnparenthesizedVirtualGetHookInvalid(): void
{
    /** @var FixturePhp84HookBox<int> */
    new FixturePhp84HookBox()->brokenVirtual;
}

function fixturePhp84UnparenthesizedVirtualGetHookValid(): mixed
{
    return (/** @var FixturePhp84HookBox<int> */ new FixturePhp84HookBox([10, 20]))->first;
}

function fixturePhp84UnparenthesizedByRefGetDimWriteInvalid(): void
{
    /** @var FixturePhp84HookBox<int> */
    new FixturePhp84HookBox()->push(1)->liveItems[] = 'bad';
}

function fixturePhp84AssignedUnparenthesizedUnionChain(): FixturePhp84HookBox
{
    /** @var FixturePhp84HookBox<FixturePhp84Dog|FixturePhp84Cat> $pets */
    $pets = new FixturePhp84HookBox()
        ->push(new FixturePhp84Dog())
        ->push(new FixturePhp84Cat())
    ;

    return $pets;
}

function fixturePhp84ReturnedUnparenthesizedUnionChain(): FixturePhp84HookBox
{
    /** @var FixturePhp84HookBox<FixturePhp84Dog|FixturePhp84Cat> */
    return new FixturePhp84HookBox()
        ->push(new FixturePhp84Dog())
        ->push(new FixturePhp84Cat())
    ;
}

function fixturePhp84AnonWithInterfacePropertyHooksValid(): FixturePhp84HookBoxInterface
{
    /** @var FixturePhp84HookBoxInterface<int> $anon */
    $anon = new class () implements FixturePhp84HookBoxInterface {
        public mixed $value = null {
            get => $this->value;
            set {
                $this->value = $value;
            }
        }

        /**
         * @var list<T>
         */
        public array $items = [];

        public function push(mixed $item): static
        {
            $this->items[] = $item;

            return $this;
        }
    };

    $anon->value = 123;
    $anon->push(456);

    return $anon;
}

function fixturePhp84AnonWithPropertyHookStandaloneSetInvalid(): void
{
    /** @var FixturePhp84HookBoxInterface<int> */
    new class () implements FixturePhp84HookBoxInterface {
        public mixed $value = null {
            get => $this->value;
            set {
                $this->value = $value;
            }
        }

        public function push(mixed $item): static
        {
            return $this;
        }
    }->push(1)->value = 'bad';
}

function fixturePhp84AnonExtendingHookBoxChainInvalid(): void
{
    /** @var FixturePhp84HookBox<int> */
    new class ([1, 2]) extends FixturePhp84HookBox {
        public function label(): string
        {
            return 'anon-hook-box';
        }
    }->push(3)->push('bad');
}
