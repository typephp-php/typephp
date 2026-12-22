<?php

declare(strict_types=1);

namespace TypePHP\Internal\Io;

require_once __DIR__ . '/../Util/PathMatcher.php';

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use TypePHP\Internal\Ast\ContractVisitor;
use TypePHP\Internal\Ast\TypePHPPrinter;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\FileFilter;
use TypePHP\Internal\Util\IgnoreManager;
use TypePHP\Internal\Util\PathMatcher;

/**
 * Intercepts PHP 'file://' protocol operations to perform on-the-fly AST transformations
 * on included application source files while bypassing non-application paths and read-only inspections.
 *
 * @internal
 */
final class StreamWrapper implements StreamWrapperInterface
{
    /**
     * Bitmask constant passed by PHP's Zend Engine when a stream is opened by include or require.
     */
    public const STREAM_OPEN_FOR_INCLUDE = 128;

    /**
     * PHP built-ins that open files via Zend's scanner with STREAM_OPEN_FOR_INCLUDE
     * even though they only inspect/highlight source code rather than executing it.
     */
    private const SOURCE_INSPECTION_FUNCTIONS = [
        'highlight_file' => true,
        'show_source' => true,
        'php_strip_whitespace' => true,
    ];

    /**
     * Context resource provided by PHP stream subsystem.
     *
     * @var resource|null
     */
    public $context;

    /**
     * @var resource|null
     */
    private $handle = null;

    /**
     * @var resource|null
     */
    private $dirHandle = null;

    private bool $eof = false;

    private ?string $openedRawPath = null;

    private ?string $openedNormalizedPath = null;

    private ?string $openedResolvedPath = null;

    private bool $wasWritten = false;

    private static bool $isRegistered = false;

    private static bool $cacheEnabled = true;

    /**
     * Reusable AST parser singleton.
     */
    private static ?Parser $parser = null;

    /**
     * Reusable AST printer singleton.
     */
    private static ?TypePHPPrinter $printer = null;

    /**
     * Reusable AST cloning visitor singleton.
     */
    private static ?CloningVisitor $cloningVisitor = null;

    /**
     * In-memory cache for positive url_stat results.
     *
     * @var array<string, array<int|string, int>>
     */
    private static array $statCache = [];

    /**
     * In-memory cache for static-path negative misses only (vendor directories).
     *
     * @var array<string, true>
     */
    private static array $staticNegativeStatCache = [];

    /**
     * In-memory cache for isApplicationFile path decisions.
     *
     * @var array<string, bool>
     */
    private static array $appFileDecisionCache = [];

    /**
     * In-memory fast-path cache for paths identified as non-transformable templates or caches.
     *
     * @var array<string, true>
     */
    private static array $bypassedPathCache = [];

    /**
     * In-memory cache for resolved positive realpath results: [$path] => string
     *
     * @var array<string, string>
     */
    private static array $realpathCache = [];

    /**
     * In-memory cache for verified cached files: [$path] => true
     *
     * @var array<string, true>
     */
    private static array $verifiedCachedFiles = [];

    /**
     * In-memory registry of unique application files instrumented during report mode.
     *
     * @var array<string, bool>
     */
    private static array $instrumentedFiles = [];

    /**
     * Whether telemetry tracking is explicitly forced (e.g. in tests).
     */
    private static bool $forceTelemetry = false;

    /**
     * Registered Phase 1 source preprocessors keyed by lowercase extension without leading dot (e.g. 'tphp').
     *
     * @var array<string, \Closure(string, string): string>
     */
    private static array $preprocessors = [];

    /**
     * Version strings keyed by preprocessor extension, folded into the transform cache fingerprint.
     *
     * @var array<string, string>
     */
    private static array $preprocessorVersions = [];

    /**
     * Registers a Phase 1 source preprocessor for a custom extension (e.g. 'tphp').
     *
     * @param callable(string, string): string $preprocessor
     */
    public static function registerPreprocessor(string $extension, callable $preprocessor, string $version = ''): void
    {
        $ext = ltrim(strtolower(trim($extension)), '.');
        if ($ext === '') {
            return;
        }

        self::$preprocessors[$ext] = \Closure::fromCallable($preprocessor);
        self::$preprocessorVersions[$ext] = $version;
        self::$appFileDecisionCache = [];
        self::$bypassedPathCache = [];
        self::$statCache = [];
        self::$verifiedCachedFiles = [];
        FileFilter::reset();
        CacheManager::reset();
    }

    /**
     * Unregisters a previously registered source preprocessor.
     */
    public static function unregisterPreprocessor(string $extension): void
    {
        $ext = ltrim(strtolower(trim($extension)), '.');
        if ($ext === '') {
            return;
        }

        unset(self::$preprocessors[$ext], self::$preprocessorVersions[$ext]);
        self::$appFileDecisionCache = [];
        self::$bypassedPathCache = [];
        self::$statCache = [];
        self::$verifiedCachedFiles = [];
        FileFilter::reset();
        CacheManager::reset();
    }

    /**
     * @return list<string>
     */
    public static function getPreprocessorExtensions(): array
    {
        return array_keys(self::$preprocessors);
    }

