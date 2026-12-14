<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Cli\RunCommand;
use TypePHP\Internal\Io\CacheManager;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\PathMatcher;
use TypePHP\TypePHP;

/**
 * Minimal mock Phase 1 (.tphp -> valid PHP + squished PHPDoc) preprocessor for testing
 * TypePHP's preprocessor hooks, caching, inheritance, cross-file import-type, and CLI support.
 */
function preprocessMockTphp(string $source, string $filePath): string
{
    $lines = explode("\n", str_replace("\r\n", "\n", $source));
    $out = [];

    foreach ($lines as $line) {
        if (str_contains($line, 'class ') && preg_match('/^(\s*)class\s+([A-Za-z_][A-Za-z0-9_]*)<([A-Za-z_][A-Za-z0-9_]*)>(.*)$/', $line, $m) === 1) {
            $out[] = $m[1] . '/** @template ' . $m[3] . ' */ class ' . $m[2] . $m[4];

            continue;
        }

        if (str_contains($line, 'interface ') && preg_match('/^(\s*)interface\s+([A-Za-z_][A-Za-z0-9_]*)<([A-Za-z_][A-Za-z0-9_]*)>(.*)$/', $line, $m) === 1) {
            $out[] = $m[1] . '/** @template ' . $m[3] . ' */ interface ' . $m[2] . $m[4];

            continue;
        }

        if (str_contains($line, 'type ') && preg_match('/^(\s*)type\s+([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.+);(\s*)$/', $line, $m) === 1) {
            $out[] = $m[1] . '/** @phpstan-type ' . $m[2] . ' ' . trim($m[3]) . ' */' . $m[4];

            continue;
        }

        if (str_contains($line, 'function ') && preg_match('/^(\s*)function\s+([A-Za-z_][A-Za-z0-9_]*)\(positive-int\s+(\$[A-Za-z_][A-Za-z0-9_]*)\):\s*positive-int(.*)$/', $line, $m) === 1) {
            $out[] = $m[1] . '/** @param positive-int ' . $m[3] . ' @return positive-int */ function ' . $m[2] . '(int ' . $m[3] . '): int' . $m[4];

            continue;
        }

        if (str_contains($line, 'new ') && preg_match('/new\s+([A-Za-z_][A-Za-z0-9_]*)<([A-Za-z_][A-Za-z0-9_]*)>\(([^)]*)\)/', $line) === 1) {
            $line = preg_replace(
                '/new\s+([A-Za-z_][A-Za-z0-9_]*)<([A-Za-z_][A-Za-z0-9_]*)>\(([^)]*)\)/',
                '/** @var $1<$2> */ new $1($3)',
                $line
            ) ?? $line;
        }

        $out[] = $line;
    }

    return implode("\n", $out);
}

function createPreprocessorTempDir(string $prefix): string
{
    $sysTemp = realpath(sys_get_temp_dir());
    $base = str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir());
    $dir = $base . '/' . $prefix . '_' . uniqid('', true);
    mkdir($dir, 0777, true);

    return str_replace('\\', '/', realpath($dir) ?: $dir);
}

