<?php

declare(strict_types=1);

namespace TypePHP\Internal\Util;

use FilesystemIterator;
use PhpParser\Node;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Io\StreamWrapper;

/**
 * @internal Indexes and resolves DocBlock stub overrides for third-party classes, methods, properties, and functions.
 */
final class StubManager
{
    private static bool $initialized = false;

    /**
     * In-memory 2D cache for method stubs: [$className][$methodName] => DocCommentText.
     *
     * @var array<string, array<string, string>>
     */
    private static array $methodStubs = [];

    /**
     * In-memory 2D cache for property stubs: [$className][$propertyName] => DocCommentText.
     *
     * @var array<string, array<string, string>>
     */
    private static array $propertyStubs = [];

    /**
     * @var array<string, string> ClassName => ClassDocCommentText
     */
    private static array $classStubs = [];

    /**
     * @var array<string, string> functionName => DocCommentText
     */
    private static array $functionStubs = [];

    /**
     * Lowercase method names declared on internal PHP class stubs for O(1) AST filtering.
     *
     * @var array<string, true>
     */
    private static array $internalMethodNames = [];

    /**
     * @var array<string, bool>
     */
    private static array $internalFunctionCache = [];

    /**
     * @var array<string, bool>
     */
    private static array $internalClassCache = [];

    /**
     * @var array<string, array<string, bool>>
     */
    private static array $internalMethodStubCache = [];

    /**
     * @var array<string, array<string, list<string>>>
     */
    private static array $methodStubParamNames = [];

    /**
     * @var array<string, list<string>>
     */
    private static array $functionStubParamNames = [];

    /**
     * @var array<string, array<int, bool>>
     */
    private static array $callableByRefMapCache = [];

    /**
     * @var array<string, array{byRef: array<int, bool>, nameToIndex: array<string, int>, variadicIndex: ?int}>
     */
    private static array $callableParamMetaCache = [];

    /**
     * Lowercase method name => map of 0-based parameter indices that are passed by reference
     * on at least one stubbed internal PHP class.
     *
     * @var array<string, array<int, bool>>
     */
    private static array $internalByRefMethodCandidates = [];

    private static bool $hasInternalTraversableStubs = false;

    /**
     * @var array<string, bool>
     */
    private static array $internalTraversableClassCache = [];

    /**
     * Resets the indexed stub cache. Useful for test isolation.
     */
    public static function reset(): void
    {
        self::$initialized = false;
        self::$methodStubs = [];
        self::$propertyStubs = [];
        self::$classStubs = [];
        self::$functionStubs = [];
        self::$internalMethodNames = [];
        self::$internalFunctionCache = [];
        self::$internalClassCache = [];
        self::$internalMethodStubCache = [];
        self::$methodStubParamNames = [];
        self::$functionStubParamNames = [];
        self::$callableByRefMapCache = [];
        self::$callableParamMetaCache = [];
        self::$internalByRefMethodCandidates = [];
        self::$hasInternalTraversableStubs = false;
        self::$internalTraversableClassCache = [];
    }

    /**
     * Initializes and indexes stub files configured in typephp.php and registered extensions.
     */
    public static function init(): void
    {
        if (self::$initialized) {
            return;
        }

        self::$initialized = true;
        $config = Config::get();
        $rawStubs = $config['stubs'] ?? [];

        /** @var array<int, string> $stubGlobs */
        $stubGlobs = \is_array($rawStubs) ? array_filter($rawStubs, 'is_string') : [];

        if (\count($stubGlobs) === 0) {
            return;
        }

        self::loadStubFiles($stubGlobs);
    }

    /**
     * Returns true if the native PHP reflection for $callable (function or Class::method)
     * declares at least one by-reference parameter.
     */
    public static function callableHasByRefParam(string $callable): bool
    {
        return self::getCallableByRefMap($callable) !== [];
    }

    /**
     * Returns a map of 0-based parameter indices that are passed by reference on $callable.
     *
     * @return array<int, bool>
     */
    public static function getCallableByRefMap(string $callable): array
    {
        if (isset(self::$callableByRefMapCache[$callable])) {
            return self::$callableByRefMapCache[$callable];
        }

        return self::$callableByRefMapCache[$callable] = self::getCallableParamMeta($callable)['byRef'];
    }