    /**
     * Deterministic "ext:version,..." fingerprint of registered preprocessors for cache invalidation.
     */
    public static function getPreprocessorFingerprint(): string
    {
        if (self::$preprocessors === []) {
            return '';
        }

        $exts = array_keys(self::$preprocessors);
        sort($exts);
        $parts = [];
        foreach ($exts as $ext) {
            $parts[] = $ext . ':' . (self::$preprocessorVersions[$ext] ?? '');
        }

        return implode(',', $parts);
    }

    public static function hasPreprocessorExtension(string $filePath): bool
    {
        return self::$preprocessors !== [] && self::getPreprocessorForFile($filePath) !== null;
    }

    public static function preprocessSource(string $source, string $filePath): string
    {
        if (self::$preprocessors === [] || $filePath === '') {
            return $source;
        }

        $preprocessor = self::getPreprocessorForFile($filePath);

        return $preprocessor !== null ? $preprocessor($source, $filePath) : $source;
    }

    /**
     * @return (\Closure(string, string): string)|null
     */
    private static function getPreprocessorForFile(string $filePath): ?\Closure
    {
        if (self::$preprocessors === []) {
            return null;
        }

        $dotPos = strrpos($filePath, '.');
        if ($dotPos === false) {
            return null;
        }

        $ext = strtolower(substr($filePath, $dotPos + 1));

        return self::$preprocessors[$ext] ?? null;
    }

