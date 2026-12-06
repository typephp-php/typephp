<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Boundaries;

use ArrayIterator;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

final class AppIterableProducer
{
    /**
     * @return iterable<positive-int>
     */
    public static function produceInvalid(): iterable
    {
        return new ArrayIterator([1, -5]);
    }

    /**
     * @return iterable<non-empty-string, positive-int>
     */
    public static function produceInvalidKey(): iterable
    {
        return new ArrayIterator(['ok' => 1, '' => 2]);
    }
}

describe('IterableWrapper Vendor Boundary Enforcement', function () {
    beforeEach(function (): void {
        $suffix = bin2hex(random_bytes(4));
        $this->shortClass = 'VendorIterableHelper_' . $suffix;
        $this->fqcn = 'Acme\\IterPkg\\' . $this->shortClass;

        $sysTemp = realpath(sys_get_temp_dir());
        $baseTemp = str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir());
        $this->tempRoot = $baseTemp . '/typephp_iter_boundary_' . $suffix;
        $this->vendorDir = $this->tempRoot . '/vendor/acme/iter-pkg';
        mkdir($this->vendorDir, 0777, true);

        $this->vendorFile = $this->vendorDir . '/' . $this->shortClass . '.php';

        $code = <<<PHP
<?php

declare(strict_types=1);

namespace Acme\IterPkg;

use ArrayIterator;

final class {$this->shortClass}
{
    /**
     * @param iterable<mixed> \$items
     *
     * @return list<mixed>
     */
    public static function consumeAll(iterable \$items): array
    {
        \$out = [];
        foreach (\$items as \$item) {
            \$out[] = \$item;
        }

        return \$out;
    }

    /**
     * @param iterable<mixed> \$items
     *
     * @return list<mixed>
     */
    public static function delegateConsume(iterable \$items): array
    {
        return self::consumeAll(\$items);
    }

    /**
     * @return iterable<positive-int>
     */
    public static function produceInvalidVendorIterable(): iterable
    {
        return new ArrayIterator([10, -20]);
    }

    /**
     * @return list<mixed>
     */
    public static function produceAndConsumeInternally(): array
    {
        \$iter = self::produceInvalidVendorIterable();

        return self::consumeAll(\$iter);
    }
}
PHP;

        file_put_contents($this->vendorFile, $code);
    });

    afterEach(function (): void {
        TypePHP::resetConfig();
        if (isset($this->vendorFile) && file_exists($this->vendorFile)) {
            @unlink($this->vendorFile);
        }
        if (isset($this->vendorDir) && is_dir($this->vendorDir)) {
            @rmdir($this->vendorDir);
            @rmdir(\dirname($this->vendorDir));
            @rmdir(\dirname($this->vendorDir, 2));
        }
        if (isset($this->tempRoot) && is_dir($this->tempRoot)) {
            @rmdir($this->tempRoot);
        }
    });

    test('enforces application @return iterable<...> contract even when iterated inside vendor code', function () {
        require_once $this->vendorFile;

        /** @var class-string $helperClass */
        $helperClass = $this->fqcn;

        $iter = AppIterableProducer::produceInvalid();

        expect(fn () => $helperClass::consumeAll($iter))
            ->toThrow(TypeError::class)
        ;

        expect(fn () => $helperClass::delegateConsume($iter))
            ->toThrow(TypeError::class)
        ;

        $keyIter = AppIterableProducer::produceInvalidKey();

        expect(fn () => $helperClass::consumeAll($keyIter))
            ->toThrow(TypeError::class)
        ;

        expect(fn () => $helperClass::delegateConsume($keyIter))
            ->toThrow(TypeError::class)
        ;
    });

    test('enforces vendor-to-vendor iterable contract when vendor_boundary_only is false', function () {
        Config::set([
            'vendor_boundary_only' => false,
            'include' => [
                'src/**',
                'tests/**',
                $this->vendorDir . '/**',
            ],
            'exclude' => [],
        ]);
        StreamWrapper::register();

        require_once $this->vendorFile;

        /** @var class-string $helperClass */
        $helperClass = $this->fqcn;

        expect(fn () => $helperClass::produceAndConsumeInternally())
            ->toThrow(TypeError::class)
        ;
    });

    test('bypasses vendor-to-vendor iterable contract when vendor_boundary_only is true', function () {
        Config::set([
            'vendor_boundary_only' => true,
            'include' => [
                'src/**',
                'tests/**',
                $this->vendorDir . '/**',
            ],
            'exclude' => [],
        ]);
        StreamWrapper::register();

        require_once $this->vendorFile;

        /** @var class-string $helperClass */
        $helperClass = $this->fqcn;

        expect($helperClass::produceAndConsumeInternally())
            ->toBe([10, -20])
        ;
    });
});
