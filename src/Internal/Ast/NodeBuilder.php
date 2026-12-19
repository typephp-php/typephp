<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast;

use PhpParser\Node;

/**
 * @internal Factory class building AST check nodes and ternary throw expressions.
 */
final class NodeBuilder
{
    public static function createPropertyCheckCall(
        Node\Expr $valueExpr,
        Node\Expr $objectOrClassExpr,
        string $propertyName,
        ?Node\Expr $scopeClassExpr = null,
        bool $isBackingStore = false
    ): Node\Expr\FuncCall {
        $args = [
            new Node\Arg($valueExpr),
            new Node\Arg($objectOrClassExpr),
            new Node\Arg(new Node\Scalar\String_($propertyName)),
            new Node\Arg(new Node\Scalar\MagicConst\File()),
        ];

        if ($scopeClassExpr !== null || $isBackingStore) {
            $args[] = new Node\Arg($scopeClassExpr ?? new Node\Expr\ConstFetch(new Node\Name('null')));
            if ($isBackingStore) {
                $args[] = new Node\Arg(new Node\Expr\ConstFetch(new Node\Name('true')));
            }
        }

        return new Node\Expr\FuncCall(
            new Node\Name('\TypePHP\Internal\RuntimeTypeChecker::checkProperty'),
            $args
        );
    }

    public static function createVariableCheckCall(
        Node\Expr $valueExpr,
        string $typeString,
        string $varName,
        ?Node\Expr $callerExpr = null,
        ?Node\Expr $thisArg = null
    ): Node\Expr\FuncCall {
        $args = [
            new Node\Arg($valueExpr),
            new Node\Arg(new Node\Scalar\String_($typeString)),
            new Node\Arg(new Node\Scalar\String_($varName)),
            new Node\Arg(new Node\Scalar\MagicConst\File()),
        ];

        if ($callerExpr !== null) {
            $args[] = new Node\Arg($callerExpr);
            if ($thisArg !== null) {
                $args[] = new Node\Arg($thisArg);
            }
        }

        return new Node\Expr\FuncCall(
            new Node\Name('\TypePHP\Internal\RuntimeTypeChecker::checkVariable'),
            $args
        );
    }

    public static function createMemberAssignCheckCall(
        Node\Expr $rootExpr,
        Node\Expr $chainExpr,
        Node\Expr $valueExpr,
        string $typeString,
        string $varName,
        ?Node\Expr $callerExpr = null,
        ?Node\Expr $thisArg = null
    ): Node\Expr\FuncCall {
        $args = [
            new Node\Arg($rootExpr),
            new Node\Arg($chainExpr),
            new Node\Arg($valueExpr),
            new Node\Arg(new Node\Scalar\String_($typeString)),
            new Node\Arg(new Node\Scalar\String_($varName)),
            new Node\Arg(new Node\Scalar\MagicConst\File()),
        ];

        if ($callerExpr !== null) {
            $args[] = new Node\Arg($callerExpr);
            if ($thisArg !== null) {
                $args[] = new Node\Arg($thisArg);
            }
        }

        return new Node\Expr\FuncCall(
            new Node\Name('\TypePHP\Internal\RuntimeTypeChecker::checkMemberAssign'),
            $args
        );
    }

