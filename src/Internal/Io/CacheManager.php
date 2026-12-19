<?php

declare(strict_types=1);

namespace TypePHP\Internal\Io;

use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\FileFilter;
use TypePHP\Internal\Util\StubManager;

/**
 * @internal
 */
final class CacheManager
{
    /**
     * Cache version prefix string. Bump this whenever AST printer/transformation rules change.
     */
    public const VERSION_PREFIX = 'v0.16.1_';

    /**
     * Config keys that only steer runtime behaviour and never change the transformed source.
     * Every other key is part of the cache key, so new options invalidate the cache by default.
     */
    private const RUNTIME_ONLY_CONFIG_KEYS = [
        'enabled' => true,
        'auto_boot' => true,
        'report_file' => true,
        'fail_on_report' => true,
        'fail_on_zero_files' => true,
        'redact_values' => true,
        'cache' => true,
        'cache_dir' => true,
        'cache_check_mtime' => true,
        'lang' => true,
    ];

    /**
     * Cached absolute cache directory path.
     */
    private static ?string $resolvedCacheDir = null;

    /**
     * Memoized verification state of the cache directory.
     */
    private static ?bool $secureDirVerified = null;

    /**
     * In-memory cache for resolved cache keys: [$resolvedPath] => string
     *
     * @var array<string, string>
     */
    private static array $cacheKeyMap = [];

    /**
     * Memoized fingerprint of everything besides the source file that shapes the transformed output.
     */
    private static ?string $transformFingerprint = null;

    /**
     * Stack of active file dependency sets being collected during transformSource() calls.
     *
     * @var list<array{targetFile: string, deps: array<string, true>}>
     */
    private static array $activeDependencyStack = [];

    /**
     * Map of normalized source file path -> list of normalized dependency file paths from the most recent transformSource().
     *
     * @var array<string, list<string>>
     */
    private static array $lastFileDependencies = [];

    public static function reset(): void
    {
        self::$resolvedCacheDir = null;
        self::$secureDirVerified = null;
        self::$cacheKeyMap = [];
        self::$transformFingerprint = null;
        self::$activeDependencyStack = [];
        self::$lastFileDependencies = [];
    }

    public static function invalidateCacheKey(string $path): void
    {
        if ($path === '') {
            return;
        }

        unset(self::$cacheKeyMap[$path], self::$cacheKeyMap[$path . "\0p1"]);
        $norm = str_replace('\\', '/', $path);
        unset(self::$cacheKeyMap[$norm], self::$cacheKeyMap[$norm . "\0p1"]);
    }

    public static function beginDependencyTracking(string $targetFile): void
    {
        if ($targetFile === '') {
            return;
        }

        $real = @realpath($targetFile);
        $norm = str_replace('\\', '/', $real !== false ? $real : $targetFile);
        self::$activeDependencyStack[] = [
            'targetFile' => $norm,
            'deps' => [],
        ];
    }

    public static function recordDependency(string $dependencyFile): void
    {
        if (self::$activeDependencyStack === [] || $dependencyFile === '') {
            return;
        }

        $real = @realpath($dependencyFile);
        $norm = str_replace('\\', '/', $real !== false ? $real : $dependencyFile);
        $topIdx = \count(self::$activeDependencyStack) - 1;

        if ($norm !== self::$activeDependencyStack[$topIdx]['targetFile']) {
            self::$activeDependencyStack[$topIdx]['deps'][$norm] = true;
        }
    }

    public static function endDependencyTracking(string $targetFile): void
    {
        if ($targetFile === '' || self::$activeDependencyStack === []) {
            return;
        }

        $frame = array_pop(self::$activeDependencyStack);
        if ($frame !== null) {
            self::$lastFileDependencies[$frame['targetFile']] = array_keys($frame['deps']);
        }
    }

    /**
     * Checks whether a cached transformed file exists and all of its recorded cross-file dependencies
     * still have matching modification times on disk.
     */
    public static function isCacheFresh(string $cachedFile): bool
    {
        if (! file_exists($cachedFile) || is_link($cachedFile)) {
            return false;
        }

        if (! Config::isCacheCheckMtimeEnabled()) {
            return true;
        }

        $depsFile = $cachedFile . '.deps';
        if (! file_exists($depsFile)) {
            return true;
        }

        if (is_link($depsFile)) {
            return false;
        }

        $raw = @file_get_contents($depsFile);
        if ($raw === false) {
            return false;
        }

        /** @var array<string, int>|null $deps */
        $deps = json_decode($raw, true);
        if (! \is_array($deps)) {
            return false;
        }

        foreach ($deps as $depFile => $expectedMtime) {
            if (! \is_string($depFile) || ! \is_int($expectedMtime)) {
                return false;
            }

            StreamWrapper::invalidateStatCache($depFile);
            clearstatcache(true, $depFile);
            $actualMtime = @filemtime($depFile);
            if ($actualMtime === false || $actualMtime !== $expectedMtime) {
                self::invalidateCacheKey($depFile);

                return false;
            }
        }

        return true;
    }

