<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast;

use Composer\Autoload\ClassLoader;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasImportTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\InvalidTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Docblock\BoundedAliasTypeNode;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockNormalizer;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\GenericTypeAlias;
use TypePHP\Internal\Docblock\InvalidGenericAliasBoundTypeNode;
use TypePHP\Internal\Io\CacheManager;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\StubManager;

/**
 * @internal AST Node Visitor that injects contract checks, scope tracking, property hook validation, and parameter/return wrappers into functions and methods.
 */
final class ContractVisitor extends NodeVisitorAbstract
{
    private const ASSIGN_OP_MAP = [
        Node\Expr\AssignOp\Plus::class => Node\Expr\BinaryOp\Plus::class,
        Node\Expr\AssignOp\Minus::class => Node\Expr\BinaryOp\Minus::class,
        Node\Expr\AssignOp\Mul::class => Node\Expr\BinaryOp\Mul::class,
        Node\Expr\AssignOp\Div::class => Node\Expr\BinaryOp\Div::class,
        Node\Expr\AssignOp\Mod::class => Node\Expr\BinaryOp\Mod::class,
        Node\Expr\AssignOp\Concat::class => Node\Expr\BinaryOp\Concat::class,
        Node\Expr\AssignOp\Pow::class => Node\Expr\BinaryOp\Pow::class,
        Node\Expr\AssignOp\BitwiseAnd::class => Node\Expr\BinaryOp\BitwiseAnd::class,
        Node\Expr\AssignOp\BitwiseOr::class => Node\Expr\BinaryOp\BitwiseOr::class,
        Node\Expr\AssignOp\BitwiseXor::class => Node\Expr\BinaryOp\BitwiseXor::class,
        Node\Expr\AssignOp\ShiftLeft::class => Node\Expr\BinaryOp\ShiftLeft::class,
        Node\Expr\AssignOp\ShiftRight::class => Node\Expr\BinaryOp\ShiftRight::class,
    ];

    private const BY_REF_BUILTIN_FUNCTIONS = [
        'preg_match' => [2 => true],
        'preg_match_all' => [2 => true],
        'sort' => [0 => true],
        'rsort' => [0 => true],
        'asort' => [0 => true],
        'arsort' => [0 => true],
        'ksort' => [0 => true],
        'krsort' => [0 => true],
        'usort' => [0 => true],
        'uasort' => [0 => true],
        'uksort' => [0 => true],
        'natcasesort' => [0 => true],
        'natsort' => [0 => true],
        'shuffle' => [0 => true],
        'array_multisort' => [0 => true, 1 => true, 2 => true],
        'array_push' => [0 => true],
        'array_pop' => [0 => true],
        'array_shift' => [0 => true],
        'array_unshift' => [0 => true],
        'array_splice' => [0 => true],
        'array_walk' => [0 => true],
        'array_walk_recursive' => [0 => true],
        'reset' => [0 => true],
        'end' => [0 => true],
        'next' => [0 => true],
        'prev' => [0 => true],
        'each' => [0 => true],
        'parse_str' => [1 => true],
        'openssl_random_pseudo_bytes' => [1 => true],
    ];

    private const NON_MUTATING_BY_REF_BUILTINS = [
        'reset' => true,
        'end' => true,
        'next' => true,
        'prev' => true,
        'each' => true,
    ];

    /**
     * @var array<string, array<string|int, string>>
     */
    private static array $parsedShapeCache = [];

    /**
     * @var array<string, TypeNode|false>
     */
    private static array $parsedUnsetTypeCache = [];

    /**
     * In-memory cache of class-level aliases resolved from AST without invoking PHP autoloading.
     *
     * @var array<string, array<string, TypeNode|GenericTypeAlias>>
     */
    private static array $astClassAliasesCache = [];

    /**
     * In-memory cache of function-level aliases resolved from AST without autoloading.
     *
     * @var array<string, array<string, TypeNode|GenericTypeAlias>>
     */
    private static array $astFunctionAliasesCache = [];

    /**
     * In-memory cache of method-level aliases resolved from AST without autoloading.
     *
     * @var array<string, array<string, TypeNode|GenericTypeAlias>>
     */
    private static array $astMethodAliasesCache = [];

    /**
     * Tracks source files and their mtimes for each entry in $astClassAliasesCache:
     * [$fqcn] => array<string, int> (filePath => mtime)
     *
     * @var array<string, array<string, int>>
     */
    private static array $astAliasCacheDeps = [];

    /**
     * Tracks source files and their mtimes for each entry in $astFunctionAliasesCache:
     * [$fqfn] => array<string, int> (filePath => mtime)
     *
     * @var array<string, array<string, int>>
     */
    private static array $astFunctionAliasCacheDeps = [];

    /**
     * Tracks source files and their mtimes for each entry in $astMethodAliasesCache:
     * [$classMethodKey] => array<string, int> (filePath => mtime)
     *
     * @var array<string, array<string, int>>
     */
    private static array $astMethodAliasCacheDeps = [];

    public static function reset(): void
    {
        self::$astClassAliasesCache = [];
        self::$astFunctionAliasesCache = [];
        self::$astMethodAliasesCache = [];
        self::$astAliasCacheDeps = [];
        self::$astFunctionAliasCacheDeps = [];
        self::$astMethodAliasCacheDeps = [];
    }

    /**
     * Custom class file locators for non-.php extensions (e.g. .tphp PSR-4 / classmap).
     *
     * @var list<\Closure(string): ?string>
     */
    private static array $classLocators = [];

    /**
     * @param callable(string): ?string $locator
     */
    public static function registerClassLocator(callable $locator): void
    {
        self::$classLocators[] = \Closure::fromCallable($locator);
    }

    public static function clearClassLocators(): void
    {
        self::$classLocators = [];
    }

    /**
     * @var array<string, array<string, string>>
     */
    private array $localClassPropertyTypes = [];

    /**
     * @var array<string, array<string, TypeNode|GenericTypeAlias>>
     */
    private array $localClassAliases = [];

    /**
     * @var array<string, array{doc: string, ns: string}>
     */
    private array $localFunctionDocs = [];

    /**
     * @var array<string, array<string, array{doc: string, ns: string}>>
     */
    private array $localMethodDocs = [];

    /**
     * @var array<string, array{parent: Node\Name, ns: string}>
     */
    private array $localClassExtends = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $localClassDeclaredMethods = [];

    /**
     * @var array<string, array{byRef: array<int, true>, explicitParamOuts: array<int, true>, nameToIndex: array<string, int>, variadicIndex: ?int}>
     */
    private array $localFunctionParamMeta = [];

    /**
     * @var array<string, array<string, array{byRef: array<int, true>, explicitParamOuts: array<int, true>, nameToIndex: array<string, int>, variadicIndex: ?int}>>
     */
    private array $localMethodParamMeta = [];

    /**
     * Stack of active alias maps for functions, methods, closures, and arrow functions.
     *
     * @var list<array<string, TypeNode|GenericTypeAlias>>
     */
    private array $callableAliasStack = [];

    /**
     * Stack of aliases defined specifically on enclosing closures (not present on the enclosing named function/method).
     *
     * @var list<array<string, TypeNode|GenericTypeAlias>>
     */
    private array $closureOnlyAliasStack = [];

    private ScopeManager $scopeManager;

    private string $currentNamespace = '';

    /**
     * @var list<array{name: ?string, isAnonymous: bool, hasInheritance: bool, hasRealInheritance: bool, hasPropertyWithDoc: bool, isReadonly: bool, isFinal: bool, hasTemplates: bool, isTrait?: bool, hasTraits?: bool, privateProps?: array<string, true>, aliases?: array<string, TypeNode|GenericTypeAlias>, templates?: array<string, TemplateTagValueNode>, unannotatedProps?: array<string, true>, unannotatedPrivateProps?: array<string, true>, unannotatedFinalProps?: array<string, true>}>
     */
    private array $classStack = [];

    /**
     * @var list<string|null>
     */
    private array $activePropertyHookStack = [];

    /**
     * @var list<array{name: string, isStatic: bool}>
     */
    private array $methodStack = [];

    /**
     * @var list<string>
     */
    private array $functionStack = [];

    /**
     * @var list<bool>
     */
    private array $thisAvailableStack = [];

    /**
     * Tracks whether the enclosing function or method returns by reference.
     *
     * @var list<bool>
     */
    private array $byRefStack = [];

    /**
     * Tracks whether the try-body scope of an active TryCatch node is currently open.
     *
     * @var list<bool>
     */
    private array $tryCatchScopeStack = [];

    /**
     * Tracks whether the if-body scope of an active If_ node is currently open.
     *
     * @var list<bool>
     */
    private array $ifScopeStack = [];

    /**
     * @var array<string, list<string>>
     */
    private array $localClassTemplates = [];

    private int $hoistTempCounter = 0;

    private int $closureCounter = 0;

    /**
     * Stack of active loop-hoisted 1-level property-dim contracts.
     * Frame keys: "{$varName}->{$propName}:" . ($isAppend ? '1' : '0') => temp variable name.
     *
     * @var list<array<string, string>>
     */
    private array $hoistedPropContractsStack = [[]];

    /**
     * Stack of hoisted init statements waiting to be prepended when leaving each loop node.
     *
     * @var list<list<Node\Stmt\Expression>>
     */
    private array $pendingLoopHoistStmtsStack = [];

    private int $fastLoopLabelCounter = 0;

    /**
     * Stack of pending zero-check fast-loop candidates parallel to $pendingLoopHoistStmtsStack.
     *
     * @var list<?array{cleanLoop: Node\Stmt\Foreach_, tempVars: list<string>, propPairs: array<string, true>}>
     */
    private array $pendingFastLoopStack = [];

    /**
     * Stack of unmutated non-by-ref, non-variadic parameter names for the current enclosing function/method.
     *
     * @var list<array<string, true>>
     */
    private array $immutableParamNamesStack = [[]];

    private int $propContractCounter = 0;

    public function __construct(private string $currentFile = '')
    {
        $this->scopeManager = new ScopeManager();
    }

    /**
     * Pre-scans top-level declarations in the current file to index same-file function and method docblocks
     * so forward-referenced `from function` and `from Class::method` imports resolve without autoloading.
     *
     * @param array<Node> $nodes
     *
     * @return array<Node>|null
     */
    public function beforeTraverse(array $nodes): ?array
    {
        $this->scanFileDeclarationsForAliases($nodes, '');

        return null;
    }

    /**
     * @param array<Node> $nodes
     */
    private function scanFileDeclarationsForAliases(array $nodes, string $namespace): void
    {
        foreach ($nodes as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                $ns = $stmt->name !== null ? $stmt->name->toString() : '';
                $this->scanFileDeclarationsForAliases($stmt->stmts, $ns);
            } elseif ($stmt instanceof Node\Stmt\Function_) {
                $fqfn = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
                $doc = $stmt->getDocComment();
                $this->localFunctionParamMeta[strtolower($fqfn)] = self::extractAstParamMeta($stmt->params, $doc);
                if ($doc !== null && (str_contains($doc->getText(), '-type') || str_contains($doc->getText(), 'import-type'))) {
                    $this->localFunctionDocs[$fqfn] = ['doc' => $doc->getText(), 'ns' => $namespace];
                }
            } elseif (
                (
                    $stmt instanceof Node\Stmt\Class_
                    || $stmt instanceof Node\Stmt\Interface_
                    || $stmt instanceof Node\Stmt\Trait_
                    || $stmt instanceof Node\Stmt\Enum_
                )
                && $stmt->name !== null
            ) {
                $fqcn = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
                if ($stmt instanceof Node\Stmt\Class_ && $stmt->extends !== null) {
                    $this->localClassExtends[$fqcn] = ['parent' => $stmt->extends, 'ns' => $namespace];
                }
                foreach ($stmt->stmts as $member) {
                    if ($member instanceof Node\Stmt\ClassMethod) {
                        $mName = $member->name->toString();
                        $lowerMethod = strtolower($mName);
                        $this->localClassDeclaredMethods[$fqcn][$lowerMethod] = true;
                        $mDoc = $member->getDocComment();
                        $this->localMethodParamMeta[strtolower($fqcn)][$lowerMethod] = self::extractAstParamMeta($member->params, $mDoc);
                        if ($mDoc !== null && (str_contains($mDoc->getText(), '-type') || str_contains($mDoc->getText(), 'import-type'))) {
                            $this->localMethodDocs[$fqcn][$mName] = ['doc' => $mDoc->getText(), 'ns' => $namespace];
                        }
                    }
                }
            }
        }
    }

    /**
     * Traverses and transforms AST nodes during entry.
     *
     * @return Node|array<Node>|null
     */
    public function enterNode(Node $node): Node|array|null
    {
        $this->trackDeclarationEntry($node);

        if (
            ($node instanceof Node\Arg || $node instanceof Node\ArrayItem)
            && ($node->value instanceof Node\Expr\Closure || $node->value instanceof Node\Expr\ArrowFunction)
            && $node->value->getDocComment() === null
        ) {
            $wrapperDoc = $node->getDocComment();
            if ($wrapperDoc !== null && self::hasClosureContractTag($wrapperDoc->getText())) {
                $node->value->setAttribute('typephp_closure_doc', $wrapperDoc);
            }
        }

        if ($node instanceof Node\Arg || $node instanceof Node\ArrayItem) {
            $wrapperDoc = $node->getDocComment();
            if ($wrapperDoc !== null && str_contains($wrapperDoc->getText(), '@var')) {
                $this->attachStandaloneNewVarDoc($node->value, $wrapperDoc);
            }
            $bindComment = self::findTemplateBindComment($node);
            if ($bindComment !== null) {
                $this->attachTemplateBindDoc($node->value, $bindComment);
            }
        }

        if ($node instanceof Node\MatchArm) {
            $armComment = self::findTemplateBindComment($node);
            if ($armComment !== null) {
                $this->attachTemplateBindDoc($node->body, $armComment);
            }
        }

        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            $this->byRefStack[] = $node->byRef;
        }

        if ($node instanceof Node\Expr\ArrowFunction && $node->byRef) {
            $this->markWriteContext($node->expr);
        }

        if ($node instanceof Node\Expr\CallLike && ! $node->isFirstClassCallable()) {
            foreach ($node->getArgs() as $arg) {
                if ($arg->byRef) {
                    $this->markWriteContext($arg->value);
                }
            }

            // Built-in and stubbed internal functions/methods with by-reference parameters
            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
                $funcLower = strtolower($node->name->getLast());
                if (isset(self::BY_REF_BUILTIN_FUNCTIONS[$funcLower])) {
                    $targetIndices = self::BY_REF_BUILTIN_FUNCTIONS[$funcLower];
                    foreach ($node->getArgs() as $idx => $arg) {
                        if (isset($targetIndices[$idx])) {
                            $this->markWriteContext($arg->value);
                        }
                    }
                }
                $stubFn = $this->resolveStubFunctionName($node->name);
                if ($stubFn !== null) {
                    $stubMeta = StubManager::getCallableParamMeta($stubFn);
                    if ($stubMeta['byRef'] !== []) {
                        foreach ($node->getArgs() as $idx => $arg) {
                            $pIdx = $arg->name !== null
                                ? ($stubMeta['nameToIndex'][$arg->name->toString()] ?? null)
                                : $idx;
                            if ($pIdx !== null && isset($stubMeta['byRef'][$pIdx])) {
                                $this->markWriteContext($arg->value);
                            }
                        }
                    }
                }
            } elseif (
                ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall)
                && $node->name instanceof Node\Identifier
                && StubManager::mayInternalMethodHaveByRef($node->name->toString())
            ) {
                $candByRef = StubManager::getInternalMethodByRefCandidates($node->name->toString());
                foreach ($node->getArgs() as $idx => $arg) {
                    if ($arg->name !== null || isset($candByRef[$idx])) {
                        $this->markWriteContext($arg->value);
                    }
                }
            }

            // Any static property (or dim/prop chain rooted at one) passed as a CallLike argument
            // must preserve referenceability in case the callee (user function, closure, method, constructor) accepts by-ref.
            $mayPassByRef = ! $this->isKnownByValueOnlyFuncCall($node);
            foreach ($node->getArgs() as $arg) {
                if (! $arg->unpack) {
                    $this->markCallArgStaticPropertyRoot($arg->value);
                    if ($mayPassByRef) {
                        $this->markCallArgDimFetch($arg->value);
                    }
                }
            }
        }

        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod) {
            $this->scopeManager->pushScope(isIsolated: true);
            $this->registerParamInferredTypes($node->params, $node->getDocComment()?->getText());
        } elseif ($node instanceof Node\Expr\Closure) {
            $stackCount = \count($this->thisAvailableStack);
            $outerHasThis = $stackCount >= 2 ? $this->thisAvailableStack[$stackCount - 2] : false;
            $closureHasThis = ! $node->static && $this->classStack !== [] && $outerHasThis;
            $capture = $this->scopeManager->prepareClosureCapture($node->uses, $closureHasThis);

            $this->scopeManager->pushScope(
                isIsolated: true,
                initialBindings: $capture['explicitBindings'],
                initialVarRefGroups: $capture['varRefGroups'],
                initialRefGroupConstraints: $capture['refGroupConstraints'],
                initialSourceKeyGroups: $capture['sourceKeyGroups'],
            );
            $closureDoc = $node->getDocComment();
            if ($closureDoc === null) {
                $attrDoc = $node->getAttribute('typephp_closure_doc');
                if ($attrDoc instanceof \PhpParser\Comment\Doc) {
                    $closureDoc = $attrDoc;
                }
            }
            $this->registerParamInferredTypes($node->params, $closureDoc?->getText());
        } elseif ($this->isSoftScopeBoundary($node)) {
            $this->scopeManager->pushScope(isIsolated: false);
        } elseif ($node instanceof Node\Stmt\If_) {
            $this->scopeManager->pushScope(isIsolated: false);
            $this->ifScopeStack[] = true;
        } elseif ($node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_) {
            if ($this->ifScopeStack !== [] && end($this->ifScopeStack)) {
                $this->scopeManager->popScope();
                array_pop($this->ifScopeStack);
                $this->ifScopeStack[] = false;
            }
            $this->scopeManager->pushScope(isIsolated: false);
        } elseif ($node instanceof Node\Stmt\TryCatch) {
            $this->scopeManager->pushScope(isIsolated: false);
            $this->tryCatchScopeStack[] = true;
        } elseif ($node instanceof Node\Stmt\Catch_ || $node instanceof Node\Stmt\Finally_) {
            if ($this->tryCatchScopeStack !== [] && end($this->tryCatchScopeStack)) {
                $this->scopeManager->popScope();
                array_pop($this->tryCatchScopeStack);
                $this->tryCatchScopeStack[] = false;
            }
            $this->scopeManager->pushScope(isIsolated: false);
        }

        if (
            $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\For_
            || $node instanceof Node\Stmt\While_
            || $node instanceof Node\Stmt\Do_
        ) {
            $this->enterLoopPropContractHoist($node);
        }

        if ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp) {
            $this->markWriteContext($node->var);
        } elseif ($node instanceof Node\Expr\AssignRef) {
            $this->markWriteContext($node->var);
            $this->markWriteContext($node->expr);
        } elseif ($node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc || $node instanceof Node\Expr\PreDec || $node instanceof Node\Expr\PostDec) {
            $this->markWriteContext($node->var);
        } elseif ($node instanceof Node\Stmt\Unset_) {
            foreach ($node->vars as $v) {
                $this->markWriteContext($v);
            }
        } elseif ($node instanceof Node\ArrayItem && $node->byRef) {
            $this->markWriteContext($node->value);
        } elseif ($node instanceof Node\Expr\Isset_) {
            foreach ($node->vars as $v) {
                $this->markWriteContext($v);
            }
        } elseif ($node instanceof Node\Expr\Empty_) {
            $this->markWriteContext($node->expr);
        } elseif ($node instanceof Node\Expr\BinaryOp\Coalesce) {
            $this->markCoalesceLhsDimFetch($node->left);
        }

        if ($node instanceof Node\Stmt\Class_) {
            $this->processClassPropertyDefaults($node);
        }

        if ($node instanceof Node\Stmt\Property) {
            if (isset($node->hooks) && \is_array($node->hooks) && $node->hooks !== [] && isset($node->props[0])) {
                $propName = $node->props[0]->name->toString();
                foreach ($node->hooks as $hook) {
                    $hook->setAttribute('typephp_hook_property', $propName);
                }
            }
            PropertyHookInjector::process($node);

            return null;
        }

        if ($node instanceof Node\Stmt\Return_) {
            if ($node->expr !== null && $this->byRefStack !== [] && end($this->byRefStack)) {
                $this->markWriteContext($node->expr);
            }

            $this->handleReturn($node);

            return null;
        }

        if ($node instanceof Node\Stmt\Expression) {
            $node->expr->setAttribute('typephp_is_standalone', true);

            return $this->handleExpression($node);
        }

        if ($node instanceof Node\Stmt\For_) {
            $doc = $node->getDocComment();
            if ($doc !== null && str_contains($doc->getText(), '@var')) {
                $this->scopeManager->extractVarDocblock($doc->getText());
            }

            foreach ($node->init as $initExpr) {
                $initExpr->setAttribute('typephp_is_standalone', true);
            }
            foreach ($node->loop as $loopExpr) {
                $loopExpr->setAttribute('typephp_is_standalone', true);
            }

            return null;
        }

        if ($node instanceof Node\Stmt\Foreach_) {
            $doc = $node->getDocComment();
            if ($doc !== null && str_contains($doc->getText(), '@var')) {
                $this->scopeManager->extractVarDocblock($doc->getText(), $node->valueVar);
            }

            if ($node->byRef) {
                $this->markWriteContext($node->expr);
            }
            if ($node->keyVar !== null) {
                $this->markWriteContext($node->keyVar);
            }
            $this->markWriteContext($node->valueVar);

            $this->handleForeachTypePropagation($node);

            return null;
        }

        if ($node instanceof Node\Expr\Yield_ && $node->value !== null && $this->byRefStack !== [] && end($this->byRefStack)) {
            $this->markWriteContext($node->value);
        }

        if ($node instanceof Node\Expr\Assign) {
            if ($node->getAttribute('typephp_wrapped') === true) {
                return null;
            }

            return $this->handleAssign($node);
        } elseif ($node instanceof Node\Expr\AssignRef) {
            if ($node->getAttribute('typephp_wrapped') === true) {
                return null;
            }

            return $this->handleAssignRef($node);
        }

        return null;
    }

    /**
     * Pops the current lexical scope stack frame or replaces transformed expressions upon leaving a node.
     *
     * @return Node|array<Node>|null
     */
    public function leaveNode(Node $node): Node|array|null
    {
        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod) {
            $classContext = $this->classStack !== [] ? end($this->classStack) : null;
            $activeAliases = $this->getActiveAliases();
            if ($classContext !== null) {
                $classContext['aliases'] = $activeAliases;
            } elseif ($activeAliases !== []) {
                $classContext = ['aliases' => $activeAliases];
            }
            FunctionContractInjector::inject($node, $classContext, $this->currentFile, $this->currentNamespace);
        }

        $closureHadDocContract = false;
        if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            $closureDoc = $node->getDocComment();
            if ($closureDoc === null) {
                $attrDoc = $node->getAttribute('typephp_closure_doc');
                if ($attrDoc instanceof \PhpParser\Comment\Doc) {
                    $closureDoc = $attrDoc;
                }
            }

            if ($closureDoc !== null && self::hasClosureContractTag($closureDoc->getText())) {
                $closureHadDocContract = true;
                $classContext = $this->classStack !== [] ? end($this->classStack) : null;
                $activeAliases = $this->getActiveAliases();
                if ($classContext !== null) {
                    $classContext['aliases'] = $activeAliases;
                } elseif ($activeAliases !== []) {
                    $classContext = ['aliases' => $activeAliases];
                }
                $closureOnlyAliases = $this->closureOnlyAliasStack !== [] ? end($this->closureOnlyAliasStack) : [];
                ClosureContractInjector::inject(
                    $node,
                    $closureDoc,
                    $classContext,
                    $this->currentFile,
                    $this->currentNamespace,
                    ++$this->closureCounter,
                    $this->getCurrentEnclosingCallableName(),
                    $closureOnlyAliases
                );
            }
        }

        $this->trackDeclarationExit($node);

        if ($node instanceof Node\Stmt\Unset_) {
            return $this->handleUnset($node);
        }

        if (($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Enum_) && $node->name !== null) {
            $className = $this->resolveQualifiedName($node->name);
            if ($className !== null) {
                $constChecks = $this->collectUnprovenClassConstantChecks($node, $className);
                if ($constChecks !== []) {
                    return [$node, ...$constChecks];
                }
            }
        }

        if ($node instanceof Node\Stmt\Const_) {
            $globalConstChecks = $this->collectUnprovenGlobalConstantChecks($node);
            if ($globalConstChecks !== []) {
                return [$node, ...$globalConstChecks];
            }
        }

        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            array_pop($this->byRefStack);
        }

        if ($node instanceof Node\Expr\ArrowFunction && ! $closureHadDocContract) {
            $forwardingReplacement = $this->wrapForwardingArrowFunction($node);
            if ($forwardingReplacement !== null) {
                return $forwardingReplacement;
            }
        }

        if ($node instanceof Node\Expr\New_) {
            $newReplacement = $this->handleAnnotatedNew($node);
            if ($newReplacement !== null) {
                return $newReplacement;
            }

            $internalNewReplacement = $this->wrapInternalStubNew($node);
            if ($internalNewReplacement !== null) {
                return $internalNewReplacement;
            }
        }

        if ($node instanceof Node\Expr\Clone_) {
            return $this->wrapClone($node);
        }

        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && strtolower($node->name->getLast()) === 'clone') {
            $replacement = $this->wrapCloneFunction($node);
            if ($replacement !== null) {
                return $replacement;
            }
        }

        if (
            $node instanceof Node\Expr\FuncCall
            || $node instanceof Node\Expr\MethodCall
            || $node instanceof Node\Expr\NullsafeMethodCall
            || $node instanceof Node\Expr\StaticCall
        ) {
            $templateBindReplacement = $this->handleAnnotatedTemplateBindCall($node);
            if ($templateBindReplacement !== null) {
                if ($node->getAttribute('typephp_internal_stub_wrapped') !== true && ! ($node instanceof Node\Expr\NullsafeMethodCall)) {
                    return $this->wrapUserlandByRefCallSite($node, $templateBindReplacement) ?? $templateBindReplacement;
                }

                return $templateBindReplacement;
            }

            $internalStubReplacement = $this->wrapInternalStubCall($node);
            if ($internalStubReplacement !== null) {
                return $internalStubReplacement;
            }

            $byRefReplacement = $this->wrapUserlandByRefCallSite($node);
            if ($byRefReplacement !== null) {
                return $byRefReplacement;
            }
        }

        if ($node instanceof Node\Expr\AssignOp) {
            $replacement = $this->handleAssignOp($node);
            if ($replacement !== null) {
                return $replacement;
            }
        }

        if ($node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc || $node instanceof Node\Expr\PreDec || $node instanceof Node\Expr\PostDec) {
            $replacement = $this->handleIncDec($node);
            if ($replacement !== null) {
                return $replacement;
            }
        }

        if ($node instanceof Node\Expr\StaticPropertyFetch && $node->name instanceof Node\VarLikeIdentifier) {
            $propName = $node->name->toString();

            if ($node->getAttribute('typephp_checked') !== true && $node->getAttribute('typephp_write_context') !== true) {
                $node->setAttribute('typephp_checked', true);
                $classArg = $this->resolveStaticClassArg($node->class);
                $checkMethod = $node->getAttribute('typephp_call_arg_context') === true
                    ? 'checkStaticPropertyByRef'
                    : 'checkStaticProperty';

                return new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                    $checkMethod,
                    [
                        new Node\Arg($classArg),
                        new Node\Arg(new Node\Scalar\String_($propName)),
                        new Node\Arg($node),
                        new Node\Arg(new Node\Scalar\MagicConst\File()),
                        new Node\Arg(new Node\Scalar\LNumber($node->getStartLine())),
                    ]
                );
            }
        }

        if (
            $node instanceof Node\Expr\ArrayDimFetch
            && ($dim = $node->dim) !== null
            && $node->getAttribute('typephp_checked') !== true
            && $node->getAttribute('typephp_write_context') !== true
            && $node->getAttribute('typephp_call_arg_dim') !== true
            && $node->getAttribute('typephp_coalesce_lhs') !== true
            && StubManager::isStubbedInternalMethodName('offsetGet')
        ) {
            $node->setAttribute('typephp_checked', true);
            $innerDim = new Node\Expr\ArrayDimFetch(
                new Node\Expr\Variable('_typephpTarget'),
                new Node\Expr\Variable('_typephpKey')
            );
            $innerDim->setAttribute('typephp_checked', true);

            $readerArrow = new Node\Expr\ArrowFunction([
                'static' => true,
                'params' => [
                    new Node\Param(new Node\Expr\Variable('_typephpTarget')),
                    new Node\Param(new Node\Expr\Variable('_typephpKey')),
                ],
                'expr' => $innerDim,
            ]);

            $readCall = new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'readInternalStubOffsetGet',
                [
                    new Node\Arg($node->var),
                    new Node\Arg($dim),
                    new Node\Arg($readerArrow),
                ]
            );
            self::markMultilineCallIfNeeded($readCall, $node->getStartLine(), $node->getEndLine(), 0);

            return $readCall;
        }

        $isLoopNode = $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\For_
            || $node instanceof Node\Stmt\While_
            || $node instanceof Node\Stmt\Do_;
        $loopHoistStmts = $isLoopNode ? $this->leaveLoopPropContractHoist() : [];
        $fastLoopSpec = $isLoopNode ? (array_pop($this->pendingFastLoopStack) ?? null) : null;

        if (
            $node instanceof Node\Stmt\Foreach_
            && ! $node->byRef
            && ! ($node->expr instanceof Node\Expr\Array_)
            && $node->expr->getAttribute('typephp_foreach_wrapped') !== true
            && StubManager::hasInternalTraversableStub()
        ) {
            $origForeachExpr = $node->expr;
            $origForeachExpr->setAttribute('typephp_foreach_wrapped', true);
            $wrappedForeachExpr = new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'wrapInternalStubForeach',
                [new Node\Arg($origForeachExpr)]
            );
            $wrappedForeachExpr->setAttribute('typephp_foreach_wrapped', true);
            self::markMultilineCallIfNeeded($wrappedForeachExpr, $origForeachExpr->getStartLine(), $origForeachExpr->getEndLine(), 0);
            $node->expr = $wrappedForeachExpr;
            if ($fastLoopSpec !== null) {
                $fastLoopSpec['cleanLoop']->expr = clone $wrappedForeachExpr;
            }
        }

        if ($node instanceof Node\Stmt\Foreach_ && $node->byRef) {
            $boundaryCheck = $this->createForeachBoundaryCheck($node);
            if ($this->isScopeBoundary($node)) {
                $this->scopeManager->popScope();
            }

            if ($loopHoistStmts !== [] || $boundaryCheck !== null) {
                return [...$loopHoistStmts, $node, ...($boundaryCheck !== null ? [$boundaryCheck] : [])];
            }

            return null;
        }

        if ($node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_) {
            $this->scopeManager->popScope();
        } elseif ($node instanceof Node\Stmt\If_) {
            $wasActive = $this->ifScopeStack !== [] ? array_pop($this->ifScopeStack) : false;
            if ($wasActive) {
                $this->scopeManager->popScope();
            }
        } elseif ($node instanceof Node\Stmt\Catch_ || $node instanceof Node\Stmt\Finally_) {
            $this->scopeManager->popScope();
        } elseif ($node instanceof Node\Stmt\TryCatch) {
            $wasActive = $this->tryCatchScopeStack !== [] ? array_pop($this->tryCatchScopeStack) : false;
            if ($wasActive) {
                $this->scopeManager->popScope();
            }
        }

        if ($this->isScopeBoundary($node)) {
            $this->scopeManager->popScope();
        }

        if ($loopHoistStmts !== []) {
            if (
                $fastLoopSpec !== null
                && $node instanceof Node\Stmt\Foreach_
                && self::onlyHasHoistedPropDimChecks($node, $fastLoopSpec['propPairs'])
            ) {
                /** @var ?Node\Expr $cond */
                $cond = null;
                foreach ($fastLoopSpec['tempVars'] as $tempVar) {
                    $zeroCheck = new Node\Expr\BinaryOp\Identical(
                        new Node\Expr\Variable($tempVar),
                        new Node\Scalar\LNumber(0)
                    );
                    $cond = $cond === null
                        ? $zeroCheck
                        : new Node\Expr\BinaryOp\BooleanAnd($cond, $zeroCheck);
                }

                if ($cond !== null) {
                    $labelName = '__typephpFL' . $this->fastLoopLabelCounter++;
                    $fastIf = new Node\Stmt\If_(
                        $cond,
                        ['stmts' => [$fastLoopSpec['cleanLoop'], new Node\Stmt\Goto_($labelName)]]
                    );
                    $fastIf->setAttribute('typephp_injected', true);

                    $labelStmt = new Node\Stmt\Label($labelName);
                    $labelStmt->setAttribute('typephp_injected', true);

                    return [...$loopHoistStmts, $fastIf, $node, $labelStmt];
                }
            }

            return [...$loopHoistStmts, $node];
        }

        return null;
    }

    /**
     * @return list<Node\Stmt>
     */
    private function collectUnprovenClassConstantChecks(Node\Stmt\Class_|Node\Stmt\Enum_ $node, string $className): array
    {
        $injectedStmts = [];

        foreach ($node->stmts as $stmt) {
            if (! ($stmt instanceof Node\Stmt\ClassConst)) {
                continue;
            }

            $doc = $stmt->getDocComment();
            if ($doc === null || ! str_contains($doc->getText(), '@var')) {
                continue;
            }

            if (Config::isRespectIgnoreTagsEnabled() && str_contains($doc->getText(), '@typephp-ignore')) {
                continue;
            }

            $varTag = DocblockExtractor::extractVarTagFromDoc($doc->getText());
            if ($varTag === null) {
                continue;
            }

            $typeString = $varTag[0];
            $classAliases = $this->localClassAliases[$className] ?? [];

            try {
                [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
                $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($typeString)));
                $typeNode = $typeParser->parse($tokens);
                if ($classAliases !== []) {
                    $typeNode = DocblockParser::substituteAliases($typeNode, $classAliases);
                }

                foreach ($stmt->consts as $const) {
                    $constName = $const->name->toString();
                    $fullTarget = $className . '::' . $constName;

                    if ($const->value instanceof Node\Expr\Closure && $typeNode instanceof CallableTypeNode) {
                        $this->instrumentConstantClosure($const->value, $typeNode, $fullTarget);

                        continue;
                    }

                    if (Config::isEliminateStaticallyProvenChecksEnabled() && StaticTypeEvaluator::satisfies($const->value, $typeNode, $this->currentFile, [], $this->currentNamespace)) {
                        continue;
                    }

                    $checkCall = $stmt->isPublic()
                        ? NodeBuilder::createConstantCheckCall(
                            $fullTarget,
                            new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($className), $constName),
                            $typeString,
                            $const->getStartLine()
                        )
                        : NodeBuilder::createClassConstantCheckCall(
                            $className,
                            $constName,
                            $typeString,
                            $const->getStartLine()
                        );

                    $checkStmt = new Node\Stmt\Expression(NodeBuilder::createTernaryThrowExpr($checkCall, $const->getStartLine()));
                    $checkStmt->setAttribute('typephp_injected', true);
                    $injectedStmts[] = $checkStmt;
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        return $injectedStmts;
    }

    /**
     * @return list<Node\Stmt>
     */
    private function collectUnprovenGlobalConstantChecks(Node\Stmt\Const_ $node): array
    {
        $doc = $node->getDocComment();
        if ($doc === null || ! str_contains($doc->getText(), '@var')) {
            return [];
        }

        if (Config::isRespectIgnoreTagsEnabled() && str_contains($doc->getText(), '@typephp-ignore')) {
            return [];
        }

        $varTag = DocblockExtractor::extractVarTagFromDoc($doc->getText());
        if ($varTag === null) {
            return [];
        }

        $typeString = $varTag[0];
        $injectedStmts = [];

        try {
            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($typeString)));
            $typeNode = $typeParser->parse($tokens);

            foreach ($node->consts as $const) {
                $constName = $const->name->toString();
                $qualifiedConstName = $this->currentNamespace !== ''
                    ? $this->currentNamespace . '\\' . $constName
                    : $constName;

                if ($const->value instanceof Node\Expr\Closure && $typeNode instanceof CallableTypeNode) {
                    $this->instrumentConstantClosure($const->value, $typeNode, $qualifiedConstName);

                    continue;
                }

                if (Config::isEliminateStaticallyProvenChecksEnabled() && StaticTypeEvaluator::satisfies($const->value, $typeNode, $this->currentFile, [], $this->currentNamespace)) {
                    continue;
                }

                $constFetch = new Node\Expr\ConstFetch(new Node\Name\FullyQualified($qualifiedConstName));

                $checkCall = NodeBuilder::createConstantCheckCall(
                    $qualifiedConstName,
                    $constFetch,
                    $typeString,
                    $const->getStartLine()
                );

                $checkStmt = new Node\Stmt\Expression(NodeBuilder::createTernaryThrowExpr($checkCall, $const->getStartLine()));
                $checkStmt->setAttribute('typephp_injected', true);
                $injectedStmts[] = $checkStmt;
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return $injectedStmts;
    }

    private function instrumentConstantClosure(
        Node\Expr\Closure $closure,
        CallableTypeNode $callableTypeNode,
        string $caller
    ): void {
        $paramChecks = [];
        $callableParams = $callableTypeNode->parameters;
        $paramsByName = [];

        foreach ($callableParams as $idx => $pNode) {
            $pName = $pNode->parameterName !== null ? ltrim($pNode->parameterName, '$') : '';
            if ($pName !== '') {
                $paramsByName[$pName] = $pNode;
            } elseif (isset($closure->params[$idx])) {
                $closureParam = $closure->params[$idx];
                if ($closureParam->var instanceof Node\Expr\Variable && \is_string($closureParam->var->name)) {
                    $paramsByName[$closureParam->var->name] = $pNode;
                }
            }
        }

        foreach ($closure->params as $idx => $param) {
            if ($param->var instanceof Node\Expr\Variable && \is_string($param->var->name)) {
                $pName = $param->var->name;
                $pContract = $paramsByName[$pName] ?? ($callableParams[$idx] ?? null);

                if ($pContract !== null) {
                    $typeStr = (string) $pContract->type;
                    if (strtolower(trim($typeStr)) === 'mixed') {
                        continue;
                    }

                    $line = $param->getStartLine();
                    $checkCall = NodeBuilder::createConstantClosureParamCheckCall(
                        $caller,
                        $pName,
                        new Node\Expr\Variable($pName),
                        $typeStr,
                        $line
                    );
                    $checkStmt = new Node\Stmt\Expression(NodeBuilder::createTernaryThrowExpr($checkCall, $line));
                    $checkStmt->setAttribute('typephp_injected', true);
                    $paramChecks[] = $checkStmt;
                }
            }
        }

        if ($paramChecks !== []) {
            $closure->stmts = [...$paramChecks, ...$closure->stmts];
        }

        $returnTypeNode = $callableTypeNode->returnType;
        $returnTypeStr = (string) $returnTypeNode;
        $isReturnUnconstrained = \in_array(strtolower(trim($returnTypeStr)), ['void', 'mixed'], true);

        if (! $isReturnUnconstrained) {
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new class (
                $caller,
                $returnTypeNode,
                $returnTypeStr,
                $this->currentFile,
                $this->currentNamespace
            ) extends NodeVisitorAbstract {
                public function __construct(
                    private string $caller,
                    private TypeNode $returnTypeNode,
                    private string $returnTypeStr,
                    private string $currentFile,
                    private string $currentNamespace
                ) {
                }

                public function enterNode(Node $n): int|Node|null
                {
                    if (
                        $n instanceof Node\Expr\Closure
                        || $n instanceof Node\Expr\ArrowFunction
                        || $n instanceof Node\Stmt\Function_
                        || $n instanceof Node\Stmt\ClassMethod
                        || $n instanceof Node\Stmt\Class_
                    ) {
                        return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                    }

                    if ($n instanceof Node\Stmt\Return_) {
                        $exprToWrap = $n->expr ?? new Node\Expr\ConstFetch(new Node\Name('null'));

                        if (
                            Config::isEliminateStaticallyProvenChecksEnabled()
                            && StaticTypeEvaluator::satisfies($exprToWrap, $this->returnTypeNode, $this->currentFile, [], $this->currentNamespace)
                        ) {
                            return null;
                        }

                        $line = $n->getStartLine();
                        $checkCall = NodeBuilder::createConstantClosureReturnCheckCall(
                            $this->caller,
                            $exprToWrap,
                            $this->returnTypeStr,
                            $line
                        );

                        $n->expr = FunctionContractInjector::buildTernaryReturnExpr($checkCall, $line);

                        return $n;
                    }

                    return null;
                }
            });

            /** @var array<Node\Stmt> $newStmts */
            $newStmts = $traverser->traverse($closure->stmts);
            $closure->stmts = $newStmts;
        }
    }

    private function createForeachBoundaryCheck(Node\Stmt\Foreach_ $node): ?Node\Stmt\Expression
    {
        $targetVarExpr = null;
        $varName = null;
        $typeString = null;
        $iteratedContainerType = null;

        if ($node->expr instanceof Node\Expr\Variable && \is_string($node->expr->name)) {
            $varName = $node->expr->name;
            $typeString = $this->scopeManager->getVarTypeFromScope($varName);
            $targetVarExpr = $node->expr;
            $iteratedContainerType = $typeString;
        } elseif (($chainInfo = $this->extractMemberChain($node->expr)) !== null) {
            $root = $chainInfo['root'];
            if ($root instanceof Node\Expr\Variable && \is_string($root->name)) {
                $varName = $root->name;
                $typeString = $this->scopeManager->getVarTypeFromScope($varName);
                $targetVarExpr = $root;
                if ($typeString !== null) {
                    $iteratedContainerType = $this->deduceMemberChainType($typeString, $chainInfo['chain']);
                }
            }
        }

        if ($targetVarExpr === null || $varName === null || $typeString === null) {
            return null;
        }

        if (
            Config::isEliminateStaticallyProvenChecksEnabled()
            && $this->canEliminateForeachBoundaryCheck($node, $iteratedContainerType)
        ) {
            return null;
        }

        $line = $node->getEndLine() > 0 ? $node->getEndLine() : $node->getStartLine();
        $checkStmt = new Node\Stmt\Expression(
            new Node\Expr\Assign(
                $targetVarExpr,
                $this->wrapVariableCheck($targetVarExpr, $typeString, $varName, $line)
            )
        );
        $checkStmt->setAttribute('typephp_injected', true);

        return $checkStmt;
    }

    private function canEliminateForeachBoundaryCheck(Node\Stmt\Foreach_ $node, ?string $iteratedContainerType): bool
    {
        if ($iteratedContainerType === null) {
            return false;
        }

        if (! ($node->valueVar instanceof Node\Expr\Variable) || ! \is_string($node->valueVar->name)) {
            return false;
        }

        $homogeneousElementType = TypeDeducer::deduceHomogeneousElementType($iteratedContainerType);
        if ($homogeneousElementType === null) {
            return false;
        }

        $activeValueType = $this->scopeManager->getVarTypeFromScope($node->valueVar->name);
        if ($activeValueType !== $homogeneousElementType) {
            return false;
        }

        return self::isLoopBodyFreeOfOpaqueMutations($node);
    }

    private static function isLoopBodyFreeOfOpaqueMutations(Node\Stmt\Foreach_ $node): bool
    {
        $visitor = new class () extends NodeVisitorAbstract {
            public bool $hasOpaqueCalls = false;

            public function enterNode(Node $n): ?int
            {
                if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction) {
                    $this->hasOpaqueCalls = true;

                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($n instanceof Node\Expr\CallLike || $n instanceof Node\Expr\AssignRef || $n instanceof Node\Stmt\Unset_) {
                    $this->hasOpaqueCalls = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($node->stmts);

        return ! $visitor->hasOpaqueCalls;
    }

    private function wrapCloneFunction(Node\Expr\FuncCall $node): ?Node\Expr
    {
        if ($node->getAttribute('typephp_wrapped') === true || $node->isFirstClassCallable()) {
            return null;
        }

        $originalExpr = null;
        $propertiesExpr = null;
        $positionalIndex = 0;

        foreach ($node->args as $arg) {
            if (! ($arg instanceof Node\Arg) || $arg->unpack) {
                return null;
            }

            if ($arg->name !== null) {
                $argName = $arg->name->toString();
                if ($argName === 'object') {
                    $originalExpr = $arg->value;
                } elseif ($argName === 'withProperties') {
                    $propertiesExpr = $arg->value;
                } else {
                    return null;
                }
            } else {
                if ($positionalIndex === 0) {
                    $originalExpr = $arg->value;
                } elseif ($positionalIndex === 1) {
                    $propertiesExpr = $arg->value;
                } else {
                    return null;
                }
                $positionalIndex++;
            }
        }

        if ($originalExpr === null) {
            return null;
        }

        $node->setAttribute('typephp_wrapped', true);

        if ($propertiesExpr === null) {
            $innerClone = new Node\Expr\Clone_(new Node\Expr\Variable('__typephpCloneSrc'));
            $innerClone->setAttribute('typephp_wrapped', true);

            $clonerArrow = new Node\Expr\ArrowFunction([
                'static' => true,
                'params' => [new Node\Param(new Node\Expr\Variable('__typephpCloneSrc'))],
                'expr' => $innerClone,
            ]);

            return new Node\Expr\FuncCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::executeClone'),
                [
                    new Node\Arg($originalExpr),
                    new Node\Arg($clonerArrow),
                ]
            );
        }

        $innerCloneCall = new Node\Expr\FuncCall(
            new Node\Name('clone'),
            [
                new Node\Arg(new Node\Expr\Variable('__typephpCloneSrc')),
                new Node\Arg(new Node\Expr\Variable('__typephpCloneProps')),
            ]
        );
        $innerCloneCall->setAttribute('typephp_wrapped', true);

        $clonerArrow = new Node\Expr\ArrowFunction([
            'static' => true,
            'params' => [
                new Node\Param(new Node\Expr\Variable('__typephpCloneSrc')),
                new Node\Param(new Node\Expr\Variable('__typephpCloneProps')),
            ],
            'expr' => $innerCloneCall,
        ]);

        return new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'executeCloneWith',
            [
                new Node\Arg($originalExpr),
                new Node\Arg($propertiesExpr),
                new Node\Arg($clonerArrow),
                new Node\Arg(new Node\Scalar\MagicConst\File()),
                new Node\Arg(new Node\Scalar\LNumber($node->getStartLine())),
            ],
        );
    }

    private static function markMultilineCallIfNeeded(
        Node\Expr\StaticCall|Node\Expr\MethodCall $call,
        int $startLine,
        int $endLine,
        int $forwardedStartIndex
    ): void {
        if ($startLine > 0 && $endLine > $startLine) {
            $call->setAttribute('typephp_multiline_call', [
                'startLine' => $startLine,
                'endLine' => $endLine,
                'forwardedStartIndex' => $forwardedStartIndex,
            ]);
        }
    }

    /**
     * @param list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments
     */
    private static function countPreAssignmentNewlines(array $preAssignments): int
    {
        $newlines = 0;
        foreach ($preAssignments as $assign) {
            $start = $assign->expr->getStartLine();
            $end = $assign->expr->getEndLine();
            if ($start > 0 && $end > $start) {
                $newlines += $end - $start;
            }
        }

        return $newlines;
    }

    private static function shiftMultilineStartLine(Node\Expr $expr, int $offset): void
    {
        if ($offset <= 0) {
            return;
        }

        if ($expr instanceof Node\Expr\Ternary) {
            self::shiftMultilineStartLine($expr->else, $offset);

            return;
        }

        $callInfo = $expr->getAttribute('typephp_multiline_call');
        if (\is_array($callInfo) && isset($callInfo['startLine']) && \is_int($callInfo['startLine'])) {
            $callInfo['startLine'] += $offset;
            $expr->setAttribute('typephp_multiline_call', $callInfo);
        }

        if ($expr instanceof Node\Expr\StaticCall && isset($expr->args[0]) && $expr->args[0] instanceof Node\Arg) {
            $firstArg = $expr->args[0]->value;
            if ($firstArg instanceof Node\Expr\StaticCall && isset($firstArg->args[1]) && $firstArg->args[1] instanceof Node\Arg) {
                $arrExpr = $firstArg->args[1]->value;
                $arrInfo = $arrExpr->getAttribute('typephp_multiline_array');
                if (\is_array($arrInfo) && isset($arrInfo['startLine']) && \is_int($arrInfo['startLine'])) {
                    $arrInfo['startLine'] += $offset;
                    $arrExpr->setAttribute('typephp_multiline_array', $arrInfo);
                }
            }
        }
    }

    private static function stripOrigNodeRecursive(Node\Expr $expr): Node\Expr
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new \PhpParser\NodeVisitor\CloningVisitor());
        $traverser->addVisitor(new class () extends NodeVisitorAbstract {
            public function enterNode(Node $n): ?int
            {
                $n->setAttribute('origNode', null);

                return null;
            }
        });

        /** @var array<Node> $cloned */
        $cloned = $traverser->traverse([$expr]);
        /** @var Node\Expr $result */
        $result = $cloned[0];

        return $result;
    }

    private function hasInternalClassOrMethodStubForAst(string $fqcn, string $methodName): bool
    {
        $fqcn = ltrim($fqcn, '\\');
        if (StubManager::hasInternalClassOrMethodStub($fqcn, $methodName)) {
            return true;
        }

        $lowerMethod = strtolower($methodName);
        if (! StubManager::isStubbedInternalMethodName($methodName)) {
            return false;
        }

        $curr = $fqcn;
        $visited = [];
        while (isset($this->localClassExtends[$curr]) && ! isset($visited[$curr])) {
            $visited[$curr] = true;
            if (isset($this->localClassDeclaredMethods[$curr][$lowerMethod])) {
                return false;
            }

            $parentNode = $this->localClassExtends[$curr]['parent'];
            $parentNs = $this->localClassExtends[$curr]['ns'];
            $rawParent = $parentNode->toString();

            if ($parentNode->isFullyQualified()) {
                $parentFqcn = $rawParent;
            } else {
                $resolved = $this->currentFile !== ''
                    ? SpecialTypeResolver::resolveFqcnForFile($rawParent, $this->currentFile, false, $parentNs)
                    : $rawParent;
                $parentFqcn = ($resolved === $rawParent && $parentNs !== '' && ! class_exists($rawParent, false))
                    ? $parentNs . '\\' . $rawParent
                    : $resolved;
            }

            if (StubManager::hasInternalClassOrMethodStub($parentFqcn, $methodName)) {
                return true;
            }

            $curr = ltrim($parentFqcn, '\\');
        }

        return false;
    }

    private function wrapInternalStubNew(Node\Expr\New_ $node): ?Node\Expr
    {
        if (
            $node->getAttribute('typephp_internal_stub_wrapped') === true
            || $node->isFirstClassCallable()
            || ! ($node->class instanceof Node\Name)
        ) {
            return null;
        }

        $fqcn = $this->resolveClassNameFromNode($node->class);
        if ($fqcn === null || ! $this->hasInternalClassOrMethodStubForAst($fqcn, '__construct')) {
            return null;
        }

        $ctorHasByRef = StubManager::callableHasByRefParam($fqcn . '::__construct');
        foreach ($node->args as $arg) {
            if (! ($arg instanceof Node\Arg) || ($ctorHasByRef && ($arg->unpack || self::isReferenceableArg($arg)))) {
                return null;
            }
        }

        $node->setAttribute('typephp_internal_stub_wrapped', true);

        $innerNew = new Node\Expr\New_(
            clone $node->class,
            [new Node\Arg(new Node\Expr\Variable('_typephpCtorArgs'), false, true)]
        );
        $innerNew->setAttribute('typephp_internal_stub_wrapped', true);
        $innerNew->setAttribute('typephp_new_var_handled', true);

        $factoryArrow = new Node\Expr\ArrowFunction([
            'static' => true,
            'params' => [new Node\Param(new Node\Expr\Variable('_typephpCtorArgs'), null, null, false, true)],
            'expr' => $innerNew,
        ]);

        $wrapped = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'constructInternalStub',
            [
                new Node\Arg(new Node\Scalar\String_($fqcn)),
                new Node\Arg($factoryArrow),
                ...$node->args,
            ]
        );

        self::markMultilineCallIfNeeded($wrapped, $node->getStartLine(), $node->getEndLine(), 2);

        return $wrapped;
    }

    private function wrapInternalStubCall(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node
    ): ?Node\Expr {
        if ($node->getAttribute('typephp_internal_stub_wrapped') === true) {
            return null;
        }

        if ($node->isFirstClassCallable()) {
            return $this->wrapInternalStubFirstClassCallable($node);
        }

        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $resolvedFn = $this->resolveStubFunctionName($node->name);
            if ($resolvedFn === null) {
                return null;
            }

            $byRefMap = StubManager::getCallableByRefMap($resolvedFn);
            if ($byRefMap !== []) {
                return $this->wrapInternalStubByRefFuncCall($node, $resolvedFn);
            }

            $node->setAttribute('typephp_internal_stub_wrapped', true);

            $innerCall = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified($resolvedFn),
                [new Node\Arg(new Node\Expr\Variable('_typephpFnArgs'), false, true)]
            );
            $innerCall->setAttribute('typephp_internal_stub_wrapped', true);

            $invoker = new Node\Expr\ArrowFunction([
                'static' => true,
                'params' => [new Node\Param(new Node\Expr\Variable('_typephpFnArgs'), null, null, false, true)],
                'expr' => $innerCall,
            ]);

            $wrapped = new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'callInternalStubFunction',
                [
                    new Node\Arg(new Node\Scalar\String_($resolvedFn)),
                    new Node\Arg($invoker),
                    ...$node->args,
                ]
            );

            self::markMultilineCallIfNeeded($wrapped, $node->getStartLine(), $node->getEndLine(), 2);

            return $wrapped;
        }

        if (
            ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
            && $node->name instanceof Node\Identifier
        ) {
            $methodName = $node->name->toString();
            if (! StubManager::isStubbedInternalMethodName($methodName)) {
                return null;
            }

            if (StubManager::mayInternalMethodHaveByRef($methodName)) {
                $byRefMethodWrapped = $this->wrapInternalStubByRefMethodCall(
                    $node,
                    $methodName,
                    StubManager::getInternalMethodByRefCandidates($methodName)
                );
                if ($byRefMethodWrapped !== null) {
                    return $byRefMethodWrapped;
                }
            }

            $node->setAttribute('typephp_internal_stub_wrapped', true);

            $innerMethodCall = new Node\Expr\MethodCall(
                new Node\Expr\Variable('_typephpObj'),
                $methodName,
                [new Node\Arg(new Node\Expr\Variable('_typephpMethodArgs'), false, true)]
            );
            $innerMethodCall->setAttribute('typephp_internal_stub_wrapped', true);

            $invoker = new Node\Expr\ArrowFunction([
                'static' => true,
                'params' => [
                    new Node\Param(new Node\Expr\Variable('_typephpObj')),
                    new Node\Param(new Node\Expr\Variable('_typephpMethodArgs'), null, null, false, true),
                ],
                'expr' => $innerMethodCall,
            ]);

            if ($node instanceof Node\Expr\NullsafeMethodCall) {
                $recvTemp = new Node\Expr\Variable('__typephpRecv' . $this->hoistTempCounter++);
                $staticCall = new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                    'callInternalStubMethod',
                    [
                        new Node\Arg(clone $recvTemp),
                        new Node\Arg(new Node\Scalar\String_($methodName)),
                        new Node\Arg($invoker),
                        ...$node->args,
                    ]
                );

                $nullsafeStartLine = $node->var->getEndLine() > 0 ? $node->var->getEndLine() : $node->getStartLine();
                self::markMultilineCallIfNeeded($staticCall, $nullsafeStartLine, $node->getEndLine(), 3);

                return new Node\Expr\Ternary(
                    new Node\Expr\BinaryOp\Identical(
                        new Node\Expr\Assign($recvTemp, $node->var),
                        new Node\Expr\ConstFetch(new Node\Name('null'))
                    ),
                    new Node\Expr\ConstFetch(new Node\Name('null')),
                    $staticCall
                );
            }

            $wrapped = new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'callInternalStubMethod',
                [
                    new Node\Arg($node->var),
                    new Node\Arg(new Node\Scalar\String_($methodName)),
                    new Node\Arg($invoker),
                    ...$node->args,
                ]
            );

            self::markMultilineCallIfNeeded($wrapped, $node->getStartLine(), $node->getEndLine(), 3);

            return $wrapped;
        }

        if (
            $node instanceof Node\Expr\StaticCall
            && $node->class instanceof Node\Name
            && $node->name instanceof Node\Identifier
        ) {
            $methodName = $node->name->toString();
            if (! StubManager::isStubbedInternalMethodName($methodName)) {
                return null;
            }

            $fqcn = $this->resolveClassNameFromNode($node->class);
            if ($fqcn === null || ! $this->hasInternalClassOrMethodStubForAst($fqcn, $methodName)) {
                return null;
            }

            if (StubManager::callableHasByRefParam($fqcn . '::' . $methodName)) {
                $byRefStaticWrapped = $this->wrapInternalStubByRefStaticCall($node, $fqcn, $methodName);
                if ($byRefStaticWrapped !== null) {
                    return $byRefStaticWrapped;
                }
            }

            $node->setAttribute('typephp_internal_stub_wrapped', true);

            $innerStaticCall = new Node\Expr\StaticCall(
                clone $node->class,
                $methodName,
                [new Node\Arg(new Node\Expr\Variable('_typephpStaticArgs'), false, true)]
            );
            $innerStaticCall->setAttribute('typephp_internal_stub_wrapped', true);

            $invoker = new Node\Expr\ArrowFunction([
                'static' => true,
                'params' => [new Node\Param(new Node\Expr\Variable('_typephpStaticArgs'), null, null, false, true)],
                'expr' => $innerStaticCall,
            ]);

            $wrapped = new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'callInternalStubStaticMethod',
                [
                    new Node\Arg(new Node\Expr\ClassConstFetch(clone $node->class, 'class')),
                    new Node\Arg(new Node\Scalar\String_($methodName)),
                    new Node\Arg($invoker),
                    ...$node->args,
                ]
            );

            self::markMultilineCallIfNeeded($wrapped, $node->getStartLine(), $node->getEndLine(), 3);

            return $wrapped;
        }

        return null;
    }

    private function wrapInternalStubFirstClassCallable(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node
    ): ?Node\Expr {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $resolvedFn = $this->resolveStubFunctionName($node->name);
            if ($resolvedFn === null || StubManager::callableHasByRefParam($resolvedFn)) {
                return null;
            }

            $node->setAttribute('typephp_internal_stub_wrapped', true);
            $innerFirstClass = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified($resolvedFn),
                [new Node\VariadicPlaceholder()]
            );
            $innerFirstClass->setAttribute('typephp_internal_stub_wrapped', true);

            return new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'createInternalStubFunctionCallable',
                [
                    new Node\Arg(new Node\Scalar\String_($resolvedFn)),
                    new Node\Arg($innerFirstClass),
                ]
            );
        }

        if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier) {
            $methodName = $node->name->toString();
            if (! StubManager::isStubbedInternalMethodName($methodName) || StubManager::mayInternalMethodHaveByRef($methodName)) {
                return null;
            }

            $node->setAttribute('typephp_internal_stub_wrapped', true);
            $innerFirstClass = new Node\Expr\MethodCall(
                new Node\Expr\Variable('_typephpObj'),
                $methodName,
                [new Node\VariadicPlaceholder()]
            );
            $innerFirstClass->setAttribute('typephp_internal_stub_wrapped', true);

            $factoryArrow = new Node\Expr\ArrowFunction([
                'static' => true,
                'params' => [new Node\Param(new Node\Expr\Variable('_typephpObj'))],
                'expr' => $innerFirstClass,
            ]);

            return new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'createInternalStubMethodCallable',
                [
                    new Node\Arg($node->var),
                    new Node\Arg(new Node\Scalar\String_($methodName)),
                    new Node\Arg($factoryArrow),
                ]
            );
        }

        if (
            $node instanceof Node\Expr\StaticCall
            && $node->class instanceof Node\Name
            && $node->name instanceof Node\Identifier
        ) {
            $methodName = $node->name->toString();
            if (! StubManager::isStubbedInternalMethodName($methodName)) {
                return null;
            }

            $fqcn = $this->resolveClassNameFromNode($node->class);
            if (
                $fqcn === null
                || ! $this->hasInternalClassOrMethodStubForAst($fqcn, $methodName)
                || StubManager::callableHasByRefParam($fqcn . '::' . $methodName)
            ) {
                return null;
            }

            $node->setAttribute('typephp_internal_stub_wrapped', true);
            $innerFirstClass = new Node\Expr\StaticCall(
                clone $node->class,
                $methodName,
                [new Node\VariadicPlaceholder()]
            );
            $innerFirstClass->setAttribute('typephp_internal_stub_wrapped', true);

            return new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'createInternalStubStaticCallable',
                [
                    new Node\Arg(new Node\Expr\ClassConstFetch(clone $node->class, 'class')),
                    new Node\Arg(new Node\Scalar\String_($methodName)),
                    new Node\Arg($innerFirstClass),
                ]
            );
        }

        return null;
    }

    /**
     * Wraps an internal stubbed function that takes by-reference parameters (e.g. `usort`, `array_push`),
     * preserving native by-reference binding on reference slots while validating pre/post contracts and wrapping callbacks.
     */
    private function wrapInternalStubByRefFuncCall(
        Node\Expr\FuncCall $node,
        string $resolvedFn
    ): ?Node\Expr {
        $meta = StubManager::getCallableParamMeta($resolvedFn);
        $byRefMap = $meta['byRef'];
        $nameToIndex = $meta['nameToIndex'];
        $variadicIndex = $meta['variadicIndex'];
        $maxByRefIdx = $byRefMap !== [] ? max(array_keys($byRefMap)) : -1;

        $seenNamed = false;
        foreach ($node->args as $idx => $arg) {
            if (! ($arg instanceof Node\Arg)) {
                return null;
            }
            $intIdx = (int) $idx;
            if ($arg->unpack) {
                if ($seenNamed || $intIdx <= $maxByRefIdx) {
                    return null;
                }

                continue;
            }
            if ($arg->name !== null) {
                $seenNamed = true;
                $argName = $arg->name->toString();
                if (! isset($nameToIndex[$argName]) && $variadicIndex === null) {
                    return null;
                }
            }
        }

        $node->setAttribute('typephp_internal_stub_wrapped', true);

        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments */
        $preAssignments = [];
        $beginArgItems = [];
        /** @var array<int, array{startLine: int, comments: array<\PhpParser\Comment>}> $beginArgMeta */
        $beginArgMeta = [];
        $innerCallArgs = [];
        $finishByRefItems = [];
        $metaIdx = 0;

        foreach ($node->args as $idx => $arg) {
            /** @var Node\Arg $arg */
            $intIdx = (int) $idx;
            $argName = $arg->name?->toString();
            $itemKey = $argName !== null ? new Node\Scalar\String_($argName) : null;
            $beginArgMeta[$metaIdx++] = [
                'startLine' => $arg->getStartLine(),
                'comments' => $arg->getComments(),
            ];

            if ($arg->unpack) {
                $tempVar = new Node\Expr\Variable('__typephpStubArg' . $this->hoistTempCounter++);
                $normalizedCall = new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                    'normalizeUnpackedArgs',
                    [new Node\Arg($arg->value)]
                );
                $beginArgItems[] = new Node\ArrayItem(
                    new Node\Expr\Assign(clone $tempVar, $normalizedCall),
                    null,
                    false,
                    [],
                    true
                );
                $innerCallArgs[] = new Node\Arg(
                    new Node\Expr\StaticCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                        'wrapInternalStubByRefUnpackedArgs',
                        [
                            new Node\Arg(new Node\Scalar\String_($resolvedFn)),
                            new Node\Arg(new Node\Scalar\LNumber($intIdx)),
                            new Node\Arg(clone $tempVar),
                        ]
                    ),
                    false,
                    true
                );

                continue;
            }

            $paramIdx = $argName !== null ? ($nameToIndex[$argName] ?? $variadicIndex) : $intIdx;
            $isByRefSlot = $paramIdx !== null && ($byRefMap[$paramIdx] ?? false);

            if ($isByRefSlot) {
                $slotExpr = $arg->value;
                if (
                    ($slotExpr instanceof Node\Expr\PropertyFetch || $slotExpr instanceof Node\Expr\ArrayDimFetch)
                    && $this->containsEagerCallLike($slotExpr)
                ) {
                    $slotExpr = $this->hoistEagerCallLikeSubExpressions($slotExpr, $preAssignments);
                }

                $this->markWriteContext($slotExpr);
                $isMultilineSlot = $slotExpr->getStartLine() > 0 && $slotExpr->getEndLine() > $slotExpr->getStartLine();
                $compactSlot = $isMultilineSlot ? self::stripOrigNodeRecursive($slotExpr) : null;

                $beginArgItems[] = new Node\ArrayItem(clone $slotExpr, $itemKey);
                $innerCallArgs[] = new Node\Arg($compactSlot ?? $slotExpr, $arg->byRef, false, $arg->getAttributes(), $arg->name);
                $finishByRefItems[] = new Node\ArrayItem($compactSlot !== null ? clone $compactSlot : clone $slotExpr, new Node\Scalar\LNumber($paramIdx));
            } else {
                $tempVar = new Node\Expr\Variable('__typephpStubArg' . $this->hoistTempCounter++);
                $argKeyScalar = $argName !== null ? new Node\Scalar\String_($argName) : new Node\Scalar\LNumber($intIdx);
                $beginArgItems[] = new Node\ArrayItem(new Node\Expr\Assign(clone $tempVar, $arg->value), $itemKey);
                $innerCallArgs[] = new Node\Arg(
                    new Node\Expr\StaticCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                        'wrapInternalStubByRefArg',
                        [
                            new Node\Arg(new Node\Scalar\String_($resolvedFn)),
                            new Node\Arg($argKeyScalar),
                            new Node\Arg(clone $tempVar),
                        ]
                    ),
                    false,
                    false,
                    [],
                    $arg->name
                );
            }
        }

        $beginArgsArray = new Node\Expr\Array_($beginArgItems);

        $beginCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'beginInternalStubByRefFunction',
            [
                new Node\Arg(new Node\Scalar\String_($resolvedFn)),
                new Node\Arg($beginArgsArray),
            ]
        );

        $innerCall = new Node\Expr\FuncCall(
            new Node\Name\FullyQualified($resolvedFn),
            $innerCallArgs
        );
        $innerCall->setAttribute('typephp_internal_stub_wrapped', true);

        $finishCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'finishInternalStubByRefFunction',
            [
                new Node\Arg($beginCall),
                new Node\Arg($innerCall),
                new Node\Arg(new Node\Expr\Array_($finishByRefItems)),
            ]
        );

        if ($node->getStartLine() > 0 && $node->getEndLine() > $node->getStartLine()) {
            $effectiveStartLine = $node->getStartLine() + self::countPreAssignmentNewlines($preAssignments);
            $beginArgsArray->setAttribute('typephp_multiline_array', [
                'startLine' => $effectiveStartLine,
                'itemsMeta' => $beginArgMeta,
            ]);
            self::markMultilineCallIfNeeded($finishCall, $effectiveStartLine, $node->getEndLine(), 3);
        }

        return $this->wrapWithPreEvaluations($preAssignments, $finishCall);
    }

    /**
     * Wraps an internal stubbed instance or nullsafe method call when at least one stubbed internal class
     * declares a by-reference parameter on $methodName (e.g. `SplFileObject::flock`).
     *
     * @param array<int, bool> $candidateByRefMap
     */
    private function wrapInternalStubByRefMethodCall(
        Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node,
        string $methodName,
        array $candidateByRefMap
    ): ?Node\Expr {
        $maxByRefIdx = $candidateByRefMap !== [] ? max(array_keys($candidateByRefMap)) : -1;
        foreach ($node->args as $idx => $arg) {
            if (! ($arg instanceof Node\Arg) || $arg->name !== null) {
                return null;
            }
            if ($arg->unpack && (int) $idx <= $maxByRefIdx) {
                return null;
            }
        }

        $node->setAttribute('typephp_internal_stub_wrapped', true);
        $recvTemp = new Node\Expr\Variable('__typephpRecv' . $this->hoistTempCounter++);

        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments */
        $preAssignments = [];
        $beginArgItems = [];
        /** @var array<int, array{startLine: int, comments: array<\PhpParser\Comment>}> $beginArgMeta */
        $beginArgMeta = [];
        $innerCallArgs = [];
        $finishByRefItems = [];
        $metaIdx = 0;

        foreach ($node->args as $idx => $arg) {
            /** @var Node\Arg $arg */
            $intIdx = (int) $idx;
            $beginArgMeta[$metaIdx++] = [
                'startLine' => $arg->getStartLine(),
                'comments' => $arg->getComments(),
            ];

            if ($arg->unpack) {
                $tempVar = new Node\Expr\Variable('__typephpStubArg' . $this->hoistTempCounter++);
                $normalizedCall = new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                    'normalizeUnpackedArgs',
                    [new Node\Arg($arg->value)]
                );
                $beginArgItems[] = new Node\ArrayItem(
                    new Node\Expr\Assign(clone $tempVar, $normalizedCall),
                    null,
                    false,
                    [],
                    true
                );
                $innerCallArgs[] = new Node\Arg(clone $tempVar, false, true);

                continue;
            }

            $isByRefCandidate = ($candidateByRefMap[$intIdx] ?? false) && self::isReferenceableArg($arg);
            if ($isByRefCandidate) {
                $slotExpr = $arg->value;
                if (
                    ($slotExpr instanceof Node\Expr\PropertyFetch || $slotExpr instanceof Node\Expr\ArrayDimFetch)
                    && $this->containsEagerCallLike($slotExpr)
                ) {
                    $slotExpr = $this->hoistEagerCallLikeSubExpressions($slotExpr, $preAssignments);
                }

                $this->markWriteContext($slotExpr);
                $isMultilineSlot = $slotExpr->getStartLine() > 0 && $slotExpr->getEndLine() > $slotExpr->getStartLine();
                $compactSlot = $isMultilineSlot ? self::stripOrigNodeRecursive($slotExpr) : null;

                $beginArgItems[] = new Node\ArrayItem(clone $slotExpr);
                $innerCallArgs[] = new Node\Arg($compactSlot ?? $slotExpr, $arg->byRef, false, $arg->getAttributes());
                $finishByRefItems[] = new Node\ArrayItem($compactSlot !== null ? clone $compactSlot : clone $slotExpr, new Node\Scalar\LNumber($intIdx));
            } else {
                $tempVar = new Node\Expr\Variable('__typephpStubArg' . $this->hoistTempCounter++);
                $beginArgItems[] = new Node\ArrayItem(new Node\Expr\Assign(clone $tempVar, $arg->value));
                $innerCallArgs[] = new Node\Arg(
                    new Node\Expr\StaticCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                        'wrapInternalStubByRefMethodArg',
                        [
                            new Node\Arg(clone $recvTemp),
                            new Node\Arg(new Node\Scalar\String_($methodName)),
                            new Node\Arg(new Node\Scalar\LNumber($intIdx)),
                            new Node\Arg(clone $tempVar),
                        ]
                    )
                );
            }
        }

        $beginArgsArray = new Node\Expr\Array_($beginArgItems);
        $isNullsafe = $node instanceof Node\Expr\NullsafeMethodCall;
        $recvBeginArg = $isNullsafe
            ? clone $recvTemp
            : new Node\Expr\Assign(clone $recvTemp, $node->var);

        $beginCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'beginInternalStubByRefMethod',
            [
                new Node\Arg($recvBeginArg),
                new Node\Arg(new Node\Scalar\String_($methodName)),
                new Node\Arg($beginArgsArray),
            ]
        );

        $innerCall = new Node\Expr\MethodCall(clone $recvTemp, $methodName, $innerCallArgs);
        $innerCall->setAttribute('typephp_internal_stub_wrapped', true);

        $finishCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'finishInternalStubByRefMethod',
            [
                new Node\Arg($beginCall),
                new Node\Arg($innerCall),
                new Node\Arg(new Node\Expr\Array_($finishByRefItems)),
            ]
        );

        $baseStartLine = $isNullsafe
            ? ($node->var->getEndLine() > 0 ? $node->var->getEndLine() : $node->getStartLine())
            : $node->getStartLine();
        if ($baseStartLine > 0 && $node->getEndLine() > $baseStartLine) {
            $effectiveStartLine = $baseStartLine + self::countPreAssignmentNewlines($preAssignments);
            $beginArgsArray->setAttribute('typephp_multiline_array', [
                'startLine' => $effectiveStartLine,
                'itemsMeta' => $beginArgMeta,
            ]);
            self::markMultilineCallIfNeeded($finishCall, $effectiveStartLine, $node->getEndLine(), 3);
        }

        $coreExpr = $this->wrapWithPreEvaluations($preAssignments, $finishCall);

        if ($isNullsafe) {
            return new Node\Expr\Ternary(
                new Node\Expr\BinaryOp\Identical(
                    new Node\Expr\Assign($recvTemp, $node->var),
                    new Node\Expr\ConstFetch(new Node\Name('null'))
                ),
                new Node\Expr\ConstFetch(new Node\Name('null')),
                $coreExpr
            );
        }

        return $coreExpr;
    }

    /**
     * Wraps an internal stubbed static method call that declares by-reference parameters.
     */
    private function wrapInternalStubByRefStaticCall(
        Node\Expr\StaticCall $node,
        string $fqcn,
        string $methodName
    ): ?Node\Expr {
        if (! ($node->class instanceof Node\Name)) {
            return null;
        }

        $meta = StubManager::getCallableParamMeta($fqcn . '::' . $methodName);
        $byRefMap = $meta['byRef'];
        $nameToIndex = $meta['nameToIndex'];
        $variadicIndex = $meta['variadicIndex'];
        $maxByRefIdx = $byRefMap !== [] ? max(array_keys($byRefMap)) : -1;

        $seenNamed = false;
        foreach ($node->args as $idx => $arg) {
            if (! ($arg instanceof Node\Arg)) {
                return null;
            }
            $intIdx = (int) $idx;
            if ($arg->unpack) {
                if ($seenNamed || $intIdx <= $maxByRefIdx) {
                    return null;
                }

                continue;
            }
            if ($arg->name !== null) {
                $seenNamed = true;
                $argName = $arg->name->toString();
                if (! isset($nameToIndex[$argName]) && $variadicIndex === null) {
                    return null;
                }
            }
        }

        $node->setAttribute('typephp_internal_stub_wrapped', true);

        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments */
        $preAssignments = [];
        $beginArgItems = [];
        /** @var array<int, array{startLine: int, comments: array<\PhpParser\Comment>}> $beginArgMeta */
        $beginArgMeta = [];
        $innerCallArgs = [];
        $finishByRefItems = [];
        $metaIdx = 0;

        foreach ($node->args as $idx => $arg) {
            /** @var Node\Arg $arg */
            $intIdx = (int) $idx;
            $argName = $arg->name?->toString();
            $itemKey = $argName !== null ? new Node\Scalar\String_($argName) : null;
            $beginArgMeta[$metaIdx++] = [
                'startLine' => $arg->getStartLine(),
                'comments' => $arg->getComments(),
            ];

            if ($arg->unpack) {
                $tempVar = new Node\Expr\Variable('__typephpStubArg' . $this->hoistTempCounter++);
                $normalizedCall = new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                    'normalizeUnpackedArgs',
                    [new Node\Arg($arg->value)]
                );
                $beginArgItems[] = new Node\ArrayItem(
                    new Node\Expr\Assign(clone $tempVar, $normalizedCall),
                    null,
                    false,
                    [],
                    true
                );
                $innerCallArgs[] = new Node\Arg(clone $tempVar, false, true);

                continue;
            }

            $paramIdx = $argName !== null ? ($nameToIndex[$argName] ?? $variadicIndex) : $intIdx;
            $isByRefSlot = $paramIdx !== null && ($byRefMap[$paramIdx] ?? false);

            if ($isByRefSlot) {
                $slotExpr = $arg->value;
                if (
                    ($slotExpr instanceof Node\Expr\PropertyFetch || $slotExpr instanceof Node\Expr\ArrayDimFetch)
                    && $this->containsEagerCallLike($slotExpr)
                ) {
                    $slotExpr = $this->hoistEagerCallLikeSubExpressions($slotExpr, $preAssignments);
                }

                $this->markWriteContext($slotExpr);
                $isMultilineSlot = $slotExpr->getStartLine() > 0 && $slotExpr->getEndLine() > $slotExpr->getStartLine();
                $compactSlot = $isMultilineSlot ? self::stripOrigNodeRecursive($slotExpr) : null;

                $beginArgItems[] = new Node\ArrayItem(clone $slotExpr, $itemKey);
                $innerCallArgs[] = new Node\Arg($compactSlot ?? $slotExpr, $arg->byRef, false, $arg->getAttributes(), $arg->name);
                $finishByRefItems[] = new Node\ArrayItem($compactSlot !== null ? clone $compactSlot : clone $slotExpr, new Node\Scalar\LNumber($paramIdx));
            } else {
                $tempVar = new Node\Expr\Variable('__typephpStubArg' . $this->hoistTempCounter++);
                $argKeyScalar = $argName !== null ? new Node\Scalar\String_($argName) : new Node\Scalar\LNumber($intIdx);
                $beginArgItems[] = new Node\ArrayItem(new Node\Expr\Assign(clone $tempVar, $arg->value), $itemKey);
                $innerCallArgs[] = new Node\Arg(
                    new Node\Expr\StaticCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                        'wrapInternalStubByRefMethodArg',
                        [
                            new Node\Arg(new Node\Expr\ClassConstFetch(clone $node->class, 'class')),
                            new Node\Arg(new Node\Scalar\String_($methodName)),
                            new Node\Arg($argKeyScalar),
                            new Node\Arg(clone $tempVar),
                        ]
                    ),
                    false,
                    false,
                    [],
                    $arg->name
                );
            }
        }

        $beginArgsArray = new Node\Expr\Array_($beginArgItems);

        $beginCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'beginInternalStubByRefStaticMethod',
            [
                new Node\Arg(new Node\Expr\ClassConstFetch(clone $node->class, 'class')),
                new Node\Arg(new Node\Scalar\String_($methodName)),
                new Node\Arg($beginArgsArray),
            ]
        );

        $innerCall = new Node\Expr\StaticCall(clone $node->class, $methodName, $innerCallArgs);
        $innerCall->setAttribute('typephp_internal_stub_wrapped', true);

        $finishCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'finishInternalStubByRefMethod',
            [
                new Node\Arg($beginCall),
                new Node\Arg($innerCall),
                new Node\Arg(new Node\Expr\Array_($finishByRefItems)),
            ]
        );

        if ($node->getStartLine() > 0 && $node->getEndLine() > $node->getStartLine()) {
            $effectiveStartLine = $node->getStartLine() + self::countPreAssignmentNewlines($preAssignments);
            $beginArgsArray->setAttribute('typephp_multiline_array', [
                'startLine' => $effectiveStartLine,
                'itemsMeta' => $beginArgMeta,
            ]);
            self::markMultilineCallIfNeeded($finishCall, $effectiveStartLine, $node->getEndLine(), 3);
        }

        return $this->wrapWithPreEvaluations($preAssignments, $finishCall);
    }

    private function resolveStubFunctionName(Node\Name $nameNode): ?string
    {
        $raw = $nameNode->toString();
        if ($nameNode->isFullyQualified()) {
            return StubManager::hasInternalFunctionStub($raw) ? $raw : null;
        }

        $funcImports = $this->currentFile !== ''
            ? SpecialTypeResolver::getFunctionImportsFromFile($this->currentFile, $this->currentNamespace)
            : [];

        if (isset($funcImports[$raw])) {
            return StubManager::hasInternalFunctionStub($funcImports[$raw]) ? $funcImports[$raw] : null;
        }

        if ($this->currentNamespace !== '') {
            $nsCandidate = $this->currentNamespace . '\\' . $raw;
            if (StubManager::hasInternalFunctionStub($nsCandidate)) {
                return $nsCandidate;
            }
        }

        return StubManager::hasInternalFunctionStub($raw) ? $raw : null;
    }

    /**
     * @param array<Node\Param> $params
     *
     * @return array{byRef: array<int, true>, explicitParamOuts: array<int, true>, nameToIndex: array<string, int>, variadicIndex: ?int}
     */
    private static function extractAstParamMeta(array $params, ?\PhpParser\Comment\Doc $doc = null): array
    {
        $byRef = [];
        $explicitParamOuts = [];
        $nameToIndex = [];
        $variadicIndex = null;

        foreach ($params as $idx => $param) {
            $intIdx = (int) $idx;
            if ($param->var instanceof Node\Expr\Variable && \is_string($param->var->name)) {
                $nameToIndex[$param->var->name] = $intIdx;
            }
            if ($param->byRef) {
                $byRef[$intIdx] = true;
            }
            if ($param->variadic) {
                $variadicIndex = $intIdx;
            }
        }

        if ($doc !== null && $byRef !== [] && str_contains($doc->getText(), 'param-out')) {
            try {
                $phpDocNode = DocblockExtractor::parseDocString($doc->getText());
                foreach (DocblockExtractor::getParamOutTags($phpDocNode) as $outName => $_) {
                    if (isset($nameToIndex[$outName])) {
                        $explicitParamOuts[$nameToIndex[$outName]] = true;
                    } elseif ($outName === '') {
                        $firstRef = array_key_first($byRef);
                        $explicitParamOuts[$firstRef] = true;
                    }
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        return [
            'byRef' => $byRef,
            'explicitParamOuts' => $explicitParamOuts,
            'nameToIndex' => $nameToIndex,
            'variadicIndex' => $variadicIndex,
        ];
    }

    /**
     * Injects post-call contract re-validation for userland calls that may mutate
     * constrained `@var` variables, reference-aliased variables, or (when known by-ref)
     * pure typed object properties passed by reference.
     */
    private function wrapUserlandByRefCallSite(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node,
        ?Node\Expr $alreadyWrappedCallExpr = null
    ): ?Node\Expr {
        if (
            $node->isFirstClassCallable()
            || $node->getAttribute('typephp_byref_post_checked') === true
            || $node->getAttribute('typephp_internal_stub_wrapped') === true
            || $node->getAttribute('typephp_write_context') === true
            || $node->args === []
        ) {
            return null;
        }

        if (
            $node instanceof Node\Expr\StaticCall
            && $node->class instanceof Node\Name
            && str_starts_with(ltrim($node->class->toString(), '\\'), 'TypePHP\\Internal\\')
        ) {
            return null;
        }

        if (
            $node instanceof Node\Expr\FuncCall
            && $node->name instanceof Node\Name
            && str_starts_with(ltrim($node->name->toString(), '\\'), 'TypePHP\\Internal\\')
        ) {
            return null;
        }

        /** @var list<array{argKey: int|string, calls: list<Node\Expr\FuncCall>, isDynamicGuard: bool}> $checks */
        $checks = [];
        $hasDynamicGuard = false;
        $positionalIndex = 0;

        foreach ($node->args as $arg) {
            if (! ($arg instanceof Node\Arg) || $arg->unpack) {
                continue;
            }

            if ($arg->name !== null) {
                $argKey = $arg->name->toString();
            } else {
                $argKey = $positionalIndex;
                $positionalIndex++;
            }

            $tier = $this->classifyCallArgByRef($node, $argKey);
            if ($tier === 'by_val') {
                continue;
            }

            $isDynamicGuard = ($tier === 'unknown');
            $checkCalls = $this->buildByRefPostCallCheckCalls(
                $arg->value,
                includeProperties: $tier === 'by_ref',
                isDynamicGuard: $isDynamicGuard
            );
            if ($checkCalls === []) {
                continue;
            }

            if ($isDynamicGuard) {
                $hasDynamicGuard = true;
            }

            $checks[] = [
                'argKey' => $argKey,
                'calls' => $checkCalls,
                'isDynamicGuard' => $isDynamicGuard,
            ];
        }

        if ($checks === []) {
            return null;
        }

        $node->setAttribute('typephp_byref_post_checked', true);

        $line = $node->getStartLine();
        $isNullsafe = $node instanceof Node\Expr\NullsafeMethodCall;
        $origNullsafeVar = null;
        $nullsafeRecvVar = null;
        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments */
        $preAssignments = [];
        $calleeExpr = null;

        if ($alreadyWrappedCallExpr === null) {
            if ($node instanceof Node\Expr\NullsafeMethodCall) {
                $origNullsafeVar = $node->var;
                $nullsafeRecvVar = new Node\Expr\Variable('__typephpRecv' . $this->hoistTempCounter++);
                $origVarEndLine = $origNullsafeVar->getEndLine() > 0 ? $origNullsafeVar->getEndLine() : $line;
                $innerNode = new Node\Expr\MethodCall(
                    clone $nullsafeRecvVar,
                    $node->name,
                    $node->args,
                    [
                        'startLine' => $origVarEndLine,
                        'endLine' => $node->getEndLine(),
                    ]
                );
                $innerNode->setAttribute('typephp_byref_post_checked', true);
                self::markMultilineCallIfNeeded($innerNode, $origVarEndLine, $node->getEndLine(), 0);
                $node = $innerNode;
            }

            if ($hasDynamicGuard) {
                $calleeExpr = $this->buildByRefCalleeExpr($node, $preAssignments);
                if ($calleeExpr === null) {
                    $checks = array_values(array_filter(
                        $checks,
                        static fn (array $entry): bool => ! $entry['isDynamicGuard']
                    ));
                    if ($checks === []) {
                        return null;
                    }
                    $hasDynamicGuard = false;
                }
            }
        } elseif ($hasDynamicGuard) {
            $calleeExpr = $this->buildByRefCalleeExpr($node, $preAssignments, allowHoist: false);
            if ($calleeExpr === null) {
                $checks = array_values(array_filter(
                    $checks,
                    static fn (array $entry): bool => ! $entry['isDynamicGuard']
                ));
                if ($checks === []) {
                    return null;
                }
                $hasDynamicGuard = false;
            }
        }

        $callToEval = $alreadyWrappedCallExpr ?? $node;
        $retVarName = '__typephpRet' . $this->hoistTempCounter++;
        $resultExpr = new Node\Expr\Variable($retVarName);

        foreach (array_reverse($checks) as $entry) {
            $entryGuard = ($entry['isDynamicGuard'] && $calleeExpr !== null)
                ? new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                    'isCallArgByRef',
                    [
                        new Node\Arg(clone $calleeExpr),
                        new Node\Arg(\is_int($entry['argKey'])
                            ? new Node\Scalar\LNumber($entry['argKey'])
                            : new Node\Scalar\String_($entry['argKey'])),
                    ]
                )
                : null;

            foreach (array_reverse($entry['calls']) as $checkCall) {
                $valVar = new Node\Expr\Variable('__typephpVal');
                $cond = new Node\Expr\Instanceof_(
                    new Node\Expr\Assign(clone $valVar, $checkCall),
                    new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                );

                if ($entryGuard !== null) {
                    $cond = new Node\Expr\BinaryOp\BooleanAnd(clone $entryGuard, $cond);
                }

                $errorArgs = [
                    new Node\Arg(
                        new Node\Expr\New_(
                            new Node\Name\FullyQualified('TypePHP\Exception\TypeError'),
                            [new Node\Arg(new Node\Expr\MethodCall(clone $valVar, 'getMessage'))]
                        )
                    ),
                ];
                if ($line > 0) {
                    $errorArgs[] = new Node\Arg(new Node\Scalar\LNumber($line));
                }

                $throwExpr = new Node\Expr\Throw_(
                    new Node\Expr\StaticCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorFactory'),
                        'prepareException',
                        $errorArgs
                    )
                );

                $resultExpr = new Node\Expr\Ternary($cond, $throwExpr, $resultExpr);
            }
        }

        $wrapped = new Node\Expr\Ternary(
            new Node\Expr\BinaryOp\BooleanAnd(
                new Node\Expr\Assign(new Node\Expr\Variable($retVarName), $callToEval),
                new Node\Expr\ConstFetch(new Node\Name('false'))
            ),
            new Node\Expr\ConstFetch(new Node\Name('null')),
            $resultExpr
        );

        if ($isNullsafe && $nullsafeRecvVar !== null && $origNullsafeVar !== null && $alreadyWrappedCallExpr === null) {
            return new Node\Expr\Ternary(
                new Node\Expr\BinaryOp\Identical(
                    new Node\Expr\Assign($nullsafeRecvVar, $origNullsafeVar),
                    new Node\Expr\ConstFetch(new Node\Name('null'))
                ),
                new Node\Expr\ConstFetch(new Node\Name('null')),
                $this->wrapWithPreEvaluations($preAssignments, $wrapped)
            );
        }

        return $this->wrapWithPreEvaluations($preAssignments, $wrapped);
    }

    /**
     * Classifies a call argument slot as 'by_val', 'by_ref', or 'unknown'.
     *
     * @return 'by_val'|'by_ref'|'unknown'
     */
    private function classifyCallArgByRef(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node,
        int|string $argKey
    ): string {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $raw = $node->name->toString();
            $lowerLast = strtolower($node->name->getLast());

            if (isset(self::NON_MUTATING_BY_REF_BUILTINS[$lowerLast])) {
                return 'by_val';
            }

            if (isset(self::BY_REF_BUILTIN_FUNCTIONS[$lowerLast]) && \is_int($argKey)) {
                return isset(self::BY_REF_BUILTIN_FUNCTIONS[$lowerLast][$argKey]) ? 'by_ref' : 'by_val';
            }

            $fqfn = $this->resolveStaticFuncCallName($node->name);
            $lowerFqfn = strtolower($fqfn);

            if (isset($this->localFunctionParamMeta[$lowerFqfn])) {
                return self::classifyArgKeyFromMeta($this->localFunctionParamMeta[$lowerFqfn], $argKey);
            }

            if ($this->currentNamespace !== '' && ! $node->name->isFullyQualified() && ! $node->name->isRelative()) {
                $lowerRaw = strtolower($raw);
                if (! \function_exists($fqfn) && isset($this->localFunctionParamMeta[$lowerRaw])) {
                    return self::classifyArgKeyFromMeta($this->localFunctionParamMeta[$lowerRaw], $argKey);
                }
            }

            if (\function_exists($fqfn)) {
                return self::classifyArgKeyFromMeta(StubManager::getCallableParamMeta($fqfn), $argKey, $fqfn);
            }

            if ($this->currentNamespace !== '' && ! $node->name->isFullyQualified() && ! $node->name->isRelative() && \function_exists($raw)) {
                return self::classifyArgKeyFromMeta(StubManager::getCallableParamMeta($raw), $argKey, $raw);
            }

            return 'unknown';
        }

        if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
            $rawClass = $node->class->toString();
            $lowerRaw = strtolower($rawClass);

            if ($lowerRaw === 'static' || $lowerRaw === 'parent') {
                return 'unknown';
            }

            $fqcn = $this->resolveClassNameFromNode($node->class);
            if ($fqcn !== null) {
                $lowerClass = strtolower(ltrim($fqcn, '\\'));
                $lowerMethod = strtolower($node->name->toString());

                if (isset($this->localMethodParamMeta[$lowerClass][$lowerMethod])) {
                    return self::classifyArgKeyFromMeta($this->localMethodParamMeta[$lowerClass][$lowerMethod], $argKey);
                }

                if (class_exists($fqcn, false) && method_exists($fqcn, $node->name->toString())) {
                    $callableKey = $fqcn . '::' . $node->name->toString();

                    return self::classifyArgKeyFromMeta(
                        StubManager::getCallableParamMeta($callableKey),
                        $argKey,
                        $callableKey
                    );
                }
            }
        }

        return 'unknown';
    }

    /**
     * @param array{byRef: array<int, bool>, explicitParamOuts?: array<int, true>, nameToIndex: array<string, int>, variadicIndex: ?int} $meta
     *
     * @return 'by_val'|'by_ref'
     */
    private static function classifyArgKeyFromMeta(array $meta, int|string $argKey, string $callableKey = ''): string
    {
        if ($meta['byRef'] === []) {
            return 'by_val';
        }

        $paramIdx = \is_string($argKey)
            ? ($meta['nameToIndex'][$argKey] ?? $meta['variadicIndex'])
            : (($meta['variadicIndex'] !== null && $argKey >= $meta['variadicIndex']) ? $meta['variadicIndex'] : $argKey);

        if ($paramIdx === null || ! ($meta['byRef'][$paramIdx] ?? false)) {
            return 'by_val';
        }

        if (isset($meta['explicitParamOuts'][$paramIdx])) {
            return 'by_val';
        }

        if ($callableKey !== '') {
            $contract = DocblockParser::parse($callableKey);
            if ($contract['hasParamOutContract'] ?? false) {
                $paramName = array_search($paramIdx, $meta['nameToIndex'], true);
                if (
                    \is_string($paramName)
                    && isset($contract['paramOuts'][$paramName])
                    && ! isset($contract['byRefInvariantParams'][$paramName])
                ) {
                    return 'by_val';
                }
            }
        }

        return 'by_ref';
    }

    private function resolveStaticFuncCallName(Node\Name $nameNode): string
    {
        $raw = $nameNode->toString();
        if ($nameNode->isFullyQualified()) {
            return $raw;
        }

        if ($nameNode->isRelative()) {
            return $this->currentNamespace !== '' ? $this->currentNamespace . '\\' . $raw : $raw;
        }

        $funcImports = $this->currentFile !== ''
            ? SpecialTypeResolver::getFunctionImportsFromFile($this->currentFile, $this->currentNamespace)
            : [];

        if (isset($funcImports[$raw])) {
            return $funcImports[$raw];
        }

        return $this->currentNamespace !== '' ? $this->currentNamespace . '\\' . $raw : $raw;
    }

    /**
     * @return list<Node\Expr\FuncCall>
     */
    private function buildByRefPostCallCheckCalls(
        Node\Expr $argExpr,
        bool $includeProperties,
        bool $isDynamicGuard = false
    ): array {
        $calls = [];

        if ($argExpr instanceof Node\Expr\Variable && \is_string($argExpr->name) && $argExpr->name !== 'this') {
            $varName = $argExpr->name;
            $explicitType = $this->scopeManager->getExplicitVarType($varName);
            /** @var array<string, true> $checkedTypes */
            $checkedTypes = [];

            if ($explicitType !== null && ! ($isDynamicGuard && $this->scopeManager->isImplicitVarType($varName))) {
                $checkedTypes[$explicitType] = true;
                $calls[] = NodeBuilder::createVariableCheckCall(
                    clone $argExpr,
                    $this->expandClosureOnlyAliasesInTypeString($explicitType),
                    $varName,
                    $this->getCurrentCallerExpr(),
                    $this->getCurrentThisExpr()
                );
            }

            foreach ($this->scopeManager->getRefAliasConstraints($varName) as $constraint) {
                if ($constraint['kind'] === 'type') {
                    $tStr = $constraint['typeString'];
                    if (isset($checkedTypes[$tStr])) {
                        continue;
                    }
                    $checkedTypes[$tStr] = true;
                    $calls[] = NodeBuilder::createVariableCheckCall(
                        clone $argExpr,
                        $this->expandClosureOnlyAliasesInTypeString($tStr),
                        $varName,
                        $this->getCurrentCallerExpr(),
                        $this->getCurrentThisExpr()
                    );
                } elseif ($constraint['kind'] === 'property') {
                    $calls[] = NodeBuilder::createPropertyCheckCall(
                        clone $argExpr,
                        clone $constraint['targetExpr'],
                        $constraint['propName'],
                        $this->resolvePropertyScopeClassExpr($constraint['propName'])
                    );
                } elseif ($constraint['kind'] === 'prop_dim') {
                    $calls[] = NodeBuilder::createPropertyMemberAssignCheckCall(
                        clone $constraint['targetExpr'],
                        $constraint['propName'],
                        $this->buildChainAst($constraint['chain']),
                        clone $argExpr,
                        $this->resolvePropertyScopeClassExpr($constraint['propName'])
                    );
                } elseif ($constraint['kind'] === 'var_dim') {
                    $calls[] = NodeBuilder::createMemberAssignCheckCall(
                        clone $constraint['rootExpr'],
                        $this->buildChainAst($constraint['chain']),
                        clone $argExpr,
                        $this->expandClosureOnlyAliasesInTypeString($constraint['rootType']),
                        $constraint['varName'],
                        $this->getCurrentCallerExpr(),
                        $this->getCurrentThisExpr()
                    );
                }
            }

            return $calls;
        }

        if (! $includeProperties) {
            return [];
        }

        $staticPropExpr = null;
        if ($argExpr instanceof Node\Expr\StaticPropertyFetch) {
            $staticPropExpr = $argExpr;
        } elseif (
            $argExpr instanceof Node\Expr\StaticCall
            && $argExpr->class instanceof Node\Name
            && ltrim($argExpr->class->toString(), '\\') === 'TypePHP\Internal\RuntimeTypeChecker'
            && $argExpr->name instanceof Node\Identifier
            && $argExpr->name->toString() === 'checkStaticPropertyByRef'
            && isset($argExpr->args[2])
            && $argExpr->args[2] instanceof Node\Arg
            && $argExpr->args[2]->value instanceof Node\Expr\StaticPropertyFetch
        ) {
            $staticPropExpr = $argExpr->args[2]->value;
        }

        if (
            $argExpr instanceof Node\Expr\PropertyFetch
            && $argExpr->name instanceof Node\Identifier
            && ! $this->targetHasSideEffects($argExpr->var)
            && ! $this->isProvablyUnannotatedPropertyTarget($argExpr)
        ) {
            $propName = $argExpr->name->toString();
            $calls[] = NodeBuilder::createPropertyCheckCall(
                clone $argExpr,
                clone $argExpr->var,
                $propName,
                $this->resolvePropertyScopeClassExpr($propName)
            );
        } elseif (
            $staticPropExpr !== null
            && $staticPropExpr->name instanceof Node\VarLikeIdentifier
            && ! ($staticPropExpr->class instanceof Node\Expr && $this->targetHasSideEffects($staticPropExpr->class))
        ) {
            $propName = $staticPropExpr->name->toString();
            $propClone = clone $staticPropExpr;
            $propClone->setAttribute('typephp_checked', true);
            $calls[] = NodeBuilder::createPropertyCheckCall(
                $propClone,
                $this->resolveStaticClassArg($staticPropExpr->class),
                $propName,
                $this->resolvePropertyScopeClassExpr($propName)
            );
        }

        return $calls;
    }

    /**
     * Builds the runtime callee descriptor passed to RuntimeTypeChecker::isCallArgByRef(),
     * hoisting impure receivers or dynamic callable expressions so they evaluate exactly once.
     *
     * @param list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments
     */
    private function buildByRefCalleeExpr(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node,
        array &$preAssignments,
        bool $allowHoist = true
    ): ?Node\Expr {
        if ($node instanceof Node\Expr\FuncCall) {
            if ($node->name instanceof Node\Name) {
                $raw = $node->name->toString();
                $fqfn = $this->resolveStaticFuncCallName($node->name);

                if (
                    $this->currentNamespace !== ''
                    && ! $node->name->isFullyQualified()
                    && ! $node->name->isRelative()
                    && $fqfn !== $raw
                    && ! str_contains($raw, '\\')
                ) {
                    return new Node\Expr\Ternary(
                        new Node\Expr\FuncCall(
                            new Node\Name\FullyQualified('function_exists'),
                            [new Node\Arg(new Node\Scalar\String_($fqfn))]
                        ),
                        new Node\Scalar\String_($fqfn),
                        new Node\Scalar\String_($raw)
                    );
                }

                return new Node\Scalar\String_($fqfn);
            }

            if ($node->name instanceof Node\Expr\Variable && \is_string($node->name->name)) {
                return clone $node->name;
            }

            if (! $allowHoist) {
                return null;
            }

            $temp = $this->createHoistedTemp($node->name, $preAssignments);
            $node->name = $temp;

            return clone $temp;
        }

        if ($node instanceof Node\Expr\MethodCall) {
            if ($node->var instanceof Node\Expr\Variable && \is_string($node->var->name)) {
                $recvExpr = clone $node->var;
            } else {
                if (! $allowHoist) {
                    return null;
                }
                $recvExpr = $this->createHoistedTemp($node->var, $preAssignments);
                $node->var = clone $recvExpr;
            }

            if ($node->name instanceof Node\Identifier) {
                $methodExpr = new Node\Scalar\String_($node->name->toString());
            } elseif ($node->name instanceof Node\Expr\Variable && \is_string($node->name->name)) {
                $methodExpr = clone $node->name;
            } else {
                if (! $allowHoist) {
                    return null;
                }
                $methodExpr = $this->createHoistedTemp($node->name, $preAssignments);
                $node->name = clone $methodExpr;
            }

            return new Node\Expr\Array_([
                new Node\ArrayItem($recvExpr),
                new Node\ArrayItem($methodExpr),
            ]);
        }

        if ($node instanceof Node\Expr\StaticCall) {
            if ($node->class instanceof Node\Name) {
                $classExpr = new Node\Expr\ClassConstFetch(clone $node->class, 'class');
            } elseif ($node->class instanceof Node\Expr\Variable && \is_string($node->class->name)) {
                $classExpr = clone $node->class;
            } else {
                if (! $allowHoist) {
                    return null;
                }
                $classExpr = $this->createHoistedTemp($node->class, $preAssignments);
                $node->class = clone $classExpr;
            }

            if ($node->name instanceof Node\Identifier) {
                $methodExpr = new Node\Scalar\String_($node->name->toString());
            } elseif ($node->name instanceof Node\Expr\Variable && \is_string($node->name->name)) {
                $methodExpr = clone $node->name;
            } else {
                if (! $allowHoist) {
                    return null;
                }
                $methodExpr = $this->createHoistedTemp($node->name, $preAssignments);
                $node->name = clone $methodExpr;
            }

            return new Node\Expr\Array_([
                new Node\ArrayItem($classExpr),
                new Node\ArrayItem($methodExpr),
            ]);
        }

        return null;
    }

    private static function findTemplateBindComment(Node $node): ?\PhpParser\Comment
    {
        $doc = $node->getDocComment();
        if ($doc !== null && str_contains($doc->getText(), 'template-bind')) {
            return $doc;
        }

        $comments = $node->getComments();
        for ($i = \count($comments) - 1; $i >= 0; $i--) {
            $text = $comments[$i]->getText();
            if (str_starts_with($text, '/**') && str_contains($text, 'template-bind')) {
                return $comments[$i];
            }
        }

        return null;
    }

    private function attachTemplateBindDoc(Node\Expr $expr, \PhpParser\Comment $doc): void
    {
        $target = match (true) {
            $expr instanceof Node\Expr\Assign,
            $expr instanceof Node\Expr\AssignRef,
            $expr instanceof Node\Expr\AssignOp => $expr->expr,
            $expr instanceof Node\Expr\Yield_ && $expr->value !== null => $expr->value,
            default => $expr,
        };

        if (
            (
                $target instanceof Node\Expr\FuncCall
                || $target instanceof Node\Expr\MethodCall
                || $target instanceof Node\Expr\NullsafeMethodCall
                || $target instanceof Node\Expr\StaticCall
            )
            && ! $target->isFirstClassCallable()
            && $target->getDocComment() === null
            && $target->getAttribute('typephp_template_bind_doc') === null
        ) {
            $target->setAttribute('typephp_template_bind_doc', $doc);
        }
    }

    private function buildTemplateBindTargetExpr(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\StaticCall $node
    ): Node\Expr {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $raw = $node->name->toString();
            if ($node->name->isFullyQualified()) {
                $resolvedFn = $raw;
            } elseif ($node->name->isRelative()) {
                $resolvedFn = $this->currentNamespace !== '' ? $this->currentNamespace . '\\' . $raw : $raw;
            } else {
                $funcImports = $this->currentFile !== ''
                    ? SpecialTypeResolver::getFunctionImportsFromFile($this->currentFile, $this->currentNamespace)
                    : [];

                if (isset($funcImports[$raw])) {
                    $resolvedFn = $funcImports[$raw];
                } elseif (str_contains($raw, '\\')) {
                    [$first, $rest] = explode('\\', $raw, 2);
                    $classImports = $this->currentFile !== ''
                        ? SpecialTypeResolver::getUseImportsFromFile($this->currentFile, $this->currentNamespace)
                        : [];
                    $resolvedFn = isset($classImports[$first])
                        ? $classImports[$first] . '\\' . $rest
                        : ($this->currentNamespace !== '' ? $this->currentNamespace . '\\' . $raw : $raw);
                } else {
                    $resolvedFn = $this->currentNamespace !== '' ? $this->currentNamespace . '\\' . $raw : $raw;
                }
            }

            return new Node\Scalar\String_($resolvedFn);
        }

        if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
            return new Node\Expr\BinaryOp\Concat(
                new Node\Expr\ClassConstFetch(clone $node->class, 'class'),
                new Node\Scalar\String_('::' . $node->name->toString())
            );
        }

        if (
            $node instanceof Node\Expr\MethodCall
            && $node->var instanceof Node\Expr\Variable
            && $node->name instanceof Node\Identifier
        ) {
            return new Node\Expr\Ternary(
                new Node\Expr\FuncCall(
                    new Node\Name\FullyQualified('is_object'),
                    [new Node\Arg(clone $node->var)]
                ),
                new Node\Expr\BinaryOp\Concat(
                    new Node\Expr\ClassConstFetch(clone $node->var, 'class'),
                    new Node\Scalar\String_('::' . $node->name->toString())
                ),
                new Node\Expr\ConstFetch(new Node\Name('null'))
            );
        }

        return new Node\Expr\ConstFetch(new Node\Name('null'));
    }

    private function handleAnnotatedTemplateBindCall(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node
    ): ?Node\Expr {
        if ($node->getAttribute('typephp_template_bind_handled') === true || $node->isFirstClassCallable()) {
            return null;
        }

        $directComment = self::findTemplateBindComment($node);
        $nameComment = ($directComment === null && (
            $node instanceof Node\Expr\MethodCall
            || $node instanceof Node\Expr\NullsafeMethodCall
            || $node instanceof Node\Expr\StaticCall
        ))
            ? self::findTemplateBindComment($node->name)
            : null;
        $attrComment = $node->getAttribute('typephp_template_bind_doc');
        $activeDoc = $directComment ?? $nameComment ?? ($attrComment instanceof \PhpParser\Comment ? $attrComment : null);

        if ($activeDoc === null || ! str_contains($activeDoc->getText(), 'template-bind')) {
            return null;
        }

        $docText = $activeDoc->getText();
        if (Config::isRespectIgnoreTagsEnabled() && \TypePHP\Internal\Util\IgnoreManager::hasIgnoreDocTag($docText)) {
            return null;
        }

        $typeArgsString = DocblockExtractor::extractTemplateBindFromDoc($docText);
        if ($typeArgsString === null) {
            return null;
        }

        $typeArgsString = $this->expandClosureOnlyAliasesInTemplateBind($typeArgsString);
        $node->setAttribute('typephp_template_bind_handled', true);

        $comments = $directComment !== null ? $node->getComments() : [];
        if ($comments !== []) {
            $node->setAttribute('comments', []);
        }

        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments */
        $preAssignments = [];
        $isNullsafe = $node instanceof Node\Expr\NullsafeMethodCall;
        $nullsafeRecvVar = null;

        $origStartLine = $node->getStartLine();
        $origEndLine = $node->getEndLine();

        if ($isNullsafe) {
            $origVarEndLine = $node->var->getEndLine() > 0 ? $node->var->getEndLine() : $origStartLine;
            if ($node->var instanceof Node\Expr\Variable && \is_string($node->var->name)) {
                $nullsafeRecvVar = clone $node->var;
            } else {
                $nullsafeRecvVar = $this->createHoistedTemp($node->var, $preAssignments);
            }

            $node = new Node\Expr\MethodCall(clone $nullsafeRecvVar, $node->name, $node->args, [
                'startLine' => $origVarEndLine,
                'endLine' => $origEndLine,
            ]);
            $node->setAttribute('typephp_template_bind_handled', true);
            self::markMultilineCallIfNeeded($node, $origVarEndLine, $origEndLine, 0);
        }

        if ($node instanceof Node\Expr\MethodCall) {
            if ($this->containsEagerCallLike($node->var)) {
                $node->var = $this->createHoistedTemp($node->var, $preAssignments);
            }
            if ($node->name instanceof Node\Expr && $this->containsEagerCallLike($node->name)) {
                $node->name = $this->createHoistedTemp($node->name, $preAssignments);
            }
        } elseif ($node instanceof Node\Expr\StaticCall) {
            if ($node->class instanceof Node\Expr && $this->containsEagerCallLike($node->class)) {
                $node->class = $this->createHoistedTemp($node->class, $preAssignments);
            }
            if ($node->name instanceof Node\Expr && $this->containsEagerCallLike($node->name)) {
                $node->name = $this->createHoistedTemp($node->name, $preAssignments);
            }
        } elseif ($node instanceof Node\Expr\FuncCall) {
            if ($node->name instanceof Node\Expr && $this->containsEagerCallLike($node->name)) {
                $node->name = $this->createHoistedTemp($node->name, $preAssignments);
            }
        }

        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $argPreAssignments */
        $argPreAssignments = [];
        $lastEagerCallIdx = -1;
        foreach ($node->args as $idx => $arg) {
            if ($arg instanceof Node\Arg && $this->containsEagerCallLike($arg->value)) {
                $lastEagerCallIdx = (int) $idx;
            }
        }

        if ($lastEagerCallIdx >= 0) {
            for ($i = 0; $i <= $lastEagerCallIdx; $i++) {
                $arg = $node->args[$i] ?? null;
                if (! ($arg instanceof Node\Arg)) {
                    continue;
                }

                if (self::isReferenceableArg($arg)) {
                    if (
                        ($arg->value instanceof Node\Expr\PropertyFetch || $arg->value instanceof Node\Expr\ArrayDimFetch)
                        && $this->containsEagerCallLike($arg->value)
                    ) {
                        $arg->value = $this->hoistEagerCallLikeSubExpressions($arg->value, $argPreAssignments);
                    }
                } elseif ($this->containsEagerCallLike($arg->value) || $this->targetHasSideEffects($arg->value)) {
                    $arg->value = $this->createHoistedTemp($arg->value, $argPreAssignments);
                }
            }
        }

        $beginCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'beginPendingTemplateBind',
            [
                new Node\Arg(new Node\Scalar\String_($typeArgsString, ['kind' => Node\Scalar\String_::KIND_DOUBLE_QUOTED])),
                new Node\Arg(new Node\Scalar\MagicConst\File()),
                new Node\Arg(new Node\Scalar\String_($this->currentNamespace)),
                new Node\Arg($this->getCurrentCallerExpr()),
                new Node\Arg($this->getCurrentThisExpr()),
                new Node\Arg($this->buildTemplateBindTargetExpr($node)),
            ]
        );

        $innerCallExpr = $this->wrapInternalStubCall($node) ?? $node;

        $preNewlines = $isNullsafe
            ? self::countPreAssignmentNewlines($argPreAssignments)
            : self::countPreAssignmentNewlines([...$preAssignments, ...$argPreAssignments]);
        if ($preNewlines > 0) {
            self::shiftMultilineStartLine($innerCallExpr, $preNewlines);
        }

        $finishCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'finishPendingTemplateBind',
            [
                new Node\Arg($beginCall),
                new Node\Arg($innerCallExpr),
            ]
        );

        if ($isNullsafe && $nullsafeRecvVar !== null) {
            $inner = $this->wrapWithPreEvaluations($argPreAssignments, $finishCall);
            $wrapped = new Node\Expr\Ternary(
                new Node\Expr\BinaryOp\Identical($nullsafeRecvVar, new Node\Expr\ConstFetch(new Node\Name('null'))),
                new Node\Expr\ConstFetch(new Node\Name('null')),
                $inner
            );
            $wrapped = $this->wrapWithPreEvaluations($preAssignments, $wrapped);
        } else {
            $wrapped = $this->wrapWithPreEvaluations([...$preAssignments, ...$argPreAssignments], $finishCall);
        }

        if ($comments !== []) {
            $wrapped->setAttribute('comments', $comments);
        }

        return $wrapped;
    }

    private function containsEagerCallLike(Node $node): bool
    {
        $visitor = new class () extends NodeVisitorAbstract {
            public bool $found = false;

            public function enterNode(Node $n): ?int
            {
                if ($this->found) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if (
                    $n instanceof Node\Expr\Closure
                    || $n instanceof Node\Expr\ArrowFunction
                    || $n instanceof Node\Stmt\Class_
                ) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($n instanceof Node\Expr\CallLike || $n instanceof Node\Expr\Clone_) {
                    $this->found = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse([$node]);

        return $visitor->found;
    }

    /**
     * @param list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments
     */
    private function hoistEagerCallLikeSubExpressions(Node\Expr $target, array &$preAssignments): Node\Expr
    {
        if ($target instanceof Node\Expr\PropertyFetch) {
            $newVar = $this->containsEagerCallLike($target->var)
                ? $this->createHoistedTemp($target->var, $preAssignments)
                : $target->var;
            $newName = ($target->name instanceof Node\Expr && $this->containsEagerCallLike($target->name))
                ? $this->createHoistedTemp($target->name, $preAssignments)
                : $target->name;

            return new Node\Expr\PropertyFetch($newVar, $newName);
        }

        if ($target instanceof Node\Expr\ArrayDimFetch) {
            $newVar = $this->containsEagerCallLike($target->var)
                ? $this->hoistEagerCallLikeSubExpressions($target->var, $preAssignments)
                : $target->var;
            $newDim = ($target->dim !== null && $this->containsEagerCallLike($target->dim))
                ? $this->createHoistedTemp($target->dim, $preAssignments)
                : $target->dim;

            return new Node\Expr\ArrayDimFetch($newVar, $newDim);
        }

        if ($this->containsEagerCallLike($target)) {
            return $this->createHoistedTemp($target, $preAssignments);
        }

        return $target;
    }

    private function expandClosureOnlyAliasesInTemplateBind(string $typeArgsString): string
    {
        if ($this->closureOnlyAliasStack === []) {
            return $typeArgsString;
        }

        $closureAliases = end($this->closureOnlyAliasStack);
        if ($closureAliases === []) {
            return $typeArgsString;
        }

        try {
            $parsedArgs = DocblockExtractor::parseTemplateBindArgs($typeArgsString);
            if ($parsedArgs === []) {
                return $typeArgsString;
            }

            $parts = [];
            $changed = false;
            foreach ($parsedArgs as $arg) {
                if ($arg === null) {
                    $parts[] = '*';

                    continue;
                }
                $substituted = DocblockParser::substituteAliases($arg, $closureAliases);
                if ($substituted !== $arg && ! self::containsRecursivePlaceholder($substituted)) {
                    $changed = true;
                    $parts[] = preg_replace('/[\r\n]+/', ' ', (string) $substituted) ?? (string) $substituted;
                } else {
                    $parts[] = preg_replace('/[\r\n]+/', ' ', (string) $arg) ?? (string) $arg;
                }
            }

            return $changed ? implode(', ', $parts) : $typeArgsString;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return $typeArgsString;
        }
    }

    private function markWriteContext(Node $node): void
    {
        while ($node instanceof Node\Expr\ArrayDimFetch || $node instanceof Node\Expr\PropertyFetch) {
            $node->setAttribute('typephp_write_context', true);
            $node = $node->var;
        }

        $node->setAttribute('typephp_write_context', true);

        if ($node instanceof Node\Expr\Array_ || $node instanceof Node\Expr\List_) {
            foreach ($node->items as $item) {
                if ($item !== null) {
                    $this->markWriteContext($item->value);
                }
            }
        }
    }

    private function markCallArgStaticPropertyRoot(Node\Expr $expr): void
    {
        $curr = $expr;
        while (
            $curr instanceof Node\Expr\ArrayDimFetch
            || $curr instanceof Node\Expr\PropertyFetch
            || $curr instanceof Node\Expr\NullsafePropertyFetch
        ) {
            $curr = $curr->var;
        }

        if ($curr instanceof Node\Expr\StaticPropertyFetch) {
            $curr->setAttribute('typephp_call_arg_context', true);
        }
    }

    private function markCallArgDimFetch(Node\Expr $expr): void
    {
        $curr = $expr;
        while (
            $curr instanceof Node\Expr\ArrayDimFetch
            || $curr instanceof Node\Expr\PropertyFetch
            || $curr instanceof Node\Expr\NullsafePropertyFetch
        ) {
            if ($curr instanceof Node\Expr\ArrayDimFetch) {
                $curr->setAttribute('typephp_call_arg_dim', true);
            }
            $curr = $curr->var;
        }
    }

    private function markCoalesceLhsDimFetch(Node\Expr $expr): void
    {
        $curr = $expr;
        while (
            $curr instanceof Node\Expr\ArrayDimFetch
            || $curr instanceof Node\Expr\PropertyFetch
            || $curr instanceof Node\Expr\NullsafePropertyFetch
        ) {
            if ($curr instanceof Node\Expr\ArrayDimFetch) {
                $curr->setAttribute('typephp_coalesce_lhs', true);
            }
            $curr = $curr->var;
        }
    }

    private function isKnownByValueOnlyFuncCall(Node\Expr\CallLike $node): bool
    {
        if (! ($node instanceof Node\Expr\FuncCall) || ! ($node->name instanceof Node\Name)) {
            return false;
        }

        $raw = $node->name->toString();
        $lower = strtolower($node->name->getLast());
        if (isset(self::BY_REF_BUILTIN_FUNCTIONS[$lower])) {
            return false;
        }

        $candidate = $node->name->isFullyQualified()
            ? $raw
            : ($this->currentNamespace !== '' && \function_exists($this->currentNamespace . '\\' . $raw)
                ? ($this->currentNamespace . '\\' . $raw)
                : $raw);

        if (! \function_exists($candidate)) {
            return false;
        }

        return ! StubManager::callableHasByRefParam($candidate);
    }

    private function processClassPropertyDefaults(Node\Stmt\Class_ $node): void
    {
        if (! Config::isInlinePropertiesEnabled()) {
            return;
        }

        $defaultProps = [];
        $hasConstructor = false;
        $classTemplates = null;
        $classAliases = $this->classStack !== [] ? (end($this->classStack)['aliases'] ?? []) : [];

        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\ClassMethod && strtolower($stmt->name->toString()) === '__construct') {
                $hasConstructor = true;
            } elseif ($stmt instanceof Node\Stmt\Property && ! $stmt->isStatic()) {
                if (isset($stmt->hooks) && \is_array($stmt->hooks) && $stmt->hooks !== []) {
                    continue;
                }

                $doc = $stmt->getDocComment();
                if ($doc !== null && str_contains($doc->getText(), '@var') && ! str_contains($doc->getText(), '@typephp-ignore')) {
                    $hasNonNullDefault = false;
                    foreach ($stmt->props as $p) {
                        $isExplicitNull = $p->default instanceof Node\Expr\ConstFetch && strtolower($p->default->name->toString()) === 'null';
                        if ($p->default !== null && ! $isExplicitNull) {
                            $hasNonNullDefault = true;

                            break;
                        }
                    }

                    if (! $hasNonNullDefault) {
                        continue;
                    }

                    $classTemplates ??= $this->resolveClassTemplatesForDefaults($node);

                    $propTypeNode = null;
                    $varTag = DocblockExtractor::extractVarTagFromDoc($doc->getText());
                    if ($varTag !== null) {
                        try {
                            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
                            $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($varTag[0])));
                            $propTypeNode = $typeParser->parse($tokens);
                            if ($classAliases !== []) {
                                $propTypeNode = DocblockParser::substituteAliases($propTypeNode, $classAliases);
                            }

                            if ($classTemplates !== [] && DocblockParser::typeReferencesTemplate($propTypeNode, $classTemplates)) {
                                continue;
                            }
                        } catch (\Throwable $e) {
                            DebugLog::swallowed($e); // @codeCoverageIgnore
                        }
                    }

                    foreach ($stmt->props as $p) {
                        $isExplicitNull = $p->default instanceof Node\Expr\ConstFetch && strtolower($p->default->name->toString()) === 'null';
                        if ($p->default !== null && ! $isExplicitNull) {
                            if ($propTypeNode !== null && StaticTypeEvaluator::satisfies($p->default, $propTypeNode, $this->currentFile, [], $this->currentNamespace)) {
                                continue;
                            }

                            $defaultProps[] = [
                                'name' => $p->name->toString(),
                                'line' => $p->getStartLine(),
                                'isPrivate' => $stmt->isPrivate(),
                            ];
                        }
                    }
                }
            }
        }

        if ($defaultProps === []) {
            return;
        }

        if (! $hasConstructor) {
            if ($node->extends !== null || $node->isAbstract()) {
                return;
            }

            $ctorStmts = [];

            foreach ($defaultProps as $dp) {
                $checkCall = NodeBuilder::createPropertyCheckCall(
                    new Node\Expr\PropertyFetch(new Node\Expr\Variable('this'), $dp['name']),
                    new Node\Expr\Variable('this'),
                    $dp['name'],
                    $dp['isPrivate'] ? new Node\Scalar\MagicConst\Class_() : null
                );
                $stmt = new Node\Stmt\Expression(NodeBuilder::createTernaryThrowExpr($checkCall, $dp['line']));
                $stmt->setAttribute('typephp_injected', true);
                $ctorStmts[] = $stmt;
            }

            $ctor = new Node\Stmt\ClassMethod('__construct', [
                'flags' => Node\Stmt\Class_::MODIFIER_PUBLIC,
                'params' => [],
                'stmts' => $ctorStmts,
            ]);
            $ctor->setAttribute('typephp_injected', true);
            $node->stmts[] = $ctor;
        } else {
            foreach ($node->stmts as $stmt) {
                if ($stmt instanceof Node\Stmt\ClassMethod && strtolower($stmt->name->toString()) === '__construct') {
                    $injected = [];
                    foreach ($defaultProps as $dp) {
                        $checkCall = NodeBuilder::createPropertyCheckCall(
                            new Node\Expr\PropertyFetch(new Node\Expr\Variable('this'), $dp['name']),
                            new Node\Expr\Variable('this'),
                            $dp['name'],
                            $dp['isPrivate'] ? new Node\Scalar\MagicConst\Class_() : null
                        );
                        $checkStmt = new Node\Stmt\Expression(NodeBuilder::createTernaryThrowExpr($checkCall, $dp['line']));
                        $checkStmt->setAttribute('typephp_injected', true);
                        $injected[] = $checkStmt;
                    }
                    $stmt->stmts = [...$injected, ...($stmt->stmts ?? [])];

                    break;
                }
            }
        }
    }

    /**
     * @return array<string, TemplateTagValueNode>
     */
    private function resolveClassTemplatesForDefaults(Node\Stmt\Class_ $node): array
    {
        $classTemplates = [];
        $nodeDoc = $node->getDocComment();
        if ($nodeDoc !== null && (str_contains($nodeDoc->getText(), '@template') || str_contains($nodeDoc->getText(), '@phpstan-template') || str_contains($nodeDoc->getText(), '@psalm-template'))) {
            try {
                $phpDocNode = DocblockExtractor::parseDocString($nodeDoc->getText());
                $classTemplates = DocblockExtractor::extractTemplates($phpDocNode);
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        if ($node->name !== null) {
            $className = $this->resolveQualifiedName($node->name);
            if ($className !== null && class_exists($className, false)) {
                try {
                    $loadedTemplates = DocblockParser::parseClassTemplates($className);
                    $classTemplates = [...$classTemplates, ...$loadedTemplates];
                } catch (\Throwable $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                }
            }
        }

        if ($node->extends !== null) {
            $parentClass = $this->resolveClassNameFromNode($node->extends) ?? $node->extends->toString();

            if (class_exists($parentClass, false) || StubManager::hasClassStub($parentClass)) {
                try {
                    $parentTemplates = DocblockParser::parseClassTemplates($parentClass);
                    $classTemplates = [...$classTemplates, ...$parentTemplates];
                } catch (\Throwable $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                }
            } else {
                $parentFile = self::findClassFileWithoutAutoload($parentClass, $this->currentFile, $this->currentNamespace);
                if ($parentFile !== null) {
                    CacheManager::recordDependency($parentFile);
                    $parentSource = self::readFileSourceSafely($parentFile);
                    if ($parentSource !== false && str_contains($parentSource, 'template')) {
                        try {
                            $parentStmts = StreamWrapper::getParser()->parse($parentSource);
                            if ($parentStmts !== null) {
                                $parentDoc = self::findClassDocInStmts($parentStmts, $parentClass);
                                if ($parentDoc !== null) {
                                    $phpDocNode = DocblockExtractor::parseDocString($parentDoc);
                                    $classTemplates = [...$classTemplates, ...DocblockExtractor::extractTemplates($phpDocNode)];
                                }
                            }
                        } catch (\Throwable $e) {
                            DebugLog::swallowed($e); // @codeCoverageIgnore
                        }
                    }
                }
            }
        }

        return $classTemplates;
    }

    private function trackDeclarationEntry(Node $node): void
    {
        if ($node instanceof Node\PropertyHook) {
            $hookProp = $node->getAttribute('typephp_hook_property');
            $this->activePropertyHookStack[] = \is_string($hookProp) ? $hookProp : null;
        } elseif (
            $node instanceof Node\Stmt\Class_
            || $node instanceof Node\Stmt\Interface_
            || $node instanceof Node\Stmt\Trait_
            || $node instanceof Node\Stmt\Enum_
            || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Stmt\Function_
            || $node instanceof Node\Expr\Closure
            || $node instanceof Node\Expr\ArrowFunction
        ) {
            $this->activePropertyHookStack[] = null;
        }

        if ($node instanceof Node\Stmt\Namespace_) {
            $this->currentNamespace = $node->name !== null ? $node->name->toString() : '';
        } elseif (
            $node instanceof Node\Stmt\Class_
            || $node instanceof Node\Stmt\Interface_
            || $node instanceof Node\Stmt\Trait_
            || $node instanceof Node\Stmt\Enum_
        ) {
            $this->enterClassLike($node);
            $this->hoistedPropContractsStack[] = ['' => ''];
            $this->immutableParamNamesStack[] = [];
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            $methodName = $node->name->toString();
            $this->methodStack[] = ['name' => $methodName, 'isStatic' => $node->isStatic()];
            $this->thisAvailableStack[] = ! $node->isStatic();
            $className = $this->classStack !== [] ? (end($this->classStack)['name'] ?? null) : null;
            $initialVisited = $className !== null ? ['method:' . strtolower($className . '::' . $methodName) => true] : [];
            $this->pushCallableAliasScope($node->getDocComment(), $initialVisited);
            $this->hoistedPropContractsStack[] = ['' => ''];
            $this->immutableParamNamesStack[] = self::computeImmutableParamNames($node);
        } elseif ($node instanceof Node\Stmt\Function_) {
            $fnName = $this->resolveQualifiedName($node->name) ?? '';
            $this->functionStack[] = $fnName;
            $this->thisAvailableStack[] = false;
            $initialVisited = $fnName !== '' ? ['fn:' . strtolower($fnName) => true] : [];
            $this->pushCallableAliasScope($node->getDocComment(), $initialVisited);
            $this->hoistedPropContractsStack[] = ['' => ''];
            $this->immutableParamNamesStack[] = self::computeImmutableParamNames($node);
        } elseif ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            $this->thisAvailableStack[] = ! $node->static;
            $closureDoc = $node->getDocComment();
            if ($closureDoc === null) {
                $attrDoc = $node->getAttribute('typephp_closure_doc');
                if ($attrDoc instanceof \PhpParser\Comment\Doc) {
                    $closureDoc = $attrDoc;
                }
            }
            $beforeAliases = $this->getActiveAliases();
            $this->pushCallableAliasScope($closureDoc);
            $afterAliases = $this->getActiveAliases();
            $parentClosureOnly = $this->closureOnlyAliasStack !== [] ? end($this->closureOnlyAliasStack) : [];
            $addedByClosure = $parentClosureOnly;
            foreach ($afterAliases as $aName => $aEntry) {
                if (! isset($beforeAliases[$aName]) || $beforeAliases[$aName] !== $aEntry) {
                    $addedByClosure[$aName] = $aEntry;
                }
            }
            $this->closureOnlyAliasStack[] = $addedByClosure;
            $this->hoistedPropContractsStack[] = ['' => ''];
            $this->immutableParamNamesStack[] = [];
        }
    }

    /**
     * @return array<string, true>
     */
    private static function computeImmutableParamNames(Node\Stmt\ClassMethod|Node\Stmt\Function_ $node): array
    {
        if (
            $node->stmts === null
            || $node->stmts === []
            || $node->params === []
            || ! Config::isEliminateStaticallyProvenChecksEnabled()
            || ! Config::isInlinePropertiesEnabled()
        ) {
            return [];
        }

        $candidates = [];
        foreach ($node->params as $p) {
            if (! $p->byRef && ! $p->variadic && $p->var instanceof Node\Expr\Variable && \is_string($p->var->name)) {
                $candidates[$p->var->name] = true;
            }
        }

        if ($candidates === []) {
            return [];
        }

        return FunctionContractInjector::findUnmutatedVariables($node->stmts, $candidates);
    }

    private function trackDeclarationExit(Node $node): void
    {
        if (
            $node instanceof Node\PropertyHook
            || $node instanceof Node\Stmt\Class_
            || $node instanceof Node\Stmt\Interface_
            || $node instanceof Node\Stmt\Trait_
            || $node instanceof Node\Stmt\Enum_
            || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Stmt\Function_
            || $node instanceof Node\Expr\Closure
            || $node instanceof Node\Expr\ArrowFunction
        ) {
            array_pop($this->activePropertyHookStack);
        }

        if ($node instanceof Node\Stmt\Namespace_) {
            $this->currentNamespace = '';
        } elseif (
            $node instanceof Node\Stmt\Class_
            || $node instanceof Node\Stmt\Interface_
            || $node instanceof Node\Stmt\Trait_
            || $node instanceof Node\Stmt\Enum_
        ) {
            array_pop($this->classStack);
            array_pop($this->hoistedPropContractsStack);
            array_pop($this->immutableParamNamesStack);
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            array_pop($this->methodStack);
            array_pop($this->thisAvailableStack);
            array_pop($this->callableAliasStack);
            array_pop($this->hoistedPropContractsStack);
            array_pop($this->immutableParamNamesStack);
        } elseif ($node instanceof Node\Stmt\Function_) {
            array_pop($this->functionStack);
            array_pop($this->thisAvailableStack);
            array_pop($this->callableAliasStack);
            array_pop($this->hoistedPropContractsStack);
            array_pop($this->immutableParamNamesStack);
        } elseif ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            array_pop($this->thisAvailableStack);
            array_pop($this->callableAliasStack);
            array_pop($this->closureOnlyAliasStack);
            array_pop($this->hoistedPropContractsStack);
            array_pop($this->immutableParamNamesStack);
        }
    }

    /**
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    private function getActiveAliases(): array
    {
        if ($this->callableAliasStack !== []) {
            return end($this->callableAliasStack);
        }

        if ($this->classStack !== []) {
            return end($this->classStack)['aliases'] ?? [];
        }

        return [];
    }

    /**
     * @param array<string, true> $initialVisited
     */
    private function pushCallableAliasScope(?\PhpParser\Comment\Doc $doc, array $initialVisited = []): void
    {
        $baseAliases = $this->getActiveAliases();
        if ($doc === null || (! str_contains($doc->getText(), '-type') && ! str_contains($doc->getText(), 'import-type'))) {
            $this->callableAliasStack[] = $baseAliases;

            return;
        }

        try {
            $phpDocNode = DocblockExtractor::parseDocString($doc->getText());
            $this->callableAliasStack[] = FunctionContractInjector::mergeDocblockAliases(
                $phpDocNode,
                $baseAliases,
                $this->currentFile,
                $this->currentNamespace,
                $this->localClassAliases,
                $this->localFunctionDocs,
                $this->localMethodDocs,
                $initialVisited
            );
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            $this->callableAliasStack[] = $baseAliases;
        }
    }

    private function enterClassLike(Node\Stmt\Class_|Node\Stmt\Interface_|Node\Stmt\Trait_|Node\Stmt\Enum_ $node): void
    {
        $typeName = $this->resolveQualifiedName($node->name);
        $shortName = $node->name !== null ? $node->name->toString() : null;
        $hasInheritance = true;
        $hasRealInheritance = false;
        $hasExtends = false;
        $hasTraits = false;
        $hasPropertyWithDoc = false;
        $isReadonly = false;
        $isFinal = false;
        $isTrait = $node instanceof Node\Stmt\Trait_;

        $doc = $node->getDocComment();
        if ($doc === null && $typeName !== null && StubManager::hasClassStub($typeName)) {
            $stubDocText = StubManager::getClassDoc($typeName);
            if ($stubDocText !== null) {
                $doc = new \PhpParser\Comment\Doc($stubDocText);
            }
        }

        $templates = [];
        if ($doc !== null && (
            str_contains($doc->getText(), '@template')
            || str_contains($doc->getText(), '@phpstan-template')
            || str_contains($doc->getText(), '@psalm-template')
        )) {
            try {
                $phpDocNode = DocblockExtractor::parseDocString($doc->getText());
                $templates = DocblockExtractor::extractTemplates($phpDocNode);
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }
        $hasTemplates = $templates !== [];

        if ($hasTemplates) {
            $templateNames = array_keys($templates);
            if ($typeName !== null) {
                $this->localClassTemplates[$typeName] = $templateNames;
            }
            if ($shortName !== null) {
                $this->localClassTemplates[$shortName] = $templateNames;
            }
        }

        $hasClassDoc = false;
        if (($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Enum_) && $doc !== null) {
            $docText = $doc->getText();
            $hasClassDoc = $hasTemplates
                || str_contains($docText, '@phpstan-')
                || str_contains($docText, '@psalm-')
                || str_contains($docText, '@method')
                || str_contains($docText, '@property');
        }

        if ($node instanceof Node\Stmt\Class_) {
            $hasExtends = $node->extends !== null;
            $hasImplements = $node->implements !== [];
            $hasTraits = false;
            $isReadonly = ($node->flags & Node\Stmt\Class_::MODIFIER_READONLY) !== 0;
            $isFinal = ($node->flags & Node\Stmt\Class_::MODIFIER_FINAL) !== 0;

            foreach ($node->stmts as $stmt) {
                if ($stmt instanceof Node\Stmt\TraitUse) {
                    $hasTraits = true;
                } elseif ($stmt instanceof Node\Stmt\Property && $stmt->getDocComment() !== null) {
                    $hasPropertyWithDoc = true;
                } elseif ($stmt instanceof Node\Stmt\ClassMethod && strtolower($stmt->name->toString()) === '__construct') {
                    $ctorDoc = $stmt->getDocComment();
                    $hasParamInCtor = $ctorDoc !== null && str_contains($ctorDoc->getText(), '@param');
                    foreach ($stmt->params as $param) {
                        if ($param->isPromoted() && ($param->getDocComment() !== null || $hasParamInCtor)) {
                            $hasPropertyWithDoc = true;

                            break;
                        }
                    }
                }
            }

            $hasRealInheritance = $hasExtends || $hasImplements || $hasTraits;
            $hasInheritance = $hasRealInheritance || $hasClassDoc;
        } elseif ($node instanceof Node\Stmt\Enum_) {
            foreach ($node->stmts as $stmt) {
                if ($stmt instanceof Node\Stmt\TraitUse) {
                    $hasTraits = true;

                    break;
                }
            }

            $hasRealInheritance = $node->implements !== [] || $hasTraits;
            $hasInheritance = $hasRealInheritance || $hasClassDoc;
        } elseif ($node instanceof Node\Stmt\Trait_) {
            $hasRealInheritance = true;
            $hasInheritance = true;
        }

        $declaredPropsWithoutDoc = [];
        $declaredPrivatePropsWithoutDoc = [];
        /** @var array<string, true> $declaredPrivateProps */
        $declaredPrivateProps = [];

        if ($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Trait_) {
            foreach ($node->stmts as $stmt) {
                if ($stmt instanceof Node\Stmt\Property) {
                    if ($stmt->isPrivate()) {
                        foreach ($stmt->props as $p) {
                            $declaredPrivateProps[$p->name->toString()] = true;
                        }
                    }
                    $pDoc = $stmt->getDocComment();
                    if ($pDoc !== null && str_contains($pDoc->getText(), '@var')) {
                        $varTag = DocblockExtractor::extractVarTagFromDoc($pDoc->getText());
                        if ($varTag !== null && $typeName !== null) {
                            foreach ($stmt->props as $p) {
                                $propName = $p->name->toString();
                                $this->localClassPropertyTypes[$typeName][$propName] = $varTag[0];
                                if ($shortName !== null) {
                                    $this->localClassPropertyTypes[$shortName][$propName] = $varTag[0];
                                }
                            }
                        }
                    } elseif (! $stmt->isStatic()) {
                        foreach ($stmt->props as $p) {
                            $propName = $p->name->toString();
                            if ($typeName === null || ! StubManager::hasPropertyStub($typeName, $propName)) {
                                $declaredPropsWithoutDoc[$propName] = true;
                                if ($stmt->isPrivate()) {
                                    $declaredPrivatePropsWithoutDoc[$propName] = true;
                                }
                            }
                        }
                    }
                } elseif ($stmt instanceof Node\Stmt\ClassMethod && strtolower($stmt->name->toString()) === '__construct') {
                    $methodDoc = $stmt->getDocComment();
                    $methodParamTags = null;
                    if ($methodDoc !== null && str_contains($methodDoc->getText(), '@param')) {
                        try {
                            $methodPhpDoc = DocblockExtractor::parseDocString($methodDoc->getText());
                            $methodParamTags = DocblockExtractor::getParamTags($methodPhpDoc);
                        } catch (\Throwable $e) {
                            DebugLog::swallowed($e); // @codeCoverageIgnore
                        }
                    }

                    foreach ($stmt->params as $p) {
                        if ($p->isPromoted() && $p->var instanceof Node\Expr\Variable && \is_string($p->var->name)) {
                            $paramName = $p->var->name;
                            if (($p->flags & Node\Stmt\Class_::MODIFIER_PRIVATE) !== 0) {
                                $declaredPrivateProps[$paramName] = true;
                            }
                            $pType = null;
                            $paramDoc = $p->getDocComment();
                            if ($paramDoc !== null) {
                                $pType = DocblockExtractor::extractTypeFromPropertyDoc($paramDoc->getText(), $paramName);
                            }
                            if ($pType === null && $methodParamTags !== null && isset($methodParamTags[$paramName])) {
                                $pType = $methodParamTags[$paramName]->type;
                            }
                            if ($pType !== null && $typeName !== null) {
                                $this->localClassPropertyTypes[$typeName][$paramName] = (string) $pType;
                                if ($shortName !== null) {
                                    $this->localClassPropertyTypes[$shortName][$paramName] = (string) $pType;
                                }
                            } elseif ($pType === null && ($typeName === null || ! StubManager::hasPropertyStub($typeName, $paramName))) {
                                $declaredPropsWithoutDoc[$paramName] = true;
                                if (($p->flags & Node\Stmt\Class_::MODIFIER_PRIVATE) !== 0) {
                                    $declaredPrivatePropsWithoutDoc[$paramName] = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        $hasMagicPropertyDoc = $doc !== null && str_contains($doc->getText(), '@property');
        $classAliases = $this->extractClassLikeAliases($node, $doc, $typeName);

        $this->classStack[] = [
            'name' => $typeName,
            'isAnonymous' => ($node instanceof Node\Stmt\Class_ && $node->name === null),
            'hasInheritance' => $hasInheritance,
            'hasRealInheritance' => $hasRealInheritance,
            'hasPropertyWithDoc' => $hasPropertyWithDoc,
            'isReadonly' => $isReadonly,
            'isFinal' => $isFinal,
            'hasTemplates' => $hasTemplates,
            'isTrait' => $isTrait,
            'hasTraits' => $hasTraits,
            'privateProps' => $declaredPrivateProps,
            'aliases' => $classAliases,
            'templates' => $templates,
            'unannotatedProps' => (! $hasRealInheritance && ! $isTrait && ! $hasMagicPropertyDoc) ? $declaredPropsWithoutDoc : [],
            'unannotatedPrivateProps' => (! $isTrait && ! $hasExtends && ! $hasTraits && ! $hasMagicPropertyDoc) ? $declaredPrivatePropsWithoutDoc : [],
            'unannotatedFinalProps' => (! $isTrait && $isFinal && ! $hasRealInheritance && ! $hasMagicPropertyDoc) ? $declaredPropsWithoutDoc : [],
        ];
    }

    /**
     * Extracts class-level and inherited @phpstan-type / @psalm-type / @phpstan-import-type aliases at AST transform time
     * without invoking PHP's autoloader/compiler.
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    private function extractClassLikeAliases(
        Node\Stmt\Class_|Node\Stmt\Interface_|Node\Stmt\Trait_|Node\Stmt\Enum_ $node,
        ?\PhpParser\Comment\Doc $doc,
        ?string $typeName
    ): array {
        /** @var array<string, TypeNode|GenericTypeAlias> $aliases */
        $aliases = ($node instanceof Node\Stmt\Class_ && $node->name === null)
            ? $this->getActiveAliases()
            : [];
        $visited = $typeName !== null ? [$typeName => true] : [];

        if ($doc !== null && (str_contains($doc->getText(), '-type') || str_contains($doc->getText(), 'import-type'))) {
            try {
                $phpDocNode = DocblockExtractor::parseDocString($doc->getText());
                $this->collectAliasesFromPhpDocInFile($phpDocNode, $aliases, $this->currentFile, $this->currentNamespace, $visited);
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        /** @var list<Node\Name> $parentNodes */
        $parentNodes = [];
        if ($node instanceof Node\Stmt\Class_) {
            if ($node->extends !== null) {
                $parentNodes[] = $node->extends;
            }
            foreach ($node->implements as $iface) {
                $parentNodes[] = $iface;
            }
        } elseif ($node instanceof Node\Stmt\Interface_) {
            foreach ($node->extends as $iface) {
                $parentNodes[] = $iface;
            }
        } elseif ($node instanceof Node\Stmt\Enum_) {
            foreach ($node->implements as $iface) {
                $parentNodes[] = $iface;
            }
        }

        if ($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Trait_ || $node instanceof Node\Stmt\Enum_) {
            foreach ($node->stmts as $stmt) {
                if ($stmt instanceof Node\Stmt\TraitUse) {
                    foreach ($stmt->traits as $traitName) {
                        $parentNodes[] = $traitName;
                    }
                }
            }
        }

        foreach ($parentNodes as $parentNode) {
            $parentFqcn = $this->resolveClassNameFromNode($parentNode) ?? $parentNode->toString();
            $parentAliases = self::resolveClassAliasesNoAutoload($parentFqcn, $this->localClassAliases, $visited, $this->currentFile, $this->currentNamespace);

            foreach ($parentAliases as $aName => $aType) {
                if (! isset($aliases[$aName])) {
                    $aliases[$aName] = $aType;
                }
            }
        }

        $aliases = self::finalizeAstAliases($aliases);

        if ($typeName !== null && $aliases !== []) {
            $this->localClassAliases[$typeName] = $aliases;
        }

        return $aliases;
    }

    /**
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, true> $visited
     */
    private function collectAliasesFromPhpDocInFile(
        PhpDocNode $phpDocNode,
        array &$aliases,
        string $filePath,
        string $namespace,
        array $visited
    ): void {
        foreach ($phpDocNode->getTagsByName('@psalm-type') as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode && ! ($tag->value->type instanceof InvalidTypeNode)) {
                $aliases[$tag->value->alias] = DocblockExtractor::buildAliasEntry($tag->value);
            }
        }

        foreach ($phpDocNode->getTagsByName('@phpstan-type') as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode && ! ($tag->value->type instanceof InvalidTypeNode)) {
                $aliases[$tag->value->alias] = DocblockExtractor::buildAliasEntry($tag->value);
            }
        }

        $importTags = [
            ...$phpDocNode->getTagsByName('@psalm-import-type'),
            ...$phpDocNode->getTagsByName('@phpstan-import-type'),
        ];

        $localDefined = [];
        foreach ($phpDocNode->getTagsByName('@psalm-type') as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode) {
                $localDefined[$tag->value->alias] = true;
            }
        }
        foreach ($phpDocNode->getTagsByName('@phpstan-type') as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode) {
                $localDefined[$tag->value->alias] = true;
            }
        }

        foreach ($importTags as $tag) {
            if ($tag->value instanceof TypeAliasImportTagValueNode) {
                $importTag = $tag->value;
                $localName = $importTag->importedAs ?? $importTag->importedAlias;
                if (isset($localDefined[$localName])) {
                    continue;
                }

                $sourceAliases = $this->resolveAstImportTargetAliases((string) $importTag->importedFrom, $visited);
                if (isset($sourceAliases[$importTag->importedAlias])) {
                    $aliases[$localName] = $sourceAliases[$importTag->importedAlias];
                }
            }
        }
    }

    /**
     * @param array<string, true> $visited
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    private function resolveAstImportTargetAliases(string $rawFrom, array $visited = []): array
    {
        if (str_starts_with($rawFrom, DocblockNormalizer::FUNCTION_IMPORT_PREFIX)) {
            $fnTarget = substr($rawFrom, \strlen(DocblockNormalizer::FUNCTION_IMPORT_PREFIX));
            $resolvedFn = $this->currentFile !== ''
                ? SpecialTypeResolver::resolveFunctionNameForFile($fnTarget, $this->currentFile, $this->currentNamespace)
                : ($this->currentNamespace !== '' && ! str_starts_with($fnTarget, '\\') ? $this->currentNamespace . '\\' . $fnTarget : ltrim($fnTarget, '\\'));

            return self::resolveFunctionAliasesNoAutoload(
                $resolvedFn,
                $this->localFunctionDocs,
                $visited,
                $this->currentFile,
                $this->currentNamespace
            );
        }

        if (str_contains($rawFrom, DocblockNormalizer::METHOD_IMPORT_SEPARATOR)) {
            [$classPart, $methodName] = explode(DocblockNormalizer::METHOD_IMPORT_SEPARATOR, $rawFrom, 2);
            $sourceFqcn = $this->resolveClassNameFromNode(new Node\Name($classPart)) ?? $classPart;

            return self::resolveMethodAliasesNoAutoload(
                $sourceFqcn,
                $methodName,
                $this->localClassAliases,
                $this->localMethodDocs,
                $visited,
                $this->currentFile,
                $this->currentNamespace
            );
        }

        $sourceFqcn = $this->resolveClassNameFromNode(new Node\Name($rawFrom)) ?? $rawFrom;

        return self::resolveClassAliasesNoAutoload($sourceFqcn, $this->localClassAliases, $visited, $this->currentFile, $this->currentNamespace);
    }

    /**
     * @param array<string, int> $deps
     */
    private static function isAstDepMapValid(array $deps): bool
    {
        $checkMtime = Config::isCacheCheckMtimeEnabled();
        foreach ($deps as $depFile => $recordedMtime) {
            if ($checkMtime) {
                clearstatcache(true, $depFile);
                $mt = @filemtime($depFile);
                if ($mt === false || $mt !== $recordedMtime) {
                    return false;
                }
            }
            CacheManager::recordDependency($depFile);
        }

        return true;
    }

    private static function isAstClassAliasCacheValid(string $fqcn): bool
    {
        if (! isset(self::$astAliasCacheDeps[$fqcn])) {
            return true;
        }

        return self::isAstDepMapValid(self::$astAliasCacheDeps[$fqcn]);
    }

    /**
     * Resolves function-level aliases without triggering PHP autoloading,
     * recording cross-file dependencies for cache invalidation.
     *
     * @param array<string, array{doc: string, ns: string}> $localFunctionDocs
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    public static function resolveFunctionAliasesNoAutoload(
        string $fqfn,
        array $localFunctionDocs = [],
        array $visited = [],
        string $currentFile = '',
        ?string $currentNamespace = null,
        array &$deps = []
    ): array {
        $fqfn = ltrim($fqfn, '\\');
        if ($fqfn === '' || isset($visited['fn:' . strtolower($fqfn)])) {
            return [];
        }

        if (isset($localFunctionDocs[$fqfn])) {
            $visited['fn:' . strtolower($fqfn)] = true;

            try {
                $phpDocNode = DocblockExtractor::parseDocString($localFunctionDocs[$fqfn]['doc']);

                return FunctionContractInjector::mergeDocblockAliases(
                    $phpDocNode,
                    [],
                    $currentFile,
                    $localFunctionDocs[$fqfn]['ns'],
                    [],
                    $localFunctionDocs,
                    [],
                    $visited
                );
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore

                return [];
            }
        }

        if (isset(self::$astFunctionAliasesCache[$fqfn])) {
            $cachedDeps = self::$astFunctionAliasCacheDeps[$fqfn] ?? [];
            if (self::isAstDepMapValid($cachedDeps)) {
                foreach ($cachedDeps as $depFile => $depMtime) {
                    $deps[$depFile] = $depMtime;
                }

                return self::$astFunctionAliasesCache[$fqfn];
            }
            unset(self::$astFunctionAliasesCache[$fqfn], self::$astFunctionAliasCacheDeps[$fqfn]);
        }

        $visited['fn:' . strtolower($fqfn)] = true;
        $fnDeps = [];

        if (StubManager::hasFunctionStub($fqfn)) {
            $stubDoc = StubManager::getFunctionDoc($fqfn);
            if ($stubDoc !== null && (str_contains($stubDoc, '-type') || str_contains($stubDoc, 'import-type'))) {
                try {
                    $phpDocNode = DocblockExtractor::parseDocString($stubDoc);
                    $aliases = [];
                    self::collectRawAliasesFromAstDoc($phpDocNode, $aliases, '', '', [], [], $visited, $fnDeps);
                    $aliases = self::finalizeAstAliases($aliases);
                    self::$astFunctionAliasCacheDeps[$fqfn] = $fnDeps;
                    foreach ($fnDeps as $depFile => $depMtime) {
                        $deps[$depFile] = $depMtime;
                    }

                    return self::$astFunctionAliasesCache[$fqfn] = $aliases;
                } catch (\Throwable $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                }
            }

            self::$astFunctionAliasCacheDeps[$fqfn] = [];

            return self::$astFunctionAliasesCache[$fqfn] = [];
        }

        if (\function_exists($fqfn)) {
            try {
                $refFunc = new \ReflectionFunction($fqfn);
                $refFile = $refFunc->getFileName();

                if ($refFile !== false && is_file($refFile)) {
                    CacheManager::recordDependency($refFile);
                    $mt = @filemtime($refFile);
                    if ($mt !== false) {
                        $fnDeps[$refFile] = $mt;
                    }

                    $source = self::readFileSourceSafely($refFile);
                    if ($source !== false && (str_contains($source, '-type') || str_contains($source, 'import-type'))) {
                        $stmts = StreamWrapper::getParser()->parse($source);
                        if ($stmts !== null) {
                            $aliases = self::extractTargetFunctionAliasesFromStmts($stmts, $fqfn, $refFile, $visited, $fnDeps);
                            self::$astFunctionAliasCacheDeps[$fqfn] = $fnDeps;
                            foreach ($fnDeps as $depFile => $depMtime) {
                                $deps[$depFile] = $depMtime;
                            }

                            return self::$astFunctionAliasesCache[$fqfn] = $aliases;
                        }
                    }

                    self::$astFunctionAliasCacheDeps[$fqfn] = $fnDeps;
                    foreach ($fnDeps as $depFile => $depMtime) {
                        $deps[$depFile] = $depMtime;
                    }

                    return self::$astFunctionAliasesCache[$fqfn] = [];
                }

                return self::$astFunctionAliasesCache[$fqfn] = DocblockParser::parse($fqfn)['aliases'];
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        return [];
    }

    /**
     * Resolves method-level aliases without triggering PHP autoloading,
     * reading unloaded class files via AST and recording cross-file dependencies.
     *
     * @param array<string, array<string, TypeNode|GenericTypeAlias>> $localClassAliases
     * @param array<string, array<string, array{doc: string, ns: string}>> $localMethodDocs
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    public static function resolveMethodAliasesNoAutoload(
        string $fqcn,
        string $methodName,
        array $localClassAliases = [],
        array $localMethodDocs = [],
        array $visited = [],
        string $currentFile = '',
        ?string $currentNamespace = null,
        array &$deps = []
    ): array {
        $fqcn = ltrim($fqcn, '\\');
        $key = $fqcn . '::' . $methodName;
        if ($fqcn === '' || $methodName === '' || isset($visited['method:' . strtolower($key)])) {
            return [];
        }

        if (isset($localMethodDocs[$fqcn][$methodName])) {
            $visited['method:' . strtolower($key)] = true;
            $baseClassAliases = self::resolveClassAliasesNoAutoload($fqcn, $localClassAliases, $visited, $currentFile, $currentNamespace);

            try {
                $phpDocNode = DocblockExtractor::parseDocString($localMethodDocs[$fqcn][$methodName]['doc']);

                return FunctionContractInjector::mergeDocblockAliases(
                    $phpDocNode,
                    $baseClassAliases,
                    $currentFile,
                    $localMethodDocs[$fqcn][$methodName]['ns'],
                    $localClassAliases,
                    [],
                    $localMethodDocs,
                    $visited
                );
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore

                return $baseClassAliases;
            }
        }

        if (isset(self::$astMethodAliasesCache[$key])) {
            $cachedDeps = self::$astMethodAliasCacheDeps[$key] ?? [];
            if (self::isAstDepMapValid($cachedDeps)) {
                foreach ($cachedDeps as $depFile => $depMtime) {
                    $deps[$depFile] = $depMtime;
                }

                return self::$astMethodAliasesCache[$key];
            }
            unset(self::$astMethodAliasesCache[$key], self::$astMethodAliasCacheDeps[$key]);
        }

        $visited['method:' . strtolower($key)] = true;
        $methodDeps = [];

        $baseClassAliases = self::resolveClassAliasesNoAutoload($fqcn, $localClassAliases, $visited, $currentFile, $currentNamespace);
        foreach (self::$astAliasCacheDeps[$fqcn] ?? [] as $depFile => $depMtime) {
            $methodDeps[$depFile] = $depMtime;
        }

        $stubDoc = StubManager::getMethodDoc($fqcn, $methodName);
        if ($stubDoc !== null) {
            $aliases = $baseClassAliases;
            if (str_contains($stubDoc, '-type') || str_contains($stubDoc, 'import-type')) {
                try {
                    $phpDocNode = DocblockExtractor::parseDocString($stubDoc);
                    self::collectRawAliasesFromAstDoc($phpDocNode, $aliases, '', '', [], $localClassAliases, $visited, $methodDeps);
                    $aliases = self::finalizeAstAliases($aliases);
                } catch (\Throwable $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                }
            }
            self::$astMethodAliasCacheDeps[$key] = $methodDeps;
            foreach ($methodDeps as $depFile => $depMtime) {
                $deps[$depFile] = $depMtime;
            }

            return self::$astMethodAliasesCache[$key] = $aliases;
        }

        $filePath = null;
        if (
            class_exists($fqcn, false)
            || interface_exists($fqcn, false)
            || trait_exists($fqcn, false)
            || enum_exists($fqcn, false)
        ) {
            try {
                /** @var class-string<object> $fqcn */
                $refClass = new \ReflectionClass($fqcn);
                $refFile = $refClass->getFileName();
                if ($refFile !== false && is_file($refFile)) {
                    $filePath = $refFile;
                } else {
                    $aliases = DocblockParser::parse($key)['aliases'];
                    self::$astMethodAliasCacheDeps[$key] = $methodDeps;
                    foreach ($methodDeps as $depFile => $depMtime) {
                        $deps[$depFile] = $depMtime;
                    }

                    return self::$astMethodAliasesCache[$key] = $aliases;
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        if ($filePath === null) {
            $filePath = self::findClassFileWithoutAutoload($fqcn, $currentFile, $currentNamespace);
            if ($filePath === null && $currentFile !== '' && is_file($currentFile)) {
                $shortName = ($pos = strrpos($fqcn, '\\')) !== false ? substr($fqcn, $pos + 1) : $fqcn;
                $currentSource = self::readFileSourceSafely($currentFile);
                if ($currentSource !== false && str_contains($currentSource, $shortName)) {
                    $filePath = $currentFile;
                }
            }
        }

        if ($filePath === null) {
            self::$astMethodAliasCacheDeps[$key] = $methodDeps;
            foreach ($methodDeps as $depFile => $depMtime) {
                $deps[$depFile] = $depMtime;
            }

            return self::$astMethodAliasesCache[$key] = $baseClassAliases;
        }

        CacheManager::recordDependency($filePath);
        $mt = @filemtime($filePath);
        if ($mt !== false) {
            $methodDeps[$filePath] = $mt;
        }

        $source = self::readFileSourceSafely($filePath);
        if (
            $source === false
            || (
                ! str_contains($source, '-type')
                && ! str_contains($source, 'import-type')
                && ! str_contains($source, 'extends')
                && ! str_contains($source, 'implements')
                && ! str_contains($source, 'use ')
            )
        ) {
            self::$astMethodAliasCacheDeps[$key] = $methodDeps;
            foreach ($methodDeps as $depFile => $depMtime) {
                $deps[$depFile] = $depMtime;
            }

            return self::$astMethodAliasesCache[$key] = $baseClassAliases;
        }

        try {
            $stmts = StreamWrapper::getParser()->parse($source);
            if ($stmts === null) {
                self::$astMethodAliasCacheDeps[$key] = $methodDeps;
                foreach ($methodDeps as $depFile => $depMtime) {
                    $deps[$depFile] = $depMtime;
                }

                return self::$astMethodAliasesCache[$key] = $baseClassAliases;
            }

            $aliases = self::extractTargetMethodAliasesFromStmts(
                $stmts,
                $fqcn,
                $methodName,
                $filePath,
                $baseClassAliases,
                $localClassAliases,
                $visited,
                $methodDeps
            );
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            $aliases = $baseClassAliases;
        }

        self::$astMethodAliasCacheDeps[$key] = $methodDeps;
        foreach ($methodDeps as $depFile => $depMtime) {
            $deps[$depFile] = $depMtime;
        }

        return self::$astMethodAliasesCache[$key] = $aliases;
    }

    /**
     * Resolves class-level aliases for an FQCN without invoking PHP autoloading/compilation.
     *
     * @param array<string, array<string, TypeNode|GenericTypeAlias>> $localClassAliases
     * @param array<string, true> $visited
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    public static function resolveClassAliasesNoAutoload(
        string $fqcn,
        array $localClassAliases = [],
        array $visited = [],
        string $currentFile = '',
        ?string $currentNamespace = null
    ): array {
        $fqcn = ltrim($fqcn, '\\');
        if ($fqcn === '' || isset($visited[$fqcn])) {
            return [];
        }

        if (isset($localClassAliases[$fqcn])) {
            return $localClassAliases[$fqcn];
        }

        if (isset(self::$astClassAliasesCache[$fqcn])) {
            if (self::isAstClassAliasCacheValid($fqcn)) {
                return self::$astClassAliasesCache[$fqcn];
            }
            unset(self::$astClassAliasesCache[$fqcn], self::$astAliasCacheDeps[$fqcn]);
        }

        if (
            class_exists($fqcn, false)
            || interface_exists($fqcn, false)
            || trait_exists($fqcn, false)
            || enum_exists($fqcn, false)
        ) {
            try {
                /** @var class-string<object> $fqcn */
                $ref = new \ReflectionClass($fqcn);
                $refFile = $ref->getFileName();
                if ($refFile !== false) {
                    CacheManager::recordDependency($refFile);
                    $mt = @filemtime($refFile);
                    if ($mt !== false) {
                        self::$astAliasCacheDeps[$fqcn] = [$refFile => $mt];
                    }
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }

            return self::$astClassAliasesCache[$fqcn] = DocblockParser::parseClassAliases($fqcn);
        }

        $visited[$fqcn] = true;

        $stubDoc = StubManager::getClassDoc($fqcn);
        if ($stubDoc !== null) {
            if (! str_contains($stubDoc, '-type') && ! str_contains($stubDoc, 'import-type')) {
                return self::$astClassAliasesCache[$fqcn] = [];
            }

            try {
                $phpDocNode = DocblockExtractor::parseDocString($stubDoc);
                $aliases = [];
                self::collectRawAliasesFromAstDoc($phpDocNode, $aliases, '', '', [], $localClassAliases, $visited);

                return self::$astClassAliasesCache[$fqcn] = $aliases;
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore

                return self::$astClassAliasesCache[$fqcn] = [];
            }
        }

        $filePath = self::findClassFileWithoutAutoload($fqcn, $currentFile, $currentNamespace);
        if ($filePath === null && $currentFile !== '' && is_file($currentFile)) {
            $shortName = ($pos = strrpos($fqcn, '\\')) !== false ? substr($fqcn, $pos + 1) : $fqcn;
            $currentSource = self::readFileSourceSafely($currentFile);
            if ($currentSource !== false && str_contains($currentSource, $shortName)) {
                $filePath = $currentFile;
            }
        }
        if ($filePath === null) {
            return self::$astClassAliasesCache[$fqcn] = [];
        }

        CacheManager::recordDependency($filePath);
        $deps = [];
        $mt = @filemtime($filePath);
        if ($mt !== false) {
            $deps[$filePath] = $mt;
        }

        $source = self::readFileSourceSafely($filePath);
        if (
            $source === false
            || (
                ! str_contains($source, '-type')
                && ! str_contains($source, 'import-type')
                && ! str_contains($source, 'extends')
                && ! str_contains($source, 'implements')
                && ! str_contains($source, 'use ')
            )
        ) {
            self::$astAliasCacheDeps[$fqcn] = $deps;

            return self::$astClassAliasesCache[$fqcn] = [];
        }

        try {
            $stmts = StreamWrapper::getParser()->parse($source);
            if ($stmts === null) {
                self::$astAliasCacheDeps[$fqcn] = $deps;

                return self::$astClassAliasesCache[$fqcn] = [];
            }

            $aliases = self::extractTargetClassAliasesFromStmts($stmts, $fqcn, $filePath, $localClassAliases, $visited, $deps);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            $aliases = [];
        }

        self::$astAliasCacheDeps[$fqcn] = $deps;

        return self::$astClassAliasesCache[$fqcn] = $aliases;
    }

    /**
     * Reads a source file from disk while temporarily unregistering StreamWrapper
     * to prevent PHP stream wrapper recursion warnings when called inside stream_open().
     */
    private static function readFileSourceSafely(string $filePath): string|false
    {
        $wasRegistered = StreamWrapper::isRegistered();
        if ($wasRegistered) {
            StreamWrapper::unregister();
        }

        try {
            $source = @file_get_contents($filePath);
        } finally {
            if ($wasRegistered) {
                StreamWrapper::register();
            }
        }

        if ($source !== false && StreamWrapper::hasPreprocessorExtension($filePath)) {
            return StreamWrapper::preprocessSource($source, $filePath);
        }

        return $source;
    }

    /**
     * Locates an unloaded class, interface, trait, or enum source file via Composer's ClassLoader
     * or same-directory namespace conventions without executing it.
     */
    public static function findClassFileWithoutAutoload(
        string $fqcn,
        string $currentFile = '',
        ?string $currentNamespace = null
    ): ?string {
        $fqcn = ltrim($fqcn, '\\');
        if (! ClassNameValidator::isValid($fqcn)) {
            return null;
        }

        $autoloaders = spl_autoload_functions();
        foreach ($autoloaders as $autoloader) {
            if (\is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
                $file = $autoloader[0]->findFile($fqcn);
                if (\is_string($file) && $file !== '' && is_file($file)) {
                    return $file;
                }
            }
        }

        foreach (self::$classLocators as $locator) {
            $file = $locator($fqcn);
            if (\is_string($file) && $file !== '' && is_file($file)) {
                return $file;
            }
        }

        if ($currentFile !== '') {
            $dir = \dirname($currentFile);
            $extensions = ['php', ...StreamWrapper::getPreprocessorExtensions()];

            if ($currentNamespace !== null && $currentNamespace !== '' && str_starts_with($fqcn, $currentNamespace . '\\')) {
                $rel = substr($fqcn, \strlen($currentNamespace) + 1);
                $relPath = str_replace('\\', '/', $rel);
                foreach ($extensions as $ext) {
                    $candidate = $dir . '/' . $relPath . '.' . $ext;
                    if (is_file($candidate)) {
                        return $candidate;
                    }
                }
            }

            $short = ($pos = strrpos($fqcn, '\\')) !== false ? substr($fqcn, $pos + 1) : $fqcn;
            foreach ($extensions as $ext) {
                $candidate = $dir . '/' . $short . '.' . $ext;
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, array<string, TypeNode|GenericTypeAlias>> $localClassAliases
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    private static function extractTargetClassAliasesFromStmts(
        array $stmts,
        string $targetFqcn,
        string $filePath,
        array $localClassAliases,
        array $visited,
        array &$deps = []
    ): array {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                $ns = $stmt->name !== null ? $stmt->name->toString() : '';
                $imports = self::collectNamespaceImports($stmt->stmts);
                $found = self::scanClassLikesForAliases($stmt->stmts, $ns, $imports, $targetFqcn, $filePath, $localClassAliases, $visited, $deps);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        $topImports = self::collectNamespaceImports($stmts);

        return self::scanClassLikesForAliases($stmts, '', $topImports, $targetFqcn, $filePath, $localClassAliases, $visited, $deps) ?? [];
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, string> $imports
     * @param array<string, array<string, TypeNode|GenericTypeAlias>> $localClassAliases
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     *
     * @return array<string, TypeNode|GenericTypeAlias>|null
     */
    private static function scanClassLikesForAliases(
        array $stmts,
        string $namespace,
        array $imports,
        string $targetFqcn,
        string $filePath,
        array $localClassAliases,
        array $visited,
        array &$deps = []
    ): ?array {
        foreach ($stmts as $stmt) {
            if (
                ! (
                    $stmt instanceof Node\Stmt\Class_
                    || $stmt instanceof Node\Stmt\Interface_
                    || $stmt instanceof Node\Stmt\Trait_
                    || $stmt instanceof Node\Stmt\Enum_
                )
                || $stmt->name === null
            ) {
                continue;
            }

            $fqcn = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
            if ($fqcn !== $targetFqcn) {
                continue;
            }

            /** @var array<string, TypeNode> $aliases */
            $aliases = [];
            $doc = $stmt->getDocComment();
            if ($doc !== null && (str_contains($doc->getText(), '-type') || str_contains($doc->getText(), 'import-type'))) {
                try {
                    $phpDocNode = DocblockExtractor::parseDocString($doc->getText());
                    self::collectRawAliasesFromAstDoc($phpDocNode, $aliases, $filePath, $namespace, $imports, $localClassAliases, $visited, $deps);
                } catch (\Throwable $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                }
            }

            /** @var list<Node\Name> $parentNodes */
            $parentNodes = [];
            if ($stmt instanceof Node\Stmt\Class_) {
                if ($stmt->extends !== null) {
                    $parentNodes[] = $stmt->extends;
                }
                foreach ($stmt->implements as $iface) {
                    $parentNodes[] = $iface;
                }
            } elseif ($stmt instanceof Node\Stmt\Interface_) {
                foreach ($stmt->extends as $iface) {
                    $parentNodes[] = $iface;
                }
            } elseif ($stmt instanceof Node\Stmt\Enum_) {
                foreach ($stmt->implements as $iface) {
                    $parentNodes[] = $iface;
                }
            }

            if ($stmt instanceof Node\Stmt\Class_ || $stmt instanceof Node\Stmt\Trait_ || $stmt instanceof Node\Stmt\Enum_) {
                foreach ($stmt->stmts as $member) {
                    if ($member instanceof Node\Stmt\TraitUse) {
                        foreach ($member->traits as $traitName) {
                            $parentNodes[] = $traitName;
                        }
                    }
                }
            }

            foreach ($parentNodes as $parentNode) {
                $parentFqcn = self::resolveAstName($parentNode, $namespace, $imports);
                foreach (self::resolveClassAliasesNoAutoload($parentFqcn, $localClassAliases, $visited, $filePath, $namespace) as $aName => $aType) {
                    if (! isset($aliases[$aName])) {
                        $aliases[$aName] = $aType;
                    }
                }
                foreach (self::$astAliasCacheDeps[$parentFqcn] ?? [] as $depFile => $depMtime) {
                    $deps[$depFile] = $depMtime;
                }
            }

            return self::finalizeAstAliases($aliases, $filePath, $namespace);
        }

        return null;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    private static function extractTargetFunctionAliasesFromStmts(
        array $stmts,
        string $targetFqfn,
        string $filePath,
        array $visited,
        array &$deps = []
    ): array {
        $lowerTarget = strtolower($targetFqfn);

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                $ns = $stmt->name !== null ? $stmt->name->toString() : '';
                $imports = self::collectNamespaceImports($stmt->stmts);
                $found = self::scanFunctionsForAliases($stmt->stmts, $ns, $imports, $lowerTarget, $filePath, $visited, $deps);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        $topImports = self::collectNamespaceImports($stmts);

        return self::scanFunctionsForAliases($stmts, '', $topImports, $lowerTarget, $filePath, $visited, $deps) ?? [];
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, string> $imports
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     *
     * @return array<string, TypeNode|GenericTypeAlias>|null
     */
    private static function scanFunctionsForAliases(
        array $stmts,
        string $namespace,
        array $imports,
        string $lowerTargetFqfn,
        string $filePath,
        array $visited,
        array &$deps = []
    ): ?array {
        foreach ($stmts as $stmt) {
            if (! ($stmt instanceof Node\Stmt\Function_)) {
                continue;
            }

            $fqfn = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
            if (strtolower($fqfn) !== $lowerTargetFqfn) {
                continue;
            }

            /** @var array<string, TypeNode|GenericTypeAlias> $aliases */
            $aliases = [];
            $doc = $stmt->getDocComment();
            if ($doc !== null && (str_contains($doc->getText(), '-type') || str_contains($doc->getText(), 'import-type'))) {
                try {
                    $phpDocNode = DocblockExtractor::parseDocString($doc->getText());
                    self::collectRawAliasesFromAstDoc($phpDocNode, $aliases, $filePath, $namespace, $imports, [], $visited, $deps);
                } catch (\Throwable $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                }
            }

            return self::finalizeAstAliases($aliases, $filePath, $namespace);
        }

        return null;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, TypeNode|GenericTypeAlias> $baseClassAliases
     * @param array<string, array<string, TypeNode|GenericTypeAlias>> $localClassAliases
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    private static function extractTargetMethodAliasesFromStmts(
        array $stmts,
        string $targetFqcn,
        string $targetMethod,
        string $filePath,
        array $baseClassAliases,
        array $localClassAliases,
        array $visited,
        array &$deps = []
    ): array {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                $ns = $stmt->name !== null ? $stmt->name->toString() : '';
                $imports = self::collectNamespaceImports($stmt->stmts);
                $found = self::scanMethodsForAliases($stmt->stmts, $ns, $imports, $targetFqcn, $targetMethod, $filePath, $baseClassAliases, $localClassAliases, $visited, $deps);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        $topImports = self::collectNamespaceImports($stmts);

        return self::scanMethodsForAliases($stmts, '', $topImports, $targetFqcn, $targetMethod, $filePath, $baseClassAliases, $localClassAliases, $visited, $deps) ?? $baseClassAliases;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, string> $imports
     * @param array<string, TypeNode|GenericTypeAlias> $baseClassAliases
     * @param array<string, array<string, TypeNode|GenericTypeAlias>> $localClassAliases
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     *
     * @return array<string, TypeNode|GenericTypeAlias>|null
     */
    private static function scanMethodsForAliases(
        array $stmts,
        string $namespace,
        array $imports,
        string $targetFqcn,
        string $targetMethod,
        string $filePath,
        array $baseClassAliases,
        array $localClassAliases,
        array $visited,
        array &$deps = []
    ): ?array {
        $lowerMethod = strtolower($targetMethod);

        foreach ($stmts as $stmt) {
            if (
                ! (
                    $stmt instanceof Node\Stmt\Class_
                    || $stmt instanceof Node\Stmt\Interface_
                    || $stmt instanceof Node\Stmt\Trait_
                    || $stmt instanceof Node\Stmt\Enum_
                )
                || $stmt->name === null
            ) {
                continue;
            }

            $fqcn = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
            if ($fqcn !== $targetFqcn) {
                continue;
            }

            $aliases = $baseClassAliases;
            $foundMethodDoc = false;

            foreach ($stmt->stmts as $member) {
                if ($member instanceof Node\Stmt\ClassMethod && strtolower($member->name->toString()) === $lowerMethod) {
                    $doc = $member->getDocComment();
                    if ($doc !== null && (str_contains($doc->getText(), '-type') || str_contains($doc->getText(), 'import-type'))) {
                        $foundMethodDoc = true;

                        try {
                            $phpDocNode = DocblockExtractor::parseDocString($doc->getText());
                            self::collectRawAliasesFromAstDoc($phpDocNode, $aliases, $filePath, $namespace, $imports, $localClassAliases, $visited, $deps);
                        } catch (\Throwable $e) {
                            DebugLog::swallowed($e); // @codeCoverageIgnore
                        }
                    }

                    break;
                }
            }

            if (! $foundMethodDoc) {
                /** @var list<Node\Name> $parentNodes */
                $parentNodes = [];
                if ($stmt instanceof Node\Stmt\Class_) {
                    if ($stmt->extends !== null) {
                        $parentNodes[] = $stmt->extends;
                    }
                    foreach ($stmt->implements as $iface) {
                        $parentNodes[] = $iface;
                    }
                } elseif ($stmt instanceof Node\Stmt\Interface_) {
                    foreach ($stmt->extends as $iface) {
                        $parentNodes[] = $iface;
                    }
                } elseif ($stmt instanceof Node\Stmt\Enum_) {
                    foreach ($stmt->implements as $iface) {
                        $parentNodes[] = $iface;
                    }
                }

                if ($stmt instanceof Node\Stmt\Class_ || $stmt instanceof Node\Stmt\Trait_ || $stmt instanceof Node\Stmt\Enum_) {
                    foreach ($stmt->stmts as $member) {
                        if ($member instanceof Node\Stmt\TraitUse) {
                            foreach ($member->traits as $traitName) {
                                $parentNodes[] = $traitName;
                            }
                        }
                    }
                }

                foreach ($parentNodes as $parentNode) {
                    $parentFqcn = self::resolveAstName($parentNode, $namespace, $imports);
                    $parentMethodAliases = self::resolveMethodAliasesNoAutoload(
                        $parentFqcn,
                        $targetMethod,
                        $localClassAliases,
                        [],
                        $visited,
                        $filePath,
                        $namespace,
                        $deps
                    );
                    foreach ($parentMethodAliases as $aName => $aType) {
                        if (! isset($aliases[$aName])) {
                            $aliases[$aName] = $aType;
                        }
                    }
                }
            }

            return self::finalizeAstAliases($aliases, $filePath, $namespace);
        }

        return null;
    }

    /**
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param array<string, string> $imports
     * @param array<string, array<string, TypeNode|GenericTypeAlias>> $localClassAliases
     * @param array<string, true> $visited
     * @param array<string, int> $deps
     */
    private static function collectRawAliasesFromAstDoc(
        PhpDocNode $phpDocNode,
        array &$aliases,
        string $filePath,
        string $namespace,
        array $imports,
        array $localClassAliases,
        array $visited,
        array &$deps = []
    ): void {
        $localDefined = [];
        foreach ($phpDocNode->getTagsByName('@psalm-type') as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode && ! ($tag->value->type instanceof InvalidTypeNode)) {
                $aliases[$tag->value->alias] = DocblockExtractor::buildAliasEntry($tag->value);
                $localDefined[$tag->value->alias] = true;
            }
        }

        foreach ($phpDocNode->getTagsByName('@phpstan-type') as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode && ! ($tag->value->type instanceof InvalidTypeNode)) {
                $aliases[$tag->value->alias] = DocblockExtractor::buildAliasEntry($tag->value);
                $localDefined[$tag->value->alias] = true;
            }
        }

        $importTags = [
            ...$phpDocNode->getTagsByName('@psalm-import-type'),
            ...$phpDocNode->getTagsByName('@phpstan-import-type'),
        ];

        foreach ($importTags as $tag) {
            if ($tag->value instanceof TypeAliasImportTagValueNode) {
                $importTag = $tag->value;
                $localName = $importTag->importedAs ?? $importTag->importedAlias;
                if (isset($localDefined[$localName])) {
                    continue;
                }

                $rawFrom = (string) $importTag->importedFrom;

                if (str_starts_with($rawFrom, DocblockNormalizer::FUNCTION_IMPORT_PREFIX)) {
                    $fnTarget = substr($rawFrom, \strlen(DocblockNormalizer::FUNCTION_IMPORT_PREFIX));
                    $resolvedFn = $filePath !== ''
                        ? SpecialTypeResolver::resolveFunctionNameForFile($fnTarget, $filePath, $namespace)
                        : ($namespace !== '' && ! str_starts_with($fnTarget, '\\') ? $namespace . '\\' . $fnTarget : ltrim($fnTarget, '\\'));
                    $sourceAliases = self::resolveFunctionAliasesNoAutoload($resolvedFn, [], $visited, $filePath, $namespace, $deps);
                } elseif (str_contains($rawFrom, DocblockNormalizer::METHOD_IMPORT_SEPARATOR)) {
                    [$classPart, $methodPart] = explode(DocblockNormalizer::METHOD_IMPORT_SEPARATOR, $rawFrom, 2);
                    $rawClass = ltrim($classPart, '\\');
                    $sourceFqcn = str_starts_with($classPart, '\\')
                        ? $rawClass
                        : ($imports[$rawClass] ?? ($namespace !== '' && ! str_contains($rawClass, '\\') ? $namespace . '\\' . $rawClass : $rawClass));
                    $sourceAliases = self::resolveMethodAliasesNoAutoload($sourceFqcn, $methodPart, $localClassAliases, [], $visited, $filePath, $namespace, $deps);
                } else {
                    $rawSource = ltrim($rawFrom, '\\');
                    $sourceFqcn = str_starts_with($rawFrom, '\\')
                        ? $rawSource
                        : ($imports[$rawSource] ?? ($namespace !== '' && ! str_contains($rawSource, '\\') ? $namespace . '\\' . $rawSource : $rawSource));

                    $sourceAliases = self::resolveClassAliasesNoAutoload($sourceFqcn, $localClassAliases, $visited, $filePath, $namespace);
                    foreach (self::$astAliasCacheDeps[$sourceFqcn] ?? [] as $depFile => $depMtime) {
                        $deps[$depFile] = $depMtime;
                    }
                }

                if (isset($sourceAliases[$importTag->importedAlias])) {
                    $aliases[$localName] = $sourceAliases[$importTag->importedAlias];
                }
            }
        }

        if ($filePath !== '' && $localDefined !== []) {
            /** @var array<string, true> $allAliasNames */
            $allAliasNames = [];
            foreach (array_keys($aliases) as $k) {
                $allAliasNames[$k] = true;
            }

            foreach ($aliases as $aName => $aType) {
                if (! isset($localDefined[$aName])) {
                    continue;
                }
                if ($aType instanceof GenericTypeAlias) {
                    $localTemplateNames = [];
                    foreach ($aType->templateTypes as $tTag) {
                        $localTemplateNames[$tTag->name] = true;
                    }
                    $ignoredForBody = [...$allAliasNames, ...$localTemplateNames];
                    $resolvedTemplates = [];
                    $declaredSoFar = [];
                    foreach ($aType->templateTypes as $tTag) {
                        $ignoredForParam = [...$allAliasNames, ...$declaredSoFar, $tTag->name => true];
                        $bound = $tTag->bound !== null ? SpecialTypeResolver::resolveForFile($tTag->bound, $filePath, $namespace, false, $ignoredForParam) : null;
                        $default = $tTag->default !== null ? SpecialTypeResolver::resolveForFile($tTag->default, $filePath, $namespace, false, $ignoredForParam) : null;
                        $lowerBound = $tTag->lowerBound !== null ? SpecialTypeResolver::resolveForFile($tTag->lowerBound, $filePath, $namespace, false, $ignoredForParam) : null;
                        $declaredSoFar[$tTag->name] = true;
                        $resolvedTemplates[] = new TemplateTagValueNode($tTag->name, $bound, $tTag->description, $default, $lowerBound);
                    }
                    $resolvedBody = SpecialTypeResolver::resolveForFile($aType->type, $filePath, $namespace, false, $ignoredForBody);
                    $aliases[$aName] = new GenericTypeAlias($resolvedBody, $resolvedTemplates, $aType->originalName ?? $aName);
                } else {
                    $aliases[$aName] = SpecialTypeResolver::resolveForFile($aType, $filePath, $namespace, false);
                }
            }
        }
    }

    /**
     * Wires generic alias scopes, expands plain aliases, and pre-expands plain references
     * inside generic alias bodies while preserving local template parameters.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    private static function finalizeAstAliases(array $aliases, string $filePath = '', string $namespace = ''): array
    {
        DocblockExtractor::wireGenericAliasScopes($aliases);

        /** @var array<string, TypeNode> $plainScopeAliases */
        $plainScopeAliases = [];
        foreach ($aliases as $aName => $aType) {
            if ($aType instanceof TypeNode) {
                $plainScopeAliases[$aName] = $aType;
            }
        }

        foreach ($aliases as $aName => $aType) {
            if ($aType instanceof GenericTypeAlias) {
                $localTemplateNames = [];
                foreach ($aType->templateTypes as $tTag) {
                    $localTemplateNames[$tTag->name] = true;
                }
                $scopedPlain = array_diff_key($plainScopeAliases, $localTemplateNames);
                if ($scopedPlain !== []) {
                    $expandedBody = DocblockParser::substituteAliases($aType->type, $scopedPlain, [$aName => true]);
                    $aliases[$aName] = new GenericTypeAlias($expandedBody, $aType->templateTypes, $aType->originalName ?? $aName);
                }

                continue;
            }

            $substituted = DocblockParser::substituteAliases($aType, $aliases, [$aName => true]);
            $aliases[$aName] = $filePath !== ''
                ? SpecialTypeResolver::resolveForFile($substituted, $filePath, $namespace, false)
                : $substituted;
        }

        DocblockExtractor::wireGenericAliasScopes($aliases);

        return $aliases;
    }

    /**
     * @param array<Node\Stmt> $stmts
     *
     * @return array<string, string>
     */
    private static function collectNamespaceImports(array $stmts): array
    {
        $imports = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Use_) {
                if ($stmt->type !== Node\Stmt\Use_::TYPE_NORMAL) {
                    continue;
                }
                foreach ($stmt->uses as $use) {
                    $imports[$use->getAlias()->toString()] = $use->name->toString();
                }
            } elseif ($stmt instanceof Node\Stmt\GroupUse) {
                $prefix = $stmt->prefix->toString();
                foreach ($stmt->uses as $use) {
                    $effectiveType = $use->type !== Node\Stmt\Use_::TYPE_UNKNOWN
                        ? $use->type
                        : $stmt->type;

                    if ($effectiveType !== Node\Stmt\Use_::TYPE_NORMAL) {
                        continue;
                    }
                    $imports[$use->getAlias()->toString()] = $prefix . '\\' . $use->name->toString();
                }
            }
        }

        return $imports;
    }

    /**
     * @param array<string, string> $imports
     */
    private static function resolveAstName(Node\Name $nameNode, string $namespace, array $imports): string
    {
        $raw = $nameNode->toString();
        if ($nameNode->isFullyQualified()) {
            return $raw;
        }

        if (isset($imports[$raw])) {
            return $imports[$raw];
        }

        if (str_contains($raw, '\\')) {
            [$first, $rest] = explode('\\', $raw, 2);
            if (isset($imports[$first])) {
                return $imports[$first] . '\\' . $rest;
            }
        }

        return $namespace !== '' ? $namespace . '\\' . $raw : $raw;
    }

    /**
     * @param array<Node\Stmt> $stmts
     */
    private static function findClassDocInStmts(array $stmts, string $targetFqcn): ?string
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                $ns = $stmt->name !== null ? $stmt->name->toString() : '';
                foreach ($stmt->stmts as $inner) {
                    if ($inner instanceof Node\Stmt\Class_ && $inner->name !== null) {
                        $fqcn = $ns !== '' ? $ns . '\\' . $inner->name->toString() : $inner->name->toString();
                        if ($fqcn === $targetFqcn) {
                            return $inner->getDocComment()?->getText();
                        }
                    }
                }
            } elseif ($stmt instanceof Node\Stmt\Class_ && $stmt->name !== null) {
                if ($stmt->name->toString() === $targetFqcn) {
                    return $stmt->getDocComment()?->getText();
                }
            }
        }

        return null;
    }

    private function handleReturn(Node\Stmt\Return_ $node): void
    {
        if ($node->expr === null) {
            return;
        }

        $bindComment = self::findTemplateBindComment($node);
        if ($bindComment !== null) {
            $this->attachTemplateBindDoc($node->expr, $bindComment);
        }

        $doc = $node->getDocComment();
        if ($doc === null) {
            return;
        }

        if (
            ($node->expr instanceof Node\Expr\Closure || $node->expr instanceof Node\Expr\ArrowFunction)
            && $node->expr->getDocComment() === null
            && self::hasClosureContractTag($doc->getText())
        ) {
            $node->expr->setAttribute('typephp_closure_doc', $doc);
        }

        if (! str_contains($doc->getText(), '@var')) {
            return;
        }

        $extracted = DocblockExtractor::extractVarTagFromDoc($doc->getText());
        if ($extracted === null) {
            return;
        }

        [$typeString, $varName] = $extracted;
        $isApplicable = ($varName === '')
            || ($node->expr instanceof Node\Expr\Variable && $node->expr->name === $varName);

        if ($isApplicable) {
            $exprToCheck = $node->expr;

            if ($varName === '') {
                if ($exprToCheck instanceof Node\Expr\New_ && ! $this->hasOwnNewVarDoc($exprToCheck)) {
                    $parsedType = $this->parseTypeWithActiveAliases($typeString);
                    if ($parsedType !== null) {
                        $pendingGenericTypeString = $this->extractPendingGenericTypeString($parsedType, $exprToCheck);
                        if ($pendingGenericTypeString !== null) {
                            $exprToCheck = $this->wrapPendingGenericNew($exprToCheck, $pendingGenericTypeString);
                        }
                    }
                } elseif (($rootNew = $this->findChainedRootNew($exprToCheck)) !== null && ! $this->hasOwnNewVarDoc($rootNew)) {
                    $parsedType = $this->parseTypeWithActiveAliases($typeString);
                    if ($parsedType !== null) {
                        $pendingGenericTypeString = $this->extractPendingGenericTypeString($parsedType, $rootNew);
                        if ($pendingGenericTypeString !== null) {
                            $rootNew->setAttribute('typephp_new_var_pending_type', $pendingGenericTypeString);
                        }
                    }
                }
            }

            $node->expr = $this->wrapVariableCheck(
                $exprToCheck,
                $typeString,
                $varName !== '' ? $varName : 'return',
                $node->getStartLine()
            );
            $node->setAttribute('typephp_var_wrapped', true);
            $node->setAttribute('typephp_var_type', $typeString);
        }
    }

    /**
     * @return array<Node>|null
     */
    private function handleExpression(Node\Stmt\Expression $node): ?array
    {
        $doc = $node->getDocComment();
        if ($doc !== null && str_contains($doc->getText(), '@var')) {
            $this->scopeManager->extractVarDocblock($doc->getText(), $node->expr);
        }

        if ($doc !== null && str_contains($doc->getText(), '@var')) {
            if ($node->expr instanceof Node\Expr\Assign || $node->expr instanceof Node\Expr\AssignOp || $node->expr instanceof Node\Expr\AssignRef) {
                if (! ($node->expr->var instanceof Node\Expr\Variable)) {
                    $rootNew = $this->findChainedRootNew($node->expr->var);
                    if (
                        $rootNew !== null
                        && $rootNew->getDocComment() === null
                        && $rootNew->getAttribute('typephp_new_var_doc') === null
                        && $rootNew->getAttribute('typephp_new_var_doc_chain') === null
                    ) {
                        $rootNew->setAttribute('typephp_new_var_doc_chain', $doc);
                    }
                }
            } else {
                $this->attachStandaloneNewVarDoc($node->expr, $doc);
            }
        }

        $bindComment = self::findTemplateBindComment($node);
        if ($bindComment !== null) {
            $this->attachTemplateBindDoc($node->expr, $bindComment);
        }

        if (
            $doc !== null
            && $node->expr instanceof Node\Expr\Assign
            && ($node->expr->expr instanceof Node\Expr\Closure || $node->expr->expr instanceof Node\Expr\ArrowFunction)
            && $node->expr->expr->getDocComment() === null
            && self::hasClosureContractTag($doc->getText())
        ) {
            $node->expr->expr->setAttribute('typephp_closure_doc', $doc);
        }

        if (! ($node->expr instanceof Node\Expr\Assign) || ! $this->isDestructuring($node->expr->var)) {
            return null;
        }

        /** @var Node\Expr\List_|Node\Expr\Array_ $destructuringVar */
        $destructuringVar = $node->expr->var;

        $rhs = $node->expr->expr;
        if ($rhs instanceof Node\Expr\Variable && \is_string($rhs->name)) {
            $sourceType = $this->scopeManager->getVarTypeFromScope($rhs->name);
            if ($sourceType !== null && str_contains($sourceType, '{')) {
                $this->propagateShapeTypesToDestructuring($destructuringVar, $sourceType);
            }
        }

        $destructuredVars = $this->extractDestructuringVariables($destructuringVar);
        $checkStmts = [];

        foreach ($destructuredVars as $dVar) {
            $varName = $dVar['varName'];
            $wrapped = $this->wrapVariableConstraints($varName, $dVar['expr'], $dVar['expr']->getStartLine());

            if ($wrapped !== null) {
                $checkStmt = new Node\Stmt\Expression(
                    new Node\Expr\Assign($dVar['expr'], $wrapped)
                );
                $checkStmt->setAttribute('typephp_injected', true);
                $checkStmts[] = $checkStmt;
            }
        }

        return $checkStmts !== [] ? [$node, ...$checkStmts] : null;
    }

    /**
     * Propagates field types from an array shape into destructured local variables with O(1) AST memoization.
     */
    private function propagateShapeTypesToDestructuring(Node\Expr\List_|Node\Expr\Array_ $destructuringVar, string $shapeTypeString): void
    {
        try {
            $shapeMap = self::$parsedShapeCache[$shapeTypeString] ?? null;

            if ($shapeMap === null) {
                $normalized = DocblockNormalizer::normalize($shapeTypeString);
                [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
                $tokens = new TokenIterator($lexer->tokenize($normalized));
                $parsed = $typeParser->parse($tokens);

                if (! ($parsed instanceof ArrayShapeNode)) {
                    return;
                }

                $shapeMap = [];
                $autoIdx = 0;
                foreach ($parsed->items as $item) {
                    $key = match (true) {
                        $item->keyName instanceof ConstExprStringNode => $item->keyName->value,
                        $item->keyName instanceof ConstExprIntegerNode => (int) $item->keyName->value,
                        $item->keyName instanceof IdentifierTypeNode => $item->keyName->name,
                        $item->keyName !== null => (string) $item->keyName,
                        default => $autoIdx,
                    };

                    if (\is_int($key)) {
                        $autoIdx = max($autoIdx, $key + 1);
                    }

                    $shapeMap[$key] = (string) $item->valueType;
                }

                self::$parsedShapeCache[$shapeTypeString] = $shapeMap;
            }

            $currentIdx = 0;
            foreach ($destructuringVar->items as $item) {
                if ($item === null) {
                    $currentIdx++;

                    continue;
                }

                $destructKey = null;
                if ($item->key instanceof Node\Scalar\String_) {
                    $destructKey = $item->key->value;
                } elseif ($item->key instanceof Node\Scalar\LNumber) {
                    $destructKey = $item->key->value;
                    $currentIdx = max($currentIdx, $destructKey + 1);
                } elseif ($item->key === null) {
                    $destructKey = $currentIdx;
                    $currentIdx++;
                }

                if ($destructKey !== null && isset($shapeMap[$destructKey])) {
                    $targetVar = $item->value;
                    $fieldType = $shapeMap[$destructKey];

                    if ($targetVar instanceof Node\Expr\Variable && \is_string($targetVar->name)) {
                        $this->scopeManager->registerVarType($targetVar->name, $fieldType);
                    } elseif ($targetVar instanceof Node\Expr\List_ || $targetVar instanceof Node\Expr\Array_) {
                        $this->propagateShapeTypesToDestructuring($targetVar, $fieldType);
                    }
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }
    }

    private function handleAssign(Node\Expr\Assign $node): ?Node
    {
        if ($node->var instanceof Node\Expr\Variable && \is_string($node->var->name)) {
            $varName = $node->var->name;

            if ($node->expr instanceof Node\Expr\New_ && $node->expr->class instanceof Node\Name) {
                $resolvedClass = $this->resolveClassNameFromNode($node->expr->class);
                if ($resolvedClass !== null) {
                    $this->scopeManager->registerInferredVarType($varName, $resolvedClass);
                }
            } elseif ($node->expr instanceof Node\Expr\Clone_ && $node->expr->expr instanceof Node\Expr\Variable && \is_string($node->expr->expr->name)) {
                $sourceVarName = $node->expr->expr->name;
                $sourceType = $this->scopeManager->getVarTypeFromScope($sourceVarName)
                    ?? $this->scopeManager->getInferredVarType($sourceVarName);

                if ($sourceType !== null) {
                    $this->scopeManager->registerInferredVarType($varName, $sourceType);
                }
            } elseif (! ($node->expr instanceof Node\Expr\AssignRef)) {
                $this->scopeManager->unregisterInferredVarType($varName);
            }

            $this->scopeManager->onTargetVarMutated($varName);

            $wrapped = $this->wrapVariableConstraints(
                $varName,
                $node->expr,
                $node->var->getStartLine(),
                allowStaticElimination: true,
                handlePendingGenericNew: true,
            );

            if ($wrapped !== null) {
                $node->expr = $wrapped;
            }

            return null;
        }

        $needsHoistKey = $this->hoistedPropDimNeedsKeyHoist($node->var, $node->expr);
        if ($this->targetHasSideEffects($node->var) || $needsHoistKey) {
            $preAssignments = [];
            $cleanTarget = $this->hoistImpureTarget($node->var, $preAssignments, $needsHoistKey);
            $wrapped = $this->wrapTargetMutation($cleanTarget, $node->expr, $node->var->getStartLine());

            if ($wrapped !== null) {
                $this->markWriteContext($cleanTarget);
                $newAssign = new Node\Expr\Assign($cleanTarget, $wrapped);
                $newAssign->setAttribute('typephp_wrapped', true);

                return $this->wrapWithPreEvaluations($preAssignments, $newAssign);
            }

            return null;
        }

        $wrapped = $this->wrapTargetMutation($node->var, $node->expr, $node->var->getStartLine());
        if ($wrapped !== null) {
            $node->expr = $wrapped;
        }

        return null;
    }

    private function wrapPendingGenericNew(Node\Expr\New_ $expr, string $pendingGenericTypeString): Node\Expr
    {
        $expr->setAttribute('typephp_new_var_handled', true);

        $hasReferenceableArg = false;
        foreach ($expr->args as $arg) {
            if (self::isReferenceableArg($arg)) {
                $hasReferenceableArg = true;

                break;
            }
        }

        if (! $hasReferenceableArg) {
            $constructorArgs = $expr->args;
            $innerNew = new Node\Expr\New_(
                $expr->class,
                [new Node\Arg(new Node\Expr\Variable('_typephpCtorArgs'), false, true)]
            );
            $innerNew->setAttribute('typephp_new_var_handled', true);
            $innerNew->setAttribute('typephp_internal_stub_wrapped', true);

            $factoryArrow = new Node\Expr\ArrowFunction([
                'params' => [new Node\Param(new Node\Expr\Variable('_typephpCtorArgs'), null, null, false, true)],
                'expr' => $innerNew,
            ]);

            $wrappedNew = new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'withPendingGeneric',
                [
                    new Node\Arg(new Node\Scalar\String_($pendingGenericTypeString)),
                    new Node\Arg($factoryArrow),
                    new Node\Arg(new Node\Scalar\MagicConst\File()),
                    ...$constructorArgs,
                ]
            );

            if ($expr->getEndLine() > $expr->getStartLine() && $expr->getStartLine() > 0) {
                $wrappedNew->setAttribute('typephp_multiline_call', [
                    'startLine' => $expr->getStartLine(),
                    'endLine' => $expr->getEndLine(),
                    'forwardedStartIndex' => 3,
                ]);
            }

            return $wrappedNew;
        }

        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments */
        $preAssignments = [];

        foreach ($expr->args as $arg) {
            if (! ($arg instanceof Node\Arg)) {
                continue;
            }

            if (! self::isReferenceableArg($arg)) {
                if ($this->containsCallLike($arg->value)) {
                    $arg->value = $this->createHoistedTemp($arg->value, $preAssignments);
                }
            } elseif ($arg->value instanceof Node\Expr\PropertyFetch || $arg->value instanceof Node\Expr\ArrayDimFetch) {
                if ($this->containsCallLike($arg->value)) {
                    $arg->value = $this->hoistCallLikeSubExpressions($arg->value, $preAssignments);
                }
            }
        }

        $beginCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'beginPendingGeneric',
            [
                new Node\Arg(new Node\Scalar\String_($pendingGenericTypeString)),
                new Node\Arg(new Node\Scalar\MagicConst\File()),
            ]
        );

        $innerNewExpr = $this->wrapInternalStubNew($expr) ?? $expr;
        $preNewlines = self::countPreAssignmentNewlines($preAssignments);
        if ($preNewlines > 0) {
            self::shiftMultilineStartLine($innerNewExpr, $preNewlines);
        }

        $finishCall = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'finishPendingGeneric',
            [
                new Node\Arg($beginCall),
                new Node\Arg($innerNewExpr),
            ]
        );

        return $this->wrapWithPreEvaluations($preAssignments, $finishCall);
    }

    private function attachStandaloneNewVarDoc(Node\Expr $expr, \PhpParser\Comment\Doc $doc): void
    {
        if ($expr instanceof Node\Expr\New_) {
            if ($expr->getDocComment() === null && $expr->getAttribute('typephp_new_var_doc') === null) {
                $expr->setAttribute('typephp_new_var_doc', $doc);
            }

            return;
        }

        $rootNew = $this->findChainedRootNew($expr);
        if (
            $rootNew !== null
            && $rootNew->getDocComment() === null
            && $rootNew->getAttribute('typephp_new_var_doc') === null
            && $rootNew->getAttribute('typephp_new_var_doc_chain') === null
        ) {
            $rootNew->setAttribute('typephp_new_var_doc_chain', $doc);
        }
    }

    private function findChainedRootNew(Node\Expr $expr): ?Node\Expr\New_
    {
        $curr = $expr;
        $depth = 0;

        while (
            $curr instanceof Node\Expr\MethodCall
            || $curr instanceof Node\Expr\NullsafeMethodCall
            || $curr instanceof Node\Expr\PropertyFetch
            || $curr instanceof Node\Expr\NullsafePropertyFetch
            || $curr instanceof Node\Expr\ArrayDimFetch
        ) {
            $curr = $curr->var;
            $depth++;
        }

        return ($depth > 0 && $curr instanceof Node\Expr\New_) ? $curr : null;
    }

    private function hasOwnNewVarDoc(Node\Expr\New_ $node): bool
    {
        $doc = $node->getDocComment();
        if ($doc === null) {
            $attrDoc = $node->getAttribute('typephp_new_var_doc');
            if ($attrDoc instanceof \PhpParser\Comment\Doc) {
                $doc = $attrDoc;
            }
        }

        if ($doc === null || ! str_contains($doc->getText(), '@var')) {
            return false;
        }

        $extracted = DocblockExtractor::extractVarTagFromDoc($doc->getText());

        return $extracted !== null && $extracted[1] === '';
    }

    private function handleAnnotatedNew(Node\Expr\New_ $node): ?Node\Expr
    {
        if ($node->getAttribute('typephp_new_var_handled') === true) {
            return null;
        }

        $directDoc = $node->getDocComment();
        if ($directDoc === null) {
            $attrDoc = $node->getAttribute('typephp_new_var_doc');
            if ($attrDoc instanceof \PhpParser\Comment\Doc) {
                $directDoc = $attrDoc;
            }
        }

        if (! $this->hasOwnNewVarDoc($node)) {
            $pendingTypeAttr = $node->getAttribute('typephp_new_var_pending_type');
            if (\is_string($pendingTypeAttr) && $pendingTypeAttr !== '') {
                $comments = $node->getComments();
                if ($comments !== []) {
                    $node->setAttribute('comments', []);
                }

                $wrapped = $this->wrapPendingGenericNew($node, $pendingTypeAttr);

                if ($comments !== []) {
                    $wrapped->setAttribute('comments', $comments);
                }

                return $wrapped;
            }
        }

        $chainDoc = null;
        if ($directDoc === null) {
            $attrChainDoc = $node->getAttribute('typephp_new_var_doc_chain');
            if ($attrChainDoc instanceof \PhpParser\Comment\Doc) {
                $chainDoc = $attrChainDoc;
            }
        }

        $activeDoc = $directDoc ?? $chainDoc;
        if ($activeDoc === null || ! str_contains($activeDoc->getText(), '@var')) {
            return null;
        }

        $extracted = DocblockExtractor::extractVarTagFromDoc($activeDoc->getText());
        if ($extracted === null) {
            return null;
        }

        [$typeString, $varName] = $extracted;
        if ($varName !== '') {
            return null;
        }

        $isChainOnly = ($directDoc === null);
        $parsedType = $this->parseTypeWithActiveAliases($typeString);
        $pendingGenericTypeString = $parsedType !== null
            ? $this->extractPendingGenericTypeString($parsedType, $node)
            : null;

        if ($isChainOnly) {
            if ($pendingGenericTypeString === null) {
                return null;
            }

            return $this->wrapPendingGenericNew($node, $pendingGenericTypeString);
        }

        $comments = $node->getComments();
        if ($comments !== []) {
            $node->setAttribute('comments', []);
        }

        if ($pendingGenericTypeString !== null) {
            $wrapped = $this->wrapPendingGenericNew($node, $pendingGenericTypeString);
            $wrapped = $this->wrapVariableCheck($wrapped, $typeString, '@new', $node->getStartLine());
        } else {
            if ($parsedType !== null && StaticTypeEvaluator::satisfies($node, $parsedType, $this->currentFile, [], $this->currentNamespace)) {
                if ($comments !== []) {
                    $node->setAttribute('comments', $comments);
                }

                return null;
            }

            $node->setAttribute('typephp_new_var_handled', true);
            $wrapped = $this->wrapVariableCheck($node, $typeString, '@new', $node->getStartLine());
        }

        if ($comments !== []) {
            $wrapped->setAttribute('comments', $comments);
        }

        return $wrapped;
    }

    private static function isReferenceableArg(Node $arg): bool
    {
        if (! ($arg instanceof Node\Arg) || $arg->unpack) {
            return false;
        }

        if ($arg->byRef) {
            return true;
        }

        $val = $arg->value;

        if ($val instanceof Node\Expr\Variable) {
            return $val->name !== 'this';
        }

        if ($val instanceof Node\Expr\PropertyFetch || $val instanceof Node\Expr\StaticPropertyFetch) {
            return true;
        }

        if ($val instanceof Node\Expr\ArrayDimFetch) {
            return $val->dim !== null;
        }

        return false;
    }

    private function containsCallLike(Node $node): bool
    {
        return (new NodeFinder())->findFirst($node, static function (Node $n): bool {
            return $n instanceof Node\Expr\CallLike;
        }) !== null;
    }

    /**
     * Hoists CallLike/New_ sub-expressions inside a referenceable PropertyFetch or ArrayDimFetch
     * while preserving the outer slot itself so PHP can still bind it by reference.
     *
     * @param list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments
     */
    private function hoistCallLikeSubExpressions(Node\Expr $target, array &$preAssignments): Node\Expr
    {
        if ($target instanceof Node\Expr\PropertyFetch) {
            $newVar = $this->containsCallLike($target->var)
                ? $this->createHoistedTemp($target->var, $preAssignments)
                : $target->var;
            $newName = ($target->name instanceof Node\Expr && $this->containsCallLike($target->name))
                ? $this->createHoistedTemp($target->name, $preAssignments)
                : $target->name;

            return new Node\Expr\PropertyFetch($newVar, $newName);
        }

        if ($target instanceof Node\Expr\ArrayDimFetch) {
            $newVar = $this->containsCallLike($target->var)
                ? $this->hoistCallLikeSubExpressions($target->var, $preAssignments)
                : $target->var;
            $newDim = ($target->dim !== null && $this->containsCallLike($target->dim))
                ? $this->createHoistedTemp($target->dim, $preAssignments)
                : $target->dim;

            return new Node\Expr\ArrayDimFetch($newVar, $newDim);
        }

        if ($this->containsCallLike($target)) {
            return $this->createHoistedTemp($target, $preAssignments);
        }

        return $target;
    }

    private function extractPendingGenericTypeString(TypeNode $typeNode, Node\Expr\New_ $newExpr): ?string
    {
        $candidates = $this->collectObjectGenericNodes($typeNode);
        if ($candidates === []) {
            return null;
        }

        if (\count($candidates) === 1) {
            return (string) $candidates[0];
        }

        if ($newExpr->class instanceof Node\Name) {
            $instantiatedFqcn = $this->resolveClassNameFromNode($newExpr->class);
            if ($instantiatedFqcn !== null) {
                $instantiatedFqcn = ltrim($instantiatedFqcn, '\\');
                $matching = [];

                foreach ($candidates as $candidate) {
                    $candFqcn = $this->resolveClassNameFromNode(new Node\Name((string) $candidate->type));
                    if ($candFqcn !== null && ltrim($candFqcn, '\\') === $instantiatedFqcn) {
                        $matching[] = $candidate;
                    }
                }

                if (\count($matching) === 1) {
                    return (string) $matching[0];
                }
            }
        }

        return null;
    }

    /**
     * @return list<GenericTypeNode>
     */
    private function collectObjectGenericNodes(TypeNode $node): array
    {
        while ($node instanceof NullableTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof GenericTypeNode) {
            $baseName = (string) $node->type;
            if (! SpecialTypeResolver::isBuiltInTypeKeyword($baseName) && ClassNameValidator::isValid($baseName)) {
                return [$node];
            }

            return [];
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            $collected = [];
            foreach ($node->types as $member) {
                foreach ($this->collectObjectGenericNodes($member) as $found) {
                    $collected[] = $found;
                }
            }

            return $collected;
        }

        return [];
    }

    private function handleAssignRef(Node\Expr\AssignRef $node): ?Node
    {
        $line = $node->var->getStartLine();
        $cleanTarget = $node->var;
        $cleanRhs = $node->expr;

        $isVarTarget = $cleanTarget instanceof Node\Expr\Variable && \is_string($cleanTarget->name);
        $explicitVarType = $isVarTarget
            ? $this->scopeManager->getExplicitVarType($cleanTarget->name)
            : null;

        $needsPreCheck = $isVarTarget ? ($explicitVarType !== null) : true;
        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments */
        $preAssignments = [];
        $wrappedCheck = null;

        if ($needsPreCheck) {
            if ($this->targetHasSideEffects($cleanTarget)) {
                $cleanTarget = $this->hoistImpureTarget($cleanTarget, $preAssignments);
                $this->markWriteContext($cleanTarget);
            }

            if ($this->targetHasSideEffects($cleanRhs)) {
                if ($cleanRhs instanceof Node\Expr\CallLike) {
                    $tempVar = new Node\Expr\Variable('__typephpTgt' . $this->hoistTempCounter++);
                    $preAssignments[] = new Node\Expr\AssignRef($tempVar, $cleanRhs);
                    $cleanRhs = new Node\Expr\Variable($tempVar->name);
                } else {
                    $cleanRhs = $this->hoistImpureTarget($cleanRhs, $preAssignments);
                }
                $this->markWriteContext($cleanRhs);
            }

            if ($isVarTarget && $explicitVarType !== null) {
                /** @var Node\Expr\Variable $cleanTarget */
                /** @var string $varName */
                $varName = $cleanTarget->name;
                $wrappedCheck = $this->wrapVariableCheck(clone $cleanRhs, $explicitVarType, $varName, $line);
            } else {
                $wrappedCheck = $this->wrapTargetMutation($cleanTarget, clone $cleanRhs, $line, includePeerRefConstraints: false);
            }
        }

        $this->updateAssignRefAliasScope($cleanTarget, $cleanRhs);

        if ($wrappedCheck === null) {
            return null;
        }

        $assignRef = ($cleanTarget === $node->var && $cleanRhs === $node->expr)
            ? $node
            : new Node\Expr\AssignRef($cleanTarget, $cleanRhs);
        $assignRef->setAttribute('typephp_wrapped', true);

        if ($wrappedCheck instanceof Node\Expr\Ternary) {
            $wrappedCheck->else = $assignRef;

            return $this->wrapWithPreEvaluations($preAssignments, $wrappedCheck);
        }

        return $this->wrapWithPreEvaluations($preAssignments, $assignRef);
    }

    private function updateAssignRefAliasScope(Node\Expr $target, Node\Expr $rhs): void
    {
        $targetIsVar = $target instanceof Node\Expr\Variable && \is_string($target->name);
        $rhsIsVar = $rhs instanceof Node\Expr\Variable && \is_string($rhs->name);

        if ($targetIsVar && $rhsIsVar) {
            /** @var string $targetName */
            $targetName = $target->name;
            /** @var string $rhsName */
            $rhsName = $rhs->name;

            $this->scopeManager->onTargetVarMutated($targetName);
            $this->scopeManager->joinVarRefGroups($targetName, $rhsName);

            $rhsInferred = $this->scopeManager->getInferredVarType($rhsName);
            if ($rhsInferred !== null) {
                $this->scopeManager->registerInferredVarType($targetName, $rhsInferred);
            } else {
                $this->scopeManager->unregisterInferredVarType($targetName);
            }

            return;
        }

        if ($targetIsVar) {
            /** @var string $targetName */
            $targetName = $target->name;
            $this->scopeManager->onTargetVarMutated($targetName);
            $this->scopeManager->unregisterInferredVarType($targetName);

            $rhsConstraint = $this->buildConstraintForExpr($rhs);
            if ($rhsConstraint !== null) {
                $this->scopeManager->bindVarToSourceExpr($targetName, $rhsConstraint);
            } else {
                $this->scopeManager->detachVarFromRefGroup($targetName);
            }

            return;
        }

        if ($rhsIsVar) {
            /** @var string $rhsName */
            $rhsName = $rhs->name;
            $targetConstraint = $this->buildConstraintForExpr($target);

            if ($targetConstraint !== null) {
                $this->scopeManager->attachConstraintToVar($rhsName, $targetConstraint);
            } else {
                $targetKey = $this->computeSourceKey($target);
                if ($targetKey !== null) {
                    $this->scopeManager->detachSourceKey($targetKey);
                }
            }

            return;
        }

        $targetKey = $this->computeSourceKey($target);
        if ($targetKey !== null) {
            $rhsKey = $this->computeSourceKey($rhs);
            $targetConstraint = $this->buildConstraintForExpr($target);
            $this->scopeManager->bindSourceToSourceExpr($targetKey, $targetConstraint, $rhsKey);
        }
    }

    /**
     * Builds a canonical reference-slot key for pure target expressions, or null if dynamic/append.
     */
    private function computeSourceKey(Node\Expr $expr): ?string
    {
        if ($expr instanceof Node\Expr\Variable && \is_string($expr->name)) {
            return 'var:' . $expr->name;
        }

        if ($expr instanceof Node\Expr\PropertyFetch && $expr->name instanceof Node\Identifier) {
            $varKey = $this->computeSourceKey($expr->var);

            return $varKey !== null ? ($varKey . '->' . $expr->name->toString()) : null;
        }

        if ($expr instanceof Node\Expr\StaticPropertyFetch && $expr->name instanceof Node\VarLikeIdentifier) {
            if ($expr->class instanceof Node\Name) {
                $cls = $this->resolveClassNameFromNode($expr->class) ?? $expr->class->toString();

                return 'static:' . $cls . '::$' . $expr->name->toString();
            }

            $clsKey = $this->computeSourceKey($expr->class);

            return $clsKey !== null ? ('static:' . $clsKey . '::$' . $expr->name->toString()) : null;
        }

        if ($expr instanceof Node\Expr\ArrayDimFetch && $expr->dim !== null) {
            $varKey = $this->computeSourceKey($expr->var);
            if ($varKey === null) {
                return null;
            }

            $dimKey = match (true) {
                $expr->dim instanceof Node\Scalar\String_ => 's:' . $expr->dim->value,
                $expr->dim instanceof Node\Scalar\LNumber => 'i:' . $expr->dim->value,
                $expr->dim instanceof Node\Expr\Variable && \is_string($expr->dim->name) => 'v:' . $expr->dim->name,
                default => null,
            };

            return $dimKey !== null ? ($varKey . '[' . $dimKey . ']') : null;
        }

        return null;
    }

    /**
     * Builds a reference-alias constraint descriptor for a non-variable target or source expression.
     *
     * @return array{kind: 'type', typeString: string, sourceKey: ?string}|array{kind: 'property', targetExpr: Node\Expr, propName: string, deducedType: ?string, sourceKey: ?string}|array{kind: 'prop_dim', targetExpr: Node\Expr, propName: string, chain: list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>, deducedType: ?string, sourceKey: ?string}|array{kind: 'var_dim', rootExpr: Node\Expr\Variable, varName: string, rootType: string, chain: list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>, deducedType: ?string, sourceKey: ?string}|null
     */
    private function buildConstraintForExpr(Node\Expr $expr): ?array
    {
        $sourceKey = $this->computeSourceKey($expr);
        $deducedType = null;
        $ownerTypeForDeduction = null;
        $rootTypeForShapeCheck = null;
        $chainInfo = $this->extractMemberChain($expr);

        if ($chainInfo !== null) {
            $root = $chainInfo['root'];
            $chain = $chainInfo['chain'];
            $currType = null;

            if ($root instanceof Node\Expr\Variable && \is_string($root->name)) {
                if ($root->name === 'this' && $this->classStack !== []) {
                    $classInfo = end($this->classStack);
                    $currType = $classInfo['name'] ?? null;
                } else {
                    $currType = $this->scopeManager->getVarTypeFromScope($root->name)
                        ?? $this->scopeManager->getInferredVarType($root->name);
                }
                $rootTypeForShapeCheck = $currType;
            } elseif ($root instanceof Node\Name) {
                $currType = $this->resolveClassNameFromNode($root);
            }

            if (\is_string($currType) && $currType !== '') {
                $ownerTypeForDeduction = $currType;
                $deducedType = $this->deduceMemberChainType($currType, $chain);
            }
        }

        $hasUnresolvableTemplate = $deducedType !== null
            && $ownerTypeForDeduction !== null
            && $this->hasUnresolvableOwnerTemplate($deducedType, $ownerTypeForDeduction, $expr);

        $usableDeducedType = (! $hasUnresolvableTemplate && \is_string($deducedType) && $deducedType !== '')
            ? $deducedType
            : null;

        if ($expr instanceof Node\Expr\PropertyFetch && $expr->name instanceof Node\Identifier) {
            $isObjectShape = $expr->var instanceof Node\Expr\Variable
                && $rootTypeForShapeCheck !== null
                && str_contains($rootTypeForShapeCheck, '{');

            if ($isObjectShape) {
                if ($usableDeducedType !== null) {
                    return [
                        'kind' => 'type',
                        'typeString' => $usableDeducedType,
                        'sourceKey' => $sourceKey,
                    ];
                }

                if (\is_string($expr->var->name)) {
                    $explicitRootType = $this->scopeManager->getVarTypeFromScope($expr->var->name);
                    if ($explicitRootType !== null) {
                        return [
                            'kind' => 'var_dim',
                            'rootExpr' => clone $expr->var,
                            'varName' => $expr->var->name,
                            'rootType' => $explicitRootType,
                            'chain' => [['prop', $expr->name->toString()]],
                            'deducedType' => null,
                            'sourceKey' => $sourceKey,
                        ];
                    }
                }

                return null;
            }

            if (! $this->targetHasSideEffects($expr->var)) {
                return [
                    'kind' => 'property',
                    'targetExpr' => clone $expr->var,
                    'propName' => $expr->name->toString(),
                    'deducedType' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            if ($usableDeducedType !== null) {
                return [
                    'kind' => 'type',
                    'typeString' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            return null;
        }

        if ($expr instanceof Node\Expr\StaticPropertyFetch && $expr->name instanceof Node\VarLikeIdentifier) {
            if (! $this->targetHasSideEffects($expr->class)) {
                return [
                    'kind' => 'property',
                    'targetExpr' => $this->resolveStaticClassArg($expr->class),
                    'propName' => $expr->name->toString(),
                    'deducedType' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            if ($usableDeducedType !== null) {
                return [
                    'kind' => 'type',
                    'typeString' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            return null;
        }

        if (($propDimInfo = $this->extractPropertyDimChain($expr)) !== null) {
            $propOwnerType = null;
            if ($chainInfo !== null && isset($chainInfo['chain'][0]) && $ownerTypeForDeduction !== null) {
                $propOwnerType = $this->deduceMemberChainType($ownerTypeForDeduction, [$chainInfo['chain'][0]]);
            }

            $isShapeWithDynamicDim = $propOwnerType !== null
                && str_contains($propOwnerType, '{')
                && self::chainHasDynamicDim($propDimInfo['chain']);

            if ($usableDeducedType !== null && ! $isShapeWithDynamicDim) {
                return [
                    'kind' => 'type',
                    'typeString' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            if (! $this->targetHasSideEffects($expr)) {
                return [
                    'kind' => 'prop_dim',
                    'targetExpr' => clone $propDimInfo['targetExpr'],
                    'propName' => $propDimInfo['propName'],
                    'chain' => $propDimInfo['chain'],
                    'deducedType' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            if ($usableDeducedType !== null) {
                return [
                    'kind' => 'type',
                    'typeString' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            return null;
        }

        if ($chainInfo !== null) {
            $root = $chainInfo['root'];
            $chain = $chainInfo['chain'];
            $rootVarType = ($root instanceof Node\Expr\Variable && \is_string($root->name))
                ? $this->scopeManager->getVarTypeFromScope($root->name)
                : null;

            if (
                $root instanceof Node\Expr\Variable
                && \is_string($root->name)
                && $rootVarType !== null
                && str_contains($rootVarType, '{')
                && self::chainHasDynamicDim($chain)
                && ! $this->targetHasSideEffects($expr)
            ) {
                return [
                    'kind' => 'var_dim',
                    'rootExpr' => clone $root,
                    'varName' => $root->name,
                    'rootType' => $rootVarType,
                    'chain' => $chain,
                    'deducedType' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            if ($usableDeducedType !== null) {
                return [
                    'kind' => 'type',
                    'typeString' => $usableDeducedType,
                    'sourceKey' => $sourceKey,
                ];
            }

            if (
                $root instanceof Node\Expr\Variable
                && \is_string($root->name)
                && $rootVarType !== null
                && $this->shouldHandleMemberAssignCheck($rootVarType, $chain)
                && ! $this->targetHasSideEffects($expr)
            ) {
                return [
                    'kind' => 'var_dim',
                    'rootExpr' => clone $root,
                    'varName' => $root->name,
                    'rootType' => $rootVarType,
                    'chain' => $chain,
                    'deducedType' => null,
                    'sourceKey' => $sourceKey,
                ];
            }
        }

        return null;
    }

    /**
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private static function chainHasDynamicDim(array $chain): bool
    {
        foreach ($chain as $step) {
            if ($step[0] === 'dim') {
                $dim = $step[1];
                if (! ($dim instanceof Node\Scalar\String_) && ! ($dim instanceof Node\Scalar\LNumber)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasUnresolvableOwnerTemplate(string $deducedType, string $ownerType, Node\Expr $rhs): bool
    {
        $curr = $rhs;
        while ($curr instanceof Node\Expr\ArrayDimFetch || $curr instanceof Node\Expr\PropertyFetch) {
            $curr = $curr->var;
        }

        if ($curr instanceof Node\Expr\Variable && $curr->name === 'this') {
            return false;
        }

        $baseClass = ($pos = strpos($ownerType, '<')) !== false ? trim(substr($ownerType, 0, $pos)) : trim($ownerType);
        $baseClass = ltrim($baseClass, '\\');
        if ($baseClass === '') {
            return false;
        }

        $shortBase = ($slashPos = strrpos($baseClass, '\\')) !== false ? substr($baseClass, $slashPos + 1) : $baseClass;
        $ownerTemplates = $this->localClassTemplates[$baseClass] ?? ($this->localClassTemplates[$shortBase] ?? null);

        if (
            $ownerTemplates === null
            && (class_exists($baseClass, false) || interface_exists($baseClass, false) || trait_exists($baseClass, false))
        ) {
            $ownerTemplates = array_keys(DocblockParser::parseClassTemplates($baseClass));
        }

        if ($ownerTemplates === null || $ownerTemplates === []) {
            return false;
        }

        $parsed = $this->parseUnsetTypeCached($deducedType);
        if ($parsed === null) {
            return false;
        }

        return DocblockParser::typeReferencesTemplate($parsed, array_fill_keys($ownerTemplates, true));
    }

    private function handleForeachTypePropagation(Node\Stmt\Foreach_ $node): void
    {
        $containerType = null;

        if ($node->expr instanceof Node\Expr\Variable && \is_string($node->expr->name)) {
            $containerType = $this->scopeManager->getVarTypeFromScope($node->expr->name)
                ?? $this->scopeManager->getInferredVarType($node->expr->name);
        } elseif (($chainInfo = $this->extractMemberChain($node->expr)) !== null) {
            $root = $chainInfo['root'];
            $chain = $chainInfo['chain'];
            $currType = null;

            if ($root instanceof Node\Expr\Variable && \is_string($root->name)) {
                if ($root->name === 'this' && $this->classStack !== []) {
                    $classInfo = end($this->classStack);
                    $currType = $classInfo['name'] ?? null;
                } else {
                    $currType = $this->scopeManager->getVarTypeFromScope($root->name)
                        ?? $this->scopeManager->getInferredVarType($root->name);
                }
            } elseif ($root instanceof Node\Name) {
                $currType = $this->resolveClassNameFromNode($root);
            }

            if (\is_string($currType) && $currType !== '') {
                $containerType = $this->deduceMemberChainType($currType, $chain);
            }
        }

        if ($containerType === null) {
            return;
        }

        $elementType = TypeDeducer::deduceElementType($containerType);

        if ($elementType !== null) {
            if ($node->valueVar instanceof Node\Expr\Variable && \is_string($node->valueVar->name)) {
                $this->scopeManager->registerVarType($node->valueVar->name, $elementType, overwrite: false, isImplicit: true);
            } elseif ($this->isDestructuring($node->valueVar) && str_contains($elementType, '{')) {
                /** @var Node\Expr\List_|Node\Expr\Array_ $destructuringVar */
                $destructuringVar = $node->valueVar;
                $this->propagateShapeTypesToDestructuring($destructuringVar, $elementType);
            }
        }

        if ($node->keyVar instanceof Node\Expr\Variable && \is_string($node->keyVar->name)) {
            $keyType = TypeDeducer::deduceKeyType($containerType);
            $this->scopeManager->registerVarType($node->keyVar->name, $keyType, overwrite: false, isImplicit: true);
        }
    }

    private function handleAssignOp(Node\Expr\AssignOp $node): ?Node\Expr
    {
        if ($node instanceof Node\Expr\AssignOp\Coalesce) {
            return $this->handleCoalesceAssign($node);
        }

        $binaryOpClass = self::ASSIGN_OP_MAP[$node::class] ?? null;
        if ($binaryOpClass === null) {
            return null;
        }

        if ($this->targetHasSideEffects($node->var)) {
            $preAssignments = [];
            $cleanTarget = $this->hoistImpureTarget($node->var, $preAssignments);
            $binaryExpr = new $binaryOpClass(clone $cleanTarget, $node->expr);
            $wrapped = $this->wrapTargetMutation(clone $cleanTarget, $binaryExpr, $node->var->getStartLine());

            if ($wrapped === null) {
                return null;
            }

            if (self::rhsNeedsParensInBinaryOp($node->expr)) {
                $node->expr->setAttribute('typephp_needs_parens', true);
            }

            $this->markWriteContext($cleanTarget);

            return $this->wrapWithPreEvaluations($preAssignments, new Node\Expr\Assign($cleanTarget, $wrapped));
        }

        $binaryExpr = new $binaryOpClass($node->var, $node->expr);
        $wrapped = $this->wrapTargetMutation($node->var, $binaryExpr, $node->var->getStartLine());

        if ($wrapped === null) {
            return null;
        }

        if (self::rhsNeedsParensInBinaryOp($node->expr)) {
            $node->expr->setAttribute('typephp_needs_parens', true);
        }

        return new Node\Expr\Assign($node->var, $wrapped);
    }

    private function handleCoalesceAssign(Node\Expr\AssignOp\Coalesce $node): ?Node\Expr
    {
        $isStandalone = $node->getAttribute('typephp_is_standalone') === true;
        $line = $node->var->getStartLine();

        if ($this->targetHasSideEffects($node->var)) {
            $preAssignments = [];
            $cleanTarget = $this->hoistImpureTarget($node->var, $preAssignments);
            $wrappedRhs = $this->wrapTargetMutation(clone $cleanTarget, $node->expr, $line);

            if ($wrappedRhs === null) {
                return null;
            }

            $this->markWriteContext($cleanTarget);
            $assign = new Node\Expr\Assign(clone $cleanTarget, $wrappedRhs);
            $assign->setAttribute('typephp_wrapped', true);
            $assign->setAttribute('typephp_needs_parens', true);

            $expr = $this->wrapWithPreEvaluations(
                $preAssignments,
                new Node\Expr\BinaryOp\Coalesce($cleanTarget, $assign)
            );

            if (! $isStandalone) {
                $expr->setAttribute('typephp_needs_parens', true);
            }

            return $expr;
        }

        $wrappedRhs = $this->wrapTargetMutation(clone $node->var, $node->expr, $line);
        if ($wrappedRhs === null) {
            return null;
        }

        $assign = new Node\Expr\Assign(clone $node->var, $wrappedRhs);
        $assign->setAttribute('typephp_wrapped', true);
        $assign->setAttribute('typephp_needs_parens', true);

        $expr = new Node\Expr\BinaryOp\Coalesce($node->var, $assign);

        if (! $isStandalone) {
            $expr->setAttribute('typephp_needs_parens', true);
        }

        return $expr;
    }

    private static function rhsNeedsParensInBinaryOp(Node\Expr $expr): bool
    {
        return $expr instanceof Node\Expr\BinaryOp
            || $expr instanceof Node\Expr\Ternary
            || $expr instanceof Node\Expr\Assign
            || $expr instanceof Node\Expr\AssignOp
            || $expr instanceof Node\Expr\AssignRef
            || $expr instanceof Node\Expr\Instanceof_
            || $expr instanceof Node\Expr\Cast
            || $expr instanceof Node\Expr\UnaryMinus
            || $expr instanceof Node\Expr\UnaryPlus
            || $expr instanceof Node\Expr\BooleanNot
            || $expr instanceof Node\Expr\BitwiseNot
            || $expr instanceof Node\Expr\ErrorSuppress
            || $expr instanceof Node\Expr\Throw_
            || $expr instanceof Node\Expr\Yield_
            || $expr instanceof Node\Expr\YieldFrom
            || $expr instanceof Node\Expr\Print_
            || $expr instanceof Node\Expr\Include_
            || $expr instanceof Node\Expr\ArrowFunction;
    }

    private function handleIncDec(Node\Expr\PreInc|Node\Expr\PostInc|Node\Expr\PreDec|Node\Expr\PostDec $node): ?Node\Expr
    {
        $isInc = $node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc;
        $isPost = $node instanceof Node\Expr\PostInc || $node instanceof Node\Expr\PostDec;
        $isStandalone = $node->getAttribute('typephp_is_standalone') === true;
        $computeMethod = $isInc ? 'computeInc' : 'computeDec';

        /** @var list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments */
        $preAssignments = [];
        $hasSideEffects = $this->targetHasSideEffects($node->var);
        $cleanTarget = $hasSideEffects
            ? $this->hoistImpureTarget($node->var, $preAssignments)
            : $node->var;

        if ($isPost && ! $isStandalone) {
            if ($this->isProvablyUnannotatedThisProperty($cleanTarget)) {
                return null;
            }

            $oldVar = new Node\Expr\Variable('__typephpOld' . $this->hoistTempCounter);
            $stepExpr = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::' . $computeMethod),
                [new Node\Arg(clone $oldVar)]
            );
            $wrapped = $this->wrapTargetMutation(clone $cleanTarget, $stepExpr, $node->var->getStartLine());

            if ($wrapped === null) {
                return null;
            }

            $this->hoistTempCounter++;
            $this->markWriteContext($cleanTarget);
            $preAssignments[] = new Node\Expr\Assign(clone $oldVar, clone $cleanTarget);
            $preAssignments[] = new Node\Expr\Assign($cleanTarget, $wrapped);

            $expr = $this->wrapWithPreEvaluations($preAssignments, $oldVar);
            $expr->setAttribute('typephp_needs_parens', true);

            return $expr;
        }

        $stepExpr = new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::' . $computeMethod),
            [new Node\Arg(clone $cleanTarget)]
        );
        $wrapped = $this->wrapTargetMutation(clone $cleanTarget, $stepExpr, $node->var->getStartLine());

        if ($wrapped === null) {
            return null;
        }

        if ($hasSideEffects) {
            $this->markWriteContext($cleanTarget);
        }

        $assignExpr = new Node\Expr\Assign($cleanTarget, $wrapped);
        $result = $preAssignments !== []
            ? $this->wrapWithPreEvaluations($preAssignments, $assignExpr)
            : $assignExpr;

        if (! $isStandalone) {
            $result->setAttribute('typephp_needs_parens', true);
        }

        return $result;
    }

    private function isProvablyUnannotatedThisProperty(Node\Expr $target): bool
    {
        if (! Config::isEliminateStaticallyProvenChecksEnabled()) {
            return false;
        }

        if (
            ! ($target instanceof Node\Expr\PropertyFetch)
            || ! ($target->var instanceof Node\Expr\Variable)
            || $target->var->name !== 'this'
            || ! ($target->name instanceof Node\Identifier)
        ) {
            return false;
        }

        if ($this->classStack === []) {
            return false;
        }

        $classInfo = end($this->classStack);
        $propName = $target->name->toString();

        if (isset($classInfo['unannotatedPrivateProps'][$propName])) {
            return true;
        }

        if (($classInfo['isTrait'] ?? false) || ($classInfo['hasRealInheritance'] ?? true)) {
            return false;
        }

        return isset($classInfo['unannotatedProps'][$propName]);
    }

    private function isProvablyUnannotatedPropertyTarget(Node\Expr $target): bool
    {
        if (! Config::isEliminateStaticallyProvenChecksEnabled() || $this->classStack === []) {
            return false;
        }

        $isDim = $target instanceof Node\Expr\ArrayDimFetch;
        $curr = $target;
        while ($curr instanceof Node\Expr\ArrayDimFetch) {
            $curr = $curr->var;
        }

        if (
            ! ($curr instanceof Node\Expr\PropertyFetch)
            || ! ($curr->var instanceof Node\Expr\Variable)
            || $curr->var->name !== 'this'
            || ! ($curr->name instanceof Node\Identifier)
        ) {
            return false;
        }

        $classInfo = end($this->classStack);
        $propName = $curr->name->toString();

        return isset($classInfo['unannotatedPrivateProps'][$propName])
            || ($isDim && isset($classInfo['unannotatedFinalProps'][$propName]));
    }

    private function targetHasSideEffects(Node $node): bool
    {
        return (new NodeFinder())->findFirst($node, static function (Node $n): bool {
            return $n instanceof Node\Expr\CallLike
                || $n instanceof Node\Expr\PreInc
                || $n instanceof Node\Expr\PostInc
                || $n instanceof Node\Expr\PreDec
                || $n instanceof Node\Expr\PostDec
                || $n instanceof Node\Expr\Assign
                || $n instanceof Node\Expr\AssignOp
                || $n instanceof Node\Expr\AssignRef
                || $n instanceof Node\Expr\Yield_
                || $n instanceof Node\Expr\YieldFrom
                || $n instanceof Node\Expr\Throw_
                || $n instanceof Node\Expr\Eval_
                || $n instanceof Node\Expr\Include_
                || $n instanceof Node\Expr\ShellExec
                || $n instanceof Node\Expr\Exit_;
        }) !== null;
    }

    /**
     * @param list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments
     */
    private function hoistImpureTarget(Node\Expr $target, array &$preAssignments, bool $forceHoistDim = false): Node\Expr
    {
        if ($target instanceof Node\Expr\PropertyFetch) {
            $newVar = $this->targetHasSideEffects($target->var)
                ? $this->hoistImpureTarget($target->var, $preAssignments)
                : $target->var;

            $newName = $target->name;
            if ($newName instanceof Node\Expr && $this->targetHasSideEffects($newName)) {
                $newName = $this->createHoistedTemp($newName, $preAssignments);
            }

            return new Node\Expr\PropertyFetch($newVar, $newName);
        }

        if ($target instanceof Node\Expr\StaticPropertyFetch) {
            $newClass = $target->class;
            if ($newClass instanceof Node\Expr && $this->targetHasSideEffects($newClass)) {
                $newClass = $this->hoistImpureTarget($newClass, $preAssignments);
            }

            $newName = $target->name;
            if ($newName instanceof Node\Expr && $this->targetHasSideEffects($newName)) {
                $newName = $this->createHoistedTemp($newName, $preAssignments);
            }

            return new Node\Expr\StaticPropertyFetch($newClass, $newName);
        }

        if ($target instanceof Node\Expr\ArrayDimFetch) {
            $newVar = $this->targetHasSideEffects($target->var)
                ? $this->hoistImpureTarget($target->var, $preAssignments)
                : $target->var;

            $newDim = $target->dim;
            if ($newDim !== null && ($forceHoistDim || $this->targetHasSideEffects($newDim))) {
                $newDim = $this->createHoistedTemp($newDim, $preAssignments);
            }

            return new Node\Expr\ArrayDimFetch($newVar, $newDim);
        }

        if ($this->targetHasSideEffects($target)) {
            return $this->createHoistedTemp($target, $preAssignments);
        }

        return $target;
    }

    /**
     * @param list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments
     */
    private function createHoistedTemp(Node\Expr $expr, array &$preAssignments): Node\Expr\Variable
    {
        $tempVar = new Node\Expr\Variable('__typephpTgt' . $this->hoistTempCounter++);
        $preAssignments[] = new Node\Expr\Assign($tempVar, $expr);

        return new Node\Expr\Variable($tempVar->name);
    }

    /**
     * @param list<Node\Expr\Assign|Node\Expr\AssignRef> $preAssignments
     */
    private function wrapWithPreEvaluations(array $preAssignments, Node\Expr $expr): Node\Expr
    {
        if ($preAssignments === []) {
            return $expr;
        }

        $falseNode = static fn (): Node\Expr\ConstFetch => new Node\Expr\ConstFetch(new Node\Name('false'));

        $cond = new Node\Expr\BinaryOp\BooleanAnd($preAssignments[0], $falseNode());
        $count = \count($preAssignments);
        for ($i = 1; $i < $count; $i++) {
            $step = new Node\Expr\BinaryOp\BooleanAnd($preAssignments[$i], $falseNode());
            $cond = new Node\Expr\BinaryOp\BooleanOr($cond, $step);
        }

        return new Node\Expr\Ternary(
            $cond,
            new Node\Expr\ConstFetch(new Node\Name('null')),
            $expr
        );
    }

    private function parseTypeWithActiveAliases(string $typeString): ?TypeNode
    {
        try {
            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($typeString)));
            $parsedType = $typeParser->parse($tokens);
            $activeAliases = $this->getActiveAliases();
            if ($activeAliases !== []) {
                $parsedType = DocblockParser::substituteAliases($parsedType, $activeAliases);
            }

            return $parsedType;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return null;
        }
    }

    /**
     * Wraps a value expression with all active constraints (explicit @var + reference-group aliases) for $varName.
     */
    private function wrapVariableConstraints(
        string $varName,
        Node\Expr $valueExpr,
        int $line,
        bool $allowStaticElimination = false,
        bool $handlePendingGenericNew = false
    ): ?Node\Expr {
        $explicitType = $this->scopeManager->getExplicitVarType($varName);
        $aliasConstraints = $this->scopeManager->getRefAliasConstraints($varName);

        if ($explicitType === null && $aliasConstraints === []) {
            return null;
        }

        $origExpr = $valueExpr;
        $currentExpr = $valueExpr;
        $wasWrapped = false;
        $pendingHandled = false;
        /** @var array<string, true> $checkedTypes */
        $checkedTypes = [];

        $chainedRootNew = ($handlePendingGenericNew && ! ($origExpr instanceof Node\Expr\New_))
            ? $this->findChainedRootNew($origExpr)
            : null;

        if ($explicitType !== null) {
            $checkedTypes[$explicitType] = true;
            $parsedType = ($allowStaticElimination || ($handlePendingGenericNew && ($origExpr instanceof Node\Expr\New_ || $chainedRootNew !== null)))
                ? $this->parseTypeWithActiveAliases($explicitType)
                : null;

            if ($handlePendingGenericNew && $origExpr instanceof Node\Expr\New_ && ! $this->hasOwnNewVarDoc($origExpr) && $parsedType !== null) {
                $pendingGenericTypeString = $this->extractPendingGenericTypeString($parsedType, $origExpr);
                if ($pendingGenericTypeString !== null) {
                    $currentExpr = $this->wrapPendingGenericNew($origExpr, $pendingGenericTypeString);
                    $currentExpr = $this->wrapVariableCheck($currentExpr, $explicitType, $varName, $line);
                    $wasWrapped = true;
                    $pendingHandled = true;
                }
            } elseif (
                $chainedRootNew !== null
                && $parsedType !== null
                && ! $this->hasOwnNewVarDoc($chainedRootNew)
            ) {
                $pendingGenericTypeString = $this->extractPendingGenericTypeString($parsedType, $chainedRootNew);
                if ($pendingGenericTypeString !== null) {
                    $chainedRootNew->setAttribute('typephp_new_var_pending_type', $pendingGenericTypeString);
                }
            }

            if (! $pendingHandled) {
                if (! $allowStaticElimination || $parsedType === null || ! StaticTypeEvaluator::satisfies($origExpr, $parsedType, $this->currentFile, [], $this->currentNamespace)) {
                    $currentExpr = $this->wrapVariableCheck($currentExpr, $explicitType, $varName, $line);
                    $wasWrapped = true;
                }
            }
        }

        foreach ($aliasConstraints as $constraint) {
            if ($constraint['kind'] === 'type') {
                $typeStr = $constraint['typeString'];
                if (isset($checkedTypes[$typeStr])) {
                    continue;
                }
                $checkedTypes[$typeStr] = true;

                $parsedType = ($allowStaticElimination || ($handlePendingGenericNew && ! $pendingHandled && $origExpr instanceof Node\Expr\New_))
                    ? $this->parseTypeWithActiveAliases($typeStr)
                    : null;

                if (
                    $handlePendingGenericNew
                    && ! $pendingHandled
                    && ! $wasWrapped
                    && $origExpr instanceof Node\Expr\New_
                    && ! $this->hasOwnNewVarDoc($origExpr)
                    && $parsedType !== null
                ) {
                    $pendingGenericTypeString = $this->extractPendingGenericTypeString($parsedType, $origExpr);
                    if ($pendingGenericTypeString !== null) {
                        $currentExpr = $this->wrapPendingGenericNew($origExpr, $pendingGenericTypeString);
                        $currentExpr = $this->wrapVariableCheck($currentExpr, $typeStr, $varName, $line);
                        $wasWrapped = true;
                        $pendingHandled = true;

                        continue;
                    }
                }

                if ($allowStaticElimination && $parsedType !== null && StaticTypeEvaluator::satisfies($origExpr, $parsedType, $this->currentFile, [], $this->currentNamespace)) {
                    continue;
                }

                $currentExpr = $this->wrapVariableCheck($currentExpr, $typeStr, $varName, $line);
                $wasWrapped = true;
            } elseif ($constraint['kind'] === 'property') {
                $currentExpr = $this->wrapPropertyCheck($currentExpr, clone $constraint['targetExpr'], $constraint['propName'], $line);
                $wasWrapped = true;
            } elseif ($constraint['kind'] === 'prop_dim') {
                $currentExpr = $this->wrapPropertyMemberAssignCheck($currentExpr, clone $constraint['targetExpr'], $constraint['propName'], $constraint['chain'], $line);
                $wasWrapped = true;
            } elseif ($constraint['kind'] === 'var_dim') {
                $currentExpr = $this->wrapMemberAssignCheck($currentExpr, clone $constraint['rootExpr'], $constraint['chain'], $constraint['rootType'], $constraint['varName'], $line);
                $wasWrapped = true;
            }
        }

        return $wasWrapped ? $currentExpr : null;
    }

    /**
     * Unifies wrapping of mutations across assignments, compound assignments, and increments/decrements.
     */
    private function wrapTargetMutation(Node\Expr $target, Node\Expr $valueExpr, int $line, bool $includePeerRefConstraints = true): ?Node\Expr
    {
        if ($target instanceof Node\Expr\Variable && \is_string($target->name)) {
            return $this->wrapVariableConstraints($target->name, $valueExpr, $line);
        }

        $wrapped = null;

        if (($chainInfo = $this->extractMemberChain($target)) !== null) {
            $root = $chainInfo['root'];
            $chain = $chainInfo['chain'];

            if ($root instanceof Node\Expr\Variable && \is_string($root->name)) {
                $varName = $root->name;
                $currentExpr = $valueExpr;
                $didWrap = false;
                $explicitType = $this->scopeManager->getExplicitVarType($varName);
                /** @var array<string, true> $checkedTypes */
                $checkedTypes = [];

                if ($explicitType !== null && $this->shouldHandleMemberAssignCheck($explicitType, $chain)) {
                    $checkedTypes[$explicitType] = true;
                    $currentExpr = $this->wrapMemberAssignCheck($currentExpr, $root, $chain, $explicitType, $varName, $line);
                    $didWrap = true;
                }

                foreach ($this->scopeManager->getRefAliasConstraints($varName) as $constraint) {
                    if ($constraint['kind'] === 'property') {
                        $currentExpr = $this->wrapPropertyMemberAssignCheck($currentExpr, clone $constraint['targetExpr'], $constraint['propName'], $chain, $line);
                        $didWrap = true;
                    } elseif ($constraint['kind'] === 'type') {
                        $tStr = $constraint['typeString'];
                        if (! isset($checkedTypes[$tStr]) && $this->shouldHandleMemberAssignCheck($tStr, $chain)) {
                            $checkedTypes[$tStr] = true;
                            $currentExpr = $this->wrapMemberAssignCheck($currentExpr, $root, $chain, $tStr, $varName, $line);
                            $didWrap = true;
                        }
                    }
                }

                if ($didWrap) {
                    $wrapped = $currentExpr;
                }
            }

            if ($wrapped === null && ! $this->isProvablyUnannotatedPropertyTarget($target)) {
                if (($propDimInfo = $this->extractPropertyDimChain($target)) !== null) {
                    $wrapped = $this->wrapPropertyMemberAssignCheck(
                        $valueExpr,
                        $propDimInfo['targetExpr'],
                        $propDimInfo['propName'],
                        $propDimInfo['chain'],
                        $line
                    );
                } elseif ($target instanceof Node\Expr\PropertyFetch && $target->name instanceof Node\Identifier) {
                    $wrapped = $this->wrapPropertyCheck($valueExpr, $target->var, $target->name->toString(), $line);
                } elseif ($target instanceof Node\Expr\StaticPropertyFetch && $target->name instanceof Node\VarLikeIdentifier) {
                    $classArg = $this->resolveStaticClassArg($target->class);
                    $wrapped = $this->wrapPropertyCheck($valueExpr, $classArg, $target->name->toString(), $line);
                }
            }
        } elseif ($target instanceof Node\Expr\PropertyFetch && $target->name instanceof Node\Identifier && ! $this->isProvablyUnannotatedPropertyTarget($target)) {
            $wrapped = $this->wrapPropertyCheck($valueExpr, $target->var, $target->name->toString(), $line);
        } elseif ($target instanceof Node\Expr\StaticPropertyFetch && $target->name instanceof Node\VarLikeIdentifier) {
            $classArg = $this->resolveStaticClassArg($target->class);
            $wrapped = $this->wrapPropertyCheck($valueExpr, $classArg, $target->name->toString(), $line);
        }

        if ($wrapped === null && $target instanceof Node\Expr\ArrayDimFetch && StubManager::isStubbedInternalMethodName('offsetSet')) {
            $targetVarForArg = ($target->var->getStartLine() > 0 && $target->var->getEndLine() > $target->var->getStartLine())
                ? self::stripOrigNodeRecursive($target->var)
                : clone $target->var;
            $targetDimForArg = $target->dim === null
                ? new Node\Expr\ConstFetch(new Node\Name('null'))
                : (($target->dim->getStartLine() > 0 && $target->dim->getEndLine() > $target->dim->getStartLine())
                    ? self::stripOrigNodeRecursive($target->dim)
                    : clone $target->dim);

            $offsetSetCall = new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'checkInternalStubOffsetSet',
                [
                    new Node\Arg($targetVarForArg),
                    new Node\Arg($targetDimForArg),
                    new Node\Arg($valueExpr),
                ]
            );
            self::markMultilineCallIfNeeded($offsetSetCall, $valueExpr->getStartLine(), $valueExpr->getEndLine(), 2);
            $wrapped = $offsetSetCall;
        }

        if ($includePeerRefConstraints) {
            $sourceKey = $this->computeSourceKey($target);
            if ($sourceKey !== null) {
                $peers = $this->scopeManager->getPeerConstraintsForSourceKey($sourceKey);
                if ($peers !== []) {
                    $currentExpr = $wrapped ?? $valueExpr;
                    /** @var array<string, true> $checkedTypes */
                    $checkedTypes = [];
                    foreach ($peers as $peer) {
                        if ($peer['kind'] === 'type') {
                            if (isset($checkedTypes[$peer['typeString']])) {
                                continue;
                            }
                            $checkedTypes[$peer['typeString']] = true;
                            $peerVar = ($peer['sourceKey'] !== null && str_starts_with($peer['sourceKey'], 'var:'))
                                ? substr($peer['sourceKey'], 4)
                                : 'ref';
                            $currentExpr = $this->wrapVariableCheck($currentExpr, $peer['typeString'], $peerVar, $line);
                        } elseif ($peer['kind'] === 'property') {
                            $currentExpr = $this->wrapPropertyCheck($currentExpr, clone $peer['targetExpr'], $peer['propName'], $line);
                        } elseif ($peer['kind'] === 'prop_dim') {
                            $currentExpr = $this->wrapPropertyMemberAssignCheck($currentExpr, clone $peer['targetExpr'], $peer['propName'], $peer['chain'], $line);
                        } elseif ($peer['kind'] === 'var_dim') {
                            $currentExpr = $this->wrapMemberAssignCheck($currentExpr, clone $peer['rootExpr'], $peer['chain'], $peer['rootType'], $peer['varName'], $line);
                        }
                    }
                    $wrapped = $currentExpr;
                }
            }
        }

        return $wrapped;
    }

    /**
     * Deduces the type resulting from traversing an accessor chain.
     *
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private function deduceMemberChainType(string $rootType, array $chain): ?string
    {
        $deducedType = $rootType;

        foreach ($chain as $step) {
            if ($deducedType === '') {
                return null;
            }

            if ($step[0] === 'dim') {
                $dimExpr = $step[1] instanceof Node\Expr ? $step[1] : null;
                $deducedType = TypeDeducer::deduceDimType($deducedType, $dimExpr);
                if ($deducedType === null) {
                    return null;
                }
            } elseif ($step[0] === 'prop' && \is_string($step[1])) {
                $propName = $step[1];
                if (isset($this->localClassPropertyTypes[$deducedType][$propName])) {
                    $deducedType = $this->localClassPropertyTypes[$deducedType][$propName];
                } else {
                    $deducedType = TypeDeducer::deducePropertyType(
                        $deducedType,
                        $propName,
                        $this->localClassPropertyTypes,
                        $this->localClassTemplates,
                        $this->currentFile
                    );
                }
                if ($deducedType === null) {
                    return null;
                }
            } else {
                return null;
            }
        }

        return $deducedType;
    }

    /**
     * Resolves a static class target into an expression for runtime inspection.
     */
    private function resolveStaticClassArg(Node\Name|Node\Expr $class): Node\Expr
    {
        return $class instanceof Node\Name
            ? new Node\Expr\ClassConstFetch($class, 'class')
            : $class;
    }

    /**
     * Resolves a ClassName AST node into an FQCN string using file imports and namespace fallbacks.
     */
    private function resolveClassNameFromNode(Node\Name $classNode): ?string
    {
        if ($classNode->isFullyQualified()) {
            return $classNode->toString();
        }

        $rawClass = $classNode->toString();
        $lowerClass = strtolower($rawClass);

        if (($lowerClass === 'self' || $lowerClass === 'static') && $this->classStack !== []) {
            $classInfo = end($this->classStack);

            return $classInfo['name'] ?? null;
        }

        $resolved = $this->currentFile !== ''
            ? SpecialTypeResolver::resolveFqcnForFile($rawClass, $this->currentFile, false, $this->currentNamespace)
            : $rawClass;

        if ($resolved === $rawClass && $this->currentNamespace !== '') {
            return $this->currentNamespace . '\\' . $rawClass;
        }

        return $resolved !== '' ? $resolved : null;
    }

    /**
     * Registers typed function or method parameters in the inferred type stack.
     *
     * @param array<Node\Param> $params
     */
    private function registerParamInferredTypes(array $params, ?string $docText = null): void
    {
        $docParamTypes = [];
        if ($docText !== null && str_contains($docText, '@param')) {
            try {
                $phpDocNode = DocblockExtractor::parseDocString($docText);
                foreach (DocblockExtractor::getParamTags($phpDocNode) as $pName => $pTag) {
                    $docParamTypes[$pName] = (string) $pTag->type;
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        foreach ($params as $param) {
            if ($param->var instanceof Node\Expr\Variable && \is_string($param->var->name) && $param->type instanceof Node\Name) {
                $pName = $param->var->name;
                if (isset($docParamTypes[$pName])) {
                    $this->scopeManager->registerInferredVarType($pName, $docParamTypes[$pName]);
                } else {
                    $pClass = $this->resolveClassNameFromNode($param->type);
                    if ($pClass !== null) {
                        $this->scopeManager->registerInferredVarType($pName, $pClass);
                    }
                }
            }
        }
    }

    /**
     * Converts a member accessor chain into an AST Array_ of tuples (kind, dimExpr).
     *
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private function buildChainAst(array $chain): Node\Expr\Array_
    {
        $chainItems = [];
        foreach ($chain as $step) {
            $kind = new Node\Scalar\String_($step[0]);
            if ($step[0] === 'dim') {
                $dimExpr = $step[1] instanceof Node\Expr ? clone $step[1] : new Node\Expr\ConstFetch(new Node\Name('null'));
            } elseif (\is_string($step[1])) {
                $dimExpr = new Node\Scalar\String_($step[1]);
            } elseif ($step[1] instanceof Node\Expr) {
                $dimExpr = clone $step[1];
            } else {
                $dimExpr = new Node\Scalar\String_('');
            }

            $chainItems[] = new Node\ArrayItem(
                new Node\Expr\Array_([
                    new Node\ArrayItem($kind),
                    new Node\ArrayItem($dimExpr),
                ])
            );
        }

        return new Node\Expr\Array_($chainItems);
    }

    /**
     * Unpacks any nested chain of ArrayDimFetch and PropertyFetch down to its root expression.
     *
     * @return array{root: Node\Expr|Node\Name, chain: list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>}|null
     */
    private function extractMemberChain(Node\Expr $target): ?array
    {
        $curr = $target;
        $chain = [];

        while ($curr instanceof Node\Expr\ArrayDimFetch || $curr instanceof Node\Expr\PropertyFetch) {
            if ($curr instanceof Node\Expr\ArrayDimFetch) {
                array_unshift($chain, ['dim', $curr->dim]);
                $curr = $curr->var;
            } elseif ($curr instanceof Node\Expr\PropertyFetch) {
                if ($curr->name instanceof Node\Identifier) {
                    array_unshift($chain, ['prop', $curr->name->toString()]);
                    $curr = $curr->var;
                } else {
                    return null;
                }
            }
        }

        if ($curr instanceof Node\Expr\StaticPropertyFetch && $curr->name instanceof Node\VarLikeIdentifier) {
            array_unshift($chain, ['prop', $curr->name->toString()]);
            $curr = $curr->class;
        }

        if ($chain === []) {
            return null;
        }

        return [
            'root' => $curr,
            'chain' => $chain,
        ];
    }

    /**
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private function shouldHandleMemberAssignCheck(string $typeString, array $chain): bool
    {
        if (($chain[0][0] ?? null) === 'prop') {
            return str_contains($typeString, '{');
        }

        foreach ($chain as $step) {
            if ($step[0] === 'dim') {
                return true;
            }
        }

        return str_contains($typeString, '{');
    }

    /**
     * Unpacks array dimension fetches rooted at an instance or static property.
     *
     * @return array{targetExpr: Node\Expr, propName: string, chain: list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>}|null
     */
    private function extractPropertyDimChain(Node\Expr $target): ?array
    {
        if (! ($target instanceof Node\Expr\ArrayDimFetch)) {
            return null;
        }

        $curr = $target;
        $chain = [];

        while ($curr instanceof Node\Expr\ArrayDimFetch) {
            array_unshift($chain, ['dim', $curr->dim]);
            $curr = $curr->var;
        }

        if ($curr instanceof Node\Expr\PropertyFetch && $curr->name instanceof Node\Identifier) {
            return [
                'targetExpr' => $curr->var,
                'propName' => $curr->name->toString(),
                'chain' => $chain,
            ];
        }

        if ($curr instanceof Node\Expr\StaticPropertyFetch && $curr->name instanceof Node\VarLikeIdentifier) {
            $classArg = $this->resolveStaticClassArg($curr->class);

            return [
                'targetExpr' => $classArg,
                'propName' => $curr->name->toString(),
                'chain' => $chain,
            ];
        }

        return null;
    }

    /**
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private function wrapPropertyMemberAssignCheck(
        Node\Expr $valueExpr,
        Node\Expr $targetExpr,
        string $propName,
        array $chain,
        int $line
    ): Node\Expr\Ternary {
        if (\count($chain) === 1 && $chain[0][0] === 'dim') {
            $dimNode = $chain[0][1] instanceof Node\Expr ? $chain[0][1] : null;
            if ($targetExpr instanceof Node\Expr\Variable && \is_string($targetExpr->name)) {
                $hoistVar = $this->findHoistedPropContract($targetExpr->name, $propName, $dimNode === null);
                if ($hoistVar !== null) {
                    return $this->buildHoistedPropDimGuardExpr(
                        $hoistVar,
                        $targetExpr,
                        $propName,
                        $dimNode,
                        $valueExpr,
                        $line
                    );
                }
            }

            $dimExpr = $dimNode ?? new Node\Expr\ConstFetch(new Node\Name('null'));
            $checkCall = NodeBuilder::createPropertyDimAssignCheckCall($targetExpr, $propName, $dimExpr, $valueExpr, $this->resolvePropertyScopeClassExpr($propName));

            return NodeBuilder::createTernaryThrowExpr($checkCall, $line);
        }

        $chainAst = $this->buildChainAst($chain);
        $checkCall = NodeBuilder::createPropertyMemberAssignCheckCall($targetExpr, $propName, $chainAst, $valueExpr, $this->resolvePropertyScopeClassExpr($propName));

        return NodeBuilder::createTernaryThrowExpr($checkCall, $line);
    }

    private function enterLoopPropContractHoist(
        Node\Stmt\Foreach_|Node\Stmt\For_|Node\Stmt\While_|Node\Stmt\Do_ $loop
    ): void {
        if (! Config::isEliminateStaticallyProvenChecksEnabled() || ! Config::isInlinePropertiesEnabled()) {
            $this->hoistedPropContractsStack[] = [];
            $this->pendingLoopHoistStmtsStack[] = [];
            $this->pendingFastLoopStack[] = null;

            return;
        }

        $sourceParamName = null;
        $loopValVar = null;
        $loopKeyVar = null;

        if ($loop instanceof Node\Stmt\Foreach_ && ! $loop->byRef) {
            $immutableParams = $this->immutableParamNamesStack !== [] ? end($this->immutableParamNamesStack) : [];
            if (
                $loop->expr instanceof Node\Expr\Variable
                && \is_string($loop->expr->name)
                && isset($immutableParams[$loop->expr->name])
                && ($this->methodStack !== [] || $this->functionStack !== [])
            ) {
                $sourceParamName = $loop->expr->name;
                $loopValVar = ($loop->valueVar instanceof Node\Expr\Variable && \is_string($loop->valueVar->name))
                    ? $loop->valueVar->name
                    : null;
                $loopKeyVar = ($loop->keyVar instanceof Node\Expr\Variable && \is_string($loop->keyVar->name))
                    ? $loop->keyVar->name
                    : null;
            }
        }

        $candidates = $this->collectHoistableLoopPropDims($loop, $sourceParamName, $loopValVar, $loopKeyVar);
        if ($candidates === []) {
            $this->hoistedPropContractsStack[] = [];
            $this->pendingLoopHoistStmtsStack[] = [];
            $this->pendingFastLoopStack[] = null;

            return;
        }

        /** @var array<string, string> $frame */
        $frame = [];
        /** @var list<Node\Stmt\Expression> $initStmts */
        $initStmts = [];
        $hasThisAvailable = $this->classStack !== []
            && $this->thisAvailableStack !== []
            && end($this->thisAvailableStack);

        foreach ($candidates as $key => [$varName, $propName, $isAppend, $trustSpec]) {
            if ($this->findHoistedPropContract($varName, $propName, $isAppend) !== null) {
                continue;
            }

            $tempName = '__typephpPC' . $this->propContractCounter++;
            $frame[$key] = $tempName;

            $callArgs = [
                new Node\Arg(new Node\Expr\Variable($varName)),
                new Node\Arg(new Node\Scalar\String_($propName)),
                new Node\Arg(new Node\Expr\ConstFetch(new Node\Name($isAppend ? 'true' : 'false'))),
            ];

            if ($trustSpec !== null) {
                $callArgs[] = new Node\Arg($this->buildLoopTrustHintAst($trustSpec, $hasThisAvailable));
            }

            $scopeClassExpr = $this->resolvePropertyScopeClassExpr($propName);
            if ($scopeClassExpr !== null) {
                if ($trustSpec === null) {
                    $callArgs[] = new Node\Arg(new Node\Expr\ConstFetch(new Node\Name('null')));
                }
                $callArgs[] = new Node\Arg($scopeClassExpr);
            }

            $opCall = new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'getFastPropDimOp',
                $callArgs
            );

            $rhsExpr = ($varName === 'this' && $hasThisAvailable)
                ? $opCall
                : new Node\Expr\Ternary(
                    new Node\Expr\Isset_([new Node\Expr\Variable($varName)]),
                    $opCall,
                    new Node\Expr\ConstFetch(new Node\Name('null'))
                );

            $stmt = new Node\Stmt\Expression(
                new Node\Expr\Assign(new Node\Expr\Variable($tempName), $rhsExpr)
            );
            $stmt->setAttribute('typephp_injected', true);
            $initStmts[] = $stmt;
        }

        $this->hoistedPropContractsStack[] = $frame;
        $this->pendingLoopHoistStmtsStack[] = $initStmts;

        if ($loop instanceof Node\Stmt\Foreach_ && ! $loop->byRef && $frame !== [] && self::isSimpleFastLoopCandidate($loop)) {
            /** @var array<string, true> $propPairs */
            $propPairs = array_fill_keys(array_keys($frame), true);
            $this->pendingFastLoopStack[] = [
                'cleanLoop' => self::cloneForeachClean($loop),
                'tempVars' => array_values($frame),
                'propPairs' => $propPairs,
            ];
        } else {
            $this->pendingFastLoopStack[] = null;
        }
    }

    /**
     * Checks whether a Foreach_ loop is small and free of control-flow or contract constructs
     * that would prevent cloning it as a zero-check fast path.
     */
    private static function isSimpleFastLoopCandidate(Node\Stmt\Foreach_ $loop): bool
    {
        if ($loop->stmts === [] || \count($loop->stmts) > 10) {
            return false;
        }

        $visitor = new class () extends NodeVisitorAbstract {
            public bool $disqualified = false;

            public function enterNode(Node $n): ?int
            {
                if ($this->disqualified) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                $doc = $n->getDocComment();
                if ($doc !== null && (str_contains($doc->getText(), '@var') || str_contains($doc->getText(), '@typephp') || str_contains($doc->getText(), 'template-bind'))) {
                    $this->disqualified = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if (
                    $n instanceof Node\Expr\Closure
                    || $n instanceof Node\Expr\ArrowFunction
                    || $n instanceof Node\Stmt\Function_
                    || $n instanceof Node\Stmt\ClassMethod
                    || $n instanceof Node\Stmt\Class_
                    || $n instanceof Node\Expr\Yield_
                    || $n instanceof Node\Expr\YieldFrom
                    || $n instanceof Node\Stmt\Return_
                    || $n instanceof Node\Expr\Throw_
                    || $n instanceof Node\Stmt\TryCatch
                    || $n instanceof Node\Stmt\Goto_
                    || $n instanceof Node\Stmt\Label
                    || $n instanceof Node\Expr\Eval_
                    || $n instanceof Node\Expr\Include_
                    || $n instanceof Node\Stmt\Unset_
                    || $n instanceof Node\Expr\New_
                    || $n instanceof Node\Expr\Clone_
                    || $n instanceof Node\Stmt\Foreach_
                    || $n instanceof Node\Stmt\For_
                    || $n instanceof Node\Stmt\While_
                    || $n instanceof Node\Stmt\Do_
                    || ($n instanceof Node\Stmt\Break_ && $n->num !== null)
                    || ($n instanceof Node\Stmt\Continue_ && $n->num !== null)
                ) {
                    $this->disqualified = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse([$loop->expr, ...$loop->stmts]);

        return ! $visitor->disqualified;
    }

    /**
     * Deep-clones a Foreach_ statement and strips attributes/comments for clean single-line fast-loop emission.
     */
    private static function cloneForeachClean(Node\Stmt\Foreach_ $loop): Node\Stmt\Foreach_
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new \PhpParser\NodeVisitor\CloningVisitor());
        $traverser->addVisitor(new class () extends NodeVisitorAbstract {
            public function enterNode(Node $n): ?int
            {
                $n->setAttributes([]);

                return null;
            }
        });

        /** @var array<Node> $cloned */
        $cloned = $traverser->traverse([$loop]);
        /** @var Node\Stmt\Foreach_ $result */
        $result = $cloned[0];

        return $result;
    }

    /**
     * Verifies post-transformation that every TypePHP runtime call inside `$loop` is solely
     * a hoisted `checkPropertyDimAssign` matching one of `$propPairs` (and at least one exists).
     *
     * @param array<string, true> $propPairs
     */
    private static function onlyHasHoistedPropDimChecks(Node\Stmt\Foreach_ $loop, array $propPairs): bool
    {
        $exprVisitor = new class () extends NodeVisitorAbstract {
            public bool $hasTypephp = false;

            public function enterNode(Node $n): ?int
            {
                if ($this->hasTypephp) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }
                if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && str_starts_with(ltrim($n->name->toString(), '\\'), 'TypePHP\\')) {
                    $this->hasTypephp = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }
                if (($n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\New_) && $n->class instanceof Node\Name && str_starts_with(ltrim($n->class->toString(), '\\'), 'TypePHP\\')) {
                    $this->hasTypephp = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        $exprTraverser = new NodeTraverser();
        $exprTraverser->addVisitor($exprVisitor);
        $exprTraverser->traverse([$loop->expr]);
        if ($exprVisitor->hasTypephp) {
            return false;
        }

        $bodyVisitor = new class ($propPairs) extends NodeVisitorAbstract {
            public bool $disqualified = false;

            public int $hoistedDimChecks = 0;

            /**
             * @param array<string, true> $propPairs
             */
            public function __construct(private array $propPairs)
            {
            }

            public function enterNode(Node $n): ?int
            {
                if ($this->disqualified) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name) {
                    $name = ltrim($n->name->toString(), '\\');
                    if (str_starts_with($name, 'TypePHP\\')) {
                        if ($name === 'TypePHP\\Internal\\RuntimeTypeChecker::checkPropertyDimAssign') {
                            if (! $this->isMatchingDimCheckCall($n)) {
                                $this->disqualified = true;

                                return NodeTraverser::STOP_TRAVERSAL;
                            }
                            $this->hoistedDimChecks++;
                        } elseif ($name !== 'TypePHP\\Internal\\Diagnostic\\ErrorFactory::prepareException') {
                            $this->disqualified = true;

                            return NodeTraverser::STOP_TRAVERSAL;
                        }
                    }
                } elseif ($n instanceof Node\Expr\StaticCall && $n->class instanceof Node\Name) {
                    $cls = ltrim($n->class->toString(), '\\');
                    if (str_starts_with($cls, 'TypePHP\\')) {
                        $mName = $n->name instanceof Node\Identifier ? $n->name->toString() : '';
                        if ($cls === 'TypePHP\\Internal\\RuntimeTypeChecker' && $mName === 'checkPropertyDimAssign') {
                            if (! $this->isMatchingDimCheckCall($n)) {
                                $this->disqualified = true;

                                return NodeTraverser::STOP_TRAVERSAL;
                            }
                            $this->hoistedDimChecks++;
                        } elseif (! ($cls === 'TypePHP\\Internal\\Diagnostic\\ErrorFactory' && $mName === 'prepareException')) {
                            $this->disqualified = true;

                            return NodeTraverser::STOP_TRAVERSAL;
                        }
                    }
                } elseif ($n instanceof Node\Expr\New_ && $n->class instanceof Node\Name) {
                    $cls = ltrim($n->class->toString(), '\\');
                    if (str_starts_with($cls, 'TypePHP\\') && $cls !== 'TypePHP\\Exception\\TypeError') {
                        $this->disqualified = true;

                        return NodeTraverser::STOP_TRAVERSAL;
                    }
                }

                return null;
            }

            private function isMatchingDimCheckCall(Node\Expr\FuncCall|Node\Expr\StaticCall $call): bool
            {
                if ($call->isFirstClassCallable()) {
                    return false;
                }
                $args = $call->getArgs();
                if (! isset($args[0], $args[1], $args[2])) {
                    return false;
                }
                if (! ($args[0]->value instanceof Node\Expr\Variable) || ! \is_string($args[0]->value->name)) {
                    return false;
                }
                if (! ($args[1]->value instanceof Node\Scalar\String_)) {
                    return false;
                }

                $isAppend = ($args[2]->value instanceof Node\Expr\ConstFetch && strtolower($args[2]->value->name->toString()) === 'null') ? '1' : '0';

                return isset($this->propPairs[$args[0]->value->name . '->' . $args[1]->value->value . ':' . $isAppend]);
            }
        };

        $bodyTraverser = new NodeTraverser();
        $bodyTraverser->addVisitor($bodyVisitor);
        $bodyTraverser->traverse($loop->stmts);

        return ! $bodyVisitor->disqualified && $bodyVisitor->hoistedDimChecks > 0;
    }

    /**
     * @param array{
     *     sourceParam: ?string,
     *     valMode: ?string,
     *     nonRefGuards: list<array{0: string, 1: string, 2: int}>,
     *     dimSource: array{0: string, 1: string}|string|null
     * } $trustSpec
     */
    private function buildLoopTrustHintAst(array $trustSpec, bool $hasThisAvailable): Node\Expr\Array_
    {
        $nullConst = static fn (): Node\Expr\ConstFetch => new Node\Expr\ConstFetch(new Node\Name('null'));

        $funcExpr = $this->methodStack !== []
            ? new Node\Scalar\MagicConst\Method()
            : ($this->functionStack !== [] ? new Node\Scalar\MagicConst\Function_() : new Node\Scalar\String_(''));

        $thisOrClassExpr = $hasThisAvailable
            ? new Node\Expr\Variable('this')
            : ($this->classStack !== [] && $this->methodStack !== []
                ? new Node\Expr\ClassConstFetch(new Node\Name('static'), 'class')
                : $nullConst());

        $sourceParamExpr = $trustSpec['sourceParam'] !== null
            ? new Node\Scalar\String_($trustSpec['sourceParam'])
            : $nullConst();

        $sourceValExpr = $trustSpec['sourceParam'] !== null
            ? new Node\Expr\Variable($trustSpec['sourceParam'])
            : $nullConst();

        $valModeExpr = $trustSpec['valMode'] !== null
            ? new Node\Scalar\String_($trustSpec['valMode'])
            : $nullConst();

        $guardItems = [];
        foreach ($trustSpec['nonRefGuards'] as [$gCls, $gMethod, $gIdx]) {
            $guardItems[] = new Node\ArrayItem(
                new Node\Expr\Array_([
                    new Node\ArrayItem(new Node\Scalar\String_($gCls)),
                    new Node\ArrayItem(new Node\Scalar\String_($gMethod)),
                    new Node\ArrayItem(new Node\Scalar\LNumber($gIdx)),
                ])
            );
        }

        $dimSource = $trustSpec['dimSource'];
        if (\is_array($dimSource)) {
            $dimSourceExpr = new Node\Expr\Array_([
                new Node\ArrayItem(new Node\Scalar\String_($dimSource[0])),
                new Node\ArrayItem(new Node\Scalar\String_($dimSource[1])),
            ]);
        } elseif (\is_string($dimSource)) {
            $dimSourceExpr = new Node\Scalar\String_($dimSource);
        } else {
            $dimSourceExpr = $nullConst();
        }

        return new Node\Expr\Array_([
            new Node\ArrayItem($funcExpr),
            new Node\ArrayItem($thisOrClassExpr),
            new Node\ArrayItem($sourceParamExpr),
            new Node\ArrayItem($sourceValExpr),
            new Node\ArrayItem($valModeExpr),
            new Node\ArrayItem(new Node\Expr\Array_($guardItems)),
            new Node\ArrayItem($dimSourceExpr),
        ]);
    }

    /**
     * @return ?array{0: string, 1: string}
     */
    private function resolveSafeStaticCallTarget(Node\Expr\StaticCall $call): ?array
    {
        if (! ($call->class instanceof Node\Name) || ! ($call->name instanceof Node\Identifier)) {
            return null;
        }

        $rawClass = $call->class->toString();
        $lower = strtolower($rawClass);
        if ($lower === 'static' || $lower === 'parent') {
            return null;
        }

        $fqcn = $this->resolveClassNameFromNode($call->class);
        if ($fqcn === null || $fqcn === '') {
            return null;
        }

        return [$fqcn, $call->name->toString()];
    }

    /**
     * @return list<Node\Stmt\Expression>
     */
    private function leaveLoopPropContractHoist(): array
    {
        array_pop($this->hoistedPropContractsStack);

        return array_pop($this->pendingLoopHoistStmtsStack) ?? [];
    }

    private function findHoistedPropContract(string $varName, string $propName, bool $isAppend): ?string
    {
        $key = $varName . '->' . $propName . ':' . ($isAppend ? '1' : '0');
        for ($i = \count($this->hoistedPropContractsStack) - 1; $i >= 0; $i--) {
            $frame = $this->hoistedPropContractsStack[$i];
            if (isset($frame[$key])) {
                return $frame[$key];
            }
            if (isset($frame[''])) {
                break;
            }
        }

        return null;
    }

    /**
     * Scans a loop to find loop-invariant 1-level property-dim write targets ($obj->prop[$k] = $v or $obj->prop[] = $v)
     * safe to hoist before the loop, plus optional trust metadata for foreach-source and static-call dim proofs.
     *
     * @return array<string, array{
     *     0: string,
     *     1: string,
     *     2: bool,
     *     3: ?array{
     *         sourceParam: ?string,
     *         valMode: ?string,
     *         nonRefGuards: list<array{0: string, 1: string, 2: int}>,
     *         dimSource: array{0: string, 1: string}|string|null
     *     }
     * }>
     */
    private function collectHoistableLoopPropDims(
        Node\Stmt\Foreach_|Node\Stmt\For_|Node\Stmt\While_|Node\Stmt\Do_ $loop,
        ?string $sourceParamName = null,
        ?string $loopValVar = null,
        ?string $loopKeyVar = null
    ): array {
        /** @var array<string, array{0: string, 1: string, 2: int}> $topLevelStaticLocalDefs varName => [fqcn, method, stmtIdx] */
        $topLevelStaticLocalDefs = [];
        /** @var array<string, int> $topLevelVarWriteCount */
        $topLevelVarWriteCount = [];
        foreach ($loop->stmts as $stmtIdx => $stmt) {
            if (
                $stmt instanceof Node\Stmt\Expression
                && $stmt->expr instanceof Node\Expr\Assign
                && $stmt->expr->var instanceof Node\Expr\Variable
                && \is_string($stmt->expr->var->name)
                && $stmt->expr->expr instanceof Node\Expr\StaticCall
            ) {
                $defName = $stmt->expr->var->name;
                $topLevelVarWriteCount[$defName] = ($topLevelVarWriteCount[$defName] ?? 0) + 1;
                if ($defName !== $loopValVar && $defName !== $loopKeyVar) {
                    $target = $this->resolveSafeStaticCallTarget($stmt->expr->expr);
                    if ($target !== null) {
                        $topLevelStaticLocalDefs[$defName] = [$target[0], $target[1], (int) $stmtIdx];
                    }
                }
            }
        }
        foreach ($topLevelVarWriteCount as $defName => $cnt) {
            if ($cnt > 1) {
                unset($topLevelStaticLocalDefs[$defName]);
            }
        }

        $resolveStaticTarget = fn (Node\Expr\StaticCall $c): ?array => $this->resolveSafeStaticCallTarget($c);
        /** @var \SplObjectStorage<Node\Expr\Assign, int> $topLevelStmtIndexByAssign */
        $topLevelStmtIndexByAssign = new \SplObjectStorage();
        foreach ($loop->stmts as $stmtIdx => $stmt) {
            if ($stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Node\Expr\Assign) {
                $topLevelStmtIndexByAssign[$stmt->expr] = (int) $stmtIdx;
            }
        }

        $visitor = new class (
            $loopValVar,
            $loopKeyVar,
            $topLevelStaticLocalDefs,
            $topLevelStmtIndexByAssign,
            $resolveStaticTarget
        ) extends NodeVisitorAbstract {
            /**
             * @var array<string, array{0: string, 1: string, 2: bool}>
             */
            public array $candidates = [];

            /**
             * @var array<string, true>
             */
            public array $disqualifiedVars = [];

            /**
             * @var array<string, true>
             */
            public array $disqualifiedProps = [];

            /**
             * @var array<string, true>
             */
            public array $unsetDimProps = [];

            /**
             * @var array<string, true>
             */
            public array $loopVarDisqualified = [];

            /**
             * @var array<string, array<string, array{0: string, 1: string, 2: int}>>
             */
            public array $loopVarCallGuards = [];

            /**
             * @var array<string, true>
             */
            public array $invalidLocalDimDefs = [];

            /**
             * @var array<string, list<array{val: ?string, dim: array{0: string, 1: string}|string|null, dimDefVar: ?string}>>
             */
            public array $candidateWrites = [];

            public bool $disqualifyAll = false;

            public bool $hasNonStaticClosure = false;

            /**
             * @param array<string, array{0: string, 1: string, 2: int}> $topLevelStaticLocalDefs
             * @param \SplObjectStorage<Node\Expr\Assign, int> $topLevelStmtIndexByAssign
             * @param \Closure(Node\Expr\StaticCall): ?array{0: string, 1: string} $resolveStaticTarget
             */
            public function __construct(
                private ?string $loopValVar,
                private ?string $loopKeyVar,
                private array $topLevelStaticLocalDefs,
                private \SplObjectStorage $topLevelStmtIndexByAssign,
                private \Closure $resolveStaticTarget
            ) {
            }

            public function enterNode(Node $n): ?int
            {
                if ($this->disqualifyAll) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if ($n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod || $n instanceof Node\Stmt\Class_) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction) {
                    if (! $n->static) {
                        $this->hasNonStaticClosure = true;
                    }
                    if ($n instanceof Node\Expr\Closure) {
                        foreach ($n->uses as $u) {
                            if ($u->byRef && \is_string($u->var->name)) {
                                $this->disqualifiedVars[$u->var->name] = true;
                                $this->markTrackedVarMutated($u->var->name);
                            }
                        }
                    }

                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($n instanceof Node\Expr\Eval_ || $n instanceof Node\Expr\Include_) {
                    $this->disqualifyAll = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if ($n instanceof Node\Expr\Assign) {
                    $topLevelIdx = isset($this->topLevelStmtIndexByAssign[$n]) ? $this->topLevelStmtIndexByAssign[$n] : null;
                    $isTopLevelDef = $n->var instanceof Node\Expr\Variable
                        && \is_string($n->var->name)
                        && isset($this->topLevelStaticLocalDefs[$n->var->name])
                        && $topLevelIdx === $this->topLevelStaticLocalDefs[$n->var->name][2];

                    $this->recordWriteTarget($n->var, $n->expr, true, $isTopLevelDef, $topLevelIdx);
                } elseif ($n instanceof Node\Expr\AssignOp) {
                    $this->recordWriteTarget($n->var, $n->expr, false, false, null);
                } elseif ($n instanceof Node\Expr\AssignRef) {
                    $this->recordRefTarget($n->var);
                    $this->recordRefTarget($n->expr);
                } elseif (
                    $n instanceof Node\Expr\PreInc
                    || $n instanceof Node\Expr\PostInc
                    || $n instanceof Node\Expr\PreDec
                    || $n instanceof Node\Expr\PostDec
                ) {
                    $this->recordWriteTarget($n->var, null, false, false, null);
                } elseif ($n instanceof Node\Stmt\Unset_) {
                    foreach ($n->vars as $v) {
                        if ($v instanceof Node\Expr\Variable) {
                            $this->disqualifyVarNode($v);
                        } elseif (
                            $v instanceof Node\Expr\PropertyFetch
                            && $v->var instanceof Node\Expr\Variable
                            && \is_string($v->var->name)
                            && $v->name instanceof Node\Identifier
                        ) {
                            $this->disqualifiedProps[$v->var->name . '->' . $v->name->toString()] = true;
                        } elseif ($v instanceof Node\Expr\ArrayDimFetch) {
                            $curr = $v;
                            while ($curr instanceof Node\Expr\ArrayDimFetch) {
                                $curr = $curr->var;
                            }
                            if (
                                $curr instanceof Node\Expr\PropertyFetch
                                && $curr->var instanceof Node\Expr\Variable
                                && \is_string($curr->var->name)
                                && $curr->name instanceof Node\Identifier
                            ) {
                                $this->unsetDimProps[$curr->var->name . '->' . $curr->name->toString()] = true;
                            }
                        }
                    }
                } elseif ($n instanceof Node\Stmt\Foreach_) {
                    $this->disqualifyAssignedTarget($n->valueVar);
                    if ($n->keyVar !== null) {
                        $this->disqualifyAssignedTarget($n->keyVar);
                    }
                    if ($n->byRef) {
                        $this->recordRefTarget($n->expr);
                    }
                } elseif ($n instanceof Node\Stmt\Catch_) {
                    if ($n->var !== null && \is_string($n->var->name)) {
                        $this->disqualifiedVars[$n->var->name] = true;
                        $this->markTrackedVarMutated($n->var->name);
                    }
                } elseif ($n instanceof Node\Stmt\Static_) {
                    foreach ($n->vars as $sv) {
                        if (\is_string($sv->var->name)) {
                            $this->disqualifiedVars[$sv->var->name] = true;
                            $this->markTrackedVarMutated($sv->var->name);
                        }
                    }
                } elseif ($n instanceof Node\Stmt\Global_) {
                    foreach ($n->vars as $gv) {
                        $this->disqualifyAssignedTarget($gv);
                    }
                } elseif ($n instanceof Node\ArrayItem && $n->byRef) {
                    $this->recordRefTarget($n->value);
                } elseif ($n instanceof Node\Expr\CallLike) {
                    if ($n instanceof Node\Expr\StaticCall && $n->class instanceof Node\Name) {
                        $cls = ltrim($n->class->toString(), '\\');
                        if ($cls === 'TypePHP\Internal\RuntimeTypeChecker') {
                            return null;
                        }
                        if (
                            $cls === 'TypePHP\Internal\Util\Config'
                            || $cls === 'TypePHP\TypePHP'
                            || str_ends_with($cls, '\Config')
                            || str_ends_with($cls, '\TypePHP')
                        ) {
                            $this->disqualifyAll = true;

                            return NodeTraverser::STOP_TRAVERSAL;
                        }
                    }

                    if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name) {
                        $fnLower = strtolower($n->name->getLast());
                        if ($fnLower === 'extract') {
                            $this->disqualifyAll = true;

                            return NodeTraverser::STOP_TRAVERSAL;
                        }
                    }

                    if ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall) {
                        if ($n->var instanceof Node\Expr\Variable && \is_string($n->var->name)) {
                            $this->disqualifiedVars[$n->var->name] = true;
                            $this->markTrackedVarMutated($n->var->name);
                        }
                    }

                    $staticCallTarget = ($n instanceof Node\Expr\StaticCall)
                        ? ($this->resolveStaticTarget)($n)
                        : null;

                    if (! $n->isFirstClassCallable()) {
                        $argIdx = 0;
                        foreach ($n->getArgs() as $arg) {
                            if ($arg instanceof Node\Arg) {
                                $val = $arg->value;
                                if ($val instanceof Node\Expr\Variable && \is_string($val->name)) {
                                    $vName = $val->name;
                                    $this->disqualifiedVars[$vName] = true;

                                    if (isset($this->topLevelStaticLocalDefs[$vName])) {
                                        $this->invalidLocalDimDefs[$vName] = true;
                                    }

                                    if ($vName === $this->loopValVar || $vName === $this->loopKeyVar) {
                                        if ($staticCallTarget !== null && ! $arg->unpack && $arg->name === null) {
                                            $gKey = $staticCallTarget[0] . '::' . $staticCallTarget[1] . ':' . $argIdx;
                                            $this->loopVarCallGuards[$vName][$gKey] = [$staticCallTarget[0], $staticCallTarget[1], $argIdx];
                                        } else {
                                            $this->loopVarDisqualified[$vName] = true;
                                        }
                                    }
                                } elseif (
                                    $val instanceof Node\Expr\PropertyFetch
                                    && $val->var instanceof Node\Expr\Variable
                                    && \is_string($val->var->name)
                                    && $val->name instanceof Node\Identifier
                                ) {
                                    $this->disqualifiedProps[$val->var->name . '->' . $val->name->toString()] = true;
                                }
                            }
                            $argIdx++;
                        }
                    }
                }

                return null;
            }

            private function markTrackedVarMutated(string $varName): void
            {
                if ($varName === $this->loopValVar || $varName === $this->loopKeyVar) {
                    $this->loopVarDisqualified[$varName] = true;
                }
                if (isset($this->topLevelStaticLocalDefs[$varName])) {
                    $this->invalidLocalDimDefs[$varName] = true;
                }
            }

            private function recordWriteTarget(
                Node\Expr $target,
                ?Node\Expr $rhsExpr,
                bool $isPlainAssign,
                bool $isTopLevelDef,
                ?int $topLevelStmtIdx
            ): void {
                if (
                    $target instanceof Node\Expr\ArrayDimFetch
                    && $target->var instanceof Node\Expr\PropertyFetch
                    && $target->var->var instanceof Node\Expr\Variable
                    && \is_string($target->var->var->name)
                    && $target->var->name instanceof Node\Identifier
                ) {
                    $varName = $target->var->var->name;
                    $propName = $target->var->name->toString();
                    $isAppend = ($target->dim === null);
                    $key = $varName . '->' . $propName . ':' . ($isAppend ? '1' : '0');
                    $this->candidates[$key] = [$varName, $propName, $isAppend];

                    $valMode = null;
                    if ($isPlainAssign && $rhsExpr instanceof Node\Expr\Variable && \is_string($rhsExpr->name)) {
                        if ($this->loopValVar !== null && $rhsExpr->name === $this->loopValVar) {
                            $valMode = 'val';
                        } elseif ($this->loopKeyVar !== null && $rhsExpr->name === $this->loopKeyVar) {
                            $valMode = 'key';
                        }
                    }

                    $dimSource = null;
                    $dimDefVar = null;
                    if (! $isAppend && $target->dim !== null) {
                        if ($target->dim instanceof Node\Expr\StaticCall) {
                            $dimSource = ($this->resolveStaticTarget)($target->dim);
                        } elseif ($target->dim instanceof Node\Expr\Variable && \is_string($target->dim->name)) {
                            $dimVarName = $target->dim->name;
                            if (
                                isset($this->topLevelStaticLocalDefs[$dimVarName])
                                && $topLevelStmtIdx !== null
                                && $this->topLevelStaticLocalDefs[$dimVarName][2] < $topLevelStmtIdx
                            ) {
                                $dimSource = [
                                    $this->topLevelStaticLocalDefs[$dimVarName][0],
                                    $this->topLevelStaticLocalDefs[$dimVarName][1],
                                ];
                                $dimDefVar = $dimVarName;
                            } elseif ($this->loopKeyVar !== null && $dimVarName === $this->loopKeyVar) {
                                $dimSource = 'key';
                            }
                        }
                    }

                    $this->candidateWrites[$key][] = [
                        'val' => $valMode,
                        'dim' => $dimSource,
                        'dimDefVar' => $dimDefVar,
                    ];

                    return;
                }

                if (
                    $target instanceof Node\Expr\PropertyFetch
                    && $target->var instanceof Node\Expr\Variable
                    && \is_string($target->var->name)
                    && $target->name instanceof Node\Identifier
                ) {
                    $this->disqualifiedProps[$target->var->name . '->' . $target->name->toString()] = true;

                    return;
                }

                if ($isTopLevelDef) {
                    if ($target instanceof Node\Expr\Variable && \is_string($target->name)) {
                        $this->disqualifiedVars[$target->name] = true;
                    }

                    return;
                }

                $this->disqualifyAssignedTarget($target);
            }

            private function recordRefTarget(Node $target): void
            {
                if (
                    $target instanceof Node\Expr\PropertyFetch
                    && $target->var instanceof Node\Expr\Variable
                    && \is_string($target->var->name)
                    && $target->name instanceof Node\Identifier
                ) {
                    $this->disqualifiedProps[$target->var->name . '->' . $target->name->toString()] = true;

                    return;
                }

                $this->disqualifyAssignedTarget($target);
            }

            private function disqualifyAssignedTarget(Node $target): void
            {
                if ($target instanceof Node\Expr\Variable) {
                    $this->disqualifyVarNode($target);
                } elseif ($target instanceof Node\Expr\Array_ || $target instanceof Node\Expr\List_) {
                    foreach ($target->items as $item) {
                        if ($item !== null) {
                            $this->disqualifyAssignedTarget($item->value);
                        }
                    }
                }
            }

            private function disqualifyVarNode(Node\Expr\Variable $var): void
            {
                if (\is_string($var->name)) {
                    $this->disqualifiedVars[$var->name] = true;
                    $this->markTrackedVarMutated($var->name);
                } else {
                    $this->disqualifyAll = true;
                }
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);

        /** @var list<Node> $nodesToScan */
        $nodesToScan = [...$loop->stmts];
        if ($loop instanceof Node\Stmt\Foreach_) {
            $nodesToScan[] = $loop->expr;
            if ($loop->keyVar !== null) {
                $visitor->disqualifiedVars += self::extractVarNamesFromTarget($loop->keyVar);
            }
            $visitor->disqualifiedVars += self::extractVarNamesFromTarget($loop->valueVar);
        } elseif ($loop instanceof Node\Stmt\For_) {
            foreach ($loop->init as $e) {
                $nodesToScan[] = $e;
            }
            foreach ($loop->cond as $e) {
                $nodesToScan[] = $e;
            }
            foreach ($loop->loop as $e) {
                $nodesToScan[] = $e;
            }
        } else {
            $nodesToScan[] = $loop->cond;
        }

        $traverser->traverse($nodesToScan);

        if ($visitor->disqualifyAll || $visitor->candidates === []) {
            return [];
        }

        /** @var array<string, array{0: string, 1: string, 2: bool, 3: ?array{sourceParam: ?string, valMode: ?string, nonRefGuards: list<array{0: string, 1: string, 2: int}>, dimSource: array{0: string, 1: string}|string|null}}> $filtered */
        $filtered = [];
        foreach ($visitor->candidates as $key => [$varName, $propName, $isAppend]) {
            if (isset($visitor->disqualifiedVars[$varName])) {
                continue;
            }
            if ($varName === 'this' && $visitor->hasNonStaticClosure) {
                continue;
            }

            $propKey = $varName . '->' . $propName;
            if (isset($visitor->disqualifiedProps[$propKey])) {
                continue;
            }
            if ($isAppend && isset($visitor->unsetDimProps[$propKey])) {
                continue;
            }

            if ($varName === 'this' && $this->classStack !== []) {
                $classInfo = end($this->classStack);
                if (
                    isset($classInfo['unannotatedPrivateProps'][$propName])
                    || isset($classInfo['unannotatedFinalProps'][$propName])
                ) {
                    continue;
                }
            }

            if ($this->scopeManager->getRefAliasConstraints($varName) !== []) {
                continue;
            }

            $explicitVarType = $this->scopeManager->getExplicitVarType($varName);
            if ($explicitVarType !== null && str_contains($explicitVarType, '{')) {
                continue;
            }

            $trustSpec = null;
            $writes = $visitor->candidateWrites[$key] ?? [];
            if ($writes !== []) {
                $agreedValMode = $writes[0]['val'];
                $agreedDimSource = $writes[0]['dim'];
                foreach ($writes as $w) {
                    if ($w['val'] !== $agreedValMode) {
                        $agreedValMode = null;
                    }
                    if ($w['dimDefVar'] !== null && isset($visitor->invalidLocalDimDefs[$w['dimDefVar']])) {
                        $agreedDimSource = null;
                    } elseif ($w['dim'] !== $agreedDimSource) {
                        $agreedDimSource = null;
                    }
                }

                if ($sourceParamName === null) {
                    $agreedValMode = null;
                    if ($agreedDimSource === 'key') {
                        $agreedDimSource = null;
                    }
                }

                /** @var array<string, array{0: string, 1: string, 2: int}> $guards */
                $guards = [];
                if ($agreedValMode !== null) {
                    $valTrackedVar = ($agreedValMode === 'val') ? $loopValVar : $loopKeyVar;
                    if ($valTrackedVar === null || isset($visitor->loopVarDisqualified[$valTrackedVar])) {
                        $agreedValMode = null;
                    } elseif (isset($visitor->loopVarCallGuards[$valTrackedVar])) {
                        $guards += $visitor->loopVarCallGuards[$valTrackedVar];
                    }
                }

                if ($agreedDimSource === 'key') {
                    if ($loopKeyVar === null || isset($visitor->loopVarDisqualified[$loopKeyVar])) {
                        $agreedDimSource = null;
                    } elseif (isset($visitor->loopVarCallGuards[$loopKeyVar])) {
                        $guards += $visitor->loopVarCallGuards[$loopKeyVar];
                    }
                }

                if ($agreedValMode !== null || $agreedDimSource !== null) {
                    $trustSpec = [
                        'sourceParam' => ($agreedValMode !== null || $agreedDimSource === 'key') ? $sourceParamName : null,
                        'valMode' => $agreedValMode,
                        'nonRefGuards' => array_values($guards),
                        'dimSource' => $agreedDimSource,
                    ];
                }
            }

            $filtered[$key] = [$varName, $propName, $isAppend, $trustSpec];
        }

        return $filtered;
    }

    /**
     * @return array<string, true>
     */
    private static function extractVarNamesFromTarget(Node $target): array
    {
        if ($target instanceof Node\Expr\Variable && \is_string($target->name)) {
            return [$target->name => true];
        }

        if ($target instanceof Node\Expr\Array_ || $target instanceof Node\Expr\List_) {
            $names = [];
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $names += self::extractVarNamesFromTarget($item->value);
                }
            }

            return $names;
        }

        return [];
    }

    private function hoistedPropDimNeedsKeyHoist(Node\Expr $target, Node\Expr $rhsExpr): bool
    {
        if (
            ! ($target instanceof Node\Expr\ArrayDimFetch)
            || $target->dim === null
            || ! ($target->var instanceof Node\Expr\PropertyFetch)
            || ! ($target->var->var instanceof Node\Expr\Variable)
            || ! \is_string($target->var->var->name)
            || ! ($target->var->name instanceof Node\Identifier)
        ) {
            return false;
        }

        if ($this->findHoistedPropContract($target->var->var->name, $target->var->name->toString(), false) === null) {
            return false;
        }

        if (! self::isTrivialPureDimExpr($target->dim)) {
            return true;
        }

        return $target->dim instanceof Node\Expr\Variable && $this->targetHasSideEffects($rhsExpr);
    }

    private static function isTrivialPureDimExpr(Node\Expr $expr): bool
    {
        return ($expr instanceof Node\Expr\Variable && \is_string($expr->name))
            || $expr instanceof Node\Scalar\LNumber
            || $expr instanceof Node\Scalar\String_;
    }

    private static function isTrivialPureValueExpr(Node\Expr $expr): bool
    {
        return ($expr instanceof Node\Expr\Variable && \is_string($expr->name))
            || $expr instanceof Node\Scalar\LNumber
            || $expr instanceof Node\Scalar\DNumber
            || $expr instanceof Node\Scalar\String_
            || ($expr instanceof Node\Expr\ConstFetch && \in_array(strtolower($expr->name->toString()), ['true', 'false', 'null'], true));
    }

    private function buildHoistedPropDimGuardExpr(
        string $hoistVarName,
        Node\Expr\Variable $targetExpr,
        string $propName,
        ?Node\Expr $dimExpr,
        Node\Expr $valueExpr,
        int $line
    ): Node\Expr\Ternary {
        $dimArg = $dimExpr !== null ? clone $dimExpr : new Node\Expr\ConstFetch(new Node\Name('null'));

        if (self::isTrivialPureValueExpr($valueExpr)) {
            $inlineCond = self::buildInlinePropDimMatchExpr($hoistVarName, $dimExpr, $valueExpr);
            $slowCall = NodeBuilder::createPropertyDimAssignCheckCall($targetExpr, $propName, $dimArg, $valueExpr, $this->resolvePropertyScopeClassExpr($propName));
            $slowExpr = NodeBuilder::createTernaryThrowExpr($slowCall, $line);

            return new Node\Expr\Ternary($inlineCond, clone $valueExpr, $slowExpr);
        }

        $vTemp = new Node\Expr\Variable('__typephpVal' . $this->hoistTempCounter++);
        $inlineCond = self::buildInlinePropDimMatchExpr($hoistVarName, $dimExpr, clone $vTemp);
        $slowCall = NodeBuilder::createPropertyDimAssignCheckCall($targetExpr, $propName, $dimArg, clone $vTemp, $this->resolvePropertyScopeClassExpr($propName));
        $slowExpr = NodeBuilder::createTernaryThrowExpr($slowCall, $line);

        $assignAndFalse = new Node\Expr\BinaryOp\BooleanAnd(
            new Node\Expr\Assign($vTemp, $valueExpr),
            new Node\Expr\ConstFetch(new Node\Name('false'))
        );

        return new Node\Expr\Ternary(
            new Node\Expr\BinaryOp\BooleanOr($assignAndFalse, $inlineCond),
            clone $vTemp,
            $slowExpr
        );
    }

    private static function buildInlinePropDimMatchExpr(
        string $hoistVarName,
        ?Node\Expr $dimExpr,
        Node\Expr $valExpr
    ): Node\Expr {
        $c = static fn (): Node\Expr\Variable => new Node\Expr\Variable($hoistVarName);
        $is = static fn (string $fn, Node\Expr $arg): Node\Expr\FuncCall => new Node\Expr\FuncCall(
            new Node\Name\FullyQualified($fn),
            [new Node\Arg(clone $arg)]
        );
        $or = static fn (Node\Expr $a, Node\Expr $b): Node\Expr\BinaryOp\BooleanOr => new Node\Expr\BinaryOp\BooleanOr($a, $b);
        $and = static fn (Node\Expr $a, Node\Expr $b): Node\Expr\BinaryOp\BooleanAnd => new Node\Expr\BinaryOp\BooleanAnd($a, $b);
        $nullConst = static fn (): Node\Expr\ConstFetch => new Node\Expr\ConstFetch(new Node\Name('null'));

        $valArms = [];
        if ($dimExpr !== null) {
            $valArms[] = new Node\MatchArm([new Node\Scalar\LNumber(0)], new Node\Expr\ConstFetch(new Node\Name('true')));
        }
        $valArms[] = new Node\MatchArm([new Node\Scalar\LNumber(1)], $is('is_int', $valExpr));
        $valArms[] = new Node\MatchArm([new Node\Scalar\LNumber(2)], $is('is_string', $valExpr));
        $valArms[] = new Node\MatchArm([new Node\Scalar\LNumber(3)], $is('is_bool', $valExpr));
        $valArms[] = new Node\MatchArm([new Node\Scalar\LNumber(4)], $or($is('is_float', $valExpr), $is('is_int', $valExpr)));
        $valArms[] = new Node\MatchArm([new Node\Scalar\LNumber(5)], $is('is_object', $valExpr));
        $valArms[] = new Node\MatchArm([new Node\Scalar\LNumber(6)], $is('is_array', $valExpr));
        $valArms[] = new Node\MatchArm([new Node\Scalar\LNumber(7)], $or($is('is_int', $valExpr), $is('is_string', $valExpr)));
        $valArms[] = new Node\MatchArm(
            [new Node\Scalar\LNumber(8)],
            $or(
                $or($or($is('is_string', $valExpr), $is('is_int', $valExpr)), $or($is('is_bool', $valExpr), $is('is_float', $valExpr))),
                $is('is_object', $valExpr)
            )
        );
        $valArms[] = new Node\MatchArm(
            [new Node\Scalar\LNumber(9)],
            $or(new Node\Expr\BinaryOp\Identical(clone $valExpr, $nullConst()), $is('is_int', $valExpr))
        );
        $valArms[] = new Node\MatchArm(
            [new Node\Scalar\LNumber(10)],
            $or(new Node\Expr\BinaryOp\Identical(clone $valExpr, $nullConst()), $is('is_string', $valExpr))
        );
        $valArms[] = new Node\MatchArm(null, new Node\Expr\ConstFetch(new Node\Name('false')));

        $valCond = $dimExpr === null
            ? $c()
            : new Node\Expr\BinaryOp\ShiftRight($c(), new Node\Scalar\LNumber(4));
        $valMatch = new Node\Expr\Match_($valCond, $valArms);
        $valMatch->setAttribute('typephp_inline', true);

        $classCheck = $and(
            $is('is_string', $c()),
            new Node\Expr\Instanceof_(clone $valExpr, $c())
        );

        if ($dimExpr === null) {
            return $or(
                new Node\Expr\BinaryOp\Identical($c(), new Node\Scalar\LNumber(0)),
                new Node\Expr\Ternary($is('is_int', $c()), $valMatch, $classCheck)
            );
        }

        $isArrayKeyDim = $or($is('is_int', $dimExpr), $is('is_string', $dimExpr));

        $keyMatch = new Node\Expr\Match_(
            new Node\Expr\BinaryOp\BitwiseAnd($c(), new Node\Scalar\LNumber(3)),
            [
                new Node\MatchArm([new Node\Scalar\LNumber(0)], new Node\Expr\ConstFetch(new Node\Name('true'))),
                new Node\MatchArm([new Node\Scalar\LNumber(1)], clone $isArrayKeyDim),
                new Node\MatchArm([new Node\Scalar\LNumber(2)], $is('is_int', $dimExpr)),
                new Node\MatchArm([new Node\Scalar\LNumber(3)], $is('is_string', $dimExpr)),
            ]
        );
        $keyMatch->setAttribute('typephp_inline', true);

        $intBranch = $and($keyMatch, $valMatch);
        $elseBranch = $and($classCheck, clone $isArrayKeyDim);

        return $or(
            new Node\Expr\BinaryOp\Identical($c(), new Node\Scalar\LNumber(0)),
            new Node\Expr\Ternary(
                new Node\Expr\BinaryOp\Identical($c(), new Node\Scalar\LNumber(1)),
                $isArrayKeyDim,
                new Node\Expr\Ternary($is('is_int', $c()), $intBranch, $elseBranch)
            )
        );
    }

    /**
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private function wrapMemberAssignCheck(
        Node\Expr $valueExpr,
        Node\Expr $rootExpr,
        array $chain,
        string $typeString,
        string $varName,
        int $line
    ): Node\Expr\Ternary {
        $chainAst = $this->buildChainAst($chain);
        $typeString = $this->expandClosureOnlyAliasesInTypeString($typeString);

        $checkCall = NodeBuilder::createMemberAssignCheckCall(
            $rootExpr,
            $chainAst,
            $valueExpr,
            $typeString,
            $varName,
            $this->getCurrentCallerExpr(),
            $this->getCurrentThisExpr()
        );

        return NodeBuilder::createTernaryThrowExpr($checkCall, $line);
    }

    private function wrapVariableCheck(Node\Expr $expr, string $typeString, string $varName, int $line): Node\Expr\Ternary
    {
        $typeString = $this->expandClosureOnlyAliasesInTypeString($typeString);

        $checkCall = NodeBuilder::createVariableCheckCall(
            $expr,
            $typeString,
            $varName,
            $this->getCurrentCallerExpr(),
            $this->getCurrentThisExpr()
        );

        return NodeBuilder::createTernaryThrowExpr($checkCall, $line);
    }

    private function expandClosureOnlyAliasesInTypeString(string $typeString): string
    {
        if ($this->closureOnlyAliasStack === []) {
            return $typeString;
        }

        $closureAliases = end($this->closureOnlyAliasStack);
        if ($closureAliases === []) {
            return $typeString;
        }

        try {
            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($typeString)));
            $parsed = $typeParser->parse($tokens);
            $substituted = DocblockParser::substituteAliases($parsed, $closureAliases);
            if ($substituted !== $parsed && ! self::containsRecursivePlaceholder($substituted)) {
                return (string) $substituted;
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return $typeString;
    }

    private static function containsRecursivePlaceholder(TypeNode $node): bool
    {
        if ($node instanceof InvalidGenericAliasBoundTypeNode || $node instanceof BoundedAliasTypeNode) {
            return true;
        }

        if ($node instanceof IdentifierTypeNode) {
            return $node->getAttribute('typephp_recursive_alias') !== null
                || $node->getAttribute('typephp_recursive_alias_name') !== null;
        }

        if ($node instanceof ArrayTypeNode || $node instanceof NullableTypeNode) {
            return self::containsRecursivePlaceholder($node->type);
        }

        if ($node instanceof GenericTypeNode) {
            foreach ($node->genericTypes as $gt) {
                if (self::containsRecursivePlaceholder($gt)) {
                    return true;
                }
            }
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $t) {
                if (self::containsRecursivePlaceholder($t)) {
                    return true;
                }
            }
        }

        if ($node instanceof ArrayShapeNode) {
            foreach ($node->items as $item) {
                if (self::containsRecursivePlaceholder($item->valueType)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function resolvePropertyScopeClassExpr(string $propName): ?Node\Expr
    {
        if ($this->classStack === []) {
            return null;
        }

        $classInfo = end($this->classStack);
        if (($classInfo['isFinal'] ?? false) && ! ($classInfo['isTrait'] ?? false)) {
            return null;
        }

        if (
            ($classInfo['isTrait'] ?? false)
            || ($classInfo['hasTraits'] ?? false)
            || isset($classInfo['privateProps'][$propName])
        ) {
            return new Node\Scalar\MagicConst\Class_();
        }

        return null;
    }

    private function wrapPropertyCheck(Node\Expr $valueExpr, Node\Expr $targetExpr, string $propName, int $line): Node\Expr\Ternary
    {
        $isBackingStore = $targetExpr instanceof Node\Expr\Variable
            && $targetExpr->name === 'this'
            && $this->activePropertyHookStack !== []
            && end($this->activePropertyHookStack) === $propName;
        $checkCall = NodeBuilder::createPropertyCheckCall(
            $valueExpr,
            $targetExpr,
            $propName,
            $this->resolvePropertyScopeClassExpr($propName),
            $isBackingStore
        );

        return NodeBuilder::createTernaryThrowExpr($checkCall, $line);
    }

    private function wrapForwardingArrowFunction(Node\Expr\ArrowFunction $node): ?Node\Expr\StaticCall
    {
        if (
            ! Config::isEliminateStaticallyProvenChecksEnabled()
            || ($this->methodStack === [] && $this->functionStack === [])
            || $node->getAttribute('typephp_forwarding_wrapped') === true
            || $node->getAttribute('typephp_injected') === true
            || $node->byRef
            || $node->returnType !== null
            || $node->params === []
            || ! ($node->expr instanceof Node\Expr\FuncCall)
            || $node->expr->isFirstClassCallable()
            || ! ($node->expr->name instanceof Node\Expr\Variable)
            || ! \is_string($node->expr->name->name)
        ) {
            return null;
        }

        $targetVarName = $node->expr->name->name;
        if (
            $targetVarName === 'this'
            || str_starts_with($targetVarName, '__typephp')
            || str_starts_with($targetVarName, '_typephp')
        ) {
            return null;
        }

        /** @var array<string, int> $paramIndexByName */
        $paramIndexByName = [];
        foreach ($node->params as $idx => $param) {
            if (
                $param->byRef
                || $param->variadic
                || $param->type !== null
                || $param->default !== null
                || ! ($param->var instanceof Node\Expr\Variable)
                || ! \is_string($param->var->name)
            ) {
                return null;
            }
            $paramIndexByName[$param->var->name] = $idx;
        }

        if (isset($paramIndexByName[$targetVarName])) {
            return null;
        }

        $argMapItems = [];
        foreach ($node->expr->args as $arg) {
            if (
                ! ($arg instanceof Node\Arg)
                || $arg->byRef
                || $arg->unpack
                || $arg->name !== null
                || ! ($arg->value instanceof Node\Expr\Variable)
                || ! \is_string($arg->value->name)
                || ! isset($paramIndexByName[$arg->value->name])
            ) {
                return null;
            }

            $argMapItems[] = new Node\ArrayItem(new Node\Scalar\LNumber($paramIndexByName[$arg->value->name]));
        }

        if ($argMapItems === []) {
            return null;
        }

        $comments = $node->getComments();
        if ($comments !== []) {
            $node->setAttribute('comments', []);
        }
        $node->setAttribute('typephp_forwarding_wrapped', true);

        $call = new Node\Expr\StaticCall(
            new Node\Name\FullyQualified('TypePHP\Internal\Wrapper\CallableWrapper'),
            'registerForwardingClosure',
            [
                new Node\Arg($node),
                new Node\Arg(new Node\Expr\BinaryOp\Coalesce(
                    new Node\Expr\Variable($targetVarName),
                    new Node\Expr\ConstFetch(new Node\Name('null'))
                )),
                new Node\Arg(new Node\Expr\Array_($argMapItems)),
            ]
        );
        if ($comments !== []) {
            $call->setAttribute('comments', $comments);
        }

        return $call;
    }

    private function wrapClone(Node\Expr\Clone_ $node): ?Node\Expr\FuncCall
    {
        if ($node->getAttribute('typephp_wrapped') === true) {
            return null;
        }

        $node->setAttribute('typephp_wrapped', true);

        $innerClone = new Node\Expr\Clone_(new Node\Expr\Variable('__typephpCloneSrc'));
        $innerClone->setAttribute('typephp_wrapped', true);

        $clonerArrow = new Node\Expr\ArrowFunction([
            'static' => true,
            'params' => [new Node\Param(new Node\Expr\Variable('__typephpCloneSrc'))],
            'expr' => $innerClone,
        ]);

        return new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::executeClone'),
            [
                new Node\Arg($node->expr),
                new Node\Arg($clonerArrow),
            ]
        );
    }

    private function isSoftScopeBoundary(Node $node): bool
    {
        return $node instanceof Node\Expr\ArrowFunction
            || $node instanceof Node\Stmt\Block
            || $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\While_
            || $node instanceof Node\Stmt\For_
            || $node instanceof Node\Stmt\Do_
            || $node instanceof Node\Stmt\Case_
            || $node instanceof Node\MatchArm;
    }

    private function isScopeBoundary(Node $node): bool
    {
        return $node instanceof Node\Stmt\Function_
            || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Expr\Closure
            || $this->isSoftScopeBoundary($node);
    }

    private function isDestructuring(Node\Expr $expr): bool
    {
        return $expr instanceof Node\Expr\List_
            || ($expr instanceof Node\Expr\Array_ && $expr->getAttribute('kind') === Node\Expr\Array_::KIND_SHORT);
    }

    private function resolveQualifiedName(?Node\Identifier $name): ?string
    {
        if ($name === null) {
            return null;
        }

        return $this->currentNamespace !== ''
            ? $this->currentNamespace . '\\' . $name->toString()
            : $name->toString();
    }

    private function getCurrentCallerExpr(): Node\Expr
    {
        if ($this->methodStack !== [] && $this->classStack !== []) {
            $classInfo = end($this->classStack);
            $methodInfo = end($this->methodStack);

            if (! $classInfo['isAnonymous'] && $classInfo['name'] !== null) {
                return new Node\Scalar\String_($classInfo['name'] . '::' . $methodInfo['name']);
            }

            return new Node\Expr\BinaryOp\Concat(
                new Node\Scalar\MagicConst\Class_(),
                new Node\Scalar\String_('::' . $methodInfo['name'])
            );
        }

        if ($this->functionStack !== []) {
            return new Node\Scalar\String_(end($this->functionStack));
        }

        return new Node\Scalar\String_('');
    }

    private function getCurrentEnclosingCallableName(): ?string
    {
        if ($this->methodStack !== [] && $this->classStack !== []) {
            $classInfo = end($this->classStack);
            $methodInfo = end($this->methodStack);
            if (! $classInfo['isAnonymous'] && $classInfo['name'] !== null) {
                return $classInfo['name'] . '::' . $methodInfo['name'];
            }
        }

        if ($this->functionStack !== []) {
            $fn = end($this->functionStack);

            return $fn !== '' ? $fn : null;
        }

        return null;
    }

    private function getCurrentThisExpr(): Node\Expr
    {
        $hasThis = $this->classStack !== []
            && $this->thisAvailableStack !== []
            && end($this->thisAvailableStack);

        return $hasThis
            ? new Node\Expr\Variable('this')
            : new Node\Expr\ConstFetch(new Node\Name('null'));
    }

    /**
     * Recursively extracts target variables assigned inside a list() or [] destructuring node.
     *
     * @return list<array{varName: string, expr: Node\Expr\Variable}>
     */
    private function extractDestructuringVariables(Node\Expr\List_|Node\Expr\Array_ $listNode): array
    {
        $vars = [];
        foreach ($listNode->items as $item) {
            if ($item === null) {
                continue;
            }

            if ($item->value instanceof Node\Expr\Variable && \is_string($item->value->name)) {
                $vars[] = [
                    'varName' => $item->value->name,
                    'expr' => $item->value,
                ];
            } elseif ($item->value instanceof Node\Expr\List_ || $item->value instanceof Node\Expr\Array_) {
                $vars = [...$vars, ...$this->extractDestructuringVariables($item->value)];
            }
        }

        return $vars;
    }

    /**
     * Hoists impure targets, groups unset chains by root, injects pre-validation checks,
     * and unregisters any whole variables destroyed by unset().
     *
     * @return list<Node\Stmt>|null
     */
    private function handleUnset(Node\Stmt\Unset_ $node): ?array
    {
        /** @var list<Node\Stmt> $preStmts */
        $preStmts = [];
        /** @var list<string> $varsToUnregister */
        $varsToUnregister = [];
        /** @var array<string, array{rootExpr: Node\Expr, typeString: string, varName: string, chains: list<list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>>}> $varUnsetGroups */
        $varUnsetGroups = [];
        /** @var array<string, array{targetExpr: Node\Expr, propName: string, chains: list<list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>>}> $propUnsetGroups */
        $propUnsetGroups = [];
        /** @var list<array{0: Node\Expr, 1: Node\Expr}> $internalOffsetUnsets */
        $internalOffsetUnsets = [];
        /** @var list<string> $sourceKeysToDetach */
        $sourceKeysToDetach = [];

        foreach ($node->vars as $idx => $v) {
            if ($v instanceof Node\Expr\Variable) {
                if (\is_string($v->name)) {
                    $varsToUnregister[] = $v->name;
                }

                continue;
            }

            if ($this->targetHasSideEffects($v)) {
                $preAssignments = [];
                $cleanTarget = $this->hoistImpureTarget($v, $preAssignments);
                $this->markWriteContext($cleanTarget);
                $node->vars[$idx] = $cleanTarget;
                $v = $cleanTarget;

                foreach ($preAssignments as $assign) {
                    $preStmt = new Node\Stmt\Expression($assign);
                    $preStmt->setAttribute('typephp_injected', true);
                    $preStmts[] = $preStmt;
                }
            }

            if ($v instanceof Node\Expr\PropertyFetch) {
                $sKey = $this->computeSourceKey($v);
                if ($sKey !== null) {
                    $sourceKeysToDetach[] = $sKey;
                }
            }

            $chainInfo = $this->extractMemberChain($v);
            if ($chainInfo !== null) {
                $root = $chainInfo['root'];
                $chain = $chainInfo['chain'];

                if ($root instanceof Node\Expr\Variable && \is_string($root->name)) {
                    $varName = $root->name;
                    $matchedRefProp = false;
                    foreach ($this->scopeManager->getRefAliasConstraints($varName) as $c) {
                        if ($c['kind'] === 'property') {
                            $tExpr = $c['targetExpr'];
                            $pName = $c['propName'];
                            $groupKey = 'ref:' . $varName . ':' . $pName . ':' . $idx;
                            if (! isset($propUnsetGroups[$groupKey])) {
                                $propUnsetGroups[$groupKey] = [
                                    'targetExpr' => clone $tExpr,
                                    'propName' => $pName,
                                    'chains' => [],
                                ];
                            }
                            $propUnsetGroups[$groupKey]['chains'][] = $chain;
                            $matchedRefProp = true;
                        }
                    }
                    if ($matchedRefProp) {
                        continue;
                    }

                    $typeString = $this->scopeManager->getVarTypeFromScope($varName);

                    if ($typeString !== null && $this->shouldHandleMemberUnsetCheck($typeString, $chain)) {
                        if (! isset($varUnsetGroups[$varName])) {
                            $varUnsetGroups[$varName] = [
                                'rootExpr' => clone $root,
                                'typeString' => $typeString,
                                'varName' => $varName,
                                'chains' => [],
                            ];
                        }
                        $varUnsetGroups[$varName]['chains'][] = $chain;

                        continue;
                    }
                }
            }

            $propDimInfo = $this->extractPropertyDimChain($v);
            if ($propDimInfo !== null) {
                $tExpr = $propDimInfo['targetExpr'];
                $pName = $propDimInfo['propName'];

                if ($tExpr instanceof Node\Expr\Variable && \is_string($tExpr->name)) {
                    $groupKey = 'v:' . $tExpr->name . ':' . $pName;
                } elseif ($tExpr instanceof Node\Expr\ClassConstFetch && $tExpr->class instanceof Node\Name) {
                    $groupKey = 'c:' . $tExpr->class->toString() . ':' . $pName;
                } else {
                    $groupKey = 'u:' . $idx;
                }

                if (! isset($propUnsetGroups[$groupKey])) {
                    $propUnsetGroups[$groupKey] = [
                        'targetExpr' => clone $tExpr,
                        'propName' => $pName,
                        'chains' => [],
                    ];
                }
                $propUnsetGroups[$groupKey]['chains'][] = $propDimInfo['chain'];

                continue;
            }

            if (
                $v instanceof Node\Expr\ArrayDimFetch
                && $v->dim !== null
                && StubManager::isStubbedInternalMethodName('offsetUnset')
            ) {
                $internalOffsetUnsets[] = [clone $v->var, clone $v->dim];
            }
        }

        /** @var list<Node\Stmt> $checkStmts */
        $checkStmts = [];
        $line = $node->getStartLine();

        foreach ($varUnsetGroups as $group) {
            $checkCall = NodeBuilder::createMemberUnsetCheckCall(
                $group['rootExpr'],
                $this->buildChainsAst($group['chains']),
                $this->expandClosureOnlyAliasesInTypeString($group['typeString']),
                $group['varName'],
                $line,
                $this->getCurrentCallerExpr(),
                $this->getCurrentThisExpr()
            );
            $checkStmts[] = NodeBuilder::createIfErrorThrowStmt($checkCall, $line);
        }

        foreach ($propUnsetGroups as $group) {
            $checkCall = NodeBuilder::createPropertyMemberUnsetCheckCall(
                $group['targetExpr'],
                $group['propName'],
                $this->buildChainsAst($group['chains']),
                $line,
                $this->resolvePropertyScopeClassExpr($group['propName'])
            );
            $checkStmts[] = NodeBuilder::createIfErrorThrowStmt($checkCall, $line);
        }

        foreach ($internalOffsetUnsets as [$unsetTargetExpr, $unsetKeyExpr]) {
            $unsetCheckStmt = new Node\Stmt\Expression(
                new Node\Expr\StaticCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                    'checkInternalStubOffsetUnset',
                    [
                        new Node\Arg($unsetTargetExpr),
                        new Node\Arg($unsetKeyExpr),
                    ]
                )
            );
            $unsetCheckStmt->setAttribute('typephp_injected', true);
            $checkStmts[] = $unsetCheckStmt;
        }

        foreach ($varsToUnregister as $varName) {
            $this->scopeManager->unregisterVarType($varName);
        }

        foreach ($sourceKeysToDetach as $sKey) {
            $this->scopeManager->detachSourceKey($sKey);
        }

        if ($preStmts === [] && $checkStmts === []) {
            return null;
        }

        return [...$preStmts, ...$checkStmts, $node];
    }

    /**
     * Converts a list of member accessor chains into an AST Array_ of chains.
     *
     * @param list<list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>> $chains
     */
    private function buildChainsAst(array $chains): Node\Expr\Array_
    {
        $items = [];
        foreach ($chains as $chain) {
            $items[] = new Node\ArrayItem($this->buildChainAst($chain));
        }

        return new Node\Expr\Array_($items);
    }

    /**
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private function shouldHandleMemberUnsetCheck(string $typeString, array $chain): bool
    {
        if (($chain[0][0] ?? null) === 'prop') {
            return str_contains($typeString, '{');
        }

        $hasDim = false;
        foreach ($chain as $step) {
            if ($step[0] === 'dim') {
                $hasDim = true;

                break;
            }
        }

        if (! $hasDim) {
            return str_contains($typeString, '{');
        }

        if (Config::isEliminateStaticallyProvenChecksEnabled()) {
            $typeNode = $this->parseUnsetTypeCached($typeString);
            $activeAliases = $this->getActiveAliases();
            if ($typeNode !== null && $activeAliases !== []) {
                $typeNode = DocblockParser::substituteAliases($typeNode, $activeAliases);
            }
            if ($typeNode !== null && StaticTypeEvaluator::isUnsetSafe($typeNode, $chain)) {
                return false;
            }
        }

        return true;
    }

    private function parseUnsetTypeCached(string $typeString): ?TypeNode
    {
        if (isset(self::$parsedUnsetTypeCache[$typeString])) {
            $cached = self::$parsedUnsetTypeCache[$typeString];

            return $cached !== false ? $cached : null;
        }

        try {
            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($typeString)));
            $parsed = $typeParser->parse($tokens);
            self::$parsedUnsetTypeCache[$typeString] = $parsed;

            return $parsed;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            self::$parsedUnsetTypeCache[$typeString] = false;

            return null;
        }
    }

    private static function hasClosureContractTag(string $docText): bool
    {
        if (! str_contains($docText, '@')) {
            return false;
        }

        return preg_match(
            '/@(?:phpstan-|psalm-)?(?:param-out|param|return|template(?:-covariant|-contravariant)?|type|import-type)\b/',
            $docText
        ) === 1;
    }
}
