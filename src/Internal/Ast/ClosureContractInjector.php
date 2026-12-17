<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasImportTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use TypePHP\Internal\Ast\Elimination\EliminationSafetyPolicy;
use TypePHP\Internal\Ast\Elimination\Evaluator\GeneratorEvaluator;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Checker\ConditionalChecker;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\GenericTypeAlias;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\IgnoreManager;

/**
 * Injects parameter, return, param-out, wrapper, and generator contract checks
 * into Closure and ArrowFunction nodes annotated with direct PHPDoc blocks.
 *
 * @internal
 */
final class ClosureContractInjector
{
    /**
     * @param array{name?: ?string, isAnonymous?: bool, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool, isTrait?: bool, aliases?: array<string, TypeNode|GenericTypeAlias>, templates?: array<string, TemplateTagValueNode>}|null $classContext
     * @param array<string, TypeNode|GenericTypeAlias> $enclosingClosureAliases
     */
    public static function inject(
        Node\Expr\Closure|Node\Expr\ArrowFunction $node,
        Doc $doc,
        ?array $classContext = null,
        string $currentFile = '',
        ?string $currentNamespace = null,
        int $closureSequence = 0,
        ?string $enclosingCallable = null,
        array $enclosingClosureAliases = []
    ): void {
        $docText = $doc->getText();

        if (Config::isRespectIgnoreTagsEnabled() && IgnoreManager::hasIgnoreDocTag($docText)) {
            return;
        }

        if ($node instanceof Node\Expr\ArrowFunction && $node->byRef) {
            return;
        }

        $phpDocNode = null;
        $returnTypeNode = null;
        $declaredTemplates = [];
        $paramTags = [];
        $paramOutTags = [];

        try {
            $phpDocNode = DocblockExtractor::parseDocString($docText);
            $returnTag = DocblockExtractor::getReturnTag($phpDocNode);
            if ($returnTag !== null) {
                $returnTypeNode = $returnTag->type;
            }
            $declaredTemplates = DocblockExtractor::extractTemplates($phpDocNode);
            $paramTags = DocblockExtractor::getParamTags($phpDocNode);
            $paramOutTags = DocblockExtractor::getParamOutTags($phpDocNode);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return;
        }

        $effectiveAliases = $classContext['aliases'] ?? [];
        if (str_contains($docText, '-type') || str_contains($docText, 'import-type')) {
            $effectiveAliases = FunctionContractInjector::mergeDocblockAliases($phpDocNode, $effectiveAliases, $currentFile, $currentNamespace);
        }

        /** @var array<string, TemplateTagValueNode> $effectiveTemplates */
        $effectiveTemplates = [...($classContext['templates'] ?? []), ...$declaredTemplates];

        /** @var array<string, TypeNode> $resolvedParamTypes */
        $resolvedParamTypes = [];
        foreach ($paramTags as $pName => $pTag) {
            $pType = $pTag->type;
            if ($effectiveAliases !== []) {
                $pType = DocblockParser::substituteAliases($pType, $effectiveAliases);
            }
            $resolvedParamTypes[$pName] = $pType;
        }

        if ($returnTypeNode !== null && $effectiveAliases !== []) {
            $returnTypeNode = DocblockParser::substituteAliases($returnTypeNode, $effectiveAliases);
        }

        $isNativeNever = $node->returnType instanceof Node\Identifier && strtolower($node->returnType->name) === 'never';
        $isNativeVoid = $node->returnType instanceof Node\Identifier && strtolower($node->returnType->name) === 'void';
        $hasMethodTemplates = $declaredTemplates !== [];
        $paramCount = \count($node->params);

        $hasReturn = ! $isNativeNever
            && ! ($isNativeVoid && $returnTypeNode === null)
            && $returnTypeNode !== null
            && ! FunctionContractInjector::isUnconstrainedDocType($returnTypeNode);

        $byRefParams = [];
        foreach ($node->params as $p) {
            if ($p->byRef && $p->var instanceof Node\Expr\Variable && \is_string($p->var->name)) {
                $byRefParams[] = $p->var->name;
            }
        }

        $hasParamOutDoc = $paramOutTags !== [];
        $checkedByRefParams = [];
        foreach ($byRefParams as $pName) {
            if (
                isset($paramOutTags[$pName])
                || isset($paramOutTags[''])
                || (isset($resolvedParamTypes[$pName]) && ! FunctionContractInjector::isUnconstrainedDocType($resolvedParamTypes[$pName]))
                || (isset($resolvedParamTypes['']) && ! FunctionContractInjector::isUnconstrainedDocType($resolvedParamTypes['']))
            ) {
                $checkedByRefParams[] = $pName;
            }
        }

        $hasParamOut = $checkedByRefParams !== [];

        $hasParam = $hasMethodTemplates
            || ($paramCount > 0 && (
                $hasParamOutDoc
                || ($returnTypeNode !== null && ConditionalChecker::containsConditional($returnTypeNode))
                || $node->attrGroups !== []
                || FunctionContractInjector::hasParamDocContracts($resolvedParamTypes)
            ));

        if (
            $hasParam
            && ! $hasMethodTemplates
            && ! $hasParamOut
            && FunctionContractInjector::canEliminateSetupScope(
                $node,
                $phpDocNode,
                false,
                false,
                false,
                $returnTypeNode,
                $hasReturn,
                $resolvedParamTypes,
                $effectiveTemplates,
                $currentFile,
                $currentNamespace
            )
        ) {
            $hasParam = false;
        }

        if (! $hasParam && ! $hasReturn && ! $hasParamOut) {
            return;
        }

        $closureKey = '{closure#' . substr(
            hash('xxh128', $currentFile . ':' . $node->getStartLine() . ':' . $closureSequence . ':' . $docText),
            0,
            12
        ) . '}';

        $locallyDefinedAliases = self::extractLocallyDefinedAliasNames($phpDocNode);
        $descriptorDocText = self::embedEnclosingClosureAliases($docText, $enclosingClosureAliases, $locallyDefinedAliases);
        $descriptorAst = self::buildDescriptorAst($descriptorDocText, $node, $classContext, $currentNamespace ?? '', $enclosingCallable);
        $thisArg = self::resolveThisArg($node, $classContext);
        $needsReturnVars = $hasParam && $paramCount > 0 && (
            ($returnTypeNode !== null && ConditionalChecker::containsConditional($returnTypeNode))
            || $hasParamOut
        );

        if ($node instanceof Node\Expr\ArrowFunction) {
            self::injectArrowFunction(
                $node,
                $closureKey,
                $descriptorAst,
                $thisArg,
                $hasParam,
                $hasReturn,
                $checkedByRefParams,
                $needsReturnVars,
                $isNativeVoid,
                $returnTypeNode,
                $resolvedParamTypes,
                $effectiveTemplates,
                $currentFile,
                $currentNamespace
            );

            return;
        }

        self::injectClosureBlock(
            $node,
            $closureKey,
            $descriptorAst,
            $thisArg,
            $hasParam,
            $hasReturn,
            $checkedByRefParams,
            $needsReturnVars,
            $isNativeVoid,
            $hasMethodTemplates,
            $classContext,
            $returnTypeNode,
            $resolvedParamTypes,
            $effectiveTemplates,
            $effectiveAliases,
            $currentFile,
            $currentNamespace
        );
    }

    /**
     * @param array<string> $byRefParams
     * @param array<string, TypeNode> $resolvedParamTypes
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     */
    private static function injectArrowFunction(
        Node\Expr\ArrowFunction $node,
        string $closureKey,
        Node\Expr\Array_ $descriptorAst,
        Node\Expr $thisArg,
        bool $hasParam,
        bool $hasReturn,
        array $byRefParams,
        bool $needsReturnVars,
        bool $isNativeVoid,
        ?TypeNode $returnTypeNode,
        array $resolvedParamTypes,
        array $effectiveTemplates,
        string $currentFile,
        ?string $currentNamespace
    ): void {
        if (
            $hasReturn
            && ! $isNativeVoid
            && $returnTypeNode !== null
            && EliminationSafetyPolicy::isReturnEliminationSafe($node, null, $returnTypeNode)
            && StaticTypeEvaluator::satisfies($node->expr, $returnTypeNode, $currentFile, [], $currentNamespace)
        ) {
            $hasReturn = false;
        }

        if (! $hasParam && ! $hasReturn && $byRefParams === []) {
            return;
        }

        $originalExpr = $node->expr;
        $descVar = new Node\Expr\Variable('_typephpClosureDesc');
        $innerDescExpr = $hasParam ? $descVar : $descriptorAst;
        $bodyExpr = $node->expr;

        if ($hasReturn) {
            $varsArg = $needsReturnVars
                ? new Node\Expr\Variable('_typephpArgs')
                : new Node\Expr\Array_();

            $returnCheckCall = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureReturn'),
                [
                    new Node\Arg(new Node\Scalar\String_($closureKey)),
                    new Node\Arg(clone $innerDescExpr),
                    new Node\Arg($bodyExpr),
                    new Node\Arg(clone $thisArg),
                    new Node\Arg($varsArg),
                ]
            );

            $bodyExpr = FunctionContractInjector::buildTernaryReturnExpr($returnCheckCall, $node->getStartLine());
        }

