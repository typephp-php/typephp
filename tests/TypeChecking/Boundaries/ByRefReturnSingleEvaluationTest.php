<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;

final class ByRefReturnSlotHolder
{
    public int $slotAccessCount = 0;

    /**
     * @var array<int, mixed>
     */
    public array $slots = [0 => 10, 1 => -999];

    public int $cursor = 0;

    private int $singleSlot = 10;

    private mixed $badSlot = -5;

    public function &acquireSlot(): int
    {
        $this->slotAccessCount++;

        return $this->singleSlot;
    }

    public function &acquireBadSlot(): mixed
    {
        $this->slotAccessCount++;

        return $this->badSlot;
    }

    /**
     * @return positive-int
     */
    public function &getPositiveSlot(): int
    {
        return $this->acquireSlot();
    }

    /**
     * @return positive-int
     */
    public function &getBadPositiveSlot(): mixed
    {
        return $this->acquireBadSlot();
    }

    /**
     * @return positive-int
     */
    public function &nextArraySlot(): mixed
    {
        return $this->slots[$this->cursor++];
    }

    public function getSingleSlotValue(): int
    {
        return $this->singleSlot;
    }
}

/**
 * @param mixed $out
 *
 * @param-out positive-int $out
 *
 * @return positive-int
 */
function &byRefReturnWithParamOut(array &$backing, int &$calls, mixed &$out): int
{
    $pick = static function &() use (&$backing, &$calls, &$out): int {
        $calls++;
        $out = 77;

        return $backing[0];
    };

    return $pick();
}

describe('By-Reference Return Guard Single Evaluation & Aliasing Soundness', function () {
    test('evaluates method call in by-reference return exactly once and preserves reference aliasing', function () {
        $holder = new ByRefReturnSlotHolder();

        $ref = &$holder->getPositiveSlot();

        expect($holder->slotAccessCount)->toBe(1);
        expect($ref)->toBe(10);

        $ref = 55;
        expect($holder->getSingleSlotValue())->toBe(55);
    });

    test('evaluates failing by-reference return expression once before throwing TypeError', function () {
        $holder = new ByRefReturnSlotHolder();

        expect(fn () => $holder->getBadPositiveSlot())
            ->toThrow(TypeError::class, 'Return value must be of type positive-int')
        ;

        expect($holder->slotAccessCount)->toBe(1);
    });

    test('evaluates ArrayDimFetch side-effect index in by-reference return exactly once', function () {
        $holder = new ByRefReturnSlotHolder();

        // Slot 0 is 10 (valid), Slot 1 is -999 (invalid).
        // Double evaluation checks Slot 0 (10, passes) and returns Slot 1 (-999)!
        $ref = &$holder->nextArraySlot();

        expect($holder->cursor)->toBe(1);
        expect($ref)->toBe(10);

        $ref = 42;
        expect($holder->slots[0])->toBe(42);
    });

    test('evaluates by-reference return with @param-out once and preserves aliasing', function () {
        $backing = [15];
        $calls = 0;
        $out = null;

        $ref = &byRefReturnWithParamOut($backing, $calls, $out);

        expect($calls)->toBe(1);
        expect($out)->toBe(77);
        expect($ref)->toBe(15);

        $ref = 88;
        expect($backing[0])->toBe(88);
    });

    test('AST transformation handles non-referenceable expressions inside by-ref functions without syntax errors', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * @return positive-int
 */
function &byRefReturningSum(int $a, int $b): int
{
    return $a + $b;
}

/**
 * @return positive-int
 */
function &byRefReturningSlot(ByRefReturnSlotHolder $holder): int
{
    return $holder->acquireSlot();
}
PHP;

        $transformed = StreamWrapper::transformSource($source, __FILE__);

        expect(substr_count($transformed, '$holder->acquireSlot()'))->toBe(1);

        $tokens = StreamWrapper::getParser()->parse($transformed);
        expect($tokens)->not->toBeNull();
    });
});