    /**
     * Returns the absolute path to the cache directory, isolating by system user if using temp dir.
     */
    public static function getCacheDir(): string
    {
        if (self::$resolvedCacheDir !== null) {
            return self::$resolvedCacheDir;
        }

        $config = Config::get();
        $dir = $config['cache_dir'] ?? null;

        if (\is_string($dir) && $dir !== '') {
            return self::$resolvedCacheDir = $dir;
        }

        $username = getenv('USERNAME');
        $userEnv = getenv('USER');

        if (\function_exists('posix_geteuid')) {
            $user = (string) posix_geteuid();
        } elseif (\is_string($username) && $username !== '') {
            $user = $username;
        } elseif (\is_string($userEnv) && $userEnv !== '') {
            $user = $userEnv;
        } else {
            $user = (string) getmyuid();
        }

        $userHash = hash('xxh128', 'typephp_' . $user);

        return self::$resolvedCacheDir = sys_get_temp_dir() . '/typephp-cache-' . $userHash;
    }

    /**
     * Generates a unique cache key for a given file path based on its mtime, version prefix,
     * phase mode, and the configuration the transformation depends on.
     */
    public static function getCacheKey(string $resolvedPath, bool $instrumentPhase2 = true): string
    {
        $normalizedPath = str_replace('\\', '/', $resolvedPath);
        $mapKey = $instrumentPhase2 ? $normalizedPath : ($normalizedPath . "\0p1");
        if (isset(self::$cacheKeyMap[$mapKey])) {
            return self::$cacheKeyMap[$mapKey];
        }

        $phaseSuffix = $instrumentPhase2 ? '' : ':phase1';

        if (Config::isCacheCheckMtimeEnabled()) {
            $mtime = @filemtime($normalizedPath);
            $mtimeStr = $mtime !== false ? (string) $mtime : '0';

            return self::$cacheKeyMap[$mapKey] = hash('xxh128', self::VERSION_PREFIX . self::getTransformFingerprint() . $phaseSuffix . $normalizedPath . $mtimeStr);
        }

        return self::$cacheKeyMap[$mapKey] = hash('xxh128', self::VERSION_PREFIX . self::getTransformFingerprint() . $phaseSuffix . $normalizedPath);
    }

    /**
     * Hashes the transform-relevant configuration and stub files, so a cached file is never reused
     * after a setting that changes the injected checks (ignore tags, inline vars, stubs, ...) was edited.
     */
    private static function getTransformFingerprint(): string
    {
        if (self::$transformFingerprint !== null) {
            return self::$transformFingerprint;
        }

        $config = array_diff_key(Config::get(), self::RUNTIME_ONLY_CONFIG_KEYS);
        // Normalized via effective getters below so env overrides are reflected
        // and config-vs-env toggles share the same cache key.
        unset($config['on_violation'], $config['eliminate_statically_proven_checks']);
        ksort($config);

        return self::$transformFingerprint = hash(
            'xxh128',
            var_export($config, true)
                . (Config::isEliminateStaticallyProvenChecksEnabled() ? '1' : '0')
                // FunctionContractInjector::collectTrustedParamTypes() only trusts params in 'throw' mode.
                . (Config::getOnViolation() === 'throw' ? '1' : '0')
                . StreamWrapper::getPreprocessorFingerprint()
                . (Config::isCacheCheckMtimeEnabled() ? StubManager::getFilesFingerprint() : '')
        );
    }

    /**
     * Returns the full absolute disk path to the cached transformed PHP file.
     */
    public static function getCachedFilePath(string $resolvedPath, bool $instrumentPhase2 = true): string
    {
        return self::getCacheDir() . '/' . self::getCacheKey($resolvedPath, $instrumentPhase2) . '.php';
    }