        if ($byRefParams !== []) {
            $bodyExpr = self::buildClosureParamOutGuardExpr(
                $closureKey,
                $innerDescExpr,
                $byRefParams,
                $bodyExpr,
                $thisArg,
                $node->getStartLine(),
                $needsReturnVars
            );
        }

        if ($hasParam) {
            $preEvals = [];

            foreach ($node->params as $param) {
                $pName = $param->var instanceof Node\Expr\Variable && \is_string($param->var->name) ? $param->var->name : '';
                if ($pName === '') {
                    continue;
                }

                $pTypeNode = $resolvedParamTypes[$pName] ?? null;

                if (FunctionContractInjector::isCallableCandidate($param, $pTypeNode, $effectiveTemplates)) {
                    $assign = new Node\Expr\Assign(
                        new Node\Expr\Variable($pName),
                        new Node\Expr\FuncCall(
                            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::wrapClosureCallable'),
                            [
                                new Node\Arg(new Node\Scalar\String_($closureKey)),
                                new Node\Arg(clone $descVar),
                                new Node\Arg(new Node\Scalar\String_($pName)),
                                new Node\Arg(new Node\Expr\Variable($pName)),
                                new Node\Arg(clone $thisArg),
                            ]
                        )
                    );

                    $preEvals[] = FunctionContractInjector::paramMayBeNull($param)
                        ? new Node\Expr\Ternary(
                            new Node\Expr\BinaryOp\NotIdentical(
                                new Node\Expr\Variable($pName),
                                new Node\Expr\ConstFetch(new Node\Name('null'))
                            ),
                            $assign,
                            new Node\Expr\ConstFetch(new Node\Name('null'))
                        )
                        : $assign;
                }

                if (
                    FunctionContractInjector::isIterableCandidate($param, $pTypeNode, $effectiveTemplates)
                    && FunctionContractInjector::isIterableProxySafe([new Node\Stmt\Expression($originalExpr)], $pName)
                ) {
                    $assign = new Node\Expr\Assign(
                        new Node\Expr\Variable($pName),
                        new Node\Expr\FuncCall(
                            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::wrapClosureIterable'),
                            [
                                new Node\Arg(new Node\Scalar\String_($closureKey)),
                                new Node\Arg(clone $descVar),
                                new Node\Arg(new Node\Scalar\String_($pName)),
                                new Node\Arg(new Node\Expr\Variable($pName)),
                                new Node\Arg(clone $thisArg),
                            ]
                        )
                    );

                    $preEvals[] = FunctionContractInjector::paramMayBeArray($param)
                        ? new Node\Expr\Ternary(
                            new Node\Expr\Instanceof_(
                                new Node\Expr\Variable($pName),
                                new Node\Name\FullyQualified('Traversable')
                            ),
                            $assign,
                            new Node\Expr\ConstFetch(new Node\Name('null'))
                        )
                        : $assign;
                }
            }

            if ($preEvals !== []) {
                $falseNode = static fn (): Node\Expr\ConstFetch => new Node\Expr\ConstFetch(new Node\Name('false'));
                $cond = new Node\Expr\Ternary($preEvals[0], $falseNode(), $falseNode());
                for ($i = 1, $count = \count($preEvals); $i < $count; $i++) {
                    $cond = new Node\Expr\BinaryOp\BooleanOr($cond, new Node\Expr\Ternary($preEvals[$i], $falseNode(), $falseNode()));
                }

                $bodyExpr = new Node\Expr\Ternary(
                    $cond,
                    new Node\Expr\ConstFetch(new Node\Name('null')),
                    $bodyExpr
                );
            }

            $argsArray = self::buildArgsArray($node->params);
            $argsArg = $needsReturnVars
                ? new Node\Expr\Assign(new Node\Expr\Variable('_typephpArgs'), $argsArray)
                : $argsArray;

            $setupCall = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::setupClosureScope'),
                [
                    new Node\Arg(new Node\Scalar\String_($closureKey)),
                    new Node\Arg(new Node\Expr\Assign(clone $descVar, $descriptorAst)),
                    new Node\Arg($argsArg),
                    new Node\Arg(clone $thisArg),
                ]
            );