    /**
     * Returns a shared singleton instance of the PHP-Parser parser.
     */
    public static function getParser(): Parser
    {
        return self::$parser ??= (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * Returns a shared singleton instance of the TypePHP format-preserving printer.
     */
    public static function getPrinter(): TypePHPPrinter
    {
        return self::$printer ??= new TypePHPPrinter();
    }

    /**
     * Returns a shared singleton instance of the AST CloningVisitor.
     */
    public static function getCloningVisitor(): CloningVisitor
    {
        return self::$cloningVisitor ??= new CloningVisitor();
    }

    /**
     * Resets all internal in-memory caches, path matchers, and instrumented file counters.
     */
    public static function reset(): void
    {
        self::$statCache = [];
        self::$staticNegativeStatCache = [];
        self::$appFileDecisionCache = [];
        self::$bypassedPathCache = [];
        self::$realpathCache = [];
        self::$verifiedCachedFiles = [];
        self::$instrumentedFiles = [];
        self::$forceTelemetry = false;
        PathMatcher::reset();
    }

    /**
     * Enables or disables explicit telemetry tracking.
     */
    public static function enableTelemetry(bool $enable = true): void
    {
        self::$forceTelemetry = $enable;
    }

    /**
     * Determines whether instrumented file paths should be recorded in memory.
     * Only active in report mode (or if explicitly forced in tests) to avoid overhead.
     */
    public static function shouldTrackTelemetry(): bool
    {
        return self::$forceTelemetry || Config::isReportMode();
    }

    /**
     * Returns the total number of unique application files instrumented in this process.
     */
    public static function getInstrumentedCount(): int
    {
        return \count(self::$instrumentedFiles);
    }

    /**
     * Returns the list of all application file paths instrumented in this process.
     *
     * @return list<string>
     */
    public static function getInstrumentedFiles(): array
    {
        return array_keys(self::$instrumentedFiles);
    }

    /**
     * Manually records an instrumented file path (e.g. when consolidating worker shards).
     */
    public static function recordInstrumentedFile(string $filePath): void
    {
        if ($filePath === '') {
            return;
        }

        $normalized = str_replace('\\', '/', $filePath);
        self::$instrumentedFiles[$normalized] = true;
    }

    /**
     * Registers the stream wrapper for the native 'file://' protocol.
     *
     * @param array<string, mixed> $config
     */
    public static function register(array $config = []): void
    {
        $resolvedConfig = array_replace_recursive(Config::get(), $config);

        self::$cacheEnabled = (bool) ($resolvedConfig['cache'] ?? true);

        if (! self::$isRegistered) {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
            self::$isRegistered = true;
        }
    }

    /**
     * Returns whether the stream wrapper is currently registered.
     */
    public static function isRegistered(): bool
    {
        return self::$isRegistered;
    }

    /**
     * Restores PHP's native 'file://' stream wrapper handler.
     */
    public static function unregister(): void
    {
        if (self::$isRegistered) {
            @stream_wrapper_restore('file');
            self::$isRegistered = false;
        }
    }

    /**
     * Transforms PHP source code by parsing AST, extracting metadata, applying ContractVisitor,
     * and formatting output while preserving exact line numbers to prevent line-drift in debug stack traces.
     */
    public static function transformSource(string $source, string $filePath = ''): string
    {
        CacheManager::beginDependencyTracking($filePath);

        try {
            if ($filePath !== '' && self::$preprocessors !== []) {
                $source = self::preprocessSource($source, $filePath);
            }

            if (str_contains($source, '@typephp-ignore-file') || str_contains($source, '@typephp-disable-file')) {
                if ($filePath !== '') {
                    IgnoreManager::registerIgnoredFile($filePath);
                }

                if (Config::isRespectIgnoreTagsEnabled()) {
                    return $source;
                }
            }

            $originalLineCount = substr_count($source, "\n");

            $parser = self::getParser();

            try {
                $oldStmts = $parser->parse($source);
                if ($oldStmts === null) {
                    return $source;
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore

                return $source;
            }

            self::extractAndSeedFileMetadata($oldStmts, $filePath);

            $oldTokens = $parser->getTokens();

            $traverser1 = new NodeTraverser();
            $traverser1->addVisitor(self::getCloningVisitor());

            /** @var array<\PhpParser\Node\Stmt> $nodesToTraverse */
            $nodesToTraverse = $oldStmts;
            $newStmts = $traverser1->traverse($nodesToTraverse);

            $traverser2 = new NodeTraverser();
            $traverser2->addVisitor(new ContractVisitor($filePath));
            $newStmts = $traverser2->traverse($newStmts);

            $printer = self::getPrinter();
            $transformed = $printer->printFormatPreserving($newStmts, $oldStmts, $oldTokens);

            $transformedLineCount = substr_count($transformed, "\n");
            $drift = $transformedLineCount - $originalLineCount;

            if ($drift < 0) {
                $nl = str_contains($transformed, "\r\n") ? "\r\n" : "\n";
                $transformed .= str_repeat($nl, abs($drift));
            }

            return $transformed;
        } finally {
            CacheManager::endDependencyTracking($filePath);
        }
    }

    /**
     * Opens a file stream using a multi-stage validation pipeline:
     * 1. Rejects non-include operations, non-read modes, and non-PHP files directly.
     * 2. Runs high-speed string prefix pre-filtering to bypass excluded vendor, cache, and storage paths.
     * 3. Executes a single unregister/register block for application files to load cached or memory-transformed bytecode.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $isInclude = ($options & self::STREAM_OPEN_FOR_INCLUDE) !== 0;

        if (! $isInclude || ($mode !== 'r' && $mode !== 'rb' && $mode !== 'rt')) {
            return $this->openDirectHandle($path, $mode, $options, $openedPath);
        }

        $useIncludePath = ($options & STREAM_USE_PATH) !== 0;

        if (! $useIncludePath && isset(self::$bypassedPathCache[$path])) {
            return $this->openDirectHandle($path, $mode, $options, $openedPath);
        }

        $isPhp = str_ends_with($path, '.php') || str_ends_with(strtolower($path), '.php');
        $hasPreprocessor = self::$preprocessors !== [] && self::hasPreprocessorExtension($path);

        if (! $isPhp && ! $hasPreprocessor) {
            return $this->openDirectHandle($path, $mode, $options, $openedPath);
        }

        $isTypePhpEnabled = Config::isEnabled();
        if (! $isTypePhpEnabled && ! $hasPreprocessor) {
            return $this->openDirectHandle($path, $mode, $options, $openedPath);
        }

        if (
            str_ends_with($path, '.view.php')
            || str_ends_with($path, '.blade.php')
            || str_ends_with($path, '.html.php')
            || str_ends_with($path, '.phtml')
            || str_contains($path, '/.tempest/')
            || str_contains($path, '/cache/views/')
            || str_contains($path, '/framework/views/')
        ) {
            if (! $useIncludePath) {
                self::$bypassedPathCache[$path] = true;
            }

            return $this->openDirectHandle($path, $mode, $options, $openedPath);
        }

        $normalizedRaw = str_replace('\\', '/', $path);
        $mayBeIncluded = PathMatcher::mayPathBeIncluded($normalizedRaw);
        if (! $mayBeIncluded && ! $hasPreprocessor) {
            return $this->openDirectHandle($path, $mode, $options, $openedPath);
        }

        if (self::isSourceInspectionCall()) {
            return $this->openDirectHandle($path, $mode, $options, $openedPath);
        }

        $wasRegistered = self::$isRegistered;
        $missingTarget = null;
        $missingReason = 'No such file or directory';
        $success = false;
        self::unregister();

        try {
            if (! $useIncludePath && isset(self::$realpathCache[$path])) {
                $resolvedPath = self::$realpathCache[$path];
            } else {
                $resolvedPath = self::silent(static function () use ($path, $useIncludePath): string|false {
                    $real = realpath($path);
                    if ($real !== false) {
                        return $real;
                    }

                    if ($useIncludePath) {
                        $resolved = stream_resolve_include_path($path);
                        if ($resolved !== false) {
                            $realResolved = realpath($resolved);

                            return $realResolved !== false ? $realResolved : $resolved;
                        }
                    }

                    return false;
                });
                if (! $useIncludePath && $resolvedPath !== false) {
                    self::$realpathCache[$path] = $resolvedPath;
                }
            }

            $isAppFile = $resolvedPath !== false && $mayBeIncluded && self::isApplicationFile($path, $resolvedPath);

            if ($resolvedPath === false || (! $isAppFile && ! $hasPreprocessor)) {
                if (! $useIncludePath && $resolvedPath !== false && ! $hasPreprocessor) {
                    self::$bypassedPathCache[$path] = true;
                }

                $target = ($resolvedPath !== false) ? $resolvedPath : $path;
                $fopenError = null;
                set_error_handler(static function (int $errno, string $errstr) use (&$fopenError): bool {
                    $fopenError = $errstr;

                    return true;
                });

                try {
                    /** @var resource|false $handle */
                    $handle = ($this->context !== null)
                        ? fopen($target, $mode, $useIncludePath, $this->context)
                        : fopen($target, $mode, $useIncludePath);
                } finally {
                    restore_error_handler();
                }

                $this->handle = $handle !== false ? $handle : null;
                $this->eof = false;
                if ($this->handle !== null) {
                    if ($resolvedPath !== false) {
                        $openedPath = $resolvedPath;
                    } else {
                        $meta = stream_get_meta_data($this->handle);
                        if (isset($meta['uri']) && $meta['uri'] !== '') {
                            $openedPath = $meta['uri'];
                        }
                    }
                    $success = true;
                } else {
                    $missingTarget = $target;
                    $missingReason = self::extractFopenFailureReason($fopenError);
                }
            } else {
                $instrumentPhase2 = $isAppFile && $isTypePhpEnabled;
                $success = self::$cacheEnabled
                    ? $this->openCachedStream($resolvedPath, $mode, $instrumentPhase2)
                    : $this->openMemoryStream($resolvedPath, $instrumentPhase2);

                if ($success) {
                    $openedPath = $resolvedPath;
                    if ($instrumentPhase2 && self::shouldTrackTelemetry()) {
                        self::$instrumentedFiles[$resolvedPath] = true;
                    }
                }
            }
        } finally {
            if ($wasRegistered) {
                self::register();
            }
        }