    public static function createTernaryThrowExpr(Node\Expr\FuncCall $checkCall, int $startLine = -1): Node\Expr\Ternary
    {
        $args = [
            new Node\Arg(
                new Node\Expr\New_(
                    new Node\Name\FullyQualified('TypePHP\Exception\TypeError'),
                    [
                        new Node\Arg(
                            new Node\Expr\MethodCall(
                                new Node\Expr\Variable('__typephpVal'),
                                'getMessage'
                            )
                        ),
                    ]
                )
            ),
        ];

        if ($startLine !== -1) {
            $args[] = new Node\Arg(new Node\Scalar\LNumber($startLine));
        }

        return new Node\Expr\Ternary(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign(
                    new Node\Expr\Variable('__typephpVal'),
                    $checkCall
                ),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            new Node\Expr\Throw_(
                new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorFactory'),
                    'prepareException',
                    $args
                )
            ),
            new Node\Expr\Variable('__typephpVal')
        );
    }

    public static function createPropertyMemberAssignCheckCall(
        Node\Expr $objectOrClassExpr,
        string $propertyName,
        Node\Expr $chainExpr,
        Node\Expr $valueExpr,
        ?Node\Expr $scopeClassExpr = null
    ): Node\Expr\FuncCall {
        $args = [
            new Node\Arg($objectOrClassExpr),
            new Node\Arg(new Node\Scalar\String_($propertyName)),
            new Node\Arg($chainExpr),
            new Node\Arg($valueExpr),
            new Node\Arg(new Node\Scalar\MagicConst\File()),
        ];

        if ($scopeClassExpr !== null) {
            $args[] = new Node\Arg($scopeClassExpr);
        }

        return new Node\Expr\FuncCall(
            new Node\Name('\TypePHP\Internal\RuntimeTypeChecker::checkPropertyMemberAssign'),
            $args
        );
    }

    public static function createPropertyDimAssignCheckCall(
        Node\Expr $objectOrClassExpr,
        string $propertyName,
        Node\Expr $dimExpr,
        Node\Expr $valueExpr,
        ?Node\Expr $scopeClassExpr = null
    ): Node\Expr\FuncCall {
        $args = [
            new Node\Arg($objectOrClassExpr),
            new Node\Arg(new Node\Scalar\String_($propertyName)),
            new Node\Arg($dimExpr),
            new Node\Arg($valueExpr),
            new Node\Arg(new Node\Scalar\MagicConst\File()),
        ];

        if ($scopeClassExpr !== null) {
            $args[] = new Node\Arg($scopeClassExpr);
        }

        return new Node\Expr\FuncCall(
            new Node\Name('\TypePHP\Internal\RuntimeTypeChecker::checkPropertyDimAssign'),
            $args
        );
    }

    public static function createClassConstantCheckCall(
        string $className,
        string $constName,
        string $typeString,
        int $line
    ): Node\Expr\FuncCall {
        return new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClassConstant'),
            [
                new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($className), 'class')),
                new Node\Arg(new Node\Scalar\String_($constName)),
                new Node\Arg(new Node\Scalar\String_($typeString)),
                new Node\Arg(new Node\Scalar\MagicConst\File()),
                new Node\Arg(new Node\Scalar\LNumber($line)),
            ]
        );
    }

    public static function createConstantCheckCall(
        string $constantName,
        Node\Expr $valueExpr,
        string $typeString,
        int $line
    ): Node\Expr\FuncCall {
        return new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkConstant'),
            [
                new Node\Arg(new Node\Scalar\String_($constantName)),
                new Node\Arg($valueExpr),
                new Node\Arg(new Node\Scalar\String_($typeString)),
                new Node\Arg(new Node\Scalar\MagicConst\File()),
                new Node\Arg(new Node\Scalar\LNumber($line)),
            ]
        );
    }

    public static function createConstantClosureParamCheckCall(
        string $caller,
        string $paramName,
        Node\Expr $paramVar,
        string $typeString,
        int $line
    ): Node\Expr\FuncCall {
        return new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkConstantClosureParam'),
            [
                new Node\Arg(new Node\Scalar\String_($caller)),
                new Node\Arg(new Node\Scalar\String_($paramName)),
                new Node\Arg($paramVar),
                new Node\Arg(new Node\Scalar\String_($typeString)),
                new Node\Arg(new Node\Scalar\MagicConst\File()),
                new Node\Arg(new Node\Scalar\LNumber($line)),
            ]
        );
    }

    public static function createConstantClosureReturnCheckCall(
        string $caller,
        Node\Expr $valueExpr,
        string $typeString,
        int $line
    ): Node\Expr\FuncCall {
        return new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkConstantClosureReturn'),
            [
                new Node\Arg(new Node\Scalar\String_($caller)),
                new Node\Arg($valueExpr),
                new Node\Arg(new Node\Scalar\String_($typeString)),
                new Node\Arg(new Node\Scalar\MagicConst\File()),
                new Node\Arg(new Node\Scalar\LNumber($line)),
            ]
        );
    }

    public static function createMemberUnsetCheckCall(
        Node\Expr $rootExpr,
        Node\Expr $chainsExpr,
        string $typeString,
        string $varName,
        int $line,
        ?Node\Expr $callerExpr = null,
        ?Node\Expr $thisArg = null
    ): Node\Expr\FuncCall {
        $args = [
            new Node\Arg($rootExpr),
            new Node\Arg($chainsExpr),
            new Node\Arg(new Node\Scalar\String_($typeString)),
            new Node\Arg(new Node\Scalar\String_($varName)),
            new Node\Arg(new Node\Scalar\MagicConst\File()),
            new Node\Arg(new Node\Scalar\LNumber($line)),
        ];

        if ($callerExpr !== null) {
            $args[] = new Node\Arg($callerExpr);
            if ($thisArg !== null) {
                $args[] = new Node\Arg($thisArg);
            }
        }

        return new Node\Expr\FuncCall(
            new Node\Name('\TypePHP\Internal\RuntimeTypeChecker::checkMemberUnset'),
            $args
        );
    }

    public static function createPropertyMemberUnsetCheckCall(
        Node\Expr $objectOrClassExpr,
        string $propertyName,
        Node\Expr $chainsExpr,
        int $line,
        ?Node\Expr $scopeClassExpr = null
    ): Node\Expr\FuncCall {
        $args = [
            new Node\Arg($objectOrClassExpr),
            new Node\Arg(new Node\Scalar\String_($propertyName)),
            new Node\Arg($chainsExpr),
            new Node\Arg(new Node\Scalar\MagicConst\File()),
            new Node\Arg(new Node\Scalar\LNumber($line)),
        ];

        if ($scopeClassExpr !== null) {
            $args[] = new Node\Arg($scopeClassExpr);
        }

        return new Node\Expr\FuncCall(
            new Node\Name('\TypePHP\Internal\RuntimeTypeChecker::checkPropertyMemberUnset'),
            $args
        );
    }

    public static function createIfErrorThrowStmt(Node\Expr\FuncCall $checkCall, int $startLine = -1): Node\Stmt\If_
    {
        $args = [
            new Node\Arg(
                new Node\Expr\New_(
                    new Node\Name\FullyQualified('TypePHP\Exception\TypeError'),
                    [
                        new Node\Arg(
                            new Node\Expr\MethodCall(
                                new Node\Expr\Variable('__typephpErr'),
                                'getMessage'
                            )
                        ),
                    ]
                )
            ),
        ];

        if ($startLine !== -1) {
            $args[] = new Node\Arg(new Node\Scalar\LNumber($startLine));
        }

        $ifStmt = new Node\Stmt\If_(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign(
                    new Node\Expr\Variable('__typephpErr'),
                    $checkCall
                ),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            [
                'stmts' => [
                    new Node\Stmt\Expression(
                        new Node\Expr\Throw_(
                            new Node\Expr\StaticCall(
                                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorFactory'),
                                'prepareException',
                                $args
                            )
                        )
                    ),
                ],
            ]
        );
        $ifStmt->setAttribute('typephp_injected', true);

        return $ifStmt;
    }
}
