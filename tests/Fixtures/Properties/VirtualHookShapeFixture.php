<?php

declare(strict_types=1);

namespace TypePHP\Tests\Fixtures\Properties;

class VirtualHookUserFixture
{
    public string $sink = '';

    public function __construct(
        public string $first = 'Ada',
        public string $last = 'Lovelace',
    ) {
    }

    public string $fullName {
        get => trim($this->first . ' ' . $this->last);
    }

    private int $computedSecret {
        get => -5;
    }

    public string $writeOnly {
        set {
            $this->sink = $value;
        }
    }

    public int $backedHooked {
        get => $this->backedHooked;
        set {
            $this->backedHooked = $value;
        }
    }

    public function initBackedHooked(int $val): void
    {
        $this->backedHooked = $val;
    }
}

class VirtualHookNullDiscriminatorFixture
{
    public ?string $kind {
        get => null;
    }

    public int $val = -5;
}

class VirtualHookPrivateDiscriminatorFixture
{
    private string $kind {
        get => 'a';
    }

    public int $val = -5;
}

class VirtualHookArrayHolderFixture
{
    /**
     * @var list<non-empty-string>
     */
    private array $backing = ['initial'];

    /**
     * @var list<non-empty-string>
     */
    public array $tags {
        &get => $this->backing;
        set {
            $this->backing = $value;
        }
    }

    /**
     * @var array{name: non-empty-string, count: positive-int}
     */
    private array $metaBacking = ['name' => 'Ada', 'count' => 1];

    /**
     * @var array{name: non-empty-string, count: positive-int}
     */
    public array $meta {
        &get => $this->metaBacking;
        set {
            $this->metaBacking = $value;
        }
    }
}

/**
 * @template T
 */
class VirtualHookGenericCollectionFixture
{
    /**
     * @var list<int|string>
     */
    private array $storage;

    /**
     * @var T
     */
    public mixed $primary;

    /**
     * @var T
     */
    public array $virtualItems {
        get => $this->storage;
    }

    /**
     * @param T $primary
     * @param list<int|string> $storage
     */
    public function __construct(mixed $primary, array $storage = ['not-an-int'])
    {
        $this->primary = $primary;
        $this->storage = $storage;
    }
}