    /**
     * Ensures the cache directory exists securely.
     * Enforces strict UID/0700 checks on system temp dirs, while allowing
     * standard application permissions on custom user-configured directories.
     */
    public static function ensureSecureCacheDir(): bool
    {
        if (self::$secureDirVerified !== null) {
            return self::$secureDirVerified;
        }

        $cacheDir = self::getCacheDir();

        if (is_link($cacheDir)) {
            return self::$secureDirVerified = false;
        }

        $config = Config::get();
        $isCustomDir = \is_string($config['cache_dir'] ?? null) && $config['cache_dir'] !== '';

        if (! is_dir($cacheDir)) {
            $mode = $isCustomDir ? 0775 : 0700;
            if (! @mkdir($cacheDir, $mode, recursive: true) && ! is_dir($cacheDir)) {
                return self::$secureDirVerified = false;
            }
            if (! $isCustomDir) {
                @chmod($cacheDir, 0700);
            }
        }

        if (! $isCustomDir && \function_exists('posix_geteuid')) {
            $owner = @fileowner($cacheDir);
            if ($owner !== false && $owner !== posix_geteuid()) {
                return self::$secureDirVerified = false;
            }
        }

        return self::$secureDirVerified = is_writable($cacheDir);
    }

    /**
     * Safely writes cached content atomically to avoid corruption or partial reads.
     */
    public static function writeCachedFileSafely(string $cachedFile, string $transformed, ?string $sourceFile = null): bool
    {
        if (! self::ensureSecureCacheDir()) {
            return false;
        }

        $config = Config::get();
        $isCustomDir = \is_string($config['cache_dir'] ?? null) && $config['cache_dir'] !== '';

        $cacheDir = \dirname($cachedFile);
        $tmpFile = $cacheDir . '/.tmp_' . bin2hex(random_bytes(8));

        if (@file_put_contents($tmpFile, $transformed) === false) {
            return false;
        }

        @chmod($tmpFile, $isCustomDir ? 0664 : 0600);

        if (! @rename($tmpFile, $cachedFile)) {
            @unlink($tmpFile);

            return false;
        }

        if ($sourceFile !== null && $sourceFile !== '') {
            $realSource = @realpath($sourceFile);
            $normSource = str_replace('\\', '/', $realSource !== false ? $realSource : $sourceFile);
            $deps = self::$lastFileDependencies[$normSource] ?? [];
            $depsFile = $cachedFile . '.deps';

            if ($deps !== []) {
                $depMtimes = [];
                foreach ($deps as $depPath) {
                    $mt = @filemtime($depPath);
                    if ($mt !== false) {
                        $depMtimes[$depPath] = $mt;
                    }
                }

                if ($depMtimes !== []) {
                    $tmpDeps = $cacheDir . '/.tmp_' . bin2hex(random_bytes(8)) . '.deps';
                    $encoded = json_encode($depMtimes, JSON_UNESCAPED_SLASHES);
                    if ($encoded !== false && @file_put_contents($tmpDeps, $encoded) !== false) {
                        @chmod($tmpDeps, $isCustomDir ? 0664 : 0600);
                        if (! @rename($tmpDeps, $depsFile)) {
                            @unlink($tmpDeps);
                        }
                    }
                }
            } elseif (file_exists($depsFile)) {
                @unlink($depsFile);
            }
        }

        return true;
    }

    /**
     * Clears all cached transformed files from the cache directory.
     */
    public static function clear(): int
    {
        $config = Config::get();
        $customDir = $config['cache_dir'] ?? null;

        $dirsToClear = [];

        if (\is_string($customDir) && $customDir !== '') {
            if (is_dir($customDir) && ! is_link($customDir)) {
                $dirsToClear[] = $customDir;
            }
        } else {
            $tempBase = sys_get_temp_dir();
            $matchedDirs = glob($tempBase . '/typephp-cache-*');

            if ($matchedDirs !== false) {
                foreach ($matchedDirs as $d) {
                    if (is_dir($d) && ! is_link($d)) {
                        if (\function_exists('posix_geteuid')) {
                            $owner = @fileowner($d);
                            if ($owner !== false && $owner !== posix_geteuid()) {
                                continue;
                            }
                        }
                        $dirsToClear[] = $d;
                    }
                }
            }
        }

        $count = 0;
        foreach ($dirsToClear as $dir) {
            $files = glob($dir . '/*.php');
            if ($files !== false) {
                foreach ($files as $file) {
                    if (is_file($file) && ! is_link($file)) {
                        @unlink($file);
                        $count++;
                    }
                }
            }

            $depFiles = glob($dir . '/*.php.deps');
            if ($depFiles !== false) {
                foreach ($depFiles as $dFile) {
                    if (is_file($dFile) && ! is_link($dFile)) {
                        @unlink($dFile);
                    }
                }
            }

            $tmpFiles = glob($dir . '/.tmp_*');
            if ($tmpFiles !== false) {
                foreach ($tmpFiles as $tFile) {
                    if (is_file($tFile) && ! is_link($tFile)) {
                        @unlink($tFile);
                    }
                }
            }
        }

        return $count;
    }

