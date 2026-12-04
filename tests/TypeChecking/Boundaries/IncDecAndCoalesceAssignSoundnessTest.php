<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;

/**
 * @param non-empty-string $code
 */
function incNonEmptyString(string $code): string
{
    /** @var non-empty-string $local */
    $local = $code;
    $local++;

    return $local;
}

/**
 * @param non-empty-string $code
 *
 * @return array{old: non-empty-string, new: non-empty-string}
 */
function postIncStringWithReturn(string $code): array
{
    /** @var non-empty-string $local */
    $local = $code;
    $old = $local++;

    return ['old' => $old, 'new' => $local];
}

/**
 * @param ?positive-int $val
 */
function decNullablePositiveInt(?int $val): ?int
{
    /** @var ?positive-int $local */
    $local = $val;
    $local--;

    return $local;
}

/**
 * @param ?positive-int $val
 */
function incNullablePositiveInt(?int $val): int
{
    /** @var ?positive-int $local */
    $local = $val;
    $local++;

    return $local;
}

function incBoolVar(bool $flag): bool
{
    /** @var bool $local */
    $local = $flag;
    $local++;

    return $local;
}

/**
 * @param positive-int $n
 */
function decPositiveIntToZero(int $n): int
{
    /** @var positive-int $local */
    $local = $n;
    $local--;

    return $local;
}

final class CoalesceReadonlyPropertyFixture
{
    /**
     * @var positive-int
     */
    public readonly ?int $id;

    /**
     * @var ?positive-int
     */
    public ?int $count = null;

    public int $setCount = 0;

    public function __construct(?int $initialId = null, ?int $initialCount = null)
    {
        if ($initialId !== null) {
            $this->id = $initialId;
        }
        $this->count = $initialCount;
    }

    public function coalesceReadonlyId(int $fallback): int
    {
        return $this->id ??= $fallback;
    }

    public function coalesceCount(callable $factory): ?int
    {
        return $this->count ??= $factory();
    }

    public function coalesceWithSideEffectTarget(callable $getSelf, int $fallback): ?int
    {
        return ($getSelf())->count ??= $fallback;
    }
}

