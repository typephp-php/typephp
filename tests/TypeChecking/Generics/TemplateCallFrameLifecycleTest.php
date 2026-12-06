<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Generics;

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\TypePHP;

final class RecursiveMethodTemplateFixture
{
    /**
     * @var array<string, mixed>|null
     */
    public ?array $outerFrameAfterChild = null;

    /**
     * @template T
     *
     * @param T $first
     * @param T $second
     *
     * @return T
     */
    public function echoAfterRecursiveCall(
        mixed $first,
        mixed $second,
        bool $triggerInvalidChild = false,
        mixed $returnOverride = null,
        bool $catchChildError = false
    ): mixed {
        if ($triggerInvalidChild) {
            if ($catchChildError) {
                try {
                    $this->echoAfterRecursiveCall('inner', 999);
                } catch (TypeError) {
                    // Expected in throw mode
                }
            } else {
                // Inner call binds T = string on $first, then fails on $second = 999
                $this->echoAfterRecursiveCall('inner', 999);
            }

            $this->outerFrameAfterChild = TemplateManager::getTopCallFrame(self::class . '::echoAfterRecursiveCall');
        }

        return $returnOverride ?? $first;
    }

    /**
     * @template T
     *
     * @param T $value
     * @param positive-int $count
     *
     * @return T
     */
    public function validateSecondParamThenReturn(
        mixed $value,
        int $count,
        mixed $returnOverride = null
    ): mixed {
        return $returnOverride ?? $value;
    }
}

/**
 * @template T
 */
final class StaticClassTemplateCallFrameFixture
{
    /**
     * @var array<string, mixed>|null
     */
    public static ?array $outerFrameAfterChild = null;

    /**
     * @param T $first
     * @param T $second
     *
     * @return T
     */
    public static function pair(
        mixed $first,
        mixed $second,
        bool $triggerInvalidChild = false,
        mixed $returnOverride = null
    ): mixed {
        if ($triggerInvalidChild) {
            self::pair('inner', 999);
            self::$outerFrameAfterChild = TemplateManager::getTopCallFrame(self::class . '::pair');
        }

        return $returnOverride ?? $first;
    }
}

/**
 * @template T
 */
final class ClassTemplateOnlyInstanceFixture
{
    /**
     * @param T $seed
     */
    public function __construct(public mixed $seed)
    {
    }

    /**
     * @param T $value
     *
     * @return T
     */
    public function checkRecursive(
        mixed $value,
        bool $triggerInvalidChild = false,
        mixed $returnOverride = null
    ): mixed {
        if ($triggerInvalidChild) {
            try {
                $this->checkRecursive('wrong_type_for_int_box');
            } catch (TypeError) {
                // Expected in throw mode
            }
        }

        return $returnOverride ?? $value;
    }
}

/**
 * @template T
 *
 * @method static T identity(T $value)
 * @method static T pair(T $first, T $second)
 */
final class MagicStaticGenericCallFrameFixture
{
    /**
     * @param array<int, mixed> $args
     */
    public static function __callStatic(string $name, array $args): mixed
    {
        return $args[0] ?? null;
    }
}

afterEach(function (): void {
    StaticClassTemplateCallFrameFixture::$outerFrameAfterChild = null;
    TypePHP::clearViolations();
    TypePHP::resetConfig();
});

