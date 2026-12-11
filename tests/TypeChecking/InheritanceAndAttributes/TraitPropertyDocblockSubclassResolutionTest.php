<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

describe('Trait @var Property Docblock Namespace Resolution on Subclasses', function () {
    beforeEach(function () {
        Config::reset();
        StreamWrapper::reset();
    });

    afterEach(function () {
        Config::reset();
        StreamWrapper::reset();
    });

    test('resolves trait @var property imports from the declaring trait when instantiated via a subclass', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_trait_prop_sub_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $storeFile = $tempDir . '/Store.php';
        $logicFile = $tempDir . '/ListLogic.php';
        $baseFile = $tempDir . '/BaseList.php';
        $subFile = $tempDir . '/DogList.php';

        file_put_contents($storeFile, <<<'PHP'
<?php

namespace Simulated\TraitPropStore;

/**
 * @template V
 */
interface ReadWriteIndexedStore
{
    /** @param V $item */
    public function add(mixed $item): void;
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

    /** @param E $item */
    public function add(mixed $item): void
    {
        $this->items[] = $item;
    }
}
PHP);

        file_put_contents($logicFile, <<<'PHP'
<?php

namespace Simulated\TraitPropLogic;

use Simulated\TraitPropStore\ReadWriteIndexedStore;

/**
 * @template E
 */
trait MutableListLogic
{
    /** @var ReadWriteIndexedStore<E> */
    protected ReadWriteIndexedStore $store;

    /** @param E $item */
    public function add(mixed $item): void
    {
        $this->store->add($item);
    }

    /** @return ReadWriteIndexedStore<E> */
    public function getStore(): ReadWriteIndexedStore
    {
        return $this->store;
    }
}
PHP);

        // Intentionally does NOT import ReadWriteIndexedStore
        file_put_contents($baseFile, <<<'PHP'
<?php

namespace Simulated\TraitPropBase;

use Simulated\TraitPropLogic\MutableListLogic;
use Simulated\TraitPropStore\ArrayIndexStore;

/**
 * @template E
 */
class MutableArrayList
{
    /** @use MutableListLogic<E> */
    use MutableListLogic;

    /** @param iterable<E> $data */
    public function __construct(iterable $data = [])
    {
        $this->store = new ArrayIndexStore($data);
    }
}
PHP);

        file_put_contents($subFile, <<<'PHP'
<?php

namespace Simulated\TraitPropApp;

use Simulated\TraitPropBase\MutableArrayList;

class Dog {}
class Cat {}

/**
 * @extends MutableArrayList<Dog>
 */
class DogMutableList extends MutableArrayList
{
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);
            Config::set([
                'vendor_boundary_only' => false,
                'include' => ['tests/**', $normTempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            require_once $storeFile;
            require_once $logicFile;
            require_once $baseFile;
            require_once $subFile;

            $baseList = new Simulated\TraitPropBase\MutableArrayList([new Simulated\TraitPropApp\Dog()]);
            expect(TypePHP::getGenericType($baseList))->toBe(Simulated\TraitPropApp\Dog::class);

            $dogList = new Simulated\TraitPropApp\DogMutableList([new Simulated\TraitPropApp\Dog()]);
            expect(TypePHP::getGenericType($dogList))->toBe(Simulated\TraitPropApp\Dog::class);
            expect(TypePHP::getGenericType($dogList->getStore(), 'E'))->toBe(Simulated\TraitPropApp\Dog::class);

            expect(fn () => $dogList->add(new Simulated\TraitPropApp\Cat()))
                ->toThrow(TypeError::class, Simulated\TraitPropApp\Dog::class)
            ;
        } finally {
            @unlink($storeFile);
            @unlink($logicFile);
            @unlink($baseFile);
            @unlink($subFile);
            @rmdir($tempDir);
        }
    });

    test('resolves nested trait @var property imports across multi-level subclasses', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_trait_prop_nested_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $storeFile = $tempDir . '/NestedStore.php';
        $innerTraitFile = $tempDir . '/InnerTrait.php';
        $outerTraitFile = $tempDir . '/OuterTrait.php';
        $hierarchyFile = $tempDir . '/Hierarchy.php';

        file_put_contents($storeFile, <<<'PHP'
<?php

namespace Simulated\NestedTraitStore;

/** @template E */
interface ElementStore {}

/**
 * @template E
 * @implements ElementStore<E>
 */
class HashElementStore implements ElementStore
{
    /** @param iterable<E> $data */
    public function __construct(iterable $data = [])
    {
    }
}
PHP);

        file_put_contents($innerTraitFile, <<<'PHP'
<?php

namespace Simulated\NestedTraitInner;

use Simulated\NestedTraitStore\ElementStore;

/** @template E */
trait InnerStoreTrait
{
    /** @var ElementStore<E> */
    protected ElementStore $store;
}
PHP);

        file_put_contents($outerTraitFile, <<<'PHP'
<?php

namespace Simulated\NestedTraitOuter;

use Simulated\NestedTraitInner\InnerStoreTrait;

/** @template E */
trait OuterSetTrait
{
    /** @use InnerStoreTrait<E> */
    use InnerStoreTrait;
}
PHP);

        file_put_contents($hierarchyFile, <<<'PHP'
<?php

namespace Simulated\NestedTraitHierarchy;

use Simulated\NestedTraitOuter\OuterSetTrait;
use Simulated\NestedTraitStore\HashElementStore;

class Dog {}

/** @template E */
class BaseSet
{
    /** @use OuterSetTrait<E> */
    use OuterSetTrait;

    /** @param iterable<E> $data */
    public function __construct(iterable $data = [])
    {
        $this->store = new HashElementStore($data);
    }
}

/** @template E @extends BaseSet<E> */
class MidSet extends BaseSet
{
}

/** @extends MidSet<Dog> */
class DogGrandChildSet extends MidSet
{
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);
            Config::set([
                'vendor_boundary_only' => false,
                'include' => ['tests/**', $normTempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            require_once $storeFile;
            require_once $innerTraitFile;
            require_once $outerTraitFile;
            require_once $hierarchyFile;

            $set = new Simulated\NestedTraitHierarchy\DogGrandChildSet([new Simulated\NestedTraitHierarchy\Dog()]);
            expect(TypePHP::getGenericType($set))->toBe(Simulated\NestedTraitHierarchy\Dog::class);
        } finally {
            @unlink($storeFile);
            @unlink($innerTraitFile);
            @unlink($outerTraitFile);
            @unlink($hierarchyFile);
            @rmdir($tempDir);
        }
    });
});
