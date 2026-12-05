<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;

function mutateRefToNegative(int &$value): int
{
    $value = -1;

    return 0;
}

/**
 * @return Generator<mixed, positive-int>
 */
function genYieldWithKeyPostDec(): Generator
{
    $val = 1;
    yield ($val--) => $val;
}

/**
 * @return Generator<mixed, positive-int>
 */
function genYieldWithKeyAssignOp(): Generator
{
    $val = 1;
    yield ($val -= 5) => $val;
}

/**
 * @return Generator<mixed, positive-int>
 */
function genYieldWithNestedKeyAssign(): Generator
{
    $val = 1;
    yield ($tmp = ($val = -3)) => $val;
}

/**
 * @return Generator<mixed, positive-int>
 */
function genYieldWithKeyByRefCall(): Generator
{
    $val = 1;
    yield mutateRefToNegative($val) => $val;
}

/**
 * @return Generator<mixed, positive-int>
 */
function genYieldWithPureKey(): Generator
{
    $key = 0;
    $val = 42;
    yield $key => $val;
}

describe('FunctionContractInjector Static Elimination Edge Cases', function () {
    afterEach(function () {
        Config::reset();
    });

    describe('Implicitly nullable native parameter (int $x = null) under strict nullability', function () {
        test('does not eliminate setupScope for int $x = null when respect_native_nullability is false', function () {
            $baseTmp = sys_get_temp_dir() . '/typephp_implicit_null_' . uniqid('', true);
            mkdir($baseTmp, 0777, true);
            $realBase = realpath($baseTmp);
            $tmpDir = str_replace('\\', '/', $realBase !== false ? $realBase : $baseTmp);
            $scriptPath = $tmpDir . '/implicit_nullable.php';

            $source = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * @param int $x
 */
function strictImplicitNullReject(int $x = null): ?int
{
    return $x;
}

/**
 * @param ?int $x
 */
function strictImplicitNullExplicitDoc(int $x = null): ?int
{
    return $x;
}

/**
 * @return int
 */
function strictImplicitNullReturnBypass(int $x = null): mixed
{
    return $x;
}
PHP;
            file_put_contents($scriptPath, $source);

            $currentIncludes = Config::get()['include'] ?? [];
            $includes = \is_array($currentIncludes) ? $currentIncludes : [];
            $includes[] = $tmpDir . '/**';

            Config::set([
                'include' => $includes,
                'respect_native_nullability' => false,
                'eliminate_statically_proven_checks' => true,
            ]);

            set_error_handler(static fn (int $errno): bool => $errno === E_DEPRECATED, E_DEPRECATED);

            try {
                $transformed = StreamWrapper::transformSource($source, $scriptPath);

                preg_match('/function strictImplicitNullReject\b.*?\{(.*?)\}/s', $transformed, $rejectMatch);
                preg_match('/function strictImplicitNullExplicitDoc\b.*?\{(.*?)\}/s', $transformed, $allowMatch);
                preg_match('/function strictImplicitNullReturnBypass\b.*?\{(.*?)\}/s', $transformed, $retMatch);

                expect($rejectMatch[1] ?? '')->toContain('setupScope');
                expect($allowMatch[1] ?? '')->not->toContain('setupScope');
                expect($retMatch[1] ?? '')->toContain('checkReturn');

                require_once $scriptPath;

                expect(strictImplicitNullReject(5))->toBe(5);
                expect(strictImplicitNullExplicitDoc(null))->toBeNull();
                expect(fn () => strictImplicitNullReject(null))
                    ->toThrow(TypeError::class, 'Argument $x must be of type int')
                ;
                expect(strictImplicitNullReturnBypass(5))->toBe(5);
                expect(fn () => strictImplicitNullReturnBypass(null))
                    ->toThrow(TypeError::class, 'Return value must be of type int')
                ;
            } finally {
                restore_error_handler();
                @unlink($scriptPath);
                @rmdir($tmpDir);
            }
        });
    });

    describe('Generator yield $key => $val preceding assignment tagging', function () {
        test('does not eliminate checkYield when yield key mutates the yielded variable', function () {
            expect(fn () => iterator_to_array(genYieldWithKeyPostDec()))
                ->toThrow(TypeError::class, 'Return iterator value must be of type positive-int')
            ;

            expect(fn () => iterator_to_array(genYieldWithKeyAssignOp()))
                ->toThrow(TypeError::class, 'Return iterator value must be of type positive-int')
            ;

            expect(fn () => iterator_to_array(genYieldWithNestedKeyAssign()))
                ->toThrow(TypeError::class, 'Return iterator value must be of type positive-int')
            ;

            expect(fn () => iterator_to_array(genYieldWithKeyByRefCall()))
                ->toThrow(TypeError::class, 'Return iterator value must be of type positive-int')
            ;
        });

        test('still eliminates checkYield when yield key is pure and preceding value is proven', function () {
            expect(iterator_to_array(genYieldWithPureKey()))->toBe([0 => 42]);

            $transformed = StreamWrapper::transformSource((string) file_get_contents(__FILE__), __FILE__);
            preg_match('/function genYieldWithPureKey\b.*?\{(.*?)\}/s', $transformed, $matches);
            expect($matches[1] ?? '')->not->toContain('checkYield');
        });
    });
});
