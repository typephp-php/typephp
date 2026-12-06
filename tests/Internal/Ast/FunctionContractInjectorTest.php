<?php

declare(strict_types=1);

use PhpParser\Comment\Doc;
use PhpParser\Node;
use TypePHP\Internal\Ast\FunctionContractInjector;
use TypePHP\Internal\Util\Config;

describe('FunctionContractInjector Unit Tests', function () {
    beforeEach(function () {
        Config::reset();
    });

    afterEach(function () {
        Config::reset();
    });

    describe('Native : never Return Type Handling', function () {
        test('does not inject return statements into methods with native : never return type (Tempest MockClock::dd pattern)', function () {
            $method = new Node\Stmt\ClassMethod('dd', [
                'returnType' => new Node\Identifier('never'),
                'stmts' => [
                    new Node\Stmt\Expression(new Node\Expr\FuncCall(new Node\Name('dd'))),
                ],
            ]);

            FunctionContractInjector::inject($method);

            $hasReturn = false;
            foreach ($method->stmts ?? [] as $stmt) {
                if ($stmt instanceof Node\Stmt\Return_) {
                    $hasReturn = true;
                }
            }

            expect($hasReturn)->toBeFalse();
        });

        test('transforms code containing native : never methods without injecting return statements into AST', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

class NeverMethodFixture
{
    /**
     * @param positive-int $code
     */
    public function terminate(int $code): never
    {
        throw new RuntimeException("Terminated: {$code}");
    }

    public function dd(): never
    {
        exit(1);
    }
}
PHP;

            $transformed = TypePHP\Internal\Io\StreamWrapper::transformSource($source, 'test_never_method.php');

            expect($transformed)->toContain('RuntimeTypeChecker::setupScope')
                ->and($transformed)->not()->toContain('return ($__typephpRet')
                ->and($transformed)->not()->toContain('return null;')
            ;
        });
    });

    describe('Parameter Injections', function () {
        test('injects setupScope and return check into function with docblocks', function () {
            $doc = new Doc('/** @param positive-int $id @return non-empty-string */');

            $fn = new Node\Stmt\Function_('testUser', [
                'params' => [
                    new Node\Param(new Node\Expr\Variable('id'), null, new Node\Identifier('int')),
                ],
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Scalar\String_('alice')),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            expect($fn->stmts)->not()->toBeEmpty();

            $setupIf = $fn->stmts[0];
            expect($setupIf)->toBeInstanceOf(Node\Stmt\If_::class)
                ->and($setupIf->getAttribute('typephp_injected'))->toBeTrue()
                ->and($setupIf->stmts[0])->toBeInstanceOf(Node\Stmt\Expression::class)
                ->and($setupIf->stmts[0]->expr)->toBeInstanceOf(Node\Expr\Assign::class)
                ->and($setupIf->stmts[0]->expr->var->name)->toBe('_typephpArgs')
                ->and($fn->stmts[1])->toBeInstanceOf(Node\Stmt\Return_::class)
            ;
        });

        test('hoists _typephpArgs to root when return type contains parameter-dependent conditional type', function () {
            $doc = new Doc('/** @param int $id @return ($id is positive-int ? non-empty-string : string) */');

            $fn = new Node\Stmt\Function_('testConditionalUser', [
                'params' => [
                    new Node\Param(new Node\Expr\Variable('id'), null, new Node\Identifier('int')),
                ],
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Scalar\String_('alice')),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            $firstStmt = $fn->stmts[0];
            expect($firstStmt)->toBeInstanceOf(Node\Stmt\Expression::class)
                ->and($firstStmt->getAttribute('typephp_injected'))->toBeTrue()
                ->and($firstStmt->expr)->toBeInstanceOf(Node\Expr\Assign::class)
                ->and($firstStmt->expr->var->name)->toBe('_typephpArgs')
                ->and($fn->stmts[1])->toBeInstanceOf(Node\Stmt\If_::class)
                ->and($fn->stmts[2])->toBeInstanceOf(Node\Stmt\Return_::class)
            ;
        });

        test('injects wrapCallable and wrapIterable for parameters matching keywords', function () {
            $doc = new Doc('/** @param callable(int): string $cb @param iterable<string> $items */');

            $fn = new Node\Stmt\Function_('processData', [
                'params' => [
                    new Node\Param(new Node\Expr\Variable('cb')),
                    new Node\Param(new Node\Expr\Variable('items')),
                ],
                'stmts' => [],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            expect(\count($fn->stmts))->toBeGreaterThanOrEqual(3);
        });

        test('does not inject wrapIterable when docblock does not contain iterable keywords', function () {
            $doc = new Doc('/** @param positive-int $id */');

            $fn = new Node\Stmt\Function_('simpleFunc', [
                'params' => [
                    new Node\Param(new Node\Expr\Variable('id')),
                ],
                'stmts' => [],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            expect(\count($fn->stmts))->toBe(1)
                ->and($fn->stmts[0])->toBeInstanceOf(Node\Stmt\If_::class)
                ->and($fn->stmts[0]->getAttribute('typephp_injected'))->toBeTrue()
            ;
        });
    });

    describe('Non-Generator Return Wrapping', function () {
        test('wraps standard return expressions in ternary checkReturn', function () {
            $doc = new Doc('/** @return non-empty-string */');

            $fn = new Node\Stmt\Function_('getName', [
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Expr\Variable('name')),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            $returnStmt = $fn->stmts[0];
            expect($returnStmt)->toBeInstanceOf(Node\Stmt\Return_::class)
                ->and($returnStmt->expr)->toBeInstanceOf(Node\Expr\Ternary::class)
            ;
        });

        test('injects checkParamOut before return statements when function has by-ref param with @param-out', function () {
            $doc = new Doc("/**\n * @param mixed &\$val\n * @param-out positive-int \$val\n */");

            $fn = new Node\Stmt\Function_('testParamOutInjection', [
                'params' => [
                    new Node\Param(
                        var: new Node\Expr\Variable('val'),
                        byRef: true
                    ),
                ],
                'stmts' => [
                    new Node\Stmt\Return_(null),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            $hasCheckParamOut = false;
            foreach ($fn->stmts ?? [] as $stmt) {
                if ($stmt instanceof Node\Stmt\If_ && $stmt->cond instanceof Node\Expr\Instanceof_) {
                    $assign = $stmt->cond->expr;
                    if ($assign instanceof Node\Expr\Assign && $assign->expr instanceof Node\Expr\FuncCall) {
                        if ($assign->expr->name->toString() === 'TypePHP\Internal\RuntimeTypeChecker::checkParamOut') {
                            $hasCheckParamOut = true;
                        }
                    }
                }
            }

            expect($hasCheckParamOut)->toBeTrue();
        });

        test('wraps native void return statements in if check with null return', function () {
            $doc = new Doc('/** @return void */');

            $fn = new Node\Stmt\Function_('processVoid', [
                'returnType' => new Node\Identifier('void'),
                'stmts' => [
                    new Node\Stmt\Return_(null),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            expect($fn->stmts[0])->toBeInstanceOf(Node\Stmt\If_::class)
                ->and($fn->stmts[1])->toBeInstanceOf(Node\Stmt\Return_::class)
            ;
        });

        test('appends implicit trailing return check when function has no return statement', function () {
            $doc = new Doc('/** @return non-empty-string */');

            $fn = new Node\Stmt\Function_('noReturnFunc', [
                'stmts' => [
                    new Node\Stmt\Expression(new Node\Expr\Variable('x')),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            $lastStmt = end($fn->stmts);
            expect($lastStmt)->toBeInstanceOf(Node\Stmt\Return_::class)
                ->and($lastStmt->getAttribute('typephp_injected'))->toBeTrue()
            ;
        });
    });

    describe('Generator Return and Yield Wrapping', function () {
        beforeEach(function () {
            Config::set(['eliminate_statically_proven_checks' => false]);
        });

        test('wraps yield expressions with checkYield and checkSend', function () {
            $doc = new Doc('/** @return Generator<string, positive-int> */');

            $fn = new Node\Stmt\Function_('genFunc', [
                'stmts' => [
                    new Node\Stmt\Expression(
                        new Node\Expr\Yield_(new Node\Scalar\LNumber(10), new Node\Scalar\String_('a'))
                    ),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            $yieldExpr = $fn->stmts[0]->expr;
            expect($yieldExpr)->toBeInstanceOf(Node\Expr\Ternary::class);
        });

        test('wraps yield from expressions with wrapIterable', function () {
            $doc = new Doc('/** @return Generator<string, positive-int> */');

            $fn = new Node\Stmt\Function_('yieldFromFunc', [
                'stmts' => [
                    new Node\Stmt\Expression(
                        new Node\Expr\YieldFrom(new Node\Expr\Array_())
                    ),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fn);

            $yieldFrom = $fn->stmts[0]->expr;
            expect($yieldFrom)->toBeInstanceOf(Node\Expr\YieldFrom::class)
                ->and($yieldFrom->expr)->toBeInstanceOf(Node\Expr\FuncCall::class)
            ;
        });

        test('injects checkParamOut into generator methods with by-ref @param-out parameters', function () {
            $doc = new Doc("/**\n * @param int &\$x\n * @param-out int &\$x\n * @return \\Generator<int, int, void, void>\n */");

            $method = new Node\Stmt\ClassMethod('run', [
                'params' => [
                    new Node\Param(
                        var: new Node\Expr\Variable('x'),
                        byRef: true
                    ),
                ],
                'stmts' => [
                    new Node\Stmt\Expression(
                        new Node\Expr\Assign(
                            new Node\Expr\Variable('x'),
                            new Node\Scalar\String_('not an int')
                        )
                    ),
                    new Node\Stmt\Expression(
                        new Node\Expr\Yield_(new Node\Scalar\LNumber(1))
                    ),
                    new Node\Stmt\Return_(null),
                ],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($method);

            $printed = (new TypePHP\Internal\Ast\TypePHPPrinter())->prettyPrint($method->stmts ?? []);
            expect($printed)->toContain('RuntimeTypeChecker::checkParamOut');
        });
    });

    describe('Static vs Instance Methods & Lifecycles', function () {
        test('resolves thisArg to static::class for static methods', function () {
            $method = new Node\Stmt\ClassMethod('staticMethod', [
                'flags' => Node\Stmt\Class_::MODIFIER_PUBLIC | Node\Stmt\Class_::MODIFIER_STATIC,
                'stmts' => [],
            ]);

            FunctionContractInjector::inject($method);

            $setupIf = $method->stmts[0];
            expect($setupIf)->toBeInstanceOf(Node\Stmt\If_::class);
        });

        test('does not inject return checks into magic lifecycle methods like __construct, __destruct, __clone', function () {
            $lifecycleMethods = ['__construct', '__destruct', '__clone'];

            foreach ($lifecycleMethods as $name) {
                $method = new Node\Stmt\ClassMethod($name, [
                    'params' => [
                        new Node\Param(new Node\Expr\Variable('id')),
                    ],
                    'stmts' => [],
                ]);

                FunctionContractInjector::inject($method);

                $hasReturn = false;
                foreach ($method->stmts as $stmt) {
                    if ($stmt instanceof Node\Stmt\Return_) {
                        $hasReturn = true;
                    }
                }

                expect($hasReturn)->toBeFalse();
            }
        });
    });

    describe('Magic Accessor Handling (__get and __call)', function () {
        test('injects parameter scope and return check with $_typephpArgs into __get method', function () {
            $getMethod = new Node\Stmt\ClassMethod('__get', [
                'params' => [
                    new Node\Param(new Node\Expr\Variable('name'), null, new Node\Identifier('string')),
                ],
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Expr\ArrayDimFetch(
                        new Node\Expr\PropertyFetch(new Node\Expr\Variable('this'), 'data'),
                        new Node\Expr\Variable('name')
                    )),
                ],
            ]);

            FunctionContractInjector::inject($getMethod);

            expect($getMethod->stmts)->not()->toBeEmpty();

            $firstStmt = $getMethod->stmts[0];
            expect($firstStmt)->toBeInstanceOf(Node\Stmt\Expression::class)
                ->and($firstStmt->getAttribute('typephp_injected'))->toBeTrue()
                ->and($firstStmt->expr)->toBeInstanceOf(Node\Expr\Assign::class)
                ->and($firstStmt->expr->var->name)->toBe('_typephpArgs')
            ;

            expect($getMethod->stmts[1])->toBeInstanceOf(Node\Stmt\If_::class)
                ->and($getMethod->stmts[1]->getAttribute('typephp_injected'))->toBeTrue()
            ;

            $returnStmt = $getMethod->stmts[2];
            expect($returnStmt)->toBeInstanceOf(Node\Stmt\Return_::class)
                ->and($returnStmt->expr)->toBeInstanceOf(Node\Expr\Ternary::class)
            ;

            /** @var Node\Expr\Ternary $ternary */
            $ternary = $returnStmt->expr;
            /** @var Node\Expr\Instanceof_ $instanceOf */
            $instanceOf = $ternary->cond;
            /** @var Node\Expr\Assign $assign */
            $assign = $instanceOf->expr;
            /** @var Node\Expr\FuncCall $checkCall */
            $checkCall = $assign->expr;

            expect($checkCall->name->toString())->toBe('TypePHP\Internal\RuntimeTypeChecker::checkReturn')
                ->and($checkCall->args[3]->value)->toBeInstanceOf(Node\Expr\Variable::class)
                ->and($checkCall->args[3]->value->name)->toBe('_typephpArgs')
            ;
        });

        test('injects parameter scope and return check with $_typephpArgs into __call method', function () {
            $callMethod = new Node\Stmt\ClassMethod('__call', [
                'params' => [
                    new Node\Param(new Node\Expr\Variable('name'), null, new Node\Identifier('string')),
                    new Node\Param(new Node\Expr\Variable('args'), null, new Node\Identifier('array')),
                ],
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Expr\ConstFetch(new Node\Name('null'))),
                ],
            ]);

            FunctionContractInjector::inject($callMethod);

            expect($callMethod->stmts)->not()->toBeEmpty();

            $firstStmt = $callMethod->stmts[0];
            expect($firstStmt)->toBeInstanceOf(Node\Stmt\Expression::class)
                ->and($firstStmt->getAttribute('typephp_injected'))->toBeTrue()
                ->and($firstStmt->expr)->toBeInstanceOf(Node\Expr\Assign::class)
                ->and($firstStmt->expr->var->name)->toBe('_typephpArgs')
            ;

            expect($callMethod->stmts[1])->toBeInstanceOf(Node\Stmt\If_::class)
                ->and($callMethod->stmts[1]->getAttribute('typephp_injected'))->toBeTrue()
            ;

            $returnStmt = $callMethod->stmts[2];
            expect($returnStmt)->toBeInstanceOf(Node\Stmt\Return_::class)
                ->and($returnStmt->expr)->toBeInstanceOf(Node\Expr\Ternary::class)
            ;

            /** @var Node\Expr\Ternary $ternary */
            $ternary = $returnStmt->expr;
            /** @var Node\Expr\Instanceof_ $instanceOf */
            $instanceOf = $ternary->cond;
            /** @var Node\Expr\Assign $assign */
            $assign = $instanceOf->expr;
            /** @var Node\Expr\FuncCall $checkCall */
            $checkCall = $assign->expr;

            expect($checkCall->args[3]->value)->toBeInstanceOf(Node\Expr\Variable::class)
                ->and($checkCall->args[3]->value->name)->toBe('_typephpArgs')
            ;
        });
    });

    describe('Ignore Tag Suppression (@typephp-ignore)', function () {
        test('injects setupScope hook so @typephp-ignore can be resolved dynamically at runtime by DocblockParser', function () {
            $doc = new Doc("/**\n * @typephp-ignore\n * @param positive-int \$id\n */");

            $method = new Node\Stmt\ClassMethod('ignoredMethod', [
                'params' => [
                    new Node\Param(new Node\Expr\Variable('id')),
                ],
                'stmts' => [],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($method);

            expect($method->stmts)->not()->toBeEmpty()
                ->and($method->stmts[0])->toBeInstanceOf(Node\Stmt\Expression::class)
                ->and($method->stmts[0]->getAttribute('typephp_injected'))->toBeTrue()
                ->and($method->stmts[1])->toBeInstanceOf(Node\Stmt\If_::class)
                ->and($method->stmts[1]->getAttribute('typephp_injected'))->toBeTrue()
            ;
        });
    });

    describe('DocComment & Native Union Type Extraction Coverage', function () {
        test('resolves doc comments from node comments and attribute groups', function () {
            $doc = new Doc('/** @param positive-int $id */');
            $fnWithDoc = new Node\Stmt\Function_('fnDoc', [
                'params' => [new Node\Param(new Node\Expr\Variable('id'))],
                'stmts' => [],
            ], [
                'comments' => [$doc],
            ]);

            FunctionContractInjector::inject($fnWithDoc);
            expect($fnWithDoc->stmts[0]->getAttribute('typephp_injected'))->toBeTrue();

            $attr = new Node\Attribute(new Node\Name('Route'));
            $attrGroupWithDoc = new Node\AttributeGroup([$attr], [
                'comments' => [$doc],
            ]);
            $fnWithAttrDoc = new Node\Stmt\Function_('fnAttrDoc', [
                'attrGroups' => [$attrGroupWithDoc],
                'params' => [new Node\Param(new Node\Expr\Variable('id'))],
                'stmts' => [],
            ]);

            FunctionContractInjector::inject($fnWithAttrDoc);
            expect($fnWithAttrDoc->stmts[0]->getAttribute('typephp_injected'))->toBeTrue();
        });

        test('detects callable and iterable candidates in native union parameter types without docblocks', function () {
            $unionCallableParam = new Node\Param(
                new Node\Expr\Variable('cb'),
                null,
                new Node\UnionType([
                    new Node\Identifier('callable'),
                    new Node\Identifier('string'),
                ])
            );

            $methodCallableUnion = new Node\Stmt\ClassMethod('testUnionCb', [
                'params' => [$unionCallableParam],
                'stmts' => [],
            ]);

            FunctionContractInjector::inject($methodCallableUnion);
            expect($methodCallableUnion->stmts)->not()->toBeEmpty();

            $hasWrapCallable = false;
            foreach ($methodCallableUnion->stmts as $stmt) {
                if ($stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Node\Expr\Assign) {
                    if ($stmt->expr->expr instanceof Node\Expr\FuncCall && str_contains($stmt->expr->expr->name->toString(), 'wrapCallable')) {
                        $hasWrapCallable = true;
                    }
                }
            }
            expect($hasWrapCallable)->toBeTrue();

            $unionIterableParam = new Node\Param(
                new Node\Expr\Variable('items'),
                null,
                new Node\UnionType([
                    new Node\Name('Traversable'),
                    new Node\Name('Countable'),
                ])
            );

            $methodIterableUnion = new Node\Stmt\ClassMethod('testUnionIterable', [
                'params' => [$unionIterableParam],
                'stmts' => [],
            ]);

            FunctionContractInjector::inject($methodIterableUnion);
            expect($methodIterableUnion->stmts)->not()->toBeEmpty();

            $hasWrapIterable = false;
            foreach ($methodIterableUnion->stmts as $stmt) {
                if ($stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Node\Expr\Assign) {
                    if ($stmt->expr->expr instanceof Node\Expr\FuncCall && str_contains($stmt->expr->expr->name->toString(), 'wrapIterable')) {
                        $hasWrapIterable = true;
                    }
                }
            }
            expect($hasWrapIterable)->toBeTrue();
        });
    });

    test('skips return contract injection when @return specifies mixed', function () {
        $doc = new Doc('/** @return mixed */');
        $fnMixed = new Node\Stmt\Function_('fnMixed', [
            'stmts' => [new Node\Stmt\Return_(new Node\Scalar\String_('ok'))],
        ], [
            'comments' => [$doc],
        ]);

        FunctionContractInjector::inject($fnMixed);

        expect($fnMixed->stmts[0]->expr)->toBeInstanceOf(Node\Scalar\String_::class);
    });

    test('bypasses already wrapped yield from and var wrapped return nodes', function () {
        $yieldFrom = new Node\Expr\YieldFrom(new Node\Expr\Array_());
        $yieldFrom->setAttribute('typephp_wrapped', true);

        $docGen = new Doc('/** @return Generator<string, int> */');
        $fnGen = new Node\Stmt\Function_('fnGenPreWrapped', [
            'stmts' => [new Node\Stmt\Expression($yieldFrom)],
        ], [
            'comments' => [$docGen],
        ]);

        FunctionContractInjector::inject($fnGen);
        expect($fnGen->stmts)->not()->toBeEmpty();

        $ret = new Node\Stmt\Return_(new Node\Scalar\String_('already_wrapped'));
        $ret->setAttribute('typephp_var_wrapped', true);

        $docRet = new Doc('/** @return string */');
        $fnRet = new Node\Stmt\Function_('fnRetVarWrapped', [
            'stmts' => [$ret],
        ], [
            'comments' => [$docRet],
        ]);

        FunctionContractInjector::inject($fnRet);
        expect($fnRet->stmts[0]->expr)->toBeInstanceOf(Node\Scalar\String_::class);
    });

    describe('Closure & ArrowFunction Shared Helper Compatibility', function () {
        test('isGenerator detects direct yields in Closure and ignores yields inside nested closures', function () {
            $directGenClosure = new Node\Expr\Closure([
                'stmts' => [
                    new Node\Stmt\Expression(new Node\Expr\Yield_(new Node\Scalar\LNumber(1))),
                ],
            ]);

            $nestedGenClosure = new Node\Expr\Closure([
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Expr\Closure([
                        'stmts' => [
                            new Node\Stmt\Expression(new Node\Expr\Yield_(new Node\Scalar\LNumber(1))),
                        ],
                    ])),
                ],
            ]);

            $plainClosure = new Node\Expr\Closure([
                'stmts' => [
                    new Node\Stmt\Return_(new Node\Scalar\LNumber(1)),
                ],
            ]);

            expect(FunctionContractInjector::isGenerator($directGenClosure))->toBeTrue()
                ->and(FunctionContractInjector::isGenerator($nestedGenClosure))->toBeFalse()
                ->and(FunctionContractInjector::isGenerator($plainClosure))->toBeFalse()
            ;
        });

        test('canEliminateSetupScope evaluates native parameter satisfaction on Closure and ArrowFunction', function () {
            $docSatisfied = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param int $x */');
            $docRefined = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param positive-int $x */');
            $docConditional = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param int $x @return ($x is positive-int ? string : int) */');

            $arrow = new Node\Expr\ArrowFunction([
                'params' => [new Node\Param(new Node\Expr\Variable('x'), null, new Node\Identifier('int'))],
                'expr' => new Node\Expr\Variable('x'),
            ]);

            $closureVariadic = new Node\Expr\Closure([
                'params' => [new Node\Param(new Node\Expr\Variable('x'), null, new Node\Identifier('int'), false, true)],
                'stmts' => [],
            ]);

            $satisfiedTypes = ['x' => new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('int')];
            $refinedTypes = ['x' => new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('positive-int')];
            $conditionalReturn = TypePHP\Internal\Docblock\DocblockExtractor::getReturnTag($docConditional)?->type;

            expect(FunctionContractInjector::canEliminateSetupScope($arrow, $docSatisfied, false, false, false, null, false, $satisfiedTypes))->toBeTrue()
                ->and(FunctionContractInjector::canEliminateSetupScope($arrow, $docRefined, false, false, false, null, false, $refinedTypes))->toBeFalse()
                ->and(FunctionContractInjector::canEliminateSetupScope($arrow, $docConditional, false, false, false, $conditionalReturn, true, $satisfiedTypes))->toBeFalse()
                ->and(FunctionContractInjector::canEliminateSetupScope($closureVariadic, $docSatisfied, false, false, false, null, false, $satisfiedTypes))->toBeFalse()
            ;
        });

        test('canEliminateSetupScope eliminates setupScope for matching native class, nullable class, self, and object doc types while keeping generic and template doc types', function () {
            $docExactClass = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param User $u */');
            $docNullableClass = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param User|null $u */');
            $docObject = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param object $u */');
            $docSelf = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param self $u */');
            $docMismatchedClass = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param Admin $u */');
            $docGenericClass = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param Box<int> $u */');
            $docTemplate = TypePHP\Internal\Docblock\DocblockExtractor::parseDocString('/** @param T $u */');

            $classParam = new Node\Param(new Node\Expr\Variable('u'), null, new Node\Name('User'));
            $nullableClassParam = new Node\Param(new Node\Expr\Variable('u'), null, new Node\NullableType(new Node\Name('User')));
            $selfParam = new Node\Param(new Node\Expr\Variable('u'), null, new Node\Name('self'));
            $templateParam = new Node\Param(new Node\Expr\Variable('u'), null, new Node\Name('T'));

            $fnClass = new Node\Stmt\Function_('acceptUser', ['params' => [$classParam], 'stmts' => []]);
            $fnNullableClass = new Node\Stmt\Function_('acceptNullableUser', ['params' => [$nullableClassParam], 'stmts' => []]);
            $fnSelf = new Node\Stmt\ClassMethod('acceptSelf', ['params' => [$selfParam], 'stmts' => []]);
            $fnTemplate = new Node\Stmt\ClassMethod('acceptTemplate', ['params' => [$templateParam], 'stmts' => []]);

            $userType = ['u' => new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('User')];
            $nullableUserType = ['u' => new PHPStan\PhpDocParser\Ast\Type\UnionTypeNode([
                new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('User'),
                new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('null'),
            ])];
            $objectType = ['u' => new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('object')];
            $selfType = ['u' => new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('self')];
            $adminType = ['u' => new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('Admin')];
            $genericBoxType = ['u' => new PHPStan\PhpDocParser\Ast\Type\GenericTypeNode(
                new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('Box'),
                [new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('int')]
            )];
            $templateType = ['u' => new PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode('T')];
            $effectiveTemplates = [
                'T' => new PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode('T', null, ''),
            ];

            expect(FunctionContractInjector::canEliminateSetupScope($fnClass, $docExactClass, false, false, false, null, false, $userType))->toBeTrue()
                ->and(FunctionContractInjector::canEliminateSetupScope($fnNullableClass, $docNullableClass, false, false, false, null, false, $nullableUserType))->toBeTrue()
                ->and(FunctionContractInjector::canEliminateSetupScope($fnClass, $docObject, false, false, false, null, false, $objectType))->toBeTrue()
                ->and(FunctionContractInjector::canEliminateSetupScope($fnSelf, $docSelf, true, false, false, null, false, $selfType))->toBeTrue()
                ->and(FunctionContractInjector::canEliminateSetupScope($fnClass, $docMismatchedClass, false, false, false, null, false, $adminType))->toBeFalse()
                ->and(FunctionContractInjector::canEliminateSetupScope($fnClass, $docGenericClass, false, false, false, null, false, $genericBoxType))->toBeFalse()
                ->and(FunctionContractInjector::canEliminateSetupScope($fnTemplate, $docTemplate, true, false, false, null, false, $templateType, $effectiveTemplates))->toBeFalse()
            ;
        });
    });
});