    /**
     * Recursively scans and pre-transforms all PHP files matching configured include patterns.
     *
     * @param (callable(string $status, string $file, int $current, int $total): void)|null $progressCallback
     *
     * @return array{total: int, cached: int, skipped: int}
     */
    public static function warmUp(?callable $progressCallback = null): array
    {
        $config = Config::get();
        if (! (bool) ($config['enabled'] ?? true)) {
            return ['total' => 0, 'cached' => 0, 'skipped' => 0];
        }

        if (Config::isCacheCheckMtimeEnabled()) {
            self::$cacheKeyMap = [];
            StreamWrapper::invalidateStatCache();
        }

        $baseDir = Config::getProjectRoot();

        $files = self::findFilesToWarm($baseDir);
        $total = \count($files);
        $cached = 0;
        $skipped = 0;

        foreach ($files as $idx => $file) {
            $cachedFile = self::getCachedFilePath($file);

            if (! self::isCacheFresh($cachedFile)) {
                $source = file_get_contents($file);
                if ($source !== false) {
                    $transformed = StreamWrapper::transformSource($source, $file);
                    if (self::writeCachedFileSafely($cachedFile, $transformed, $file)) {
                        $cached++;
                    }
                    if ($progressCallback !== null) {
                        $progressCallback('cached', $file, $idx + 1, $total);
                    }
                }
            } else {
                $skipped++;
                if ($progressCallback !== null) {
                    $progressCallback('skipped', $file, $idx + 1, $total);
                }
            }
        }

        return [
            'total' => $total,
            'cached' => $cached,
            'skipped' => $skipped,
        ];
    }

    /**
     * Scans base directory (plus any external absolute include roots) for non-excluded .php files.
     *
     * @return array<int, string>
     */
    private static function findFilesToWarm(string $baseDir): array
    {
        $rootsToScan = [];
        if ($baseDir !== '' && is_dir($baseDir)) {
            $rootsToScan[] = str_replace('\\', '/', $baseDir);
        }

        $config = Config::get();
        $includes = \is_array($config['include'] ?? null) ? $config['include'] : [];
        foreach ($includes as $inc) {
            if (! \is_string($inc) || $inc === '') {
                continue;
            }
            $normInc = str_replace('\\', '/', trim($inc));
            $isAbs = str_starts_with($normInc, '/') || (bool) preg_match('#^[a-zA-Z]:/#', $normInc);
            if (! $isAbs) {
                continue;
            }

            $prefix = str_contains($normInc, '*')
                ? rtrim(explode('*', $normInc, 2)[0], '/')
                : $normInc;

            if ($prefix !== '' && (is_dir($prefix) || is_file($prefix))) {
                $rootsToScan[] = $prefix;
            }
        }

        if ($rootsToScan === []) {
            return [];
        }

        $files = [];
        $seen = [];
        $allowedExtensions = ['php', ...StreamWrapper::getPreprocessorExtensions()];

        foreach (array_unique($rootsToScan) as $root) {
            $rootExt = strtolower(pathinfo($root, PATHINFO_EXTENSION));
            if (is_file($root) && \in_array($rootExt, $allowedExtensions, true)) {
                $realPath = realpath($root);
                if ($realPath !== false) {
                    $path = str_replace('\\', '/', $realPath);
                    if (! isset($seen[$path]) && ! FileFilter::isFileExcluded($path)) {
                        $seen[$path] = true;
                        $files[] = $path;
                    }
                }

                continue;
            }

            if (! is_dir($root)) {
                continue;
            }

            try {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS)
                );

                foreach ($iterator as $fileInfo) {
                    if ($fileInfo instanceof \SplFileInfo && $fileInfo->isFile() && \in_array(strtolower($fileInfo->getExtension()), $allowedExtensions, true)) {
                        $realPath = $fileInfo->getRealPath();
                        if ($realPath !== false) {
                            $path = str_replace('\\', '/', $realPath);
                            if (! isset($seen[$path]) && ! FileFilter::isFileExcluded($path)) {
                                $seen[$path] = true;
                                $files[] = $path;
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        return $files;
    }
}
