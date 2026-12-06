<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\InheritanceAndAttributes;

use TypePHP\Exception\TypeError;
use TypePHP\TypePHP;

trait ContractedAliasTrait
{
    /**
     * @param positive-int $value
     *
     * @return positive-int
     */
    public function process(int $value, bool $returnNegative = false): int
    {
        return $returnNegative ? -1 : $value;
    }
}

class OverridingAliasHost
{
    use ContractedAliasTrait {
        process as strictProcess;
    }

    public function process(int $value, bool $returnNegative = false): int
    {
        return $returnNegative ? -1 : $value;
    }
}

final class ChildOverridingAliasHost extends OverridingAliasHost
{
}

trait UncontractedConflictTrait
{
    public function compute(int $value, bool $returnNegative = false): int
    {
        return $returnNegative ? -1 : $value;
    }
}

trait ContractedConflictTrait
{
    /**
     * @param positive-int $value
     *
     * @return positive-int
     */
    public function compute(int $value, bool $returnNegative = false): int
    {
        return $returnNegative ? -1 : $value;
    }
}

final class InsteadofAliasHost
{
    use UncontractedConflictTrait, ContractedConflictTrait {
        UncontractedConflictTrait::compute insteadof ContractedConflictTrait;
        ContractedConflictTrait::compute as strictCompute;
    }
}

/**
 * @template T
 */
trait SelfOutAliasTrait
{
    /**
     * @self-out self<string>
     */
    public function transition(): void
    {
    }
}

/**
 * @template T
 */
final class SelfOutAliasHost
{
    /** @use SelfOutAliasTrait<T> */
    use SelfOutAliasTrait {
        transition as toStringState;
    }

    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }

    public function transition(): void
    {
    }

    /**
     * @param T $v
     */
    public function accept(mixed $v): void
    {
    }
}

trait StaticContractedAliasTrait
{
    /**
     * @param positive-int $value
     *
     * @return positive-int
     */
    public static function make(int $value, bool $returnNegative = false): int
    {
        return $returnNegative ? -1 : $value;
    }
}

final class StaticAliasHost
{
    use StaticContractedAliasTrait {
        make as makePositive;
    }

    public static function make(int $value, bool $returnNegative = false): int
    {
        return $returnNegative ? -1 : $value;
    }
}

trait UncontractedDualAliasTrait
{
    public function execute(int $n): int
    {
        return $n;
    }
}

interface StrictExecuteAliasInterface
{
    /**
     * @param positive-int $n
     *
     * @return positive-int
     */
    public function executeStrict(int $n): int;
}

final class DualAliasInterfaceHost implements StrictExecuteAliasInterface
{
    use UncontractedDualAliasTrait {
        execute as executeStrict;
    }
}

final class ReverseOrderDualAliasHost implements StrictExecuteAliasInterface
{
    use UncontractedDualAliasTrait {
        execute as executeStrict;
    }
}

afterEach(function (): void {
    TypePHP::resetConfig();
});

describe('Trait Method Aliases & Fast-Skip / Effective-Function Caching', function () {
    test('does not bypass aliased trait @param and @return checks after uncontracted class override warms caches', function () {
        $host = new OverridingAliasHost();

        expect($host->process(-5))->toBe(-5)
            ->and($host->process(5, true))->toBe(-1)
        ;

        expect($host->strictProcess(5))->toBe(5);
        expect(fn () => $host->strictProcess(-5))->toThrow(TypeError::class);
        expect(fn () => $host->strictProcess(5, true))->toThrow(TypeError::class);
    });

    test('does not bypass aliased trait checks after insteadof conflict winner warms caches', function () {
        $host = new InsteadofAliasHost();

        expect($host->compute(-5))->toBe(-5)
            ->and($host->compute(5, true))->toBe(-1)
        ;

        expect($host->strictCompute(5))->toBe(5);
        expect(fn () => $host->strictCompute(-5))->toThrow(TypeError::class);
        expect(fn () => $host->strictCompute(5, true))->toThrow(TypeError::class);
    });

    test('does not bypass aliased trait @self-out after uncontracted override warms noSelfOutContractCache', function () {
        $host = new SelfOutAliasHost(123);

        $host->transition();
        expect(TypePHP::getGenericType($host, 'T'))->toBe('int');

        $host->toStringState();
        expect(TypePHP::getGenericType($host, 'T'))->toBe('string');

        $host->accept('now_string');
        expect(fn () => $host->accept(456))->toThrow(TypeError::class);
    });

    test('enforces contracts on static aliased trait methods when class overrides original name', function () {
        expect(StaticAliasHost::make(-5))->toBe(-5)
            ->and(StaticAliasHost::make(5, true))->toBe(-1)
        ;

        expect(StaticAliasHost::makePositive(5))->toBe(5);
        expect(fn () => StaticAliasHost::makePositive(-5))->toThrow(TypeError::class);
        expect(fn () => StaticAliasHost::makePositive(5, true))->toThrow(TypeError::class);
    });

    test('does not poison effectiveFunctionCache between original trait method and interface-contracted alias', function () {
        $host1 = new DualAliasInterfaceHost();
        expect($host1->execute(-5))->toBe(-5);
        expect($host1->executeStrict(5))->toBe(5);
        expect(fn () => $host1->executeStrict(-5))->toThrow(TypeError::class);

        $host2 = new ReverseOrderDualAliasHost();
        expect($host2->executeStrict(5))->toBe(5);
        expect(fn () => $host2->executeStrict(-5))->toThrow(TypeError::class);
        expect($host2->execute(-5))->toBe(-5);
    });

    test('resolves inherited trait method aliases on subclasses', function () {
        $child = new ChildOverridingAliasHost();

        expect($child->process(-5))->toBe(-5)
            ->and($child->strictProcess(5))->toBe(5)
        ;

        expect(fn () => $child->strictProcess(-5))->toThrow(TypeError::class);
        expect(fn () => $child->strictProcess(5, true))->toThrow(TypeError::class);
    });
});