    /**
     * Returns native reflection parameter metadata (by-ref indices, parameter name to 0-based index, and variadic index).
     *
     * @return array{byRef: array<int, bool>, nameToIndex: array<string, int>, variadicIndex: ?int}
     */
    public static function getCallableParamMeta(string $callable): array
    {
        if (isset(self::$callableParamMetaCache[$callable])) {
            return self::$callableParamMetaCache[$callable];
        }

        $byRef = [];
        $nameToIndex = [];
        $variadicIndex = null;

        try {
            $ref = str_contains($callable, '::')
                ? new \ReflectionMethod(...explode('::', $callable, 2))
                : new \ReflectionFunction($callable);

            foreach ($ref->getParameters() as $idx => $param) {
                $nameToIndex[$param->getName()] = $idx;
                if ($param->isPassedByReference()) {
                    $byRef[$idx] = true;
                }
                if ($param->isVariadic()) {
                    $variadicIndex = $idx;
                }
            }
        } catch (Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return self::$callableParamMetaCache[$callable] = [
            'byRef' => $byRef,
            'nameToIndex' => $nameToIndex,
            'variadicIndex' => $variadicIndex,
        ];
    }

    /**
     * Fast O(1) check: returns true if any stubbed internal PHP class method with this name has a by-reference parameter.
     */
    public static function mayInternalMethodHaveByRef(string $methodName): bool
    {
        self::init();

        return isset(self::$internalByRefMethodCandidates[strtolower($methodName)]);
    }

    /**
     * Returns the union of 0-based by-reference parameter indices across stubbed internal methods named $methodName.
     *
     * @return array<int, bool>
     */
    public static function getInternalMethodByRefCandidates(string $methodName): array
    {
        self::init();

        return self::$internalByRefMethodCandidates[strtolower($methodName)] ?? [];
    }

    /**
     * Fast O(1) check: returns true if at least one stubbed internal PHP class implements Traversable.
     */
    public static function hasInternalTraversableStub(): bool
    {
        self::init();

        return self::$hasInternalTraversableStubs;
    }

    /**
     * Returns true if $className is an internal Traversable class (or subclass inheriting from one)
     * with a registered class or method stub.
     */
    public static function hasInternalTraversableClassStub(string $className): bool
    {
        self::init();

        if (! self::$hasInternalTraversableStubs) {
            return false;
        }

        $className = ltrim($className, '\\');
        if ($className === \Generator::class) {
            return false;
        }

        if (isset(self::$internalTraversableClassCache[$className])) {
            return self::$internalTraversableClassCache[$className];
        }

        if (! class_exists($className, false) && ! interface_exists($className, false) && ! class_exists($className)) {
            return false;
        }

        try {
            /** @var class-string<object> $className */
            $ref = new \ReflectionClass($className);
            if (! $ref->implementsInterface(\Traversable::class)) {
                return self::$internalTraversableClassCache[$className] = false;
            }

            $hasInternalAncestor = $ref->isInternal();
            $hasAnyStub = isset(self::$classStubs[$className]) || isset(self::$methodStubs[$className]);

            $parent = $ref->getParentClass();
            while ($parent !== false) {
                $pName = $parent->getName();
                if ($parent->isInternal()) {
                    $hasInternalAncestor = true;
                }
                if (isset(self::$classStubs[$pName]) || isset(self::$methodStubs[$pName])) {
                    $hasAnyStub = true;
                }
                $parent = $parent->getParentClass();
            }

            if (! $hasAnyStub) {
                foreach ($ref->getInterfaces() as $iface) {
                    $iName = $iface->getName();
                    if (isset(self::$classStubs[$iName]) || isset(self::$methodStubs[$iName])) {
                        $hasAnyStub = true;

                        break;
                    }
                }
            }

            return self::$internalTraversableClassCache[$className] = ($hasInternalAncestor && $hasAnyStub);
        } catch (Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return self::$internalTraversableClassCache[$className] = false;
    }

    /**
     * @return list<string>
     */
    public static function getMethodParamNames(string $className, string $methodName): array
    {
        self::init();

        return self::$methodStubParamNames[$className][$methodName] ?? [];
    }

    /**
     * @return list<string>
     */
    public static function getFunctionParamNames(string $functionName): array
    {
        self::init();

        return self::$functionStubParamNames[$functionName] ?? [];
    }

    /**
     * Fast O(1) compile-time check: returns true if any internal PHP class stub declares this method name.
     */
    public static function isStubbedInternalMethodName(string $methodName): bool
    {
        self::init();

        return isset(self::$internalMethodNames[strtolower($methodName)]);
    }

    /**
     * Returns true if $functionName has a registered stub AND is a built-in internal PHP function.
     */
    public static function hasInternalFunctionStub(string $functionName): bool
    {
        self::init();

        $functionName = ltrim($functionName, '\\');
        if (isset(self::$internalFunctionCache[$functionName])) {
            return self::$internalFunctionCache[$functionName];
        }

        if (! isset(self::$functionStubs[$functionName]) || ! \function_exists($functionName)) {
            return self::$internalFunctionCache[$functionName] = false;
        }

        try {
            return self::$internalFunctionCache[$functionName] = (new \ReflectionFunction($functionName))->isInternal();
        } catch (Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return self::$internalFunctionCache[$functionName] = false;
        }
    }

    /**
     * Returns true if $className is a built-in internal PHP class with a registered class or method stub.
     */
    public static function hasInternalClassStub(string $className): bool
    {
        self::init();

        $className = ltrim($className, '\\');
        if (isset(self::$internalClassCache[$className])) {
            return self::$internalClassCache[$className];
        }

        if (
            ! isset(self::$classStubs[$className])
            && ! isset(self::$methodStubs[$className])
            && ! isset(self::$propertyStubs[$className])
        ) {
            return self::$internalClassCache[$className] = false;
        }

        if (! class_exists($className, false) && ! interface_exists($className, false) && ! class_exists($className)) {
            // Do not cache: at AST transform time a class declared in the same file has not been executed yet.
            return false;
        }

        try {
            /** @var class-string<object> $className */
            return self::$internalClassCache[$className] = (new \ReflectionClass($className))->isInternal();
        } catch (Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return self::$internalClassCache[$className] = false;
        }
    }

    /**
     * Returns true if $className is a built-in internal PHP class (or a subclass inheriting an unoverridden
     * internal method) and has a method stub for $methodName (directly or inherited from a stubbed ancestor/interface).
     */
    public static function hasInternalClassOrMethodStub(string $className, string $methodName): bool
    {
        self::init();

        $className = ltrim($className, '\\');
        $lowerMethod = strtolower($methodName);

        if (isset(self::$internalMethodStubCache[$className][$lowerMethod])) {
            return self::$internalMethodStubCache[$className][$lowerMethod];
        }

        if (! isset(self::$internalMethodNames[$lowerMethod])) {
            return self::$internalMethodStubCache[$className][$lowerMethod] = false;
        }

        if (! class_exists($className, false) && ! interface_exists($className, false) && ! class_exists($className)) {
            // Do not cache: at AST transform time a class declared in the same file has not been executed yet.
            return false;
        }

        try {
            /** @var class-string<object> $className */
            $ref = new \ReflectionClass($className);
            if (! $ref->isInternal()) {
                if (! $ref->hasMethod($methodName) || ! $ref->getMethod($methodName)->isInternal()) {
                    return self::$internalMethodStubCache[$className][$lowerMethod] = false;
                }
            }

            if (self::findCaseInsensitiveMethodStub($className, $lowerMethod) !== null) {
                return self::$internalMethodStubCache[$className][$lowerMethod] = true;
            }

            $parent = $ref->getParentClass();
            while ($parent !== false) {
                if (self::findCaseInsensitiveMethodStub($parent->getName(), $lowerMethod) !== null) {
                    return self::$internalMethodStubCache[$className][$lowerMethod] = true;
                }
                $parent = $parent->getParentClass();
            }

            foreach ($ref->getInterfaces() as $iface) {
                if (self::findCaseInsensitiveMethodStub($iface->getName(), $lowerMethod) !== null) {
                    return self::$internalMethodStubCache[$className][$lowerMethod] = true;
                }
            }
        } catch (Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return self::$internalMethodStubCache[$className][$lowerMethod] = false;
    }

    private static function findCaseInsensitiveMethodStub(string $className, string $lowerMethod): ?string
    {
        if (! isset(self::$methodStubs[$className])) {
            return null;
        }

        foreach (self::$methodStubs[$className] as $mName => $doc) {
            if (strtolower($mName) === $lowerMethod) {
                return $doc;
            }
        }

        return null;
    }

    public static function getMethodDoc(string $className, string $methodName): ?string
    {
        self::init();

        return self::$methodStubs[$className][$methodName] ?? null;
    }

    public static function getPropertyDoc(string $className, string $propertyName): ?string
    {
        self::init();

        return self::$propertyStubs[$className][$propertyName] ?? null;
    }

    public static function getClassDoc(string $className): ?string
    {
        self::init();

        return self::$classStubs[$className] ?? null;
    }

    public static function getFunctionDoc(string $functionName): ?string
    {
        self::init();

        return self::$functionStubs[$functionName] ?? null;
    }

    public static function hasMethodStub(string $className, string $methodName): bool
    {
        self::init();

        return isset(self::$methodStubs[$className][$methodName]);
    }

    public static function hasPropertyStub(string $className, string $propertyName): bool
    {
        self::init();

        return isset(self::$propertyStubs[$className][$propertyName]);
    }

    public static function hasClassStub(string $className): bool
    {
        self::init();

        return isset(self::$classStubs[$className]);
    }

    public static function hasFunctionStub(string $functionName): bool
    {
        self::init();

        return isset(self::$functionStubs[$functionName]);
    }

    /**
     * Returns the path and mtime of every configured stub file, without parsing them.
     * Stubs are baked into transformed files, so the transform cache keys on this.
     */
    public static function getFilesFingerprint(): string
    {
        $rawStubs = Config::get()['stubs'] ?? [];
        $projectRoot = Config::getProjectRoot();
        $fingerprint = '';

        foreach (\is_array($rawStubs) ? $rawStubs : [] as $pattern) {
            if (! \is_string($pattern)) {
                continue;
            }

            $files = self::resolveStubFiles($pattern, $projectRoot);
            sort($files);

            foreach ($files as $file) {
                $fingerprint .= $file . ':' . (int) @filemtime($file) . ';';
            }
        }

        return $fingerprint;
    }

    /**
     * @param array<int, string> $globs
     */
    private static function loadStubFiles(array $globs): void
    {
        $projectRoot = Config::getProjectRoot();
        $parser = StreamWrapper::getParser();

        foreach ($globs as $pattern) {
            $files = self::resolveStubFiles($pattern, $projectRoot);

            foreach ($files as $file) {
                $source = file_get_contents($file);
                if ($source !== false) {
                    try {
                        $stmts = $parser->parse($source);
                        if ($stmts !== null) {
                            self::extractStubsFromAst($stmts);
                        }
                    } catch (Throwable $e) {
                        DebugLog::swallowed($e); // @codeCoverageIgnore
                        // Silently ignore malformed stub files
                    }
                }
            }
        }
    }

    /**
     * Resolves files matching any file extension (.stub, .stub.php, .php, custom) for a glob pattern.
     *
     * @return list<string>
     */
    private static function resolveStubFiles(string $pattern, string $projectRoot): array
    {
        $pattern = str_replace('\\', '/', trim($pattern));
        $isAbsolute = str_starts_with($pattern, '/') || (bool) preg_match('#^[a-zA-Z]:/#', $pattern);
        $fullPath = $isAbsolute ? $pattern : ($projectRoot . '/' . ltrim($pattern, '/'));

        if (is_file($fullPath)) {
            return [$fullPath];
        }

        if (str_contains($pattern, '*')) {
            $parts = explode('*', $fullPath, 2);
            $rawPrefix = rtrim($parts[0], '/');
            $baseDir = is_dir($rawPrefix) ? $rawPrefix : \dirname($rawPrefix);

            if (! is_dir($baseDir)) {
                return [];
            }

            $regex = PathMatcher::compileGlobToRegex($pattern, $projectRoot);
            $matchedFiles = [];

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $fileInfo) {
                if ($fileInfo instanceof SplFileInfo && $fileInfo->isFile()) {
                    $real = str_replace('\\', '/', (string) $fileInfo->getRealPath());
                    if (preg_match($regex, $real) === 1 || preg_match($regex, str_replace('\\', '/', $fileInfo->getPathname())) === 1) {
                        $matchedFiles[] = $real;
                    }
                }
            }

            return $matchedFiles;
        }

        if (is_dir($fullPath)) {
            $matchedFiles = [];

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($fullPath, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $fileInfo) {
                if ($fileInfo instanceof SplFileInfo && $fileInfo->isFile()) {
                    $real = $fileInfo->getRealPath();
                    if ($real !== false) {
                        $matchedFiles[] = str_replace('\\', '/', $real);
                    }
                }
            }

            return $matchedFiles;
        }

        return [];
    }

    /**
     * @param array<Node\Stmt> $stmts
     */
    private static function extractStubsFromAst(array $stmts, string $namespace = ''): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                $ns = $stmt->name !== null ? $stmt->name->toString() : '';
                self::extractStubsFromAst($stmt->stmts, $ns);
            } elseif ($stmt instanceof Node\Stmt\Function_) {
                $funcName = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
                $doc = $stmt->getDocComment();
                if ($doc !== null) {
                    self::$functionStubs[$funcName] = $doc->getText();
                    $paramNames = [];
                    foreach ($stmt->params as $param) {
                        if ($param->var instanceof Node\Expr\Variable && \is_string($param->var->name)) {
                            $paramNames[] = $param->var->name;
                        }
                    }
                    self::$functionStubParamNames[$funcName] = $paramNames;
                }
            } elseif (
                $stmt instanceof Node\Stmt\Class_
                || $stmt instanceof Node\Stmt\Interface_
                || $stmt instanceof Node\Stmt\Trait_
                || $stmt instanceof Node\Stmt\Enum_
            ) {
                if ($stmt->name === null) {
                    continue;
                }

                $className = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
                $isInternalClass = false;
                $refClass = null;
                if (class_exists($className, false) || interface_exists($className, false) || class_exists($className)) {
                    try {
                        /** @var class-string<object> $className */
                        $refClass = new \ReflectionClass($className);
                        $isInternalClass = $refClass->isInternal();
                        if ($isInternalClass && $refClass->implementsInterface(\Traversable::class) && $className !== \Generator::class) {
                            self::$hasInternalTraversableStubs = true;
                        }
                    } catch (Throwable $e) {
                        DebugLog::swallowed($e); // @codeCoverageIgnore
                    }
                }

                $classDoc = $stmt->getDocComment();
                if ($classDoc !== null) {
                    self::$classStubs[$className] = $classDoc->getText();
                }

                foreach ($stmt->stmts as $member) {
                    if ($member instanceof Node\Stmt\ClassMethod) {
                        $mDoc = $member->getDocComment();
                        if ($mDoc !== null) {
                            $mName = $member->name->toString();
                            self::$methodStubs[$className][$mName] = $mDoc->getText();
                            $paramNames = [];
                            foreach ($member->params as $pIdx => $param) {
                                if ($param->var instanceof Node\Expr\Variable && \is_string($param->var->name)) {
                                    $paramNames[] = $param->var->name;
                                }
                                if ($isInternalClass && $param->byRef) {
                                    self::$internalByRefMethodCandidates[strtolower($mName)][(int) $pIdx] = true;
                                }
                            }
                            self::$methodStubParamNames[$className][$mName] = $paramNames;
                            if ($isInternalClass) {
                                $lowerMethod = strtolower($mName);
                                self::$internalMethodNames[$lowerMethod] = true;
                                if ($refClass !== null && $refClass->hasMethod($mName)) {
                                    foreach ($refClass->getMethod($mName)->getParameters() as $rIdx => $rParam) {
                                        if ($rParam->isPassedByReference()) {
                                            self::$internalByRefMethodCandidates[$lowerMethod][(int) $rIdx] = true;
                                        }
                                    }
                                }
                            }
                        }
                    } elseif ($member instanceof Node\Stmt\Property) {
                        $pDoc = $member->getDocComment();
                        if ($pDoc !== null) {
                            foreach ($member->props as $prop) {
                                self::$propertyStubs[$className][$prop->name->toString()] = $pDoc->getText();
                            }
                        }
                    }
                }
            }
        }
    }
}