function removePreprocessorDirRecursive(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $dir . '/' . $entry;
        if (is_dir($path)) {
            removePreprocessorDirRecursive($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

describe('Preprocessor & Custom Extension Support (.tphp)', function () {
    test('executes .tphp files via 2-phase JIT pipeline with reified generics and exact line numbers', function () {
        $dir = createPreprocessorTempDir('typephp_tphp_jit');
        $file = $dir . '/jit_demo.tphp';

        $tphpSource = <<<'TPHP'
<?php

declare(strict_types=1);

class JitTphpBox<T>
{
    /** @var list<T> */
    public array $items = [];

    /** @param T $item */
    public function add(mixed $item): void { $this->items[] = $item; }
}

function checkTphpJitPositive(positive-int $n): positive-int
{
    return $n;
}

$box = new JitTphpBox<int>();
$box->add(10);
$lineAfterBox = __LINE__;

$badBoxCall = static function () use ($box): void {
    $box->add('wrong');
};

$badParamCall = static function (): int {
    return checkTphpJitPositive(-5);
};

return [
    'box' => $box,
    'lineAfterBox' => $lineAfterBox,
    'badBoxCall' => $badBoxCall,
    'badParamCall' => $badParamCall,
];
TPHP;

        file_put_contents($file, $tphpSource);

        try {
            TypePHP::registerPreprocessor('tphp', preprocessMockTphp(...));
            Config::set([
                'cache' => false,
                'include' => [$dir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            TypePHP::boot();

            /** @var array{box: object, lineAfterBox: int, badBoxCall: Closure(): void, badParamCall: Closure(): int} $res */
            $res = require $file;

            expect(TypePHP::getGenericType($res['box']))->toBe('int')
                ->and($res['lineAfterBox'])->toBe(21)
            ;

            expect($res['badBoxCall'])->toThrow(TypeError::class, 'must be of type int');

            $caughtLine = null;

            try {
                ($res['badParamCall'])();
            } catch (TypeError $e) {
                $caughtLine = $e->getLine();
            }

            expect($caughtLine)->toBe(28);
        } finally {
            TypePHP::unregisterPreprocessor('tphp');
            Config::reset();
            TypePHP::boot();
            removePreprocessorDirRecursive($dir);
        }
    });

    test('runs Phase 1 on .tphp files even when TypePHP is disabled, excluded, or ignored, without poisoning Phase 2 cache', function () {
        $dir = createPreprocessorTempDir('typephp_tphp_phase1');
        $disabledFile = $dir . '/disabled.tphp';
        $excludedDir = $dir . '/excluded';
        mkdir($excludedDir, 0777, true);
        $excludedFile = $excludedDir . '/ignored_by_exclude.tphp';
        $ignoredFile = $dir . '/ignore_tag.tphp';
        $toggleFile = $dir . '/toggle_cache.tphp';

        file_put_contents($disabledFile, <<<'TPHP'
<?php

function checkTphpDisabledPositive(positive-int $n): positive-int
{
    return $n;
}

return checkTphpDisabledPositive(-1);
TPHP);

        file_put_contents($excludedFile, <<<'TPHP'
<?php

function checkTphpExcludedPositive(positive-int $n): positive-int
{
    return $n;
}

return checkTphpExcludedPositive(-1);
TPHP);

        file_put_contents($ignoredFile, <<<'TPHP'
<?php

// @typephp-ignore-file

function checkTphpIgnoredPositive(positive-int $n): positive-int
{
    return $n;
}

return checkTphpIgnoredPositive(-2);
TPHP);

        file_put_contents($toggleFile, <<<'TPHP'
<?php

function checkTphpTogglePositive(positive-int $n): positive-int
{
    return $n;
}
TPHP);

        try {
            TypePHP::registerPreprocessor('tphp', preprocessMockTphp(...));

            // 1. Disabled globally -> Phase 1 runs, Phase 2 skipped -> -1 returns without TypeError
            Config::set([
                'enabled' => false,
                'cache' => true,
                'cache_dir' => $dir . '/cache',
                'include' => [$dir . '/**'],
                'exclude' => [$excludedDir . '/**'],
            ]);
            TypePHP::boot();

            $resDisabled = require $disabledFile;
            expect($resDisabled)->toBe(-1);

            // 2. Excluded directory + enabled globally -> Phase 1 runs, Phase 2 skipped
            Config::set([
                'enabled' => true,
                'cache' => true,
                'cache_dir' => $dir . '/cache',
                'include' => [$dir . '/**'],
                'exclude' => [$excludedDir . '/**'],
            ]);
            TypePHP::boot();

            $resExcluded = require $excludedFile;
            expect($resExcluded)->toBe(-1);

            // 3. @typephp-ignore-file inside .tphp -> Phase 1 runs, Phase 2 skipped
            $resIgnored = require $ignoredFile;
            expect($resIgnored)->toBe(-2);

            // 4. Caching Phase 1 while disabled must not poison Phase 2 once enabled
            Config::set([
                'enabled' => false,
                'cache' => true,
                'cache_dir' => $dir . '/cache',
                'include' => [$dir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            TypePHP::boot();

            $phase1OnlyPath = CacheManager::getCachedFilePath($toggleFile, false);
            $phase2Path = CacheManager::getCachedFilePath($toggleFile, true);
            expect($phase1OnlyPath)->not()->toBe($phase2Path);

            Config::set([
                'enabled' => true,
                'cache' => true,
                'cache_dir' => $dir . '/cache',
                'include' => [$dir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            TypePHP::boot();

            require $toggleFile;
            expect(static fn () => checkTphpTogglePositive(-9))->toThrow(TypeError::class, 'positive-int');
        } finally {
            CacheManager::clear();
            TypePHP::unregisterPreprocessor('tphp');
            Config::reset();
            TypePHP::boot();
            removePreprocessorDirRecursive($dir);
        }
    });

    test('inherits PHPDoc contracts across .tphp parent interfaces and classes (FileFilter support)', function () {
        $dir = createPreprocessorTempDir('typephp_tphp_inherit');
        $parentFile = $dir . '/TphpParentContract.tphp';
        $childFile = $dir . '/TphpChildImpl.tphp';

        file_put_contents($parentFile, <<<'TPHP'
<?php

declare(strict_types=1);

interface TphpParentContract
{
    /** @param positive-int $id */
    public function acceptId(int $id): void;
}
TPHP);

        file_put_contents($childFile, <<<'TPHP'
<?php

declare(strict_types=1);

class TphpChildImpl implements TphpParentContract
{
    public function acceptId(int $id): void {}
}
TPHP);

        try {
            TypePHP::registerPreprocessor('tphp', preprocessMockTphp(...));
            Config::set([
                'cache' => false,
                'include' => [$dir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            TypePHP::boot();

            require $parentFile;
            require $childFile;

            $child = new TphpChildImpl();
            $child->acceptId(5);

            expect(static fn () => $child->acceptId(-5))->toThrow(TypeError::class, 'positive-int');
        } finally {
            TypePHP::unregisterPreprocessor('tphp');
            Config::reset();
            TypePHP::boot();
            removePreprocessorDirRecursive($dir);
        }
    });

    test('resolves cross-file @phpstan-import-type from .tphp classes via class locator and same-dir fallback without autoloading', function () {
        $dir = createPreprocessorTempDir('typephp_tphp_aliases');
        $subDir = $dir . '/models';
        mkdir($subDir, 0777, true);

        $aliasSourceTphp = $subDir . '/TphpAliasHolder.tphp';
        $consumerSameDirPhp = $subDir . '/SameDirConsumer.php';
        $consumerLocatedPhp = $dir . '/LocatedTphpAliasConsumer.php';

        file_put_contents($aliasSourceTphp, <<<'TPHP'
<?php

namespace TestTphpAliases;

/**
 * @phpstan-type TphpPositiveId positive-int
 */
class TphpAliasHolder
{
}
TPHP);

        file_put_contents($consumerSameDirPhp, <<<'PHP'
<?php

declare(strict_types=1);

namespace TestTphpAliases;

/**
 * @phpstan-import-type TphpPositiveId from TphpAliasHolder
 */
class SameDirConsumer
{
    /** @param TphpPositiveId $id */
    public function handle(int $id): int
    {
        return $id;
    }
}
PHP);

        file_put_contents($consumerLocatedPhp, <<<'PHP'
<?php

declare(strict_types=1);

use TestTphpAliases\TphpAliasHolder;

/**
 * @phpstan-import-type TphpPositiveId from TphpAliasHolder
 */
class LocatedTphpAliasConsumer
{
    /** @param TphpPositiveId $id */
    public function handle(int $id): int
    {
        return $id;
    }
}
PHP);

        try {
            TypePHP::registerPreprocessor('tphp', preprocessMockTphp(...));
            TypePHP::registerClassLocator(static function (string $fqcn) use ($aliasSourceTphp): ?string {
                return $fqcn === 'TestTphpAliases\\TphpAliasHolder' ? $aliasSourceTphp : null;
            });

            Config::set([
                'cache' => true,
                'cache_dir' => $dir . '/cache',
                'cache_check_mtime' => true,
                'include' => [$dir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            TypePHP::boot();

            require $consumerSameDirPhp;
            require $consumerLocatedPhp;

            $sameDir = new TestTphpAliases\SameDirConsumer();
            $located = new LocatedTphpAliasConsumer();

            expect($sameDir->handle(7))->toBe(7)
                ->and($located->handle(9))->toBe(9)
                ->and(static fn () => $sameDir->handle(-1))->toThrow(TypeError::class, 'positive-int')
                ->and(static fn () => $located->handle(-1))->toThrow(TypeError::class, 'positive-int')
            ;

            $depsFile = CacheManager::getCachedFilePath($consumerLocatedPhp) . '.deps';
            expect(file_exists($depsFile))->toBeTrue()
                ->and((string) file_get_contents($depsFile))->toContain('TphpAliasHolder.tphp')
            ;
        } finally {
            CacheManager::clear();
            TypePHP::clearClassLocators();
            TypePHP::unregisterPreprocessor('tphp');
            Config::reset();
            TypePHP::boot();
            removePreprocessorDirRecursive($dir);
        }
    });

    test('CacheManager::warmUp() caches .tphp files alongside .php files', function () {
        $dir = createPreprocessorTempDir('typephp_tphp_warm');
        $tphpFile = $dir . '/WarmTarget.tphp';
        $phpFile = $dir . '/WarmPlain.php';

        file_put_contents($tphpFile, <<<'TPHP'
<?php

function warmTphpPositive(positive-int $n): positive-int
{
    return $n;
}
TPHP);

        file_put_contents($phpFile, <<<'PHP'
<?php

/** @param positive-int $n */
function warmPlainFn(int $n): int
{
    return $n;
}
PHP);

        try {
            TypePHP::registerPreprocessor('tphp', preprocessMockTphp(...));
            Config::set([
                'cache' => true,
                'cache_dir' => $dir . '/cache',
                'include' => [$dir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            TypePHP::boot();

            $res = CacheManager::warmUp();
            expect($res['total'])->toBe(2)
                ->and($res['cached'])->toBe(2)
                ->and(file_exists(CacheManager::getCachedFilePath($tphpFile)))->toBeTrue()
                ->and((string) file_get_contents(CacheManager::getCachedFilePath($tphpFile)))->toContain('RuntimeTypeChecker::setupScope')
            ;
        } finally {
            CacheManager::clear();
            TypePHP::unregisterPreprocessor('tphp');
            Config::reset();
            TypePHP::boot();
            removePreprocessorDirRecursive($dir);
        }
    });

    test('RunCommand executes .tphp scripts directly while rejecting unregistered extensions', function () {
        $dir = createPreprocessorTempDir('typephp_tphp_cli');
        $scriptFile = $dir . '/cli_entry.tphp';
        $badFile = $dir . '/notes.txt';

        file_put_contents($scriptFile, <<<'TPHP'
<?php

function cliEntryPositive(positive-int $n): positive-int
{
    return $n;
}

echo 'OK:' . cliEntryPositive(42);
TPHP);
        file_put_contents($badFile, 'hello');

        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        expect($out)->not()->toBeFalse()->and($err)->not()->toBeFalse();

        /** @var resource $out */
        /** @var resource $err */
        try {
            TypePHP::registerPreprocessor('tphp', preprocessMockTphp(...));
            Config::set([
                'cache' => false,
                'include' => [$dir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            TypePHP::boot();

            $cmd = new RunCommand();
            $badExit = $cmd->execute([$badFile], $out, $err);
            expect($badExit)->toBe(1);

            ob_start();
            $okExit = $cmd->execute([$scriptFile], $out, $err);
            $printed = ob_get_clean();

            expect($okExit)->toBe(0)
                ->and($printed)->toBe('OK:42')
            ;
        } finally {
            fclose($out);
            fclose($err);
            TypePHP::unregisterPreprocessor('tphp');
            Config::reset();
            TypePHP::boot();
            removePreprocessorDirRecursive($dir);
        }
    });

    test('TypePHP::registerInternalPath() excludes external transpiler frames from TypeError traces and instrumentation', function () {
        $dir = createPreprocessorTempDir('typephp_tphp_internal_path');
        $internalDir = $dir . '/tphp_runtime';
        mkdir($internalDir, 0777, true);

        $loaderFile = $internalDir . '/MockTphpLoader.php';
        $appFile = $dir . '/app_caller.tphp';

        file_put_contents($loaderFile, <<<'PHP'
<?php

declare(strict_types=1);

class MockTphpLoader
{
    public static function run(string $file): mixed
    {
        return require $file;
    }
}
PHP);

        file_put_contents($appFile, <<<'TPHP'
<?php

function internalPathTphpPositive(positive-int $n): positive-int
{
    return $n;
}

return static fn (): int => internalPathTphpPositive(-3);
TPHP);

        try {
            TypePHP::registerPreprocessor('tphp', preprocessMockTphp(...));
            TypePHP::registerInternalPath($internalDir);

            Config::set([
                'cache' => false,
                'include' => [$dir . '/**'],
                'exclude' => ['vendor/**'],
            ]);
            TypePHP::boot();
            StreamWrapper::enableTelemetry(true);

            require $loaderFile;
            expect(PathMatcher::isLibraryInternal($loaderFile))->toBeTrue()
                ->and(StreamWrapper::getInstrumentedFiles())->not()->toContain($loaderFile)
            ;

            /** @var Closure(): int $fn */
            $fn = MockTphpLoader::run($appFile);

            $caughtTraceFiles = [];

            try {
                $fn();
            } catch (TypeError $e) {
                foreach ($e->getTrace() as $frame) {
                    if (isset($frame['file'])) {
                        $caughtTraceFiles[] = str_replace('\\', '/', $frame['file']);
                    }
                }
            }

            expect($caughtTraceFiles)->not()->toBeEmpty();
            foreach ($caughtTraceFiles as $tf) {
                expect($tf)->not()->toContain('/tphp_runtime/');
            }
        } finally {
            TypePHP::clearInternalPaths();
            TypePHP::unregisterPreprocessor('tphp');
            Config::reset();
            TypePHP::boot();
            removePreprocessorDirRecursive($dir);
        }
    });
});
