<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

describe('Explicit @template-bind on Preloaded (Uninstrumented) Vendor Factories', function () {
    test('enforces @template-bind on preloaded vendor functions without inner calls stealing or discarding the bind', function () {
        $base = str_replace('\\', '/', sys_get_temp_dir()) . '/typephp_preloaded_bind_' . uniqid('', true);

        $files = [
            'vendor/fake-noctud/src/Store/ReadOnlyElementStore.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\Store;

/** @template E */
interface ReadOnlyElementStore
{
}
PHP,

            'vendor/fake-noctud/src/Store/ReadWriteElementStore.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\Store;

/**
 * @template E
 * @extends ReadOnlyElementStore<E>
 */
interface ReadWriteElementStore extends ReadOnlyElementStore
{
    public function add(mixed $element): void;
}
PHP,

            'vendor/fake-noctud/src/Store/ReadWriteIndexedStore.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\Store;

/**
 * @template V
 * @extends ReadWriteElementStore<V>
 */
interface ReadWriteIndexedStore extends ReadWriteElementStore
{
}
PHP,

            'vendor/fake-noctud/src/List/ArrayList/ArrayIndexStore.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\List\ArrayList;

use FakeNoctudPreloaded\Store\ReadWriteIndexedStore;

/**
 * @template E
 * @implements ReadWriteIndexedStore<E>
 */
final class ArrayIndexStore implements ReadWriteIndexedStore
{
    /** @var list<E> */
    private array $elements = [];

    /** @param iterable<E> $source */
    public function __construct(iterable $source = [])
    {
        foreach ($source as $e) {
            $this->elements[] = $e;
        }
    }

    /** @param E $element */
    public function add(mixed $element): void
    {
        $this->elements[] = $element;
    }
}
PHP,

            'vendor/fake-noctud/src/Collection.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded;

/** @template E */
interface Collection
{
}
PHP,

            'vendor/fake-noctud/src/MutableCollection.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded;

/**
 * @template E
 * @extends Collection<E>
 */
interface MutableCollection extends Collection
{
    /**
     * @param E $element
     * @return MutableCollection<E>
     */
    public function add(mixed $element): MutableCollection;
}
PHP,

            'vendor/fake-noctud/src/CollectionLogic.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded;

use FakeNoctudPreloaded\Store\ReadOnlyElementStore;

/**
 * @template E
 * @property ReadOnlyElementStore<E> $store
 * @mixin Collection<E>
 */
trait CollectionLogic
{
}
PHP,

            'vendor/fake-noctud/src/MutableCollectionLogic.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded;

/**
 * @template E
 * @mixin MutableCollection<E>
 * @implements MutableCollection<E>
 */
trait MutableCollectionLogic
{
    /**
     * {@inheritDoc}
     *
     * @param E $element
     */
    public function add(mixed $element): static
    {
        $this->store->add($element);

        return $this;
    }
}
PHP,

            'vendor/fake-noctud/src/List/ListInterface.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\List;

use FakeNoctudPreloaded\Collection;

/**
 * @template E
 * @extends Collection<E>
 */
interface ListInterface extends Collection
{
}
PHP,

            'vendor/fake-noctud/src/List/MutableList.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\List;

use FakeNoctudPreloaded\MutableCollection;

/**
 * @template E
 * @extends ListInterface<E>
 * @extends MutableCollection<E>
 */
interface MutableList extends ListInterface, MutableCollection
{
    /**
     * @param E $element
     * @return MutableList<E>
     */
    public function add(mixed $element): MutableList;
}
PHP,

            'vendor/fake-noctud/src/List/ListLogic.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\List;

use FakeNoctudPreloaded\CollectionLogic;
use FakeNoctudPreloaded\Store\ReadWriteIndexedStore;

/**
 * @template E
 * @mixin ListInterface<E>
 * @property ReadWriteIndexedStore<E> $store
 */
trait ListLogic
{
    /** @use CollectionLogic<E> */
    use CollectionLogic;
}
PHP,

            'vendor/fake-noctud/src/List/MutableListLogic.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\List;

use FakeNoctudPreloaded\MutableCollectionLogic;
use FakeNoctudPreloaded\Store\ReadWriteIndexedStore;

/**
 * @template E
 * @implements MutableList<E>
 */
trait MutableListLogic
{
    /** @var ReadWriteIndexedStore<E> */
    protected ReadWriteIndexedStore $store;

    /** @use ListLogic<E> */
    use ListLogic;

    /** @use MutableCollectionLogic<E> */
    use MutableCollectionLogic;
}
PHP,

            'vendor/fake-noctud/src/List/ArrayList/MutableArrayList.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\List\ArrayList;

use Closure;
use FakeNoctudPreloaded\CollectionLogic;
use FakeNoctudPreloaded\List\MutableList;
use FakeNoctudPreloaded\List\MutableListLogic;

/**
 * @template E
 * @implements MutableList<E>
 * @use CollectionLogic<E>
 */
class MutableArrayList implements MutableList
{
    /** @use MutableListLogic<E> */
    use MutableListLogic;

    /** @param iterable<E>|Closure():iterable<E> $data */
    public function __construct(iterable|Closure $data = [])
    {
        $this->store = new ArrayIndexStore($data);
    }
}
PHP,

            'vendor/fake-noctud/src/Map/MutableMap.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\Map;

/**
 * @template K of string|int|bool|float|object
 * @template V
 */
interface MutableMap
{
    /**
     * @param K $key
     * @param V $value
     * @return MutableMap<K, V>
     */
    public function put(string|int|bool|float|object $key, mixed $value): MutableMap;
}
PHP,

            'vendor/fake-noctud/src/Map/MutableMapLogic.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\Map;

/**
 * @template K of string|int|bool|float|object
 * @template V
 * @mixin MutableMap<K, V>
 */
trait MutableMapLogic
{
    /** {@inheritDoc} */
    public function put(string|int|bool|float|object $key, mixed $value): MutableMap
    {
        return $this;
    }
}
PHP,

            'vendor/fake-noctud/src/Map/HashMap/MutableHashMap.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\Map\HashMap;

use Closure;
use FakeNoctudPreloaded\Map\MutableMap;
use FakeNoctudPreloaded\Map\MutableMapLogic;

/**
 * @template K of string|int|bool|float|object
 * @template V
 * @implements MutableMap<K, V>
 */
final class MutableHashMap implements MutableMap
{
    /** @use MutableMapLogic<K, V> */
    use MutableMapLogic;

    public function __construct()
    {
    }

    /**
     * @template T
     * @param T $value
     * @return T
     */
    public static function touch(mixed $value): mixed
    {
        return $value;
    }

    /**
     * @template NK of string|int|bool|float|object
     * @template NV
     * @param iterable<NK, NV>|Closure():iterable<NK, NV> $data
     * @return MutableMap<NK, NV>
     */
    public static function of(iterable|Closure $data = []): MutableMap
    {
        return new self();
    }
}
PHP,

            // Preloaded BEFORE StreamWrapper instrumentation (mirrors Composer autoload_files.php)
            'vendor/fake-noctud/src/functions.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded;

use Closure;
use FakeNoctudPreloaded\List\ArrayList\MutableArrayList;
use FakeNoctudPreloaded\List\MutableList;
use FakeNoctudPreloaded\Map\HashMap\MutableHashMap;
use FakeNoctudPreloaded\Map\MutableMap;

/**
 * @template E = mixed
 * @param iterable<E>|Closure():iterable<E>|null $data
 * @return MutableList<E>
 */
function mutableListOf(iterable|Closure|null $data = null): MutableList
{
    return new MutableArrayList($data ?? []);
}

/**
 * @template K of string|int|bool|float|object = string|int|bool|float|object
 * @template V = mixed
 * @param iterable<K, V>|Closure():iterable<K, V>|null $data
 * @return MutableMap<K, V>
 */
function mutableMapOf(iterable|Closure|null $data = null): MutableMap
{
    // Calls an unrelated instrumented generic helper first to ensure it cannot steal <K, V>
    MutableHashMap::touch(123);

    return MutableHashMap::of($data ?? []);
}
PHP,

            // Control factory loaded AFTER TypePHP boots (instrumented)
            'vendor/fake-noctud/src/functions_late.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakeNoctudPreloaded\Late;

use Closure;
use FakeNoctudPreloaded\List\ArrayList\MutableArrayList;
use FakeNoctudPreloaded\List\MutableList;

/**
 * @template E = mixed
 * @param iterable<E>|Closure():iterable<E>|null $data
 * @return MutableList<E>
 */
function lateMutableListOf(iterable|Closure|null $data = null): MutableList
{
    return new MutableArrayList($data ?? []);
}
PHP,

            'app/Dog.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakePreloadedApp;

class Dog
{
}
PHP,

            'app/Car.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace FakePreloadedApp;

class Car
{
}
PHP,

            'app/run.php' => <<<'PHP'
<?php

declare(strict_types=1);

use FakeNoctudPreloaded\List\ArrayList\MutableArrayList;
use FakeNoctudPreloaded\List\MutableList;
use FakePreloadedApp\Car;
use FakePreloadedApp\Dog;
use function FakeNoctudPreloaded\Late\lateMutableListOf;
use function FakeNoctudPreloaded\mutableListOf;
use function FakeNoctudPreloaded\mutableMapOf;

$sanity = /** @var MutableArrayList<Dog> */ new MutableArrayList();

/** @var MutableList<Dog> $varList */
$varList = mutableListOf();

$preloadedList = /** @template-bind <Dog> */ mutableListOf();
$preloadedMap = /** @template-bind <string, Dog> */ mutableMapOf();
$lateList = /** @template-bind <Dog> */ lateMutableListOf();

return [
    'sanity' => $sanity,
    'varList' => $varList,
    'preloadedList' => $preloadedList,
    'preloadedMap' => $preloadedMap,
    'lateList' => $lateList,
    'dogClass' => Dog::class,
    'newDog' => static fn (): object => new Dog(),
    'newCar' => static fn (): object => new Car(),
    'createInvalidPreloadedList' => static function (): mixed {
        /** @template-bind <Dog> */
        return mutableListOf([new Car()]);
    },
    'createInvalidBoundPreloadedMap' => static function (): mixed {
        /** @template-bind <array<int>, Dog> */
        return mutableMapOf();
    },
];
PHP,
        ];

        $autoloader = null;
        $wasRegistered = StreamWrapper::isRegistered();

        try {
            foreach ($files as $relPath => $content) {
                $full = $base . '/' . $relPath;
                if (! is_dir(\dirname($full))) {
                    mkdir(\dirname($full), 0777, true);
                }
                file_put_contents($full, $content);
            }

            $realBase = str_replace('\\', '/', realpath($base) ?: $base);

            // Step 1: Simulate Composer autoload_files.php loading functions.php BEFORE TypePHP boots
            if ($wasRegistered) {
                StreamWrapper::unregister();
            }
            require $realBase . '/vendor/fake-noctud/src/functions.php';
            if ($wasRegistered) {
                StreamWrapper::register(Config::get());
            }

            // Step 2: Mirror NoctudCollectionExtension include/exclude + vendor_boundary_only => true
            TypePHP::setConfig([
                'enabled' => true,
                'vendor_boundary_only' => true,
                'cache' => false,
                'include' => [
                    $realBase . '/app/**',
                    $realBase . '/vendor/fake-noctud/src/Collection.php',
                    $realBase . '/vendor/fake-noctud/src/MutableCollection.php',
                    $realBase . '/vendor/fake-noctud/src/CollectionLogic.php',
                    $realBase . '/vendor/fake-noctud/src/MutableCollectionLogic.php',
                    $realBase . '/vendor/fake-noctud/src/List/*.php',
                    $realBase . '/vendor/fake-noctud/src/List/ArrayList/MutableArrayList.php',
                    $realBase . '/vendor/fake-noctud/src/Map/*.php',
                    $realBase . '/vendor/fake-noctud/src/Map/HashMap/MutableHashMap.php',
                    $realBase . '/vendor/fake-noctud/src/functions_late.php',
                ],
                'exclude' => [
                    'vendor/**',
                    $realBase . '/vendor/**',
                ],
            ]);
            StreamWrapper::register(Config::get());

            // Step 3: Register PSR-4 autoloader for sandbox classes
            $autoloader = static function (string $class) use ($realBase): void {
                if (str_starts_with($class, 'FakeNoctudPreloaded\\')) {
                    $rel = strtr(substr($class, \strlen('FakeNoctudPreloaded\\')), '\\', '/') . '.php';
                    $file = $realBase . '/vendor/fake-noctud/src/' . $rel;
                    if (is_file($file)) {
                        require $file;
                    }
                } elseif (str_starts_with($class, 'FakePreloadedApp\\')) {
                    $rel = strtr(substr($class, \strlen('FakePreloadedApp\\')), '\\', '/') . '.php';
                    $file = $realBase . '/app/' . $rel;
                    if (is_file($file)) {
                        require $file;
                    }
                }
            };
            spl_autoload_register($autoloader);

            // Step 4: Load late functions & execute app/run.php through StreamWrapper
            require $realBase . '/vendor/fake-noctud/src/functions_late.php';
            /** @var array{
             *     sanity: object,
             *     varList: object,
             *     preloadedList: object,
             *     preloadedMap: object,
             *     lateList: object,
             *     dogClass: string,
             *     newDog: Closure(): object,
             *     newCar: Closure(): object,
             *     createInvalidPreloadedList: Closure(): mixed,
             *     createInvalidBoundPreloadedMap: Closure(): mixed
             * } $res
             */
            $res = require $realBase . '/app/run.php';

            $dogClass = $res['dogClass'];
            $newDog = $res['newDog'];
            $newCar = $res['newCar'];

            expect(TypePHP::getGenericType($res['sanity']))->toBe($dogClass)
                ->and(TypePHP::getGenericType($res['varList']))->toBe($dogClass)
                ->and(TypePHP::getGenericType($res['preloadedList']))->toBe($dogClass)
                ->and(TypePHP::getGenericType($res['preloadedMap'], 'K'))->toBe('string')
                ->and(TypePHP::getGenericType($res['preloadedMap'], 'V'))->toBe($dogClass)
                ->and(TypePHP::getGenericType($res['lateList']))->toBe($dogClass)
            ;

            expect(fn () => $res['sanity']->add($newCar()))->toThrow(TypeError::class, $dogClass);
            expect(fn () => $res['varList']->add($newCar()))->toThrow(TypeError::class, $dogClass);
            expect(fn () => $res['preloadedList']->add($newCar()))->toThrow(TypeError::class, $dogClass);
            expect(fn () => $res['preloadedMap']->put(123, $newDog()))->toThrow(TypeError::class, 'string');
            expect(fn () => $res['preloadedMap']->put('ok', $newCar()))->toThrow(TypeError::class, $dogClass);
            expect(fn () => $res['lateList']->add($newCar()))->toThrow(TypeError::class, $dogClass);

            expect($res['createInvalidPreloadedList'])->toThrow(TypeError::class, $dogClass);
            expect($res['createInvalidBoundPreloadedMap'])->toThrow(TypeError::class, 'does not satisfy upper bound');
        } finally {
            if ($autoloader !== null) {
                spl_autoload_unregister($autoloader);
            }

            Config::reset();
            if ($wasRegistered) {
                StreamWrapper::register(Config::get());
            }

            if (is_dir($base)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($iterator as $item) {
                    if ($item instanceof SplFileInfo) {
                        if ($item->isDir()) {
                            @rmdir($item->getPathname());
                        } else {
                            @unlink($item->getPathname());
                        }
                    }
                }
                @rmdir($base);
            }
        }
    });
});
