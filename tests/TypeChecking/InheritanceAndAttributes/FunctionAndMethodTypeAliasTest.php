<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\InheritanceAndAttributes;

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;

use function TypePHP\Tests\TypeChecking\InheritanceAndAttributes\produceOrderPayload as aliasedOrderProducer;

final class FnAliasShadowTarget
{
}

final class FnAliasExpectedClass
{
}

/**
 * @template T
 */
final class MethodAliasGenericBox
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }
}

/**
 * @phpstan-type SharedId positive-int
 * @phpstan-type Pair<TFirst, TSecond = TFirst> array{0: TFirst, 1: TSecond}
 */
final class AliasOriginClass
{
    /**
     * @phpstan-type LineItem array{sku: non-empty-string, qty: positive-int}
     *
     * @param LineItem $item
     *
     * @return LineItem
     */
    public function addItem(array $item): array
    {
        return $item;
    }

    /**
     * @phpstan-import-type LineItem from self::addItem
     *
     * @param list<LineItem> $items
     *
     * @return list<LineItem>
     */
    public function addItems(array $items): array
    {
        return $items;
    }
}

class ParentMethodAliasSource
{
    /**
     * @phpstan-type ParentPayload array{code: positive-int}
     *
     * @param ParentPayload $payload
     */
    public function accept(array $payload): void
    {
    }
}

final class ChildMethodAliasSource extends ParentMethodAliasSource
{
    /**
     * @phpstan-import-type ParentPayload from parent::accept as LocalParentPayload
     *
     * @param LocalParentPayload $payload
     */
    public function acceptFromParent(array $payload): void
    {
    }
}

/**
 * @phpstan-type OrderPayload array{id: positive-int, label: non-empty-string}
 * @phpstan-type GenericWrap<T> array{wrapped: T}
 * @phpstan-type RecursiveNode array{value: positive-int, children: list<RecursiveNode>}
 *
 * @return OrderPayload
 */
function produceOrderPayload(): array
{
    return ['id' => 1, 'label' => 'ok'];
}

/**
 * Forward reference: imports from function declared below in the same file.
 *
 * @phpstan-import-type ForwardShape from function forwardDefinedAliasSource
 *
 * @param ForwardShape $data
 */
function consumeForwardAlias(array $data): void
{
}

/**
 * @phpstan-type ForwardShape array{token: non-empty-string}
 *
 * @return ForwardShape
 */
function forwardDefinedAliasSource(): array
{
    return ['token' => 'abc'];
}

/**
 * Chained import: Class -> Function -> Method -> Function.
 *
 * @phpstan-import-type SharedId from AliasOriginClass as HopFuncId
 *
 * @param HopFuncId $id
 */
function chainHopFunction(int $id): int
{
    return $id;
}

final class ChainHopClass
{
    /**
     * @phpstan-import-type HopFuncId from function chainHopFunction as HopMethodId
     *
     * @param HopMethodId $id
     */
    public function hop(int $id): int
    {
        return $id;
    }
}

/**
 * @phpstan-import-type HopMethodId from ChainHopClass::hop
 *
 * @param HopMethodId $id
 */
function consumeChainedImport(int $id): int
{
    return $id;
}

/**
 * @phpstan-import-type OrderPayload from function produceOrderPayload
 * @phpstan-import-type OrderPayload from function produceOrderPayload() as RenamedOrder
 *
 * @psalm-import-type OrderPayload from function aliasedOrderProducer as UseFnOrder
 *
 * @phpstan-import-type GenericWrap from function produceOrderPayload
 * @phpstan-import-type RecursiveNode from function produceOrderPayload
 *
 * @param OrderPayload $a
 * @param RenamedOrder $b
 * @param UseFnOrder $c
 * @param GenericWrap<positive-int> $wrapped
 * @param RecursiveNode $tree
 */
function consumeFunctionImports(array $a, array $b, array $c, array $wrapped, array $tree): void
{
}

/**
 * @phpstan-import-type LineItem from AliasOriginClass::addItem
 * @phpstan-import-type LineItem from AliasOriginClass::addItem() as RenamedLineItem
 *
 * @param LineItem $a
 * @param RenamedLineItem $b
 */
function consumeMethodImports(array $a, array $b): void
{
}

/**
 * @phpstan-import-type ParentPayload from ChildMethodAliasSource::accept
 *
 * @param ParentPayload $payload
 */
function consumeInheritedMethodImport(array $payload): void
{
}

/**
 * @phpstan-type PositiveBox array{val: positive-int}
 *
 * @template T of PositiveBox = PositiveBox
 *
 * @param T $box
 *
 * @return T
 */