        if ($missingTarget !== null && ! self::isPharCall()) {
            trigger_error("include({$missingTarget}): Failed to open stream: {$missingReason}", E_USER_WARNING);
        }

        return $success;
    }

    /**
     * Determines whether the current open was triggered by a non-executing PHP source-inspection built-in.
     */
    private static function isSourceInspectionCall(): bool
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        if (! isset($trace[2]) || isset($trace[2]['class'])) {
            return false;
        }

        return isset(self::SOURCE_INSPECTION_FUNCTIONS[$trace[2]['function']]);
    }

    /**
     * Determines whether the stream is being probed by Phar or PharData internal archive routines.
     */
    private static function isPharCall(): bool
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);

        for ($i = 1; $i < \count($trace); $i++) {
            $class = $trace[$i]['class'] ?? '';
            if ($class === 'PharData' || $class === 'Phar') {
                return true;
            }
        }

        return false;
    }

    /**
     * Opens an underlying filesystem handle directly with error reporting options and context support.
     */
    private function openDirectHandle(string $targetFile, string $mode, int $options, ?string &$openedPath = null): bool
    {
        $isInclude = ($options & self::STREAM_OPEN_FOR_INCLUDE) !== 0;
        $useIncludePath = ($options & STREAM_USE_PATH) !== 0;
        $isWriteMode = strpbrk($mode, 'waxc+') !== false;

        $wasRegistered = self::$isRegistered;
        self::unregister();

        $fopenError = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$fopenError): bool {
            $fopenError = $errstr;

            return true;
        });

        try {
            /** @var resource|false $handle */
            $handle = ($this->context !== null)
                ? fopen($targetFile, $mode, $useIncludePath, $this->context)
                : fopen($targetFile, $mode, $useIncludePath);
            $this->handle = $handle !== false ? $handle : null;
            $this->eof = false;

            if ($this->handle !== null) {
                if ($useIncludePath || $isInclude) {
                    $meta = stream_get_meta_data($this->handle);
                    if (isset($meta['uri']) && $meta['uri'] !== '') {
                        $openedPath = $meta['uri'];
                    }
                }

                if ($isWriteMode) {
                    $this->openedRawPath = $targetFile;
                    $this->openedNormalizedPath = str_replace('\\', '/', $targetFile);
                    $resolvedWrite = self::silent(static fn () => realpath($targetFile));
                    $this->openedResolvedPath = ($resolvedWrite !== false && $resolvedWrite !== $targetFile) ? $resolvedWrite : null;
                    $this->wasWritten = true;
                    $this->invalidateOpenedWritePaths();
                }
            }
        } finally {
            restore_error_handler();
            if ($wasRegistered) {
                self::register();
            }
        }

        if ($this->handle === null && ! self::isPharCall()) {
            $action = $isInclude ? 'include' : 'fopen';
            $reason = self::extractFopenFailureReason($fopenError);
            trigger_error("{$action}({$targetFile}): Failed to open stream: {$reason}", E_USER_WARNING);
        }

        return $this->handle !== null;
    }

    /**
     * Extracts the OS/stream failure reason from a native `fopen()` warning message.
     */
    private static function extractFopenFailureReason(?string $fopenError): string
    {
        if ($fopenError !== null && str_contains($fopenError, ': ')) {
            $pos = strrpos($fopenError, ': ');
            if ($pos !== false) {
                return substr($fopenError, $pos + 2);
            }
        }

        return 'No such file or directory';
    }

    public function stream_read(int $count): string
    {
        if ($this->handle === null || $count <= 0) {
            return '';
        }

        $res = fread($this->handle, $count);

        if ($res === false || $res === '') {
            if (feof($this->handle)) {
                $this->eof = true;
            }

            return '';
        }

        return $res;
    }

    public function stream_write(string $data): int
    {
        if ($this->handle === null) {
            return 0;
        }

        $res = fwrite($this->handle, $data);

        if ($res !== false && $this->openedRawPath !== null) {
            $this->wasWritten = true;
            $this->invalidateOpenedWritePaths();
        }

        return $res !== false ? $res : 0;
    }

    public function stream_lock(int $operation): bool
    {
        if ($this->handle === null) {
            return false;
        }

        if ($operation < 1 || $operation > 15) {
            return true;
        }

        // @phpstan-ignore argument.type
        return @flock($this->handle, $operation);
    }

    public function stream_tell(): int
    {
        if ($this->handle === null) {
            return 0;
        }

        $res = ftell($this->handle);

        return $res !== false ? $res : 0;
    }

    public function stream_flush(): bool
    {
        if ($this->handle === null) {
            return false;
        }

        return fflush($this->handle);
    }

    public function stream_truncate(int $new_size): bool
    {
        if ($this->handle === null || $new_size < 0) {
            return false;
        }

        $res = ftruncate($this->handle, $new_size);

        if ($res && $this->openedRawPath !== null) {
            $this->wasWritten = true;
            $this->invalidateOpenedWritePaths();
        }

        return $res;
    }

    public function stream_eof(): bool
    {
        if ($this->handle === null) {
            return true;
        }

        return $this->eof;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        if ($this->handle === null) {
            return false;
        }

        return fstat($this->handle);
    }

    /**
     * Extracts the underlying native file descriptor for C-level functions like proc_open or stream_select.
     *
     * @return resource|false
     */
    public function stream_cast(int $cast_as)
    {
        return $this->handle !== null ? $this->handle : false;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        if ($this->handle === null) {
            return false;
        }

        $res = @fseek($this->handle, $offset, $whence) === 0;
        if ($res) {
            $this->eof = false;
        }

        return $res;
    }

    public function stream_set_option(int $option, int $arg1, int $arg2): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
            $this->eof = false;
        }

        if ($this->wasWritten) {
            $this->invalidateOpenedWritePaths();
        }

        $this->openedRawPath = null;
        $this->openedNormalizedPath = null;
        $this->openedResolvedPath = null;
        $this->wasWritten = false;
    }

    private function invalidateOpenedWritePaths(): void
    {
        if ($this->openedRawPath !== null) {
            self::invalidatePathCache($this->openedRawPath, $this->openedNormalizedPath);
        }

        if ($this->openedResolvedPath !== null) {
            self::invalidatePathCache($this->openedResolvedPath);
        }
    }

    public static function invalidateStatCache(?string $path = null): void
    {
        if ($path === null) {
            self::$statCache = [];

            return;
        }

        self::invalidatePathCache($path);
    }

    private static function invalidatePathCache(string $path, ?string $normalized = null): void
    {
        $norm = $normalized ?? str_replace('\\', '/', $path);
        unset(
            self::$statCache[$norm . ':stat'],
            self::$statCache[$norm . ':lstat'],
            self::$staticNegativeStatCache[$norm],
            self::$realpathCache[$path],
            self::$bypassedPathCache[$path]
        );
        CacheManager::invalidateCacheKey($path);
    }

    /**
     * Resolves file status with dual-tier memoization caching.
     *
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        $normalized = str_replace('\\', '/', $path);
        $isLink = ($flags & STREAM_URL_STAT_LINK) !== 0;
        $cacheKey = $normalized . ($isLink ? ':lstat' : ':stat');

        if (isset(self::$statCache[$cacheKey])) {
            return self::$statCache[$cacheKey];
        }

        if (isset(self::$staticNegativeStatCache[$normalized])) {
            return false;
        }

        $wasRegistered = self::$isRegistered;
        self::unregister();

        try {
            /** @var array<int|string, int>|false $result */
            $result = self::silent(static function () use ($isLink, $path): array|false {
                try {
                    return $isLink ? @lstat($path) : @stat($path);
                } catch (\Throwable) {
                    return false;
                }
            });
        } finally {
            if ($wasRegistered) {
                self::register();
            }
        }

        if ($result !== false) {
            $isPhp = str_ends_with($normalized, '.php')
                || str_ends_with(strtolower($normalized), '.php')
                || (self::$preprocessors !== [] && self::hasPreprocessorExtension($normalized));
            $isStatic = PathMatcher::isStaticSourcePath($normalized);

            if ($isPhp || PathMatcher::isVendorPath($normalized) || $isStatic) {
                self::$statCache[$cacheKey] = $result;
            }

            return $result;
        }

        if (PathMatcher::isVendorPath($normalized)) {
            self::$staticNegativeStatCache[$normalized] = true;
        }

        return false;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        $normalized = str_replace('\\', '/', $path);
        unset(
            self::$statCache[$normalized . ':stat'],
            self::$statCache[$normalized . ':lstat'],
            self::$staticNegativeStatCache[$normalized],
            self::$realpathCache[$path],
            self::$bypassedPathCache[$path]
        );

        $wasRegistered = self::$isRegistered;
        self::unregister();

        try {
            $result = false;
            if ($option === STREAM_META_TOUCH) {
                /** @var array{0?: int, 1?: int} $valueArray */
                $valueArray = \is_array($value) ? $value : [];
                $time = $valueArray[0] ?? time();
                $atime = $valueArray[1] ?? $time;
                $result = (bool) self::silent(fn () => @touch($path, (int) $time, (int) $atime));
            } elseif ($option === STREAM_META_ACCESS) {
                /** @var int $mode */
                $mode = \is_int($value) ? $value : 0777;
                $result = (bool) self::silent(fn () => @chmod($path, $mode));
            }
        } finally {
            if ($wasRegistered) {
                self::register();
            }
        }

        return $result;
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $wasRegistered = self::$isRegistered;
        self::unregister();

        try {
            /** @var resource|false $dh */
            $dh = self::silent(
                fn () => ($this->context !== null)
                    ? @opendir($path, $this->context)
                    : @opendir($path)
            );
            $this->dirHandle = $dh !== false ? $dh : null;
        } finally {
            if ($wasRegistered) {
                self::register();
            }
        }

        return $this->dirHandle !== null;
    }

    public function dir_readdir(): string|false
    {
        if ($this->dirHandle === null) {
            return false;
        }

        return readdir($this->dirHandle);
    }

    public function dir_rewinddir(): bool
    {
        if ($this->dirHandle === null) {
            return false;
        }

        rewinddir($this->dirHandle);

        return true;
    }

    public function dir_closedir(): bool
    {
        if ($this->dirHandle !== null) {
            closedir($this->dirHandle);
            $this->dirHandle = null;
        }

        return true;
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        $normalized = str_replace('\\', '/', $path);
        unset(
            self::$statCache[$normalized . ':stat'],
            self::$statCache[$normalized . ':lstat'],
            self::$staticNegativeStatCache[$normalized],
            self::$realpathCache[$path],
            self::$bypassedPathCache[$path]
        );

        $wasRegistered = self::$isRegistered;
        self::unregister();

        try {
            $result = ($this->context !== null)
                ? @mkdir($path, $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0, $this->context)
                : @mkdir($path, $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0);
        } finally {
            if ($wasRegistered) {
                self::register();
            }
        }

        return $result;
    }

    public function rmdir(string $path, int $options): bool
    {
        $normalized = str_replace('\\', '/', $path);
        unset(
            self::$statCache[$normalized . ':stat'],
            self::$statCache[$normalized . ':lstat'],
            self::$staticNegativeStatCache[$normalized],
            self::$realpathCache[$path],
            self::$bypassedPathCache[$path]
        );

        $wasRegistered = self::$isRegistered;
        self::unregister();

        try {
            $result = ($this->context !== null)
                ? rmdir($path, $this->context)
                : rmdir($path);
        } finally {
            if ($wasRegistered) {
                self::register();
            }
        }

        return $result;
    }

    public function unlink(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        unset(
            self::$statCache[$normalized . ':stat'],
            self::$statCache[$normalized . ':lstat'],
            self::$staticNegativeStatCache[$normalized],
            self::$realpathCache[$path],
            self::$bypassedPathCache[$path]
        );

        $wasRegistered = self::$isRegistered;
        self::unregister();

        try {
            $result = ($this->context !== null)
                ? unlink($path, $this->context)
                : unlink($path);
        } finally {
            if ($wasRegistered) {
                self::register();
            }
        }

        return $result;
    }

    public function rename(string $pathFrom, string $pathTo): bool
    {
        $normFrom = str_replace('\\', '/', $pathFrom);
        $normTo = str_replace('\\', '/', $pathTo);
        unset(
            self::$statCache[$normFrom . ':stat'],
            self::$statCache[$normFrom . ':lstat'],
            self::$staticNegativeStatCache[$normFrom],
            self::$realpathCache[$pathFrom],
            self::$bypassedPathCache[$pathFrom],
            self::$statCache[$normTo . ':stat'],
            self::$statCache[$normTo . ':lstat'],
            self::$staticNegativeStatCache[$normTo],
            self::$realpathCache[$pathTo],
            self::$bypassedPathCache[$pathTo]
        );

        $wasRegistered = self::$isRegistered;
        self::unregister();

        try {
            $result = ($this->context !== null)
                ? rename($pathFrom, $pathTo, $this->context)
                : rename($pathFrom, $pathTo);
        } finally {
            if ($wasRegistered) {
                self::register();
            }
        }

        return $result;
    }

    /**
     * Executes a callback while temporarily suppressing PHP error and warning handlers.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private static function silent(callable $callback): mixed
    {
        set_error_handler(static fn () => true);

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Determines whether a target PHP file path matches configured inclusion criteria and is not excluded.
     */
    private static function isApplicationFile(string $path, string|false $resolvedPath): bool
    {
        if (! Config::isEnabled() || $resolvedPath === false) {
            return false;
        }

        $isPhp = str_ends_with($path, '.php') || str_ends_with(strtolower($path), '.php');
        if (! $isPhp && ! self::hasPreprocessorExtension($path)) {
            return false;
        }

        $normalizedPath = PathMatcher::normalizePath($resolvedPath);

        if (isset(self::$appFileDecisionCache[$normalizedPath])) {
            return self::$appFileDecisionCache[$normalizedPath];
        }

        if (PathMatcher::isLibraryInternal($normalizedPath)) {
            return self::$appFileDecisionCache[$normalizedPath] = false;
        }

        if (PathMatcher::isCachePath($normalizedPath)) {
            return self::$appFileDecisionCache[$normalizedPath] = false;
        }

        $config = Config::get();
        /** @var array<int, string> $includes */
        $includes = \is_array($config['include'] ?? null) ? $config['include'] : ['**'];
        /** @var array<int, string> $excludes */
        $excludes = \is_array($config['exclude'] ?? null) ? $config['exclude'] : ['vendor/**', 'storage/**', 'var/**', 'cache/**'];

        $isIncluded = PathMatcher::isPathIncluded($normalizedPath, $includes, $excludes, $path);

        return self::$appFileDecisionCache[$normalizedPath] = $isIncluded;
    }

    /**
     * Transforms and loads source code in-memory via a RAM stream handle.
     */
    private function openMemoryStream(string $resolvedPath, bool $instrumentPhase2 = true): bool
    {
        $source = file_get_contents($resolvedPath);
        if ($source === false) {
            return false;
        }

        self::register();

        try {
            $transformed = $instrumentPhase2
                ? self::transformSource($source, $resolvedPath)
                : self::preprocessSource($source, $resolvedPath);
        } finally {
            self::unregister();
        }

        $memHandle = fopen('php://memory', 'r+');
        if ($memHandle !== false) {
            fwrite($memHandle, $transformed);
            rewind($memHandle);
            $this->handle = $memHandle;
        }

        return $this->handle !== null;
    }

    /**
     * Transforms, persists, and loads cached source code from disk in a single handle open.
     */
    private function openCachedStream(string $resolvedPath, string $mode, bool $instrumentPhase2 = true): bool
    {
        $cachedFile = CacheManager::getCachedFilePath($resolvedPath, $instrumentPhase2);

        if (! CacheManager::ensureSecureCacheDir()) {
            return $this->openMemoryStream($resolvedPath, $instrumentPhase2);
        }

        if (! isset(self::$verifiedCachedFiles[$cachedFile])) {
            if (! CacheManager::isCacheFresh($cachedFile)) {
                $source = file_get_contents($resolvedPath);
                if ($source === false) {
                    return false;
                }

                self::register();

                try {
                    $transformed = $instrumentPhase2
                        ? self::transformSource($source, $resolvedPath)
                        : self::preprocessSource($source, $resolvedPath);
                } finally {
                    self::unregister();
                }

                if (! CacheManager::writeCachedFileSafely($cachedFile, $transformed, $resolvedPath)) {
                    return $this->openMemoryStream($resolvedPath, $instrumentPhase2);
                }
            }

            self::$verifiedCachedFiles[$cachedFile] = true;
        }

        $cacheHandle = ($this->context !== null)
            ? fopen($cachedFile, $mode, false, $this->context)
            : fopen($cachedFile, $mode);
        $this->handle = $cacheHandle !== false ? $cacheHandle : null;

        return $this->handle !== null;
    }

    /**
     * Scans top-level AST statements for namespace, use imports, and trait use declarations to seed SpecialTypeResolver.
     *
     * @param array<\PhpParser\Node\Stmt> $stmts
     */
    private static function extractAndSeedFileMetadata(array $stmts, string $filePath): void
    {
        if ($filePath === '') {
            return;
        }

        $lastNamespace = '';
        $mergedImports = [];
        $namespaceImports = [];
        $mergedFunctionImports = [];
        $namespaceFunctionImports = [];
        $namespaceRanges = [];
        $classTraitUseDocs = [];
        $anonymousTraitUseDocs = [];

        $hasNamespaceStmt = false;
        $topLevelOtherStmts = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof \PhpParser\Node\Stmt\Namespace_) {
                $hasNamespaceStmt = true;
                $ns = $stmt->name !== null ? $stmt->name->toString() : '';
                $lastNamespace = $ns;
                $namespaceRanges[] = [
                    'start' => $stmt->getStartLine(),
                    'end' => $stmt->getEndLine(),
                    'ns' => $ns,
                ];

                self::scanNamespaceStatements(
                    $stmt->stmts,
                    $ns,
                    $mergedImports,
                    $namespaceImports,
                    $classTraitUseDocs,
                    $mergedFunctionImports,
                    $namespaceFunctionImports
                );
            } else {
                $topLevelOtherStmts[] = $stmt;
            }
        }

        if (! $hasNamespaceStmt && $topLevelOtherStmts !== []) {
            self::scanNamespaceStatements(
                $topLevelOtherStmts,
                '',
                $mergedImports,
                $namespaceImports,
                $classTraitUseDocs,
                $mergedFunctionImports,
                $namespaceFunctionImports
            );
        }

        $nodeFinder = new \PhpParser\NodeFinder();
        /** @var list<\PhpParser\Node\Stmt\Class_> $anonClasses */
        $anonClasses = $nodeFinder->find($stmts, function (\PhpParser\Node $node): bool {
            return $node instanceof \PhpParser\Node\Stmt\Class_ && $node->name === null;
        });

        foreach ($anonClasses as $anonClass) {
            $startLine = $anonClass->getStartLine();
            foreach ($anonClass->stmts as $classStmt) {
                if ($classStmt instanceof \PhpParser\Node\Stmt\TraitUse) {
                    $doc = $classStmt->getDocComment();
                    if ($doc !== null) {
                        $anonymousTraitUseDocs[$startLine][] = $doc->getText();
                    }
                }
            }
        }

        SpecialTypeResolver::seedFileMetadata(
            $filePath,
            $lastNamespace,
            $mergedImports,
            $classTraitUseDocs,
            $anonymousTraitUseDocs,
            $namespaceImports,
            $namespaceRanges,
            $mergedFunctionImports,
            $namespaceFunctionImports
        );
    }

    /**
     * Extracts use imports and TraitUse docblocks for a single namespace block or un-namespaced statement list.
     *
     * @param array<\PhpParser\Node\Stmt> $statements
     * @param array<string, string> $mergedImports
     * @param array<string, array<string, string>> $namespaceImports
     * @param array<string, array<int, string>> $classTraitUseDocs
     * @param array<string, string> $mergedFunctionImports
     * @param array<string, array<string, string>> $namespaceFunctionImports
     */
    private static function scanNamespaceStatements(
        array $statements,
        string $ns,
        array &$mergedImports,
        array &$namespaceImports,
        array &$classTraitUseDocs,
        array &$mergedFunctionImports = [],
        array &$namespaceFunctionImports = []
    ): void {
        $nsImports = $namespaceImports[$ns] ?? [];
        $nsFuncImports = $namespaceFunctionImports[$ns] ?? [];

        foreach ($statements as $stmt) {
            if ($stmt instanceof \PhpParser\Node\Stmt\Use_) {
                if ($stmt->type === \PhpParser\Node\Stmt\Use_::TYPE_NORMAL) {
                    foreach ($stmt->uses as $use) {
                        $fqcn = $use->name->toString();
                        $alias = $use->getAlias()->toString();
                        $nsImports[$alias] = $fqcn;
                        $mergedImports[$alias] = $fqcn;
                    }
                } elseif ($stmt->type === \PhpParser\Node\Stmt\Use_::TYPE_FUNCTION) {
                    foreach ($stmt->uses as $use) {
                        $fqfn = $use->name->toString();
                        $alias = $use->getAlias()->toString();
                        $nsFuncImports[$alias] = $fqfn;
                        $mergedFunctionImports[$alias] = $fqfn;
                    }
                }
            } elseif ($stmt instanceof \PhpParser\Node\Stmt\GroupUse) {
                $prefix = $stmt->prefix->toString();

                foreach ($stmt->uses as $use) {
                    $effectiveType = $use->type !== \PhpParser\Node\Stmt\Use_::TYPE_UNKNOWN
                        ? $use->type
                        : $stmt->type;

                    $fqcn = $prefix . '\\' . $use->name->toString();
                    $alias = $use->getAlias()->toString();

                    if ($effectiveType === \PhpParser\Node\Stmt\Use_::TYPE_NORMAL) {
                        $nsImports[$alias] = $fqcn;
                        $mergedImports[$alias] = $fqcn;
                    } elseif ($effectiveType === \PhpParser\Node\Stmt\Use_::TYPE_FUNCTION) {
                        $nsFuncImports[$alias] = $fqcn;
                        $mergedFunctionImports[$alias] = $fqcn;
                    }
                }
            } elseif (
                (
                    $stmt instanceof \PhpParser\Node\Stmt\Class_
                    || $stmt instanceof \PhpParser\Node\Stmt\Enum_
                    || $stmt instanceof \PhpParser\Node\Stmt\Trait_
                )
                && $stmt->name !== null
            ) {
                $typeName = $ns !== '' ? $ns . '\\' . $stmt->name->toString() : $stmt->name->toString();
                foreach ($stmt->stmts as $classStmt) {
                    if ($classStmt instanceof \PhpParser\Node\Stmt\TraitUse) {
                        $doc = $classStmt->getDocComment();
                        if ($doc !== null) {
                            $classTraitUseDocs[$typeName][] = $doc->getText();
                        }
                    }
                }
            }
        }

        $namespaceImports[$ns] = $nsImports;
        $namespaceFunctionImports[$ns] = $nsFuncImports;
    }
}
