<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\CacheManager;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;

describe('Cross-File Disk Cache Invalidation', function () {
    /** @var string $tempDir */
    $tempDir = '';
    /** @var string $cacheDir */
    $cacheDir = '';

    beforeEach(function () use (&$tempDir, &$cacheDir) {
        $sysTemp = realpath(sys_get_temp_dir());
        $baseTemp = str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir());
        $unique = uniqid('typephp_cross_cache_', true);
        $tempDir = $baseTemp . '/' . $unique . '/src';
        $cacheDir = $baseTemp . '/' . $unique . '/cache';

        mkdir($tempDir, 0777, true);
        mkdir($cacheDir, 0777, true);

        $tempDir = str_replace('\\', '/', realpath($tempDir) ?: $tempDir);
        $cacheDir = str_replace('\\', '/', realpath($cacheDir) ?: $cacheDir);
    });

    afterEach(function () use (&$tempDir, &$cacheDir) {
        Config::reset();

        $rootTmp = \dirname($tempDir);
        if (is_dir($rootTmp)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($rootTmp, FilesystemIterator::SKIP_DOTS),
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
            @rmdir($rootTmp);
        }
    });

    test('invalidates and re-transforms cached file when an imported @phpstan-type alias changes in another file', function () use (&$tempDir, &$cacheDir) {
        $ns = 'App\\CrossCacheImport_' . bin2hex(random_bytes(4));
        $typesFile = $tempDir . '/Types.php';
        $serviceFile = $tempDir . '/Service.php';

        file_put_contents($typesFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type UserId int
 */
class Types
{
}
PHP);

        file_put_contents($serviceFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-import-type UserId from Types
 */
class Service
{
    /**
     * @return UserId
     */
    public function getId(): int
    {
        return -5;
    }
}
PHP);

        $loader = static function (string $class) use ($ns, $typesFile, $serviceFile): void {
            if ($class === $ns . '\\Types') {
                require_once $typesFile;
            } elseif ($class === $ns . '\\Service') {
                require_once $serviceFile;
            }
        };
        spl_autoload_register($loader);

        try {
            Config::set([
                'cache' => true,
                'cache_dir' => $cacheDir,
                'cache_check_mtime' => true,
                'include' => [$tempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            $cachedServicePath = CacheManager::getCachedFilePath($serviceFile);
            $firstWarm = CacheManager::warmUp();

            expect($firstWarm['cached'])->toBe(2)
                ->and(file_exists($cachedServicePath))->toBeTrue()
                ->and((string) file_get_contents($cachedServicePath))->not->toContain('checkReturn')
            ;

            file_put_contents($typesFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type UserId positive-int
 */
class Types
{
}
PHP);
            touch($typesFile, time() + 10);
            clearstatcache(true, $typesFile);

            // StreamWrapper load must detect that Service.php's dependency (Types.php) changed
            require_once $serviceFile;

            $serviceClass = $ns . '\\Service';
            $service = new $serviceClass();

            expect(fn () => $service->getId())
                ->toThrow(TypeError::class, 'positive-int')
            ;
        } finally {
            spl_autoload_unregister($loader);
        }
    });

    test('invalidates cached child class when parent class @phpstan-type alias is edited', function () use (&$tempDir, &$cacheDir) {
        $ns = 'App\\CrossCacheParent_' . bin2hex(random_bytes(4));
        $parentFile = $tempDir . '/BaseRepo.php';
        $childFile = $tempDir . '/UserRepo.php';

        file_put_contents($parentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type Score int
 */
class BaseRepo
{
}
PHP);

        file_put_contents($childFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class UserRepo extends BaseRepo
{
    /**
     * @return Score
     */
    private function getScore(): int
    {
        return -10;
    }
}
PHP);

        $loader = static function (string $class) use ($ns, $parentFile, $childFile): void {
            if ($class === $ns . '\\BaseRepo') {
                require_once $parentFile;
            } elseif ($class === $ns . '\\UserRepo') {
                require_once $childFile;
            }
        };
        spl_autoload_register($loader);

        try {
            Config::set([
                'cache' => true,
                'cache_dir' => $cacheDir,
                'cache_check_mtime' => true,
                'include' => [$tempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            $cachedChildPath = CacheManager::getCachedFilePath($childFile);
            CacheManager::warmUp();

            expect((string) file_get_contents($cachedChildPath))->not->toContain('checkReturn');

            // Update BaseRepo.php without touching UserRepo.php
            file_put_contents($parentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type Score positive-int
 */
class BaseRepo
{
}
PHP);
            touch($parentFile, time() + 10);
            clearstatcache(true, $parentFile);

            $secondWarm = CacheManager::warmUp();
            expect($secondWarm['cached'])->toBe(2)
                ->and((string) file_get_contents($cachedChildPath))->toContain('checkReturn')
            ;
        } finally {
            spl_autoload_unregister($loader);
        }
    });

    test('invalidates cached child class across 3-level transitive hierarchy (GrandParent -> Parent -> Child) and shared dependencies', function () use (&$tempDir, &$cacheDir) {
        $ns = 'App\\CrossCacheTransitive_' . bin2hex(random_bytes(4));
        $grandParentFile = $tempDir . '/GrandParentModel.php';
        $parentFile = $tempDir . '/ParentModel.php';
        $childAFile = $tempDir . '/ChildModelA.php';
        $childBFile = $tempDir . '/ChildModelB.php';

        file_put_contents($grandParentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type Label string
 */
class GrandParentModel
{
}
PHP);

        file_put_contents($parentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class ParentModel extends GrandParentModel
{
}
PHP);

        file_put_contents($childAFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class ChildModelA extends ParentModel
{
    /**
     * @return Label
     */
    private function label(): string
    {
        return '';
    }
}
PHP);

        file_put_contents($childBFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class ChildModelB extends ParentModel
{
    /**
     * @return Label
     */
    private function label(): string
    {
        return '';
    }
}
PHP);

        $loader = static function (string $class) use ($ns, $grandParentFile, $parentFile, $childAFile, $childBFile): void {
            $map = [
                $ns . '\\GrandParentModel' => $grandParentFile,
                $ns . '\\ParentModel' => $parentFile,
                $ns . '\\ChildModelA' => $childAFile,
                $ns . '\\ChildModelB' => $childBFile,
            ];
            if (isset($map[$class])) {
                require_once $map[$class];
            }
        };
        spl_autoload_register($loader);

        try {
            Config::set([
                'cache' => true,
                'cache_dir' => $cacheDir,
                'cache_check_mtime' => true,
                'include' => [$tempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            $cachedA = CacheManager::getCachedFilePath($childAFile);
            $cachedB = CacheManager::getCachedFilePath($childBFile);

            $firstWarm = CacheManager::warmUp();
            expect($firstWarm['cached'])->toBe(4)
                ->and((string) file_get_contents($cachedA))->not->toContain('checkReturn')
                ->and((string) file_get_contents($cachedB))->not->toContain('checkReturn')
            ;

            $unchangedWarm = CacheManager::warmUp();
            expect($unchangedWarm['skipped'])->toBe(4)
                ->and($unchangedWarm['cached'])->toBe(0)
            ;

            file_put_contents($grandParentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type Label non-empty-string
 */
class GrandParentModel
{
}
PHP);
            touch($grandParentFile, time() + 10);
            clearstatcache(true, $grandParentFile);

            $reWarm = CacheManager::warmUp();
            expect((string) file_get_contents($cachedA))->toContain('checkReturn')
                ->and((string) file_get_contents($cachedB))->toContain('checkReturn')
                ->and($reWarm['cached'])->toBeGreaterThanOrEqual(3)
            ;
        } finally {
            spl_autoload_unregister($loader);
        }
    });

    test('invalidates and re-transforms cached file when an imported @phpstan-type from Class::method changes in another file', function () use (&$tempDir, &$cacheDir) {
        $ns = 'App\\CrossCacheMethodImport_' . bin2hex(random_bytes(4));
        $providerFile = $tempDir . '/Provider.php';
        $serviceFile = $tempDir . '/Service.php';

        file_put_contents($providerFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class Provider
{
    /**
     * @phpstan-type UserId int
     */
    public function make(): void
    {
    }
}
PHP);

        file_put_contents($serviceFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-import-type UserId from Provider::make
 */
class Service
{
    /**
     * @return UserId
     */
    public function getId(): int
    {
        return -5;
    }
}
PHP);

        $loader = static function (string $class) use ($ns, $providerFile, $serviceFile): void {
            if ($class === $ns . '\\Provider') {
                require_once $providerFile;
            } elseif ($class === $ns . '\\Service') {
                require_once $serviceFile;
            }
        };
        spl_autoload_register($loader);

        try {
            Config::set([
                'cache' => true,
                'cache_dir' => $cacheDir,
                'cache_check_mtime' => true,
                'include' => [$tempDir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            StreamWrapper::register();

            $cachedServicePath = CacheManager::getCachedFilePath($serviceFile);
            $firstWarm = CacheManager::warmUp();

            expect($firstWarm['cached'])->toBe(2)
                ->and(file_exists($cachedServicePath))->toBeTrue()
                ->and((string) file_get_contents($cachedServicePath))->not->toContain('checkReturn')
            ;

            file_put_contents($providerFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class Provider
{
    /**
     * @phpstan-type UserId positive-int
     */
    public function make(): void
    {
    }
}
PHP);
            touch($providerFile, time() + 10);
            clearstatcache(true, $providerFile);

            expect(CacheManager::isCacheFresh($cachedServicePath))->toBeFalse();

            require_once $serviceFile;

            $serviceClass = $ns . '\\Service';
            $service = new $serviceClass();

            expect(fn () => $service->getId())
                ->toThrow(TypeError::class, 'positive-int')
            ;
        } finally {
            spl_autoload_unregister($loader);
        }
    });

    test('invalidates and re-transforms cached file when an imported @phpstan-type from function changes in another file', function () use (&$tempDir, &$cacheDir) {
        $ns = 'App\\CrossCacheFuncImport_' . bin2hex(random_bytes(4));
        $helpersFile = $tempDir . '/helpers.php';
        $serviceFile = $tempDir . '/Service.php';

        file_put_contents($helpersFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type Score int
 */
function scoreHelper(): void
{
}
PHP);

        file_put_contents($serviceFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-import-type Score from function scoreHelper
 */
class Service
{
    /**
     * @return Score
     */
    private function getScore(): int
    {
        return -10;
    }
}
PHP);

        require_once $helpersFile;

        Config::set([
            'cache' => true,
            'cache_dir' => $cacheDir,
            'cache_check_mtime' => true,
            'include' => [$tempDir . '/**'],
            'exclude' => ['vendor/**'],
        ]);
        StreamWrapper::register();

        $cachedServicePath = CacheManager::getCachedFilePath($serviceFile);
        $firstWarm = CacheManager::warmUp();

        expect($firstWarm['cached'])->toBe(2)
            ->and(file_exists($cachedServicePath))->toBeTrue()
            ->and((string) file_get_contents($cachedServicePath))->not->toContain('checkReturn')
        ;

        file_put_contents($helpersFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type Score positive-int
 */
function scoreHelper(): void
{
}
PHP);
        touch($helpersFile, time() + 10);
        clearstatcache(true, $helpersFile);

        expect(CacheManager::isCacheFresh($cachedServicePath))->toBeFalse();

        $secondWarm = CacheManager::warmUp();
        expect($secondWarm['cached'])->toBe(2)
            ->and((string) file_get_contents($cachedServicePath))->toContain('checkReturn')
        ;
    });

    test('invalidates multiple cached files across transitive Class::method alias imports (Types -> Provider::issue -> Consumers)', function () use (&$tempDir, &$cacheDir) {
        $ns = 'App\\CrossCacheTransitiveMethod_' . bin2hex(random_bytes(4));
        $typesFile = $tempDir . '/Types.php';
        $providerFile = $tempDir . '/Provider.php';
        $consumerAFile = $tempDir . '/ConsumerA.php';
        $consumerBFile = $tempDir . '/ConsumerB.php';

        file_put_contents($typesFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type Token string
 */
class Types
{
}
PHP);

        file_put_contents($providerFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class Provider
{
    /**
     * @phpstan-import-type Token from Types
     */
    public function issue(): void
    {
    }
}
PHP);

        file_put_contents($consumerAFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-import-type Token from Provider::issue
 */
class ConsumerA
{
    /**
     * @return Token
     */
    private function token(): string
    {
        return '';
    }
}
PHP);

        file_put_contents($consumerBFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-import-type Token from Provider::issue
 */
class ConsumerB
{
    /**
     * @return Token
     */
    private function token(): string
    {
        return '';
    }
}
PHP);

        Config::set([
            'cache' => true,
            'cache_dir' => $cacheDir,
            'cache_check_mtime' => true,
            'include' => [$tempDir . '/**'],
            'exclude' => ['vendor/**'],
        ]);
        StreamWrapper::register();

        $cachedA = CacheManager::getCachedFilePath($consumerAFile);
        $cachedB = CacheManager::getCachedFilePath($consumerBFile);

        $firstWarm = CacheManager::warmUp();
        expect($firstWarm['cached'])->toBe(4)
            ->and((string) file_get_contents($cachedA))->not->toContain('checkReturn')
            ->and((string) file_get_contents($cachedB))->not->toContain('checkReturn')
        ;

        $unchangedWarm = CacheManager::warmUp();
        expect($unchangedWarm['skipped'])->toBe(4)
            ->and($unchangedWarm['cached'])->toBe(0)
        ;

        file_put_contents($typesFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

/**
 * @phpstan-type Token non-empty-string
 */
class Types
{
}
PHP);
        touch($typesFile, time() + 10);
        clearstatcache(true, $typesFile);

        expect(CacheManager::isCacheFresh($cachedA))->toBeFalse()
            ->and(CacheManager::isCacheFresh($cachedB))->toBeFalse()
        ;

        $reWarm = CacheManager::warmUp();
        expect((string) file_get_contents($cachedA))->toContain('checkReturn')
            ->and((string) file_get_contents($cachedB))->toContain('checkReturn')
            ->and($reWarm['cached'])->toBeGreaterThanOrEqual(3)
        ;
    });
});