describe('Increment/Decrement and Coalesce-Assign (??=) Semantic Preservation', function () {
    describe('++ / -- preserves native PHP semantics for strings, null, and bools', function () {
        test('increments alphanumeric strings instead of crashing with string + int TypeError', function () {
            $a = null;
            $z = null;
            $item = null;
            $post = null;

            set_error_handler(static fn (int $errno): bool => $errno === E_DEPRECATED, E_DEPRECATED);

            try {
                $a = incNonEmptyString('a');
                $z = incNonEmptyString('z');
                $item = incNonEmptyString('item09');
                $post = postIncStringWithReturn('a');
            } finally {
                restore_error_handler();
            }

            expect($a)->toBe('b');
            expect($z)->toBe('aa');
            expect($item)->toBe('item10');
            expect($post)->toBe(['old' => 'a', 'new' => 'b']);
        });

        test('preserves null on decrement instead of converting null into -1', function () {
            $result = null;
            set_error_handler(static fn (int $errno): bool => $errno === E_DEPRECATED, E_DEPRECATED);

            try {
                $result = decNullablePositiveInt(null);
            } finally {
                restore_error_handler();
            }

            expect($result)->toBeNull();
            expect(incNullablePositiveInt(null))->toBe(1);
        });

        test('preserves bool on increment instead of coercing bool + 1 to int(2)', function () {
            $result = null;
            set_error_handler(static fn (int $errno): bool => $errno === E_DEPRECATED, E_DEPRECATED);

            try {
                $result = incBoolVar(true);
            } finally {
                restore_error_handler();
            }

            expect($result)->toBeTrue();
        });

        test('still catches genuine contract violations on decremented integers', function () {
            expect(fn () => decPositiveIntToZero(1))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });
    });

    describe('??= (Coalesce-Assign) preserves short-circuiting and non-reassignment semantics', function () {
        test('does not rewrite already-initialized readonly property on ??=', function () {
            $obj = new CoalesceReadonlyPropertyFixture(initialId: 10);

            expect($obj->coalesceReadonlyId(20))->toBe(10);
            expect($obj->id)->toBe(10);
        });

        test('initializes uninitialized readonly property on ??= and validates contract', function () {
            $obj = new CoalesceReadonlyPropertyFixture();
            expect($obj->coalesceReadonlyId(25))->toBe(25);
            expect($obj->id)->toBe(25);

            $obj2 = new CoalesceReadonlyPropertyFixture();
            expect(fn () => $obj2->coalesceReadonlyId(-5))
                ->toThrow(TypeError::class, 'must be of type positive-int')
            ;
        });

        test('does not evaluate RHS factory when target is already non-null, and enforces contract when null', function () {
            $obj = new CoalesceReadonlyPropertyFixture(initialCount: 7);
            $calls = 0;

            $res = $obj->coalesceCount(function () use (&$calls): int {
                $calls++;

                return 99;
            });

            expect($res)->toBe(7);
            expect($calls)->toBe(0);

            $nullObj = new CoalesceReadonlyPropertyFixture(initialCount: null);
            expect(function () use ($nullObj, &$calls): void {
                $nullObj->coalesceCount(function () use (&$calls): int {
                    $calls++;

                    return -3;
                });
            })->toThrow(TypeError::class, 'must be of type positive-int');

            expect($calls)->toBe(1);
        });

        test('does not trigger PHP 8.4 property set hook when hooked property is already non-null on ??=', function () {
            if (\PHP_VERSION_ID < 80400) {
                expect(true)->toBeTrue();

                return;
            }

            $baseTmp = sys_get_temp_dir() . '/typephp_coalesce_hook_' . uniqid('', true);
            mkdir($baseTmp, 0777, true);
            $realBase = realpath($baseTmp);
            $tmpDir = str_replace('\\', '/', $realBase !== false ? $realBase : $baseTmp);
            $scriptPath = $tmpDir . '/hook_coalesce.php';

            file_put_contents($scriptPath, <<<'PHP'
<?php

declare(strict_types=1);

final class HookedCoalesceFixture
{
    public int $setCalls = 0;

    /** @var ?positive-int */
    public ?int $score = 10 {
        set (?int $val) {
            $this->setCalls++;
            $this->score = $val;
        }
    }

    public function coalesceScore(int $fallback): ?int
    {
        return $this->score ??= $fallback;
    }
}

$obj = new HookedCoalesceFixture();
$afterNonNull = $obj->coalesceScore(20);
$setsAfterNonNull = $obj->setCalls;

$obj->score = null;
$setsAfterReset = $obj->setCalls;
$afterNull = $obj->coalesceScore(30);
$setsAfterAssign = $obj->setCalls;

return [
    'afterNonNull' => $afterNonNull,
    'setsAfterNonNull' => $setsAfterNonNull,
    'setsAfterReset' => $setsAfterReset,
    'afterNull' => $afterNull,
    'setsAfterAssign' => $setsAfterAssign,
];
PHP);

            $currentIncludes = TypePHP\Internal\Util\Config::get()['include'] ?? [];
            $includes = \is_array($currentIncludes) ? $currentIncludes : [];
            $includes[] = $tmpDir . '/**';
            TypePHP\Internal\Util\Config::set(['include' => $includes]);

            try {
                /** @var array{afterNonNull: ?int, setsAfterNonNull: int, setsAfterReset: int, afterNull: ?int, setsAfterAssign: int} $res */
                $res = require $scriptPath;

                expect($res['afterNonNull'])->toBe(10);
                expect($res['setsAfterNonNull'])->toBe(0);
                expect($res['setsAfterReset'])->toBe(1);
                expect($res['afterNull'])->toBe(30);
                expect($res['setsAfterAssign'])->toBe(2);
            } finally {
                TypePHP\Internal\Util\Config::reset();
                @unlink($scriptPath);
                @rmdir($tmpDir);
            }
        });

        test('evaluates impure target base once on ??= and preserves valid operator precedence in compound expressions', function () {
            $obj = new CoalesceReadonlyPropertyFixture(initialCount: null);
            $targetCalls = 0;

            $res = $obj->coalesceWithSideEffectTarget(function () use ($obj, &$targetCalls): CoalesceReadonlyPropertyFixture {
                $targetCalls++;

                return $obj;
            }, 15);

            expect($targetCalls)->toBe(1);
            expect($res)->toBe(15);
            expect($obj->count)->toBe(15);

            $source = <<<'PHP'
<?php

declare(strict_types=1);

function testCoalescePrecedence(): int
{
    /** @var ?int $x */
    $x = null;

    return ($x ??= 5) + 1;
}
PHP;

            $transformed = StreamWrapper::transformSource($source, __FILE__);
            $tokens = StreamWrapper::getParser()->parse($transformed);
            expect($tokens)->not->toBeNull();
            expect($transformed)->toContain('?? ($x =');
        });
    });
});
