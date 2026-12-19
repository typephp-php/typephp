<?php

declare(strict_types=1);

use TypePHP\Internal\Io\CacheManager;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

function ppCacheCreateTempDir(): string
{
    $dir = sys_get_temp_dir() . '/typephp-pp-cache-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function ppCacheRemoveDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (! ($item instanceof SplFileInfo)) {
            continue;
        }
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

beforeEach(function () {
    Config::reset();
});

afterEach(function () {
    TypePHP::unregisterPreprocessor('tphp');
    Config::reset();
});

describe('Preprocessor Cache Version Fingerprinting', function () {
    test('invalidates disk transform cache when preprocessor version changes without source mtime change', function () {
        $tmpDir = ppCacheCreateTempDir();
        $cacheDir = $tmpDir . '/cache';
        $scriptFile = $tmpDir . '/probe.tphp';

        try {
            mkdir($cacheDir, 0777, true);
            file_put_contents($scriptFile, "<?php\nreturn 'raw';\n");

            Config::set([
                'include' => [$tmpDir . '/**'],
                'cache' => true,
                'cache_dir' => $cacheDir,
                'cache_check_mtime' => true,
            ]);

            TypePHP::registerPreprocessor('tphp', static fn (string $src, string $file): string => "<?php\nreturn 'v1';\n", '1.0.0');
            TypePHP::boot();

            $keyV1 = CacheManager::getCacheKey($scriptFile);
            $cachedV1 = CacheManager::getCachedFilePath($scriptFile);
            $firstResult = require $scriptFile;

            expect($firstResult)->toBe('v1')
                ->and(is_file($cachedV1))->toBeTrue()
            ;

            // Simulate upgrading the preprocessor without wiping cache_dir or touching probe.tphp
            TypePHP::registerPreprocessor('tphp', static fn (string $src, string $file): string => "<?php\nreturn 'v2';\n", '2.0.0');

            $keyV2 = CacheManager::getCacheKey($scriptFile);
            $cachedV2 = CacheManager::getCachedFilePath($scriptFile);
            $secondResult = require $scriptFile;

            expect($keyV2)->not()->toBe($keyV1)
                ->and($cachedV2)->not()->toBe($cachedV1)
                ->and($secondResult)->toBe('v2')
            ;
        } finally {
            ppCacheRemoveDir($tmpDir);
        }
    });

    test('reuses disk cache when preprocessor version is unchanged', function () {
        $tmpDir = ppCacheCreateTempDir();
        $cacheDir = $tmpDir . '/cache';
        $scriptFile = $tmpDir . '/stable.tphp';

        try {
            mkdir($cacheDir, 0777, true);
            file_put_contents($scriptFile, "<?php\nreturn 'raw';\n");

            Config::set([
                'include' => [$tmpDir . '/**'],
                'cache' => true,
                'cache_dir' => $cacheDir,
                'cache_check_mtime' => true,
            ]);

            $runs = 0;
            $preprocessor = static function (string $src, string $file) use (&$runs): string {
                $runs++;

                return "<?php\nreturn 'v1';\n";
            };

            TypePHP::registerPreprocessor('tphp', $preprocessor, '1.0.0');
            TypePHP::boot();

            $keyFirst = CacheManager::getCacheKey($scriptFile);
            expect(require $scriptFile)->toBe('v1')
                ->and($runs)->toBe(1)
            ;

            TypePHP::registerPreprocessor('tphp', $preprocessor, '1.0.0');

            $keySecond = CacheManager::getCacheKey($scriptFile);
            expect($keySecond)->toBe($keyFirst)
                ->and(require $scriptFile)->toBe('v1')
                ->and($runs)->toBe(1)
            ;
        } finally {
            ppCacheRemoveDir($tmpDir);
        }
    });

    test('invalidates cache key when transitioning from unversioned to versioned preprocessor', function () {
        $tmpDir = ppCacheCreateTempDir();
        $cacheDir = $tmpDir . '/cache';
        $scriptFile = $tmpDir . '/transition.tphp';

        try {
            mkdir($cacheDir, 0777, true);
            file_put_contents($scriptFile, "<?php\nreturn 'raw';\n");

            Config::set([
                'include' => [$tmpDir . '/**'],
                'cache' => true,
                'cache_dir' => $cacheDir,
                'cache_check_mtime' => true,
            ]);

            TypePHP::registerPreprocessor('tphp', static fn (string $src, string $file): string => "<?php\nreturn 'unversioned';\n");
            TypePHP::boot();

            $unversionedKey = CacheManager::getCacheKey($scriptFile);
            expect(require $scriptFile)->toBe('unversioned');

            TypePHP::registerPreprocessor('tphp', static fn (string $src, string $file): string => "<?php\nreturn 'versioned';\n", '1.0.0');

            $versionedKey = CacheManager::getCacheKey($scriptFile);
            expect($versionedKey)->not()->toBe($unversionedKey)
                ->and(require $scriptFile)->toBe('versioned')
            ;
        } finally {
            ppCacheRemoveDir($tmpDir);
        }
    });
});
