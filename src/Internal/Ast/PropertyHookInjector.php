<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use TypePHP\Internal\Util\Config;

/**
 * @internal Injects property contract checks into PHP 8.4 get and set property hooks.
 */
final class PropertyHookInjector
{
    public static function process(Node\Stmt\Property $node): void
    {
        if (self::shouldSkipInjection($node)) {
            return;
        }

        $propertyName = $node->props[0]->name->toString();
        $isPrivate = $node->isPrivate();

        foreach ($node->hooks as $hook) {
            $hookName = strtolower($hook->name->toString());

            if ($hookName === 'get') {
                self::processGetHook($hook, $propertyName, $isPrivate);
            } elseif ($hookName === 'set') {
                self::processSetHook($hook, $propertyName, $isPrivate);
            }
        }
    }

    private static function shouldSkipInjection(Node\Stmt\Property $node): bool
    {
        if (! isset($node->hooks) || ! \is_array($node->hooks) || $node->hooks === []) {
            return true;
        }

        $doc = $node->getDocComment();
        if ($doc === null) {
            return false;
        }

        return Config::isRespectIgnoreTagsEnabled() && (str_contains($doc->getText(), '@typephp-ignore') || str_contains($doc->getText(), '@typephp-disable'));
    }

    private static function processGetHook(Node\PropertyHook $hook, string $propertyName, bool $isPrivate = false): void
    {
        if ($hook->body instanceof Node\Expr) {
            if ($hook->byRef) {
                $hook->body = self::createByRefGetHookCheckCall($hook->body, $propertyName, $hook->getStartLine());

                return;
            }

            $checkCall = NodeBuilder::createPropertyCheckCall($hook->body, new Node\Expr\Variable('this'), $propertyName, $isPrivate ? new Node\Scalar\MagicConst\Class_() : null);
            $hook->body = NodeBuilder::createTernaryThrowExpr($checkCall);
        } elseif (\is_array($hook->body)) {
            $hook->body = self::wrapHookReturnStatements($hook->body, $propertyName, $hook->byRef, $isPrivate);
        }
    }

    private static function createByRefGetHookCheckCall(Node\Expr $valueExpr, string $propertyName, int $line): Node\Expr\StaticCall
    {
        return new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'checkPropertyHookGetByRef',
            [
                new Node\Arg($valueExpr),
                new Node\Arg(new Node\Expr\Variable('this')),
                new Node\Arg(new Node\Scalar\String_($propertyName)),
                new Node\Arg(new Node\Scalar\MagicConst\File()),
                new Node\Arg(new Node\Scalar\LNumber($line)),
            ]
        );
    }

    private static function processSetHook(Node\PropertyHook $hook, string $propertyName, bool $isPrivate = false): void
    {
        $paramName = self::extractSetParamName($hook);
        $checkCall = NodeBuilder::createPropertyCheckCall(new Node\Expr\Variable($paramName), new Node\Expr\Variable('this'), $propertyName, $isPrivate ? new Node\Scalar\MagicConst\Class_() : null);

        if (\is_array($hook->body)) {
            $paramCheckStmt = new Node\Stmt\Expression(
                new Node\Expr\Assign(
                    new Node\Expr\Variable($paramName),
                    NodeBuilder::createTernaryThrowExpr($checkCall)
                )
            );
            $paramCheckStmt->setAttribute('typephp_injected', value: true);
            array_unshift($hook->body, $paramCheckStmt);
        } elseif ($hook->body instanceof Node\Expr) {
            $hook->body = self::buildExpressionSetHookTernary($checkCall, $hook->body);
        }
    }

    private static function extractSetParamName(Node\PropertyHook $hook): string
    {
        return ($hook->params !== [] && $hook->params[0]->var instanceof Node\Expr\Variable && \is_string($hook->params[0]->var->name))
            ? $hook->params[0]->var->name
            : 'value';
    }

    private static function buildExpressionSetHookTernary(Node\Expr\FuncCall $checkCall, Node\Expr $assignmentExpr): Node\Expr\Ternary
    {
        return new Node\Expr\Ternary(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign(new Node\Expr\Variable('__typephpVal'), $checkCall),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            new Node\Expr\Throw_(
                new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorFactory'),
                    'prepareException',
                    [
                        new Node\Arg(
                            new Node\Expr\New_(
                                new Node\Name\FullyQualified('TypePHP\Exception\TypeError'),
                                [
                                    new Node\Arg(
                                        new Node\Expr\MethodCall(new Node\Expr\Variable('__typephpVal'), 'getMessage')
                                    ),
                                ]
                            )
                        ),
                    ]
                )
            ),
            $assignmentExpr
        );
    }

    /**
     * @param array<Node\Stmt> $stmts
     *
     * @return array<Node\Stmt>
     */
    private static function wrapHookReturnStatements(array $stmts, string $propertyName, bool $byRef = false, bool $isPrivate = false): array
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new class ($propertyName, $byRef, $isPrivate) extends NodeVisitorAbstract {
            public function __construct(
                private string $propertyName,
                private bool $byRef,
                private bool $isPrivate
            ) {
            }

            public function enterNode(Node $node): int|null
            {
                if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction || $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($node instanceof Node\Stmt\Return_ && $node->expr !== null) {
                    if ($this->byRef) {
                        $node->expr = new Node\Expr\StaticCall(
                            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                            'checkPropertyHookGetByRef',
                            [
                                new Node\Arg($node->expr),
                                new Node\Arg(new Node\Expr\Variable('this')),
                                new Node\Arg(new Node\Scalar\String_($this->propertyName)),
                                new Node\Arg(new Node\Scalar\MagicConst\File()),
                                new Node\Arg(new Node\Scalar\LNumber($node->getStartLine())),
                            ]
                        );
                    } else {
                        $checkCall = NodeBuilder::createPropertyCheckCall($node->expr, new Node\Expr\Variable('this'), $this->propertyName, $this->isPrivate ? new Node\Scalar\MagicConst\Class_() : null);
                        $node->expr = NodeBuilder::createTernaryThrowExpr($checkCall);
                    }
                }

                return null;
            }
        });

        /** @var array<Node\Stmt> $newStmts */
        $newStmts = $traverser->traverse($stmts);

        return $newStmts;
    }
}
