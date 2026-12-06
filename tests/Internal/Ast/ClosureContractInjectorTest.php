<?php

declare(strict_types=1);

use PhpParser\Comment\Doc;
use PhpParser\Node;
use TypePHP\Internal\Ast\ClosureContractInjector;
use TypePHP\Internal\Ast\TypePHPPrinter;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;

describe('ClosureContractInjector Unit Tests', function () {
    beforeEach(function () {
        Config::reset();
    });

    afterEach(function () {
        Config::reset();
    });

    describe('Closure Block Injections', function () {
        test('injects descriptor, setupClosureScope, and checkClosureReturn for Closure with @param and @return', function () {
            $doc = new Doc('/** @param positive-int $id @return non-empty-string */');

            $closure = new Node\Expr\Closure([
                'params' => [
                    new Node\Param(new Node\Expr\Variable('id'), null, new Node\Identifier('int')),
                ],
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Expr\Variable('name')),
                ],
            ]);

            ClosureContractInjector::inject($closure, $doc, null, __FILE__, 'App', 1);

            $printed = (new TypePHPPrinter())->prettyPrint($closure->stmts);

            expect($closure->stmts[0])->toBeInstanceOf(Node\Stmt\Expression::class)
                ->and($closure->stmts[0]->getAttribute('typephp_injected'))->toBeTrue()
                ->and($closure->stmts[0]->expr)->toBeInstanceOf(Node\Expr\Assign::class)
                ->and($closure->stmts[0]->expr->var->name)->toBe('_typephpClosureDesc')
                ->and($printed)->toContain('RuntimeTypeChecker::setupClosureScope')
                ->and($printed)->toContain('RuntimeTypeChecker::checkClosureReturn')
            ;
        });

        test('hoists _typephpArgs when Closure has parameter-dependent conditional @return', function () {
            $doc = new Doc('/** @param int $id @return ($id is positive-int ? non-empty-string : string) */');

            $closure = new Node\Expr\Closure([
                'params' => [
                    new Node\Param(new Node\Expr\Variable('id'), null, new Node\Identifier('int')),
                ],
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Expr\Variable('out')),
                ],
            ]);

            ClosureContractInjector::inject($closure, $doc, null, __FILE__, 'App', 1);

            expect($closure->stmts[0]->expr->var->name)->toBe('_typephpClosureDesc')
                ->and($closure->stmts[1])->toBeInstanceOf(Node\Stmt\Expression::class)
                ->and($closure->stmts[1]->getAttribute('typephp_injected'))->toBeTrue()
                ->and($closure->stmts[1]->expr)->toBeInstanceOf(Node\Expr\Assign::class)
                ->and($closure->stmts[1]->expr->var->name)->toBe('_typephpArgs')
                ->and($closure->stmts[2])->toBeInstanceOf(Node\Stmt\If_::class)
            ;
        });

        test('injects guarded wrapClosureCallable and wrapClosureIterable for nullable callable and iterable params', function () {
            $doc = new Doc('/** @param (callable(int): positive-int)|null $cb @param iterable<positive-int> $items */');

            $closure = new Node\Expr\Closure([
                'params' => [
                    new Node\Param(new Node\Expr\Variable('cb'), new Node\Expr\ConstFetch(new Node\Name('null')), new Node\NullableType(new Node\Identifier('callable'))),
                    new Node\Param(new Node\Expr\Variable('items'), null, new Node\Identifier('iterable')),
                ],
                'stmts' => [],
            ]);

            ClosureContractInjector::inject($closure, $doc, null, __FILE__, 'App', 1);

            $printed = (new TypePHPPrinter())->prettyPrint($closure->stmts);

            expect($printed)->toContain('RuntimeTypeChecker::wrapClosureCallable')
                ->and($printed)->toContain('$cb !== null')
                ->and($printed)->toContain('RuntimeTypeChecker::wrapClosureIterable')
                ->and($printed)->toContain('$items instanceof \Traversable')
            ;
        });

        test('omits descriptor and runtime checks when Closure has only statically proven return or mixed return', function () {
            $provenDoc = new Doc('/** @return positive-int */');
            $provenClosure = new Node\Expr\Closure([
                'stmts' => [new Node\Stmt\Return_(new Node\Scalar\LNumber(42))],
            ]);

            ClosureContractInjector::inject($provenClosure, $provenDoc, null, __FILE__, 'App', 1);

            expect(\count($provenClosure->stmts))->toBe(1)
                ->and($provenClosure->stmts[0])->toBeInstanceOf(Node\Stmt\Return_::class)
                ->and($provenClosure->stmts[0]->expr)->toBeInstanceOf(Node\Scalar\LNumber::class)
            ;

            $mixedDoc = new Doc('/** @return mixed */');
            $mixedClosure = new Node\Expr\Closure([
                'stmts' => [new Node\Stmt\Return_(new Node\Expr\Variable('val'))],
            ]);

            ClosureContractInjector::inject($mixedClosure, $mixedDoc, null, __FILE__, 'App', 2);

            expect(\count($mixedClosure->stmts))->toBe(1)
                ->and($mixedClosure->stmts[0]->expr)->toBeInstanceOf(Node\Expr\Variable::class)
            ;
        });

        test('skips setupClosureScope when native param types satisfy @param while still checking dynamic @return', function () {
            $doc = new Doc('/** @param int $x @return positive-int */');
            $closure = new Node\Expr\Closure([
                'params' => [
                    new Node\Param(new Node\Expr\Variable('x'), null, new Node\Identifier('int')),
                ],
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Expr\Variable('x')),
                ],
            ]);

            ClosureContractInjector::inject($closure, $doc, null, __FILE__, 'App', 1);

            $printed = (new TypePHPPrinter())->prettyPrint($closure->stmts);

            expect($printed)->not()->toContain('setupClosureScope')
                ->and($printed)->toContain('_typephpClosureDesc')
                ->and($printed)->toContain('checkClosureReturn')
            ;
        });

        test('handles native : never, native : void, by-ref return, implicit trailing return, and @param-out', function () {
            $neverDoc = new Doc('/** @param positive-int $code @return never */');
            $neverClosure = new Node\Expr\Closure([
                'params' => [new Node\Param(new Node\Expr\Variable('code'), null, new Node\Identifier('int'))],
                'returnType' => new Node\Identifier('never'),
                'stmts' => [new Node\Stmt\Expression(new Node\Expr\Exit_())],
            ]);

            ClosureContractInjector::inject($neverClosure, $neverDoc, null, __FILE__, 'App', 1);
            $neverPrinted = (new TypePHPPrinter())->prettyPrint($neverClosure->stmts);
            expect($neverPrinted)->toContain('setupClosureScope')
                ->and($neverPrinted)->not()->toContain('checkClosureReturn')
            ;

            $voidDoc = new Doc('/** @return void */');
            $voidClosure = new Node\Expr\Closure([
                'returnType' => new Node\Identifier('void'),
                'stmts' => [new Node\Stmt\Return_(null)],
            ]);

            ClosureContractInjector::inject($voidClosure, $voidDoc, null, __FILE__, 'App', 2);
            expect($voidClosure->stmts[1])->toBeInstanceOf(Node\Stmt\If_::class)
                ->and($voidClosure->stmts[2])->toBeInstanceOf(Node\Stmt\Return_::class)
                ->and($voidClosure->stmts[2]->expr)->toBeNull()
            ;

            $byRefDoc = new Doc('/** @return positive-int */');
            $byRefClosure = new Node\Expr\Closure([
                'byRef' => true,
                'stmts' => [new Node\Stmt\Return_(new Node\Expr\Variable('ref'))],
            ]);

            ClosureContractInjector::inject($byRefClosure, $byRefDoc, null, __FILE__, 'App', 3);
            $byRefPrinted = (new TypePHPPrinter())->prettyPrint($byRefClosure->stmts);
            expect($byRefPrinted)->toContain('checkClosureReturn')
                ->and(end($byRefClosure->stmts))->toBeInstanceOf(Node\Stmt\Return_::class)
                ->and(end($byRefClosure->stmts)->expr)->toBeInstanceOf(Node\Expr\Variable::class)
            ;

            $implicitDoc = new Doc('/** @return non-empty-string */');
            $implicitClosure = new Node\Expr\Closure([
                'stmts' => [new Node\Stmt\Expression(new Node\Expr\Variable('x'))],
            ]);

            ClosureContractInjector::inject($implicitClosure, $implicitDoc, null, __FILE__, 'App', 4);
            $lastStmt = end($implicitClosure->stmts);
            expect($lastStmt)->toBeInstanceOf(Node\Stmt\Return_::class)
                ->and($lastStmt->getAttribute('typephp_injected'))->toBeTrue()
            ;

            $paramOutDoc = new Doc("/**\n * @param mixed &\$out\n * @param-out positive-int \$out\n */");
            $paramOutClosure = new Node\Expr\Closure([
                'params' => [new Node\Param(new Node\Expr\Variable('out'), null, null, true)],
                'stmts' => [new Node\Stmt\Expression(new Node\Expr\Assign(new Node\Expr\Variable('out'), new Node\Scalar\LNumber(5)))],
            ]);

            ClosureContractInjector::inject($paramOutClosure, $paramOutDoc, null, __FILE__, 'App', 5);
            $paramOutPrinted = (new TypePHPPrinter())->prettyPrint($paramOutClosure->stmts);
            expect($paramOutPrinted)->toContain('RuntimeTypeChecker::checkClosureParamOut');
        });
    });

    describe('Closure Generator Wrapping', function () {
        test('wraps yield, yield from, send, generator return, and @param-out when elimination is disabled', function () {
            Config::set(['eliminate_statically_proven_checks' => false]);

            $doc = new Doc("/**\n * @param mixed &\$out\n * @param-out positive-int \$out\n * @return Generator<string, positive-int, non-empty-string, bool>\n */");
            $closure = new Node\Expr\Closure([
                'params' => [new Node\Param(new Node\Expr\Variable('out'), null, null, true)],
                'stmts' => [
                    new Node\Stmt\Expression(new Node\Expr\Yield_(new Node\Scalar\LNumber(10), new Node\Scalar\String_('k'))),
                    new Node\Stmt\Expression(new Node\Expr\YieldFrom(new Node\Expr\Array_())),
                    new Node\Stmt\Return_(new Node\Expr\ConstFetch(new Node\Name('true'))),
                ],
            ]);

            ClosureContractInjector::inject($closure, $doc, null, __FILE__, 'App', 1);

            $printed = (new TypePHPPrinter())->prettyPrint($closure->stmts);

            expect($printed)->toContain('RuntimeTypeChecker::checkClosureYield')
                ->and($printed)->toContain('RuntimeTypeChecker::checkClosureSend')
                ->and($printed)->toContain('RuntimeTypeChecker::wrapClosureIterable')
                ->and($printed)->toContain('RuntimeTypeChecker::checkClosureGeneratorReturn')
                ->and($printed)->toContain('RuntimeTypeChecker::checkClosureParamOut')
            ;
        });

        test('eliminates statically proven yields and yield from on standalone generator Closure', function () {
            $doc = new Doc('/** @return Generator<int, positive-int> */');
            $closure = new Node\Expr\Closure([
                'stmts' => [
                    new Node\Stmt\Expression(new Node\Expr\Yield_(new Node\Scalar\LNumber(10))),
                    new Node\Stmt\Expression(new Node\Expr\YieldFrom(new Node\Expr\Array_([
                        new Node\ArrayItem(new Node\Scalar\LNumber(1)),
                        new Node\ArrayItem(new Node\Scalar\LNumber(2)),
                    ]))),
                ],
            ]);

            ClosureContractInjector::inject($closure, $doc, null, __FILE__, 'App', 1);

            $printed = (new TypePHPPrinter())->prettyPrint($closure->stmts);

            expect($printed)->not()->toContain('_typephpClosureDesc')
                ->and($printed)->not()->toContain('checkClosureYield')
                ->and($printed)->not()->toContain('checkClosureSend')
                ->and($printed)->not()->toContain('wrapClosureIterable')
                ->and($printed)->not()->toContain('checkClosureGeneratorReturn')
            ;
        });

        test('bypasses already wrapped yield, yield from, and var-wrapped return nodes', function () {
            $yield = new Node\Expr\Yield_(new Node\Expr\Variable('v'));
            $yield->setAttribute('typephp_wrapped', true);

            $yieldFrom = new Node\Expr\YieldFrom(new Node\Expr\Variable('src'));
            $yieldFrom->setAttribute('typephp_wrapped', true);

            $genDoc = new Doc('/** @return Generator<int, positive-int> */');
            $genClosure = new Node\Expr\Closure([
                'stmts' => [
                    new Node\Stmt\Expression($yield),
                    new Node\Stmt\Expression($yieldFrom),
                ],
            ]);

            ClosureContractInjector::inject($genClosure, $genDoc, null, __FILE__, 'App', 1);
            $genPrinted = (new TypePHPPrinter())->prettyPrint($genClosure->stmts);
            expect($genPrinted)->not()->toContain('checkClosureYield')
                ->and($genPrinted)->not()->toContain('wrapClosureIterable')
            ;

            $ret = new Node\Stmt\Return_(new Node\Expr\Variable('alreadyChecked'));
            $ret->setAttribute('typephp_var_wrapped', true);
            $retDoc = new Doc('/** @return positive-int */');
            $retClosure = new Node\Expr\Closure([
                'stmts' => [$ret],
            ]);

            ClosureContractInjector::inject($retClosure, $retDoc, null, __FILE__, 'App', 2);
            expect($retClosure->stmts[0]->expr)->toBeInstanceOf(Node\Expr\Variable::class);
        });
    });

    describe('ArrowFunction Injections', function () {
        test('wraps ArrowFunction expr with setupClosureScope and checkClosureReturn sharing _typephpClosureDesc', function () {
            $doc = new Doc('/** @param positive-int $x @return non-empty-string */');
            $arrow = new Node\Expr\ArrowFunction([
                'params' => [new Node\Param(new Node\Expr\Variable('x'), null, new Node\Identifier('int'))],
                'expr' => new Node\Expr\Variable('res'),
            ]);

            ClosureContractInjector::inject($arrow, $doc, null, __FILE__, 'App', 1);

            $printed = (new TypePHPPrinter())->prettyPrintExpr($arrow);

            expect($arrow->expr)->toBeInstanceOf(Node\Expr\Ternary::class)
                ->and($printed)->toContain('RuntimeTypeChecker::setupClosureScope')
                ->and($printed)->toContain('$_typephpClosureDesc = [')
                ->and($printed)->toContain('RuntimeTypeChecker::checkClosureReturn')
            ;
        });

        test('wraps callable, iterable, and @param-out contracts inside ArrowFunction expression', function () {
            $doc = new Doc('/** @param callable(int): positive-int $cb @param iterable<positive-int> $items @param-out positive-int $out */');
            $arrow = new Node\Expr\ArrowFunction([
                'params' => [
                    new Node\Param(new Node\Expr\Variable('cb'), null, new Node\Identifier('callable')),
                    new Node\Param(new Node\Expr\Variable('items'), null, new Node\Identifier('iterable')),
                    new Node\Param(new Node\Expr\Variable('out'), null, null, true),
                ],
                'expr' => new Node\Expr\FuncCall(new Node\Expr\Variable('cb'), [new Node\Arg(new Node\Scalar\LNumber(1))]),
            ]);

            ClosureContractInjector::inject($arrow, $doc, null, __FILE__, 'App', 1);

            $printed = (new TypePHPPrinter())->prettyPrintExpr($arrow);

            expect($printed)->toContain('RuntimeTypeChecker::wrapClosureCallable')
                ->and($printed)->toContain('RuntimeTypeChecker::wrapClosureIterable')
                ->and($printed)->toContain('RuntimeTypeChecker::checkClosureParamOut')
            ;
        });

        test('skips by-ref ArrowFunction and statically proven literal-return ArrowFunction', function () {
            $byRefDoc = new Doc('/** @param positive-int $x @return positive-int */');
            $byRefArrow = new Node\Expr\ArrowFunction([
                'byRef' => true,
                'params' => [new Node\Param(new Node\Expr\Variable('x'), null, new Node\Identifier('int'))],
                'expr' => new Node\Expr\Variable('x'),
            ]);

            ClosureContractInjector::inject($byRefArrow, $byRefDoc, null, __FILE__, 'App', 1);
            expect($byRefArrow->expr)->toBeInstanceOf(Node\Expr\Variable::class);

            $provenDoc = new Doc('/** @return positive-int */');
            $provenArrow = new Node\Expr\ArrowFunction([
                'expr' => new Node\Scalar\LNumber(42),
            ]);

            ClosureContractInjector::inject($provenArrow, $provenDoc, null, __FILE__, 'App', 2);
            expect($provenArrow->expr)->toBeInstanceOf(Node\Scalar\LNumber::class);
        });
    });

    describe('Class Context, $thisArg Resolution, Ignore Tags & Zero Line-Number Drift', function () {
        test('resolves $thisArg safely for standalone, static-in-class, non-static-in-class, and anonymous class closures', function () {
            $doc = new Doc('/** @param positive-int $x */');

            $standalone = new Node\Expr\ArrowFunction([
                'params' => [new Node\Param(new Node\Expr\Variable('x'))],
                'expr' => new Node\Expr\Variable('x'),
            ]);
            ClosureContractInjector::inject($standalone, $doc, null, __FILE__, 'App', 1);
            expect((new TypePHPPrinter())->prettyPrintExpr($standalone))->toContain(', null)');

            $staticInClass = new Node\Expr\ArrowFunction([
                'static' => true,
                'params' => [new Node\Param(new Node\Expr\Variable('x'))],
                'expr' => new Node\Expr\Variable('x'),
            ]);
            ClosureContractInjector::inject($staticInClass, $doc, ['name' => 'App\\Service', 'isAnonymous' => false], __FILE__, 'App', 2);
            $staticPrinted = (new TypePHPPrinter())->prettyPrintExpr($staticInClass);
            expect($staticPrinted)->toContain('static::class')
                ->and($staticPrinted)->toContain("'App\\Service'")
                ->and($staticPrinted)->not()->toContain('isset($this)')
            ;

            $nonStaticInClass = new Node\Expr\ArrowFunction([
                'static' => false,
                'params' => [new Node\Param(new Node\Expr\Variable('x'))],
                'expr' => new Node\Expr\Variable('x'),
            ]);
            ClosureContractInjector::inject($nonStaticInClass, $doc, ['name' => null, 'isAnonymous' => true], __FILE__, 'App', 3);
            $anonPrinted = (new TypePHPPrinter())->prettyPrintExpr($nonStaticInClass);
            expect($anonPrinted)->toContain('isset($this) ? $this : static::class')
                ->and($anonPrinted)->toContain('__CLASS__')
            ;
        });

        test('respects @typephp-ignore based on respect_ignore_tags configuration', function () {
            $doc = new Doc("/**\n * @typephp-ignore\n * @param positive-int \$x\n */");

            $ignoredArrow = new Node\Expr\ArrowFunction([
                'params' => [new Node\Param(new Node\Expr\Variable('x'))],
                'expr' => new Node\Expr\Variable('x'),
            ]);

            ClosureContractInjector::inject($ignoredArrow, $doc, null, __FILE__, 'App', 1);
            expect($ignoredArrow->expr)->toBeInstanceOf(Node\Expr\Variable::class);

            Config::set(['respect_ignore_tags' => false]);

            $enforcedArrow = new Node\Expr\ArrowFunction([
                'params' => [new Node\Param(new Node\Expr\Variable('x'))],
                'expr' => new Node\Expr\Variable('x'),
            ]);

            ClosureContractInjector::inject($enforcedArrow, $doc, null, __FILE__, 'App', 2);
            expect($enforcedArrow->expr)->toBeInstanceOf(Node\Expr\Ternary::class);
        });

        test('preserves exact line numbers (zero line drift) when transforming multi-line Closure and ArrowFunction docblocks', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * Multi-line closure docblock
 *
 * @param positive-int $a
 * @param non-empty-string $b
 *
 * @return non-empty-string
 */
$closure = function (int $a, string $b): string {
    return $b . ':' . $a;
};

/**
 * Multi-line arrow function docblock
 *
 * @param positive-int $n
 *
 * @return positive-int
 */
$arrow = fn (int $n): int => $n + 1;

$sentinelLine = true;
PHP;

            $transformed = StreamWrapper::transformSource($source, 'closure_line_drift_test.php');

            expect(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
                ->and($transformed)->toContain('setupClosureScope')
                ->and($transformed)->toContain('checkClosureReturn')
            ;
        });
    });
});