function functionAliasWithTemplateBound(array $box): array
{
    return $box;
}

/**
 * @phpstan-type ScopedId positive-int
 *
 * @param ScopedId $id
 */
function functionWithBodyConsumers(int $id): array
{
    /** @var ScopedId $local */
    $local = $id;

    /**
     * @param ScopedId $x
     *
     * @return ScopedId
     */
    $arrow = static fn (int $x): int => $x;

    /**
     * @phpstan-type ScopedId non-empty-string
     *
     * @param ScopedId $s
     *
     * @return ScopedId
     */
    $shadowingClosure = static function (string $s): string {
        return $s;
    };

    $anonInheriting = new class () {
        /**
         * @param ScopedId $n
         */
        public function check(int $n): int
        {
            return $n;
        }
    };

    /** @phpstan-type ScopedId non-empty-string */
    $anonShadowing = new class () {
        /**
         * @param ScopedId $s
         */
        public function check(string $s): string
        {
            return $s;
        }
    };

    return [$local, $arrow, $shadowingClosure, $anonInheriting, $anonShadowing];
}

/**
 * @phpstan-type Status 'class_only'
 * @phpstan-type Label non-empty-string
 */
final class MethodShadowingFixture
{
    /**
     * Method-level @phpstan-type shadows class-level Status!
     *
     * @phpstan-type Status 'method_only'
     *
     * @param Status $status
     *
     * @return Status
     */
    public function shadowedByLocalAlias(string $status): string
    {
        /** @var Status $local */
        $local = $status;

        return $local;
    }

    /**
     * Method-level @phpstan-import-type shadows class-level Label!
     *
     * @phpstan-import-type SharedId from AliasOriginClass as Label
     *
     * @param Label $val
     */
    public function shadowedByImportAlias(int $val): int
    {
        /** @var Label $local */
        $local = $val;

        return $local;
    }

    /**
     * Method-level alias used only in inline @var inside the method body.
     *
     * @phpstan-type BodyPositive positive-int
     */
    public function inlineVarOnlyInMethodBody(int $value): int
    {
        /** @var BodyPositive $checked */
        $checked = $value;

        return $checked;
    }

    /**
     * Method-level alias referencing a method @template T.
     *
     * @template T
     *
     * @phpstan-type Wrapped array{item: T}
     *
     * @param T $seed
     * @param Wrapped $wrapped
     *
     * @return Wrapped
     */
    public function aliasReferencingMethodTemplate(mixed $seed, array $wrapped): array
    {
        return $wrapped;
    }

    /**
     * Method-level alias shadowing a real class name (must NOT be statically eliminated).
     *
     * @phpstan-type FnAliasShadowTarget FnAliasExpectedClass
     */
    public function methodAliasShadowingClassName(): object
    {
        /** @var FnAliasShadowTarget $obj */
        $obj = new FnAliasShadowTarget();

        return $obj;
    }

    /**
     * Method-level generic alias must trigger pending generic pre-binding on new.
     *
     * @phpstan-type IntBox MethodAliasGenericBox<int>
     */
    public function methodAliasPendingGeneric(): object
    {
        /** @var IntBox $box */
        $box = new MethodAliasGenericBox('not_an_int');

        return $box;
    }

    /**
     * Sibling method must still see the class-level Status ('class_only'), never method-local aliases.
     *
     * @param Status $status
     */
    public function siblingSeesClassAlias(string $status): string
    {
        return $status;
    }
}

trait MethodAliasOriginTrait
{
    /**
     * @phpstan-type TraitStepPayload array{step: positive-int, label: non-empty-string}
     *
     * @param TraitStepPayload $payload
     */
    public function executeStep(array $payload): void
    {
    }
}

final class ClassWithAliasedTraitMethod
{
    use MethodAliasOriginTrait {
        executeStep as runAliasedStep;
    }
}

/**
 * @phpstan-import-type TraitStepPayload from ClassWithAliasedTraitMethod::runAliasedStep as ImportedTraitStep
 *
 * @param ImportedTraitStep $payload
 */
function consumeAliasedTraitMethodImport(array $payload): void
{
}

/**
 * @template TState of 'idle'|'running'|'done'
 *
 * @phpstan-type ClassPair<TFirst, TSecond = TFirst> array{0: TFirst, 1: TSecond}
 */
final class AdvancedMethodAliasFixture
{
    /**
     * Method-level generic alias composing with class-level generic alias ClassPair!
     *
     * @phpstan-type IntPair ClassPair<positive-int>
     * @phpstan-type LabeledPair<TVal> array{label: non-empty-string, pair: ClassPair<TVal>}
     *
     * @param IntPair $pair
     * @param LabeledPair<positive-int> $labeled
     *
     * @return LabeledPair<positive-int>
     */
    public function composeGenericAliases(array $pair, array $labeled): array
    {
        return $labeled;
    }