            $bodyExpr = new Node\Expr\Ternary(
                new Node\Expr\Instanceof_(
                    new Node\Expr\Assign(new Node\Expr\Variable('__typephpScope'), $setupCall),
                    new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                ),
                FunctionContractInjector::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpScope')),
                $bodyExpr
            );
        }

        $node->expr = $bodyExpr;
    }

    /**
     * @param array<string> $byRefParams
     * @param array{name?: ?string, isAnonymous?: bool, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool, isTrait?: bool, aliases?: array<string, TypeNode|GenericTypeAlias>, templates?: array<string, TemplateTagValueNode>}|null $classContext
     * @param array<string, TypeNode> $resolvedParamTypes
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
     */
    private static function injectClosureBlock(
        Node\Expr\Closure $node,
        string $closureKey,
        Node\Expr\Array_ $descriptorAst,
        Node\Expr $thisArg,
        bool $hasParam,
        bool $hasReturn,
        array $byRefParams,
        bool $needsReturnVars,
        bool $isNativeVoid,
        bool $hasMethodTemplates,
        ?array $classContext,
        ?TypeNode $returnTypeNode,
        array $resolvedParamTypes,
        array $effectiveTemplates,
        array $effectiveAliases,
        string $currentFile,
        ?string $currentNamespace
    ): void {
        $descVar = new Node\Expr\Variable('_typephpClosureDesc');
        $emittedAnyCheck = false;
        $injectedStmts = [];

        if ($hasParam) {
            $emittedAnyCheck = true;
            $injectedStmts = self::buildClosureParamInjections(
                $closureKey,
                $descVar,
                $node->params,
                $thisArg,
                $needsReturnVars,
                $resolvedParamTypes,
                $effectiveTemplates,
                $node->stmts
            );
        }

        if ($hasReturn || $byRefParams !== []) {
            $emittedInBody = false;
            $node->stmts = FunctionContractInjector::isGenerator($node)
                ? self::wrapClosureGeneratorReturns(
                    $node->stmts,
                    $closureKey,
                    $descVar,
                    $thisArg,
                    $node,
                    $classContext,
                    $returnTypeNode,
                    $currentFile,
                    $hasMethodTemplates,
                    $needsReturnVars,
                    $byRefParams,
                    $currentNamespace,
                    $effectiveAliases,
                    $emittedInBody
                )
                : self::wrapClosureNonGeneratorReturns(
                    $node->stmts,
                    $closureKey,
                    $descVar,
                    $thisArg,
                    $isNativeVoid,
                    $needsReturnVars,
                    $hasReturn,
                    $byRefParams,
                    $node->byRef,
                    $node,
                    $returnTypeNode,
                    $currentFile,
                    $currentNamespace,
                    $effectiveAliases,
                    $emittedInBody
                );

            if ($emittedInBody) {
                $emittedAnyCheck = true;
            }
        }

        if (! $emittedAnyCheck) {
            return;
        }

        $descAssignStmt = new Node\Stmt\Expression(
            new Node\Expr\Assign(clone $descVar, $descriptorAst)
        );
        $descAssignStmt->setAttribute('typephp_injected', true);

        $node->stmts = [$descAssignStmt, ...$injectedStmts, ...$node->stmts];
    }

    /**
     * @param array<Node\Param> $params
     * @param array<string, TypeNode> $resolvedParamTypes
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     * @param array<Node\Stmt> $bodyStmts
     *
     * @return list<Node\Stmt>
     */
    private static function buildClosureParamInjections(
        string $closureKey,
        Node\Expr\Variable $descVar,
        array $params,
        Node\Expr $thisArg,
        bool $needsReturnVars,
        array $resolvedParamTypes,
        array $effectiveTemplates,
        array $bodyStmts = []
    ): array {
        $stmts = [];
        $argsArray = self::buildArgsArray($params);

        if ($needsReturnVars) {
            $argsAssign = new Node\Stmt\Expression(
                new Node\Expr\Assign(new Node\Expr\Variable('_typephpArgs'), $argsArray)
            );
            $argsAssign->setAttribute('typephp_injected', true);
            $stmts[] = $argsAssign;
            $argsArg = new Node\Expr\Variable('_typephpArgs');
        } else {
            $argsArg = $argsArray;
        }

        $setupCall = new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::setupClosureScope'),
            [
                new Node\Arg(new Node\Scalar\String_($closureKey)),
                new Node\Arg(clone $descVar),
                new Node\Arg($argsArg),
                new Node\Arg(clone $thisArg),
            ]
        );

        $ifStmt = new Node\Stmt\If_(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign(new Node\Expr\Variable('__typephpScope'), $setupCall),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            ['stmts' => [FunctionContractInjector::buildTypeErrorThrowStmt(new Node\Expr\Variable('__typephpScope'))]]
        );
        $ifStmt->setAttribute('typephp_injected', true);
        $stmts[] = $ifStmt;

        foreach ($params as $param) {
            $pName = $param->var instanceof Node\Expr\Variable && \is_string($param->var->name) ? $param->var->name : '';
            if ($pName === '') {
                continue;
            }

            $pTypeNode = $resolvedParamTypes[$pName] ?? null;

            if (FunctionContractInjector::isCallableCandidate($param, $pTypeNode, $effectiveTemplates)) {
                $stmts[] = self::buildClosureParamWrapperStmt(
                    $closureKey,
                    $descVar,
                    $pName,
                    'wrapClosureCallable',
                    $thisArg,
                    FunctionContractInjector::paramMayBeNull($param)
                        ? new Node\Expr\BinaryOp\NotIdentical(new Node\Expr\Variable($pName), new Node\Expr\ConstFetch(new Node\Name('null')))
                        : null
                );
            }

            if (
                FunctionContractInjector::isIterableCandidate($param, $pTypeNode, $effectiveTemplates)
                && ($bodyStmts === [] || FunctionContractInjector::isIterableProxySafe($bodyStmts, $pName))
            ) {
                $stmts[] = self::buildClosureParamWrapperStmt(
                    $closureKey,
                    $descVar,
                    $pName,
                    'wrapClosureIterable',
                    $thisArg,
                    FunctionContractInjector::paramMayBeArray($param)
                        ? new Node\Expr\Instanceof_(new Node\Expr\Variable($pName), new Node\Name\FullyQualified('Traversable'))
                        : null
                );
            }
        }

        return $stmts;
    }

    private static function buildClosureParamWrapperStmt(
        string $closureKey,
        Node\Expr\Variable $descVar,
        string $paramName,
        string $wrapperMethod,
        Node\Expr $thisArg,
        ?Node\Expr $guardCond
    ): Node\Stmt {
        $assignStmt = new Node\Stmt\Expression(
            new Node\Expr\Assign(
                new Node\Expr\Variable($paramName),
                new Node\Expr\FuncCall(
                    new Node\Name\FullyQualified("TypePHP\Internal\RuntimeTypeChecker::{$wrapperMethod}"),
                    [
                        new Node\Arg(new Node\Scalar\String_($closureKey)),
                        new Node\Arg(clone $descVar),
                        new Node\Arg(new Node\Scalar\String_($paramName)),
                        new Node\Arg(new Node\Expr\Variable($paramName)),
                        new Node\Arg(clone $thisArg),
                    ]
                )
            )
        );
        $assignStmt->setAttribute('typephp_injected', true);

        if ($guardCond !== null) {
            $ifStmt = new Node\Stmt\If_($guardCond, ['stmts' => [$assignStmt]]);
            $ifStmt->setAttribute('typephp_injected', true);

            return $ifStmt;
        }

        return $assignStmt;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string> $byRefParams
     * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
     *
     * @return array<Node\Stmt>
     */
    private static function wrapClosureNonGeneratorReturns(
        array $stmts,
        string $closureKey,
        Node\Expr\Variable $descVar,
        Node\Expr $thisArg,
        bool $isNativeVoid,
        bool $needsReturnVars,
        bool $hasReturn,
        array $byRefParams,
        bool $isByRefReturn,
        Node\Expr\Closure $closureNode,
        ?TypeNode $returnTypeNode,
        string $currentFile,
        ?string $currentNamespace,
        array $effectiveAliases,
        bool &$emittedAnyCheck
    ): array {
        $refTaintedVars = FunctionContractInjector::collectReferenceTaintedVariables($stmts, $closureNode->params, $closureNode->uses);
        FunctionContractInjector::tagPrecedingAssignments($stmts, $refTaintedVars);

        $traverser = new NodeTraverser();
        $visitor = new class (
            $closureKey,
            $descVar,
            $thisArg,
            $isNativeVoid,
            $needsReturnVars,
            $hasReturn,
            $byRefParams,
            $isByRefReturn,
            $closureNode,
            $returnTypeNode,
            $currentFile,
            $currentNamespace,
            $effectiveAliases,
            $refTaintedVars
        ) extends NodeVisitorAbstract {
            public bool $emitted = false;

            /**
             * @param array<string> $byRefParams
             * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
             * @param array<string, true> $refTaintedVars
             */
            public function __construct(
                private string $closureKey,
                private Node\Expr\Variable $descVar,
                private Node\Expr $thisArg,
                private bool $isNativeVoid,
                private bool $needsReturnVars,
                private bool $hasReturn,
                private array $byRefParams,
                private bool $isByRefReturn,
                private Node\Expr\Closure $closureNode,
                private ?TypeNode $returnTypeNode,
                private string $currentFile,
                private ?string $currentNamespace,
                private array $effectiveAliases,
                private array $refTaintedVars
            ) {
            }

            public function enterNode(Node $n): int|array|null
            {
                if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction || $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if (
                    $n instanceof Node\Stmt\If_
                    || $n instanceof Node\Stmt\Else_
                    || $n instanceof Node\Stmt\ElseIf_
                    || $n instanceof Node\Stmt\While_
                    || $n instanceof Node\Stmt\Do_
                    || $n instanceof Node\Stmt\For_
                    || $n instanceof Node\Stmt\Foreach_
                    || $n instanceof Node\Stmt\TryCatch
                    || $n instanceof Node\Stmt\Catch_
                    || $n instanceof Node\Stmt\Finally_
                    || $n instanceof Node\Stmt\Case_
                    || $n instanceof Node\Stmt\Block
                ) {
                    FunctionContractInjector::tagPrecedingAssignments($n->stmts, $this->refTaintedVars);
                } elseif ($n instanceof Node\Stmt\Declare_ && $n->stmts !== null) {
                    FunctionContractInjector::tagPrecedingAssignments($n->stmts, $this->refTaintedVars);
                }

                if ($n instanceof Node\Stmt\Return_) {
                    $hasExitGuards = $this->byRefParams !== [];

                    if ($this->isNativeVoid || $this->isByRefReturn || ($n->expr === null && ! $this->hasReturn)) {
                        $exitStmts = $hasExitGuards
                            ? ClosureContractInjector::buildClosureParamOutCheckStmts(
                                $this->closureKey,
                                $this->descVar,
                                $this->byRefParams,
                                $this->thisArg,
                                $this->needsReturnVars
                            )
                            : [];

                        if ($exitStmts !== []) {
                            $this->emitted = true;
                        }

                        $preEvalStmts = ($exitStmts !== [] || ($this->isByRefReturn && $this->hasReturn))
                            ? FunctionContractInjector::hoistReturnExprForExitChecks($n, $this->isByRefReturn)
                            : [];

                        if (! $this->hasReturn) {
                            return $exitStmts !== [] ? [...$preEvalStmts, ...$exitStmts, $n] : null;
                        }

                        $this->emitted = true;
                        $exprToWrap = $n->expr ?? new Node\Expr\ConstFetch(new Node\Name('null'));
                        $checkCall = ClosureContractInjector::buildClosureReturnCheckCall(
                            $this->closureKey,
                            $this->descVar,
                            $exprToWrap,
                            $this->thisArg,
                            $this->needsReturnVars
                        );

                        if ($this->isNativeVoid) {
                            return [...$preEvalStmts, ...$exitStmts, ...FunctionContractInjector::buildVoidReturnGuard($checkCall)];
                        }

                        return [...$preEvalStmts, ...$exitStmts, ...FunctionContractInjector::buildByRefReturnGuard($checkCall, $n, $n->getStartLine())];
                    }

                    $originalExpr = $n->expr;
                    $needsHoist = $hasExitGuards && $originalExpr !== null && ! FunctionContractInjector::isTrivialPureReturnExpr($originalExpr);
                    $origExprOrNull = $originalExpr ?? new Node\Expr\ConstFetch(new Node\Name('null'));
                    $valueExpr = $needsHoist ? new Node\Expr\Variable('__typephpRetVal') : $origExprOrNull;

                    $skipReturnCheck = ! $this->hasReturn;

                    if (! $skipReturnCheck) {
                        $isReturnElimSafe = $this->returnTypeNode !== null
                            && EliminationSafetyPolicy::isReturnEliminationSafe($this->closureNode, null, $this->returnTypeNode);

                        $skipReturnCheck = FunctionContractInjector::inlineVarSubsumesReturn(
                            $n,
                            $this->returnTypeNode,
                            $isReturnElimSafe,
                            $this->effectiveAliases,
                            $this->currentFile,
                            $this->currentNamespace
                        );

                        if (! $skipReturnCheck && $isReturnElimSafe && $this->returnTypeNode !== null) {
                            $assignedExpr = $n->getAttribute('typephp_preceding_assign_expr');
                            $candidateExpr = ($assignedExpr instanceof Node\Expr) ? $assignedExpr : $origExprOrNull;
                            $skipReturnCheck = StaticTypeEvaluator::satisfies(
                                $candidateExpr,
                                $this->returnTypeNode,
                                $this->currentFile,
                                [],
                                $this->currentNamespace
                            );
                        }
                    }

                    if ($skipReturnCheck) {
                        if (! $hasExitGuards) {
                            return null;
                        }

                        $this->emitted = true;
                        $n->expr = ClosureContractInjector::wrapClosureReturnExprWithExitGuards(
                            $this->closureKey,
                            $this->descVar,
                            $originalExpr,
                            $valueExpr,
                            $needsHoist,
                            $this->byRefParams,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars
                        );

                        return null;
                    }

                    $this->emitted = true;
                    $checkCall = ClosureContractInjector::buildClosureReturnCheckCall(
                        $this->closureKey,
                        $this->descVar,
                        $valueExpr,
                        $this->thisArg,
                        $this->needsReturnVars
                    );

                    $resultExpr = FunctionContractInjector::buildTernaryReturnExpr($checkCall, $n->getStartLine());

                    $n->expr = $hasExitGuards
                        ? ClosureContractInjector::wrapClosureReturnExprWithExitGuards(
                            $this->closureKey,
                            $this->descVar,
                            $originalExpr,
                            $resultExpr,
                            $needsHoist,
                            $this->byRefParams,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars
                        )
                        : $resultExpr;

                    return null;
                }

                return null;
            }
        };
        $traverser->addVisitor($visitor);

        /** @var array<Node\Stmt> $newStmts */
        $newStmts = $traverser->traverse($stmts);
        $emitted = $visitor->emitted;

        $lastStmt = FunctionContractInjector::getLastEffectiveStatement($newStmts);
        if (! $lastStmt instanceof Node\Stmt\Return_ && ! ($lastStmt instanceof Node\Stmt\Expression && $lastStmt->expr instanceof Node\Expr\Throw_)) {
            $exitStmts = $byRefParams !== []
                ? self::buildClosureParamOutCheckStmts($closureKey, $descVar, $byRefParams, $thisArg, $needsReturnVars)
                : [];

            if ($exitStmts !== []) {
                $emitted = true;
            }

            if (! $hasReturn) {
                if ($exitStmts !== []) {
                    $newStmts = [...$newStmts, ...$exitStmts];
                }
            } else {
                $emitted = true;
                $checkCall = self::buildClosureReturnCheckCall(
                    $closureKey,
                    $descVar,
                    new Node\Expr\ConstFetch(new Node\Name('null')),
                    $thisArg,
                    $needsReturnVars
                );

                if ($isNativeVoid) {
                    $newStmts = [...$newStmts, ...$exitStmts, ...FunctionContractInjector::buildVoidReturnGuard($checkCall)];
                } elseif ($isByRefReturn) {
                    $fallbackLine = $lastStmt instanceof Node\Stmt ? $lastStmt->getStartLine() : null;
                    $retStmt = new Node\Stmt\Return_(null);
                    $retStmt->setAttribute('typephp_injected', true);
                    $newStmts = [...$newStmts, ...$exitStmts, ...FunctionContractInjector::buildByRefReturnGuard($checkCall, $retStmt, $fallbackLine)];
                } else {
                    $fallbackLine = $lastStmt instanceof Node\Stmt ? $lastStmt->getStartLine() : null;
                    $retStmt = new Node\Stmt\Return_(FunctionContractInjector::buildTernaryReturnExpr($checkCall, $fallbackLine));
                    $retStmt->setAttribute('typephp_injected', true);
                    $newStmts = [...$newStmts, ...$exitStmts, $retStmt];
                }
            }
        }

        $emittedAnyCheck = $emitted;

        return $newStmts;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array{name?: ?string, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool}|null $classContext
     * @param array<string> $byRefParams
     * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
     *
     * @return array<Node\Stmt>
     */
    private static function wrapClosureGeneratorReturns(
        array $stmts,
        string $closureKey,
        Node\Expr\Variable $descVar,
        Node\Expr $thisArg,
        Node\Expr\Closure $closureNode,
        ?array $classContext,
        ?TypeNode $returnTypeNode,
        string $currentFile,
        bool $hasMethodTemplates,
        bool $needsReturnVars,
        array $byRefParams,
        ?string $currentNamespace,
        array $effectiveAliases,
        bool &$emittedAnyCheck
    ): array {
        $canEliminate = ! $hasMethodTemplates
            && ! ($classContext['hasTemplates'] ?? false)
            && EliminationSafetyPolicy::isGeneratorEliminationSafe($closureNode, null, $returnTypeNode);

        $genContract = ($canEliminate && $returnTypeNode !== null)
            ? GeneratorEvaluator::extractContract($returnTypeNode)
            : null;

        $explicitGenContract = ($returnTypeNode !== null && Config::isEliminateStaticallyProvenChecksEnabled())
            ? GeneratorEvaluator::extractContract($returnTypeNode)
            : null;

        $refTaintedVars = FunctionContractInjector::collectReferenceTaintedVariables($stmts, $closureNode->params, $closureNode->uses);

        if ($genContract !== null) {
            FunctionContractInjector::tagPrecedingAssignments($stmts, $refTaintedVars);
        }

        $needsGenKeyTracker = FunctionContractInjector::needsGeneratorKeyTracker($stmts, $genContract ?? $explicitGenContract);

        $traverser = new NodeTraverser();
        $visitor = new class (
            $closureKey,
            $descVar,
            $thisArg,
            $genContract,
            $explicitGenContract,
            $currentFile,
            $needsReturnVars,
            $byRefParams,
            $currentNamespace,
            $effectiveAliases,
            $refTaintedVars,
            $needsGenKeyTracker
        ) extends NodeVisitorAbstract {
            public bool $emitted = false;

            public bool $usedHoistedYieldOp = false;

            private int $yieldKeyCounter = 0;

            /**
             * @param array{key: ?TypeNode, value: ?TypeNode, send: ?TypeNode, return: ?TypeNode}|null $genContract
             * @param array{key: ?TypeNode, value: ?TypeNode, send: ?TypeNode, return: ?TypeNode}|null $explicitGenContract
             * @param array<string> $byRefParams
             * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
             * @param array<string, true> $refTaintedVars
             */
            public function __construct(
                private string $closureKey,
                private Node\Expr\Variable $descVar,
                private Node\Expr $thisArg,
                private ?array $genContract,
                private ?array $explicitGenContract,
                private string $currentFile,
                private bool $needsReturnVars,
                private array $byRefParams,
                private ?string $currentNamespace,
                private array $effectiveAliases,
                private array $refTaintedVars,
                private bool $needsGenKeyTracker
            ) {
            }

            public function enterNode(Node $n): int|Node|array|null
            {
                if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction || $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($this->genContract !== null) {
                    if (
                        $n instanceof Node\Stmt\If_
                        || $n instanceof Node\Stmt\Else_
                        || $n instanceof Node\Stmt\ElseIf_
                        || $n instanceof Node\Stmt\While_
                        || $n instanceof Node\Stmt\Do_
                        || $n instanceof Node\Stmt\For_
                        || $n instanceof Node\Stmt\Foreach_
                        || $n instanceof Node\Stmt\TryCatch
                        || $n instanceof Node\Stmt\Catch_
                        || $n instanceof Node\Stmt\Finally_
                        || $n instanceof Node\Stmt\Case_
                        || $n instanceof Node\Stmt\Block
                    ) {
                        FunctionContractInjector::tagPrecedingAssignments($n->stmts, $this->refTaintedVars);
                    } elseif ($n instanceof Node\Stmt\Declare_ && $n->stmts !== null) {
                        FunctionContractInjector::tagPrecedingAssignments($n->stmts, $this->refTaintedVars);
                    }
                }

                if ($n instanceof Node\Expr\Yield_) {
                    if ($n->getAttribute('typephp_wrapped') === true) {
                        return null;
                    }
                    $n->setAttribute('typephp_wrapped', true);

                    $assignedExpr = $n->getAttribute('typephp_preceding_assign_expr');
                    $precedingValueExpr = ($assignedExpr instanceof Node\Expr) ? $assignedExpr : null;

                    $wrapYield = $this->genContract === null
                        || ! GeneratorEvaluator::canEliminateYield(
                            $n,
                            $this->genContract['key'],
                            $this->genContract['value'],
                            $this->currentFile,
                            $precedingValueExpr,
                            $this->currentNamespace
                        );

                    $sendContract = $this->genContract ?? $this->explicitGenContract;
                    $wrapSend = $sendContract === null
                        || ! GeneratorEvaluator::canEliminateSend($sendContract['send']);

                    if (! $wrapYield && ! $wrapSend && $this->byRefParams === [] && ! $this->needsGenKeyTracker) {
                        return null;
                    }

                    $this->emitted = true;

                    $useHoistedYieldOp = $wrapYield
                        && ! $this->needsGenKeyTracker
                        && Config::isEliminateStaticallyProvenChecksEnabled();
                    if ($useHoistedYieldOp) {
                        $this->usedHoistedYieldOp = true;
                    }

                    return ClosureContractInjector::buildWrappedClosureYieldNode(
                        $n,
                        $this->closureKey,
                        $this->descVar,
                        $this->thisArg,
                        $wrapYield,
                        $wrapSend,
                        $this->byRefParams,
                        $this->needsReturnVars,
                        $this->needsGenKeyTracker,
                        $this->yieldKeyCounter++,
                        $useHoistedYieldOp
                    );
                }

                if ($n instanceof Node\Expr\YieldFrom) {
                    if ($n->getAttribute('typephp_wrapped') === true) {
                        return null;
                    }
                    $n->setAttribute('typephp_wrapped', true);

                    $canEliminateYieldFrom = $this->genContract !== null
                        && GeneratorEvaluator::canEliminateYieldFrom(
                            $n,
                            $this->genContract['key'],
                            $this->genContract['value'],
                            $this->currentFile,
                            $this->currentNamespace
                        );

                    if (! $canEliminateYieldFrom) {
                        $this->emitted = true;
                        $n->expr = new Node\Expr\FuncCall(
                            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::wrapClosureIterable'),
                            [
                                new Node\Arg(new Node\Scalar\String_($this->closureKey)),
                                new Node\Arg(clone $this->descVar),
                                new Node\Arg(new Node\Scalar\String_('return')),
                                new Node\Arg($n->expr),
                                new Node\Arg(clone $this->thisArg),
                            ]
                        );
                    }

                    if ($this->byRefParams !== []) {
                        $this->emitted = true;
                        $n->expr = ClosureContractInjector::buildClosureParamOutGuardExpr(
                            $this->closureKey,
                            $this->descVar,
                            $this->byRefParams,
                            $n->expr,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars
                        );
                    }

                    return null;
                }

                if ($n instanceof Node\Stmt\Return_) {
                    if ($n->getAttribute('typephp_generator_return_wrapped') === true) {
                        return null;
                    }
                    $n->setAttribute('typephp_generator_return_wrapped', true);

                    $hasExitGuards = $this->byRefParams !== [];
                    $originalExpr = $n->expr;
                    $needsHoist = $hasExitGuards && $originalExpr !== null && ! FunctionContractInjector::isTrivialPureReturnExpr($originalExpr);
                    $origExprOrNull = $originalExpr ?? new Node\Expr\ConstFetch(new Node\Name('null'));
                    $valueExpr = $needsHoist ? new Node\Expr\Variable('__typephpRetVal') : $origExprOrNull;

                    $skipGenReturnCheck = FunctionContractInjector::inlineVarSubsumesReturn(
                        $n,
                        $this->genContract['return'] ?? null,
                        $this->genContract !== null,
                        $this->effectiveAliases,
                        $this->currentFile,
                        $this->currentNamespace
                    );

                    if (! $skipGenReturnCheck) {
                        $assignedExpr = $n->getAttribute('typephp_preceding_assign_expr');
                        $candidateExpr = ($assignedExpr instanceof Node\Expr) ? $assignedExpr : $origExprOrNull;

                        $skipGenReturnCheck = ($this->genContract !== null
                            && GeneratorEvaluator::canEliminateGeneratorReturn(
                                $candidateExpr,
                                $this->genContract['return'],
                                $this->currentFile,
                                [],
                                $this->currentNamespace
                            ))
                            || ($this->explicitGenContract !== null && $this->explicitGenContract['return'] === null);
                    }

                    if ($skipGenReturnCheck) {
                        if (! $hasExitGuards) {
                            return $n;
                        }

                        $this->emitted = true;
                        if ($originalExpr === null) {
                            $exitStmts = ClosureContractInjector::buildClosureParamOutCheckStmts(
                                $this->closureKey,
                                $this->descVar,
                                $this->byRefParams,
                                $this->thisArg,
                                $this->needsReturnVars
                            );

                            return [...$exitStmts, $n];
                        }

                        $n->expr = ClosureContractInjector::wrapClosureReturnExprWithExitGuards(
                            $this->closureKey,
                            $this->descVar,
                            $originalExpr,
                            $valueExpr,
                            $needsHoist,
                            $this->byRefParams,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars
                        );

                        return $n;
                    }

                    $this->emitted = true;
                    $scopeArg = new Node\Expr\BinaryOp\Coalesce(
                        new Node\Expr\Variable('__typephpScope'),
                        new Node\Expr\ConstFetch(new Node\Name('null'))
                    );

                    $checkCall = new Node\Expr\FuncCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureGeneratorReturn'),
                        [
                            new Node\Arg(new Node\Scalar\String_($this->closureKey)),
                            new Node\Arg(clone $this->descVar),
                            new Node\Arg($valueExpr),
                            new Node\Arg(clone $this->thisArg),
                            new Node\Arg($scopeArg),
                        ]
                    );

                    $resultExpr = FunctionContractInjector::buildTernaryReturnExpr($checkCall, $n->getStartLine());

                    $n->expr = $hasExitGuards
                        ? ClosureContractInjector::wrapClosureReturnExprWithExitGuards(
                            $this->closureKey,
                            $this->descVar,
                            $originalExpr,
                            $resultExpr,
                            $needsHoist,
                            $this->byRefParams,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars
                        )
                        : $resultExpr;

                    return $n;
                }

                return null;
            }
        };
        $traverser->addVisitor($visitor);

        /** @var array<Node\Stmt> $newStmts */
        $newStmts = $traverser->traverse($stmts);
        $emitted = $visitor->emitted;

        if ($visitor->usedHoistedYieldOp) {
            $yieldOpInitStmt = new Node\Stmt\Expression(
                new Node\Expr\Assign(
                    new Node\Expr\Variable('__typephpYldOp'),
                    new Node\Expr\StaticCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                        'getFastClosureYieldOp',
                        [
                            new Node\Arg(new Node\Scalar\String_($closureKey)),
                            new Node\Arg(clone $descVar),
                            new Node\Arg(clone $thisArg),
                            new Node\Arg(new Node\Expr\BinaryOp\Coalesce(
                                new Node\Expr\Variable('__typephpScope'),
                                new Node\Expr\ConstFetch(new Node\Name('null'))
                            )),
                        ]
                    )
                )
            );
            $yieldOpInitStmt->setAttribute('typephp_injected', true);
            $newStmts = [$yieldOpInitStmt, ...$newStmts];
        }

        if ($needsGenKeyTracker) {
            $emitted = true;
            $genKeyInitStmt = new Node\Stmt\Expression(
                new Node\Expr\Assign(
                    new Node\Expr\Variable('__typephpGenKey'),
                    new Node\Scalar\LNumber(-1)
                )
            );
            $genKeyInitStmt->setAttribute('typephp_injected', true);
            $newStmts = [$genKeyInitStmt, ...$newStmts];
        }

        $lastStmt = FunctionContractInjector::getLastEffectiveStatement($newStmts);
        if (! $lastStmt instanceof Node\Stmt\Return_ && ! ($lastStmt instanceof Node\Stmt\Expression && $lastStmt->expr instanceof Node\Expr\Throw_)) {
            $exitStmts = $byRefParams !== []
                ? self::buildClosureParamOutCheckStmts($closureKey, $descVar, $byRefParams, $thisArg, $needsReturnVars)
                : [];

            if ($exitStmts !== []) {
                $emitted = true;
                $newStmts = [...$newStmts, ...$exitStmts];
            }

            $canSkipImplicitGenReturn = ($genContract !== null
                && GeneratorEvaluator::canEliminateGeneratorReturn(null, $genContract['return'], $currentFile, [], $currentNamespace))
                || ($explicitGenContract !== null && $explicitGenContract['return'] === null);

            if (! $canSkipImplicitGenReturn) {
                $emitted = true;
                $scopeArg = new Node\Expr\BinaryOp\Coalesce(
                    new Node\Expr\Variable('__typephpScope'),
                    new Node\Expr\ConstFetch(new Node\Name('null'))
                );

                $checkCall = new Node\Expr\FuncCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureGeneratorReturn'),
                    [
                        new Node\Arg(new Node\Scalar\String_($closureKey)),
                        new Node\Arg(clone $descVar),
                        new Node\Arg(new Node\Expr\ConstFetch(new Node\Name('null'))),
                        new Node\Arg(clone $thisArg),
                        new Node\Arg($scopeArg),
                    ]
                );

                $fallbackLine = $lastStmt instanceof Node\Stmt ? $lastStmt->getStartLine() : null;
                $retStmt = new Node\Stmt\Return_(FunctionContractInjector::buildTernaryReturnExpr($checkCall, $fallbackLine));
                $retStmt->setAttribute('typephp_injected', true);
                $retStmt->setAttribute('typephp_generator_return_wrapped', true);
                $newStmts[] = $retStmt;
            }
        }

        $emittedAnyCheck = $emitted;

        return $newStmts;
    }

    public static function buildClosureReturnCheckCall(
        string $closureKey,
        Node\Expr $descExpr,
        Node\Expr $exprToWrap,
        Node\Expr $thisArg,
        bool $needsReturnVars = false
    ): Node\Expr\FuncCall {
        $varsArg = $needsReturnVars
            ? new Node\Expr\Variable('_typephpArgs')
            : new Node\Expr\Array_();

        return new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureReturn'),
            [
                new Node\Arg(new Node\Scalar\String_($closureKey)),
                new Node\Arg(clone $descExpr),
                new Node\Arg($exprToWrap),
                new Node\Arg(clone $thisArg),
                new Node\Arg($varsArg),
            ]
        );
    }

    /**
     * @param array<string> $byRefParamNames
     *
     * @return list<Node\Stmt>
     */
    public static function buildClosureParamOutCheckStmts(
        string $closureKey,
        Node\Expr $descExpr,
        array $byRefParamNames,
        Node\Expr $thisArg,
        bool $needsReturnVars = false
    ): array {
        $varsArg = $needsReturnVars
            ? new Node\Expr\Variable('_typephpArgs')
            : new Node\Expr\Array_();

        $stmts = [];
        foreach ($byRefParamNames as $pName) {
            $checkCall = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureParamOut'),
                [
                    new Node\Arg(new Node\Scalar\String_($closureKey)),
                    new Node\Arg(clone $descExpr),
                    new Node\Arg(new Node\Scalar\String_($pName)),
                    new Node\Arg(new Node\Expr\Variable($pName)),
                    new Node\Arg(clone $thisArg),
                    new Node\Arg(clone $varsArg),
                ]
            );

            $ifStmt = new Node\Stmt\If_(
                new Node\Expr\Instanceof_(
                    new Node\Expr\Assign(new Node\Expr\Variable('__typephpErr'), $checkCall),
                    new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                ),
                ['stmts' => [FunctionContractInjector::buildTypeErrorThrowStmt(new Node\Expr\Variable('__typephpErr'))]]
            );
            $ifStmt->setAttribute('typephp_injected', true);
            $stmts[] = $ifStmt;
        }

        return $stmts;
    }

    /**
     * @param array<string> $byRefParamNames
     */
    public static function buildClosureParamOutGuardExpr(
        string $closureKey,
        Node\Expr $descExpr,
        array $byRefParamNames,
        Node\Expr $innerExpr,
        Node\Expr $thisArg,
        ?int $line = null,
        bool $needsReturnVars = false
    ): Node\Expr {
        $varsArg = $needsReturnVars
            ? new Node\Expr\Variable('_typephpArgs')
            : new Node\Expr\Array_();

        $expr = $innerExpr;
        foreach (array_reverse($byRefParamNames) as $pName) {
            $checkCall = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureParamOut'),
                [
                    new Node\Arg(new Node\Scalar\String_($closureKey)),
                    new Node\Arg(clone $descExpr),
                    new Node\Arg(new Node\Scalar\String_($pName)),
                    new Node\Arg(new Node\Expr\Variable($pName)),
                    new Node\Arg(clone $thisArg),
                    new Node\Arg(clone $varsArg),
                ]
            );

            $expr = new Node\Expr\Ternary(
                new Node\Expr\Instanceof_(
                    new Node\Expr\Assign(new Node\Expr\Variable('__typephpErr'), $checkCall),
                    new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                ),
                FunctionContractInjector::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpErr'), $line),
                $expr
            );
        }

        return $expr;
    }

    /**
     * @param array<string> $byRefParamNames
     */
    public static function wrapClosureReturnExprWithExitGuards(
        string $closureKey,
        Node\Expr $descExpr,
        ?Node\Expr $originalExpr,
        Node\Expr $resultExpr,
        bool $needsHoist,
        array $byRefParamNames,
        Node\Expr $thisArg,
        ?int $line = null,
        bool $needsReturnVars = false
    ): Node\Expr {
        $guarded = $byRefParamNames !== []
            ? self::buildClosureParamOutGuardExpr($closureKey, $descExpr, $byRefParamNames, $resultExpr, $thisArg, $line, $needsReturnVars)
            : $resultExpr;

        if ($needsHoist && $originalExpr !== null) {
            $guarded = new Node\Expr\Ternary(
                new Node\Expr\BinaryOp\BooleanAnd(
                    new Node\Expr\Assign(new Node\Expr\Variable('__typephpRetVal'), $originalExpr),
                    new Node\Expr\ConstFetch(new Node\Name('false'))
                ),
                new Node\Expr\ConstFetch(new Node\Name('null')),
                $guarded
            );
        }

        return $guarded;
    }

    /**
     * @param array<string> $byRefParams
     */
    public static function buildWrappedClosureYieldNode(
        Node\Expr\Yield_ $n,
        string $closureKey,
        Node\Expr $descExpr,
        Node\Expr $thisArg,
        bool $wrapYield = true,
        bool $wrapSend = true,
        array $byRefParams = [],
        bool $needsReturnVars = false,
        bool $needsGenKeyTracker = false,
        int $yieldKeyIndex = 0,
        bool $useHoistedYieldOp = false
    ): Node\Expr {
        $scopeArg = new Node\Expr\BinaryOp\Coalesce(
            new Node\Expr\Variable('__typephpScope'),
            new Node\Expr\ConstFetch(new Node\Name('null'))
        );

        $preEvalHoistedValue = null;
        $postCheckKeyTracker = null;

        if ($needsGenKeyTracker) {
            if ($n->key !== null) {
                $keyTemp = new Node\Expr\Variable('__typephpYldKey' . $yieldKeyIndex);
                $keyAssign = new Node\Expr\Assign($keyTemp, $n->key);
                $keyAssign->setAttribute('typephp_needs_parens', true);
                $n->key = $keyAssign;
                $checkKeyExpr = clone $keyTemp;

                $trackCall = new Node\Expr\FuncCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::trackYieldKey'),
                    [
                        new Node\Arg(clone $keyTemp),
                        new Node\Arg(new Node\Expr\Variable('__typephpGenKey')),
                    ]
                );

                if (! $wrapYield) {
                    $falseNode = new Node\Expr\ConstFetch(new Node\Name('false'));
                    $trackStep = new Node\Expr\Ternary($trackCall, $falseNode, clone $falseNode);
                    $origVal = $n->value ?? new Node\Expr\ConstFetch(new Node\Name('null'));

                    if ($n->value !== null && ! FunctionContractInjector::isTrivialPureReturnExpr($n->value)) {
                        $valTemp = new Node\Expr\Variable('__typephpYldVal' . $yieldKeyIndex);
                        $evalValFirst = new Node\Expr\Ternary(new Node\Expr\Assign($valTemp, $origVal), clone $falseNode, clone $falseNode);
                        $n->value = new Node\Expr\Ternary(
                            new Node\Expr\BinaryOp\BooleanOr($evalValFirst, $trackStep),
                            new Node\Expr\ConstFetch(new Node\Name('null')),
                            clone $valTemp
                        );
                    } else {
                        $n->value = new Node\Expr\Ternary(
                            $trackStep,
                            new Node\Expr\ConstFetch(new Node\Name('null')),
                            $origVal
                        );
                    }
                } else {
                    $postCheckKeyTracker = $trackCall;
                }
            } else {
                $preIncKey = new Node\Expr\PreInc(new Node\Expr\Variable('__typephpGenKey'));

                if (! $wrapYield) {
                    $falseNode = new Node\Expr\ConstFetch(new Node\Name('false'));
                    $incStep = new Node\Expr\Ternary($preIncKey, $falseNode, clone $falseNode);
                    $origVal = $n->value ?? new Node\Expr\ConstFetch(new Node\Name('null'));

                    if ($n->value !== null && ! FunctionContractInjector::isTrivialPureReturnExpr($n->value)) {
                        $valTemp = new Node\Expr\Variable('__typephpYldVal' . $yieldKeyIndex);
                        $evalValFirst = new Node\Expr\Ternary(new Node\Expr\Assign($valTemp, $origVal), clone $falseNode, clone $falseNode);
                        $n->value = new Node\Expr\Ternary(
                            new Node\Expr\BinaryOp\BooleanOr($evalValFirst, $incStep),
                            new Node\Expr\ConstFetch(new Node\Name('null')),
                            clone $valTemp
                        );
                    } else {
                        $n->value = new Node\Expr\Ternary(
                            $incStep,
                            new Node\Expr\ConstFetch(new Node\Name('null')),
                            $origVal
                        );
                    }
                    $checkKeyExpr = new Node\Scalar\LNumber(0);
                } else {
                    $checkKeyExpr = new Node\Expr\BinaryOp\Plus(
                        new Node\Expr\Variable('__typephpGenKey'),
                        new Node\Scalar\LNumber(1)
                    );
                    $postCheckKeyTracker = $preIncKey;

                    if ($n->value !== null && ! FunctionContractInjector::isTrivialPureReturnExpr($n->value)) {
                        $valTemp = new Node\Expr\Variable('__typephpYldVal' . $yieldKeyIndex);
                        $falseNode = new Node\Expr\ConstFetch(new Node\Name('false'));
                        $preEvalHoistedValue = [
                            new Node\Expr\Ternary(new Node\Expr\Assign($valTemp, $n->value), $falseNode, clone $falseNode),
                            clone $valTemp,
                        ];
                    }
                }
            }
        } elseif ($n->key !== null) {
            $needsKeyTemp = $wrapYield && (
                FunctionContractInjector::exprMayMutateVar($n->key)
                || ($useHoistedYieldOp && (! FunctionContractInjector::isTrivialPureYieldKeyExpr($n->key) || ($n->value !== null && FunctionContractInjector::exprMayMutateVar($n->value))))
            );
            if ($needsKeyTemp) {
                $keyTemp = new Node\Expr\Variable('__typephpYldKey' . $yieldKeyIndex);
                $keyAssign = new Node\Expr\Assign($keyTemp, $n->key);
                $keyAssign->setAttribute('typephp_needs_parens', true);
                $n->key = $keyAssign;
                $checkKeyExpr = clone $keyTemp;
            } else {
                $checkKeyExpr = clone $n->key;
            }
        } else {
            $checkKeyExpr = new Node\Scalar\LNumber(0);
        }

        if ($wrapYield) {
            if ($useHoistedYieldOp && ! $needsGenKeyTracker && $postCheckKeyTracker === null) {
                $rawValExpr = $n->value ?? new Node\Expr\ConstFetch(new Node\Name('null'));
                if (FunctionContractInjector::isTrivialPureReturnExpr($rawValExpr)) {
                    $checkYieldCall = new Node\Expr\FuncCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureYield'),
                        [
                            new Node\Arg(new Node\Scalar\String_($closureKey)),
                            new Node\Arg(clone $descExpr),
                            new Node\Arg(clone $checkKeyExpr),
                            new Node\Arg($rawValExpr),
                            new Node\Arg(clone $thisArg),
                            new Node\Arg(clone $scopeArg),
                        ]
                    );
                    $slowYield = new Node\Expr\Ternary(
                        new Node\Expr\Instanceof_(
                            new Node\Expr\Assign(new Node\Expr\Variable('__typephpYld'), $checkYieldCall),
                            new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                        ),
                        FunctionContractInjector::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpYld'), $n->getStartLine()),
                        new Node\Expr\Variable('__typephpYld')
                    );

                    $n->value = new Node\Expr\Ternary(
                        FunctionContractInjector::buildInlineYieldCheckExpr($checkKeyExpr, $rawValExpr),
                        clone $rawValExpr,
                        $slowYield
                    );
                } else {
                    $valTemp = new Node\Expr\Variable('__typephpYldV' . $yieldKeyIndex);
                    $checkYieldCall = new Node\Expr\FuncCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureYield'),
                        [
                            new Node\Arg(new Node\Scalar\String_($closureKey)),
                            new Node\Arg(clone $descExpr),
                            new Node\Arg(clone $checkKeyExpr),
                            new Node\Arg(clone $valTemp),
                            new Node\Arg(clone $thisArg),
                            new Node\Arg(clone $scopeArg),
                        ]
                    );
                    $slowYield = new Node\Expr\Ternary(
                        new Node\Expr\Instanceof_(
                            new Node\Expr\Assign(new Node\Expr\Variable('__typephpYld'), $checkYieldCall),
                            new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                        ),
                        FunctionContractInjector::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpYld'), $n->getStartLine()),
                        new Node\Expr\Variable('__typephpYld')
                    );

                    $assignAndFalse = new Node\Expr\BinaryOp\BooleanAnd(
                        new Node\Expr\Assign($valTemp, $rawValExpr),
                        new Node\Expr\ConstFetch(new Node\Name('false'))
                    );

                    $n->value = new Node\Expr\Ternary(
                        new Node\Expr\BinaryOp\BooleanOr(
                            $assignAndFalse,
                            FunctionContractInjector::buildInlineYieldCheckExpr($checkKeyExpr, clone $valTemp)
                        ),
                        clone $valTemp,
                        $slowYield
                    );
                }
            } else {
                $valArgExpr = $preEvalHoistedValue !== null
                    ? $preEvalHoistedValue[1]
                    : ($n->value ?? new Node\Expr\ConstFetch(new Node\Name('null')));

                $checkYieldCall = new Node\Expr\FuncCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureYield'),
                    [
                        new Node\Arg(new Node\Scalar\String_($closureKey)),
                        new Node\Arg(clone $descExpr),
                        new Node\Arg($checkKeyExpr),
                        new Node\Arg($valArgExpr),
                        new Node\Arg(clone $thisArg),
                        new Node\Arg(clone $scopeArg),
                    ]
                );

                $yieldSuccessExpr = new Node\Expr\Variable('__typephpYld');
                if ($postCheckKeyTracker !== null) {
                    $falseNode = new Node\Expr\ConstFetch(new Node\Name('false'));
                    $yieldSuccessExpr = new Node\Expr\Ternary(
                        new Node\Expr\Ternary($postCheckKeyTracker, $falseNode, clone $falseNode),
                        new Node\Expr\ConstFetch(new Node\Name('null')),
                        $yieldSuccessExpr
                    );
                }

                $wrappedVal = new Node\Expr\Ternary(
                    new Node\Expr\Instanceof_(
                        new Node\Expr\Assign(new Node\Expr\Variable('__typephpYld'), $checkYieldCall),
                        new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                    ),
                    FunctionContractInjector::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpYld'), $n->getStartLine()),
                    $yieldSuccessExpr
                );

                $n->value = $preEvalHoistedValue !== null
                    ? new Node\Expr\Ternary($preEvalHoistedValue[0], new Node\Expr\ConstFetch(new Node\Name('null')), $wrappedVal)
                    : $wrappedVal;
            }
        }

        if ($byRefParams !== []) {
            $valExpr = $n->value ?? new Node\Expr\ConstFetch(new Node\Name('null'));
            $n->value = self::buildClosureParamOutGuardExpr($closureKey, $descExpr, $byRefParams, $valExpr, $thisArg, $n->getStartLine(), $needsReturnVars);
        }

        if (! $wrapSend) {
            return $n;
        }

        $sndVar = static fn (): Node\Expr\Variable => new Node\Expr\Variable('__typephpSnd');
        $checkSendCall = new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkClosureSend'),
            [
                new Node\Arg(new Node\Scalar\String_($closureKey)),
                new Node\Arg(clone $descExpr),
                new Node\Arg($sndVar()),
                new Node\Arg(clone $thisArg),
                new Node\Arg($scopeArg),
            ]
        );

        $slowSend = new Node\Expr\Ternary(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign($sndVar(), $checkSendCall),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            FunctionContractInjector::buildTypeErrorThrowExpr($sndVar()),
            $sndVar()
        );

        return new Node\Expr\Ternary(
            new Node\Expr\BinaryOp\Identical(
                new Node\Expr\Assign($sndVar(), $n),
                new Node\Expr\ConstFetch(new Node\Name('null'))
            ),
            new Node\Expr\ConstFetch(new Node\Name('null')),
            $slowSend
        );
    }

    /**
     * @param array<Node\Param> $params
     */
    private static function buildArgsArray(array $params): Node\Expr\Array_
    {
        $items = [];
        foreach ($params as $param) {
            if ($param->var instanceof Node\Expr\Variable && \is_string($param->var->name)) {
                $pName = $param->var->name;
                $items[] = new Node\ArrayItem(
                    new Node\Expr\Variable($pName),
                    new Node\Scalar\String_($pName)
                );
            }
        }

        return new Node\Expr\Array_($items);
    }

    /**
     * @return array<string, true>
     */
    private static function extractLocallyDefinedAliasNames(PhpDocNode $phpDocNode): array
    {
        $defined = [];

        foreach ([...$phpDocNode->getTagsByName('@phpstan-type'), ...$phpDocNode->getTagsByName('@psalm-type')] as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode) {
                $defined[$tag->value->alias] = true;
            }
        }

        foreach ([...$phpDocNode->getTagsByName('@phpstan-import-type'), ...$phpDocNode->getTagsByName('@psalm-import-type')] as $tag) {
            if ($tag->value instanceof TypeAliasImportTagValueNode) {
                $defined[$tag->value->importedAs ?? $tag->value->importedAlias] = true;
            }
        }

        return $defined;
    }

    /**
     * Prepends outer closure `@phpstan-type` definitions (both plain and generic) into the descriptor
     * docblock so nested closures can resolve outer closure aliases at runtime even when the outer
     * closure has no reflection entry.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $enclosingClosureAliases
     * @param array<string, true> $locallyDefinedAliases
     */
    private static function embedEnclosingClosureAliases(
        string $docText,
        array $enclosingClosureAliases,
        array $locallyDefinedAliases = []
    ): string {
        if ($enclosingClosureAliases === [] || ! str_starts_with($docText, '/**')) {
            return $docText;
        }

        $syntheticLines = [];
        /** @var array<string, true> $emitted */
        $emitted = $locallyDefinedAliases;

        foreach ($enclosingClosureAliases as $aName => $aEntry) {
            if (isset($emitted[$aName])) {
                continue;
            }

            if ($aEntry instanceof GenericTypeAlias) {
                foreach ($aEntry->scopeAliases as $siblingName => $siblingAlias) {
                    if (! isset($emitted[$siblingName]) && ! isset($enclosingClosureAliases[$siblingName])) {
                        $syntheticLines[] = self::formatGenericAliasTag($siblingName, $siblingAlias);
                        $emitted[$siblingName] = true;
                    }
                }

                $syntheticLines[] = self::formatGenericAliasTag($aName, $aEntry);
                $emitted[$aName] = true;
            } else {
                $typeStr = preg_replace('/[\r\n]+/', ' ', (string) $aEntry) ?? (string) $aEntry;
                $syntheticLines[] = ' * @phpstan-type ' . $aName . ' ' . $typeStr;
                $emitted[$aName] = true;
            }
        }

        if ($syntheticLines === []) {
            return $docText;
        }

        $rest = ltrim(substr($docText, 3), "\r\n");
        if (! str_contains($rest, "\n")) {
            $rest = ' * ' . ltrim($rest);
        }

        return "/**\n" . implode("\n", $syntheticLines) . "\n" . $rest;
    }

    private static function formatGenericAliasTag(string $aliasName, GenericTypeAlias $alias): string
    {
        $paramParts = [];
        foreach ($alias->templateTypes as $tTag) {
            $part = $tTag->name;
            if ($tTag->bound !== null) {
                $part .= ' of ' . (string) $tTag->bound;
            }
            if ($tTag->lowerBound !== null) {
                $part .= ' super ' . (string) $tTag->lowerBound;
            }
            if ($tTag->default !== null) {
                $part .= ' = ' . (string) $tTag->default;
            }
            $paramParts[] = $part;
        }

        $bodyStr = preg_replace('/[\r\n]+/', ' ', (string) $alias->type) ?? (string) $alias->type;

        return ' * @phpstan-type ' . $aliasName . '<' . implode(', ', $paramParts) . '> ' . $bodyStr;
    }

    /**
     * @param array{name?: ?string, isAnonymous?: bool}|null $classContext
     */
    private static function resolveThisArg(Node\Expr\Closure|Node\Expr\ArrowFunction $node, ?array $classContext): Node\Expr
    {
        if ($classContext === null || (! isset($classContext['name']) && ($classContext['isAnonymous'] ?? false) === false)) {
            return new Node\Expr\ConstFetch(new Node\Name('null'));
        }

        if ($node->static) {
            return new Node\Expr\ClassConstFetch(new Node\Name('static'), 'class');
        }

        return new Node\Expr\Ternary(
            new Node\Expr\Isset_([new Node\Expr\Variable('this')]),
            new Node\Expr\Variable('this'),
            new Node\Expr\ClassConstFetch(new Node\Name('static'), 'class')
        );
    }

    /**
     * Builds the compact descriptor tuple AST passed to RuntimeTypeChecker closure facades.
     * Uses KIND_DOUBLE_QUOTED for $docText so newlines are escaped as `\n` (zero line-number drift).
     *
     * @param array{name?: ?string, isAnonymous?: bool}|null $classContext
     */
    private static function buildDescriptorAst(
        string $docText,
        Node\Expr\Closure|Node\Expr\ArrowFunction $node,
        ?array $classContext,
        string $namespace,
        ?string $enclosingCallable = null
    ): Node\Expr\Array_ {
        $enclosingClassExpr = new Node\Expr\ConstFetch(new Node\Name('null'));
        if ($classContext !== null) {
            if (($classContext['isAnonymous'] ?? false) === true) {
                $enclosingClassExpr = new Node\Scalar\MagicConst\Class_();
            } elseif (isset($classContext['name']) && \is_string($classContext['name'])) {
                $enclosingClassExpr = new Node\Scalar\String_($classContext['name']);
            }
        }

        $enclosingCallableExpr = $enclosingCallable !== null && $enclosingCallable !== ''
            ? new Node\Scalar\String_($enclosingCallable)
            : new Node\Expr\ConstFetch(new Node\Name('null'));

        $paramsMetaItems = [];
        foreach ($node->params as $param) {
            if (! ($param->var instanceof Node\Expr\Variable) || ! \is_string($param->var->name)) {
                continue;
            }

            $paramsMetaItems[] = new Node\ArrayItem(
                new Node\Expr\Array_([
                    new Node\ArrayItem(new Node\Scalar\String_($param->var->name)),
                    new Node\ArrayItem(self::boolAst($param->variadic)),
                    new Node\ArrayItem(self::boolAst(self::astParamAllowsNullNatively($param))),
                    new Node\ArrayItem(self::boolAst(self::astParamIsSensitive($param))),
                    new Node\ArrayItem(self::boolAst(! $param->variadic && self::isAstNonNullArrayType($param->type))),
                    new Node\ArrayItem(self::boolAst(self::isAstArrayOrIterableType($param->type))),
                    new Node\ArrayItem(self::boolAst($param->byRef)),
                ])
            );
        }

        return new Node\Expr\Array_([
            new Node\ArrayItem(new Node\Scalar\String_($docText, ['kind' => Node\Scalar\String_::KIND_DOUBLE_QUOTED])),
            new Node\ArrayItem(new Node\Scalar\MagicConst\File()),
            new Node\ArrayItem(new Node\Scalar\LNumber(max(1, $node->getStartLine()))),
            new Node\ArrayItem(new Node\Scalar\String_($namespace)),
            new Node\ArrayItem($enclosingClassExpr),
            new Node\ArrayItem(new Node\Expr\Array_($paramsMetaItems)),
            new Node\ArrayItem(self::boolAst(self::astReturnAllowsNullNatively($node->returnType))),
            new Node\ArrayItem(self::boolAst(self::isAstNonNullArrayType($node->returnType))),
            new Node\ArrayItem($enclosingCallableExpr),
        ]);
    }

    private static function boolAst(bool $value): Node\Expr\ConstFetch
    {
        return new Node\Expr\ConstFetch(new Node\Name($value ? 'true' : 'false'));
    }

    private static function astParamAllowsNullNatively(Node\Param $param): bool
    {
        $hasNullDefault = $param->default instanceof Node\Expr\ConstFetch
            && strtolower($param->default->name->toString()) === 'null';

        $type = $param->type;
        if ($type === null) {
            return $hasNullDefault;
        }

        if ($type instanceof Node\NullableType) {
            return true;
        }

        if ($type instanceof Node\Identifier) {
            $lower = strtolower($type->name);
            if ($lower === 'mixed') {
                return false;
            }

            return $lower === 'null' || $hasNullDefault;
        }

        if ($type instanceof Node\UnionType) {
            foreach ($type->types as $t) {
                if ($t instanceof Node\Identifier && strtolower($t->name) === 'null') {
                    return true;
                }
            }
        }

        return $hasNullDefault;
    }

    private static function astParamIsSensitive(Node\Param $param): bool
    {
        foreach ($param->attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $name = ltrim($attr->name->toString(), '\\');
                if ($name === 'SensitiveParameter' || str_ends_with($name, '\\SensitiveParameter')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function astReturnAllowsNullNatively(Node\Identifier|Node\Name|Node\ComplexType|null $type): bool
    {
        if ($type === null) {
            return false;
        }

        if ($type instanceof Node\NullableType) {
            return true;
        }

        if ($type instanceof Node\Identifier) {
            return strtolower($type->name) === 'null';
        }

        if ($type instanceof Node\UnionType) {
            foreach ($type->types as $t) {
                if ($t instanceof Node\Identifier && strtolower($t->name) === 'null') {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isAstNonNullArrayType(Node\Identifier|Node\Name|Node\ComplexType|null $type): bool
    {
        return $type instanceof Node\Identifier && strtolower($type->name) === 'array';
    }

    private static function isAstArrayOrIterableType(Node\Identifier|Node\Name|Node\ComplexType|null $type): bool
    {
        while ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        return $type instanceof Node\Identifier
            && \in_array(strtolower($type->name), ['array', 'iterable'], true);
    }
}
