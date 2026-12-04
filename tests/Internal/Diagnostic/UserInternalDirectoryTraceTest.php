<?php

declare(strict_types=1);

use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\PathMatcher;

$userInternalTmpDir = null;
$userInternalServiceFile = null;
$userInternalCallerFile = null;

beforeAll(function () use (&$userInternalTmpDir, &$userInternalServiceFile, &$userInternalCallerFile) {
    $baseTmp = sys_get_temp_dir() . '/typephp_user_internal_' . uniqid('', true);
    $internalDir = $baseTmp . '/src/Internal';
    mkdir($internalDir, 0777, true);

    $realBase = realpath($baseTmp);
    $userInternalTmpDir = str_replace('\\', '/', $realBase !== false ? $realBase : $baseTmp);

    $servicePath = $userInternalTmpDir . '/src/Internal/UserService.php';
    $callerPath = $userInternalTmpDir . '/src/Internal/UserCaller.php';

    file_put_contents($servicePath, <<<'PHP'
<?php

declare(strict_types=1);

namespace UserAppInternalTest\Internal;

final class UserService
{
    /**
     * @param positive-int $id
     */
    public static function requirePositive(int $id): int
    {
        return $id;
    }

    /**
     * @return positive-int
     */
    public static function brokenReturn(int $val): int
    {
        return $val;
    }
}
PHP);

    file_put_contents($callerPath, <<<'PHP'
<?php

declare(strict_types=1);

namespace UserAppInternalTest\Internal;

final class UserCaller
{
    public static function triggerParamViolation(): int
    {
        return UserService::requirePositive(-5);
    }

    public static function triggerReturnViolation(): int
    {
        return UserService::brokenReturn(-10);
    }
}
PHP);

    $userInternalServiceFile = $servicePath;
    $userInternalCallerFile = $callerPath;

    $currentIncludes = Config::get()['include'] ?? [];
    $includes = \is_array($currentIncludes) ? $currentIncludes : [];
    $includes[] = $userInternalTmpDir . '/**';

    Config::set([
        'include' => $includes,
    ]);

    require_once $servicePath;
    require_once $callerPath;
});

afterEach(function () {
    Config::reset();
});

afterAll(function () use (&$userInternalTmpDir, &$userInternalServiceFile, &$userInternalCallerFile) {
    Config::reset();

    if ($userInternalServiceFile !== null && file_exists($userInternalServiceFile)) {
        @unlink($userInternalServiceFile);
    }
    if ($userInternalCallerFile !== null && file_exists($userInternalCallerFile)) {
        @unlink($userInternalCallerFile);
    }
    if ($userInternalTmpDir !== null) {
        @rmdir($userInternalTmpDir . '/src/Internal');
        @rmdir($userInternalTmpDir . '/src');
        @rmdir($userInternalTmpDir);
    }
});

describe('User project src/Internal/ stack traces & violation attribution', function () use (&$userInternalServiceFile, &$userInternalCallerFile) {
    test('ErrorFactory preserves user src/Internal/ call-site file, line, and trace on parameter TypeError', function () use (&$userInternalCallerFile) {
        $caught = null;

        try {
            UserAppInternalTest\Internal\UserCaller::triggerParamViolation();
        } catch (TypeError $e) {
            $caught = $e;
        }

        expect($caught)->toBeInstanceOf(TypeError::class);
        expect(str_replace('\\', '/', $caught->getFile()))->toBe($userInternalCallerFile);
        expect($caught->getLine())->toBe(11);

        $traceFiles = array_values(array_filter(array_map(
            static fn (array $frame): ?string => isset($frame['file']) ? str_replace('\\', '/', $frame['file']) : null,
            $caught->getTrace()
        )));

        expect($traceFiles)->toContain($userInternalCallerFile);

        foreach ($traceFiles as $traceFile) {
            expect(PathMatcher::isLibraryInternal($traceFile))->toBeFalse();
        }
    });

    test('ErrorFactory preserves user src/Internal/ caller frame in trace on return TypeError', function () use (&$userInternalServiceFile, &$userInternalCallerFile) {
        $caught = null;

        try {
            UserAppInternalTest\Internal\UserCaller::triggerReturnViolation();
        } catch (TypeError $e) {
            $caught = $e;
        }

        expect($caught)->toBeInstanceOf(TypeError::class);
        expect(str_replace('\\', '/', $caught->getFile()))->toBe($userInternalServiceFile);
        expect($caught->getLine())->toBe(22);

        $traceFiles = array_values(array_filter(array_map(
            static fn (array $frame): ?string => isset($frame['file']) ? str_replace('\\', '/', $frame['file']) : null,
            $caught->getTrace()
        )));

        expect($traceFiles)->toContain($userInternalCallerFile);

        foreach ($traceFiles as $traceFile) {
            expect(PathMatcher::isLibraryInternal($traceFile))->toBeFalse();
        }
    });

    test('ViolationCollector attributes report-mode parameter violations to user src/Internal/ caller', function () use (&$userInternalCallerFile) {
        Config::set([
            'on_violation' => 'report',
            'report_file' => null,
        ]);

        UserAppInternalTest\Internal\UserCaller::triggerParamViolation();

        $violations = ViolationCollector::getViolations();

        expect($violations)->toHaveCount(1);
        expect($violations[0]->file)->toBe($userInternalCallerFile);
        expect($violations[0]->line)->toBe(11);
        expect($violations[0]->caller)->toContain('src/Internal/UserCaller.php:11');
    });

    test('ViolationCollector attributes report-mode return violations to user src/Internal/ service and caller', function () use (&$userInternalServiceFile) {
        Config::set([
            'on_violation' => 'report',
            'report_file' => null,
        ]);

        UserAppInternalTest\Internal\UserCaller::triggerReturnViolation();

        $violations = ViolationCollector::getViolations();

        expect($violations)->toHaveCount(1);
        expect($violations[0]->file)->toBe($userInternalServiceFile);
        expect($violations[0]->line)->toBe(22);
        expect($violations[0]->caller)->toContain('src/Internal/UserCaller.php:16');
    });

    test('ViolationCollector emits warn-mode warnings pointing to user src/Internal/ call site', function () {
        Config::set([
            'on_violation' => 'warn',
        ]);

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            if ($errno === E_USER_WARNING) {
                $warnings[] = $errstr;

                return true;
            }

            return false;
        }, E_USER_WARNING);

        try {
            UserAppInternalTest\Internal\UserCaller::triggerParamViolation();
        } finally {
            restore_error_handler();
        }

        expect($warnings)->toHaveCount(1);
        expect(str_replace('\\', '/', $warnings[0]))->toContain('src/Internal/UserCaller.php on line 11');
    });
});
