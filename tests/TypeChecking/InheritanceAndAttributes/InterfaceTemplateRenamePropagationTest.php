<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

describe('Reverse Generic Template Mapping Across Renamed Interface/Parent Templates', function () {
    beforeEach(function () {
        Config::reset();
        StreamWrapper::reset();
    });

    afterEach(function () {
        Config::reset();
        StreamWrapper::reset();
    });

    test('maps renamed interface template @template V back to implementing class @template E via @var', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_tpl_rename_direct_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $file = $tempDir . '/DirectRename.php';
        file_put_contents($file, <<<'PHP'
<?php

namespace Simulated\TplRenameDirect;

class Dog {}
class Cat {}
class Car {}

/**
 * @template V
 */
interface RenameBoxInterface
{
    /**
     * @param V $item
     */
    public function add(mixed $item): void;
}

/**
 * @template E
 * @implements RenameBoxInterface<E>
 */
class RenameArrayBox implements RenameBoxInterface
{
    /** @var list<E> */
    private array $items = [];

    /**
     * @param E $item
     */
    public function add(mixed $item): void
    {
        $this->items[] = $item;
    }

    public function count(): int
    {
        return count($this->items);
    }
}

function makeEmptyRenameBox(): RenameBoxInterface
{
    return new RenameArrayBox();
}

function runUnionBoxScenario(): int
{
    /** @var RenameBoxInterface<Dog|Cat> $box */
    $box = makeEmptyRenameBox();
    $box->add(new Dog());
    $box->add(new Cat());

    return $box->count();
}

function runIntBoxInvalidAdd(): void
{
    /** @var RenameBoxInterface<int> $box */
    $box = makeEmptyRenameBox();
    $box->add('not-an-int');
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);
            Config::set([
                'include' => ['tests/**', $normTempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            require_once $file;

            expect(Simulated\TplRenameDirect\runUnionBoxScenario())->toBe(2);
            expect(fn () => Simulated\TplRenameDirect\runIntBoxInvalidAdd())
                ->toThrow(TypeError::class, 'int')
            ;
        } finally {
            @unlink($file);
            @rmdir($tempDir);
        }
    });

    test('propagates union generic from collection to internal store when store interface renames E to V', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_tpl_rename_prop_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $file = $tempDir . '/StorePropagation.php';
        file_put_contents($file, <<<'PHP'
<?php

namespace Simulated\TplRenameProp;

class Dog {}
class Cat {}
class Car {}

/**
 * @template E
 */
interface ReadOnlyElementStore
{
    public function count(): int;
}

/**
 * @template E
 * @extends ReadOnlyElementStore<E>
 */
interface ReadWriteElementStore extends ReadOnlyElementStore
{
    /** @param E $element */
    public function add(mixed $element): void;
}

/**
 * @template V
 * @extends ReadWriteElementStore<V>
 */
interface ReadWriteIndexedStore extends ReadWriteElementStore
{
    /** @param V $element */
    public function set(int $index, mixed $element): void;
}

/**
 * @template E
 * @implements ReadWriteIndexedStore<E>
 */
class ArrayIndexStore implements ReadWriteIndexedStore
{
    /** @var list<E> */
    private array $items = [];

    /** @param iterable<E> $data */
    public function __construct(iterable $data = [])
    {
        foreach ($data as $item) {
            $this->items[] = $item;
        }
    }

    /** @param E $element */
    public function add(mixed $element): void
    {
        $this->items[] = $element;
    }

    /** @param E $element */
    public function set(int $index, mixed $element): void
    {
        $this->items[$index] = $element;
    }

    public function count(): int
    {
        return count($this->items);
    }
}

/**
 * @template E
 */
interface MutableList
{
    /** @param E $element */
    public function add(mixed $element): static;

    public function count(): int;

    /** @return ReadWriteIndexedStore<E> */
    public function getStore(): ReadWriteIndexedStore;
}

/**
 * @template E
 * @implements MutableList<E>
 */
class MutableArrayList implements MutableList
{
    /** @var ReadWriteIndexedStore<E> */
    protected ReadWriteIndexedStore $store;

    /** @param iterable<E> $data */
    public function __construct(iterable $data = [])
    {
        $this->store = new ArrayIndexStore($data);
    }

    /** @param E $element */
    public function add(mixed $element): static
    {
        $this->store->add($element);

        return $this;
    }

    public function count(): int
    {
        return $this->store->count();
    }

    public function getStore(): ReadWriteIndexedStore
    {
        return $this->store;
    }
}

/**
 * @template E = mixed
 * @param iterable<E>|null $data
 * @return MutableList<E>
 */
function mutableListOf(?iterable $data = null): MutableList
{
    return new MutableArrayList($data ?? []);
}

function createUnionPetsViaFactory(): MutableList
{
    /** @var MutableList<Dog|Cat> $pets */
    $pets = mutableListOf();
    $pets->add(new Dog());
    $pets->add(new Cat());

    return $pets;
}

function createUnionPetsViaNew(): MutableList
{
    /** @var MutableList<Dog|Cat> $pets */
    $pets = new MutableArrayList();
    $pets->add(new Dog());
    $pets->add(new Cat());

    return $pets;
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);
            Config::set([
                'include' => ['tests/**', $normTempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            require_once $file;

            $petsFromFactory = Simulated\TplRenameProp\createUnionPetsViaFactory();
            expect($petsFromFactory->count())->toBe(2);
            expect(TypePHP::getGenericType($petsFromFactory->getStore(), 'E'))
                ->toContain('Dog')
                ->toContain('Cat')
            ;
            expect(fn () => $petsFromFactory->add(new Simulated\TplRenameProp\Car()))
                ->toThrow(TypeError::class)
            ;

            $petsFromNew = Simulated\TplRenameProp\createUnionPetsViaNew();
            expect($petsFromNew->count())->toBe(2);
            expect(TypePHP::getGenericType($petsFromNew->getStore(), 'E'))
                ->toContain('Dog')
                ->toContain('Cat')
            ;
            expect(fn () => $petsFromNew->add(new Simulated\TplRenameProp\Car()))
                ->toThrow(TypeError::class)
            ;
        } finally {
            @unlink($file);
            @rmdir($tempDir);
        }
    });

    test('synchronizes multi-level transitive template renames G <- M <- L', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_tpl_rename_multi_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $file = $tempDir . '/MultiLevelRename.php';
        file_put_contents($file, <<<'PHP'
<?php

namespace Simulated\TplRenameMulti;

/** @template G */
interface GrandInterface
{
    /** @param G $item */
    public function accept(mixed $item): void;
}

/**
 * @template M
 * @extends GrandInterface<M>
 */
interface MidInterface extends GrandInterface
{
}

/**
 * @template L
 * @implements MidInterface<L>
 */
class LeafStore implements MidInterface
{
    /** @param L $item */
    public function accept(mixed $item): void
    {
    }
}

function makeLeaf(): GrandInterface
{
    return new LeafStore();
}

function runTransitiveScenario(): GrandInterface
{
    /** @var GrandInterface<int|string> $store */
    $store = makeLeaf();
    $store->accept(42);
    $store->accept('ok');

    return $store;
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);
            Config::set([
                'include' => ['tests/**', $normTempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            require_once $file;

            $store = Simulated\TplRenameMulti\runTransitiveScenario();
            expect(TypePHP::getGenericTypes($store))->toMatchArray([
                'G' => '(int | string)',
                'M' => '(int | string)',
                'L' => '(int | string)',
            ]);
            expect(fn () => $store->accept(true))
                ->toThrow(TypeError::class)
            ;
        } finally {
            @unlink($file);
            @rmdir($tempDir);
        }
    });
});