    /**
     * Method-level alias used in @param-out and @self-out!
     *
     * @phpstan-type OutBadge array{code: positive-int}
     * @phpstan-type NextState self<'running'>
     *
     * @param mixed &$badge
     *
     * @param-out OutBadge $badge
     *
     * @self-out NextState
     */
    public function transitionWithParamOut(mixed &$badge, int $code): void
    {
        $badge = ['code' => $code];
    }

    /**
     * Method-level aliases used in Generator TKey, TValue, TSend, and TReturn!
     *
     * @phpstan-type YKey non-empty-string
     * @phpstan-type YVal positive-int
     * @phpstan-type YSend 'ack'|'nack'
     * @phpstan-type YRet array{total: positive-int}
     *
     * @return \Generator<YKey, YVal, YSend, YRet>
     */
    public function streamWithMethodAliases(int $yieldVal, int $retTotal): \Generator
    {
        $sent = yield 'batch_1' => $yieldVal;

        return ['total' => $retTotal];
    }

    /**
     * Same-docblock priority: @phpstan-type > @psalm-type, and local @phpstan-type > unaliased @phpstan-import-type!
     *
     * @psalm-type PriorityVal negative-int
     *
     * @phpstan-type PriorityVal positive-int
     * @phpstan-type SharedId non-empty-string
     *
     * @phpstan-import-type SharedId from AliasOriginClass
     *
     * @param PriorityVal $num
     * @param SharedId $str
     */
    public function sameDocblockPriority(int $num, string $str): void
    {
    }

    /**
     * Method-level shape alias enforced on unset() mutations!
     *
     * @phpstan-type RemovableUser array{id: positive-int, name: non-empty-string, note?: string}
     */
    public function unsetOnMethodAlias(bool $removeRequired): array
    {
        /** @var RemovableUser $user */
        $user = ['id' => 1, 'name' => 'Alice', 'note' => 'temp'];

        unset($user['note']);

        if ($removeRequired) {
            unset($user['id']);
        }

        return $user;
    }
}

function closureOnlyAliasFactory(): callable
{
    /**
     * Outer closure declares ONLY @phpstan-type (no @param or @return of its own).
     *
     * @phpstan-type ClosureLocalPositive positive-int
     */
    return static function (int $input): array {
        /** @var ClosureLocalPositive $checkedLocal */
        $checkedLocal = $input;

        /**
         * Nested inner arrow function consumes outer closure's ClosureLocalPositive!
         *
         * @param ClosureLocalPositive $n
         *
         * @return ClosureLocalPositive
         */
        $innerArrow = static fn (int $n): int => $n;

        return [$checkedLocal, $innerArrow];
    };
}

