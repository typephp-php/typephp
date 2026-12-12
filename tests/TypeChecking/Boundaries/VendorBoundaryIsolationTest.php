<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Resolver\CallerBoundaryResolver;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

describe('Caller-Aware Vendor Boundary Isolation', function () {
    beforeEach(function () {
        Config::reset();
        CallerBoundaryResolver::reset();
        StreamWrapper::reset();
    });

    afterEach(function () {
        Config::reset();
        CallerBoundaryResolver::reset();
        StreamWrapper::reset();
    });

    test('enforces types when application code calls whitelisted vendor methods', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_vendor_test_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $vendorDir = $tempDir . '/vendor/acme/sample-lib/src';
        mkdir($vendorDir, 0777, true);

        $vendorFile = $vendorDir . '/WhitelistedService.php';
        $vendorSource = <<<'PHP'
<?php

namespace Simulated\Vendor;

class WhitelistedService
{
    /**
     * @param positive-int $code
     * @return positive-int
     */
    public function processCode(int $code): int
    {
        return $code;
    }
}
PHP;
        file_put_contents($vendorFile, $vendorSource);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);

            Config::set([
                'vendor_boundary_only' => true,
                'include' => [
                    'tests/**',
                    $normTempDir . '/vendor/acme/sample-lib/**',
                ],
                'exclude' => [
                    'vendor/**',
                ],
            ]);

            StreamWrapper::register();

            require_once $vendorFile;

            $service = new Simulated\Vendor\WhitelistedService();

            expect($service->processCode(100))->toBe(100);
            expect(fn () => $service->processCode(-5))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        } finally {
            if (file_exists($vendorFile)) {
                @unlink($vendorFile);
            }
            if (is_dir($vendorDir)) {
                @rmdir($vendorDir);
                @rmdir($tempDir . '/vendor/acme/sample-lib');
                @rmdir($tempDir . '/vendor/acme');
                @rmdir($tempDir . '/vendor');
                @rmdir($tempDir);
            }
        }
    });

    test('bypasses type enforcement when call originates from an excluded vendor package', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_boundary_bypass_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $whitelistedDir = $tempDir . '/vendor/acme/collection/src';
        $excludedDir = $tempDir . '/vendor/third-party/caller/src';

        mkdir($whitelistedDir, 0777, true);
        mkdir($excludedDir, 0777, true);

        $whitelistedFile = $whitelistedDir . '/WhitelistedCollection.php';
        $excludedFile = $excludedDir . '/ExcludedVendorCaller.php';

        $whitelistedSource = <<<'PHP'
<?php

namespace Simulated\Collections;

class WhitelistedCollection
{
    /**
     * @param positive-int $id
     * @return positive-int
     */
    public function find(int $id): int
    {
        return $id;
    }
}
PHP;

        $excludedSource = <<<'PHP'
<?php

namespace Simulated\ThirdParty;

use Simulated\Collections\WhitelistedCollection;

class ExcludedVendorCaller
{
    public function makeInvalidVendorCall(WhitelistedCollection $collection): int
    {
        // Vendor calling vendor with invalid -999!
        return $collection->find(-999);
    }
}
PHP;

        file_put_contents($whitelistedFile, $whitelistedSource);
        file_put_contents($excludedFile, $excludedSource);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);

            Config::set([
                'vendor_boundary_only' => true,
                'include' => [
                    'tests/**',
                    $normTempDir . '/vendor/acme/collection/**',
                ],
                'exclude' => [
                    $normTempDir . '/vendor/third-party/**',
                ],
            ]);

            StreamWrapper::register();

            require_once $whitelistedFile;
            require_once $excludedFile;

            $collection = new Simulated\Collections\WhitelistedCollection();
            $caller = new Simulated\ThirdParty\ExcludedVendorCaller();
            $result = $caller->makeInvalidVendorCall($collection);
            expect($result)->toBe(-999);
        } finally {
            @unlink($whitelistedFile);
            @unlink($excludedFile);
            @rmdir($whitelistedDir);
            @rmdir($excludedDir);
            @rmdir($tempDir . '/vendor/acme/collection');
            @rmdir($tempDir . '/vendor/acme');
            @rmdir($tempDir . '/vendor/third-party/caller');
            @rmdir($tempDir . '/vendor/third-party');
            @rmdir($tempDir . '/vendor');
            @rmdir($tempDir);
        }
    });

    test('bypasses type enforcement when a whitelisted vendor class performs an internal self-call', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_self_call_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $vendorDir = $tempDir . '/vendor/acme/morph/src';
        mkdir($vendorDir, 0777, true);

        $vendorFile = $vendorDir . '/MorphService.php';
        $vendorSource = <<<'PHP'
<?php

namespace Simulated\Morph;

class MorphService
{
    /**
     * @param positive-int $count
     * @return positive-int
     */
    public function setStrictCount(int $count): int
    {
        return $count;
    }

    public function internalSelfMethod(): int
    {
        // Vendor class calling another method on $this with invalid type
        return $this->setStrictCount(-42);
    }
}
PHP;
        file_put_contents($vendorFile, $vendorSource);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);

            Config::set([
                'vendor_boundary_only' => true,
                'include' => [
                    'tests/**',
                    $normTempDir . '/vendor/acme/morph/**',
                ],
                'exclude' => [
                    'vendor/**',
                ],
            ]);

            StreamWrapper::register();

            require_once $vendorFile;

            $morph = new Simulated\Morph\MorphService();

            expect($morph->internalSelfMethod())->toBe(-42);
            expect(fn () => $morph->setStrictCount(-42))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        } finally {
            @unlink($vendorFile);
            @rmdir($vendorDir);
            @rmdir($tempDir . '/vendor/acme/morph');
            @rmdir($tempDir . '/vendor/acme');
            @rmdir($tempDir . '/vendor');
            @rmdir($tempDir);
        }
    });

    test('strictly enforces types across all callers when vendor_boundary_only is false', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_strict_all_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $whitelistedDir = $tempDir . '/vendor/acme/strict/src';
        $excludedDir = $tempDir . '/vendor/third-party/strict-caller/src';

        mkdir($whitelistedDir, 0777, true);
        mkdir($excludedDir, 0777, true);

        $whitelistedFile = $whitelistedDir . '/StrictService.php';
        $excludedFile = $excludedDir . '/StrictCaller.php';

        $whitelistedSource = <<<'PHP'
<?php

namespace Simulated\Strict;

class StrictService
{
    /**
     * @param positive-int $id
     * @return positive-int
     */
    public function requirePositive(int $id): int
    {
        return $id;
    }
}
PHP;

        $excludedSource = <<<'PHP'
<?php

namespace Simulated\StrictCaller;

use Simulated\Strict\StrictService;

class StrictCaller
{
    public function execute(StrictService $service): int
    {
        return $service->requirePositive(-100);
    }
}
PHP;

        file_put_contents($whitelistedFile, $whitelistedSource);
        file_put_contents($excludedFile, $excludedSource);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);

            Config::set([
                'vendor_boundary_only' => false,
                'include' => [
                    'tests/**',
                    $normTempDir . '/vendor/acme/strict/**',
                ],
                'exclude' => [
                    $normTempDir . '/vendor/third-party/**',
                ],
            ]);

            StreamWrapper::register();

            require_once $whitelistedFile;
            require_once $excludedFile;

            $service = new Simulated\Strict\StrictService();
            $caller = new Simulated\StrictCaller\StrictCaller();

            expect(fn () => $caller->execute($service))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        } finally {
            @unlink($whitelistedFile);
            @unlink($excludedFile);
            @rmdir($whitelistedDir);
            @rmdir($excludedDir);
            @rmdir($tempDir . '/vendor/acme/strict');
            @rmdir($tempDir . '/vendor/acme');
            @rmdir($tempDir . '/vendor/third-party/strict-caller');
            @rmdir($tempDir . '/vendor/third-party');
            @rmdir($tempDir . '/vendor');
            @rmdir($tempDir);
        }
    });

    test('reifies generic bindings when app calls an uninstrumented vendor factory function', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_vendor_factory_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $vendorDir = $tempDir . '/vendor/acme/generic-factory/src';
        $appDir = $tempDir . '/app';
        mkdir($vendorDir, 0777, true);
        mkdir($appDir, 0777, true);

        $functionsFile = $vendorDir . '/functions.php';
        $listFile = $vendorDir . '/VendorImmutableList.php';
        $mutableListFile = $vendorDir . '/VendorMutableList.php';
        $appFile = $appDir . '/Consumer.php';

        file_put_contents($functionsFile, <<<'PHP'
<?php

namespace Simulated\GenericFactory;

/**
 * @template E
 * @param iterable<E> $data
 * @return VendorImmutableList<E>
 */
function vendorListOf(iterable $data = []): VendorImmutableList
{
    return new VendorImmutableList($data);
}

/**
 * @template E
 * @param iterable<E> $data
 * @return VendorMutableList<E>
 */
function vendorMutableListOf(iterable $data = []): VendorMutableList
{
    return new VendorMutableList($data);
}
PHP);

        file_put_contents($listFile, <<<'PHP'
<?php

namespace Simulated\GenericFactory;

/**
 * @template E
 */
class VendorImmutableList
{
    /** @var list<E> */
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
}
PHP);

        file_put_contents($mutableListFile, <<<'PHP'
<?php

namespace Simulated\GenericFactory;

/**
 * @template E
 */
class VendorMutableList
{
    /** @var list<E> */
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
     * @param E $item
     */
    public function add(mixed $item): void
    {
        $this->items[] = $item;
    }
}
PHP);

        file_put_contents($appFile, <<<'PHP'
<?php

namespace Simulated\AppConsumer;

use Simulated\GenericFactory\VendorImmutableList;
use function Simulated\GenericFactory\vendorListOf;

class Consumer
{
    public static function assignMismatchedVar(): mixed
    {
        /** @var VendorImmutableList<int> */
        $list = vendorListOf(['a', 'b', 'c']);

        return $list;
    }
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);

            StreamWrapper::unregister();
            require_once $functionsFile;

            Config::set([
                'vendor_boundary_only' => true,
                'include' => [
                    'tests/**',
                    $normTempDir . '/app/**',
                    $normTempDir . '/vendor/acme/generic-factory/**',
                ],
                'exclude' => [
                    'vendor/**',
                ],
            ]);

            StreamWrapper::register();

            require_once $listFile;
            require_once $mutableListFile;
            require_once $appFile;

            $validList = Simulated\GenericFactory\vendorListOf(['a', 'b', 'c']);
            expect(TypePHP::getGenericType($validList))->toBe('string');

            expect(fn () => Simulated\AppConsumer\Consumer::assignMismatchedVar())
                ->toThrow(TypeError::class, 'VendorImmutableList<invariant int>')
            ;

            $mutable = Simulated\GenericFactory\vendorMutableListOf(['a', 'b']);
            expect(TypePHP::getGenericType($mutable))->toBe('string');
            expect(fn () => $mutable->add(123))
                ->toThrow(TypeError::class, 'string')
            ;
        } finally {
            StreamWrapper::register();
            @unlink($functionsFile);
            @unlink($listFile);
            @unlink($mutableListFile);
            @unlink($appFile);
            @rmdir($appDir);
            @rmdir($vendorDir);
            @rmdir($tempDir . '/vendor/acme/generic-factory');
            @rmdir($tempDir . '/vendor/acme');
            @rmdir($tempDir . '/vendor');
            @rmdir($tempDir);
        }
    });

    test('reifies generic bindings across vendor-to-vendor static factories and transformation methods', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_vendor_methods_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $vendorDir = $tempDir . '/vendor/acme/generic-methods/src';
        mkdir($vendorDir, 0777, true);

        $mapFile = $vendorDir . '/VendorMap.php';
        $factoryFile = $vendorDir . '/VendorMapFactory.php';

        file_put_contents($mapFile, <<<'PHP'
<?php

namespace Simulated\GenericMethods;

use Closure;

/**
 * @template K
 * @template V
 */
class VendorMap
{
    /** @var array<K, V> */
    private array $items;

    /**
     * @param array<K, V> $items
     */
    public function __construct(array $items = [])
    {
        $this->items = $items;
    }

    /**
     * @template NK
     * @template NV
     * @param array<NK, NV> $items
     * @return self<NK, NV>
     */
    public static function of(array $items = []): self
    {
        return new self($items);
    }

    /**
     * Empty constructor where generic binding comes solely from @return.
     *
     * @return self<string, int>
     */
    public static function emptyStringInt(): self
    {
        return new self([]);
    }

    /**
     * @template R
     * @param Closure(V): R $fn
     * @return self<K, R>
     */
    public function mapValues(Closure $fn): self
    {
        $mapped = [];
        foreach ($this->items as $k => $v) {
            $mapped[$k] = $fn($v);
        }

        return new self($mapped);
    }

    /**
     * @param K $key
     * @param V $value
     */
    public function put(mixed $key, mixed $value): void
    {
        $this->items[$key] = $value;
    }
}
PHP);

        file_put_contents($factoryFile, <<<'PHP'
<?php

namespace Simulated\GenericMethods;

class VendorMapFactory
{
    /**
     * @param array<mixed, mixed> $items
     */
    public static function make(array $items): VendorMap
    {
        // Vendor-to-vendor call into static factory -> constructor
        return VendorMap::of($items);
    }

    public static function makeEmptyStringInt(): VendorMap
    {
        // Vendor-to-vendor call relying on checkReturn() generic binding
        return VendorMap::emptyStringInt();
    }
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);

            Config::set([
                'vendor_boundary_only' => true,
                'include' => [
                    'tests/**',
                    $normTempDir . '/vendor/acme/generic-methods/**',
                ],
                'exclude' => [
                    'vendor/**',
                ],
            ]);

            StreamWrapper::register();

            require_once $mapFile;
            require_once $factoryFile;

            $map = Simulated\GenericMethods\VendorMapFactory::make(['a' => 1, 'b' => 2]);
            expect(TypePHP::getGenericTypes($map))->toBe(['K' => 'string', 'V' => 'int']);
            expect(fn () => $map->put('c', 'not-an-int'))
                ->toThrow(TypeError::class, 'int')
            ;

            $emptyMap = Simulated\GenericMethods\VendorMapFactory::makeEmptyStringInt();
            expect(TypePHP::getGenericTypes($emptyMap))->toBe(['K' => 'string', 'V' => 'int']);
            expect(fn () => $emptyMap->put('c', 'not-an-int'))
                ->toThrow(TypeError::class, 'int')
            ;

            $mapped = $map->mapValues(fn ($v) => (string) $v);
            expect(TypePHP::getGenericTypes($mapped))->toBe(['K' => 'string', 'V' => 'string']);
            expect(fn () => $mapped->put('c', 999))
                ->toThrow(TypeError::class, 'string')
            ;
        } finally {
            @unlink($mapFile);
            @unlink($factoryFile);
            @rmdir($vendorDir);
            @rmdir($tempDir . '/vendor/acme/generic-methods');
            @rmdir($tempDir . '/vendor/acme');
            @rmdir($tempDir . '/vendor');
            @rmdir($tempDir);
        }
    });

    test('applies @self-out typestate transitions during internal vendor self-calls', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_vendor_selfout_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $vendorDir = $tempDir . '/vendor/acme/generic-selfout/src';
        mkdir($vendorDir, 0777, true);

        $boxFile = $vendorDir . '/VendorStateBox.php';

        file_put_contents($boxFile, <<<'PHP'
<?php

namespace Simulated\GenericSelfOut;

/**
 * @template T
 */
class VendorStateBox
{
    private bool $upgraded = false;

    /**
     * @param T $initial
     */
    public function __construct(mixed $initial)
    {
    }

    /**
     * @phpstan-self-out self<int>
     */
    private function transitionToInt(): void
    {
        $this->upgraded = true;
    }

    public function upgrade(): void
    {
        // Internal vendor self-call performing @self-out transition
        $this->transitionToInt();
    }

    /**
     * @param T $value
     */
    public function set(mixed $value): void
    {
    }
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);

            Config::set([
                'vendor_boundary_only' => true,
                'include' => [
                    'tests/**',
                    $normTempDir . '/vendor/acme/generic-selfout/**',
                ],
                'exclude' => [
                    'vendor/**',
                ],
            ]);

            StreamWrapper::register();

            require_once $boxFile;

            $box = new Simulated\GenericSelfOut\VendorStateBox('hello');
            expect(TypePHP::getGenericType($box))->toBe('string');

            $box->upgrade();

            expect(TypePHP::getGenericType($box))->toBe('int');
            expect(fn () => $box->set('wrong-type'))
                ->toThrow(TypeError::class, 'int')
            ;
        } finally {
            @unlink($boxFile);
            @rmdir($vendorDir);
            @rmdir($tempDir . '/vendor/acme/generic-selfout');
            @rmdir($tempDir . '/vendor/acme');
            @rmdir($tempDir . '/vendor');
            @rmdir($tempDir);
        }
    });

    test('suppresses vendor-to-vendor violations while still reifying generic templates', function () {
        $baseTemp = sys_get_temp_dir() . '/typephp_vendor_sloppy_generic_' . uniqid();
        mkdir($baseTemp, 0777, true);
        $tempDir = realpath($baseTemp) !== false ? realpath($baseTemp) : $baseTemp;

        $vendorDir = $tempDir . '/vendor/acme/generic-sloppy/src';
        mkdir($vendorDir, 0777, true);

        $boxFile = $vendorDir . '/VendorSloppyBox.php';
        $factoryFile = $vendorDir . '/VendorSloppyFactory.php';

        file_put_contents($boxFile, <<<'PHP'
<?php

namespace Simulated\GenericSloppy;

/**
 * @template T
 */
class VendorSloppyBox
{
    /**
     * @param positive-int $limit
     * @param T $initial
     */
    public function __construct(public int $limit, public mixed $initial)
    {
    }

    /**
     * @param T $value
     */
    public function set(mixed $value): void
    {
        $this->initial = $value;
    }
}
PHP);

        file_put_contents($factoryFile, <<<'PHP'
<?php

namespace Simulated\GenericSloppy;

class VendorSloppyFactory
{
    public static function createWithSloppyLimit(mixed $initial): VendorSloppyBox
    {
        // Internal vendor-to-vendor call violates positive-int ($limit = -1),
        // placed BEFORE the template parameter $initial
        return new VendorSloppyBox(-1, $initial);
    }
}
PHP);

        try {
            $normTempDir = str_replace('\\', '/', $tempDir);

            Config::set([
                'vendor_boundary_only' => true,
                'include' => [
                    'tests/**',
                    $normTempDir . '/vendor/acme/generic-sloppy/**',
                ],
                'exclude' => [
                    'vendor/**',
                ],
            ]);

            StreamWrapper::register();

            require_once $boxFile;
            require_once $factoryFile;

            $box = Simulated\GenericSloppy\VendorSloppyFactory::createWithSloppyLimit('hello');
            expect($box->limit)->toBe(-1);

            expect(TypePHP::getGenericType($box))->toBe('string');
            expect(fn () => $box->set(123))
                ->toThrow(TypeError::class, 'string')
            ;
        } finally {
            @unlink($boxFile);
            @unlink($factoryFile);
            @rmdir($vendorDir);
            @rmdir($tempDir . '/vendor/acme/generic-sloppy');
            @rmdir($tempDir . '/vendor/acme');
            @rmdir($tempDir . '/vendor');
            @rmdir($tempDir);
        }
    });
});