describe('Template Call Frame Lifecycle on Parameter Validation Errors', function () {
    describe('1. Double-Pop Bug in Report & Warn Modes (Method & Static Class Templates)', function () {
        test('preserves outer recursive call frame in report mode when inner call fails param validation', function () {
            TypePHP::setConfig([
                'on_violation' => 'report',
                'report_file' => null,
            ]);

            $fixture = new RecursiveMethodTemplateFixture();

            $result = $fixture->echoAfterRecursiveCall(
                42,
                43,
                triggerInvalidChild: true,
                returnOverride: 'violates_outer_int_return'
            );

            $violations = TypePHP::getViolations();
            $kinds = array_map(static fn ($v) => $v->kind, $violations);
            $messages = array_map(static fn ($v) => $v->message, $violations);

            expect($result)->toBe('violates_outer_int_return')
                ->and($fixture->outerFrameAfterChild)->not->toBeNull()
                ->and((string) ($fixture->outerFrameAfterChild['T'] ?? ''))->toBe('int')
                ->and(TemplateManager::getTopCallFrame(RecursiveMethodTemplateFixture::class . '::echoAfterRecursiveCall'))->toBeNull()
                ->and($kinds)->toBe(['parameter', 'return'])
                ->and($messages[0])->toContain('$second')
                ->and($messages[1])->toContain('Return value')
                ->and($messages[1])->toContain('int')
            ;
        });

        test('keeps bound template intact for return check on non-recursive param error in report mode', function () {
            TypePHP::setConfig([
                'on_violation' => 'report',
                'report_file' => null,
            ]);

            $fixture = new RecursiveMethodTemplateFixture();

            // $value binds T = string; $count = -1 violates positive-int; returnOverride = 999 violates @return T (string)
            $fixture->validateSecondParamThenReturn('hello', -1, returnOverride: 999);

            $violations = TypePHP::getViolations();
            $kinds = array_map(static fn ($v) => $v->kind, $violations);

            expect($kinds)->toBe(['parameter', 'return'])
                ->and($violations[0]->message)->toContain('$count')
                ->and($violations[1]->message)->toContain('Return value')
                ->and($violations[1]->message)->toContain('string')
                ->and(TemplateManager::getTopCallFrame(RecursiveMethodTemplateFixture::class . '::validateSecondParamThenReturn'))->toBeNull()
            ;
        });

        test('preserves outer recursive call frame in warn mode when inner call fails param validation', function () {
            TypePHP::setConfig([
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
                $fixture = new RecursiveMethodTemplateFixture();

                $fixture->echoAfterRecursiveCall(
                    42,
                    43,
                    triggerInvalidChild: true,
                    returnOverride: 'violates_outer_int_return'
                );
            } finally {
                restore_error_handler();
            }

            expect($fixture->outerFrameAfterChild)->not->toBeNull()
                ->and((string) ($fixture->outerFrameAfterChild['T'] ?? ''))->toBe('int')
                ->and(TemplateManager::getTopCallFrame(RecursiveMethodTemplateFixture::class . '::echoAfterRecursiveCall'))->toBeNull()
                ->and($warnings)->toHaveCount(2)
                ->and($warnings[0])->toContain('$second')
                ->and($warnings[1])->toContain('Return value')
                ->and($warnings[1])->toContain('int')
            ;
        });

        test('preserves outer recursive call frame for static class-template methods in report mode', function () {
            TypePHP::setConfig([
                'on_violation' => 'report',
                'report_file' => null,
            ]);

            StaticClassTemplateCallFrameFixture::pair(
                10,
                20,
                triggerInvalidChild: true,
                returnOverride: 'violates_outer_int_return'
            );

            $violations = TypePHP::getViolations();
            $kinds = array_map(static fn ($v) => $v->kind, $violations);

            expect(StaticClassTemplateCallFrameFixture::$outerFrameAfterChild)->not->toBeNull()
                ->and((string) (StaticClassTemplateCallFrameFixture::$outerFrameAfterChild['T'] ?? ''))->toBe('int')
                ->and(TemplateManager::getTopCallFrame(StaticClassTemplateCallFrameFixture::class . '::pair'))->toBeNull()
                ->and($kinds)->toBe(['parameter', 'return'])
                ->and($violations[1]->message)->toContain('Return value')
                ->and($violations[1]->message)->toContain('int')
            ;
        });
    });

    describe('2. Throw Mode Baseline & Class-Template-Only Instance Methods', function () {
        test('preserves outer recursive call frame in throw mode when inner param TypeError is caught', function () {
            $fixture = new RecursiveMethodTemplateFixture();

            expect(fn () => $fixture->echoAfterRecursiveCall(
                42,
                43,
                triggerInvalidChild: true,
                returnOverride: 'violates_outer_int_return',
                catchChildError: true
            ))->toThrow(TypeError::class);

            expect($fixture->outerFrameAfterChild)->not->toBeNull()
                ->and((string) ($fixture->outerFrameAfterChild['T'] ?? ''))->toBe('int')
                ->and(TemplateManager::getTopCallFrame(RecursiveMethodTemplateFixture::class . '::echoAfterRecursiveCall'))->toBeNull()
            ;
        });

        test('preserves instance class-template binding when recursive call throws param TypeError', function () {
            $box = new ClassTemplateOnlyInstanceFixture(123);

            expect($box->checkRecursive(456, triggerInvalidChild: true))->toBe(456);

            expect(fn () => $box->checkRecursive(
                456,
                triggerInvalidChild: true,
                returnOverride: 'violates_int_box'
            ))->toThrow(TypeError::class);
        });
    });

    describe('3. __callStatic Generic Magic Method Call Frame Cleanup', function () {
        test('does not leak template call frame across sequential __callStatic invocations', function () {
            expect(MagicStaticGenericCallFrameFixture::identity(123))->toBe(123)
                ->and(TemplateManager::getTopCallFrame(MagicStaticGenericCallFrameFixture::class . '::identity'))->toBeNull()
                ->and(MagicStaticGenericCallFrameFixture::identity('hello'))->toBe('hello')
                ->and(TemplateManager::getTopCallFrame(MagicStaticGenericCallFrameFixture::class . '::identity'))->toBeNull()
            ;
        });

        test('cleans up __callStatic magic template frame after a parameter TypeError', function () {
            expect(fn () => MagicStaticGenericCallFrameFixture::pair('first', 999))
                ->toThrow(TypeError::class)
            ;

            expect(TemplateManager::getTopCallFrame(MagicStaticGenericCallFrameFixture::class . '::pair'))->toBeNull()
                ->and(MagicStaticGenericCallFrameFixture::pair(1, 2))->toBe(1)
            ;
        });
    });
});