describe('Function & Method Type Aliases and Cross-Callable Imports', function () {
    test('method-level @phpstan-type shadows class-level alias in params, returns, and inline @var while sibling methods keep class alias', function () {
        $fixture = new MethodShadowingFixture();

        expect($fixture->shadowedByLocalAlias('method_only'))->toBe('method_only')
            ->and($fixture->siblingSeesClassAlias('class_only'))->toBe('class_only')
        ;

        expect(fn () => $fixture->shadowedByLocalAlias('class_only'))
            ->toThrow(TypeError::class, "'method_only'")
        ;

        expect(fn () => $fixture->siblingSeesClassAlias('method_only'))
            ->toThrow(TypeError::class, "'class_only'")
        ;
    });

    test('method-level @phpstan-import-type shadows class-level alias in params and inline @var', function () {
        $fixture = new MethodShadowingFixture();

        expect($fixture->shadowedByImportAlias(10))->toBe(10);
        expect(fn () => $fixture->shadowedByImportAlias(-1))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('resolves method-level @phpstan-type inside inline @var in method body', function () {
        $fixture = new MethodShadowingFixture();

        expect($fixture->inlineVarOnlyInMethodBody(5))->toBe(5);
        expect(fn () => $fixture->inlineVarOnlyInMethodBody(0))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('supports method-level alias referencing method @template and function alias used as @template bound/default', function () {
        $fixture = new MethodShadowingFixture();

        expect($fixture->aliasReferencingMethodTemplate(42, ['item' => 99]))->toBe(['item' => 99]);
        expect(fn () => $fixture->aliasReferencingMethodTemplate(42, ['item' => 'wrong']))
            ->toThrow(TypeError::class, 'int')
        ;

        expect(functionAliasWithTemplateBound(['val' => 7]))->toBe(['val' => 7]);
        expect(fn () => functionAliasWithTemplateBound(['val' => -3]))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('propagates enclosing function aliases into inline @var, closures, arrow functions, and anonymous classes with inner shadowing', function () {
        [$local, $arrow, $shadowingClosure, $anonInheriting, $anonShadowing] = functionWithBodyConsumers(10);

        expect($local)->toBe(10)
            ->and($arrow(5))->toBe(5)
            ->and($shadowingClosure('ok'))->toBe('ok')
            ->and($anonInheriting->check(3))->toBe(3)
            ->and($anonShadowing->check('hi'))->toBe('hi')
        ;

        expect(fn () => $arrow(-1))->toThrow(TypeError::class, 'positive-int');
        expect(fn () => $shadowingClosure(''))->toThrow(TypeError::class, 'non-empty-string');
        expect(fn () => $anonInheriting->check(0))->toThrow(TypeError::class, 'positive-int');
        expect(fn () => $anonShadowing->check(''))->toThrow(TypeError::class, 'non-empty-string');
    });

    test('does not falsely eliminate new ClassName() or skip pending generic binding for method-level aliases', function () {
        $fixture = new MethodShadowingFixture();

        expect(fn () => $fixture->methodAliasShadowingClassName())
            ->toThrow(TypeError::class, 'FnAliasExpectedClass')
        ;

        expect(fn () => $fixture->methodAliasPendingGeneric())
            ->toThrow(TypeError::class)
        ;
    });

    test('imports plain, generic, recursive, renamed, and use-function aliased types from functions via from function', function () {
        $validOrder = ['id' => 1, 'label' => 'ok'];
        $validWrap = ['wrapped' => 5];
        $validTree = ['value' => 1, 'children' => [['value' => 2, 'children' => []]]];

        consumeFunctionImports($validOrder, $validOrder, $validOrder, $validWrap, $validTree);

        expect(fn () => consumeFunctionImports(['id' => -1, 'label' => 'ok'], $validOrder, $validOrder, $validWrap, $validTree))
            ->toThrow(TypeError::class, 'positive-int')
        ;
        expect(fn () => consumeFunctionImports($validOrder, ['id' => 1, 'label' => ''], $validOrder, $validWrap, $validTree))
            ->toThrow(TypeError::class, 'non-empty-string')
        ;
        expect(fn () => consumeFunctionImports($validOrder, $validOrder, ['id' => 0, 'label' => 'ok'], $validWrap, $validTree))
            ->toThrow(TypeError::class, 'positive-int')
        ;
        expect(fn () => consumeFunctionImports($validOrder, $validOrder, $validOrder, ['wrapped' => -2], $validTree))
            ->toThrow(TypeError::class, 'positive-int')
        ;
        expect(fn () => consumeFunctionImports($validOrder, $validOrder, $validOrder, $validWrap, ['value' => 1, 'children' => [['value' => 0, 'children' => []]]]))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('supports forward-referenced from function imports in the same file', function () {
        consumeForwardAlias(['token' => 'secret']);

        expect(fn () => consumeForwardAlias(['token' => '']))
            ->toThrow(TypeError::class, 'non-empty-string')
        ;
    });

    test('imports type aliases from class methods via Class::method, self::method, parent::method, and inherited methods', function () {
        $origin = new AliasOriginClass();
        $validItem = ['sku' => 'ABC', 'qty' => 2];

        expect($origin->addItems([$validItem]))->toBe([$validItem]);
        expect(fn () => $origin->addItems([['sku' => 'ABC', 'qty' => 0]]))
            ->toThrow(TypeError::class, 'positive-int')
        ;

        consumeMethodImports($validItem, $validItem);
        expect(fn () => consumeMethodImports(['sku' => '', 'qty' => 2], $validItem))
            ->toThrow(TypeError::class, 'non-empty-string')
        ;
        expect(fn () => consumeMethodImports($validItem, ['sku' => 'ABC', 'qty' => -1]))
            ->toThrow(TypeError::class, 'positive-int')
        ;

        $child = new ChildMethodAliasSource();
        $child->acceptFromParent(['code' => 10]);
        expect(fn () => $child->acceptFromParent(['code' => -5]))
            ->toThrow(TypeError::class, 'positive-int')
        ;

        consumeInheritedMethodImport(['code' => 10]);
        expect(fn () => consumeInheritedMethodImport(['code' => 0]))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('supports chained cross-kind imports across Class -> Function -> Method -> Function', function () {
        expect(consumeChainedImport(42))->toBe(42);
        expect(fn () => consumeChainedImport(-1))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('eliminates statically proven checks when local alias is imported from function or method in AST', function () {
        $source = <<<'PHP'
<?php

namespace App\FnMethodElim;

/**
 * @phpstan-type PosId positive-int
 */
function idSource(): int { return 1; }

/**
 * @phpstan-import-type PosId from function idSource
 * @return PosId
 */
function provenReturn(): int
{
    return 42;
}

/**
 * @phpstan-import-type PosId from function idSource
 * @return PosId
 */
function unprovenReturn(int $n): int
{
    return $n;
}
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_fn_alias_elim.php');

        expect($transformed)->toContain('function provenReturn(): int' . "\n" . '{' . "\n" . '    return 42;')
            ->and($transformed)->toContain('RuntimeTypeChecker::checkReturn')
        ;
    });

    test('composes method-level plain and generic aliases with class-level generic aliases', function () {
        $fixture = new AdvancedMethodAliasFixture();
        $validLabeled = ['label' => 'scores', 'pair' => [10, 20]];

        expect($fixture->composeGenericAliases([1, 2], $validLabeled))->toBe($validLabeled);

        expect(fn () => $fixture->composeGenericAliases([1, -2], $validLabeled))
            ->toThrow(TypeError::class, 'positive-int')
        ;

        expect(fn () => $fixture->composeGenericAliases([1, 2], ['label' => 'scores', 'pair' => [10, 0]]))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('enforces method-level aliases in @param-out, @self-out, and Generator yield/send/return contracts', function () {
        /** @var AdvancedMethodAliasFixture<'idle'> $fixture */
        $fixture = new AdvancedMethodAliasFixture();

        $badge = null;
        $fixture->transitionWithParamOut($badge, 42);
        expect($badge)->toBe(['code' => 42])
            ->and(\TypePHP\TypePHP::getGenericType($fixture))->toBe("'running'")
        ;

        expect(fn () => $fixture->transitionWithParamOut($badge, -1))
            ->toThrow(TypeError::class, 'positive-int')
        ;

        $gen = $fixture->streamWithMethodAliases(10, 100);
        expect($gen->current())->toBe(10);
        $gen->send('ack');
        expect($gen->getReturn())->toBe(['total' => 100]);

        $badYieldGen = $fixture->streamWithMethodAliases(-5, 100);
        expect(fn () => $badYieldGen->current())->toThrow(TypeError::class, 'positive-int');

        $badSendGen = $fixture->streamWithMethodAliases(10, 100);
        $badSendGen->current();
        expect(fn () => $badSendGen->send('invalid_ack'))->toThrow(TypeError::class, "'ack'");

        $badRetGen = $fixture->streamWithMethodAliases(10, 0);
        $badRetGen->current();
        expect(fn () => $badRetGen->send('ack'))->toThrow(TypeError::class, 'positive-int');
    });

    test('enforces same-docblock priority (@phpstan-type over @psalm-type and local @phpstan-type over unaliased @phpstan-import-type)', function () {
        $fixture = new AdvancedMethodAliasFixture();

        $fixture->sameDocblockPriority(10, 'hello');

        expect(fn () => $fixture->sameDocblockPriority(-5, 'hello'))
            ->toThrow(TypeError::class, 'positive-int')
        ;

        expect(fn () => $fixture->sameDocblockPriority(10, ''))
            ->toThrow(TypeError::class, 'non-empty-string')
        ;
    });

    test('propagates closure-only @phpstan-type into inline @var and nested inner closures', function () {
        $outer = closureOnlyAliasFactory();
        [$checkedLocal, $innerArrow] = $outer(25);

        expect($checkedLocal)->toBe(25)
            ->and($innerArrow(7))->toBe(7)
        ;

        expect(fn () => $outer(0))->toThrow(TypeError::class, 'positive-int');
        expect(fn () => $innerArrow(-3))->toThrow(TypeError::class, 'positive-int');
    });

    test('imports method-level aliases from aliased trait methods via from Class::aliasedMethod', function () {
        consumeAliasedTraitMethodImport(['step' => 1, 'label' => 'init']);

        expect(fn () => consumeAliasedTraitMethodImport(['step' => 0, 'label' => 'init']))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('enforces unset() pre-validation on method-scoped array shape aliases', function () {
        $fixture = new AdvancedMethodAliasFixture();

        expect($fixture->unsetOnMethodAlias(false))->toBe(['id' => 1, 'name' => 'Alice']);
        expect(fn () => $fixture->unsetOnMethodAlias(true))
            ->toThrow(TypeError::class, "missing required key 'id'")
        ;
    });
});
